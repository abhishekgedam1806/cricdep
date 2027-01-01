<?php
if (session_status() === PHP_SESSION_NONE) {
    $sessDir = __DIR__ . '/sessions';
    if (is_dir($sessDir) && is_writable($sessDir)) session_save_path($sessDir);
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notify-helper.php';

$pdo->exec("CREATE TABLE IF NOT EXISTS community_posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    kind ENUM('post','poll','looking') NOT NULL DEFAULT 'post',
    title VARCHAR(160) NOT NULL DEFAULT '',
    body TEXT NOT NULL,
    city VARCHAR(100) NOT NULL DEFAULT '',
    options_json TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY community_posts_feed (kind, created_at),
    KEY community_posts_user (user_id, created_at),
    CONSTRAINT community_posts_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS community_votes (
    post_id BIGINT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    option_index TINYINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    FOREIGN KEY (post_id) REFERENCES community_posts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS community_likes (
    post_id BIGINT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    FOREIGN KEY (post_id) REFERENCES community_posts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS community_comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    post_id BIGINT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY community_comments_post (post_id, id),
    FOREIGN KEY (post_id) REFERENCES community_posts(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS community_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sender_id INT NOT NULL,
    recipient_id INT NOT NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY community_message_pair (sender_id, recipient_id, id),
    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS community_highlight_likes (
    highlight_key VARCHAR(80) NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (highlight_key, user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS community_highlight_comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    highlight_key VARCHAR(80) NOT NULL,
    user_id INT NOT NULL,
    body VARCHAR(280) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY community_hl_cmt (highlight_key, id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$uid = (int)($_SESSION['user_id'] ?? 0);
$action = (string)($_GET['action'] ?? 'feed');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$data = json_decode(file_get_contents('php://input'), true) ?: [];
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

function communityRespond($status, $payload = [], $code = 200) {
    http_response_code($code);
    echo json_encode(['status' => $status] + $payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function communityPlayerCode($playerId) {
    $id = (int)$playerId;
    return $id > 0 ? ('CD-P' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)) : '';
}

function communityParsePlayerCode($raw) {
    $val = trim((string)$raw);
    if ($val === '') return 0;
    if (preg_match('/^(?:CD-?P)?0*([1-9]\d*)$/i', $val, $m)) {
        return (int)$m[1];
    }
    return 0;
}

function communityPushNotify($pdo, $recipientId, $key, $message, $options = []) {
    if ($recipientId < 1) return;
    $opts = is_array($options) ? $options : [];
    $opts['reset_unread'] = true;
    cricNotifyInbox($pdo, [(int)$recipientId], $key, $message, $opts);
}

function communityGetMyTeams($pdo, $uid) {
    if ($uid < 1) return [];
    $st = $pdo->prepare("SELECT DISTINCT t.id, t.name, t.city
        FROM teams t
        LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.player_id = ? AND tp.status = 'approved'
        WHERE t.owner_id = ? OR tp.player_id IS NOT NULL
        ORDER BY (t.owner_id = ?) DESC, t.name ASC LIMIT 25");
    $st->execute([$uid, $uid, $uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

try {
    if ($action === 'feed' && $method === 'GET') {
        $kind = (string)($_GET['kind'] ?? 'all');
        $limit = max(1, min(80, (int)($_GET['limit'] ?? 50)));
        $beforeId = max(0, (int)($_GET['before_id'] ?? 0));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $fetchLimit = $limit + 1;
        $sql = "SELECT p.id, p.user_id, p.kind, p.title, p.body, p.city, p.options_json, p.created_at,
                u.name, u.profile_image, u.cricket_role, u.is_available, u.availability_days
                FROM community_posts p
                JOIN users u ON u.id = p.user_id";
        $where = [];
        $params = [];
        if (in_array($kind, ['post', 'poll', 'looking'], true)) {
            $where[] = "p.kind = ?";
            $params[] = $kind;
        }
        if ($beforeId > 0) {
            $where[] = "p.id < ?";
            $params[] = $beforeId;
        }
        if ($where) {
            $sql .= " WHERE " . implode(' AND ', $where);
        }
        $sql .= " ORDER BY p.id DESC LIMIT $fetchLimit" . ($offset > 0 ? " OFFSET $offset" : "");
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $limit;
        $posts = array_slice($rows, 0, $limit);

        if ($posts) {
            $postIds = array_map(fn($p) => (int)$p['id'], $posts);
            $placeholders = implode(',', array_fill(0, count($postIds), '?'));

            // Bulk likes counts
            $likesMap = [];
            $qLikes = $pdo->prepare("SELECT post_id, COUNT(*) AS total FROM community_likes WHERE post_id IN ($placeholders) GROUP BY post_id");
            $qLikes->execute($postIds);
            foreach ($qLikes->fetchAll(PDO::FETCH_ASSOC) as $row) $likesMap[(int)$row['post_id']] = (int)$row['total'];

            $myLikes = [];
            if ($uid) {
                $qMyLikes = $pdo->prepare("SELECT post_id FROM community_likes WHERE user_id = ? AND post_id IN ($placeholders)");
                $qMyLikes->execute(array_merge([$uid], $postIds));
                foreach ($qMyLikes->fetchAll(PDO::FETCH_COLUMN) as $pid) $myLikes[(int)$pid] = true;
            }

            // Bulk comments counts
            $commentsMap = [];
            $qComments = $pdo->prepare("SELECT post_id, COUNT(*) AS total FROM community_comments WHERE post_id IN ($placeholders) GROUP BY post_id");
            $qComments->execute($postIds);
            foreach ($qComments->fetchAll(PDO::FETCH_ASSOC) as $row) $commentsMap[(int)$row['post_id']] = (int)$row['total'];

            // Bulk poll votes
            $pollVotes = [];
            $qVotes = $pdo->prepare("SELECT post_id, option_index, COUNT(*) AS total FROM community_votes WHERE post_id IN ($placeholders) GROUP BY post_id, option_index");
            $qVotes->execute($postIds);
            foreach ($qVotes->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $pollVotes[(int)$row['post_id']][(int)$row['option_index']] = (int)$row['total'];
            }

            $myVotes = [];
            if ($uid) {
                $qMyVotes = $pdo->prepare("SELECT post_id, option_index FROM community_votes WHERE user_id = ? AND post_id IN ($placeholders)");
                $qMyVotes->execute(array_merge([$uid], $postIds));
                foreach ($qMyVotes->fetchAll(PDO::FETCH_ASSOC) as $row) $myVotes[(int)$row['post_id']] = (int)$row['option_index'];
            }

            foreach ($posts as &$post) {
                $pid = (int)$post['id'];
                $post['id'] = $pid;
                $post['user_id'] = (int)$post['user_id'];
                $post['cricket_id'] = communityPlayerCode($post['user_id']);
                $post['is_available'] = (int)($post['is_available'] ?? 0);
                $post['options'] = $post['options_json'] ? (json_decode($post['options_json'], true) ?: []) : [];
                unset($post['options_json']);
                $post['likes_count'] = $likesMap[$pid] ?? 0;
                $post['liked_by_me'] = isset($myLikes[$pid]);
                $post['comments_count'] = $commentsMap[$pid] ?? 0;
                $post['can_delete'] = ($uid > 0 && $post['user_id'] === $uid);
                $post['votes'] = (object)($pollVotes[$pid] ?? []);
                $post['total_votes'] = array_sum($pollVotes[$pid] ?? []);
                $post['my_vote'] = array_key_exists($pid, $myVotes) ? $myVotes[$pid] : null;
            }
            unset($post);
        }

        communityRespond('success', ['data' => $posts, 'has_more' => $hasMore]);
    }

    if ($action === 'comments' && $method === 'GET') {
        $postId = (int)($_GET['post_id'] ?? 0);
        if ($postId < 1) communityRespond('success', ['data' => []]);
        $q = $pdo->prepare("SELECT c.id, c.post_id, c.user_id, c.body, c.created_at, u.name, u.profile_image
            FROM community_comments c
            JOIN users u ON u.id = c.user_id
            WHERE c.post_id = ?
            ORDER BY c.id ASC LIMIT 100");
        $q->execute([$postId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['user_id'] = (int)$r['user_id'];
            $r['can_delete'] = ($uid > 0 && $r['user_id'] === $uid);
        }
        unset($r);
        communityRespond('success', ['data' => $rows]);
    }

    if ($action === 'highlights' && $method === 'GET') {
        $limit = max(1, min(20, (int)($_GET['limit'] ?? 10)));
        $matchRows = $pdo->query("SELECT id, team1, team2, venue, status, winner, match_data, created_at FROM matches WHERE status IN ('completed','finalized') ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);

        $batList = [];
        $bowlList = [];
        $playerIdsToFetch = [];

        foreach ($matchRows as $mr) {
            $d = json_decode($mr['match_data'] ?? '', true);
            if (!$d || empty($d['teamLineUp']) || !is_array($d['teamLineUp'])) continue;

            // Detect real bowling hat-tricks (3 consecutive legal credited wickets, forward chronological order)
            $bowlerStreaks = [];
            $bowlerHattrick = [];
            $comm = is_array($d['commentaryHistory'] ?? null) ? $d['commentaryHistory'] : [];
            foreach ($comm as $ball) {
                if (!is_array($ball)) continue;
                $bw = trim((string)($ball['bowlerName'] ?? ''));
                if ($bw === '') continue;
                $ev = strtolower((string)($ball['event'] ?? ''));
                if ($ev === 'wide' || $ev === 'no ball' || strpos($ev, 'wd') !== false || strpos($ev, 'nb') !== false) continue;
                $inn = (int)($ball['innings'] ?? 0);
                $wktDet = strtolower((string)($ball['wicketDetails'] ?? ''));
                $sKey = $inn . '|' . strtolower($bw);
                $isCreditWkt = !empty($ball['isWicket']) && strpos($wktDet, 'run out') === false && strpos($wktDet, 'retired') === false;
                if ($isCreditWkt) {
                    $bowlerStreaks[$sKey] = ($bowlerStreaks[$sKey] ?? 0) + 1;
                    if ($bowlerStreaks[$sKey] >= 3) $bowlerHattrick[$sKey] = true;
                } else {
                    $bowlerStreaks[$sKey] = 0;
                }
            }

            $teams = (is_array($d['teams'] ?? null) && count($d['teams']) >= 2) ? $d['teams'] : [$mr['team1'], $mr['team2']];
            $ballType = trim((string)($d['ballType'] ?? '')) ?: 'Tennis';
            $oversTotal = (int)($d['noOfOvers'] ?? 0);
            $venue = trim((string)($d['venue'] ?? $mr['venue'] ?? ''));
            $matchId = (int)$mr['id'];

            foreach ($d['teamLineUp'] as $tIdx => $players) {
                if (!is_array($players)) continue;
                $tName = trim((string)($teams[$tIdx] ?? ''));
                $oppName = trim((string)($teams[$tIdx === 0 ? 1 : 0] ?? ''));
                foreach ($players as $p) {
                    if (!is_array($p)) continue;
                    $nm = trim((string)($p['name'] ?? ''));
                    if ($nm === '') continue;
                    $pid = (int)($p['player_id'] ?? $p['userId'] ?? 0);
                    $slug = $pid > 0 ? (string)$pid : substr(sha1(strtolower($nm)), 0, 8);
                    $parts = preg_split('/\s+/', $nm, 2);
                    $firstName = $parts[0] ?? $nm;
                    $lastName = $parts[1] ?? '';

                    // Standout Batting
                    $runs = (int)($p['runScored'] ?? 0);
                    $balls = (int)($p['ballFaced'] ?? 0);
                    $fours = (int)($p['fourHitted'] ?? 0);
                    $sixes = (int)($p['sixHitted'] ?? 0);
                    $notOut = empty($p['gotOut']);
                    if (!empty($p['hasBatted']) && $balls > 0) {
                        $sr = ($runs / $balls) * 100;
                        $batScore = 0; $headline = ''; $tag = '';
                        if ($runs >= 100) {
                            $batScore = 210 + $runs + ($sr * 0.2);
                            $headline = 'A century to remember';
                            $tag = 'Century';
                        } elseif ($runs >= 50) {
                            $batScore = 135 + $runs + ($sr * 0.25);
                            $headline = $balls <= 22 ? 'Blistering half-century at high speed' : 'A commanding fifty when it mattered';
                            $tag = 'Half-century';
                        } elseif ($runs >= 30 && $sr >= 180) {
                            $batScore = 92 + $runs + ($sr * 0.16);
                            $headline = 'Pure firepower at the crease';
                            $tag = 'Power knock';
                        } elseif ($runs >= 25 && $sr >= 150) {
                            $batScore = 66 + $runs + ($sr * 0.12);
                            $headline = 'A match-turning cameo';
                            $tag = 'Impact knock';
                        }
                        if ($batScore > 0) {
                            if ($pid > 0) $playerIdsToFetch[$pid] = true;
                            $subParts = ['SR ' . number_format($sr, 1)];
                            if ($fours > 0) $subParts[] = $fours . ($fours === 1 ? ' four' : ' fours');
                            if ($sixes > 0) $subParts[] = $sixes . ($sixes === 1 ? ' six' : ' sixes');
                            $batList[] = [
                                'key' => "m{$matchId}_bat_{$slug}",
                                'type' => 'bat',
                                'score' => round($batScore, 1),
                                'match_id' => $matchId,
                                'player_id' => $pid,
                                'player_name' => $nm,
                                'first_name' => $firstName,
                                'last_name' => $lastName,
                                'profile_image' => '',
                                'team_name' => $tName,
                                'opp_name' => $oppName,
                                'winner' => (string)($mr['winner'] ?? ''),
                                'ball_type' => $ballType,
                                'overs_total' => $oversTotal,
                                'venue' => $venue,
                                'played_at' => (string)$mr['created_at'],
                                'headline' => $headline,
                                'tag' => $tag,
                                'stat_main' => $runs . ($notOut ? '*' : '') . ' (' . $balls . ')',
                                'stat_sub' => implode(' · ', $subParts),
                                'quick_replies' => ['What a knock', 'Pure timing', 'Unstoppable innings']
                            ];
                        }
                    }

                    // Standout Bowling
                    $bBalls = (int)($p['ballBowled'] ?? 0);
                    $maidens = (int)($p['maidenGiven'] ?? 0);
                    $rGiven = (int)($p['runGiven'] ?? 0);
                    $wkts = (int)($p['wicketTaken'] ?? 0);
                    $ht = isset($bowlerHattrick['0|' . strtolower($nm)]) || isset($bowlerHattrick['1|' . strtolower($nm)]);
                    if (!empty($p['hasBowled']) && $bBalls > 0) {
                        $ov = floor($bBalls / 6) . '.' . ($bBalls % 6);
                        $eco = $rGiven / ($bBalls / 6);
                        $bowlScore = 0; $headline = ''; $tag = ''; $subNote = '';
                        if ($ht) {
                            $bowlScore = 225 + ($wkts * 20) - $eco;
                            $headline = 'The kind of spell every bowler dreams of';
                            $tag = 'Hat-trick';
                            $subNote = 'Including a hat-trick.';
                        } elseif ($wkts >= 5) {
                            $bowlScore = 195 + ($wkts * 18) - $eco;
                            $headline = 'The kind of spell every bowler dreams of';
                            $tag = $wkts . '-wicket haul';
                            $subNote = 'Historic ' . $wkts . '-wicket haul.';
                        } elseif ($wkts >= 4) {
                            $bowlScore = 145 + ($wkts * 15) - $eco;
                            $headline = 'Unplayable spell that broke the line-up';
                            $tag = '4-wicket haul';
                            $subNote = ($maidens > 0 ? $maidens . ' maiden · ' : '') . 'Eco ' . number_format($eco, 2);
                        } elseif ($wkts >= 3 && ($maidens >= 1 || $eco <= 6.0)) {
                            $bowlScore = 115 + ($wkts * 15) + ($maidens * 18) - $eco;
                            $headline = 'Clinical match-changing spell';
                            $tag = $maidens > 0 ? 'Maiden + 3 wkts' : '3-wicket haul';
                            $subNote = ($maidens > 0 ? $maidens . ' maiden · ' : '') . 'Eco ' . number_format($eco, 2);
                        } elseif ($wkts >= 3) {
                            $bowlScore = 96 + ($wkts * 14) - $eco;
                            $headline = 'Three big strikes to swing the game';
                            $tag = '3-wicket haul';
                            $subNote = 'Eco ' . number_format($eco, 2);
                        } elseif ($wkts >= 2 && $maidens >= 1) {
                            $bowlScore = 88 + ($wkts * 12) + ($maidens * 15) - $eco;
                            $headline = 'Tight maiden spell with key breakthroughs';
                            $tag = 'Maiden & wickets';
                            $subNote = $maidens . ' maiden · Eco ' . number_format($eco, 2);
                        } elseif ($wkts >= 2 && $bBalls >= 6 && $eco <= 5.0) {
                            $bowlScore = 72 + ($wkts * 12) - $eco;
                            $headline = 'Mean spell that choked the scoring';
                            $tag = 'Match-changing spell';
                            $subNote = 'Eco ' . number_format($eco, 2);
                        }
                        if ($bowlScore > 0) {
                            if ($pid > 0) $playerIdsToFetch[$pid] = true;
                            $bowlList[] = [
                                'key' => "m{$matchId}_bowl_{$slug}",
                                'type' => 'bowl',
                                'score' => round($bowlScore, 1),
                                'match_id' => $matchId,
                                'player_id' => $pid,
                                'player_name' => $nm,
                                'first_name' => $firstName,
                                'last_name' => $lastName,
                                'profile_image' => '',
                                'team_name' => $tName,
                                'opp_name' => $oppName,
                                'winner' => (string)($mr['winner'] ?? ''),
                                'ball_type' => $ballType,
                                'overs_total' => $oversTotal,
                                'venue' => $venue,
                                'played_at' => (string)$mr['created_at'],
                                'headline' => $headline,
                                'tag' => $tag,
                                'stat_main' => "{$ov} - {$maidens} - {$rGiven} - {$wkts}",
                                'stat_sub' => $subNote,
                                'quick_replies' => ['Absolutely unplayable', 'Outstanding effort', 'What a spell']
                            ];
                        }
                    }
                }
            }
        }

        usort($batList, fn($a, $b) => $b['score'] <=> $a['score']);
        usort($bowlList, fn($a, $b) => $b['score'] <=> $a['score']);

        // Interleave top bowling and batting highlights (max 2 per match) for variety
        $selected = [];
        $matchCount = [];
        $seenKeys = [];
        $bi = 0; $ai = 0;
        $turn = 'bowl';
        while (count($selected) < $limit && ($bi < count($bowlList) || $ai < count($batList))) {
            if ($turn === 'bowl' && $bi < count($bowlList)) $cand = $bowlList[$bi++];
            elseif ($turn === 'bat' && $ai < count($batList)) $cand = $batList[$ai++];
            elseif ($bi < count($bowlList)) $cand = $bowlList[$bi++];
            else $cand = $batList[$ai++];
            $mid = $cand['match_id'];
            if (isset($seenKeys[$cand['key']]) || ($matchCount[$mid] ?? 0) >= 2) {
                $turn = $turn === 'bowl' ? 'bat' : 'bowl';
                continue;
            }
            $seenKeys[$cand['key']] = true;
            $matchCount[$mid] = ($matchCount[$mid] ?? 0) + 1;
            $selected[] = $cand;
            $turn = $turn === 'bowl' ? 'bat' : 'bowl';
        }

        if ($selected) {
            // Hydrate fresh avatars from users table for selected players only
            $selPids = array_values(array_unique(array_filter(array_map(fn($x) => (int)$x['player_id'], $selected))));
            $avatarMap = [];
            if ($selPids) {
                $ph = implode(',', array_fill(0, count($selPids), '?'));
                $uq = $pdo->prepare("SELECT id, profile_image FROM users WHERE id IN ($ph)");
                $uq->execute($selPids);
                foreach ($uq->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $avatarMap[(int)$ur['id']] = (string)($ur['profile_image'] ?? '');
                }
            }

            $keys = array_map(fn($x) => $x['key'], $selected);
            $kPh = implode(',', array_fill(0, count($keys), '?'));

            // Likes counts & my likes
            $hlLikes = [];
            $ql = $pdo->prepare("SELECT highlight_key, COUNT(*) AS total FROM community_highlight_likes WHERE highlight_key IN ($kPh) GROUP BY highlight_key");
            $ql->execute($keys);
            foreach ($ql->fetchAll(PDO::FETCH_ASSOC) as $row) $hlLikes[$row['highlight_key']] = (int)$row['total'];

            $hlMyLikes = [];
            if ($uid) {
                $qm = $pdo->prepare("SELECT highlight_key FROM community_highlight_likes WHERE user_id = ? AND highlight_key IN ($kPh)");
                $qm->execute(array_merge([$uid], $keys));
                foreach ($qm->fetchAll(PDO::FETCH_COLUMN) as $hk) $hlMyLikes[$hk] = true;
            }

            // Comments counts & latest comment per highlight
            $hlCmtCount = [];
            $qc = $pdo->prepare("SELECT highlight_key, COUNT(*) AS total, MAX(id) AS last_id FROM community_highlight_comments WHERE highlight_key IN ($kPh) GROUP BY highlight_key");
            $qc->execute($keys);
            $lastIds = [];
            foreach ($qc->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $hlCmtCount[$row['highlight_key']] = (int)$row['total'];
                if ($row['last_id']) $lastIds[] = (int)$row['last_id'];
            }
            $latestMap = [];
            if ($lastIds) {
                $lPh = implode(',', array_fill(0, count($lastIds), '?'));
                $qlast = $pdo->prepare("SELECT c.id, c.highlight_key, c.user_id, c.body, c.created_at, u.name, u.profile_image FROM community_highlight_comments c JOIN users u ON u.id = c.user_id WHERE c.id IN ($lPh)");
                $qlast->execute($lastIds);
                foreach ($qlast->fetchAll(PDO::FETCH_ASSOC) as $lc) {
                    $latestMap[$lc['highlight_key']] = [
                        'id' => (int)$lc['id'],
                        'user_id' => (int)$lc['user_id'],
                        'name' => (string)$lc['name'],
                        'profile_image' => (string)($lc['profile_image'] ?? ''),
                        'body' => (string)$lc['body'],
                        'created_at' => (string)$lc['created_at']
                    ];
                }
            }

            foreach ($selected as &$s) {
                $s['profile_image'] = $avatarMap[(int)$s['player_id']] ?? '';
                $s['likes_count'] = $hlLikes[$s['key']] ?? 0;
                $s['liked_by_me'] = isset($hlMyLikes[$s['key']]);
                $s['comments_count'] = $hlCmtCount[$s['key']] ?? 0;
                $s['latest_comment'] = $latestMap[$s['key']] ?? null;
            }
            unset($s);
        }

        communityRespond('success', ['data' => $selected]);
    }

    if ($action === 'highlight_comments' && $method === 'GET') {
        $hKey = trim((string)($_GET['highlight_key'] ?? ''));
        if ($hKey === '' || strlen($hKey) > 80) communityRespond('success', ['data' => []]);
        $q = $pdo->prepare("SELECT c.id, c.highlight_key, c.user_id, c.body, c.created_at, u.name, u.profile_image
            FROM community_highlight_comments c
            JOIN users u ON u.id = c.user_id
            WHERE c.highlight_key = ?
            ORDER BY c.id ASC LIMIT 120");
        $q->execute([$hKey]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['user_id'] = (int)$r['user_id'];
            $r['can_delete'] = ($uid > 0 && $r['user_id'] === $uid);
        }
        unset($r);
        communityRespond('success', ['data' => $rows]);
    }

    if ($action === 'opponents' && $method === 'GET') {
        $city = trim((string)($_GET['city'] ?? ''));
        $ball = strtolower(trim((string)($_GET['ball_type'] ?? '')));
        $scope = strtolower(trim((string)($_GET['scope'] ?? 'open')));
        $q = trim((string)($_GET['q'] ?? ''));

        $where = ['1=1'];
        $params = [];
        if ($scope === 'mine' && $uid > 0) {
            $where[] = 'c.user_id = ?';
            $params[] = $uid;
        } elseif ($scope === 'open') {
            $where[] = "c.status IN ('open','matched')";
        }
        if ($city !== '') {
            $where[] = 'LOWER(c.city) LIKE ?';
            $params[] = '%' . strtolower($city) . '%';
        }
        if (in_array($ball, ['tennis', 'leather', 'other'], true)) {
            $where[] = 'c.ball_type = ?';
            $params[] = $ball;
        }
        if ($q !== '') {
            $where[] = '(c.team_name LIKE ? OR c.city LIKE ? OR c.ground_name LIKE ? OR c.notes LIKE ? OR u.name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sql = "SELECT c.*, u.name AS creator_name, u.profile_image AS creator_avatar
            FROM opponent_challenges c
            JOIN users u ON u.id = c.user_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY FIELD(c.status, 'open', 'matched', 'closed'), c.match_date ASC, c.id DESC
            LIMIT 60";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $reqsByChallenge = [];
        if ($rows) {
            $cIds = array_map(fn($r) => (int)$r['id'], $rows);
            $ph = implode(',', array_fill(0, count($cIds), '?'));
            $rq = $pdo->prepare("SELECT r.*, u.name AS challenger_name, u.profile_image AS challenger_avatar, u.city AS challenger_city
                FROM opponent_challenge_requests r
                JOIN users u ON u.id = r.challenger_user_id
                WHERE r.challenge_id IN ($ph)
                ORDER BY FIELD(r.status, 'accepted', 'pending', 'declined'), r.id DESC");
            $rq->execute($cIds);
            foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                $rr['id'] = (int)$rr['id'];
                $rr['challenge_id'] = (int)$rr['challenge_id'];
                $rr['challenger_user_id'] = (int)$rr['challenger_user_id'];
                $rr['challenger_cricket_id'] = communityPlayerCode($rr['challenger_user_id']);
                $reqsByChallenge[$rr['challenge_id']][] = $rr;
            }
        }

        foreach ($rows as &$r) {
            $cid = (int)$r['id'];
            $r['id'] = $cid;
            $r['user_id'] = (int)$r['user_id'];
            $r['creator_cricket_id'] = communityPlayerCode($r['user_id']);
            $r['is_owner'] = ($uid > 0 && $r['user_id'] === $uid);
            $allReqs = $reqsByChallenge[$cid] ?? [];
            $r['requests_count'] = count($allReqs);
            $myReq = null;
            foreach ($allReqs as $rqItem) {
                if ($uid > 0 && $rqItem['challenger_user_id'] === $uid) {
                    $myReq = $rqItem;
                    break;
                }
            }
            $r['my_request'] = $myReq;
            $r['requests'] = $r['is_owner'] ? $allReqs : [];
        }
        unset($r);

        $cities = $pdo->query("SELECT DISTINCT TRIM(city) AS city FROM opponent_challenges WHERE TRIM(COALESCE(city,'')) <> '' ORDER BY city ASC LIMIT 40")->fetchAll(PDO::FETCH_COLUMN);
        communityRespond('success', [
            'data' => $rows,
            'cities' => $cities,
            'my_teams' => communityGetMyTeams($pdo, $uid)
        ]);
    }

    if ($action === 'scouting' && $method === 'GET') {
        $q = trim((string)($_GET['q'] ?? ''));
        $city = trim((string)($_GET['city'] ?? ''));
        $role = strtolower(trim((string)($_GET['role'] ?? '')));
        $batHand = strtolower(trim((string)($_GET['bat_hand'] ?? '')));
        $availOnly = ($_GET['available_only'] ?? '0') === '1';
        $shortOnly = ($_GET['shortlisted_only'] ?? '0') === '1';
        $minRuns = max(0, (int)($_GET['min_runs'] ?? 0));
        $minWkts = max(0, (int)($_GET['min_wkts'] ?? 0));
        $sort = strtolower(trim((string)($_GET['sort'] ?? 'impact')));

        $where = ["u.status = 'active'", "COALESCE(u.role, 'user') <> 'guest'"];
        $params = [];
        if ($availOnly) {
            $where[] = 'u.is_available = 1';
        }
        if ($shortOnly && $uid > 0) {
            $where[] = 'sl.player_id IS NOT NULL';
        } elseif ($shortOnly) {
            $where[] = '1=0';
        }
        if ($city !== '') {
            $where[] = 'LOWER(COALESCE(u.city, \'\')) LIKE ?';
            $params[] = '%' . strtolower($city) . '%';
        }
        if ($role !== '') {
            $roleMap = [
                'batsman' => '%bat%',
                'bowler' => '%bowl%',
                'all_rounder' => '%all%',
                'wicket_keeper' => '%keep%'
            ];
            $where[] = 'LOWER(COALESCE(u.cricket_role, \'\')) LIKE ?';
            $params[] = $roleMap[$role] ?? ('%' . $role . '%');
        }
        if ($batHand === 'right' || $batHand === 'left') {
            $where[] = 'LOWER(COALESCE(u.batting_style, \'\')) LIKE ?';
            $params[] = '%' . $batHand . '%';
        }
        if ($minRuns > 0) {
            $where[] = 'COALESCE(u.bat_runs, 0) >= ?';
            $params[] = $minRuns;
        }
        if ($minWkts > 0) {
            $where[] = 'COALESCE(u.bowl_wickets, 0) >= ?';
            $params[] = $minWkts;
        }
        if ($q !== '') {
            $parsedId = communityParsePlayerCode($q);
            $like = '%' . $q . '%';
            if ($parsedId > 0) {
                $where[] = '(u.id = ? OR u.name LIKE ? OR COALESCE(u.city,\'\') LIKE ? OR COALESCE(u.cricket_role,\'\') LIKE ?)';
                array_push($params, $parsedId, $like, $like, $like);
            } else {
                $where[] = '(u.name LIKE ? OR COALESCE(u.city,\'\') LIKE ? OR COALESCE(u.cricket_role,\'\') LIKE ? OR COALESCE(u.availability_note,\'\') LIKE ?)';
                array_push($params, $like, $like, $like, $like);
            }
        }

        $orderSql = match ($sort) {
            'runs' => 'COALESCE(u.bat_runs, 0) DESC, u.is_available DESC, u.id DESC',
            'wickets' => 'COALESCE(u.bowl_wickets, 0) DESC, u.is_available DESC, u.id DESC',
            'sr' => 'COALESCE(u.strike_rate, 0) DESC, COALESCE(u.bat_runs, 0) DESC',
            'available' => 'u.is_available DESC, COALESCE(u.availability_updated_at, u.created_at) DESC, (COALESCE(u.bat_runs, 0) + COALESCE(u.bowl_wickets, 0) * 20) DESC',
            default => '(u.is_available * 250 + COALESCE(u.bat_runs, 0) + COALESCE(u.bowl_wickets, 0) * 25) DESC, u.id DESC'
        };

        $sql = "SELECT u.id, u.name, u.city, u.profile_image, u.cricket_role, u.batting_style, u.bowling_style,
                u.is_available, u.availability_days, u.availability_formats, u.availability_note,
                u.bat_matches, u.bat_innings, u.bat_notouts, u.bat_runs, u.bat_balls, u.bat_highest,
                u.bowl_wickets, u.bowl_balls, u.bowl_runs, u.strike_rate, u.economy, u.batting_average,
                sl.status AS shortlist_status, sl.note AS shortlist_note, sl.target_team_id AS shortlist_team_id
            FROM users u
            LEFT JOIN scouting_shortlists sl ON sl.player_id = u.id AND sl.scout_user_id = ?
            WHERE " . implode(' AND ', $where) . "
            ORDER BY $orderSql
            LIMIT 60";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$uid], $params));
        $players = $st->fetchAll(PDO::FETCH_ASSOC);

        foreach ($players as &$pl) {
            $pid = (int)$pl['id'];
            $runs = (int)($pl['bat_runs'] ?? 0);
            $balls = (int)($pl['bat_balls'] ?? 0);
            $inn = (int)($pl['bat_innings'] ?? 0);
            $no = (int)($pl['bat_notouts'] ?? 0);
            $wkts = (int)($pl['bowl_wickets'] ?? 0);
            $bBalls = (int)($pl['bowl_balls'] ?? 0);
            $bRuns = (int)($pl['bowl_runs'] ?? 0);
            $pl['id'] = $pid;
            $pl['cricket_id'] = communityPlayerCode($pid);
            $pl['is_available'] = (int)($pl['is_available'] ?? 0);
            $pl['bat_matches'] = (int)($pl['bat_matches'] ?? 0);
            $pl['bat_runs'] = $runs;
            $pl['bowl_wickets'] = $wkts;
            $pl['bat_avg'] = ($inn - $no) > 0 ? round($runs / ($inn - $no), 1) : ($inn > 0 ? round($runs, 1) : 0);
            $pl['bat_sr'] = $balls > 0 ? round(($runs * 100) / $balls, 1) : (float)($pl['strike_rate'] ?? 0);
            $pl['bowl_econ'] = $bBalls > 0 ? round(($bRuns * 6) / $bBalls, 2) : (float)($pl['economy'] ?? 0);
            $pl['bowl_sr'] = ($wkts > 0 && $bBalls > 0) ? round($bBalls / $wkts, 1) : null;
            $pl['is_shortlisted'] = !empty($pl['shortlist_status']);
        }
        unset($pl);

        $myAvail = null;
        if ($uid > 0) {
            $ms = $pdo->prepare("SELECT id, name, city, cricket_role, is_available, availability_days, availability_formats, availability_note FROM users WHERE id = ? LIMIT 1");
            $ms->execute([$uid]);
            $myAvail = $ms->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($myAvail) {
                $myAvail['id'] = (int)$myAvail['id'];
                $myAvail['cricket_id'] = communityPlayerCode($myAvail['id']);
                $myAvail['is_available'] = (int)($myAvail['is_available'] ?? 0);
            }
        }

        $cities = $pdo->query("SELECT DISTINCT TRIM(city) AS city FROM users WHERE status = 'active' AND TRIM(COALESCE(city,'')) <> '' ORDER BY city ASC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
        communityRespond('success', [
            'data' => $players,
            'cities' => $cities,
            'my_availability' => $myAvail,
            'my_teams' => communityGetMyTeams($pdo, $uid)
        ]);
    }

    if (!$uid) communityRespond('error', ['message' => 'Please sign in to use community features.'], 401);

    if ($action === 'create' && $method === 'POST') {
        $kind = (string)($data['kind'] ?? 'post');
        $title = trim((string)($data['title'] ?? ''));
        $body = trim((string)($data['body'] ?? ''));
        $city = trim((string)($data['city'] ?? ''));
        if (!in_array($kind, ['post', 'poll', 'looking'], true) || mb_strlen($title) > 160 || mb_strlen($city) > 100 || mb_strlen($body) > 2000) {
            communityRespond('error', ['message' => 'Check the post details and try again.'], 422);
        }
        if ($kind === 'post' && $body === '') {
            communityRespond('error', ['message' => 'Write something to share with the community.'], 422);
        }
        $options = [];
        if ($kind === 'poll') {
            if ($title === '') communityRespond('error', ['message' => 'Enter a poll question.'], 422);
            $options = array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)($data['options'] ?? [])), fn($x) => $x !== ''));
            if (count($options) < 2 || count($options) > 5 || count(array_filter($options, fn($x) => mb_strlen($x) > 80))) {
                communityRespond('error', ['message' => 'A poll needs 2–5 options, each under 80 characters.'], 422);
            }
        }
        if ($kind === 'looking' && ($title === '' || $city === '' || $body === '')) {
            communityRespond('error', ['message' => 'Add a title, city and details for your requirement.'], 422);
        }
        $stmt = $pdo->prepare('INSERT INTO community_posts (user_id, kind, title, body, city, options_json) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$uid, $kind, $title, $body, $city, $kind === 'poll' ? json_encode($options, JSON_UNESCAPED_UNICODE) : null]);
        $newPostId = (int)$pdo->lastInsertId();
        try {
            $uSt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
            $uSt->execute([$uid]);
            $actorName = trim((string)($uSt->fetchColumn() ?: 'A player'));
            $kindLabel = $kind === 'poll' ? 'Poll' : ($kind === 'looking' ? 'Looking For' : 'Post');
            $postPreview = mb_substr($title !== '' ? $title : $body, 0, 120);
            cricNotifyAdmins($pdo, 'community_post', $newPostId, "New community {$kindLabel}", "{$actorName}: {$postPreview}" . ($city !== '' ? " ({$city})" : ''), false);
            $fSt = $pdo->prepare('SELECT follower_id FROM user_followers WHERE following_id = ? LIMIT 120');
            $fSt->execute([$uid]);
            $followerIds = array_map('intval', $fSt->fetchAll(PDO::FETCH_COLUMN));
            if ($kind === 'looking') {
                $cSt = $pdo->prepare("SELECT id FROM users WHERE status = 'active' AND id <> ? AND LOWER(TRIM(COALESCE(city, ''))) = LOWER(TRIM(?)) LIMIT 100");
                $cSt->execute([$uid, $city]);
                $cityIds = array_map('intval', $cSt->fetchAll(PDO::FETCH_COLUMN));
                $targets = array_values(array_unique(array_merge($followerIds, $cityIds)));
                cricNotifyInbox($pdo, $targets, "comm_looking:{$newPostId}", "Looking For in {$city}: {$title} — {$actorName}", [
                    'pref_key' => 'feed_promotions',
                    'meta' => ['community_tab' => 'looking', 'post_id' => $newPostId],
                ]);
            } else {
                $preview = mb_substr($title !== '' ? $title : $body, 0, 75);
                $label = $kind === 'poll' ? 'poll' : 'update';
                cricNotifyInbox($pdo, $followerIds, "comm_post:{$newPostId}", "{$actorName} posted a new {$label}: {$preview}", [
                    'pref_key' => 'conn_followed',
                    'meta' => ['community_tab' => $kind === 'poll' ? 'poll' : 'feed', 'post_id' => $newPostId],
                ]);
            }
        } catch (Throwable $ignore) {}
        communityRespond('success', ['id' => $newPostId]);
    }

    if ($action === 'delete_post' && $method === 'POST') {
        $postId = (int)($data['post_id'] ?? 0);
        $q = $pdo->prepare('DELETE FROM community_posts WHERE id = ? AND user_id = ?');
        $q->execute([$postId, $uid]);
        if (!$q->rowCount()) communityRespond('error', ['message' => 'Post not found or not allowed.'], 404);
        communityRespond('success');
    }

    if ($action === 'toggle_like' && $method === 'POST') {
        $postId = (int)($data['post_id'] ?? 0);
        if ($postId < 1) communityRespond('error', ['message' => 'Invalid post.'], 422);
        $exists = $pdo->prepare('SELECT user_id, kind FROM community_posts WHERE id = ? LIMIT 1');
        $exists->execute([$postId]);
        $postMeta = $exists->fetch(PDO::FETCH_ASSOC);
        if (!$postMeta) communityRespond('error', ['message' => 'Post not found.'], 404);

        $chk = $pdo->prepare('SELECT 1 FROM community_likes WHERE post_id = ? AND user_id = ?');
        $chk->execute([$postId, $uid]);
        if ($chk->fetchColumn()) {
            $pdo->prepare('DELETE FROM community_likes WHERE post_id = ? AND user_id = ?')->execute([$postId, $uid]);
            $liked = false;
        } else {
            $pdo->prepare('INSERT INTO community_likes (post_id, user_id) VALUES (?, ?)')->execute([$postId, $uid]);
            $liked = true;
            $authorId = (int)($postMeta['user_id'] ?? 0);
            if ($authorId > 0 && $authorId !== $uid) {
                $uSt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
                $uSt->execute([$uid]);
                $actorName = trim((string)($uSt->fetchColumn() ?: 'A player'));
                communityPushNotify($pdo, $authorId, "comm_like:{$postId}:{$uid}", "{$actorName} liked your community post.", [
                    'pref_key' => 'feed_reply',
                    'meta' => ['community_tab' => 'feed', 'post_id' => $postId],
                ]);
            }
        }
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM community_likes WHERE post_id = ?');
        $cnt->execute([$postId]);
        communityRespond('success', ['liked' => $liked, 'likes_count' => (int)$cnt->fetchColumn()]);
    }

    if ($action === 'comment' && $method === 'POST') {
        $postId = (int)($data['post_id'] ?? 0);
        $body = trim((string)($data['body'] ?? ''));
        if ($postId < 1 || $body === '' || mb_strlen($body) > 1000) {
            communityRespond('error', ['message' => 'Write a valid comment (max 1000 characters).'], 422);
        }
        $exists = $pdo->prepare('SELECT user_id FROM community_posts WHERE id = ? LIMIT 1');
        $exists->execute([$postId]);
        $postOwnerId = $exists->fetchColumn();
        if ($postOwnerId === false) communityRespond('error', ['message' => 'Post not found.'], 404);

        $ins = $pdo->prepare('INSERT INTO community_comments (post_id, user_id, body) VALUES (?, ?, ?)');
        $ins->execute([$postId, $uid, $body]);
        $cid = (int)$pdo->lastInsertId();

        $row = $pdo->prepare('SELECT c.id, c.post_id, c.user_id, c.body, c.created_at, u.name, u.profile_image FROM community_comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?');
        $row->execute([$cid]);
        $comment = $row->fetch(PDO::FETCH_ASSOC);
        $comment['id'] = (int)$comment['id'];
        $comment['user_id'] = (int)$comment['user_id'];
        $comment['can_delete'] = true;

        try {
            $actorName = trim((string)($comment['name'] ?? 'A player'));
            $snippet = mb_substr($body, 0, 60);
            $ownerUid = (int)$postOwnerId;
            if ($ownerUid > 0 && $ownerUid !== $uid) {
                communityPushNotify($pdo, $ownerUid, "comm_comment:{$postId}:{$cid}", "{$actorName} commented on your post: \"{$snippet}\"", [
                    'pref_key' => 'feed_reply',
                    'meta' => ['community_tab' => 'feed', 'post_id' => $postId],
                ]);
            }
            $otherSt = $pdo->prepare('SELECT DISTINCT user_id FROM community_comments WHERE post_id = ? AND user_id NOT IN (?, ?) LIMIT 25');
            $otherSt->execute([$postId, $uid, $ownerUid]);
            $otherIds = array_map('intval', $otherSt->fetchAll(PDO::FETCH_COLUMN));
            if ($otherIds) {
                cricNotifyInbox($pdo, $otherIds, "comm_reply:{$postId}:{$cid}", "{$actorName} also replied on a post you commented on.", [
                    'pref_key' => 'feed_reply',
                    'meta' => ['community_tab' => 'feed', 'post_id' => $postId],
                ]);
            }
        } catch (Throwable $ignore) {}

        $cnt = $pdo->prepare('SELECT COUNT(*) FROM community_comments WHERE post_id = ?');
        $cnt->execute([$postId]);
        communityRespond('success', ['comment' => $comment, 'comments_count' => (int)$cnt->fetchColumn()]);
    }

    if ($action === 'delete_comment' && $method === 'POST') {
        $commentId = (int)($data['comment_id'] ?? 0);
        $get = $pdo->prepare('SELECT post_id FROM community_comments WHERE id = ? AND user_id = ?');
        $get->execute([$commentId, $uid]);
        $postId = (int)$get->fetchColumn();
        if (!$postId) communityRespond('error', ['message' => 'Comment not found or not allowed.'], 404);
        $pdo->prepare('DELETE FROM community_comments WHERE id = ? AND user_id = ?')->execute([$commentId, $uid]);
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM community_comments WHERE post_id = ?');
        $cnt->execute([$postId]);
        communityRespond('success', ['post_id' => $postId, 'comments_count' => (int)$cnt->fetchColumn()]);
    }

    if ($action === 'vote' && $method === 'POST') {
        $postId = (int)($data['post_id'] ?? 0);
        $option = (int)($data['option'] ?? -1);
        $q = $pdo->prepare("SELECT options_json FROM community_posts WHERE id = ? AND kind = 'poll'");
        $q->execute([$postId]);
        $opts = json_decode((string)$q->fetchColumn(), true);
        if (!$opts || $option < 0 || $option >= count($opts)) {
            communityRespond('error', ['message' => 'That poll option is unavailable.'], 404);
        }
        $pdo->prepare('INSERT INTO community_votes (post_id, user_id, option_index) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE option_index = VALUES(option_index)')
            ->execute([$postId, $uid, $option]);
        $qv = $pdo->prepare('SELECT option_index, COUNT(*) AS total FROM community_votes WHERE post_id = ? GROUP BY option_index');
        $qv->execute([$postId]);
        $votes = [];
        foreach ($qv->fetchAll(PDO::FETCH_ASSOC) as $v) $votes[(int)$v['option_index']] = (int)$v['total'];
        communityRespond('success', ['votes' => (object)$votes, 'total_votes' => array_sum($votes), 'my_vote' => $option]);
    }

    if ($action === 'conversations' && $method === 'GET') {
        $q = $pdo->prepare("SELECT u.id, u.name, u.profile_image, m.body AS last_body, m.created_at AS last_at, m.sender_id
            FROM (
                SELECT CASE WHEN sender_id = ? THEN recipient_id ELSE sender_id END AS partner_id, MAX(id) AS last_id
                FROM community_messages
                WHERE sender_id = ? OR recipient_id = ?
                GROUP BY partner_id
            ) pairs
            JOIN community_messages m ON m.id = pairs.last_id
            JOIN users u ON u.id = pairs.partner_id
            ORDER BY m.id DESC LIMIT 30");
        $q->execute([$uid, $uid, $uid]);
        communityRespond('success', ['data' => $q->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'users' && $method === 'GET') {
        $rawQ = trim((string)($_GET['q'] ?? ''));
        $search = '%' . $rawQ . '%';
        $parsedId = communityParsePlayerCode($rawQ);
        $q = $pdo->prepare("SELECT id, name, city, profile_image, cricket_role, is_available FROM users WHERE id <> ? AND status = 'active' AND (name LIKE ? OR COALESCE(city,'') LIKE ? OR id = ?) ORDER BY (id = ?) DESC, name LIMIT 25");
        $q->execute([$uid, $search, $search, $parsedId, $parsedId]);
        $users = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$uRow) {
            $uRow['id'] = (int)$uRow['id'];
            $uRow['cricket_id'] = communityPlayerCode($uRow['id']);
            $uRow['is_available'] = (int)($uRow['is_available'] ?? 0);
        }
        unset($uRow);
        communityRespond('success', ['data' => $users]);
    }

    if ($action === 'messages' && $method === 'GET') {
        $other = (int)($_GET['user_id'] ?? 0);
        if (!$other) communityRespond('success', ['data' => []]);
        $q = $pdo->prepare('SELECT id, sender_id, recipient_id, body, created_at FROM community_messages WHERE (sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?) ORDER BY id DESC LIMIT 100');
        $q->execute([$uid, $other, $other, $uid]);
        communityRespond('success', ['data' => array_reverse($q->fetchAll(PDO::FETCH_ASSOC))]);
    }

    if ($action === 'message' && $method === 'POST') {
        $recipient = (int)($data['recipient_id'] ?? 0);
        $body = trim((string)($data['body'] ?? ''));
        if ($recipient < 1 || $recipient === $uid || $body === '' || mb_strlen($body) > 2000) {
            communityRespond('error', ['message' => 'Choose a player and enter a message.'], 422);
        }
        $q = $pdo->prepare('INSERT INTO community_messages (sender_id, recipient_id, body) SELECT ?, id, ? FROM users WHERE id = ?');
        $q->execute([$uid, $body, $recipient]);
        if (!$q->rowCount()) communityRespond('error', ['message' => 'Player not found.'], 404);
        $msgId = (int)$pdo->lastInsertId();
        try {
            $uSt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
            $uSt->execute([$uid]);
            $senderName = trim((string)($uSt->fetchColumn() ?: 'A player'));
            $preview = mb_substr($body, 0, 70);
            communityPushNotify($pdo, $recipient, "dm:{$msgId}", "{$senderName} sent you a message: {$preview}", [
                'pref_key' => 'dm_messages',
                'meta' => ['community_tab' => 'chat', 'profile_user_id' => $uid],
            ]);
        } catch (Throwable $ignore) {}
        communityRespond('success');
    }

    if ($action === 'highlight_like' && $method === 'POST') {
        $hKey = trim((string)($data['highlight_key'] ?? ''));
        if ($hKey === '' || strlen($hKey) > 80 || !preg_match('/^m\d+_(bat|bowl)_[a-z0-9]+$/i', $hKey)) {
            communityRespond('error', ['message' => 'Invalid highlight.'], 422);
        }
        $chk = $pdo->prepare('SELECT 1 FROM community_highlight_likes WHERE highlight_key = ? AND user_id = ?');
        $chk->execute([$hKey, $uid]);
        if ($chk->fetchColumn()) {
            $pdo->prepare('DELETE FROM community_highlight_likes WHERE highlight_key = ? AND user_id = ?')->execute([$hKey, $uid]);
            $liked = false;
        } else {
            $pdo->prepare('INSERT INTO community_highlight_likes (highlight_key, user_id) VALUES (?, ?)')->execute([$hKey, $uid]);
            $liked = true;
        }
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM community_highlight_likes WHERE highlight_key = ?');
        $cnt->execute([$hKey]);
        communityRespond('success', ['liked' => $liked, 'likes_count' => (int)$cnt->fetchColumn()]);
    }

    if ($action === 'highlight_comment' && $method === 'POST') {
        $hKey = trim((string)($data['highlight_key'] ?? ''));
        $body = trim((string)($data['body'] ?? ''));
        if ($hKey === '' || strlen($hKey) > 80 || !preg_match('/^m\d+_(bat|bowl)_[a-z0-9]+$/i', $hKey)) {
            communityRespond('error', ['message' => 'Invalid highlight.'], 422);
        }
        if ($body === '' || mb_strlen($body) > 280) {
            communityRespond('error', ['message' => 'Comment must be between 1 and 280 characters.'], 422);
        }
        $ins = $pdo->prepare('INSERT INTO community_highlight_comments (highlight_key, user_id, body) VALUES (?, ?, ?)');
        $ins->execute([$hKey, $uid, $body]);
        $cid = (int)$pdo->lastInsertId();

        $row = $pdo->prepare('SELECT c.id, c.highlight_key, c.user_id, c.body, c.created_at, u.name, u.profile_image FROM community_highlight_comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?');
        $row->execute([$cid]);
        $comment = $row->fetch(PDO::FETCH_ASSOC);
        $comment['id'] = (int)$comment['id'];
        $comment['user_id'] = (int)$comment['user_id'];
        $comment['can_delete'] = true;

        try {
            $otherSt = $pdo->prepare('SELECT DISTINCT user_id FROM community_highlight_comments WHERE highlight_key = ? AND user_id <> ? LIMIT 25');
            $otherSt->execute([$hKey, $uid]);
            $otherIds = array_map('intval', $otherSt->fetchAll(PDO::FETCH_COLUMN));
            $hlMatchId = preg_match('/^m(\d+)_/', $hKey, $hm) ? (int)$hm[1] : null;
            if ($otherIds) {
                $actorName = trim((string)($comment['name'] ?? 'A player'));
                cricNotifyInbox($pdo, $otherIds, "hl_reply:{$cid}", "{$actorName} replied on a match highlight you commented on.", [
                    'pref_key' => 'feed_reply',
                    'meta' => array_filter(['community_tab' => 'feed', 'match_id' => $hlMatchId]),
                ]);
            }
        } catch (Throwable $ignore) {}

        $cnt = $pdo->prepare('SELECT COUNT(*) FROM community_highlight_comments WHERE highlight_key = ?');
        $cnt->execute([$hKey]);
        communityRespond('success', [
            'comment' => $comment,
            'comments_count' => (int)$cnt->fetchColumn(),
            'latest_comment' => $comment
        ]);
    }

    if ($action === 'highlight_comment_delete' && $method === 'POST') {
        $commentId = (int)($data['comment_id'] ?? 0);
        $get = $pdo->prepare('SELECT highlight_key FROM community_highlight_comments WHERE id = ? AND user_id = ?');
        $get->execute([$commentId, $uid]);
        $hKey = (string)$get->fetchColumn();
        if ($hKey === '') communityRespond('error', ['message' => 'Comment not found or not allowed.'], 404);
        $pdo->prepare('DELETE FROM community_highlight_comments WHERE id = ? AND user_id = ?')->execute([$commentId, $uid]);

        $cnt = $pdo->prepare('SELECT COUNT(*) FROM community_highlight_comments WHERE highlight_key = ?');
        $cnt->execute([$hKey]);
        $qLast = $pdo->prepare('SELECT c.id, c.highlight_key, c.user_id, c.body, c.created_at, u.name, u.profile_image FROM community_highlight_comments c JOIN users u ON u.id = c.user_id WHERE c.highlight_key = ? ORDER BY c.id DESC LIMIT 1');
        $qLast->execute([$hKey]);
        $latest = $qLast->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($latest) { $latest['id'] = (int)$latest['id']; $latest['user_id'] = (int)$latest['user_id']; }
        communityRespond('success', [
            'highlight_key' => $hKey,
            'comments_count' => (int)$cnt->fetchColumn(),
            'latest_comment' => $latest
        ]);
    }

    if ($action === 'save_availability' && $method === 'POST') {
        $isAvail = !empty($data['is_available']) ? 1 : 0;
        $days = mb_substr(trim((string)($data['availability_days'] ?? '')), 0, 80);
        $formats = mb_substr(trim((string)($data['availability_formats'] ?? '')), 0, 80);
        $note = mb_substr(trim((string)($data['availability_note'] ?? '')), 0, 160);
        $city = mb_substr(trim((string)($data['city'] ?? '')), 0, 100);
        $role = mb_substr(trim((string)($data['cricket_role'] ?? '')), 0, 50);

        $sets = ['is_available = ?', 'availability_days = ?', 'availability_formats = ?', 'availability_note = ?', 'availability_updated_at = CURRENT_TIMESTAMP'];
        $vals = [$isAvail, $days, $formats, $note];
        if ($city !== '') { $sets[] = 'city = ?'; $vals[] = $city; }
        if ($role !== '') { $sets[] = 'cricket_role = ?'; $vals[] = $role; }
        $vals[] = $uid;

        $st = $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $st->execute($vals);

        $rowSt = $pdo->prepare('SELECT id, name, city, cricket_role, is_available, availability_days, availability_formats, availability_note FROM users WHERE id = ? LIMIT 1');
        $rowSt->execute([$uid]);
        $uAvail = $rowSt->fetch(PDO::FETCH_ASSOC) ?: [];
        if ($uAvail) {
            $uAvail['id'] = (int)$uAvail['id'];
            $uAvail['cricket_id'] = communityPlayerCode($uAvail['id']);
            $uAvail['is_available'] = (int)($uAvail['is_available'] ?? 0);
        }
        communityRespond('success', ['availability' => $uAvail]);
    }

    if ($action === 'opponent_create' && $method === 'POST') {
        $teamId = !empty($data['team_id']) ? (int)$data['team_id'] : null;
        $teamName = mb_substr(trim((string)($data['team_name'] ?? '')), 0, 120);
        $city = mb_substr(trim((string)($data['city'] ?? '')), 0, 100);
        $groundName = mb_substr(trim((string)($data['ground_name'] ?? '')), 0, 160);
        $matchDate = trim((string)($data['match_date'] ?? ''));
        $slot = strtolower(trim((string)($data['time_slot'] ?? 'morning')));
        $overs = mb_substr(trim((string)($data['overs'] ?? 'T20')), 0, 30) ?: 'T20';
        $ball = strtolower(trim((string)($data['ball_type'] ?? 'tennis')));
        $feeSplit = mb_substr(trim((string)($data['fee_split'] ?? 'Split Ground Fee')), 0, 80);
        $notes = mb_substr(trim((string)($data['notes'] ?? '')), 0, 500);

        if ($teamId && $teamName === '') {
            $tSt = $pdo->prepare('SELECT name FROM teams WHERE id = ? LIMIT 1');
            $tSt->execute([$teamId]);
            $teamName = (string)($tSt->fetchColumn() ?: '');
        }
        if ($teamName === '' || $city === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $matchDate)) {
            communityRespond('error', ['message' => 'Enter Team Name, City, and a valid Match Date.'], 422);
        }
        if (!in_array($slot, ['morning', 'afternoon', 'evening', 'flexible'], true)) $slot = 'morning';
        if (!in_array($ball, ['tennis', 'leather', 'other'], true)) $ball = 'tennis';

        $ins = $pdo->prepare('INSERT INTO opponent_challenges (user_id, team_id, team_name, city, ground_name, match_date, time_slot, overs, ball_type, fee_split, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$uid, $teamId, $teamName, $city, $groundName, $matchDate, $slot, $overs, $ball, $feeSplit, $notes]);
        $challengeId = (int)$pdo->lastInsertId();
        cricNotifyAdmins($pdo, 'opponent_challenge', $challengeId, 'New opponent challenge', "{$teamName} seeks opponent on {$matchDate} in {$city} [#{$challengeId}].", false);
        communityRespond('success', ['id' => $challengeId]);
    }

    if ($action === 'opponent_request' && $method === 'POST') {
        $cid = (int)($data['challenge_id'] ?? 0);
        $teamId = !empty($data['challenger_team_id']) ? (int)$data['challenger_team_id'] : null;
        $teamName = mb_substr(trim((string)($data['challenger_team_name'] ?? '')), 0, 120);
        $msg = mb_substr(trim((string)($data['message'] ?? '')), 0, 300);

        $cSt = $pdo->prepare('SELECT id, user_id, team_name, match_date, status FROM opponent_challenges WHERE id = ? LIMIT 1');
        $cSt->execute([$cid]);
        $challenge = $cSt->fetch(PDO::FETCH_ASSOC);
        if (!$challenge) communityRespond('error', ['message' => 'Challenge not found.'], 404);
        if ((int)$challenge['user_id'] === $uid) communityRespond('error', ['message' => 'You cannot challenge your own post.'], 422);
        if ($challenge['status'] !== 'open') communityRespond('error', ['message' => 'This opponent challenge is no longer open.'], 422);

        if ($teamId && $teamName === '') {
            $tSt = $pdo->prepare('SELECT name FROM teams WHERE id = ? LIMIT 1');
            $tSt->execute([$teamId]);
            $teamName = (string)($tSt->fetchColumn() ?: '');
        }
        if ($teamName === '') communityRespond('error', ['message' => 'Enter your team name to send a match challenge.'], 422);

        $uNameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
        $uNameStmt->execute([$uid]);
        $senderName = (string)($uNameStmt->fetchColumn() ?: 'A captain');

        $ins = $pdo->prepare("INSERT INTO opponent_challenge_requests (challenge_id, challenger_user_id, challenger_team_id, challenger_team_name, message, status)
            VALUES (?, ?, ?, ?, ?, 'pending')
            ON DUPLICATE KEY UPDATE challenger_team_id = VALUES(challenger_team_id), challenger_team_name = VALUES(challenger_team_name), message = VALUES(message), status = 'pending'");
        $ins->execute([$cid, $uid, $teamId, $teamName, $msg]);

        communityPushNotify(
            $pdo,
            (int)$challenge['user_id'],
            "opp_challenge:{$cid}:{$uid}",
            "{$teamName} ({$senderName}) challenged {$challenge['team_name']} for {$challenge['match_date']}.",
            ['pref_key' => 'feed_promotions', 'meta' => ['community_tab' => 'opponents', 'challenge_id' => $cid]]
        );
        communityRespond('success', ['message' => 'Match challenge sent!']);
    }

    if ($action === 'opponent_decide' && $method === 'POST') {
        $reqId = (int)($data['request_id'] ?? 0);
        $decision = strtolower(trim((string)($data['decision'] ?? '')));
        if (!in_array($decision, ['accepted', 'declined'], true)) {
            communityRespond('error', ['message' => 'Invalid decision.'], 422);
        }
        $q = $pdo->prepare("SELECT r.id, r.challenge_id, r.challenger_user_id, r.challenger_team_name, c.user_id AS host_user_id, c.team_name AS host_team_name, c.match_date
            FROM opponent_challenge_requests r
            JOIN opponent_challenges c ON c.id = r.challenge_id
            WHERE r.id = ? LIMIT 1");
        $q->execute([$reqId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['host_user_id'] !== $uid) {
            communityRespond('error', ['message' => 'Only the challenge host can decide.'], 403);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE opponent_challenge_requests SET status = ? WHERE id = ?')->execute([$decision, $reqId]);
            if ($decision === 'accepted') {
                $pdo->prepare("UPDATE opponent_challenge_requests SET status = 'declined' WHERE challenge_id = ? AND id <> ? AND status = 'pending'")
                    ->execute([(int)$row['challenge_id'], $reqId]);
                $pdo->prepare("UPDATE opponent_challenges SET status = 'matched', accepted_request_id = ? WHERE id = ?")
                    ->execute([$reqId, (int)$row['challenge_id']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        communityPushNotify(
            $pdo,
            (int)$row['challenger_user_id'],
            "challenge_decision:{$row['challenge_id']}:{$reqId}:{$decision}",
            $decision === 'accepted'
                ? "{$row['host_team_name']} accepted your match challenge for {$row['match_date']}!"
                : "{$row['host_team_name']} declined your match challenge for {$row['match_date']}.",
            ['pref_key' => 'feed_promotions', 'meta' => ['community_tab' => 'opponents', 'challenge_id' => (int)$row['challenge_id']]]
        );
        communityRespond('success', ['decision' => $decision]);
    }

    if ($action === 'opponent_close' && $method === 'POST') {
        $cid = (int)($data['challenge_id'] ?? 0);
        $st = $pdo->prepare("UPDATE opponent_challenges SET status = 'closed' WHERE id = ? AND user_id = ?");
        $st->execute([$cid, $uid]);
        if (!$st->rowCount()) communityRespond('error', ['message' => 'Challenge not found or unauthorized.'], 404);
        communityRespond('success');
    }

    if ($action === 'scout_shortlist' && $method === 'POST') {
        $playerId = (int)($data['player_id'] ?? 0);
        $remove = !empty($data['remove']);
        $teamId = !empty($data['target_team_id']) ? (int)$data['target_team_id'] : null;
        $note = mb_substr(trim((string)($data['note'] ?? '')), 0, 200);
        if ($playerId < 1 || $playerId === $uid) {
            communityRespond('error', ['message' => 'Select another valid player.'], 422);
        }
        if ($remove) {
            $pdo->prepare('DELETE FROM scouting_shortlists WHERE scout_user_id = ? AND player_id = ?')->execute([$uid, $playerId]);
            communityRespond('success', ['shortlisted' => false]);
        }
        $pdo->prepare("INSERT INTO scouting_shortlists (scout_user_id, player_id, target_team_id, note, status)
            VALUES (?, ?, ?, ?, 'shortlisted')
            ON DUPLICATE KEY UPDATE target_team_id = COALESCE(VALUES(target_team_id), target_team_id), note = IF(VALUES(note) <> '', VALUES(note), note)")
            ->execute([$uid, $playerId, $teamId, $note]);
        communityRespond('success', ['shortlisted' => true]);
    }

    if ($action === 'scout_invite' && $method === 'POST') {
        $playerId = (int)($data['player_id'] ?? 0);
        $teamId = !empty($data['team_id']) ? (int)$data['team_id'] : null;
        $teamName = mb_substr(trim((string)($data['team_name'] ?? '')), 0, 100);
        $note = mb_substr(trim((string)($data['note'] ?? '')), 0, 300);
        if ($playerId < 1 || $playerId === $uid) {
            communityRespond('error', ['message' => 'Select a valid player to recruit.'], 422);
        }
        if ($teamId && $teamName === '') {
            $tSt = $pdo->prepare('SELECT name FROM teams WHERE id = ? LIMIT 1');
            $tSt->execute([$teamId]);
            $teamName = (string)($tSt->fetchColumn() ?: '');
        }
        $uSt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
        $uSt->execute([$uid]);
        $scoutName = (string)($uSt->fetchColumn() ?: 'A captain');

        $inviteMsg = $teamName !== ''
            ? "Recruitment Invite for {$teamName}: " . ($note !== '' ? $note : "We would love to have you play for {$teamName}!")
            : ("Player Recruitment Invite from {$scoutName}: " . ($note !== '' ? $note : "Interested in adding you to our squad!"));

        $msgStmt = $pdo->prepare('INSERT INTO community_messages (sender_id, recipient_id, body) SELECT ?, id, ? FROM users WHERE id = ?');
        $msgStmt->execute([$uid, $inviteMsg, $playerId]);
        if (!$msgStmt->rowCount()) communityRespond('error', ['message' => 'Player not found.'], 404);

        $pdo->prepare("INSERT INTO scouting_shortlists (scout_user_id, player_id, target_team_id, note, status)
            VALUES (?, ?, ?, ?, 'invited')
            ON DUPLICATE KEY UPDATE status = 'invited', target_team_id = COALESCE(VALUES(target_team_id), target_team_id), note = IF(VALUES(note) <> '', VALUES(note), note)")
            ->execute([$uid, $playerId, $teamId, $note]);

        communityPushNotify(
            $pdo,
            $playerId,
            "scout_invite:{$uid}:" . ($teamId ?: 0),
            "{$scoutName}" . ($teamName !== '' ? " ({$teamName})" : '') . " sent you a team recruitment invite.",
            ['pref_key' => 'dm_messages', 'meta' => ['community_tab' => 'chat', 'profile_user_id' => $uid]]
        );
        communityRespond('success', ['message' => 'Recruitment invite sent!']);
    }

    communityRespond('error', ['message' => 'Unknown community action.'], 404);
} catch (Throwable $e) {
    error_log('Community API: ' . $e->getMessage());
    communityRespond('error', ['message' => 'Could not complete the request. Please try again.'], 500);
}
