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

switch ($action) {
    case 'dashboard_stats':
        try {
            // Count queries
            $usersCount = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            $teamsCount = $pdo->query("SELECT COUNT(*) FROM teams WHERE status='active'")->fetchColumn();
            $liveMatchesCount = $pdo->query("SELECT COUNT(*) FROM matches WHERE status='running'")->fetchColumn();
            $tournCount = $pdo->query("SELECT COUNT(*) FROM tournaments WHERE status!='pending_approval'")->fetchColumn();
            $matchesCount = $pdo->query("SELECT COUNT(*) FROM matches")->fetchColumn();
            $reportsCount = $pdo->query("SELECT COUNT(*) FROM reports WHERE status='pending'")->fetchColumn();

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
            $stmt = $pdo->query("SELECT id, name, mobile, email, city, cricket_role, profile_image, role, status FROM users ORDER BY id DESC");
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $officialMap = [];
            try {
                $rStmt = $pdo->query("SELECT user_id, role, status FROM cricket_role_profiles WHERE status IN ('approved','pending')");
                foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                    $uid = (int)$rr['user_id'];
                    $officialMap[$uid][] = [
                        'role' => $rr['role'],
                        'status' => $rr['status'],
                        'code' => adminEntityCode(adminOfficialPrefix($rr['role']), $uid, 4)
                    ];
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
            $stmt = $pdo->query("SELECT m.id, m.title, m.team1, m.team2, m.venue, m.status, m.winner, m.start_time, m.created_by, m.primary_scorer_id, m.tournament_id, u_org.name AS organizer_name, u_sc.name AS scorer_name, t.name AS tournament_name FROM matches m LEFT JOIN users u_org ON m.created_by = u_org.id LEFT JOIN users u_sc ON m.primary_scorer_id = u_sc.id LEFT JOIN tournaments t ON m.tournament_id = t.id ORDER BY m.id DESC");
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
            $stmt = $pdo->query("SELECT t.id, t.name, t.teams_count, t.matches_count, t.status, t.created_by, u.name AS organizer_name FROM tournaments t LEFT JOIN users u ON u.id = t.created_by WHERE t.status!='pending_approval' ORDER BY t.id DESC");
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $type = $data['type']; // 'sms' or 'email'
            $msg = $data['message'];
            logAdminAction($pdo, "Broadcasted $type alert: '" . substr($msg, 0, 30) . "...'");
            try {
                $uStmt = $pdo->query("SELECT id FROM users WHERE status = 'active' LIMIT 250");
                $uIds = array_map('intval', $uStmt->fetchAll(PDO::FETCH_COLUMN));
                if ($uIds && trim((string)$msg) !== '') {
                    cricNotifyInbox($pdo, $uIds, "admin_bcast:" . time(), "Announcement: " . mb_substr(trim((string)$msg), 0, 120), [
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

    case 'edit_user_full':
        try {
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $name = formatTeamName(trim($data['name']));
            $mobile = trim($data['mobile']);
            $email = !empty($data['email']) ? trim($data['email']) : null;
            $role = trim($data['role']);
            $status = trim($data['status']);
            
            $stmt = $pdo->prepare("UPDATE users SET name = ?, mobile = ?, email = ?, role = ?, status = ? WHERE id = ?");
            $stmt->execute([$name, $mobile, $email, $role, $status, $id]);
            logAdminAction($pdo, "Edited details of User #$id ($name)");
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $title = trim($data['title']);
            $team1 = trim($data['team1']);
            $team2 = trim($data['team2']);
            $venue = trim($data['venue']);
            $status = trim($data['status']);
            $winner = !empty($data['winner']) ? trim($data['winner']) : null;
            $start_time = trim($data['start_time']);
            
            // Fetch existing match data and update its fields too to avoid inconsistencies
            $stmt = $pdo->prepare("SELECT match_data FROM matches WHERE id = ?");
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            $matchDataJson = $existing ? $existing['match_data'] : '';
            
            if (!empty($matchDataJson)) {
                $matchData = json_decode($matchDataJson, true);
                $matchData['title'] = $title;
                $matchData['teams'] = [$team1, $team2];
                $matchData['venue'] = $venue;
                $matchData['startTime'] = $start_time;
                $matchData['verdict'] = $winner ? "$winner won" : "";
                $matchDataJson = json_encode($matchData);
            }
            
            $stmt = $pdo->prepare("UPDATE matches SET title = ?, team1 = ?, team2 = ?, venue = ?, status = ?, winner = ?, start_time = ?, match_data = ? WHERE id = ?");
            $stmt->execute([$title, $team1, $team2, $venue, $status, $winner, $start_time, $matchDataJson, $id]);
            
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
            $json = file_get_contents("php://input");
            $data = json_decode($json, true);
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $name = formatTeamName(trim($data['name']));
            $teams_count = (int)$data['teams_count'];
            $matches_count = (int)$data['matches_count'];
            $status = trim($data['status']);
            
            $stmt = $pdo->prepare("UPDATE tournaments SET name = ?, teams_count = ?, matches_count = ?, status = ? WHERE id = ?");
            $stmt->execute([$name, $teams_count, $matches_count, $status, $id]);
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

            echo json_encode(["status" => "success", "data" => $results]);
        } catch (PDOException $e) {
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        }
        break;

    default:
        echo json_encode(["status" => "error", "message" => "Invalid admin API action"]);
        break;
}
?>
