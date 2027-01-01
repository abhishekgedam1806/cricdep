<?php
if (session_status() === PHP_SESSION_NONE) {
    $sessDir = __DIR__ . '/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    }
    ini_set('session.gc_maxlifetime', 2592000);
    session_set_cookie_params([
        'lifetime' => 2592000,
        'path' => '/',
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax'
    ]);
    session_start();
}
header("Content-Type: application/json");
header("Cache-Control: no-store");
require_once "db.php";
require_once "notify-helper.php";

// Reject admin sessions that have not completed second-factor MFA
if (in_array(strtolower((string)($_SESSION['role'] ?? '')), ['admin', 'super_admin'], true)
    && empty($_SESSION['admin_mfa'])) {
    unset($_SESSION['user_id'], $_SESSION['role']);
}

function getAdminSessionUser($pdo) {
    $sid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
    if ($sid <= 0 || empty($_SESSION['admin_mfa'])) return null;
    $stmt = $pdo->prepare("SELECT id, name, role, status FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$sid]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$u) return null;
    $role = strtolower(trim((string)($u['role'] ?? '')));
    $status = strtolower(trim((string)($u['status'] ?? '')));
    if ($status !== 'active' || !in_array($role, ['admin', 'super_admin'], true)) {
        return null;
    }
    return $u;
}

function requireAdminAuth($pdo) {
    $sid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
    if ($sid <= 0) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized: Admin authentication required."]);
        exit();
    }
    $adminUser = getAdminSessionUser($pdo);
    if (!$adminUser) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Forbidden: Verified admin role and MFA session required."]);
        exit();
    }
    return $adminUser;
}

$authAdminUser = requireAdminAuth($pdo);
$action = isset($_GET['action']) ? $_GET['action'] : '';

// Helper to log administrative actions
function logAdminAction($pdo, $actionText) {
    global $authAdminUser;
    try {
        $adminId = !empty($authAdminUser['id']) ? (int)$authAdminUser['id'] : null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $stmt = $pdo->prepare("INSERT INTO `activity_logs` (user_id, action, ip_address) VALUES (?, ?, ?)");
        $stmt->execute([$adminId, $actionText, $ip]);
    } catch (Exception $e) {
        // Ignore log errors to avoid blocking API
    }
}

function formatTeamName($str) {
    if (!is_string($str) || trim($str) === '') return $str;
    return mb_convert_case(trim($str), MB_CASE_TITLE, "UTF-8");
}

function adminEntityCode($prefix, $id, $pad = 4) {
    $n = (int)$id;
    return $n > 0 ? ($prefix . str_pad((string)$n, $pad, '0', STR_PAD_LEFT)) : '';
}

function adminOfficialPrefix($role) {
    return match (strtolower(trim((string)$role))) {
        'scorer' => 'CD-SC',
        'umpire' => 'CD-UM',
        'commentator' => 'CD-CM',
        default => 'CD-OF'
    };
}

function adminTableExists($pdo, $table) {
    $st = $pdo->prepare("SHOW TABLES LIKE ?");
    $st->execute([$table]);
    return (bool)$st->fetchColumn();
}

function adminSafeCount($pdo, $table, $where = '1=1') {
    if (!adminTableExists($pdo, $table)) return 0;
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetchColumn();
}

function adminPostData() {
    $data = json_decode(file_get_contents("php://input"), true);
    return is_array($data) ? $data : [];
}

function adminNormalizeMediaImage($raw) {
    $val = trim((string)$raw);
    if ($val === '') return '';
    if (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,([A-Za-z0-9+\/=]+)$/i', $val, $m)) {
        $bytes = base64_decode($m[2], true);
        $info = ($bytes !== false && strlen($bytes) <= 2097152) ? @getimagesizefromstring($bytes) : false;
        if ($info && in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            return $val;
        }
        return false;
    }
    $rel = ltrim($val, '/');
    if (preg_match('/^(?:assets\/images\/[A-Za-z0-9_.\/-]+\.(?:png|jpg|jpeg|webp)(?:\?v=[0-9]+)?|uploads\/[A-Za-z0-9_.\/-]+\.(?:png|jpg|jpeg|webp))$/i', $rel)) {
        return $rel;
    }
    if (strlen($val) <= 512 && filter_var($val, FILTER_VALIDATE_URL) && in_array(parse_url($val, PHP_URL_SCHEME), ['http', 'https'], true)) {
        return $val;
    }
    return false;
}

function adminTableColumns($pdo, $table) {
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `$table`") as $r) {
        $cols[] = $r['Field'];
    }
    return $cols;
}

function adminInsertSnapshotRow($pdo, $table, array $row, $preferExactId = true) {
    $validCols = adminTableColumns($pdo, $table);
    $filtered = [];
    foreach ($validCols as $c) {
        if (array_key_exists($c, $row)) {
            $filtered[$c] = $row[$c];
        }
    }
    if (!$preferExactId || empty($filtered['id'])) {
        unset($filtered['id']);
    } else {
        $chk = $pdo->prepare("SELECT 1 FROM `$table` WHERE id = ? LIMIT 1");
        $chk->execute([(int)$filtered['id']]);
        if ($chk->fetchColumn()) {
            unset($filtered['id']);
        }
    }
    if (!$filtered) return 0;
    $colsSql = implode(', ', array_map(static fn($c) => "`$c`", array_keys($filtered)));
    $qMarks = implode(', ', array_fill(0, count($filtered), '?'));
    $st = $pdo->prepare("INSERT INTO `$table` ($colsSql) VALUES ($qMarks)");
    $st->execute(array_values($filtered));
    return !empty($filtered['id']) ? (int)$filtered['id'] : (int)$pdo->lastInsertId();
}

function adminSnapshotRowAndDelete($pdo, $table, $id, $entityType, $titleField, $codePrefix = '', $adminId = null, $extraFn = null) {
    if ($id < 1 || !adminTableExists($pdo, $table)) return false;
    if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
    $st = $pdo->prepare("SELECT * FROM `$table` WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    $snap = ['row' => $row];
    if (is_callable($extraFn)) {
        $extra = $extraFn($pdo, $id, $row);
        if (is_array($extra)) $snap = array_merge($snap, $extra);
    }
    $title = trim((string)($row[$titleField] ?? ($table . ' #' . $id)));
    if (function_exists('cricSnapshotForRecovery')) {
        $code = $codePrefix !== '' ? adminEntityCode($codePrefix, $id, 4) : '';
        cricSnapshotForRecovery($pdo, $entityType, $id, $title, $snap, $adminId, 'admin', 'deleted', $code);
    }
    $pdo->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$id]);
    return true;
}

