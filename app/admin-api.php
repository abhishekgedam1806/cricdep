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
            $stmt = $pdo->query("SELECT t.id, t.name, t.captain, t.city, t.logo, t.matches_played, t.wins, t.win_percentage, t.is_verified, t.color, t.owner_id, u.name AS owner_name FROM teams t LEFT JOIN users u ON u.id = t.owner_id WHERE t.status='active' ORDER BY t.name ASC");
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $stmt = $pdo->prepare("DELETE FROM teams WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Deleted Team #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_matches':
        try {
            $stmt = $pdo->query("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time, m.created_by, m.primary_scorer_id, m.umpire_user_id, m.stream_url, m.tournament_id, u_org.name AS organizer_name, u_sc.name AS scorer_name, t.name AS tournament_name FROM matches m LEFT JOIN users u_org ON m.created_by = u_org.id LEFT JOIN users u_sc ON m.primary_scorer_id = u_sc.id LEFT JOIN tournaments t ON m.tournament_id = t.id ORDER BY m.id DESC");
            $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($matches as &$m) {
                $m['match_code'] = adminEntityCode('CD-M', $m['id'], 5);
                $m['tournament_code'] = !empty($m['tournament_id']) ? adminEntityCode('CD-T', $m['tournament_id'], 4) : '';
                $m['organizer_code'] = !empty($m['created_by']) ? adminEntityCode('CD-P', $m['created_by'], 4) : '';
                $scUid = !empty($m['primary_scorer_id']) ? (int)$m['primary_scorer_id'] : (int)($m['created_by'] ?? 0);
                $m['scorer_code'] = $scUid > 0 ? adminEntityCode('CD-P', $scUid, 4) : '';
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
                logAdminAction($pdo, "Force cancelled Match #$id");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_tournaments':
        try {
            $stmt = $pdo->query("SELECT t.id, t.name, t.teams_count, t.matches_count, t.status, t.privacy, t.created_by, u.name AS organizer_name FROM tournaments t LEFT JOIN users u ON u.id = t.created_by WHERE t.status!='pending_approval' ORDER BY t.id DESC");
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
            $stmt = $pdo->query("SELECT g.id, g.name, g.area, g.city, g.address, g.latitude, g.longitude, g.status, g.pitch_type,
                g.facilities, g.contact_details, g.created_by,
                d.owner_user_id, d.contact_name, d.contact_phone, d.fee_per_hour, d.fee_per_match, d.fee_per_day,
                d.services, d.ground_size, d.description, d.availability, d.map_link,
                lu.name AS listed_by_name,
                COALESCE(NULLIF(CONCAT_WS(', ', NULLIF(g.area, ''), NULLIF(g.city, '')), ''), g.address, g.city) AS location,
                (SELECT COUNT(*) FROM matches m WHERE m.ground_id = g.id OR LOWER(TRIM(m.venue)) = LOWER(TRIM(g.name))) AS match_count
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            
            // Check if matches have been played here
            $stmtC = $pdo->prepare("SELECT COUNT(*) FROM matches WHERE ground_id = ?");
            $stmtC->execute([$id]);
            $count = $stmtC->fetchColumn();

            if ($count > 0) {
                // Soft delete / suspend to protect historical data
                $stmt = $pdo->prepare("UPDATE grounds SET status = 'suspended' WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Suspended Ground #$id (has historical matches)");
            } else {
                $stmt = $pdo->prepare("DELETE FROM grounds WHERE id = ?");
                $stmt->execute([$id]);
                logAdminAction($pdo, "Deleted Ground #$id");
            }
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_announcements':
        try {
            $stmt = $pdo->query("SELECT id, title, content, target_role, status FROM announcements ORDER BY id DESC");
            $ann = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "data" => $ann]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'create_announcement':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $title = $data['title'];
            $content = $data['content'];
            $role = isset($data['target_role']) ? $data['target_role'] : 'all';
            
            $stmt = $pdo->prepare("INSERT INTO announcements (title, content, target_role, status) VALUES (?, ?, ?, 'active')");
            $stmt->execute([$title, $content, $role]);
            $annId = (int)$pdo->lastInsertId();
            logAdminAction($pdo, "Created announcement: '$title'");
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
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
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
            $stmt = $pdo->prepare("DELETE FROM announcements WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Deleted Announcement #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'list_banners':
    case 'create_banner':
    case 'update_banner':
    case 'delete_banner':
        try {
            if ($action === 'list_banners') {
                $rows = $pdo->query("SELECT * FROM banners ORDER BY priority DESC,id DESC")->fetchAll(PDO::FETCH_ASSOC);
                echo json_encode(['status'=>'success','data'=>$rows]);
                break;
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                throw new InvalidArgumentException('Expected a JSON submission.');
            }
            $data = json_decode(file_get_contents('php://input'), true);
            $id = (int)($data['id'] ?? 0);
            if ($action !== 'create_banner' && $id < 1) throw new InvalidArgumentException('Choose a banner.');
            if ($action === 'delete_banner') {
                $pdo->prepare("DELETE FROM banners WHERE id=?")->execute([$id]);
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
                if (str_starts_with($url,'data:image/webp;base64,')) {
                    $bytes = base64_decode(substr($url,23),true);
                    $size = $bytes ? @getimagesizefromstring($bytes) : false;
                    if (!$size || $size[2] !== IMAGETYPE_WEBP || strlen($bytes)>1048576 || $size[0]>1600 || $size[1]>1600) throw new InvalidArgumentException('Invalid WebP upload.');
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
            $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings");
            $settings = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "data" => $settings]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'save_settings':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            foreach ($data['settings'] as $item) {
                $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
                $stmt->execute([$item['key'], $item['val'], $item['val']]);
            }
            logAdminAction($pdo, "Updated platform operating cricket parameters");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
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
            $stmt = $pdo->query("SELECT * FROM errors WHERE status='pending' ORDER BY id DESC");
            $errors = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "data" => $errors]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'resolve_error':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            
            $stmt = $pdo->prepare("UPDATE errors SET status = 'resolved' WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Resolved error log #$id");
            echo json_encode(["status" => "success"]);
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
                    $validImg = false;
                    if (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,([A-Za-z0-9+\/=]+)$/i', $imgVal, $m)) {
                        $bytes = base64_decode($m[2], true);
                        $info = ($bytes !== false && strlen($bytes) <= 2097152) ? @getimagesizefromstring($bytes) : false;
                        if ($info && in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
                            $validImg = $imgVal;
                        }
                    } elseif (preg_match('/^(?:assets\/images\/avatars\/[A-Za-z0-9_.-]+\.(?:png|jpg|jpeg|webp)(?:\?v=[0-9]+)?|uploads\/[A-Za-z0-9_.\/-]+\.(?:png|jpg|jpeg|webp))$/i', ltrim($imgVal, '/'))) {
                        $validImg = ltrim($imgVal, '/');
                    } elseif (strlen($imgVal) <= 512 && filter_var($imgVal, FILTER_VALIDATE_URL) && in_array(parse_url($imgVal, PHP_URL_SCHEME), ['http', 'https'], true)) {
                        $validImg = $imgVal;
                    }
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Deleted User #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'edit_team':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $name = formatTeamName(trim($data['name']));
            $captain = trim($data['captain']);
            $logo = !empty($data['logo']) ? trim($data['logo']) : null;
            $matches_played = (int)$data['matches_played'];
            $wins = (int)$data['wins'];
            $win_percentage = (float)$data['win_percentage'];
            
            $stmt = $pdo->prepare("UPDATE teams SET name = ?, captain = ?, logo = ?, matches_played = ?, wins = ?, win_percentage = ? WHERE id = ?");
            $stmt->execute([$name, $captain, $logo, $matches_played, $wins, $win_percentage, $id]);
            logAdminAction($pdo, "Edited details of Team #$id ($name)");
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
                    $matchData['verdict'] = $winner ? "$winner won" : "";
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            
            $stmtM = $pdo->prepare("SELECT id, team1, team2, winner, status, is_finalized, match_data FROM matches WHERE id = ? LIMIT 1");
            $stmtM->execute([$id]);
            $matchRow = $stmtM->fetch(PDO::FETCH_ASSOC);
            $pdo->beginTransaction();
            if ($matchRow && function_exists('cricRollbackDeletedMatchStats')) {
                cricRollbackDeletedMatchStats($pdo, $matchRow);
            }
            $stmt = $pdo->prepare("DELETE FROM matches WHERE id = ?");
            $stmt->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Match #$id (stats rolled back)");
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
            $name = formatTeamName(trim((string)($data['name'] ?? '')));
            $teams_count = (int)($data['teams_count'] ?? 0);
            $matches_count = (int)($data['matches_count'] ?? 0);
            $status = trim((string)($data['status'] ?? 'upcoming'));
            $privacy = strtolower(trim((string)($data['privacy'] ?? 'public')));
            if (!in_array($privacy, ['public', 'private'], true)) $privacy = 'public';

            $stmt = $pdo->prepare("UPDATE tournaments SET name = ?, teams_count = ?, matches_count = ?, status = ?, privacy = ? WHERE id = ?");
            $stmt->execute([$name, $teams_count, $matches_count, $status, $privacy, $id]);
            logAdminAction($pdo, "Edited details of Tournament #$id ($name)");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'delete_tournament':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            
            $stmt = $pdo->prepare("DELETE FROM tournaments WHERE id = ?");
            $stmt->execute([$id]);
            logAdminAction($pdo, "Deleted Tournament #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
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
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE grounds SET name=?, normalized_name=?, area=?, city=?, address=?, latitude=?, longitude=?, pitch_type=?, facilities=?, contact_details=?, status=? WHERE id=?");
            $stmt->execute([$name, $norm, $area, $city, $address, $lat, $lng, $pitchType, $facilities, $contactPhone !== '' ? $contactPhone : null, $status, $id]);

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
            $unread = (int)$pdo->query("SELECT COUNT(*) FROM admin_notifications WHERE is_read = 0")->fetchColumn();
            $rows = $pdo->query("SELECT id, kind, ref_id, title, message, is_read, created_at FROM admin_notifications ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(["status" => "success", "unread" => $unread, "data" => $rows]);
        } catch (Throwable $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    case 'mark_admin_notifications_read':
        try {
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true) ?: [];
            $notifId = isset($data['id']) ? (int)$data['id'] : 0;
            if ($notifId > 0) {
                $st = $pdo->prepare("UPDATE admin_notifications SET is_read = 1 WHERE id = ?");
                $st->execute([$notifId]);
            } else {
                $pdo->exec("UPDATE admin_notifications SET is_read = 1 WHERE is_read = 0");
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
            $pdo->prepare("DELETE FROM community_posts WHERE id = ?")->execute([$id]);
            logAdminAction($pdo, "Deleted Community Post #$id");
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
            $pdo->prepare("DELETE FROM community_comments WHERE id = ?")->execute([$id]);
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
            $pdo->prepare("DELETE FROM community_highlight_comments WHERE id = ?")->execute([$id]);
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
            $pdo->prepare("DELETE FROM opponent_challenges WHERE id = ?")->execute([$id]);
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
            $pdo->prepare("DELETE FROM community_messages WHERE id = ?")->execute([$id]);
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
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE matches SET series_id = NULL WHERE series_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM series WHERE id = ?")->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Series #$id");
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
            $pdo->beginTransaction();
            if (adminTableExists($pdo, 'official_opportunity_applications')) {
                $pdo->prepare("DELETE FROM official_opportunity_applications WHERE opportunity_id = ?")->execute([$id]);
            }
            $pdo->prepare("DELETE FROM official_opportunities WHERE id = ?")->execute([$id]);
            $pdo->commit();
            logAdminAction($pdo, "Deleted Official Gig #$id");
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
            $pdo->prepare("DELETE FROM official_reviews WHERE id = ?")->execute([$id]);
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
            $pdo->prepare("DELETE FROM ground_bookings WHERE id = ?")->execute([$id]);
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
            $pdo->prepare("DELETE FROM ground_reviews WHERE id = ?")->execute([$id]);
            logAdminAction($pdo, "Deleted Ground Review #$id");
            echo json_encode(["status" => "success"]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    default:
        echo json_encode(["status" => "error", "message" => "Invalid admin API action"]);
        break;
}
?>
