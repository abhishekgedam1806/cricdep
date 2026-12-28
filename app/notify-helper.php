<?php
/**
 * Shared notification helper for CricketDep.
 * Handles preference-gated user inbox alerts (`user_notifications`),
 * per-user notification settings (`user_notification_settings`),
 * Admin Panel alerts (`admin_notifications`), and tournament broadcasts.
 */

function cricNotificationSettingDefaults() {
    return [
        'tourn_officials' => 1,
        'tourn_same_organiser' => 1,
        'tourn_familiar_grounds' => 1,
        'tourn_news' => 1,
        'tourn_in_city' => 1,
        'conn_followed' => 1,
        'conn_team_follow' => 1,
        'feed_promotions' => 1,
        'feed_announcements' => 1,
        'feed_videos' => 1,
        'feed_reply' => 1,
        'dm_messages' => 1,
    ];
}

function cricEnsureNotificationTables($pdo) {
    static $ready = false;
    if ($ready) return;

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_notifications (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        event_key VARCHAR(100) NOT NULL,
        message TEXT NOT NULL,
        match_id INT NULL,
        leaderboard VARCHAR(12) NULL,
        meta_json VARCHAR(500) NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        read_at TIMESTAMP NULL DEFAULT NULL,
        UNIQUE KEY notification_event (user_id, event_key),
        KEY notification_unread (user_id, read_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    try {
        $colChk = $pdo->query("SHOW COLUMNS FROM user_notifications LIKE 'meta_json'");
        if ($colChk && !$colChk->fetch()) {
            $pdo->exec("ALTER TABLE user_notifications ADD COLUMN meta_json VARCHAR(500) NULL DEFAULT NULL AFTER leaderboard");
        }
    } catch (Throwable $ignore) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_notification_settings (
        user_id INT NOT NULL PRIMARY KEY,
        tourn_officials TINYINT(1) NOT NULL DEFAULT 1,
        tourn_same_organiser TINYINT(1) NOT NULL DEFAULT 1,
        tourn_familiar_grounds TINYINT(1) NOT NULL DEFAULT 1,
        tourn_news TINYINT(1) NOT NULL DEFAULT 1,
        tourn_in_city TINYINT(1) NOT NULL DEFAULT 1,
        conn_followed TINYINT(1) NOT NULL DEFAULT 1,
        conn_team_follow TINYINT(1) NOT NULL DEFAULT 1,
        feed_promotions TINYINT(1) NOT NULL DEFAULT 1,
        feed_announcements TINYINT(1) NOT NULL DEFAULT 1,
        feed_videos TINYINT(1) NOT NULL DEFAULT 1,
        feed_reply TINYINT(1) NOT NULL DEFAULT 1,
        dm_messages TINYINT(1) NOT NULL DEFAULT 1,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(40) NOT NULL DEFAULT 'ground_added',
        ref_id INT DEFAULT NULL,
        title VARCHAR(160) NOT NULL,
        message VARCHAR(400) NOT NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY admin_notif_unread (is_read, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $ready = true;
}

function cricAdminNotificationCategoryMap() {
    return [
        'players' => ['player_added', 'player_joined_team'],
        'teams' => ['team_created'],
        'tournaments' => ['tournament_added', 'tournament_team'],
        'matches' => ['match_created', 'match_completed', 'match_deleted', 'series_created'],
        'venues_officials' => ['ground_added', 'ground_booking', 'ground_review', 'official_role', 'official_opportunity', 'official_review'],
        'community' => ['community_post', 'opponent_challenge'],
        'system' => ['client_error', 'system_error', 'entity_deleted', 'report_filed', 'admin_action']
    ];
}

function cricFilterRecipientsBySetting($pdo, $recipients, $prefKey = null) {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$recipients), fn($id) => $id > 0)));
    if (!$ids) return [];
    $defaults = cricNotificationSettingDefaults();
    if (!$prefKey || !array_key_exists($prefKey, $defaults)) {
        return $ids;
    }
    try {
        cricEnsureNotificationTables($pdo);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        // $prefKey is strictly validated against the fixed defaults allowlist above.
        $st = $pdo->prepare("SELECT user_id FROM user_notification_settings WHERE user_id IN ($placeholders) AND `$prefKey` = 0");
        $st->execute($ids);
        $disabled = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$disabled) return $ids;
        $disabledMap = array_flip($disabled);
        return array_values(array_filter($ids, fn($id) => !isset($disabledMap[$id])));
    } catch (Throwable $ignore) {
        return $ids;
    }
}