switch ($action) {
    case 'dashboard_stats':
        try {
            // Count queries
            $usersCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            $activeUsersCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
            $bannedUsersCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'banned'")->fetchColumn();
            $teamsCount = (int)$pdo->query("SELECT COUNT(*) FROM teams WHERE status='active'")->fetchColumn();
            $liveMatchesCount = (int)$pdo->query("SELECT COUNT(*) FROM matches WHERE status='running'")->fetchColumn();
            $tournCount = (int)$pdo->query("SELECT COUNT(*) FROM tournaments WHERE status!='pending_approval'")->fetchColumn();
            $matchesCount = (int)$pdo->query("SELECT COUNT(*) FROM matches")->fetchColumn();
            $reportsCount = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status='pending'")->fetchColumn();
            $pendingTeamsCount = (int)$pdo->query("SELECT COUNT(*) FROM teams WHERE status='pending_approval'")->fetchColumn();
            $pendingTournsCount = (int)$pdo->query("SELECT COUNT(*) FROM tournaments WHERE status='pending_approval'")->fetchColumn();
            $pendingRolesCount = adminSafeCount($pdo, 'cricket_role_profiles', "status='pending'");

            $ecosystem = [
                "active_users" => $activeUsersCount,
                "banned_users" => $bannedUsersCount,
                "inactive_users" => max(0, $usersCount - $activeUsersCount - $bannedUsersCount),
                "series_count" => adminSafeCount($pdo, 'series'),
                "grounds_count" => adminSafeCount($pdo, 'grounds'),
                "ground_bookings" => adminSafeCount($pdo, 'ground_bookings'),
                "ground_reviews" => adminSafeCount($pdo, 'ground_reviews'),
                "community_posts" => adminSafeCount($pdo, 'community_posts'),
                "highlight_comments" => adminSafeCount($pdo, 'community_highlight_comments'),
                "opponent_challenges" => adminSafeCount($pdo, 'opponent_challenges'),
                "community_messages" => adminSafeCount($pdo, 'community_messages'),
                "official_profiles" => adminSafeCount($pdo, 'cricket_role_profiles'),
                "official_gigs" => adminSafeCount($pdo, 'official_opportunities'),
                "official_reviews" => adminSafeCount($pdo, 'official_reviews'),
                "pending_approvals" => $pendingTeamsCount + $pendingTournsCount + $pendingRolesCount
            ];

            // Fetch live matches
            $stmt = $pdo->query("SELECT id, title, team1, team2, status, match_data FROM matches WHERE status='running' LIMIT 4");
            $liveMatches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($liveMatches as &$lm) { $lm['match_code'] = adminEntityCode('CD-M', $lm['id'], 5); }
            unset($lm);

            // Fetch recent activity logs
            $stmt = $pdo->query("SELECT action, created_at FROM activity_logs ORDER BY id DESC LIMIT 5");
            $activities = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Fetch tournaments list
            $stmt = $pdo->query("SELECT id, name, teams_count, matches_count, status FROM tournaments WHERE status!='pending_approval' ORDER BY id DESC LIMIT 4");
            $tournamentsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tournamentsList as &$tl) { $tl['tournament_code'] = adminEntityCode('CD-T', $tl['id'], 4); }
            unset($tl);

            // Fetch teams list
            $stmt = $pdo->query("SELECT id, name, matches_played, win_percentage FROM teams WHERE status='active' ORDER BY win_percentage DESC LIMIT 5");
            $teamsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teamsList as &$tml) { $tml['team_code'] = adminEntityCode('CD-TM', $tml['id'], 4); }
            unset($tml);

            echo json_encode([
                "status" => "success",
                "stats" => [
                    "total_users" => $usersCount,
                    "total_teams" => $teamsCount,
                    "live_matches" => $liveMatchesCount,
                    "tournaments" => $tournCount,
                    "total_matches" => $matchesCount,
                    "reports" => $reportsCount
                ],
                "ecosystem" => $ecosystem,
                "live_matches" => $liveMatches,
                "activities" => $activities,
                "tournaments_list" => $tournamentsList,
                "teams_list" => $teamsList
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_users':
        try {
            $hasPosts = adminTableExists($pdo, 'community_posts');
            $hasSeries = adminTableExists($pdo, 'series');
            $postsSub = $hasPosts ? "(SELECT COUNT(*) FROM community_posts cp WHERE cp.user_id = u.id)" : "0";
            $seriesSub = $hasSeries ? "(SELECT COUNT(*) FROM series sr WHERE sr.created_by = u.id)" : "0";
            $stmt = $pdo->query("SELECT u.id, u.name, u.mobile, u.email, u.city, u.state, u.country, u.cricket_role,
                u.batting_style, u.bowling_style, u.profile_image, u.role, u.status, u.bat_matches, u.bat_runs, u.bowl_wickets, u.mvp_points,
                (SELECT COUNT(*) FROM teams t WHERE t.owner_id = u.id) AS owned_teams_count,
                (SELECT COUNT(*) FROM matches m WHERE m.created_by = u.id OR m.primary_scorer_id = u.id OR m.umpire_user_id = u.id) AS matches_count,
                (SELECT COUNT(*) FROM tournaments tr WHERE tr.created_by = u.id) AS tournaments_count,
                $seriesSub AS series_count,
                (SELECT COUNT(*) FROM grounds g WHERE g.created_by = u.id) AS grounds_count,
                $postsSub AS posts_count
                FROM users u ORDER BY u.id DESC");
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $officialMap = [];
            try {
                if (adminTableExists($pdo, 'cricket_role_profiles')) {
                    $rStmt = $pdo->query("SELECT user_id, role, status FROM cricket_role_profiles WHERE status IN ('approved','pending')");
                    foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                        $uid = (int)$rr['user_id'];
                        $officialMap[$uid][] = [
                            'role' => $rr['role'],
                            'status' => $rr['status'],
                            'code' => adminEntityCode(adminOfficialPrefix($rr['role']), $uid, 4)
                        ];
                    }
                }
            } catch (Throwable $ignore) {}
            foreach ($users as &$u) {
                $uid = (int)$u['id'];
                $u['cricket_id'] = adminEntityCode('CD-P', $uid, 4);
                $u['official_ids'] = $officialMap[$uid] ?? [];
            }
            unset($u);
            echo json_encode(["status" => "success", "data" => $users]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_user':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            
            if (isset($data['role'])) {
                $role = $data['role'];
                if ($role === 'super_admin') {
                    $chkSa = $pdo->prepare("SELECT id FROM users WHERE role = 'super_admin' AND id != ? LIMIT 1");
                    $chkSa->execute([$id]);
                    if ($chkSa->fetchColumn()) {
                        echo json_encode(["status" => "error", "message" => "Only 1 Super Admin is allowed in the system."]);
                        exit();
                    }
                }
                $stmt = $pdo->prepare("UPDATE users SET role = ? WHERE id = ?");
                $stmt->execute([$role, $id]);
                logAdminAction($pdo, "Updated role of User #$id to '$role'");
            }
            if (isset($data['status'])) {
                $status = $data['status'];
                $stmt = $pdo->prepare("UPDATE users SET status = ? WHERE id = ?");
                $stmt->execute([$status, $id]);
                logAdminAction($pdo, "Changed status of User #$id to '$status'");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_teams':
        try {
            $hasTournTeams = adminTableExists($pdo, 'tournament_teams');
            $tournSub = $hasTournTeams ? "(SELECT COUNT(*) FROM tournament_teams tt WHERE tt.team_id = t.id)" : "0";
            $stmt = $pdo->query("SELECT t.id, t.name, t.abbreviation, t.captain, t.city, t.district, t.home_ground, t.logo, t.status,
                t.matches_played, t.wins, t.losses, t.draws, t.nrr, t.win_percentage, t.is_verified, t.color, t.owner_id,
                u.name AS owner_name,
                (SELECT COUNT(*) FROM team_players tp WHERE tp.team_id = t.id AND tp.status = 'approved') AS squad_count,
                $tournSub AS tournaments_count,
                (SELECT COUNT(*) FROM matches m WHERE LOWER(TRIM(m.team1)) = LOWER(TRIM(t.name)) OR LOWER(TRIM(m.team2)) = LOWER(TRIM(t.name))) AS actual_matches_count
                FROM teams t LEFT JOIN users u ON u.id = t.owner_id WHERE t.status='active' ORDER BY t.id DESC");
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teams as &$tm) {
                $tm['team_code'] = adminEntityCode('CD-TM', $tm['id'], 4);
                $tm['owner_code'] = !empty($tm['owner_id']) ? adminEntityCode('CD-P', $tm['owner_id'], 4) : '';
            }
            unset($tm);
            echo json_encode(["status" => "success", "data" => $teams]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_team':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if (isset($data['is_verified'])) {
                $verified = (int)$data['is_verified'];
                $stmt = $pdo->prepare("UPDATE teams SET is_verified = ? WHERE id = ?");
                $stmt->execute([$verified, $id]);
                logAdminAction($pdo, ($verified == 1 ? "Verified" : "Unverified") . " Team #$id");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_team':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $stTeam = $pdo->prepare("SELECT * FROM teams WHERE id = ? LIMIT 1");
            $stTeam->execute([$id]);
            $teamRow = $stTeam->fetch(PDO::FETCH_ASSOC);
            $stSquad = $pdo->prepare("SELECT * FROM team_players WHERE team_id = ?");
            $stSquad->execute([$id]);
            $squadRows = $stSquad->fetchAll(PDO::FETCH_ASSOC);

            $pdo->beginTransaction();
            if ($teamRow && function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'team', $id, $teamRow['name'] ?? ("Team #$id"), [
                    'team' => $teamRow,
                    'team_players' => $squadRows
                ], $authAdminUser['id'] ?? null, 'admin', 'deleted', adminEntityCode('CD-TM', $id, 4));
            }
            $pdo->prepare("DELETE FROM team_players WHERE team_id = ?")->execute([$id]);
            $stmt = $pdo->prepare("DELETE FROM teams WHERE id = ?");
            $stmt->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Team #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_matches':
        try {
            $hasSeries = adminTableExists($pdo, 'series');
            $srSelect = $hasSeries ? ", sr.name AS series_name" : ", NULL AS series_name";
            $srJoin = $hasSeries ? "LEFT JOIN series sr ON m.series_id = sr.id" : "";
            $stmt = $pdo->query("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time,
                m.is_finalized, m.created_by, m.primary_scorer_id, m.umpire_user_id, m.stream_url, m.tournament_id,
                m.series_id, m.ground_id, m.match_uuid, m.stage, m.round_name, m.group_name, m.created_at, m.match_data,
                u_org.name AS organizer_name, u_sc.name AS scorer_name, u_um.name AS umpire_name,
                t.name AS tournament_name, g.city AS ground_city $srSelect
                FROM matches m
                LEFT JOIN users u_org ON m.created_by = u_org.id
                LEFT JOIN users u_sc ON m.primary_scorer_id = u_sc.id
                LEFT JOIN users u_um ON m.umpire_user_id = u_um.id
                LEFT JOIN tournaments t ON m.tournament_id = t.id
                LEFT JOIN grounds g ON m.ground_id = g.id
                $srJoin
                ORDER BY m.id DESC");
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$m) {
                $m['match_code'] = adminEntityCode('CD-M', $m['id'], 5);
                $m['tournament_code'] = !empty($m['tournament_id']) ? adminEntityCode('CD-T', $m['tournament_id'], 4) : '';
                $m['series_code'] = !empty($m['series_id']) ? adminEntityCode('CD-SR', $m['series_id'], 4) : '';
                $m['ground_code'] = !empty($m['ground_id']) ? adminEntityCode('CD-G', $m['ground_id'], 4) : '';
                $m['organizer_code'] = !empty($m['created_by']) ? adminEntityCode('CD-P', $m['created_by'], 4) : '';
                $scUid = !empty($m['primary_scorer_id']) ? (int)$m['primary_scorer_id'] : (int)($m['created_by'] ?? 0);
                $m['scorer_code'] = $scUid > 0 ? adminEntityCode('CD-P', $scUid, 4) : '';
                $m['umpire_code'] = !empty($m['umpire_user_id']) ? adminEntityCode('CD-P', $m['umpire_user_id'], 4) : '';

                $rawJson = (string)($m['match_data'] ?? '');
                $parsed = json_decode($rawJson, true);
                $m['json_valid'] = ($rawJson !== '' && json_last_error() === JSON_ERROR_NONE && is_array($parsed)) ? 1 : 0;
                $m['no_of_overs'] = is_array($parsed) ? (int)($parsed['noOfOvers'] ?? 20) : 20;
                $m['ball_type'] = is_array($parsed) ? (string)($parsed['ballType'] ?? ($parsed['ball_type'] ?? '')) : '';
                $m['pitch_type'] = is_array($parsed) ? (string)($parsed['pitchType'] ?? ($parsed['pitch_type'] ?? '')) : '';
                $tossArr = is_array($parsed['toss'] ?? null) ? $parsed['toss'] : null;
                $m['toss_summary'] = $tossArr ? trim(($tossArr['wonBy'] ?? '') . ($tossArr['decision'] ? ' (' . $tossArr['decision'] . ')' : '')) : (is_string($parsed['toss'] ?? null) ? $parsed['toss'] : '');
                $fmtInn = static function ($sb) {
                    if (!is_array($sb)) return '';
                    $r = (int)($sb['totalRunScored'] ?? 0);
                    $w = (int)($sb['wicketFall'] ?? ($sb['totalWicket'] ?? 0));
                    $b = (int)($sb['ballsPlayed'] ?? 0);
                    $ov = $sb['overs'] ?? (intdiv($b, 6) . '.' . ($b % 6));
                    return ($r || $w || $b) ? "{$r}/{$w} ({$ov})" : '';
                };
                $m['inn1_score'] = $fmtInn($parsed['teamScoreboard'][0] ?? null);
                $m['inn2_score'] = $fmtInn($parsed['teamScoreboard'][1] ?? null);
                unset($m['match_data']);
            }
            unset($m);
            echo json_encode(["status" => "success", "data" => $matches]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_match':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if (isset($data['status'])) {
                $status = $data['status'];
                $stmt = $pdo->prepare("UPDATE matches SET status = ? WHERE id = ?");
                $stmt->execute([$status, $id]);
                logAdminAction($pdo, "Changed Match #$id status to '$status'");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_tournaments':
        try {
            $hasTournTeams = adminTableExists($pdo, 'tournament_teams');
            $ttSub = $hasTournTeams ? "(SELECT COUNT(*) FROM tournament_teams tt WHERE tt.tournament_id = t.id AND tt.status = 'approved')" : "0";
            $stmt = $pdo->query("SELECT t.id, t.name, t.teams_count, t.matches_count, t.status, t.privacy, t.logo_url, t.banner_url,
                t.type, t.format, t.city, t.venue, t.overs, t.ball_type, t.start_date, t.end_date, t.current_stage, t.is_archived,
                t.created_by, u.name AS organizer_name,
                $ttSub AS enrolled_teams_count,
                (SELECT COUNT(*) FROM matches m WHERE m.tournament_id = t.id) AS actual_matches_count
                FROM tournaments t LEFT JOIN users u ON u.id = t.created_by WHERE t.status!='pending_approval' ORDER BY t.id DESC");
            $tournaments = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tournaments as &$t) {
                $t['tournament_code'] = adminEntityCode('CD-T', $t['id'], 4);
                $t['organizer_code'] = !empty($t['created_by']) ? adminEntityCode('CD-P', $t['created_by'], 4) : '';
            }
            unset($t);
            echo json_encode(["status" => "success", "data" => $tournaments]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_tournament':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $name = $data['name'];
            $teams_count = isset($data['teams_count']) ? (int)$data['teams_count'] : 8;
            $matches_count = $teams_count * 2 - 2; // Mock fixtures count
            
            $stmt = $pdo->prepare("INSERT INTO tournaments (name, teams_count, matches_count, status) VALUES (?, ?, ?, 'pending_approval')");
            $stmt->execute([$name, $teams_count, $matches_count]);
            logAdminAction($pdo, "Created new tournament '$name' (pending approval)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_tournament':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $status = $data['status'];
            
            $stmt = $pdo->prepare("UPDATE tournaments SET status = ? WHERE id = ?");
            $stmt->execute([$status, $id]);
            logAdminAction($pdo, "Changed status of Tournament #$id to '$status'");
            if (in_array(strtolower(trim((string)$status)), ['active', 'live', 'running', 'upcoming'], true)) {
                $kind = in_array(strtolower(trim((string)$status)), ['active', 'live', 'running'], true)
                    ? 'tournament_live' : 'tournament_published';
                cricNotifyTournamentEvent($pdo, $id, $kind);
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_venues':
        try {
            $hasMedia = adminTableExists($pdo, 'ground_media');
            $hasBk = adminTableExists($pdo, 'ground_bookings');
            $hasRev = adminTableExists($pdo, 'ground_reviews');
            $mediaSel = $hasMedia ? "(SELECT COUNT(*) FROM ground_media gm WHERE gm.ground_id = g.id)" : "0";
            $bkSel = $hasBk ? "(SELECT COUNT(*) FROM ground_bookings gb WHERE gb.ground_id = g.id)" : "0";
            $revSel = $hasRev ? "(SELECT COUNT(*) FROM ground_reviews gr WHERE gr.ground_id = g.id)" : "0";
            $stmt = $pdo->query("SELECT g.id, g.name, g.area, g.city, g.address, g.latitude, g.longitude, g.status, g.pitch_type,
                g.facilities, g.contact_details, g.photo, g.created_by,
                d.owner_user_id, d.contact_name, d.contact_phone, d.fee_per_hour, d.fee_per_match, d.fee_per_day,
                d.services, d.ground_size, d.description, d.availability, d.map_link,
                lu.name AS listed_by_name,
                COALESCE(NULLIF(CONCAT_WS(', ', NULLIF(g.area, ''), NULLIF(g.city, '')), ''), g.address, g.city) AS location,
                (SELECT COUNT(*) FROM matches m WHERE m.ground_id = g.id OR LOWER(TRIM(m.venue)) = LOWER(TRIM(g.name))) AS match_count,
                $mediaSel AS media_count,
                $bkSel AS bookings_count,
                $revSel AS reviews_count
                FROM grounds g
                LEFT JOIN ground_listing_details d ON d.ground_id = g.id
                LEFT JOIN users lu ON lu.id = COALESCE(d.owner_user_id, g.created_by)
                ORDER BY match_count DESC, g.name ASC");
            $venues = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($venues as &$v) {
                $v['ground_code'] = adminEntityCode('CD-G', $v['id'], 4);
                $ownerUid = (int)($v['owner_user_id'] ?? $v['created_by'] ?? 0);
                $v['owner_code'] = $ownerUid > 0 ? adminEntityCode('CD-P', $ownerUid, 4) : '';
                $v['match_count'] = (int)($v['match_count'] ?? 0);
                $v['is_new_ground'] = ($v['match_count'] < 5);
            }
            unset($v);
            echo json_encode(["status" => "success", "data" => $venues]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_venue_owners':
        try {
            $rows = $pdo->query("SELECT id, name, city, role FROM users WHERE status = 'active' ORDER BY name ASC, id ASC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_venue':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $name = trim($data['name'] ?? '');
            $location = trim($data['location'] ?? 'Nagpur');
            $norm = preg_replace('/[^a-z0-9]/', '', strtolower($name));

            $stmt = $pdo->prepare("INSERT INTO grounds (name, normalized_name, area, city, address, status) VALUES (?, ?, ?, 'Nagpur', ?, 'approved')");
            $stmt->execute([$name, $norm, $location, $location]);
            logAdminAction($pdo, "Admin registered centralized ground '$name'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_venue':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;

            $stmtC = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE ground_id = ?");
            $stmtC->execute([$id]);
            $count = $stmtC->fetchColumn();

            if ($count > 0) {
                $stmt = $pdo->prepare("UPDATE grounds SET status = 'suspended' WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Suspended Ground #$id (has historical matches)");
            } else {
                adminSnapshotRowAndDelete($pdo, 'grounds', $id, 'ground', 'name', 'CD-G', $authAdminUser['id'] ?? null, function ($pdo, $gid) {
                    $det = null;
                    if (adminTableExists($pdo, 'ground_listing_details')) {
                        $s = $pdo->prepare("SELECT * FROM ground_listing_details WHERE ground_id = ? LIMIT 1");
                        $s->execute([$gid]);
                        $det = $s->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                    $med = [];
                    if (adminTableExists($pdo, 'ground_media')) {
                        $sm = $pdo->prepare("SELECT * FROM ground_media WHERE ground_id = ?");
                        $sm->execute([$gid]);
                        $med = $sm->fetchAll(PDO::FETCH_ASSOC);
                    }
                    return ['details' => $det, 'media' => $med];
                });
                logAdminAction($pdo, "Deleted Ground #$id (saved to Recovery Vault)");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_announcements':
        try {
            if (function_exists('cricEnsureAnnouncementExtraCols')) cricEnsureAnnouncementExtraCols($pdo);
            $stmt = $pdo->query("SELECT id, title, content, target_role, status, tone, pinned, cta_link, start_date, end_date, created_at FROM announcements ORDER BY pinned DESC, id DESC");
            $ann = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $cfg = function_exists('cricGetSystemSettingsMap')
                ? cricGetSystemSettingsMap($pdo, function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [])
                : [];
            echo json_encode(["status" => "success", "data" => $ann, "settings" => $cfg]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_announcement':
    case 'edit_announcement':
        try {
            if (function_exists('cricEnsureAnnouncementExtraCols')) cricEnsureAnnouncementExtraCols($pdo);
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $title = trim((string)($data['title'] ?? ''));
            $content = trim((string)($data['content'] ?? ''));
            $role = strtolower(trim((string)($data['target_role'] ?? 'all')));
            if (!in_array($role, ['all', 'scorer', 'organizer', 'player', 'user', 'admin'], true)) $role = 'all';
            $status = strtolower(trim((string)($data['status'] ?? 'active')));
            if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';
            $tone = strtolower(trim((string)($data['tone'] ?? 'info')));
            if (!in_array($tone, ['info', 'success', 'warning', 'urgent'], true)) $tone = 'info';
            $pinned = !empty($data['pinned']) ? 1 : 0;
            $ctaLink = trim((string)($data['cta_link'] ?? '')) ?: null;
            $startDate = trim((string)($data['start_date'] ?? '')) ?: null;
            $endDate = trim((string)($data['end_date'] ?? '')) ?: null;
            if ($title === '' || $content === '') {
                echo json_encode(["status" => "error", "message" => "Title and content are required."]);
                break;
            }
            if ($ctaLink !== null && mb_strlen($ctaLink) > 255) {
                echo json_encode(["status" => "error", "message" => "CTA link is too long."]);
                break;
            }
            foreach ([$startDate, $endDate] as $dVal) {
                if (!$dVal) continue;
                $parsed = DateTime::createFromFormat('!Y-m-d', $dVal);
                if (!$parsed || $parsed->format('Y-m-d') !== $dVal) {
                    echo json_encode(["status" => "error", "message" => "Invalid schedule date (use YYYY-MM-DD)."]);
                    break 2;
                }
            }
            if ($startDate && $endDate && $endDate < $startDate) {
                echo json_encode(["status" => "error", "message" => "End date must be on or after start date."]);
                break;
            }

            if ($action === 'edit_announcement') {
                if ($id < 1) {
                    echo json_encode(["status" => "error", "message" => "Invalid announcement ID."]);
                    break;
                }
                $stmt = $pdo->prepare("UPDATE announcements SET title=?, content=?, target_role=?, status=?, tone=?, pinned=?, cta_link=?, start_date=?, end_date=? WHERE id=?");
                $stmt->execute([$title, $content, $role, $status, $tone, $pinned, $ctaLink, $startDate, $endDate, $id]);
                logAdminAction($pdo, "Edited announcement #$id: '$title'");
            } else {
                $stmt = $pdo->prepare("INSERT INTO announcements (title, content, target_role, status, tone, pinned, cta_link, start_date, end_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$title, $content, $role, $status, $tone, $pinned, $ctaLink, $startDate, $endDate]);
                $annId = (int)$pdo->lastInsertId();
                logAdminAction($pdo, "Created announcement: '$title'");

                $cfg = function_exists('cricGetSystemSettingsMap') ? cricGetSystemSettingsMap($pdo, ['announcements_push_inbox' => 'true']) : [];
                $pushInbox = array_key_exists('push_inbox', $data) ? !empty($data['push_inbox']) : (($cfg['announcements_push_inbox'] ?? 'true') !== 'false');
                if ($pushInbox && $status === 'active') {
                    try {
                        $uStmt = $pdo->query("SELECT id FROM users WHERE status = 'active' LIMIT 250");
                        $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
                        if ($uIds) {
                            $preview = trim($title . ($content !== '' ? ': ' . mb_substr($content, 0, 80) : ''));
                            cricNotifyInbox($pdo, $uIds, "admin_ann:{$annId}", "CricketDep: {$preview}", [
                                'pref_key' => 'feed_announcements',
                                'meta' => ['community_tab' => 'feed'],
                            ]);
                        }
                    } catch (Throwable $ignore) {}
                }
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'resend_announcement_notification':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $st = $pdo->prepare("SELECT id, title, content FROM announcements WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $ann = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ann) {
                echo json_encode(["status" => "error", "message" => "Announcement not found."]);
                break;
            }
            $uStmt = $pdo->query("SELECT id FROM users WHERE status = 'active' LIMIT 250");
            $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
            $sent = 0;
            if ($uIds) {
                $preview = trim($ann['title'] . ($ann['content'] !== '' ? ': ' . mb_substr($ann['content'], 0, 80) : ''));
                cricNotifyInbox($pdo, $uIds, "admin_ann:{$id}:" . time(), "CricketDep: {$preview}", [
                    'pref_key' => 'feed_announcements',
                    'meta' => ['community_tab' => 'feed'],
                ]);
                $sent = count($uIds);
            }
            logAdminAction($pdo, "Re-pushed Announcement #$id alert to $sent users");
            echo json_encode(["status" => "success", "sent" => $sent]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_announcement_status':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $status = strtolower(trim((string)($data['status'] ?? 'active')));
            if ($id < 1 || !in_array($status, ['active', 'inactive'], true)) {
                echo json_encode(["status" => "error", "message" => "Invalid announcement ID or status."]);
                break;
            }
            $stmt = $pdo->prepare("UPDATE announcements SET status = ? WHERE id = ?");
            $stmt->execute([$status, $id]);
            logAdminAction($pdo, "Updated Announcement #$id status to '$status'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_announcement':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid announcement ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'announcements', $id, 'announcement', 'title', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Announcement #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_banners':
    case 'create_banner':
    case 'update_banner':
    case 'toggle_banner_status':
    case 'reset_banner_clicks':
    case 'delete_banner':
        try {
            if ($action === 'list_banners') {
                $rows = $pdo->query("SELECT * FROM banners ORDER BY priority DESC,id DESC")->fetchAll(PDO::FETCH_ASSOC);
                $cfg = function_exists('cricGetSystemSettingsMap')
                    ? cricGetSystemSettingsMap($pdo, function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [])
                    : [];
                echo json_encode(['status'=>'success','data'=>$rows,'settings'=>$cfg]);
                break;
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                throw new InvalidArgumentException('Expected a JSON submission.');
            }
            $data = json_decode(file_get_contents('php://input'), true);
            $id = (int)($data['id'] ?? 0);
            if ($action !== 'create_banner' && $id < 1) throw new InvalidArgumentException('Choose a banner.');
            if ($action === 'delete_banner') {
                adminSnapshotRowAndDelete($pdo, 'banners', $id, 'banner', 'title', '', $authAdminUser['id'] ?? null);
            } elseif ($action === 'toggle_banner_status') {
                $stVal = strtolower(trim((string)($data['status'] ?? 'active')));
                if (!in_array($stVal, ['active', 'inactive'], true)) throw new InvalidArgumentException('Invalid status.');
                $pdo->prepare("UPDATE banners SET status = ? WHERE id = ?")->execute([$stVal, $id]);
            } elseif ($action === 'reset_banner_clicks') {
                $pdo->prepare("UPDATE banners SET clicks = 0 WHERE id = ?")->execute([$id]);
            } else {
                $title = trim($data['title'] ?? '');
                $url = trim($data['image_url'] ?? '');
                $link = trim($data['link'] ?? '');
                $status = $data['status'] ?? 'active';
                $priority = (int)($data['priority'] ?? 0);
                $start = ($data['start_date'] ?? '') ?: null;
                $end = ($data['end_date'] ?? '') ?: null;
                foreach ([$start,$end] as $date) {
                    if (!$date) continue;
                    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
                    if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Invalid date.');
                }
                if ($start && $end && $end < $start) throw new InvalidArgumentException('End date must follow the start date.');
                if (!$title || mb_strlen($title)>120 || !in_array($status,['active','inactive'],true) || abs($priority)>9999) throw new InvalidArgumentException('Check title, priority and status.');
                $web = static fn($v) => filter_var($v,FILTER_VALIDATE_URL) && in_array(parse_url($v,PHP_URL_SCHEME),['http','https'],true);
                if ($link && (!$web($link) || strlen($link)>255)) throw new InvalidArgumentException('Enter a valid HTTP or HTTPS destination.');
                if (preg_match('/^data:image\/(webp|jpeg|png);base64,([A-Za-z0-9+\/=]+)$/i', $url, $im)) {
                    $bytes = base64_decode($im[2], true);
                    $size = $bytes ? @getimagesizefromstring($bytes) : false;
                    if (!$size || !in_array($size[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || strlen($bytes) > 1572864 || $size[0] > 1800 || $size[1] > 1800) {
                        throw new InvalidArgumentException('Invalid image upload (max 1.5MB, 1800px).');
                    }
                } elseif (!$web($url) || strlen($url)>2048) throw new InvalidArgumentException('Choose an image or enter an image URL.');
                $values = [$url,$link,$title,$status,$priority,$start,$end];
                if ($action === 'create_banner') {
                    $pdo->prepare('INSERT INTO banners(image_url,link,title,status,priority,start_date,end_date) VALUES (?,?,?,?,?,?,?)')->execute($values);
                    $id = $pdo->lastInsertId();
                } else {
                    $values[] = $id;
                    $pdo->prepare('UPDATE banners SET image_url=?,link=?,title=?,status=?,priority=?,start_date=?,end_date=? WHERE id=?')->execute($values);
                }
            }
            logAdminAction($pdo, $action.' #'.$id);
            echo json_encode(['status'=>'success']);
        } catch (Throwable $e) {
            echo json_encode(['status'=>'error','message'=>$e instanceof InvalidArgumentException ? $e->getMessage() : 'Unable to process banner.']);
        }
        break;

    case 'list_poster_templates':
    case 'create_poster_template':
    case 'update_poster_template':
    case 'toggle_poster_template_status':
    case 'delete_poster_template':
        try {
            if (function_exists('cricEnsurePosterTemplatesTable')) cricEnsurePosterTemplatesTable($pdo);
            if ($action === 'list_poster_templates') {
                $rows = $pdo->query("SELECT * FROM `poster_templates` ORDER BY priority DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
                $cfg = function_exists('cricGetSystemSettingsMap')
                    ? cricGetSystemSettingsMap($pdo, function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [])
                    : [];
                echo json_encode([
                    'status' => 'success',
                    'data' => $rows,
                    'settings' => ['posters_custom_only' => ($cfg['posters_custom_only'] ?? 'false') === 'true']
                ]);
                break;
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                throw new InvalidArgumentException('Expected a JSON submission.');
            }
            $data = json_decode(file_get_contents('php://input'), true);
            $id = (int)($data['id'] ?? 0);
            if ($action !== 'create_poster_template' && $id < 1) {
                throw new InvalidArgumentException('Choose a poster template.');
            }
            if ($action === 'delete_poster_template') {
                adminSnapshotRowAndDelete($pdo, 'poster_templates', $id, 'poster_template', 'name', 'CD-PT', $authAdminUser['id'] ?? null);
            } elseif ($action === 'toggle_poster_template_status') {
                $stVal = strtolower(trim((string)($data['status'] ?? 'active')));
                if (!in_array($stVal, ['active', 'inactive'], true)) throw new InvalidArgumentException('Invalid status.');
                $pdo->prepare("UPDATE `poster_templates` SET status = ? WHERE id = ?")->execute([$stVal, $id]);
            } else {
                $name = trim((string)($data['name'] ?? ''));
                $pType = strtolower(trim((string)($data['poster_type'] ?? 'mvp')));
                $preset = trim((string)($data['preset_key'] ?? 'mvp_circle_hero'));
                $status = strtolower(trim((string)($data['status'] ?? 'active')));
                $priority = (int)($data['priority'] ?? 0);
                if ($name === '' || mb_strlen($name) > 80) throw new InvalidArgumentException('Enter a template name (max 80 chars).');
                if (!in_array($pType, ['mvp', 'team', 'match'], true)) throw new InvalidArgumentException('Invalid poster category.');
                if (!preg_match('/^[a-z0-9_]{3,40}$/', $preset)) throw new InvalidArgumentException('Invalid layout preset.');
                if (!in_array($status, ['active', 'inactive'], true) || abs($priority) > 9999) throw new InvalidArgumentException('Invalid status or priority.');

                $savePosterImg = static function ($raw, $prefix, $required = true) {
                    $raw = trim((string)$raw);
                    if ($raw === '') {
                        if ($required) throw new InvalidArgumentException('Upload a background image.');
                        return null;
                    }
                    if (preg_match('/^uploads\/posters\/[A-Za-z0-9._-]+\.(?:webp|png|jpe?g)$/i', $raw)) {
                        return $raw;
                    }
                    if (filter_var($raw, FILTER_VALIDATE_URL) && in_array(parse_url($raw, PHP_URL_SCHEME), ['http', 'https'], true) && strlen($raw) <= 255) {
                        return $raw;
                    }
                    if (!preg_match('/^data:image\/(webp|jpeg|png);base64,([A-Za-z0-9+\/=]+)$/i', $raw, $m)) {
                        throw new InvalidArgumentException('Image must be PNG, JPG, or WebP.');
                    }
                    $bytes = base64_decode($m[2], true);
                    $size = $bytes ? @getimagesizefromstring($bytes) : false;
                    if (!$size || !in_array($size[2], [IMAGETYPE_WEBP, IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || strlen($bytes) > 2621440 || $size[0] > 2400 || $size[1] > 2800) {
                        throw new InvalidArgumentException('Invalid poster image (max 2.5MB, up to 2400×2800px).');
                    }
                    $dir = dirname(__DIR__) . '/uploads/posters';
                    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                        throw new InvalidArgumentException('Server cannot create uploads/posters folder.');
                    }
                    $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                    $fname = 'poster_' . $prefix . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                    if (@file_put_contents($dir . '/' . $fname, $bytes) === false) {
                        throw new InvalidArgumentException('Failed to write image file.');
                    }
                    return 'uploads/posters/' . $fname;
                };

                $bgPath = $savePosterImg($data['bg_image_url'] ?? '', 'bg', true);
                $ovPath = $savePosterImg($data['overlay_image_url'] ?? '', 'ov', false);
                $layoutRaw = $data['layout_json'] ?? '{}';
                if (is_array($layoutRaw)) {
                    $layoutJson = json_encode($layoutRaw);
                } else {
                    json_decode((string)$layoutRaw);
                    $layoutJson = (json_last_error() === JSON_ERROR_NONE) ? (string)$layoutRaw : '{}';
                }

                $vals = [$pType, $name, $preset, $bgPath, $ovPath, $layoutJson, $priority, $status];
                if ($action === 'create_poster_template') {
                    $pdo->prepare("INSERT INTO `poster_templates`(poster_type,name,preset_key,bg_image_url,overlay_image_url,layout_json,priority,status) VALUES (?,?,?,?,?,?,?,?)")->execute($vals);
                    $id = $pdo->lastInsertId();
                } else {
                    $vals[] = $id;
                    $pdo->prepare("UPDATE `poster_templates` SET poster_type=?,name=?,preset_key=?,bg_image_url=?,overlay_image_url=?,layout_json=?,priority=?,status=? WHERE id=?")->execute($vals);
                }
            }
            logAdminAction($pdo, $action . ' #' . $id);
            echo json_encode(['status' => 'success', 'id' => $id]);
        } catch (Throwable $e) {
            echo json_encode(['status' => 'error', 'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Unable to save poster template.']);
        }
        break;

    case 'list_reports':
        try {
            $stmt = $pdo->query("SELECT id, type, item_id, description, reported_by, status, created_at FROM reports ORDER BY id DESC");
            $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Enrich reports with details about the reported target item
            foreach ($reports as &$r) {
                $r['target_name'] = null;
                $r['target_details'] = null;
                if ($r['item_id']) {
                    if ($r['type'] === 'abuse') {
                        // Team report
                        $tStmt = $pdo->prepare("SELECT id, name, captain, logo, matches_played, wins, win_percentage, is_verified, status FROM teams WHERE id = ?");
                        $tStmt->execute([$r['item_id']]);
                        $team = $tStmt->fetch(PDO::FETCH_ASSOC);
                        if ($team) {
                            $r['target_name'] = $team['name'];
                            $r['target_details'] = $team;
                        }
                    } else if ($r['type'] === 'fake') {
                        // User report
                        $uStmt = $pdo->prepare("SELECT id, name, mobile, email, profile_image, role, status FROM users WHERE id = ?");
                        $uStmt->execute([$r['item_id']]);
                        $user = $uStmt->fetch(PDO::FETCH_ASSOC);
                        if ($user) {
                            $r['target_name'] = $user['name'];
                            $r['target_details'] = $user;
                        }
                    } else if ($r['type'] === 'score_error') {
                        // Match report
                        $mStmt = $pdo->prepare("SELECT id, title, team1, team2, venue, status, winner, start_time FROM matches WHERE id = ?");
                        $mStmt->execute([$r['item_id']]);
                        $match = $mStmt->fetch(PDO::FETCH_ASSOC);
                        if ($match) {
                            $r['target_name'] = $match['title'] . " (" . $match['team1'] . " vs " . $match['team2'] . ")";
                            $r['target_details'] = $match;
                        }
                    }
                }
            }
            echo json_encode(["status" => "success", "data" => $reports]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_report':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $status = $data['status'];
            
            $stmt = $pdo->prepare("UPDATE reports SET status = ? WHERE id = ?");
            $stmt->execute([$status, $id]);
            logAdminAction($pdo, "Moderated Report #$id to '$status'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_settings':
        try {
            $defaults = function_exists('cricDefaultPromoAnnSettings') ? cricDefaultPromoAnnSettings() : [];
            $defaults = array_merge($defaults, [
                'gemini_ocr_enabled' => 'false',
                'gemini_ocr_model' => 'gemini-3.5-flash-lite',
                'gemini_ocr_fallback_browser' => 'true'
            ]);
            $map = function_exists('cricGetSystemSettingsMap') ? cricGetSystemSettingsMap($pdo, $defaults) : $defaults;
            $rawGeminiKey = trim((string)($map['gemini_api_key'] ?? ''));
            $envGeminiKey = trim((string)(getenv('CRIC_GEMINI_API_KEY') ?: ''));
            $effectiveKey = $rawGeminiKey !== '' ? $rawGeminiKey : $envGeminiKey;
            $map['gemini_api_key'] = '';
            $map['gemini_api_key_configured'] = $effectiveKey !== '' ? 'true' : 'false';
            $map['gemini_api_key_source'] = $rawGeminiKey !== '' ? 'admin' : ($envGeminiKey !== '' ? 'env' : 'none');
            $map['gemini_api_key_masked'] = $effectiveKey !== ''
                ? (substr($effectiveKey, 0, 4) . '••••••••' . substr($effectiveKey, -4))
                : '';
            $settings = [];
            foreach ($map as $k => $v) {
                $settings[] = ['setting_key' => $k, 'setting_value' => $v];
            }
            echo json_encode(["status" => "success", "data" => $settings]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'save_settings':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $items = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            $clearGeminiKey = false;
            foreach ($items as $item) {
                if (($item['key'] ?? '') === 'clear_gemini_api_key' && (string)($item['val'] ?? '') === '1') {
                    $clearGeminiKey = true;
                }
            }
            foreach ($items as $item) {
                $key = trim((string)($item['key'] ?? ''));
                $val = (string)($item['val'] ?? '');
                if ($key === '' || $key === 'clear_gemini_api_key' || !preg_match('/^[a-z0-9_]{1,80}$/', $key)) {
                    continue;
                }
                if ($key === 'gemini_api_key') {
                    $val = trim($val);
                    if ($val === '' && !$clearGeminiKey) {
                        continue; // Keep existing saved Gemini API key when input left blank
                    }
                }
                $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
                $stmt->execute([$key, $val, $val]);
            }
            if ($clearGeminiKey) {
                $pdo->prepare("DELETE FROM system_settings WHERE setting_key = 'gemini_api_key'")->execute();
            }
            logAdminAction($pdo, "Updated platform operating & scanner settings");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'test_gemini_ocr':
        try {
            $data = adminPostData();
            $submittedKey = trim((string)($data['api_key'] ?? ''));
            $model = trim((string)($data['model'] ?? ''));
            $cfg = function_exists('cricGetSystemSettingsMap') ? cricGetSystemSettingsMap($pdo, []) : [];
            $allowedModels = ['gemini-3.5-flash-lite', 'gemini-helium', 'gemini-4-neon', 'gemini-4-hydrogen'];
            if (!in_array($model, $allowedModels, true)) {
                $savedModel = trim((string)($cfg['gemini_ocr_model'] ?? 'gemini-3.5-flash-lite'));
                $model = in_array($savedModel, $allowedModels, true) ? $savedModel : 'gemini-3.5-flash-lite';
            }
            $apiKey = $submittedKey !== '' ? $submittedKey : trim((string)($cfg['gemini_api_key'] ?? (getenv('CRIC_GEMINI_API_KEY') ?: '')));
            if ($apiKey === '') {
                echo json_encode(["status" => "error", "message" => "Paste a Gemini API key first or set CRIC_GEMINI_API_KEY on the server."]);
                break;
            }
            if (!function_exists('curl_init')) {
                echo json_encode(["status" => "error", "message" => "PHP cURL extension is required."]);
                break;
            }
            $t0 = microtime(true);
            $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/interactions");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    "x-goog-api-key: " . $apiKey,
                    "Content-Type: application/json",
                    "Api-Revision: 2026-05-20"
                ],
                CURLOPT_POSTFIELDS => json_encode([
                    "model" => $model,
                    "input" => "Reply with OK",
                    "store" => false
                ])
            ]);
            $body = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            $ms = (int)round((microtime(true) - $t0) * 1000);
            if ($body === false || $httpCode < 200 || $httpCode >= 300) {
                $errJson = is_string($body) ? json_decode($body, true) : null;
                $msg = (string)($errJson['error']['message'] ?? $curlErr ?: "HTTP {$httpCode} from Gemini API");
                echo json_encode(["status" => "error", "message" => $msg, "http_code" => $httpCode]);
                break;
            }
            echo json_encode(["status" => "success", "model" => $model, "latency_ms" => $ms, "message" => "Connected cleanly to {$model} ({$ms} ms)."]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_logs':
        try {
            $stmt = $pdo->query("SELECT id, created_at, action, ip_address FROM activity_logs ORDER BY id DESC LIMIT 50");
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "data" => $logs]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'broadcast':
        try {
            $data = adminPostData();
            $type = trim((string)($data['type'] ?? 'in_app'));
            $msg = trim((string)($data['message'] ?? ''));
            $roleFilter = strtolower(trim((string)($data['target_role'] ?? 'all')));
            if ($msg === '') {
                echo json_encode(["status" => "error", "message" => "Broadcast message cannot be empty."]);
                break;
            }
            logAdminAction($pdo, "Broadcasted $type alert ($roleFilter): '" . mb_substr($msg, 0, 30) . "...'");
            try {
                if (in_array($roleFilter, ['user', 'organizer', 'admin', 'super_admin'], true)) {
                    $uStmt = $pdo->prepare("SELECT id FROM users WHERE status = 'active' AND LOWER(role) = ? LIMIT 250");
                    $uStmt->execute([$roleFilter]);
                } else {
                    $uStmt = $pdo->query("SELECT id FROM users WHERE status = 'active' LIMIT 250");
                }
                $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
                if ($uIds) {
                    cricNotifyInbox($pdo, $uIds, "admin_bcast:" . time(), "Announcement: " . mb_substr($msg, 0, 120), [
                        'pref_key' => 'feed_announcements',
                    ]);
                }
            } catch (Throwable $ignore) {}
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_pending_approvals':
        try {
            $teams = $pdo->query("SELECT * FROM teams WHERE status='pending_approval' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teams as &$tm) {
                $tm['team_code'] = adminEntityCode('CD-TM', $tm['id'], 4);
                $tm['owner_code'] = !empty($tm['owner_id']) ? adminEntityCode('CD-P', $tm['owner_id'], 4) : '';
            }
            unset($tm);
            $tournaments = $pdo->query("SELECT * FROM tournaments WHERE status='pending_approval' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tournaments as &$tr) {
                $tr['tournament_code'] = adminEntityCode('CD-T', $tr['id'], 4);
                $tr['organizer_code'] = !empty($tr['created_by']) ? adminEntityCode('CD-P', $tr['created_by'], 4) : '';
            }
            unset($tr);
            echo json_encode([
                "status" => "success",
                "teams" => $teams,
                "tournaments" => $tournaments
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'approve_item':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $type = isset($data['type']) ? $data['type'] : ''; // 'team' or 'tournament'
            
            if ($type === 'team') {
                $stmt = $pdo->prepare("UPDATE teams SET status = 'active' WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Approved Team #$id");
            } else if ($type === 'tournament') {
                $stmt = $pdo->prepare("UPDATE tournaments SET status = 'upcoming' WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Approved Tournament #$id");
                cricNotifyTournamentEvent($pdo, $id, 'tournament_published');
            } else {
                echo json_encode(["status" => "error", "message" => "Invalid approval type"]);
                exit();
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'reject_item':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $type = isset($data['type']) ? $data['type'] : ''; // 'team' or 'tournament'
            
            if ($type === 'team') {
                $stmt = $pdo->prepare("DELETE FROM teams WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Rejected and deleted Team #$id");
            } else if ($type === 'tournament') {
                $stmt = $pdo->prepare("DELETE FROM tournaments WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Rejected and deleted Tournament #$id");
            } else {
                echo json_encode(["status" => "error", "message" => "Invalid rejection type"]);
                exit();
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_errors':
        try {
            $status = strtolower(trim((string)($_GET['status'] ?? 'pending')));
            if ($status === 'all') {
                $errors = $pdo->query("SELECT * FROM errors ORDER BY id DESC LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
            } else {
                if (!in_array($status, ['pending', 'resolved'], true)) $status = 'pending';
                $st = $pdo->prepare("SELECT * FROM errors WHERE status = ? ORDER BY id DESC LIMIT 250");
                $st->execute([$status]);
                $errors = $st->fetchAll(PDO::FETCH_ASSOC);
            }
            $counts = [
                'pending' => adminSafeCount($pdo, 'errors', "status = 'pending'"),
                'resolved' => adminSafeCount($pdo, 'errors', "status = 'resolved'"),
                'vault_recoverable' => adminSafeCount($pdo, 'admin_recovery_vault', "status = 'recoverable'")
            ];
            echo json_encode(["status" => "success", "data" => $errors, "counts" => $counts]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'resolve_error':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $stmt = $pdo->prepare("UPDATE errors SET status = 'resolved' WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Resolved error log #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'reopen_error':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $pdo->prepare("UPDATE errors SET status = 'pending' WHERE id = ?")->execute([$id]);
            logAdminAction($pdo, "Reopened error log #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_error':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $pdo->prepare("DELETE FROM errors WHERE id = ?")->execute([$id]);
            logAdminAction($pdo, "Deleted error log #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'resolve_all_errors':
        try {
            $cnt = $pdo->exec("UPDATE errors SET status = 'resolved' WHERE status = 'pending'");
            logAdminAction($pdo, "Marked all pending error logs resolved ($cnt)");
            echo json_encode(["status" => "success", "resolved_count" => (int)$cnt]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'clear_resolved_errors':
        try {
            $cnt = $pdo->exec("DELETE FROM errors WHERE status = 'resolved'");
            logAdminAction($pdo, "Cleared resolved error logs ($cnt)");
            echo json_encode(["status" => "success", "deleted_count" => (int)$cnt]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_user_full_overview':
        try {
            $uid = (int)($_GET['id'] ?? 0);
            if ($uid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid user ID."]);
                break;
            }
            $uSt = $pdo->prepare("SELECT id, name, mobile, email, profile_image, cover_image, role, status,
                batting_style, bowling_style, cricket_role, jersey_number, favorite_shot,
                city, state, country, dob, privacy_profile, privacy_stats,
                is_available, availability_days, availability_formats, availability_note,
                bat_matches, bat_innings, bat_runs, bat_balls, bat_notouts, bat_highest,
                bat_hundreds, bat_fifties, bat_fours, bat_sixes,
                bowl_wickets, bowl_balls, bowl_runs, bowl_maidens, mvp_points, wins, created_at
                FROM users WHERE id = ? LIMIT 1");
            $uSt->execute([$uid]);
            $user = $uSt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                echo json_encode(["status" => "error", "message" => "User not found."]);
                break;
            }
            $user['cricket_id'] = adminEntityCode('CD-P', $uid, 4);

            // Teams owned or joined
            $tSt = $pdo->prepare("SELECT DISTINCT t.id, t.name, t.captain, t.city, t.status, t.is_verified,
                t.matches_played, t.wins, t.win_percentage, t.owner_id,
                (t.owner_id = ?) AS is_owner, tp.role AS member_role, tp.status AS member_status
                FROM teams t
                LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.player_id = ?
                WHERE t.owner_id = ? OR tp.player_id = ?
                ORDER BY is_owner DESC, t.id DESC LIMIT 100");
            $tSt->execute([$uid, $uid, $uid, $uid]);
            $teams = $tSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($teams as &$tm) {
                $tm['team_code'] = adminEntityCode('CD-TM', $tm['id'], 4);
            }
            unset($tm);

            // Matches created, scored, or umpired
            $mSt = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time,
                m.stream_url, m.tournament_id, m.created_by, m.primary_scorer_id, m.umpire_user_id,
                tr.name AS tournament_name
                FROM matches m
                LEFT JOIN tournaments tr ON tr.id = m.tournament_id
                WHERE m.created_by = ? OR m.primary_scorer_id = ? OR m.umpire_user_id = ?
                ORDER BY m.id DESC LIMIT 120");
            $mSt->execute([$uid, $uid, $uid]);
            $matches = $mSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$m) {
                $m['match_code'] = adminEntityCode('CD-M', $m['id'], 5);
                $roles = [];
                if ((int)($m['created_by'] ?? 0) === $uid) $roles[] = 'Creator';
                if ((int)($m['primary_scorer_id'] ?? 0) === $uid) $roles[] = 'Scorer';
                if ((int)($m['umpire_user_id'] ?? 0) === $uid) $roles[] = 'Umpire';
                $m['user_roles'] = implode(', ', $roles);
            }
            unset($m);

            // Tournaments created
            $trSt = $pdo->prepare("SELECT id, name, teams_count, matches_count, status, privacy, created_at
                FROM tournaments WHERE created_by = ? ORDER BY id DESC LIMIT 100");
            $trSt->execute([$uid]);
            $tournaments = $trSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tournaments as &$tr) {
                $tr['tournament_code'] = adminEntityCode('CD-T', $tr['id'], 4);
            }
            unset($tr);

            // Series created
            $series = [];
            if (adminTableExists($pdo, 'series')) {
                $srSt = $pdo->prepare("SELECT id, name, team1, team2, total_matches, overs, format, visibility, city, venue, status
                    FROM series WHERE created_by = ? ORDER BY id DESC LIMIT 80");
                $srSt->execute([$uid]);
                $series = $srSt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($series as &$sr) {
                    $sr['series_code'] = adminEntityCode('CD-SR', $sr['id'], 4);
                }
                unset($sr);
            }

            // Grounds listed/owned
            $hasGld = adminTableExists($pdo, 'ground_listing_details');
            if ($hasGld) {
                $gSt = $pdo->prepare("SELECT DISTINCT g.id, g.name, g.area, g.city, g.status, g.pitch_type
                    FROM grounds g LEFT JOIN ground_listing_details d ON d.ground_id = g.id
                    WHERE g.created_by = ? OR d.owner_user_id = ? ORDER BY g.id DESC LIMIT 80");
                $gSt->execute([$uid, $uid]);
            } else {
                $gSt = $pdo->prepare("SELECT id, name, area, city, status, pitch_type FROM grounds WHERE created_by = ? ORDER BY id DESC LIMIT 80");
                $gSt->execute([$uid]);
            }
            $grounds = $gSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($grounds as &$g) {
                $g['ground_code'] = adminEntityCode('CD-G', $g['id'], 4);
            }
            unset($g);

            // Ground bookings & reviews
            $groundBookings = [];
            if (adminTableExists($pdo, 'ground_bookings')) {
                $gbSt = $pdo->prepare("SELECT gb.*, g.name AS ground_name FROM ground_bookings gb LEFT JOIN grounds g ON g.id = gb.ground_id WHERE gb.user_id = ? ORDER BY gb.id DESC LIMIT 80");
                $gbSt->execute([$uid]);
                $groundBookings = $gbSt->fetchAll(PDO::FETCH_ASSOC);
            }
            $groundReviews = [];
            if (adminTableExists($pdo, 'ground_reviews')) {
                $grSt = $pdo->prepare("SELECT gr.*, g.name AS ground_name FROM ground_reviews gr LEFT JOIN grounds g ON g.id = gr.ground_id WHERE gr.user_id = ? ORDER BY gr.id DESC LIMIT 80");
                $grSt->execute([$uid]);
                $groundReviews = $grSt->fetchAll(PDO::FETCH_ASSOC);
            }

            // Official profiles, gigs, official reviews
            $officialProfiles = [];
            if (adminTableExists($pdo, 'cricket_role_profiles')) {
                $opSt = $pdo->prepare("SELECT * FROM cricket_role_profiles WHERE user_id = ?");
                $opSt->execute([$uid]);
                $officialProfiles = $opSt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($officialProfiles as &$op) {
                    $op['official_code'] = adminEntityCode(adminOfficialPrefix($op['role']), $uid, 4);
                }
                unset($op);
            }
            $officialGigs = [];
            if (adminTableExists($pdo, 'official_opportunities')) {
                $ogSt = $pdo->prepare("SELECT * FROM official_opportunities WHERE posted_by = ? ORDER BY id DESC LIMIT 80");
                $ogSt->execute([$uid]);
                $officialGigs = $ogSt->fetchAll(PDO::FETCH_ASSOC);
            }
            $officialReviews = [];
            if (adminTableExists($pdo, 'official_reviews')) {
                $orSt = $pdo->prepare("SELECT r.*, uo.name AS official_name, ur.name AS reviewer_display
                    FROM official_reviews r
                    LEFT JOIN users uo ON uo.id = r.official_user_id
                    LEFT JOIN users ur ON ur.id = r.reviewer_user_id
                    WHERE r.reviewer_user_id = ? OR r.official_user_id = ? ORDER BY r.id DESC LIMIT 80");
                $orSt->execute([$uid, $uid]);
                $officialReviews = $orSt->fetchAll(PDO::FETCH_ASSOC);
            }

            // Community posts, comments, highlight comments, opponent challenges, messages
            $communityPosts = [];
            if (adminTableExists($pdo, 'community_posts')) {
                $cpSt = $pdo->prepare("SELECT * FROM community_posts WHERE user_id = ? ORDER BY id DESC LIMIT 80");
                $cpSt->execute([$uid]);
                $communityPosts = $cpSt->fetchAll(PDO::FETCH_ASSOC);
            }
            $communityComments = [];
            if (adminTableExists($pdo, 'community_comments')) {
                $ccSt = $pdo->prepare("SELECT c.*, p.title AS post_title FROM community_comments c LEFT JOIN community_posts p ON p.id = c.post_id WHERE c.user_id = ? ORDER BY c.id DESC LIMIT 80");
                $ccSt->execute([$uid]);
                $communityComments = $ccSt->fetchAll(PDO::FETCH_ASSOC);
            }
            $highlightComments = [];
            if (adminTableExists($pdo, 'community_highlight_comments')) {
                $hcSt = $pdo->prepare("SELECT * FROM community_highlight_comments WHERE user_id = ? ORDER BY id DESC LIMIT 80");
                $hcSt->execute([$uid]);
                $highlightComments = $hcSt->fetchAll(PDO::FETCH_ASSOC);
            }
            $opponentChallenges = [];
            if (adminTableExists($pdo, 'opponent_challenges')) {
                $ocSt = $pdo->prepare("SELECT * FROM opponent_challenges WHERE user_id = ? ORDER BY id DESC LIMIT 80");
                $ocSt->execute([$uid]);
                $opponentChallenges = $ocSt->fetchAll(PDO::FETCH_ASSOC);
            }
            $communityMessages = [];
            if (adminTableExists($pdo, 'community_messages')) {
                $cmSt = $pdo->prepare("SELECT m.*, us.name AS sender_name, ur.name AS recipient_name
                    FROM community_messages m
                    LEFT JOIN users us ON us.id = m.sender_id
                    LEFT JOIN users ur ON ur.id = m.recipient_id
                    WHERE m.sender_id = ? OR m.recipient_id = ? ORDER BY m.id DESC LIMIT 80");
                $cmSt->execute([$uid, $uid]);
                $communityMessages = $cmSt->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                "status" => "success",
                "data" => [
                    "user" => $user,
                    "teams" => $teams,
                    "matches" => $matches,
                    "tournaments" => $tournaments,
                    "series" => $series,
                    "grounds" => $grounds,
                    "ground_bookings" => $groundBookings,
                    "ground_reviews" => $groundReviews,
                    "official_profiles" => $officialProfiles,
                    "official_gigs" => $officialGigs,
                    "official_reviews" => $officialReviews,
                    "community_posts" => $communityPosts,
                    "community_comments" => $communityComments,
                    "highlight_comments" => $highlightComments,
                    "opponent_challenges" => $opponentChallenges,
                    "community_messages" => $communityMessages
                ]
            ]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_user_full':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if ($id < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid user ID."]);
                break;
            }
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            $mobile = trim((string)($data['mobile'] ?? ''));
            $email = !empty($data['email']) ? trim((string)$data['email']) : null;
            $role = trim((string)($data['role'] ?? 'user'));
            $status = trim((string)($data['status'] ?? 'active'));

            if ($role === 'super_admin') {
                $chkSa = $pdo->prepare("SELECT id FROM users WHERE role = 'super_admin' AND id != ? LIMIT 1");
                $chkSa->execute([$id]);
                if ($chkSa->fetchColumn()) {
                    echo json_encode(["status" => "error", "message" => "Only 1 Super Admin is allowed in the system."]);
                    break;
                }
            }

            $sets = ["name = ?", "mobile = ?", "email = ?", "role = ?", "status = ?"];
            $vals = [$name, $mobile, $email, $role, $status];

            $strCols = [
                'city', 'state', 'country', 'dob', 'cricket_role',
                'batting_style', 'bowling_style', 'jersey_number', 'favorite_shot',
                'privacy_profile', 'privacy_stats',
                'availability_days', 'availability_formats', 'availability_note'
            ];
            foreach ($strCols as $col) {
                if (array_key_exists($col, $data)) {
                    $sets[] = "`$col` = ?";
                    $vals[] = trim((string)$data[$col]);
                }
            }
            if (array_key_exists('is_available', $data)) {
                $sets[] = "`is_available` = ?";
                $vals[] = !empty($data['is_available']) ? 1 : 0;
            }
            $intCols = [
                'bat_matches', 'bat_innings', 'bat_runs', 'bat_balls', 'bat_highest',
                'bowl_wickets', 'bowl_balls', 'bowl_runs', 'mvp_points', 'wins'
            ];
            foreach ($intCols as $col) {
                if (array_key_exists($col, $data) && $data[$col] !== '' && $data[$col] !== null) {
                    $sets[] = "`$col` = ?";
                    $vals[] = max(0, (int)$data[$col]);
                }
            }
            if (!empty($data['clear_profile_image'])) {
                $sets[] = "`profile_image` = NULL";
            } elseif (array_key_exists('profile_image', $data) && is_string($data['profile_image'])) {
                $imgVal = trim($data['profile_image']);
                if ($imgVal !== '') {
                    $validImg = adminNormalizeMediaImage($imgVal);
                    if ($validImg === false) {
                        echo json_encode(["status" => "error", "message" => "Invalid profile image format or size."]);
                        break;
                    }
                    $sets[] = "`profile_image` = ?";
                    $vals[] = $validImg;
                }
            }
            if (!empty($data['clear_cover_image'])) {
                $sets[] = "`cover_image` = NULL";
            }

            $vals[] = $id;
            $stmt = $pdo->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?");
            $stmt->execute($vals);
            logAdminAction($pdo, "Edited full profile details of User #$id ($name)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_user':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $stU = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
            $stU->execute([$id]);
            $uRow = $stU->fetch(PDO::FETCH_ASSOC);
            if ($uRow && function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'user', $id, $uRow['name'] ?? ("User #$id"), ['user' => $uRow], $authAdminUser['id'] ?? null, 'admin', 'deleted', adminEntityCode('CD-P', $id, 4));
            }
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Deleted User #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_team':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if ($id < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid team ID."]);
                break;
            }
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            $captain = trim((string)($data['captain'] ?? ''));
            $matches_played = (int)($data['matches_played'] ?? 0);
            $wins = (int)($data['wins'] ?? 0);
            $win_percentage = (float)($data['win_percentage'] ?? 0);

            $sets = ["name = ?", "captain = ?", "matches_played = ?", "wins = ?", "win_percentage = ?"];
            $vals = [$name, $captain, max(0, $matches_played), max(0, $wins), max(0, min(100, $win_percentage))];

            if (!empty($data['clear_logo'])) {
                $sets[] = "`logo` = NULL";
            } elseif (array_key_exists('logo', $data)) {
                $rawLogo = trim((string)($data['logo'] ?? ''));
                if ($rawLogo === '') {
                    $sets[] = "`logo` = NULL";
                } else {
                    $normLogo = adminNormalizeMediaImage($rawLogo);
                    if ($normLogo === false) {
                        echo json_encode(["status" => "error", "message" => "Invalid team logo format or size."]);
                        break;
                    }
                    $sets[] = "`logo` = ?";
                    $vals[] = $normLogo;
                }
            }

            foreach (['abbreviation', 'home_ground', 'city', 'district', 'address', 'description', 'color', 'status'] as $col) {
                if (array_key_exists($col, $data)) {
                    $sets[] = "`$col` = ?";
                    $vals[] = trim((string)$data[$col]);
                }
            }
            foreach (['losses', 'draws'] as $icol) {
                if (array_key_exists($icol, $data) && $data[$icol] !== '' && $data[$icol] !== null) {
                    $sets[] = "`$icol` = ?";
                    $vals[] = max(0, (int)$data[$icol]);
                }
            }
            if (array_key_exists('nrr', $data) && $data['nrr'] !== '' && $data['nrr'] !== null) {
                $sets[] = "`nrr` = ?";
                $vals[] = (float)$data['nrr'];
            }
            if (array_key_exists('is_verified', $data)) {
                $sets[] = "`is_verified` = ?";
                $vals[] = !empty($data['is_verified']) ? 1 : 0;
            }

            $vals[] = $id;
            $stmt = $pdo->prepare("UPDATE teams SET " . implode(', ', $sets) . " WHERE id = ?");
            $stmt->execute($vals);
            logAdminAction($pdo, "Edited full details of Team #$id ($name)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_match_full':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $title = trim((string)($data['title'] ?? ''));
            $team1 = trim((string)($data['team1'] ?? ''));
            $team2 = trim((string)($data['team2'] ?? ''));
            $venue = trim((string)($data['venue'] ?? ''));
            $status = trim((string)($data['status'] ?? 'running'));
            $winner = !empty($data['winner']) ? trim((string)$data['winner']) : null;
            $start_time = trim((string)($data['start_time'] ?? ''));
            $hasStreamField = array_key_exists('stream_url', $data);
            $streamUrl = $hasStreamField ? trim((string)$data['stream_url']) : null;
            if ($hasStreamField && $streamUrl !== '') {
                if (mb_strlen($streamUrl) > 500 || !preg_match('#^https?://#i', $streamUrl) || !filter_var($streamUrl, FILTER_VALIDATE_URL)) {
                    echo json_encode(["status" => "error", "message" => "Enter a valid http(s) stream URL or leave blank."]);
                    break;
                }
            }

            // Fetch existing match data and update its fields too to avoid inconsistencies
            $stmt = $pdo->prepare("SELECT match_data, stream_url FROM matches WHERE id = ?");
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            $matchDataJson = $existing ? $existing['match_data'] : '';
            $finalStreamUrl = $hasStreamField ? ($streamUrl !== '' ? $streamUrl : null) : ($existing['stream_url'] ?? null);

            if (!empty($matchDataJson)) {
                $matchData = json_decode($matchDataJson, true);
                if (is_array($matchData)) {
                    $matchData['title'] = $title;
                    $matchData['teams'] = [$team1, $team2];
                    $matchData['venue'] = $venue;
                    $matchData['startTime'] = $start_time;
                    $matchData['verdict'] = function_exists('cricBuildMatchVerdictWithMargin')
                        ? cricBuildMatchVerdictWithMargin($winner, $matchData['verdict'] ?? '', $matchData, $team1, $team2)
                        : ($winner ? "$winner won" : "");
                    if ($hasStreamField) $matchData['streamUrl'] = $finalStreamUrl ?: '';
                    $matchDataJson = json_encode($matchData);
                }
            }

            $stmt = $pdo->prepare("UPDATE matches SET title = ?, team1 = ?, team2 = ?, venue = ?, status = ?, winner = ?, start_time = ?, stream_url = ?, match_data = ? WHERE id = ?");
            $stmt->execute([$title, $team1, $team2, $venue, $status, $winner, $start_time, $finalStreamUrl, $matchDataJson, $id]);

            logAdminAction($pdo, "Edited details of Match #$id ($title)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_match':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);

            $stmtM = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
            $stmtM->execute([$id]);
            $matchRow = $stmtM->fetch(PDO::FETCH_ASSOC);
            $pdo->beginTransaction();
            if ($matchRow && function_exists('cricSnapshotForRecovery')) {
                $mTitle = trim((string)($matchRow['title'] ?: (($matchRow['team1'] ?? '') . ' vs ' . ($matchRow['team2'] ?? ''))));
                cricSnapshotForRecovery($pdo, 'match', $id, $mTitle, ['match' => $matchRow], $authAdminUser['id'] ?? null, 'admin', 'deleted', adminEntityCode('CD-M', $id, 5));
            }
            if ($matchRow && function_exists('cricRollbackDeletedMatchStats')) {
                cricRollbackDeletedMatchStats($pdo, $matchRow);
            }
            $stmt = $pdo->prepare("DELETE FROM matches WHERE id = ?");
            $stmt->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Match #$id (saved to Recovery Vault + stats rolled back)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_tournament':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if ($id < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid tournament ID."]);
                break;
            }
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            $teams_count = (int)($data['teams_count'] ?? 0);
            $matches_count = (int)($data['matches_count'] ?? 0);
            $status = trim((string)($data['status'] ?? 'upcoming'));
            $privacy = strtolower(trim((string)($data['privacy'] ?? 'public')));
            if (!in_array($privacy, ['public', 'private'], true)) $privacy = 'public';

            $sets = ["name = ?", "teams_count = ?", "matches_count = ?", "status = ?", "privacy = ?"];
            $vals = [$name, max(1, $teams_count), max(0, $matches_count), $status, $privacy];

            foreach (['logo_url' => 'clear_logo', 'banner_url' => 'clear_banner'] as $mCol => $clearKey) {
                if (!empty($data[$clearKey])) {
                    $sets[] = "`$mCol` = NULL";
                } elseif (array_key_exists($mCol, $data)) {
                    $rawM = trim((string)($data[$mCol] ?? ''));
                    if ($rawM === '') {
                        $sets[] = "`$mCol` = NULL";
                    } else {
                        $normM = adminNormalizeMediaImage($rawM);
                        if ($normM === false) {
                            echo json_encode(["status" => "error", "message" => "Invalid image format or size for $mCol."]);
                            break 2;
                        }
                        $sets[] = "`$mCol` = ?";
                        $vals[] = $normM;
                    }
                }
            }

            foreach (['type', 'format', 'city', 'venue', 'ball_type', 'start_date', 'end_date', 'current_stage', 'tie_breaker', 'description', 'match_rules', 'organizer_name', 'organizer_contact', 'organizer_email'] as $col) {
                if (array_key_exists($col, $data)) {
                    $sets[] = "`$col` = ?";
                    $vals[] = trim((string)$data[$col]);
                }
            }
            foreach (['overs', 'squad_size', 'playing_xi_count', 'win_points', 'tie_points', 'nr_points', 'loss_points'] as $icol) {
                if (array_key_exists($icol, $data) && $data[$icol] !== '' && $data[$icol] !== null) {
                    $sets[] = "`$icol` = ?";
                    $vals[] = max(0, (int)$data[$icol]);
                }
            }
            foreach (['super_over_enabled', 'is_archived'] as $bcol) {
                if (array_key_exists($bcol, $data)) {
                    $sets[] = "`$bcol` = ?";
                    $vals[] = !empty($data[$bcol]) ? 1 : 0;
                }
            }

            $vals[] = $id;
            $stmt = $pdo->prepare("UPDATE tournaments SET " . implode(', ', $sets) . " WHERE id = ?");
            $stmt->execute($vals);
            logAdminAction($pdo, "Edited full details of Tournament #$id ($name)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_tournament':
        try {
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);

            $stT = $pdo->prepare("SELECT * FROM tournaments WHERE id = ? LIMIT 1");
            $stT->execute([$id]);
            $tRow = $stT->fetch(PDO::FETCH_ASSOC);
            $ttRows = adminTableExists($pdo, 'tournament_teams')
                ? $pdo->query("SELECT * FROM tournament_teams WHERE tournament_id = " . (int)$id)->fetchAll(PDO::FETCH_ASSOC)
                : [];
            $tmRows = $pdo->query("SELECT * FROM matches WHERE tournament_id = " . (int)$id)->fetchAll(PDO::FETCH_ASSOC);

            $pdo->beginTransaction();
            if ($tRow && function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'tournament', $id, $tRow['name'] ?? ("Tournament #$id"), [
                    'tournament' => $tRow,
                    'tournament_teams' => $ttRows,
                    'matches' => $tmRows
                ], $authAdminUser['id'] ?? null, 'admin', 'deleted', adminEntityCode('CD-T', $id, 4));
            }
            if (function_exists('cricRollbackDeletedMatchStats')) {
                foreach ($tmRows as $tmRow) {
                    cricRollbackDeletedMatchStats($pdo, $tmRow);
                }
            }
            $pdo->prepare("DELETE FROM matches WHERE tournament_id = ?")->execute([$id]);
            if (adminTableExists($pdo, 'tournament_teams')) {
                $pdo->prepare("DELETE FROM tournament_teams WHERE tournament_id = ?")->execute([$id]);
            }
            $stmt = $pdo->prepare("DELETE FROM tournaments WHERE id = ?");
            $stmt->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Tournament #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_venue':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if ($id < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid ground ID."]);
                break;
            }
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            if ($name === '') {
                echo json_encode(["status" => "error", "message" => "Stadium name is required."]);
                break;
            }
            $status = strtolower(trim((string)($data['status'] ?? 'approved')));
            if (!in_array($status, ['approved', 'pending', 'hidden', 'suspended'], true)) {
                $status = $status === 'active' ? 'approved' : 'approved';
            }
            $area = array_key_exists('area', $data) ? trim((string)$data['area']) : trim((string)($data['location'] ?? ''));
            $city = trim((string)($data['city'] ?? 'Nagpur')) ?: 'Nagpur';
            $address = array_key_exists('address', $data) ? trim((string)$data['address']) : $area;
            $pitchType = trim((string)($data['pitch_type'] ?? 'Turf')) ?: 'Turf';
            $facilities = trim((string)($data['facilities'] ?? ''));
            $services = trim((string)($data['services'] ?? ''));
            $groundSize = trim((string)($data['ground_size'] ?? ''));
            $description = trim((string)($data['description'] ?? ''));
            $availability = trim((string)($data['availability'] ?? ''));
            $contactName = trim((string)($data['contact_name'] ?? ''));
            $contactPhone = trim((string)($data['contact_phone'] ?? ''));
            $mapLink = trim((string)($data['map_link'] ?? ''));

            $lat = (isset($data['latitude']) && trim((string)$data['latitude']) !== '' && is_numeric($data['latitude'])) ? round((float)$data['latitude'], 8) : null;
            $lng = (isset($data['longitude']) && trim((string)$data['longitude']) !== '' && is_numeric($data['longitude'])) ? round((float)$data['longitude'], 8) : null;
            if (($lat === null || $lng === null) && $mapLink !== '') {
                if (preg_match('/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/', $mapLink, $m)
                    || preg_match('/[?&](?:q|ll|query|destination|center)=(-?\d{1,2}\.\d+)(?:%2C|,)\s*(-?\d{1,3}\.\d+)/i', $mapLink, $m)
                    || preg_match('/^\s*(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)\s*$/', $mapLink, $m)) {
                    $lat = round((float)$m[1], 8);
                    $lng = round((float)$m[2], 8);
                }
            }

            $feeHour = (isset($data['fee_per_hour']) && trim((string)$data['fee_per_hour']) !== '' && is_numeric($data['fee_per_hour'])) ? max(0, (float)$data['fee_per_hour']) : null;
            $feeMatch = (isset($data['fee_per_match']) && trim((string)$data['fee_per_match']) !== '' && is_numeric($data['fee_per_match'])) ? max(0, (float)$data['fee_per_match']) : null;
            $feeDay = (isset($data['fee_per_day']) && trim((string)$data['fee_per_day']) !== '' && is_numeric($data['fee_per_day'])) ? max(0, (float)$data['fee_per_day']) : null;

            $ownerUserId = null;
            if (array_key_exists('owner_user_id', $data) && trim((string)$data['owner_user_id']) !== '' && (int)$data['owner_user_id'] > 0) {
                $candOwner = (int)$data['owner_user_id'];
                $chk = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' LIMIT 1");
                $chk->execute([$candOwner]);
                if ($chk->fetchColumn()) $ownerUserId = $candOwner;
            }

            $norm = preg_replace('/[^a-z0-9]/', '', strtolower($name));
            $photoSetsSql = "";
            $photoVals = [];
            if (!empty($data['clear_photo'])) {
                $photoSetsSql = ", photo=NULL";
            } elseif (array_key_exists('photo', $data) && trim((string)$data['photo']) !== '') {
                $normPhoto = adminNormalizeMediaImage($data['photo']);
                if ($normPhoto === false) {
                    echo json_encode(["status" => "error", "message" => "Invalid ground photo format or size."]);
                    break;
                }
                $photoSetsSql = ", photo=?";
                $photoVals[] = $normPhoto;
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE grounds SET name=?, normalized_name=?, area=?, city=?, address=?, latitude=?, longitude=?, pitch_type=?, facilities=?, contact_details=?, status=? $photoSetsSql WHERE id=?");
            $gParams = array_merge([$name, $norm, $area, $city, $address, $lat, $lng, $pitchType, $facilities, $contactPhone !== '' ? $contactPhone : null, $status], $photoVals, [$id]);
            $stmt->execute($gParams);

            $pdo->prepare("INSERT INTO ground_listing_details (ground_id, owner_user_id, contact_name, contact_phone, fee_per_hour, fee_per_match, fee_per_day, services, ground_size, description, availability, map_link)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE owner_user_id=VALUES(owner_user_id), contact_name=VALUES(contact_name), contact_phone=VALUES(contact_phone),
                    fee_per_hour=VALUES(fee_per_hour), fee_per_match=VALUES(fee_per_match), fee_per_day=VALUES(fee_per_day),
                    services=VALUES(services), ground_size=VALUES(ground_size), description=VALUES(description), availability=VALUES(availability), map_link=VALUES(map_link)")
                ->execute([$id, $ownerUserId, $contactName, $contactPhone, $feeHour, $feeMatch, $feeDay, $services, $groundSize, $description, $availability, $mapLink]);
            $pdo->commit();

            logAdminAction($pdo, "Edited full details of Ground #$id ($name)");
            echo json_encode(["status" => "success"]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_admin_notifications':
        try {
            if (function_exists('cricEnsureNotificationTables')) cricEnsureNotificationTables($pdo);
            $catMap = function_exists('cricAdminNotificationCategoryMap') ? cricAdminNotificationCategoryMap() : [];
            $category = strtolower(trim((string)($_GET['category'] ?? 'all')));
            $unreadOnly = ((string)($_GET['unread_only'] ?? '0') === '1');
            $q = trim((string)($_GET['q'] ?? ''));
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 40)));

            $kindToCat = [];
            foreach ($catMap as $cat => $kinds) {
                foreach ($kinds as $k) $kindToCat[$k] = $cat;
            }
            $counts = [
                'all' => (int)$pdo->query("SELECT COUNT(*) FROM admin_notifications")->fetchColumn(),
                'unread' => 0,
                'players' => 0, 'teams' => 0, 'tournaments' => 0,
                'matches' => 0, 'venues_officials' => 0, 'community' => 0, 'system' => 0
            ];
            foreach ($pdo->query("SELECT kind, COUNT(*) AS cnt FROM admin_notifications WHERE is_read = 0 GROUP BY kind") as $cr) {
                $cnt = (int)$cr['cnt'];
                $counts['unread'] += $cnt;
                $catKey = $kindToCat[$cr['kind']] ?? 'system';
                $counts[$catKey] += $cnt;
            }

            $where = [];
            $params = [];
            if ($category !== 'all' && isset($catMap[$category])) {
                $kinds = $catMap[$category];
                $where[] = 'kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')';
                $params = array_merge($params, $kinds);
            }
            if ($unreadOnly) {
                $where[] = 'is_read = 0';
            }
            if ($q !== '') {
                $like = '%' . $q . '%';
                $where[] = '(title LIKE ? OR message LIKE ? OR kind LIKE ? OR CAST(COALESCE(ref_id, 0) AS CHAR) LIKE ?)';
                array_push($params, $like, $like, $like, $like);
            }
            $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
            $st = $pdo->prepare("SELECT id, kind, ref_id, title, message, is_read, created_at FROM admin_notifications $whereSql ORDER BY id DESC LIMIT $limit");
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "unread" => $counts['unread'],
                "total" => $counts['all'],
                "counts" => $counts,
                "data" => $rows
            ]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'mark_admin_notifications_read':
        try {
            if (function_exists('cricEnsureNotificationTables')) cricEnsureNotificationTables($pdo);
            $catMap = function_exists('cricAdminNotificationCategoryMap') ? cricAdminNotificationCategoryMap() : [];
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $notifId = isset($data['id']) ? (int)$data['id'] : 0;
            $category = strtolower(trim((string)($data['category'] ?? 'all')));
            if ($notifId > 0) {
                $st = $pdo->prepare("UPDATE admin_notifications SET is_read = 1 WHERE id = ?");
                $st->execute([$notifId]);
            } elseif ($category !== 'all' && isset($catMap[$category])) {
                $kinds = $catMap[$category];
                $ph = implode(',', array_fill(0, count($kinds), '?'));
                $pdo->prepare("UPDATE admin_notifications SET is_read = 1 WHERE is_read = 0 AND kind IN ($ph)")->execute($kinds);
            } else {
                $pdo->exec("UPDATE admin_notifications SET is_read = 1 WHERE is_read = 0");
            }
            $unread = (int)$pdo->query("SELECT COUNT(*) FROM admin_notifications WHERE is_read = 0")->fetchColumn();
            echo json_encode(["status" => "success", "unread" => $unread]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'clear_admin_notifications':
        try {
            if (function_exists('cricEnsureNotificationTables')) cricEnsureNotificationTables($pdo);
            $data = adminPostData();
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $mode = strtolower(trim((string)($data['mode'] ?? 'read')));
            if ($id > 0) {
                $pdo->prepare("DELETE FROM admin_notifications WHERE id = ?")->execute([$id]);
            } elseif ($mode === 'all') {
                $pdo->exec("DELETE FROM admin_notifications");
            } else {
                $pdo->exec("DELETE FROM admin_notifications WHERE is_read = 1");
            }
            $unread = (int)$pdo->query("SELECT COUNT(*) FROM admin_notifications WHERE is_read = 0")->fetchColumn();
            echo json_encode(["status" => "success", "unread" => $unread]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'global_search':
        try {
            $q = trim((string)($_GET['q'] ?? ''));
            if ($q === '') {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $like = '%' . $q . '%';
            $results = [];

            $userIdParsed = preg_match('/^(?:CD-?(?:P|SC|UM|CM))?0*([1-9]\d*)$/i', $q, $um) ? (int)$um[1] : 0;
            $uSt = $pdo->prepare("SELECT id, name, mobile, role, city FROM users WHERE name LIKE ? OR mobile LIKE ? OR COALESCE(email,'') LIKE ? OR id = ? ORDER BY (id = ?) DESC, id DESC LIMIT 6");
            $uSt->execute([$like, $like, $like, $userIdParsed, $userIdParsed]);
            foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $u) {
                $code = adminEntityCode('CD-P', $u['id'], 4);
                $results[] = [
                    'type' => 'user',
                    'id' => (int)$u['id'],
                    'unique_id' => $code,
                    'title' => $u['name'],
                    'subtitle' => implode(' · ', array_filter([$u['role'], $u['mobile'], $u['city']]))
                ];
            }

            $teamIdParsed = preg_match('/^(?:CD-?TM)?0*([1-9]\d*)$/i', $q, $tm) ? (int)$tm[1] : 0;
            $tSt = $pdo->prepare("SELECT id, name, captain, city FROM teams WHERE status='active' AND (name LIKE ? OR COALESCE(captain,'') LIKE ? OR id = ?) ORDER BY (id = ?) DESC, id DESC LIMIT 6");
            $tSt->execute([$like, $like, $teamIdParsed, $teamIdParsed]);
            foreach ($tSt->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $code = adminEntityCode('CD-TM', $t['id'], 4);
                $results[] = [
                    'type' => 'team',
                    'id' => (int)$t['id'],
                    'unique_id' => $code,
                    'title' => $t['name'],
                    'subtitle' => implode(' · ', array_filter([$t['captain'] ? 'Capt: ' . $t['captain'] : '', $t['city']]))
                ];
            }

            $matchIdParsed = preg_match('/^(?:CD-?M)?0*([1-9]\d*)$/i', $q, $mm) ? (int)$mm[1] : 0;
            $mSt = $pdo->prepare("SELECT id, title, team1, team2, venue, status FROM matches WHERE title LIKE ? OR team1 LIKE ? OR team2 LIKE ? OR COALESCE(venue,'') LIKE ? OR id = ? ORDER BY (id = ?) DESC, id DESC LIMIT 6");
            $mSt->execute([$like, $like, $like, $like, $matchIdParsed, $matchIdParsed]);
            foreach ($mSt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $code = adminEntityCode('CD-M', $m['id'], 5);
                $results[] = [
                    'type' => 'match',
                    'id' => (int)$m['id'],
                    'unique_id' => $code,
                    'title' => $m['title'] ?: ($m['team1'] . ' vs ' . $m['team2']),
                    'subtitle' => implode(' · ', array_filter([$m['team1'] . ' vs ' . $m['team2'], $m['status']]))
                ];
            }

            $tournIdParsed = preg_match('/^(?:CD-?T)?0*([1-9]\d*)$/i', $q, $trm) ? (int)$trm[1] : 0;
            $trSt = $pdo->prepare("SELECT id, name, status FROM tournaments WHERE name LIKE ? OR id = ? ORDER BY (id = ?) DESC, id DESC LIMIT 6");
            $trSt->execute([$like, $tournIdParsed, $tournIdParsed]);
            foreach ($trSt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $code = adminEntityCode('CD-T', $tr['id'], 4);
                $results[] = [
                    'type' => 'tournament',
                    'id' => (int)$tr['id'],
                    'unique_id' => $code,
                    'title' => $tr['name'],
                    'subtitle' => 'Tournament · ' . $tr['status']
                ];
            }

            $groundIdParsed = preg_match('/^(?:CD-?G)?0*([1-9]\d*)$/i', $q, $gm) ? (int)$gm[1] : 0;
            $gSt = $pdo->prepare("SELECT id, name, city, area, status FROM grounds WHERE name LIKE ? OR COALESCE(city,'') LIKE ? OR COALESCE(area,'') LIKE ? OR id = ? ORDER BY (id = ?) DESC, id DESC LIMIT 6");
            $gSt->execute([$like, $like, $like, $groundIdParsed, $groundIdParsed]);
            foreach ($gSt->fetchAll(PDO::FETCH_ASSOC) as $g) {
                $code = adminEntityCode('CD-G', $g['id'], 4);
                $results[] = [
                    'type' => 'venue',
                    'id' => (int)$g['id'],
                    'unique_id' => $code,
                    'title' => $g['name'],
                    'subtitle' => implode(' · ', array_filter([$g['area'], $g['city'], $g['status']]))
                ];
            }

            if (adminTableExists($pdo, 'series')) {
                $seriesIdParsed = preg_match('/^(?:CD-?SR)?0*([1-9]\d*)$/i', $q, $srm) ? (int)$srm[1] : 0;
                $srSt = $pdo->prepare("SELECT id, name, team1, team2, status FROM series WHERE name LIKE ? OR COALESCE(team1,'') LIKE ? OR COALESCE(team2,'') LIKE ? OR id = ? ORDER BY (id = ?) DESC, id DESC LIMIT 6");
                $srSt->execute([$like, $like, $like, $seriesIdParsed, $seriesIdParsed]);
                foreach ($srSt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                    $code = adminEntityCode('CD-SR', $sr['id'], 4);
                    $results[] = [
                        'type' => 'series',
                        'id' => (int)$sr['id'],
                        'unique_id' => $code,
                        'title' => $sr['name'],
                        'subtitle' => implode(' · ', array_filter([trim(($sr['team1'] ?? '') . ' vs ' . ($sr['team2'] ?? ''), ' vs'), $sr['status']]))
                    ];
                }
            }

            echo json_encode(["status" => "success", "data" => $results]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Community, Highlights, Challenges & Chat Moderation ──
    case 'list_community_posts':
        try {
            if (!adminTableExists($pdo, 'community_posts')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT p.id, p.user_id, p.kind, p.title, p.body, p.city, p.created_at,
                u.name AS author_name, u.mobile AS author_mobile,
                (SELECT COUNT(*) FROM community_comments c WHERE c.post_id = p.id) AS comment_count,
                (SELECT COUNT(*) FROM community_likes l WHERE l.post_id = p.id) AS like_count
                FROM community_posts p
                LEFT JOIN users u ON u.id = p.user_id
                ORDER BY p.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['author_code'] = adminEntityCode('CD-P', $r['user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_community_comments':
        try {
            if (!adminTableExists($pdo, 'community_comments')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $postId = (int)($_GET['post_id'] ?? 0);
            $sql = "SELECT c.id, c.post_id, c.user_id, c.body, c.created_at,
                u.name AS author_name, p.title AS post_title, p.kind AS post_kind
                FROM community_comments c
                LEFT JOIN users u ON u.id = c.user_id
                LEFT JOIN community_posts p ON p.id = c.post_id";
            if ($postId > 0) {
                $st = $pdo->prepare($sql . " WHERE c.post_id = ? ORDER BY c.id DESC LIMIT 200");
                $st->execute([$postId]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $rows = $pdo->query($sql . " ORDER BY c.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            }
            foreach ($rows as &$r) {
                $r['author_code'] = adminEntityCode('CD-P', $r['user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_community_post':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'community_posts')) {
                echo json_encode(["status" => "error", "message" => "Invalid post ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'community_posts', $id, 'community_post', 'body', '', $authAdminUser['id'] ?? null, function ($pdo, $pid) {
                $cm = [];
                if (adminTableExists($pdo, 'community_comments')) {
                    $s = $pdo->prepare("SELECT * FROM community_comments WHERE post_id = ?");
                    $s->execute([$pid]);
                    $cm = $s->fetchAll(PDO::FETCH_ASSOC);
                    $pdo->prepare("DELETE FROM community_comments WHERE post_id = ?")->execute([$pid]);
                }
                return ['comments' => $cm];
            });
            logAdminAction($pdo, "Deleted Community Post #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_community_comment':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'community_comments')) {
                echo json_encode(["status" => "error", "message" => "Invalid comment ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'community_comments', $id, 'community_comment', 'body', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Community Comment #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_highlight_comments':
        try {
            if (!adminTableExists($pdo, 'community_highlight_comments')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT hc.id, hc.highlight_key, hc.user_id, hc.body, hc.created_at, u.name AS author_name
                FROM community_highlight_comments hc
                LEFT JOIN users u ON u.id = hc.user_id
                ORDER BY hc.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['author_code'] = adminEntityCode('CD-P', $r['user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_highlight_comment':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'community_highlight_comments')) {
                echo json_encode(["status" => "error", "message" => "Invalid highlight comment ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'community_highlight_comments', $id, 'highlight_comment', 'body', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Highlight Comment #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_opponent_challenges':
        try {
            if (!adminTableExists($pdo, 'opponent_challenges')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT c.*, u.name AS host_name
                FROM opponent_challenges c
                LEFT JOIN users u ON u.id = c.user_id
                ORDER BY c.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['host_code'] = adminEntityCode('CD-P', $r['user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_opponent_challenge_status':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $status = strtolower(trim((string)($data['status'] ?? 'closed')));
            if ($id < 1 || !in_array($status, ['open', 'matched', 'closed'], true) || !adminTableExists($pdo, 'opponent_challenges')) {
                echo json_encode(["status" => "error", "message" => "Invalid challenge update."]);
                break;
            }
            $pdo->prepare("UPDATE opponent_challenges SET status = ? WHERE id = ?")->execute([$status, $id]);
            logAdminAction($pdo, "Updated Opponent Challenge #$id status to '$status'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_opponent_challenge':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'opponent_challenges')) {
                echo json_encode(["status" => "error", "message" => "Invalid challenge ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'opponent_challenges', $id, 'challenge', 'team_name', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Opponent Challenge #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_community_messages':
        try {
            if (!adminTableExists($pdo, 'community_messages')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT m.id, m.sender_id, m.recipient_id, m.body, m.created_at,
                us.name AS sender_name, ur.name AS recipient_name
                FROM community_messages m
                LEFT JOIN users us ON us.id = m.sender_id
                LEFT JOIN users ur ON ur.id = m.recipient_id
                ORDER BY m.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['sender_code'] = adminEntityCode('CD-P', $r['sender_id'] ?? 0, 4);
                $r['recipient_code'] = adminEntityCode('CD-P', $r['recipient_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_community_message':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'community_messages')) {
                echo json_encode(["status" => "error", "message" => "Invalid message ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'community_messages', $id, 'message', 'body', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Community DM #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Series Hub Management ──
    case 'list_series':
        try {
            if (!adminTableExists($pdo, 'series')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT s.*, u.name AS creator_name,
                (SELECT COUNT(*) FROM matches m WHERE m.series_id = s.id) AS linked_matches
                FROM series s
                LEFT JOIN users u ON u.id = s.created_by
                ORDER BY s.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['series_code'] = adminEntityCode('CD-SR', $r['id'], 4);
                $r['creator_code'] = !empty($r['created_by']) ? adminEntityCode('CD-P', $r['created_by'], 4) : '';
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_series':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            if ($id < 1 || $name === '' || !adminTableExists($pdo, 'series')) {
                echo json_encode(["status" => "error", "message" => "Valid series ID and name required."]);
                break;
            }
            $team1 = trim((string)($data['team1'] ?? ''));
            $team2 = trim((string)($data['team2'] ?? ''));
            $totalMatches = max(1, (int)($data['total_matches'] ?? 3));
            $overs = max(1, (int)($data['overs'] ?? 20));
            $format = trim((string)($data['format'] ?? 'Bilateral')) ?: 'Bilateral';
            $visibility = in_array(strtolower((string)($data['visibility'] ?? 'public')), ['public', 'private'], true)
                ? strtolower((string)$data['visibility']) : 'public';
            $city = trim((string)($data['city'] ?? ''));
            $venue = trim((string)($data['venue'] ?? ''));
            $status = in_array(strtolower((string)($data['status'] ?? 'active')), ['active', 'completed', 'cancelled', 'archived'], true)
                ? strtolower((string)$data['status']) : 'active';

            $stmt = $pdo->prepare("UPDATE series SET name = ?, team1 = ?, team2 = ?, total_matches = ?, overs = ?, format = ?, visibility = ?, city = ?, venue = ?, status = ? WHERE id = ?");
            $stmt->execute([$name, $team1 ?: null, $team2 ?: null, $totalMatches, $overs, $format, $visibility, $city ?: null, $venue ?: null, $status, $id]);
            logAdminAction($pdo, "Edited Series #$id ($name)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_series':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'series')) {
                echo json_encode(["status" => "error", "message" => "Invalid series ID."]);
                break;
            }
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $stS = $pdo->prepare("SELECT * FROM series WHERE id = ? LIMIT 1");
            $stS->execute([$id]);
            $sRow = $stS->fetch(PDO::FETCH_ASSOC);
            $stM = $pdo->prepare("SELECT id FROM matches WHERE series_id = ?");
            $stM->execute([$id]);
            $matchIds = $stM->fetchAll(PDO::FETCH_COLUMN);

            $pdo->beginTransaction();
            if ($sRow && function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'series', $id, $sRow['name'] ?? ("Series #$id"), [
                    'series' => $sRow,
                    'match_ids' => $matchIds
                ], $authAdminUser['id'] ?? null, 'admin', 'deleted', adminEntityCode('CD-S', $id, 4));
            }
            $pdo->prepare("UPDATE matches SET series_id = NULL WHERE series_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM series WHERE id = ?")->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Series #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Cricket Officials, Opportunities (Gigs) & Reviews Moderation ──
    case 'list_cricket_officials':
        try {
            if (!adminTableExists($pdo, 'cricket_role_profiles')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT cp.user_id, cp.role, cp.status, cp.service_location, cp.experience, cp.availability,
                cp.fees, cp.fees_per_match, cp.fees_per_day, cp.experience_years, cp.qualification, cp.review_note, cp.submitted_at,
                u.name, u.mobile
                FROM cricket_role_profiles cp
                JOIN users u ON u.id = cp.user_id
                ORDER BY cp.submitted_at DESC LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['official_code'] = adminEntityCode(adminOfficialPrefix($r['role']), $r['user_id'], 4);
                $r['cricket_id'] = adminEntityCode('CD-P', $r['user_id'], 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_cricket_official':
        try {
            $data = adminPostData();
            $uid = (int)($data['user_id'] ?? 0);
            $role = strtolower(trim((string)($data['role'] ?? '')));
            $status = strtolower(trim((string)($data['status'] ?? '')));
            $note = mb_substr(trim((string)($data['review_note'] ?? '')), 0, 400);
            if ($uid < 1 || !in_array($role, ['scorer', 'umpire', 'commentator'], true)
                || !in_array($status, ['approved', 'pending', 'changes_requested'], true)
                || !adminTableExists($pdo, 'cricket_role_profiles')) {
                echo json_encode(["status" => "error", "message" => "Invalid official update parameters."]);
                break;
            }
            $pdo->prepare("UPDATE cricket_role_profiles SET status = ?, review_note = ?, reviewed_at = NOW(), reviewed_by = ? WHERE user_id = ? AND role = ?")
                ->execute([$status, $note !== '' ? $note : null, (int)$authAdminUser['id'], $uid, $role]);
            logAdminAction($pdo, "Updated Official User #$uid ($role) status to '$status'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_cricket_official':
        try {
            $data = adminPostData();
            $uid = (int)($data['user_id'] ?? 0);
            $role = strtolower(trim((string)($data['role'] ?? '')));
            if ($uid < 1 || !in_array($role, ['scorer', 'umpire', 'commentator'], true) || !adminTableExists($pdo, 'cricket_role_profiles')) {
                echo json_encode(["status" => "error", "message" => "Invalid official profile."]);
                break;
            }
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $stO = $pdo->prepare("SELECT cp.*, u.name AS user_name FROM cricket_role_profiles cp LEFT JOIN users u ON u.id = cp.user_id WHERE cp.user_id = ? AND cp.role = ? LIMIT 1");
            $stO->execute([$uid, $role]);
            $oRow = $stO->fetch(PDO::FETCH_ASSOC);
            if ($oRow && function_exists('cricSnapshotForRecovery')) {
                $oTitle = trim(($oRow['user_name'] ?? "User #$uid") . " ($role)");
                unset($oRow['user_name']);
                cricSnapshotForRecovery($pdo, 'official', $uid, $oTitle, ['row' => $oRow], $authAdminUser['id'] ?? null, 'admin', 'deleted', adminEntityCode(adminOfficialPrefix($role), $uid, 4));
            }
            $pdo->prepare("DELETE FROM cricket_role_profiles WHERE user_id = ? AND role = ?")->execute([$uid, $role]);
            logAdminAction($pdo, "Deleted Official profile for User #$uid ($role)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_official_opportunities':
        try {
            if (!adminTableExists($pdo, 'official_opportunities')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $hasApps = adminTableExists($pdo, 'official_opportunity_applications');
            $appSelect = $hasApps ? "(SELECT COUNT(*) FROM official_opportunity_applications a WHERE a.opportunity_id = o.id) AS app_count" : "0 AS app_count";
            $rows = $pdo->query("SELECT o.*, u.name AS poster_name, $appSelect
                FROM official_opportunities o
                LEFT JOIN users u ON u.id = o.posted_by
                ORDER BY o.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['poster_code'] = adminEntityCode('CD-P', $r['posted_by'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_official_opportunity':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $status = strtolower(trim((string)($data['status'] ?? 'closed')));
            if ($id < 1 || !in_array($status, ['open', 'closed'], true) || !adminTableExists($pdo, 'official_opportunities')) {
                echo json_encode(["status" => "error", "message" => "Invalid gig update."]);
                break;
            }
            $pdo->prepare("UPDATE official_opportunities SET status = ? WHERE id = ?")->execute([$status, $id]);
            logAdminAction($pdo, "Updated Official Gig #$id status to '$status'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_official_opportunity':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'official_opportunities')) {
                echo json_encode(["status" => "error", "message" => "Invalid gig ID."]);
                break;
            }
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $pdo->beginTransaction();
            adminSnapshotRowAndDelete($pdo, 'official_opportunities', $id, 'official_gig', 'title', '', $authAdminUser['id'] ?? null, function ($pdo, $oid) {
                $apps = [];
                if (adminTableExists($pdo, 'official_opportunity_applications')) {
                    $sa = $pdo->prepare("SELECT * FROM official_opportunity_applications WHERE opportunity_id = ?");
                    $sa->execute([$oid]);
                    $apps = $sa->fetchAll(PDO::FETCH_ASSOC);
                    $pdo->prepare("DELETE FROM official_opportunity_applications WHERE opportunity_id = ?")->execute([$oid]);
                }
                return ['applications' => $apps];
            });
            $pdo->commit();
            logAdminAction($pdo, "Deleted Official Gig #$id (saved to Recovery Vault)");
            echo json_encode(["status" => "success"]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_official_reviews':
        try {
            if (!adminTableExists($pdo, 'official_reviews')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT r.*, uo.name AS official_name, ur.name AS reviewer_display
                FROM official_reviews r
                LEFT JOIN users uo ON uo.id = r.official_user_id
                LEFT JOIN users ur ON ur.id = r.reviewer_user_id
                ORDER BY r.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['official_code'] = adminEntityCode('CD-P', $r['official_user_id'] ?? 0, 4);
                $r['reviewer_code'] = adminEntityCode('CD-P', $r['reviewer_user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_official_review':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'official_reviews')) {
                echo json_encode(["status" => "error", "message" => "Invalid review ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'official_reviews', $id, 'official_review', 'comment', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Official Review #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Ground Bookings & Reviews Moderation ──
    case 'list_ground_bookings':
        try {
            if (!adminTableExists($pdo, 'ground_bookings')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $rows = $pdo->query("SELECT gb.*, g.name AS ground_name, g.city AS ground_city, u.name AS user_name
                FROM ground_bookings gb
                LEFT JOIN grounds g ON g.id = gb.ground_id
                LEFT JOIN users u ON u.id = gb.user_id
                ORDER BY gb.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['ground_code'] = adminEntityCode('CD-G', $r['ground_id'] ?? 0, 4);
                $r['user_code'] = adminEntityCode('CD-P', $r['user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'update_ground_booking':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            $status = strtolower(trim((string)($data['status'] ?? '')));
            if ($id < 1 || !in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true) || !adminTableExists($pdo, 'ground_bookings')) {
                echo json_encode(["status" => "error", "message" => "Invalid ground booking update."]);
                break;
            }
            if ($status === 'approved') {
                $bkQ = $pdo->prepare("SELECT id, ground_id, booking_date, slot FROM ground_bookings WHERE id = ? LIMIT 1");
                $bkQ->execute([$id]);
                $bkRow = $bkQ->fetch(PDO::FETCH_ASSOC);
                if (!$bkRow) {
                    echo json_encode(["status" => "error", "message" => "Ground booking not found."]);
                    break;
                }
                $slotVal = strtolower(trim((string)($bkRow['slot'] ?? '')));
                $confQ = $pdo->prepare("SELECT id, slot FROM ground_bookings
                    WHERE ground_id = ? AND booking_date = ? AND id <> ? AND status = 'approved'
                    AND (slot = ? OR slot = 'full_day' OR ? = 'full_day') LIMIT 1");
                $confQ->execute([(int)$bkRow['ground_id'], $bkRow['booking_date'], $id, $slotVal, $slotVal]);
                if ($confRow = $confQ->fetch(PDO::FETCH_ASSOC)) {
                    echo json_encode(["status" => "error", "message" => "Booking conflict: ground is already approved on {$bkRow['booking_date']} ({$confRow['slot']})."]);
                    break;
                }
            }
            $pdo->prepare("UPDATE ground_bookings SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")
                ->execute([$status, (int)$authAdminUser['id'], $id]);
            logAdminAction($pdo, "Updated Ground Booking #$id status to '$status'");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_ground_booking':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'ground_bookings')) {
                echo json_encode(["status" => "error", "message" => "Invalid ground booking ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'ground_bookings', $id, 'ground_booking', 'team_name', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Ground Booking #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_ground_reviews':
        try {
            if (!adminTableExists($pdo, 'ground_reviews')) {
                echo json_encode(["status" => "success", "data" => []]);
                break;
            }
            $hasPhotos = adminTableExists($pdo, 'ground_review_photos');
            $photoSql = $hasPhotos ? "(SELECT COUNT(*) FROM ground_review_photos gp WHERE gp.review_id = gr.id) AS photo_count" : "0 AS photo_count";
            $rows = $pdo->query("SELECT gr.*, g.name AS ground_name, u.name AS user_name, $photoSql
                FROM ground_reviews gr
                LEFT JOIN grounds g ON g.id = gr.ground_id
                LEFT JOIN users u ON u.id = gr.user_id
                ORDER BY gr.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['ground_code'] = adminEntityCode('CD-G', $r['ground_id'] ?? 0, 4);
                $r['user_code'] = adminEntityCode('CD-P', $r['user_id'] ?? 0, 4);
            }
            unset($r);
            echo json_encode(["status" => "success", "data" => $rows]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_ground_review':
        try {
            $data = adminPostData();
            $id = (int)($data['id'] ?? 0);
            if ($id < 1 || !adminTableExists($pdo, 'ground_reviews')) {
                echo json_encode(["status" => "error", "message" => "Invalid ground review ID."]);
                break;
            }
            adminSnapshotRowAndDelete($pdo, 'ground_reviews', $id, 'ground_review', 'comment', '', $authAdminUser['id'] ?? null);
            logAdminAction($pdo, "Deleted Ground Review #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Team 360° Inspector & Squad Controls ──
    case 'get_team_full_overview':
        try {
            $tid = (int)($_GET['id'] ?? 0);
            if ($tid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid team ID."]);
                break;
            }
            $st = $pdo->prepare("SELECT t.*, u.name AS owner_name, u.mobile AS owner_mobile
                FROM teams t LEFT JOIN users u ON u.id = t.owner_id WHERE t.id = ? LIMIT 1");
            $st->execute([$tid]);
            $team = $st->fetch(PDO::FETCH_ASSOC);
            if (!$team) {
                echo json_encode(["status" => "error", "message" => "Team not found."]);
                break;
            }
            $team['team_code'] = adminEntityCode('CD-TM', $tid, 4);
            $team['owner_code'] = !empty($team['owner_id']) ? adminEntityCode('CD-P', $team['owner_id'], 4) : '';

            $sqSt = $pdo->prepare("SELECT tp.team_id, tp.player_id, tp.is_captain, tp.is_vice_captain, tp.is_bench, tp.role, tp.status,
                u.name, u.mobile, u.cricket_role, u.batting_style, u.bowling_style, u.profile_image, u.city
                FROM team_players tp LEFT JOIN users u ON u.id = tp.player_id
                WHERE tp.team_id = ? ORDER BY tp.is_captain DESC, tp.is_vice_captain DESC, tp.is_bench ASC, u.name ASC");
            $sqSt->execute([$tid]);
            $squad = $sqSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($squad as &$sp) {
                $sp['player_code'] = adminEntityCode('CD-P', $sp['player_id'] ?? 0, 4);
            }
            unset($sp);

            $joinReqs = [];
            if (adminTableExists($pdo, 'team_join_requests')) {
                $jrSt = $pdo->prepare("SELECT r.id, r.team_id, r.player_id, r.status, r.requested_at, u.name, u.mobile, u.cricket_role, u.profile_image
                    FROM team_join_requests r LEFT JOIN users u ON u.id = r.player_id
                    WHERE r.team_id = ? ORDER BY FIELD(r.status, 'pending', 'approved', 'rejected'), r.id DESC LIMIT 80");
                $jrSt->execute([$tid]);
                $joinReqs = $jrSt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($joinReqs as &$jr) {
                    $jr['player_code'] = adminEntityCode('CD-P', $jr['player_id'] ?? 0, 4);
                }
                unset($jr);
            }

            $tNameLower = mb_strtolower(trim((string)($team['name'] ?? '')), 'UTF-8');
            $mSt = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time, m.is_finalized, m.tournament_id,
                tr.name AS tournament_name
                FROM matches m LEFT JOIN tournaments tr ON tr.id = m.tournament_id
                WHERE LOWER(TRIM(m.team1)) = ? OR LOWER(TRIM(m.team2)) = ?
                ORDER BY m.id DESC LIMIT 120");
            $mSt->execute([$tNameLower, $tNameLower]);
            $matches = $mSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$m) {
                $m['match_code'] = adminEntityCode('CD-M', $m['id'], 5);
            }
            unset($m);

            $tournaments = [];
            if (adminTableExists($pdo, 'tournament_teams')) {
                $ttSt = $pdo->prepare("SELECT tt.tournament_id, tt.status AS entry_status, tt.group_name, tt.squad_locked,
                    tt.manual_points, tt.manual_nrr, tt.adjustment_note, tr.name, tr.status AS tournament_status, tr.format, tr.overs
                    FROM tournament_teams tt JOIN tournaments tr ON tr.id = tt.tournament_id
                    WHERE tt.team_id = ? ORDER BY tt.tournament_id DESC LIMIT 80");
                $ttSt->execute([$tid]);
                $tournaments = $ttSt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($tournaments as &$tr) {
                    $tr['tournament_code'] = adminEntityCode('CD-T', $tr['tournament_id'], 4);
                }
                unset($tr);
            }

            echo json_encode([
                "status" => "success",
                "data" => [
                    "team" => $team,
                    "squad" => $squad,
                    "join_requests" => $joinReqs,
                    "matches" => $matches,
                    "tournaments" => $tournaments
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'admin_team_member_action':
        try {
            $data = adminPostData();
            $teamId = (int)($data['team_id'] ?? 0);
            $playerId = (int)($data['player_id'] ?? 0);
            $reqId = (int)($data['request_id'] ?? 0);
            $sub = strtolower(trim((string)($data['sub_action'] ?? '')));
            if ($teamId < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid team ID."]);
                break;
            }
            if ($sub === 'approve_request' && $reqId > 0 && adminTableExists($pdo, 'team_join_requests')) {
                $st = $pdo->prepare("SELECT team_id, player_id FROM team_join_requests WHERE id = ? AND team_id = ? LIMIT 1");
                $st->execute([$reqId, $teamId]);
                $rq = $st->fetch(PDO::FETCH_ASSOC);
                if ($rq) {
                    $pdo->prepare("UPDATE team_join_requests SET status = 'approved', decided_by = ?, decided_at = NOW() WHERE id = ?")
                        ->execute([$authAdminUser['id'] ?? null, $reqId]);
                    $pdo->prepare("INSERT INTO team_players (team_id, player_id, status) VALUES (?, ?, 'approved') ON DUPLICATE KEY UPDATE status = 'approved'")
                        ->execute([$teamId, (int)$rq['player_id']]);
                    if (function_exists('cricNotifyPlayerAddedToTeam')) {
                        cricNotifyPlayerAddedToTeam($pdo, $teamId, (int)$rq['player_id'], (int)($authAdminUser['id'] ?? 0), 'CricketDep Admin');
                    }
                    logAdminAction($pdo, "Approved join request #$reqId for Team #$teamId");
                }
            } elseif ($sub === 'reject_request' && $reqId > 0 && adminTableExists($pdo, 'team_join_requests')) {
                $pdo->prepare("UPDATE team_join_requests SET status = 'rejected', decided_by = ?, decided_at = NOW() WHERE id = ? AND team_id = ?")
                    ->execute([$authAdminUser['id'] ?? null, $reqId, $teamId]);
                logAdminAction($pdo, "Rejected join request #$reqId for Team #$teamId");
            } elseif ($sub === 'set_captain' && $playerId > 0) {
                $pdo->prepare("UPDATE team_players SET is_captain = 0 WHERE team_id = ?")->execute([$teamId]);
                $pdo->prepare("UPDATE team_players SET is_captain = 1 WHERE team_id = ? AND player_id = ?")->execute([$teamId, $playerId]);
                $pName = $pdo->prepare("SELECT name FROM users WHERE id = ? LIMIT 1");
                $pName->execute([$playerId]);
                if ($capName = $pName->fetchColumn()) {
                    $pdo->prepare("UPDATE teams SET captain = ? WHERE id = ?")->execute([$capName, $teamId]);
                }
                try {
                    $tmN = $pdo->prepare("SELECT name FROM teams WHERE id = ? LIMIT 1");
                    $tmN->execute([$teamId]);
                    $tmTitle = (string)($tmN->fetchColumn() ?: "Team #{$teamId}");
                    if (function_exists('cricNotifyInbox')) {
                        cricNotifyInbox($pdo, [$playerId], "team_added:{$teamId}:{$playerId}:captain", "You were appointed Captain of {$tmTitle}.", [
                            'reset_unread' => true,
                            'meta' => ['team_id' => $teamId]
                        ]);
                    }
                } catch (Throwable $ignore) {}
                logAdminAction($pdo, "Set Player #$playerId as Captain of Team #$teamId");
            } elseif ($sub === 'toggle_vc' && $playerId > 0) {
                $val = !empty($data['value']) ? 1 : 0;
                $pdo->prepare("UPDATE team_players SET is_vice_captain = ? WHERE team_id = ? AND player_id = ?")->execute([$val, $teamId, $playerId]);
                logAdminAction($pdo, "Updated Vice-Captain flag ($val) for Player #$playerId in Team #$teamId");
            } elseif ($sub === 'toggle_bench' && $playerId > 0) {
                $val = !empty($data['value']) ? 1 : 0;
                $pdo->prepare("UPDATE team_players SET is_bench = ? WHERE team_id = ? AND player_id = ?")->execute([$val, $teamId, $playerId]);
                logAdminAction($pdo, "Updated Bench flag ($val) for Player #$playerId in Team #$teamId");
            } elseif ($sub === 'remove_member' && $playerId > 0) {
                $pdo->prepare("DELETE FROM team_players WHERE team_id = ? AND player_id = ?")->execute([$teamId, $playerId]);
                logAdminAction($pdo, "Removed Player #$playerId from Team #$teamId");
            } else {
                echo json_encode(["status" => "error", "message" => "Unsupported squad action."]);
                break;
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Tournament 360° Inspector & Entry/Points Controls ──
    case 'get_tournament_full_overview':
        try {
            $tid = (int)($_GET['id'] ?? 0);
            if ($tid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid tournament ID."]);
                break;
            }
            $st = $pdo->prepare("SELECT t.*, u.name AS organizer_user_name, u.mobile AS organizer_user_mobile
                FROM tournaments t LEFT JOIN users u ON u.id = t.created_by WHERE t.id = ? LIMIT 1");
            $st->execute([$tid]);
            $tourn = $st->fetch(PDO::FETCH_ASSOC);
            if (!$tourn) {
                echo json_encode(["status" => "error", "message" => "Tournament not found."]);
                break;
            }
            $tourn['tournament_code'] = adminEntityCode('CD-T', $tid, 4);
            $tourn['organizer_code'] = !empty($tourn['created_by']) ? adminEntityCode('CD-P', $tourn['created_by'], 4) : '';

            $teams = [];
            if (adminTableExists($pdo, 'tournament_teams')) {
                $ttSt = $pdo->prepare("SELECT tt.tournament_id, tt.team_id, tt.status, tt.group_name, tt.squad_locked,
                    tt.manual_points, tt.manual_nrr, tt.adjustment_note, tt.registered_at,
                    tm.name, tm.captain, tm.logo, tm.city, tm.is_verified
                    FROM tournament_teams tt LEFT JOIN teams tm ON tm.id = tt.team_id
                    WHERE tt.tournament_id = ? ORDER BY FIELD(tt.status, 'pending', 'approved', 'rejected'), tt.group_name ASC, tm.name ASC");
                $ttSt->execute([$tid]);
                $teams = $ttSt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($teams as &$tm) {
                    $tm['team_code'] = adminEntityCode('CD-TM', $tm['team_id'] ?? 0, 4);
                }
                unset($tm);
            }

            $mSt = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.start_time, m.status, m.winner, m.is_finalized,
                m.stage, m.round_name, m.group_name, m.primary_scorer_id, u.name AS scorer_name
                FROM matches m LEFT JOIN users u ON u.id = m.primary_scorer_id
                WHERE m.tournament_id = ? ORDER BY m.match_order ASC, m.id DESC");
            $mSt->execute([$tid]);
            $matches = $mSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$m) {
                $m['match_code'] = adminEntityCode('CD-M', $m['id'], 5);
            }
            unset($m);

            $roles = [];
            if (adminTableExists($pdo, 'tournament_roles')) {
                $rSt = $pdo->prepare("SELECT tr.id, tr.tournament_id, tr.user_id, tr.roles, u.name, u.mobile
                    FROM tournament_roles tr LEFT JOIN users u ON u.id = tr.user_id WHERE tr.tournament_id = ? ORDER BY tr.id DESC");
                $rSt->execute([$tid]);
                $roles = $rSt->fetchAll(PDO::FETCH_ASSOC);
            }

            $awards = [];
            if (adminTableExists($pdo, 'tournament_awards')) {
                $aSt = $pdo->prepare("SELECT * FROM tournament_awards WHERE tournament_id = ? ORDER BY id DESC");
                $aSt->execute([$tid]);
                $awards = $aSt->fetchAll(PDO::FETCH_ASSOC);
            }

            $announcements = [];
            if (adminTableExists($pdo, 'tournament_announcements')) {
                $anSt = $pdo->prepare("SELECT * FROM tournament_announcements WHERE tournament_id = ? ORDER BY pinned DESC, id DESC LIMIT 30");
                $anSt->execute([$tid]);
                $announcements = $anSt->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                "status" => "success",
                "data" => [
                    "tournament" => $tourn,
                    "teams" => $teams,
                    "matches" => $matches,
                    "roles" => $roles,
                    "awards" => $awards,
                    "announcements" => $announcements
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'admin_tournament_team_action':
        try {
            $data = adminPostData();
            $tid = (int)($data['tournament_id'] ?? 0);
            $teamId = (int)($data['team_id'] ?? 0);
            $sub = strtolower(trim((string)($data['sub_action'] ?? '')));
            if ($tid < 1 || $teamId < 1 || !adminTableExists($pdo, 'tournament_teams')) {
                echo json_encode(["status" => "error", "message" => "Invalid tournament/team ID."]);
                break;
            }
            if ($sub === 'approve') {
                $pdo->prepare("UPDATE tournament_teams SET status = 'approved' WHERE tournament_id = ? AND team_id = ?")->execute([$tid, $teamId]);
                logAdminAction($pdo, "Approved Team #$teamId in Tournament #$tid");
            } elseif ($sub === 'reject') {
                $pdo->prepare("UPDATE tournament_teams SET status = 'rejected' WHERE tournament_id = ? AND team_id = ?")->execute([$tid, $teamId]);
                logAdminAction($pdo, "Rejected Team #$teamId in Tournament #$tid");
            } elseif ($sub === 'remove') {
                $pdo->prepare("DELETE FROM tournament_teams WHERE tournament_id = ? AND team_id = ?")->execute([$tid, $teamId]);
                logAdminAction($pdo, "Removed Team #$teamId from Tournament #$tid");
            } elseif ($sub === 'update') {
                $sets = [];
                $vals = [];
                if (array_key_exists('group_name', $data)) {
                    $sets[] = "`group_name` = ?";
                    $vals[] = trim((string)$data['group_name']) ?: 'Group A';
                }
                if (array_key_exists('squad_locked', $data)) {
                    $sets[] = "`squad_locked` = ?";
                    $vals[] = !empty($data['squad_locked']) ? 1 : 0;
                }
                if (array_key_exists('manual_points', $data)) {
                    $sets[] = "`manual_points` = ?";
                    $vals[] = (int)$data['manual_points'];
                }
                if (array_key_exists('manual_nrr', $data)) {
                    $sets[] = "`manual_nrr` = ?";
                    $vals[] = (float)$data['manual_nrr'];
                }
                if (array_key_exists('adjustment_note', $data)) {
                    $sets[] = "`adjustment_note` = ?";
                    $vals[] = trim((string)$data['adjustment_note']);
                }
                if ($sets) {
                    $vals[] = $tid;
                    $vals[] = $teamId;
                    $pdo->prepare("UPDATE tournament_teams SET " . implode(', ', $sets) . " WHERE tournament_id = ? AND team_id = ?")->execute($vals);
                    logAdminAction($pdo, "Adjusted Team #$teamId in Tournament #$tid");
                }
            } else {
                echo json_encode(["status" => "error", "message" => "Unsupported tournament team action."]);
                break;
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Match Glitch Doctor & JSON Technical Repair ──
    case 'get_match_technical_details':
        try {
            $mid = (int)($_GET['id'] ?? 0);
            if ($mid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid match ID."]);
                break;
            }
            $st = $pdo->prepare("SELECT m.*, u_org.name AS organizer_name, u_sc.name AS scorer_name, u_um.name AS umpire_name, t.name AS tournament_name
                FROM matches m
                LEFT JOIN users u_org ON u_org.id = m.created_by
                LEFT JOIN users u_sc ON u_sc.id = m.primary_scorer_id
                LEFT JOIN users u_um ON u_um.id = m.umpire_user_id
                LEFT JOIN tournaments t ON t.id = m.tournament_id
                WHERE m.id = ? LIMIT 1");
            $st->execute([$mid]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            if (!$m) {
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }
            $m['match_code'] = adminEntityCode('CD-M', $mid, 5);
            $rawJson = (string)($m['match_data'] ?? '');
            $parsed = json_decode($rawJson, true);
            $jsonValid = ($rawJson !== '' && json_last_error() === JSON_ERROR_NONE && is_array($parsed));
            $jsonError = $rawJson === '' ? 'Empty match_data' : ($jsonValid ? '' : json_last_error_msg());

            $backups = [];
            if (adminTableExists($pdo, 'admin_recovery_vault')) {
                $bSt = $pdo->prepare("SELECT id, title, snapshot_kind, source, status, created_at FROM admin_recovery_vault WHERE entity_type = 'match' AND entity_id = ? ORDER BY id DESC LIMIT 15");
                $bSt->execute([$mid]);
                $backups = $bSt->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                "status" => "success",
                "data" => [
                    "match" => $m,
                    "json_valid" => $jsonValid,
                    "json_error" => $jsonError,
                    "parsed_summary" => $jsonValid ? [
                        "noOfOvers" => (int)($parsed['noOfOvers'] ?? 20),
                        "currentInning" => (int)($parsed['currentInning'] ?? 1),
                        "inn1" => $parsed['teamScoreboard'][0] ?? null,
                        "inn2" => $parsed['teamScoreboard'][1] ?? null,
                        "lineupCounts" => [
                            count($parsed['teamLineUp'][0] ?? []),
                            count($parsed['teamLineUp'][1] ?? [])
                        ]
                    ] : null,
                    "backups" => $backups
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_match_backup':
        try {
            $data = adminPostData();
            $mid = (int)($data['id'] ?? 0);
            if ($mid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid match ID."]);
                break;
            }
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $st = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
            $st->execute([$mid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }
            $title = trim((string)($row['title'] ?: (($row['team1'] ?? '') . ' vs ' . ($row['team2'] ?? ''))));
            $vaultId = function_exists('cricSnapshotForRecovery')
                ? cricSnapshotForRecovery($pdo, 'match', $mid, $title, ['match' => $row], $authAdminUser['id'] ?? null, 'admin_manual', 'backup', adminEntityCode('CD-M', $mid, 5))
                : 0;
            logAdminAction($pdo, "Created recovery backup #$vaultId for Match #$mid");
            echo json_encode(["status" => "success", "vault_id" => $vaultId]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'repair_match_technical':
        try {
            $data = adminPostData();
            $mid = (int)($data['id'] ?? 0);
            if ($mid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid match ID."]);
                break;
            }
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $st = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
            $st->execute([$mid]);
            $existing = $st->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }

            // Always snapshot before any technical repair
            $origTitle = trim((string)($existing['title'] ?: (($existing['team1'] ?? '') . ' vs ' . ($existing['team2'] ?? ''))));
            if (function_exists('cricSnapshotForRecovery')) {
                cricSnapshotForRecovery($pdo, 'match', $mid, $origTitle, ['match' => $existing], $authAdminUser['id'] ?? null, 'admin_repair', 'backup', adminEntityCode('CD-M', $mid, 5));
            }

            $status = trim((string)($data['status'] ?? $existing['status']));
            $winner = array_key_exists('winner', $data) ? (trim((string)$data['winner']) ?: null) : $existing['winner'];
            $isFinalized = array_key_exists('is_finalized', $data) ? (!empty($data['is_finalized']) ? 1 : 0) : (int)$existing['is_finalized'];
            $primaryScorerId = array_key_exists('primary_scorer_id', $data)
                ? ((int)$data['primary_scorer_id'] > 0 ? (int)$data['primary_scorer_id'] : null)
                : ($existing['primary_scorer_id'] ? (int)$existing['primary_scorer_id'] : null);
            $umpireUserId = array_key_exists('umpire_user_id', $data)
                ? ((int)$data['umpire_user_id'] > 0 ? (int)$data['umpire_user_id'] : null)
                : ($existing['umpire_user_id'] ? (int)$existing['umpire_user_id'] : null);

            $pdo->beginTransaction();

            // Safe career stats rollback if unlocking a finalized match
            if (!empty($data['rollback_stats']) && (int)$existing['is_finalized'] === 1 && $isFinalized === 0 && function_exists('cricRollbackDeletedMatchStats')) {
                cricRollbackDeletedMatchStats($pdo, $existing);
            }

            $rawInputJson = array_key_exists('raw_match_data', $data) ? trim((string)$data['raw_match_data']) : null;
            if ($rawInputJson !== null && $rawInputJson !== '') {
                $decoded = json_decode($rawInputJson, true);
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                    $pdo->rollBack();
                    echo json_encode(["status" => "error", "message" => "Raw match_data JSON syntax error: " . json_last_error_msg()]);
                    break;
                }
            } else {
                $decoded = json_decode((string)$existing['match_data'], true);
                if (!is_array($decoded)) {
                    $decoded = [];
                }
            }

            // Auto-heal essential keys in match_data
            $decoded['title'] = $decoded['title'] ?? $origTitle;
            $decoded['teams'] = (is_array($decoded['teams'] ?? null) && count($decoded['teams']) >= 2)
                ? $decoded['teams']
                : [$existing['team1'], $existing['team2']];
            $decoded['venue'] = $decoded['venue'] ?? $existing['venue'];
            $decoded['startTime'] = $decoded['startTime'] ?? $existing['start_time'];
            if (!empty($data['noOfOvers'])) {
                $decoded['noOfOvers'] = max(1, (int)$data['noOfOvers']);
            } elseif (empty($decoded['noOfOvers'])) {
                $decoded['noOfOvers'] = 20;
            }
            if (!is_array($decoded['teamLineUp'] ?? null) || count($decoded['teamLineUp']) < 2) {
                $decoded['teamLineUp'] = [[], []];
            }
            if (!is_array($decoded['teamScoreboard'] ?? null) || count($decoded['teamScoreboard']) < 2) {
                $decoded['teamScoreboard'] = [
                    ['totalRunScored' => 0, 'wicketFall' => 0, 'ballsPlayed' => 0, 'overs' => '0.0'],
                    ['totalRunScored' => 0, 'wicketFall' => 0, 'ballsPlayed' => 0, 'overs' => '0.0']
                ];
            }

            foreach ([0, 1] as $idx) {
                $pfx = 'inn' . ($idx + 1) . '_';
                if (array_key_exists($pfx . 'runs', $data) && $data[$pfx . 'runs'] !== '') {
                    $decoded['teamScoreboard'][$idx]['totalRunScored'] = max(0, (int)$data[$pfx . 'runs']);
                }
                if (array_key_exists($pfx . 'wickets', $data) && $data[$pfx . 'wickets'] !== '') {
                    $wVal = max(0, min(10, (int)$data[$pfx . 'wickets']));
                    $decoded['teamScoreboard'][$idx]['wicketFall'] = $wVal;
                    $decoded['teamScoreboard'][$idx]['totalWicket'] = $wVal;
                }
                if (array_key_exists($pfx . 'balls', $data) && $data[$pfx . 'balls'] !== '') {
                    $bVal = max(0, (int)$data[$pfx . 'balls']);
                    $decoded['teamScoreboard'][$idx]['ballsPlayed'] = $bVal;
                    $decoded['teamScoreboard'][$idx]['overs'] = intdiv($bVal, 6) . '.' . ($bVal % 6);
                }
            }
            if (array_key_exists('currentInning', $data) && $data['currentInning'] !== '') {
                $decoded['currentInning'] = in_array((int)$data['currentInning'], [1, 2], true) ? (int)$data['currentInning'] : 1;
            }
            $decoded['verdict'] = function_exists('cricBuildMatchVerdictWithMargin')
                ? cricBuildMatchVerdictWithMargin($winner, $decoded['verdict'] ?? '', $decoded, $decoded['teams'][0] ?? '', $decoded['teams'][1] ?? '')
                : ($winner ? ($winner . (stripos($winner, 'won') === false && stripos($winner, 'tied') === false && stripos($winner, 'abandon') === false ? ' won' : '')) : '');
            $decoded['isFinished'] = in_array($status, ['completed', 'abandoned', 'cancelled'], true);

            $repairedJson = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $pdo->prepare("UPDATE matches SET status = ?, winner = ?, is_finalized = ?, primary_scorer_id = ?, umpire_user_id = ?, match_data = ? WHERE id = ?")
                ->execute([$status, $winner, $isFinalized, $primaryScorerId, $umpireUserId, $repairedJson, $mid]);

            $pdo->commit();
            logAdminAction($pdo, "Repaired Match #$mid technical state (status=$status, finalized=$isFinalized)");
            echo json_encode(["status" => "success", "message" => "Match repaired cleanly (pre-repair backup saved)."]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Deleted Items & Match Backup Recovery Vault ──
    case 'list_recovery_vault':
        try {
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);
            $type = strtolower(trim((string)($_GET['entity_type'] ?? 'all')));
            $status = strtolower(trim((string)($_GET['status'] ?? 'recoverable')));
            $where = [];
            $params = [];
            if ($type !== '' && $type !== 'all') {
                $where[] = "v.entity_type = ?";
                $params[] = $type;
            }
            if ($status !== '' && $status !== 'all') {
                $where[] = "v.status = ?";
                $params[] = $status;
            }
            $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
            $st = $pdo->prepare("SELECT v.id, v.entity_type, v.entity_id, v.entity_code, v.title, v.snapshot_kind,
                v.deleted_by, v.source, v.status, v.restored_entity_id, v.restored_at, v.created_at,
                u.name AS deleted_by_name
                FROM admin_recovery_vault v LEFT JOIN users u ON u.id = v.deleted_by
                $sqlWhere ORDER BY v.id DESC LIMIT 200");
            $st->execute($params);
            echo json_encode(["status" => "success", "data" => $st->fetchAll(PDO::FETCH_ASSOC)]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'restore_deleted_entity':
        try {
            $data = adminPostData();
            $vid = (int)($data['id'] ?? 0);
            if ($vid < 1 || !adminTableExists($pdo, 'admin_recovery_vault')) {
                echo json_encode(["status" => "error", "message" => "Invalid recovery record ID."]);
                break;
            }
            $st = $pdo->prepare("SELECT * FROM admin_recovery_vault WHERE id = ? LIMIT 1");
            $st->execute([$vid]);
            $vault = $st->fetch(PDO::FETCH_ASSOC);
            if (!$vault) {
                echo json_encode(["status" => "error", "message" => "Recovery record not found."]);
                break;
            }
            $snap = json_decode((string)$vault['snapshot_json'], true);
            if (!is_array($snap)) {
                echo json_encode(["status" => "error", "message" => "Corrupted recovery snapshot."]);
                break;
            }
            $eType = $vault['entity_type'];
            $snapKind = strtolower(trim((string)($vault['snapshot_kind'] ?? 'deleted')));
            if ($snapKind === 'deleted' && ($vault['status'] ?? '') === 'restored') {
                echo json_encode(["status" => "error", "message" => "This deleted item has already been restored."]);
                break;
            }
            $restoredId = 0;
            $pdo->beginTransaction();

            if ($eType === 'match' && !empty($snap['match']) && is_array($snap['match'])) {
                $mRow = $snap['match'];
                $origMid = (int)($mRow['id'] ?? 0);
                // If restoring a 'backup' over an existing match, adjust career stats delta cleanly
                if ($snapKind === 'backup' && $origMid > 0) {
                    $chk = $pdo->prepare("SELECT * FROM matches WHERE id = ? LIMIT 1");
                    $chk->execute([$origMid]);
                    if ($oldMRow = $chk->fetch(PDO::FETCH_ASSOC)) {
                        if (function_exists('cricRollbackDeletedMatchStats')) {
                            cricRollbackDeletedMatchStats($pdo, $oldMRow);
                        }
                        $pdo->prepare("UPDATE matches SET title = ?, team1 = ?, team2 = ?, venue = ?, start_time = ?, status = ?, winner = ?, match_data = ?, is_finalized = ? WHERE id = ?")
                            ->execute([
                                $mRow['title'] ?? '', $mRow['team1'] ?? '', $mRow['team2'] ?? '',
                                $mRow['venue'] ?? '', $mRow['start_time'] ?? '', $mRow['status'] ?? 'running',
                                $mRow['winner'] ?? null, $mRow['match_data'] ?? '{}', (int)($mRow['is_finalized'] ?? 0), $origMid
                            ]);
                        if (function_exists('cricReapplyRestoredMatchStats')) {
                            cricReapplyRestoredMatchStats($pdo, $mRow);
                        }
                        $restoredId = $origMid;
                    }
                }
                if ($restoredId === 0) {
                    if (!empty($mRow['match_uuid'])) {
                        $uChk = $pdo->prepare("SELECT 1 FROM matches WHERE match_uuid = ? LIMIT 1");
                        $uChk->execute([$mRow['match_uuid']]);
                        if ($uChk->fetchColumn()) $mRow['match_uuid'] = null;
                    }
                    $restoredId = adminInsertSnapshotRow($pdo, 'matches', $mRow, true);
                    if ($restoredId > 0 && $snapKind === 'deleted' && function_exists('cricReapplyRestoredMatchStats')) {
                        cricReapplyRestoredMatchStats($pdo, $mRow);
                    }
                }
            } elseif ($eType === 'team' && !empty($snap['team']) && is_array($snap['team'])) {
                $tRow = $snap['team'];
                if (!empty($tRow['name'])) {
                    $nChk = $pdo->prepare("SELECT 1 FROM teams WHERE name = ? LIMIT 1");
                    $nChk->execute([$tRow['name']]);
                    if ($nChk->fetchColumn()) {
                        $tRow['name'] = $tRow['name'] . ' (Restored #' . ($tRow['id'] ?? $vid) . ')';
                    }
                }
                if (!empty($tRow['qr_code_id'])) {
                    $qChk = $pdo->prepare("SELECT 1 FROM teams WHERE qr_code_id = ? LIMIT 1");
                    $qChk->execute([$tRow['qr_code_id']]);
                    if ($qChk->fetchColumn()) $tRow['qr_code_id'] = null;
                }
                $restoredId = adminInsertSnapshotRow($pdo, 'teams', $tRow, true);
                if ($restoredId > 0 && !empty($snap['team_players']) && is_array($snap['team_players'])) {
                    foreach ($snap['team_players'] as $sp) {
                        if (!is_array($sp) || empty($sp['player_id'])) continue;
                        $sp['team_id'] = $restoredId;
                        $pdo->prepare("INSERT INTO team_players (team_id, player_id, is_captain, is_vice_captain, is_bench, role, status)
                            VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)")
                            ->execute([
                                $restoredId, (int)$sp['player_id'], (int)($sp['is_captain'] ?? 0),
                                (int)($sp['is_vice_captain'] ?? 0), (int)($sp['is_bench'] ?? 0),
                                $sp['role'] ?? 'member', $sp['status'] ?? 'approved'
                            ]);
                    }
                }
            } elseif ($eType === 'tournament' && !empty($snap['tournament']) && is_array($snap['tournament'])) {
                $trRow = $snap['tournament'];
                if (!empty($trRow['name'])) {
                    $nChk = $pdo->prepare("SELECT 1 FROM tournaments WHERE name = ? LIMIT 1");
                    $nChk->execute([$trRow['name']]);
                    if ($nChk->fetchColumn()) {
                        $trRow['name'] = $trRow['name'] . ' (Restored #' . ($trRow['id'] ?? $vid) . ')';
                    }
                }
                $restoredId = adminInsertSnapshotRow($pdo, 'tournaments', $trRow, true);
                if ($restoredId > 0 && !empty($snap['tournament_teams']) && adminTableExists($pdo, 'tournament_teams')) {
                    foreach ($snap['tournament_teams'] as $tt) {
                        if (!is_array($tt) || empty($tt['team_id'])) continue;
                        $pdo->prepare("INSERT INTO tournament_teams (tournament_id, team_id, status, group_name, squad_locked)
                            VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status)")
                            ->execute([$restoredId, (int)$tt['team_id'], $tt['status'] ?? 'approved', $tt['group_name'] ?? 'Group A', (int)($tt['squad_locked'] ?? 0)]);
                    }
                }
                if ($restoredId > 0 && !empty($snap['matches']) && is_array($snap['matches'])) {
                    foreach ($snap['matches'] as $tm) {
                        if (!is_array($tm)) continue;
                        $tm['tournament_id'] = $restoredId;
                        if (!empty($tm['match_uuid'])) {
                            $uChk = $pdo->prepare("SELECT 1 FROM matches WHERE match_uuid = ? LIMIT 1");
                            $uChk->execute([$tm['match_uuid']]);
                            if ($uChk->fetchColumn()) $tm['match_uuid'] = null;
                        }
                        $restoredMid = adminInsertSnapshotRow($pdo, 'matches', $tm, true);
                        if ($restoredMid > 0 && $snapKind === 'deleted' && function_exists('cricReapplyRestoredMatchStats')) {
                            cricReapplyRestoredMatchStats($pdo, $tm);
                        }
                    }
                }
            } elseif ($eType === 'user' && !empty($snap['user']) && is_array($snap['user'])) {
                $uRow = $snap['user'];
                if (!empty($uRow['mobile'])) {
                    $mChk = $pdo->prepare("SELECT 1 FROM users WHERE mobile = ? LIMIT 1");
                    $mChk->execute([$uRow['mobile']]);
                    if ($mChk->fetchColumn()) {
                        $pdo->rollBack();
                        echo json_encode(["status" => "error", "message" => "Cannot restore: another active user already uses mobile {$uRow['mobile']}."]);
                        break;
                    }
                }
                $restoredId = adminInsertSnapshotRow($pdo, 'users', $uRow, true);
            } elseif ($eType === 'series' && !empty($snap['series']) && is_array($snap['series'])) {
                $sRow = $snap['series'];
                if (!empty($sRow['name'])) {
                    $nChk = $pdo->prepare("SELECT 1 FROM series WHERE name = ? LIMIT 1");
                    $nChk->execute([$sRow['name']]);
                    if ($nChk->fetchColumn()) $sRow['name'] .= ' (Restored #' . ($sRow['id'] ?? $vid) . ')';
                }
                $restoredId = adminInsertSnapshotRow($pdo, 'series', $sRow, true);
                if ($restoredId > 0 && !empty($snap['match_ids']) && is_array($snap['match_ids'])) {
                    foreach ($snap['match_ids'] as $midVal) {
                        $pdo->prepare("UPDATE matches SET series_id = ? WHERE id = ?")->execute([$restoredId, (int)$midVal]);
                    }
                }
            } elseif ($eType === 'ground' && !empty($snap['row']) && is_array($snap['row'])) {
                $restoredId = adminInsertSnapshotRow($pdo, 'grounds', $snap['row'], true);
                if ($restoredId > 0 && !empty($snap['details']) && is_array($snap['details']) && adminTableExists($pdo, 'ground_listing_details')) {
                    $det = $snap['details'];
                    $det['ground_id'] = $restoredId;
                    adminInsertSnapshotRow($pdo, 'ground_listing_details', $det, false);
                }
                if ($restoredId > 0 && !empty($snap['media']) && is_array($snap['media']) && adminTableExists($pdo, 'ground_media')) {
                    foreach ($snap['media'] as $gm) {
                        if (!is_array($gm)) continue;
                        $gm['ground_id'] = $restoredId;
                        adminInsertSnapshotRow($pdo, 'ground_media', $gm, true);
                    }
                }
            } elseif ($eType === 'community_post' && !empty($snap['row']) && is_array($snap['row'])) {
                $restoredId = adminInsertSnapshotRow($pdo, 'community_posts', $snap['row'], true);
                if ($restoredId > 0 && !empty($snap['comments']) && is_array($snap['comments']) && adminTableExists($pdo, 'community_comments')) {
                    foreach ($snap['comments'] as $cm) {
                        if (!is_array($cm)) continue;
                        $cm['post_id'] = $restoredId;
                        adminInsertSnapshotRow($pdo, 'community_comments', $cm, true);
                    }
                }
            } elseif ($eType === 'official_gig' && !empty($snap['row']) && is_array($snap['row'])) {
                $restoredId = adminInsertSnapshotRow($pdo, 'official_opportunities', $snap['row'], true);
                if ($restoredId > 0 && !empty($snap['applications']) && is_array($snap['applications']) && adminTableExists($pdo, 'official_opportunity_applications')) {
                    foreach ($snap['applications'] as $ap) {
                        if (!is_array($ap)) continue;
                        $ap['opportunity_id'] = $restoredId;
                        adminInsertSnapshotRow($pdo, 'official_opportunity_applications', $ap, true);
                    }
                }
            } elseif ($eType === 'official' && !empty($snap['row']) && is_array($snap['row']) && adminTableExists($pdo, 'cricket_role_profiles')) {
                $oRow = $snap['row'];
                $oUid = (int)($oRow['user_id'] ?? 0);
                $oRole = (string)($oRow['role'] ?? 'scorer');
                $chk = $pdo->prepare("SELECT 1 FROM cricket_role_profiles WHERE user_id = ? AND role = ? LIMIT 1");
                $chk->execute([$oUid, $oRole]);
                if (!$chk->fetchColumn()) {
                    adminInsertSnapshotRow($pdo, 'cricket_role_profiles', $oRow, false);
                }
                $restoredId = $oUid;
            } else {
                $simpleMap = [
                    'announcement' => 'announcements',
                    'banner' => 'banners',
                    'community_comment' => 'community_comments',
                    'highlight_comment' => 'community_highlight_comments',
                    'challenge' => 'opponent_challenges',
                    'message' => 'community_messages',
                    'official_review' => 'official_reviews',
                    'ground_booking' => 'ground_bookings',
                    'ground_review' => 'ground_reviews'
                ];
                if (isset($simpleMap[$eType]) && !empty($snap['row']) && is_array($snap['row']) && adminTableExists($pdo, $simpleMap[$eType])) {
                    $restoredId = adminInsertSnapshotRow($pdo, $simpleMap[$eType], $snap['row'], true);
                } else {
                    $pdo->rollBack();
                    echo json_encode(["status" => "error", "message" => "Unsupported recovery type: $eType"]);
                    break;
                }
            }

            $pdo->prepare("UPDATE admin_recovery_vault SET status = 'restored', restored_entity_id = ?, restored_at = NOW() WHERE id = ?")
                ->execute([$restoredId, $vid]);
            $pdo->commit();
            logAdminAction($pdo, "Restored $eType #$restoredId from Recovery Vault #$vid");
            echo json_encode(["status" => "success", "restored_id" => $restoredId, "entity_type" => $eType]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'purge_recovery_item':
        try {
            $data = adminPostData();
            $vid = (int)($data['id'] ?? 0);
            if ($vid > 0 && adminTableExists($pdo, 'admin_recovery_vault')) {
                $pdo->prepare("DELETE FROM admin_recovery_vault WHERE id = ?")->execute([$vid]);
                logAdminAction($pdo, "Purged recovery vault item #$vid");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── A-to-Z Technical System Diagnostics & Auto-Repair ──
    case 'run_system_health_check':
        try {
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);

            $corruptedMatches = [];
            $stuckMatches = [];
            $mRows = $pdo->query("SELECT id, title, team1, team2, status, start_time, created_at, match_data FROM matches ORDER BY id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
            $nowTs = time();
            foreach ($mRows as $mr) {
                $decoded = json_decode((string)($mr['match_data'] ?? ''), true);
                if (trim((string)($mr['match_data'] ?? '')) === '' || json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                    $corruptedMatches[] = [
                        'id' => (int)$mr['id'],
                        'match_code' => adminEntityCode('CD-M', $mr['id'], 5),
                        'title' => $mr['title'] ?: ($mr['team1'] . ' vs ' . $mr['team2']),
                        'reason' => trim((string)($mr['match_data'] ?? '')) === '' ? 'Empty match_data' : json_last_error_msg()
                    ];
                }
                if (strtolower((string)$mr['status']) === 'running') {
                    $ts = strtotime((string)($mr['start_time'] ?: $mr['created_at']));
                    if ($ts && ($nowTs - $ts) > 172800) { // > 48 hours
                        $stuckMatches[] = [
                            'id' => (int)$mr['id'],
                            'match_code' => adminEntityCode('CD-M', $mr['id'], 5),
                            'title' => $mr['title'] ?: ($mr['team1'] . ' vs ' . $mr['team2']),
                            'start_time' => $mr['start_time']
                        ];
                    }
                }
            }

            $orphanSquad = (int)$pdo->query("SELECT COUNT(*) FROM team_players tp LEFT JOIN teams t ON t.id = tp.team_id LEFT JOIN users u ON u.id = tp.player_id WHERE t.id IS NULL OR u.id IS NULL")->fetchColumn();
            $orphanTournTeams = adminTableExists($pdo, 'tournament_teams')
                ? (int)$pdo->query("SELECT COUNT(*) FROM tournament_teams tt LEFT JOIN tournaments tr ON tr.id = tt.tournament_id LEFT JOIN teams t ON t.id = tt.team_id WHERE tr.id IS NULL OR t.id IS NULL")->fetchColumn()
                : 0;
            $orphanMatchTourn = (int)$pdo->query("SELECT COUNT(*) FROM matches m LEFT JOIN tournaments tr ON tr.id = m.tournament_id WHERE m.tournament_id IS NOT NULL AND m.tournament_id > 0 AND tr.id IS NULL")->fetchColumn();
            $legacyAvatarUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE profile_image REGEXP 'avatar_(bowler|batsman\\\\.jpg|allrounder|keeper|spinner|striker)|default_player\\\\.png|logo\\\\.png'")->fetchColumn();

            $sessionsDir = __DIR__ . '/sessions';
            $uploadsDir = dirname(__DIR__) . '/uploads';
            $pktRow = $pdo->query("SHOW VARIABLES LIKE 'max_allowed_packet'")->fetch(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "data" => [
                    "environment" => [
                        "php_version" => PHP_VERSION,
                        "gd_loaded" => extension_loaded('gd'),
                        "webp_supported" => function_exists('imagewebp'),
                        "pdo_mysql" => extension_loaded('pdo_mysql'),
                        "sessions_writable" => is_dir($sessionsDir) && is_writable($sessionsDir),
                        "uploads_writable" => is_dir($uploadsDir) && is_writable($uploadsDir),
                        "max_allowed_packet_mb" => $pktRow ? round(((int)$pktRow['Value']) / 1048576, 1) : null
                    ],
                    "counts" => [
                        "pending_errors" => adminSafeCount($pdo, 'errors', "status = 'pending'"),
                        "recoverable_items" => adminSafeCount($pdo, 'admin_recovery_vault', "status = 'recoverable'"),
                        "corrupted_matches" => count($corruptedMatches),
                        "stuck_live_matches" => count($stuckMatches),
                        "orphan_squad_links" => $orphanSquad,
                        "orphan_tournament_teams" => $orphanTournTeams,
                        "orphan_match_tournaments" => $orphanMatchTourn,
                        "legacy_avatar_users" => $legacyAvatarUsers
                    ],
                    "corrupted_matches" => array_slice($corruptedMatches, 0, 50),
                    "stuck_live_matches" => array_slice($stuckMatches, 0, 50)
                ]
            ]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'auto_repair_system_issues':
        try {
            $data = adminPostData();
            $task = strtolower(trim((string)($data['task'] ?? 'all')));
            $fixed = ['corrupted_matches' => 0, 'orphan_links' => 0, 'legacy_avatars' => 0, 'stuck_matches' => 0];
            if (function_exists('cricEnsureRecoveryVaultTable')) cricEnsureRecoveryVaultTable($pdo);

            if ($task === 'all' || $task === 'corrupted_matches') {
                $rows = $pdo->query("SELECT * FROM matches ORDER BY id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $mr) {
                    $dec = json_decode((string)($mr['match_data'] ?? ''), true);
                    if (trim((string)($mr['match_data'] ?? '')) === '' || json_last_error() !== JSON_ERROR_NONE || !is_array($dec)) {
                        $mid = (int)$mr['id'];
                        if (function_exists('cricSnapshotForRecovery')) {
                            cricSnapshotForRecovery($pdo, 'match', $mid, $mr['title'] ?: ($mr['team1'] . ' vs ' . $mr['team2']), ['match' => $mr], $authAdminUser['id'] ?? null, 'health_repair', 'backup', adminEntityCode('CD-M', $mid, 5));
                        }
                        $safe = is_array($dec) ? $dec : [];
                        $safe['title'] = $safe['title'] ?? ($mr['title'] ?: ($mr['team1'] . ' vs ' . $mr['team2']));
                        $safe['teams'] = (is_array($safe['teams'] ?? null) && count($safe['teams']) >= 2) ? $safe['teams'] : [$mr['team1'], $mr['team2']];
                        $safe['venue'] = $safe['venue'] ?? $mr['venue'];
                        $safe['startTime'] = $safe['startTime'] ?? $mr['start_time'];
                        $safe['noOfOvers'] = $safe['noOfOvers'] ?? 20;
                        $safe['teamLineUp'] = (is_array($safe['teamLineUp'] ?? null) && count($safe['teamLineUp']) >= 2) ? $safe['teamLineUp'] : [[], []];
                        $safe['teamScoreboard'] = (is_array($safe['teamScoreboard'] ?? null) && count($safe['teamScoreboard']) >= 2) ? $safe['teamScoreboard'] : [
                            ['totalRunScored' => 0, 'wicketFall' => 0, 'ballsPlayed' => 0, 'overs' => '0.0'],
                            ['totalRunScored' => 0, 'wicketFall' => 0, 'ballsPlayed' => 0, 'overs' => '0.0']
                        ];
                        $pdo->prepare("UPDATE matches SET match_data = ? WHERE id = ?")
                            ->execute([json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $mid]);
                        $fixed['corrupted_matches']++;
                    }
                }
            }
            if ($task === 'all' || $task === 'orphan_links') {
                $fixed['orphan_links'] += (int)$pdo->exec("DELETE tp FROM team_players tp LEFT JOIN teams t ON t.id = tp.team_id LEFT JOIN users u ON u.id = tp.player_id WHERE t.id IS NULL OR u.id IS NULL");
                if (adminTableExists($pdo, 'tournament_teams')) {
                    $fixed['orphan_links'] += (int)$pdo->exec("DELETE tt FROM tournament_teams tt LEFT JOIN tournaments tr ON tr.id = tt.tournament_id LEFT JOIN teams t ON t.id = tt.team_id WHERE tr.id IS NULL OR t.id IS NULL");
                }
                $fixed['orphan_links'] += (int)$pdo->exec("UPDATE matches m LEFT JOIN tournaments tr ON tr.id = m.tournament_id SET m.tournament_id = NULL WHERE m.tournament_id IS NOT NULL AND m.tournament_id > 0 AND tr.id IS NULL");
            }
            if ($task === 'all' || $task === 'legacy_avatars') {
                $fixed['legacy_avatars'] += (int)$pdo->exec("UPDATE users SET profile_image = NULL WHERE profile_image REGEXP 'avatar_(bowler|batsman\\\\.jpg|allrounder|keeper|spinner|striker)|default_player\\\\.png|logo\\\\.png'");
            }
            if ($task === 'stuck_matches') {
                $rows = $pdo->query("SELECT id, start_time, created_at FROM matches WHERE status = 'running'")->fetchAll(PDO::FETCH_ASSOC);
                $nowTs = time();
                foreach ($rows as $r) {
                    $ts = strtotime((string)($r['start_time'] ?: $r['created_at']));
                    if ($ts && ($nowTs - $ts) > 172800) {
                        $pdo->prepare("UPDATE matches SET status = 'cancelled' WHERE id = ?")->execute([(int)$r['id']]);
                        $fixed['stuck_matches']++;
                    }
                }
            }

            logAdminAction($pdo, "System Auto-Repair ($task): " . json_encode($fixed));
            echo json_encode(["status" => "success", "fixed" => $fixed]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    // ── Match 360° Minor-Detail Inspector, Ground 360° & Series 360° ──
    case 'get_match_full_overview':
        try {
            $mid = (int)($_GET['id'] ?? 0);
            if ($mid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid match ID."]);
                break;
            }
            $hasSeries = adminTableExists($pdo, 'series');
            $srSelect = $hasSeries ? ", sr.name AS series_name" : ", NULL AS series_name";
            $srJoin = $hasSeries ? "LEFT JOIN series sr ON sr.id = m.series_id" : "";
            $st = $pdo->prepare("SELECT m.*,
                u_org.name AS organizer_name, u_org.mobile AS organizer_mobile,
                u_sc.name AS scorer_name, u_sc.mobile AS scorer_mobile,
                u_um.name AS umpire_name, u_um.mobile AS umpire_mobile,
                t.name AS tournament_name, g.name AS ground_name, g.city AS ground_city, g.area AS ground_area $srSelect
                FROM matches m
                LEFT JOIN users u_org ON u_org.id = m.created_by
                LEFT JOIN users u_sc ON u_sc.id = m.primary_scorer_id
                LEFT JOIN users u_um ON u_um.id = m.umpire_user_id
                LEFT JOIN tournaments t ON t.id = m.tournament_id
                LEFT JOIN grounds g ON g.id = m.ground_id
                $srJoin
                WHERE m.id = ? LIMIT 1");
            $st->execute([$mid]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            if (!$m) {
                echo json_encode(["status" => "error", "message" => "Match not found."]);
                break;
            }
            $m['match_code'] = adminEntityCode('CD-M', $mid, 5);
            $m['tournament_code'] = !empty($m['tournament_id']) ? adminEntityCode('CD-T', $m['tournament_id'], 4) : '';
            $m['series_code'] = !empty($m['series_id']) ? adminEntityCode('CD-SR', $m['series_id'], 4) : '';
            $m['ground_code'] = !empty($m['ground_id']) ? adminEntityCode('CD-G', $m['ground_id'], 4) : '';
            $m['organizer_code'] = !empty($m['created_by']) ? adminEntityCode('CD-P', $m['created_by'], 4) : '';
            $m['scorer_code'] = !empty($m['primary_scorer_id']) ? adminEntityCode('CD-P', $m['primary_scorer_id'], 4) : '';
            $m['umpire_code'] = !empty($m['umpire_user_id']) ? adminEntityCode('CD-P', $m['umpire_user_id'], 4) : '';

            $rawJson = (string)($m['match_data'] ?? '');
            $parsed = json_decode($rawJson, true);
            $jsonValid = ($rawJson !== '' && json_last_error() === JSON_ERROR_NONE && is_array($parsed));
            $jsonError = $rawJson === '' ? 'Empty match_data' : ($jsonValid ? '' : json_last_error_msg());

            $backups = adminTableExists($pdo, 'admin_recovery_vault')
                ? $pdo->query("SELECT id, title, snapshot_kind, source, status, created_at FROM admin_recovery_vault WHERE entity_type = 'match' AND entity_id = $mid ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC)
                : [];
            $reports = adminTableExists($pdo, 'reports')
                ? $pdo->query("SELECT * FROM reports WHERE type = 'score_error' AND item_id = $mid ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC)
                : [];
            $hlComments = [];
            if (adminTableExists($pdo, 'community_highlight_comments')) {
                $hlSt = $pdo->prepare("SELECT hc.id, hc.highlight_key, hc.user_id, hc.body, hc.created_at, u.name AS author_name
                    FROM community_highlight_comments hc LEFT JOIN users u ON u.id = hc.user_id
                    WHERE hc.highlight_key LIKE ? OR hc.highlight_key LIKE ? ORDER BY hc.id DESC LIMIT 50");
                $hlSt->execute(["match:{$mid}:%", "%_{$mid}_%"]);
                $hlComments = $hlSt->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                "status" => "success",
                "data" => [
                    "match" => $m,
                    "parsed" => $jsonValid ? $parsed : null,
                    "json_valid" => $jsonValid,
                    "json_error" => $jsonError,
                    "backups" => $backups,
                    "reports" => $reports,
                    "highlight_comments" => $hlComments
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_ground_full_overview':
        try {
            $gid = (int)($_GET['id'] ?? 0);
            if ($gid < 1) {
                echo json_encode(["status" => "error", "message" => "Invalid ground ID."]);
                break;
            }
            $hasDetails = adminTableExists($pdo, 'ground_listing_details');
            $detSelect = $hasDetails ? ", d.owner_user_id, d.contact_name, d.contact_phone, d.fee_per_hour, d.fee_per_match, d.fee_per_day, d.services, d.ground_size, d.description, d.availability, d.map_link" : "";
            $detJoin = $hasDetails ? "LEFT JOIN ground_listing_details d ON d.ground_id = g.id" : "";
            $ownerExpr = $hasDetails ? "COALESCE(d.owner_user_id, g.created_by)" : "g.created_by";
            $st = $pdo->prepare("SELECT g.* $detSelect, lu.name AS owner_name, lu.mobile AS owner_mobile
                FROM grounds g $detJoin LEFT JOIN users lu ON lu.id = $ownerExpr WHERE g.id = ? LIMIT 1");
            $st->execute([$gid]);
            $ground = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ground) {
                echo json_encode(["status" => "error", "message" => "Ground not found."]);
                break;
            }
            $ground['ground_code'] = adminEntityCode('CD-G', $gid, 4);
            $ownerUid = (int)($ground['owner_user_id'] ?? $ground['created_by'] ?? 0);
            $ground['owner_code'] = $ownerUid > 0 ? adminEntityCode('CD-P', $ownerUid, 4) : '';

            $media = adminTableExists($pdo, 'ground_media')
                ? $pdo->query("SELECT * FROM ground_media WHERE ground_id = $gid ORDER BY id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC)
                : [];
            $bookings = adminTableExists($pdo, 'ground_bookings')
                ? $pdo->query("SELECT gb.*, u.name AS user_name, u.mobile AS user_mobile FROM ground_bookings gb LEFT JOIN users u ON u.id = gb.user_id WHERE gb.ground_id = $gid ORDER BY gb.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC)
                : [];
            $reviews = adminTableExists($pdo, 'ground_reviews')
                ? $pdo->query("SELECT gr.*, u.name AS user_name FROM ground_reviews gr LEFT JOIN users u ON u.id = gr.user_id WHERE gr.ground_id = $gid ORDER BY gr.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC)
                : [];

            $gNameLower = mb_strtolower(trim((string)($ground['name'] ?? '')), 'UTF-8');
            $mSt = $pdo->prepare("SELECT m.id, m.title, m.team1, m.team2, m.start_time, m.status, m.winner, m.is_finalized, t.name AS tournament_name
                FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id
                WHERE m.ground_id = ? OR LOWER(TRIM(m.venue)) = ? ORDER BY m.id DESC LIMIT 100");
            $mSt->execute([$gid, $gNameLower]);
            $matches = $mSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$mr) {
                $mr['match_code'] = adminEntityCode('CD-M', $mr['id'], 5);
            }
            unset($mr);

            echo json_encode([
                "status" => "success",
                "data" => [
                    "ground" => $ground,
                    "media" => $media,
                    "bookings" => $bookings,
                    "reviews" => $reviews,
                    "matches" => $matches
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'admin_ground_media_action':
        try {
            $data = adminPostData();
            $sub = strtolower(trim((string)($data['sub_action'] ?? '')));
            if ($sub === 'delete_media' && !empty($data['media_id']) && adminTableExists($pdo, 'ground_media')) {
                $mid = (int)$data['media_id'];
                $pdo->prepare("DELETE FROM ground_media WHERE id = ?")->execute([$mid]);
                logAdminAction($pdo, "Deleted Ground Media #$mid");
            } elseif ($sub === 'add_media' && !empty($data['ground_id'])) {
                $gid = (int)$data['ground_id'];
                $img = adminNormalizeMediaImage($data['image_url'] ?? '');
                if ($img === false || $img === '') {
                    echo json_encode(["status" => "error", "message" => "Invalid image format or size."]);
                    break;
                }
                if (!empty($data['set_primary'])) {
                    $pdo->prepare("UPDATE grounds SET photo = ? WHERE id = ?")->execute([$img, $gid]);
                }
                if (adminTableExists($pdo, 'ground_media') && strlen($img) <= 500) {
                    $pdo->prepare("INSERT INTO ground_media (ground_id, user_id, image_url) VALUES (?, ?, ?)")->execute([$gid, $authAdminUser['id'] ?? null, $img]);
                }
                logAdminAction($pdo, "Added photo to Ground #$gid");
            } else {
                echo json_encode(["status" => "error", "message" => "Unsupported ground media action."]);
                break;
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'get_series_full_overview':
        try {
            $sid = (int)($_GET['id'] ?? 0);
            if ($sid < 1 || !adminTableExists($pdo, 'series')) {
                echo json_encode(["status" => "error", "message" => "Invalid series ID."]);
                break;
            }
            $st = $pdo->prepare("SELECT s.*, u_cr.name AS creator_name, u_cr.mobile AS creator_mobile, u_um.name AS umpire_name
                FROM series s
                LEFT JOIN users u_cr ON u_cr.id = s.created_by
                LEFT JOIN users u_um ON u_um.id = s.umpire_user_id
                WHERE s.id = ? LIMIT 1");
            $st->execute([$sid]);
            $sr = $st->fetch(PDO::FETCH_ASSOC);
            if (!$sr) {
                echo json_encode(["status" => "error", "message" => "Series not found."]);
                break;
            }
            $sr['series_code'] = adminEntityCode('CD-SR', $sid, 4);
            $sr['creator_code'] = !empty($sr['created_by']) ? adminEntityCode('CD-P', $sr['created_by'], 4) : '';
            $mSt = $pdo->prepare("SELECT id, title, team1, team2, venue, start_time, status, winner, is_finalized FROM matches WHERE series_id = ? ORDER BY id ASC");
            $mSt->execute([$sid]);
            $matches = $mSt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$mr) {
                $mr['match_code'] = adminEntityCode('CD-M', $mr['id'], 5);
            }
            unset($mr);
            echo json_encode(["status" => "success", "data" => ["series" => $sr, "matches" => $matches]]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    default:
        echo json_encode(["status" => "error", "message" => "Invalid admin API action"]);
        break;
}
?>