function cricNotifyInbox($pdo, $recipients, $key, $message, $options = []) {
    if (!$recipients || !$key || $message === '') return 0;
    try {
        cricEnsureNotificationTables($pdo);
        $prefKey = $options['pref_key'] ?? null;
        $allowedIds = cricFilterRecipientsBySetting($pdo, $recipients, $prefKey);
        if (!$allowedIds) return 0;

        $matchId = isset($options['match_id']) && (int)$options['match_id'] > 0 ? (int)$options['match_id'] : null;
        $leaderboard = isset($options['leaderboard']) && $options['leaderboard'] !== '' ? (string)$options['leaderboard'] : null;
        $meta = isset($options['meta']) && is_array($options['meta']) && $options['meta']
            ? substr((string)json_encode($options['meta'], JSON_UNESCAPED_UNICODE), 0, 495)
            : null;
        $resetUnread = !empty($options['reset_unread']);

        $dupSql = $resetUnread
            ? "message = VALUES(message), meta_json = COALESCE(VALUES(meta_json), meta_json), read_at = NULL, created_at = CURRENT_TIMESTAMP"
            : "event_key = VALUES(event_key)";

        $stmt = $pdo->prepare("INSERT INTO user_notifications (user_id, event_key, message, match_id, leaderboard, meta_json)
            VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE $dupSql");
        $sent = 0;
        foreach ($allowedIds as $uid) {
            $stmt->execute([$uid, substr((string)$key, 0, 100), $message, $matchId, $leaderboard, $meta]);
            $sent++;
        }
        return $sent;
    } catch (Throwable $e) {
        error_log('cricNotifyInbox failed: ' . $e->getMessage());
        return 0;
    }
}

function cricNotifyAdmins($pdo, $kind, $refId, $title, $message, $alsoAdminUserInbox = true, $meta = null) {
    try {
        cricEnsureNotificationTables($pdo);
        $pdo->prepare("INSERT INTO admin_notifications (kind, ref_id, title, message, is_read) VALUES (?, ?, ?, ?, 0)")
            ->execute([substr((string)$kind, 0, 40), $refId !== null ? (int)$refId : null, mb_substr((string)$title, 0, 160), mb_substr((string)$message, 0, 400)]);
        if ($alsoAdminUserInbox) {
            $admins = $pdo->query("SELECT id FROM users WHERE role IN ('admin','super_admin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
            if ($admins) {
                $key = $kind . ':' . ($refId !== null ? (int)$refId : time());
                cricNotifyInbox($pdo, $admins, $key, $message, ['meta' => $meta]);
            }
        }
    } catch (Throwable $e) {
        error_log('cricNotifyAdmins failed: ' . $e->getMessage());
    }
}

function cricNotifyPlayerAddedToTeam($pdo, $teamId, $playerId, $actorId = 0, $actorName = '', $teamName = '') {
    $teamId = (int)$teamId;
    $playerId = (int)$playerId;
    $actorId = (int)$actorId;
    if ($teamId <= 0 || $playerId <= 0) return;
    try {
        $resolvedTeam = trim((string)$teamName);
        if ($resolvedTeam === '') {
            $tSt = $pdo->prepare("SELECT name FROM teams WHERE id = ? LIMIT 1");
            $tSt->execute([$teamId]);
            $resolvedTeam = trim((string)($tSt->fetchColumn() ?: ''));
        }
        $resolvedTeam = $resolvedTeam !== '' ? $resolvedTeam : "Team #{$teamId}";

        $resolvedActor = trim((string)$actorName);
        if ($resolvedActor === '' && $actorId > 0) {
            $aSt = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
            $aSt->execute([$actorId]);
            $resolvedActor = trim((string)($aSt->fetchColumn() ?: ''));
        }

        if ($playerId !== $actorId) {
            $msg = $resolvedActor !== ''
                ? "{$resolvedActor} added you to team {$resolvedTeam}."
                : "You were added to team {$resolvedTeam}.";
            cricNotifyInbox($pdo, [$playerId], "team_added:{$teamId}:{$playerId}", $msg, [
                'reset_unread' => true,
                'meta' => ['team_id' => $teamId]
            ]);
        }

        $mgrSt = $pdo->prepare("SELECT owner_id FROM teams WHERE id = ? LIMIT 1");
        $mgrSt->execute([$teamId]);
        $ownerId = (int)$mgrSt->fetchColumn();
        if ($ownerId > 0 && $ownerId !== $actorId && $ownerId !== $playerId) {
            $pSt = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
            $pSt->execute([$playerId]);
            $playerNm = trim((string)($pSt->fetchColumn() ?: "Player #{$playerId}"));
            $byTxt = $resolvedActor !== '' ? " by {$resolvedActor}" : '';
            cricNotifyInbox($pdo, [$ownerId], "team_squad_add:{$teamId}:{$playerId}", "{$playerNm} was added to {$resolvedTeam}{$byTxt}.", [
                'reset_unread' => true,
                'meta' => ['team_id' => $teamId, 'profile_user_id' => $playerId]
            ]);
        }
    } catch (Throwable $e) {
        error_log('cricNotifyPlayerAddedToTeam failed: ' . $e->getMessage());
    }
}

function cricGetNotificationSettings($pdo, $userId) {
    $defaults = cricNotificationSettingDefaults();
    if ($userId < 1) return $defaults;
    try {
        cricEnsureNotificationTables($pdo);
        $st = $pdo->prepare("SELECT " . implode(', ', array_keys($defaults)) . " FROM user_notification_settings WHERE user_id = ? LIMIT 1");
        $st->execute([(int)$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $defaults;
        $out = [];
        foreach ($defaults as $k => $def) {
            $out[$k] = isset($row[$k]) ? (int)$row[$k] : $def;
        }
        return $out;
    } catch (Throwable $e) {
        return $defaults;
    }
}

function cricSaveNotificationSettings($pdo, $userId, $input) {
    $defaults = cricNotificationSettingDefaults();
    $current = cricGetNotificationSettings($pdo, $userId);
    $next = [];
    foreach ($defaults as $key => $_) {
        $next[$key] = array_key_exists($key, (array)$input) ? ((int)!empty($input[$key])) : (int)($current[$key] ?? 1);
    }
    cricEnsureNotificationTables($pdo);
    $cols = array_keys($defaults);
    $placeholders = implode(', ', array_fill(0, count($cols), '?'));
    $updates = implode(', ', array_map(fn($c) => "`$c` = VALUES(`$c`)", $cols));
    $sql = "INSERT INTO user_notification_settings (user_id, " . implode(', ', $cols) . ") VALUES (?, $placeholders) ON DUPLICATE KEY UPDATE $updates";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([(int)$userId], array_values($next)));
    return $next;
}

function cricGetTournamentParticipantIds($pdo, $tournamentId) {
    $ids = [];
    $tid = (int)$tournamentId;
    if ($tid <= 0) return [];
    try {
        $stTeams = $pdo->prepare("SELECT t.owner_id, tp.player_id
            FROM tournament_teams tt
            JOIN teams t ON t.id = tt.team_id
            LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.status = 'approved'
            WHERE tt.tournament_id = ? AND tt.status = 'approved'");
        $stTeams->execute([$tid]);
        while ($r = $stTeams->fetch(PDO::FETCH_ASSOC)) {
            if ((int)$r['owner_id'] > 0) $ids[] = (int)$r['owner_id'];
            if ((int)$r['player_id'] > 0) $ids[] = (int)$r['player_id'];
        }
        $stM = $pdo->prepare("SELECT created_by, primary_scorer_id, assistant_scorer_ids, umpire_user_id FROM matches WHERE tournament_id = ?");
        $stM->execute([$tid]);
        while ($m = $stM->fetch(PDO::FETCH_ASSOC)) {
            foreach (['created_by', 'primary_scorer_id', 'umpire_user_id'] as $f) {
                if ((int)($m[$f] ?? 0) > 0) $ids[] = (int)$m[$f];
            }
            foreach (explode(',', (string)($m['assistant_scorer_ids'] ?? '')) as $aid) {
                if ((int)$aid > 0) $ids[] = (int)$aid;
            }
        }
    } catch (Throwable $ignore) {}
    return array_values(array_unique($ids));
}

function cricNotifyTournamentEvent($pdo, $tournamentId, $kind, $extra = []) {
    $tid = (int)$tournamentId;
    if ($tid <= 0) return;
    try {
        $st = $pdo->prepare("SELECT id, name, city, venue, ground_id, organizer_name, created_by, privacy, status FROM tournaments WHERE id = ? LIMIT 1");
        $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) return;

        $tName = trim((string)($t['name'] ?? 'Tournament'));
        $city = trim((string)($t['city'] ?? ''));
        $venue = trim((string)($t['venue'] ?? ''));
        $groundId = (int)($t['ground_id'] ?? 0);
        $creatorId = (int)($t['created_by'] ?? 0);
        $isPrivate = strtolower(trim((string)($t['privacy'] ?? 'public'))) === 'private';
        $actorId = (int)($extra['actor_id'] ?? 0);

        if ($kind === 'tournament_announcement') {
            $annTitle = trim((string)($extra['title'] ?? 'New announcement'));
            $recipients = cricGetTournamentParticipantIds($pdo, $tid);
            if ($creatorId > 0) $recipients[] = $creatorId;
            $recipients = array_values(array_filter(array_unique($recipients), fn($id) => $id > 0 && $id !== $actorId));
            cricNotifyInbox($pdo, $recipients, "tourn_news:{$tid}:" . (int)($extra['ann_id'] ?? time()), "{$tName}: {$annTitle}", [
                'pref_key' => 'tourn_news',
                'meta' => ['tournament_id' => $tid, 'tournament_tab' => 'announcements'],
                'reset_unread' => true,
            ]);
            return;
        }

        if ($kind === 'tournament_awards') {
            $potmId = (int)($extra['potm_id'] ?? 0);
            $champId = (int)($extra['champion_id'] ?? 0);
            $runnerId = (int)($extra['runner_up_id'] ?? 0);
            if ($potmId > 0 && $potmId !== $actorId) {
                cricNotifyInbox($pdo, [$potmId], "tourn_potm:{$tid}:{$potmId}", "Congrats! You won Player of the Tournament in {$tName}!", [
                    'pref_key' => 'tourn_news',
                    'meta' => ['tournament_id' => $tid, 'tournament_tab' => 'awards'],
                    'reset_unread' => true,
                ]);
            }
            $notifyTeam = function ($teamId, $roleKey, $label) use ($pdo, $tid, $tName, $actorId) {
                if ($teamId <= 0) return;
                $stTm = $pdo->prepare("SELECT t.name, t.owner_id, tp.player_id FROM teams t LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.status = 'approved' WHERE t.id = ?");
                $stTm->execute([$teamId]);
                $uids = [];
                $tmName = '';
                while ($r = $stTm->fetch(PDO::FETCH_ASSOC)) {
                    $tmName = (string)($r['name'] ?? $tmName);
                    if ((int)$r['owner_id'] > 0) $uids[] = (int)$r['owner_id'];
                    if ((int)$r['player_id'] > 0) $uids[] = (int)$r['player_id'];
                }
                $uids = array_values(array_filter(array_unique($uids), fn($id) => $id > 0 && $id !== $actorId));
                if ($uids) {
                    cricNotifyInbox($pdo, $uids, "tourn_{$roleKey}:{$tid}:{$teamId}", "{$tmName} finished as {$label} in {$tName}!", [
                        'pref_key' => 'conn_team_follow',
                        'meta' => ['tournament_id' => $tid, 'tournament_tab' => 'awards'],
                        'reset_unread' => true,
                    ]);
                }
            };
            $notifyTeam($champId, 'champion', 'Champion');
            $notifyTeam($runnerId, 'runner', 'Runner-up');
            return;
        }

        if ($kind === 'tournament_published' || $kind === 'tournament_live') {
            $participants = cricGetTournamentParticipantIds($pdo, $tid);
            $exclude = array_flip(array_filter([$creatorId, $actorId]));
            $already = $exclude;

            if ($participants) {
                $pList = array_values(array_filter($participants, fn($id) => !isset($already[$id])));
                if ($pList) {
                    $msg = $kind === 'tournament_live'
                        ? "{$tName} is now LIVE!"
                        : "Your team is added to {$tName}.";
                    cricNotifyInbox($pdo, $pList, "tourn_{$kind}:{$tid}", $msg, [
                        'pref_key' => 'tourn_news',
                        'meta' => ['tournament_id' => $tid],
                    ]);
                    foreach ($pList as $id) $already[$id] = true;
                }
            }

            if ($isPrivate) return;

            // 1) Tournaments in Your City
            if ($city !== '') {
                $stCity = $pdo->prepare("SELECT id FROM users WHERE status = 'active' AND LOWER(TRIM(COALESCE(city, ''))) = LOWER(TRIM(?)) LIMIT 150");
                $stCity->execute([$city]);
                $cityIds = array_values(array_filter(array_map('intval', $stCity->fetchAll(PDO::FETCH_COLUMN)), fn($id) => $id > 0 && !isset($already[$id])));
                if ($cityIds) {
                    $cMsg = $kind === 'tournament_live'
                        ? "{$tName} is now live in {$city}!"
                        : "New tournament in {$city}: {$tName}";
                    cricNotifyInbox($pdo, $cityIds, "tourn_city_{$kind}:{$tid}", $cMsg, [
                        'pref_key' => 'tourn_in_city',
                        'meta' => ['tournament_id' => $tid],
                    ]);
                    foreach ($cityIds as $id) $already[$id] = true;
                }
            }

            // 2) Tournaments at Familiar Grounds
            if ($groundId > 0 || $venue !== '') {
                $gClause = $groundId > 0 ? 'm.ground_id = ?' : 'LOWER(TRIM(m.venue)) = LOWER(TRIM(?))';
                $stG = $pdo->prepare("SELECT DISTINCT tp.player_id
                    FROM matches m
                    JOIN team_players tp ON tp.status = 'approved'
                    JOIN teams t ON t.id = tp.team_id AND (LOWER(TRIM(t.name)) = LOWER(TRIM(m.team1)) OR LOWER(TRIM(t.name)) = LOWER(TRIM(m.team2)))
                    WHERE $gClause LIMIT 120");
                $stG->execute([$groundId > 0 ? $groundId : $venue]);
                $gIds = array_values(array_filter(array_map('intval', $stG->fetchAll(PDO::FETCH_COLUMN)), fn($id) => $id > 0 && !isset($already[$id])));
                if ($gIds) {
                    $vLabel = $venue !== '' ? $venue : 'your familiar ground';
                    cricNotifyInbox($pdo, $gIds, "tourn_ground_{$kind}:{$tid}", "Tournament at {$vLabel}: {$tName}", [
                        'pref_key' => 'tourn_familiar_grounds',
                        'meta' => ['tournament_id' => $tid],
                    ]);
                    foreach ($gIds as $id) $already[$id] = true;
                }
            }

            // 3) Tournaments by Same Organiser
            if ($creatorId > 0) {
                $stOrg = $pdo->prepare("SELECT DISTINCT tp.player_id
                    FROM tournaments pt
                    JOIN tournament_teams tt ON tt.tournament_id = pt.id AND tt.status = 'approved'
                    JOIN team_players tp ON tp.team_id = tt.team_id AND tp.status = 'approved'
                    WHERE pt.created_by = ? AND pt.id <> ? LIMIT 120");
                $stOrg->execute([$creatorId, $tid]);
                $orgIds = array_values(array_filter(array_map('intval', $stOrg->fetchAll(PDO::FETCH_COLUMN)), fn($id) => $id > 0 && !isset($already[$id])));
                if ($orgIds) {
                    cricNotifyInbox($pdo, $orgIds, "tourn_org_{$kind}:{$tid}", "{$tName} opened by a tournament organiser you played with.", [
                        'pref_key' => 'tourn_same_organiser',
                        'meta' => ['tournament_id' => $tid],
                    ]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('cricNotifyTournamentEvent failed: ' . $e->getMessage());
    }
}
