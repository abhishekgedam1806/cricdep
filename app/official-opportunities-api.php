<?php
// Routed through api.php so official opportunities reuse existing DB & session helpers.
if (!isset($action, $pdo) || !function_exists('getAuthenticatedSessionUser')) {
    http_response_code(404);
    exit;
}

function oppError($status, $message) {
    http_response_code($status);
    echo json_encode(['status' => 'error', 'message' => $message]);
}

function oppEnsureTables($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS official_opportunities (
        id INT AUTO_INCREMENT PRIMARY KEY,
        posted_by INT NOT NULL,
        role ENUM('scorer','umpire','commentator') NOT NULL,
        title VARCHAR(160) NOT NULL,
        match_date DATE NOT NULL,
        match_time VARCHAR(40) DEFAULT NULL,
        city VARCHAR(100) NOT NULL,
        ground_name VARCHAR(150) DEFAULT NULL,
        fee_amount DECIMAL(10,2) DEFAULT NULL,
        fee_unit ENUM('match','day','hour') NOT NULL DEFAULT 'match',
        description VARCHAR(500) DEFAULT NULL,
        slots INT NOT NULL DEFAULT 1,
        status ENUM('open','closed') NOT NULL DEFAULT 'open',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_opp_role_status (role, status),
        INDEX idx_opp_city (city),
        INDEX idx_opp_date (match_date),
        INDEX idx_opp_owner (posted_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS official_opportunity_applications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        opportunity_id INT NOT NULL,
        applicant_user_id INT NOT NULL,
        note VARCHAR(300) DEFAULT NULL,
        status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME DEFAULT NULL,
        UNIQUE KEY uniq_opp_user (opportunity_id, applicant_user_id),
        INDEX idx_opp_app_user (applicant_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

require_once __DIR__ . '/notify-helper.php';

function oppNotifyUser($pdo, $userId, $eventKey, $message, $prefKey = null) {
    $uid = (int)$userId;
    if ($uid <= 0 || $message === '') return;
    cricNotifyInbox($pdo, [$uid], $eventKey, mb_substr($message, 0, 255), [
        'pref_key' => $prefKey,
        'reset_unread' => true,
    ]);
}

try {
    oppEnsureTables($pdo);
    $viewer = getAuthenticatedSessionUser($pdo);
    $viewerId = $viewer ? (int)$viewer['id'] : 0;
    $viewerRole = strtolower(trim((string)($viewer['role'] ?? '')));
    $isAdmin = in_array($viewerRole, ['admin', 'super_admin'], true);

    if ($action === 'list_official_opportunities') {
        $scope = strtolower(trim((string)($_GET['scope'] ?? 'open')));
        $role = strtolower(trim((string)($_GET['role'] ?? '')));
        $city = trim((string)($_GET['city'] ?? ''));
        $q = trim((string)($_GET['q'] ?? ''));

        $where = ['1=1'];
        $params = [];
        if ($scope === 'mine') {
            if (!$viewerId) { oppError(401, 'Sign in to view your posted opportunities.'); exit; }
            $where[] = 'o.posted_by = ?';
            $params[] = $viewerId;
        } elseif ($scope === 'applied') {
            if (!$viewerId) { oppError(401, 'Sign in to view your applications.'); exit; }
            $where[] = 'EXISTS (SELECT 1 FROM official_opportunity_applications a0 WHERE a0.opportunity_id = o.id AND a0.applicant_user_id = ?)';
            $params[] = $viewerId;
        } else {
            $where[] = "o.status = 'open'";
        }

        if (in_array($role, ['scorer', 'umpire', 'commentator'], true)) {
            $where[] = 'o.role = ?';
            $params[] = $role;
        }
        if ($city !== '') {
            $where[] = 'LOWER(TRIM(o.city)) = LOWER(TRIM(?))';
            $params[] = $city;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(o.title LIKE ? OR o.city LIKE ? OR COALESCE(o.ground_name, "") LIKE ? OR COALESCE(o.description, "") LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        $whereSql = implode(' AND ', $where);
        $sql = "SELECT o.*, u.name AS poster_name,
            (SELECT COUNT(*) FROM official_opportunity_applications a1 WHERE a1.opportunity_id = o.id) AS applications_count,
            (SELECT COUNT(*) FROM official_opportunity_applications a2 WHERE a2.opportunity_id = o.id AND a2.status = 'accepted') AS accepted_count,
            mya.status AS my_application_status,
            mya.note AS my_application_note,
            mya.id AS my_application_id
            FROM official_opportunities o
            JOIN users u ON u.id = o.posted_by
            LEFT JOIN official_opportunity_applications mya ON mya.opportunity_id = o.id AND mya.applicant_user_id = ?
            WHERE $whereSql
            ORDER BY (o.status = 'open') DESC, o.match_date ASC, o.id DESC
            LIMIT 80";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$viewerId], $params));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['posted_by'] = (int)$r['posted_by'];
            $r['slots'] = (int)$r['slots'];
            $r['applications_count'] = (int)$r['applications_count'];
            $r['accepted_count'] = (int)$r['accepted_count'];
            $r['fee_amount'] = $r['fee_amount'] !== null ? (float)$r['fee_amount'] : null;
            $r['is_owner'] = $viewerId > 0 && ($r['posted_by'] === $viewerId || $isAdmin);
        }
        unset($r);

        $cities = $pdo->query("SELECT DISTINCT TRIM(city) AS c FROM official_opportunities WHERE TRIM(city) <> '' ORDER BY c ASC")->fetchAll(PDO::FETCH_COLUMN);
        echo json_encode(['status' => 'success', 'data' => $rows, 'filters' => ['cities' => array_values($cities)]]);
        exit;
    }

    if ($action === 'create_official_opportunity') {
        $authUser = requireAuthenticatedUser($pdo, 'Sign in to post an opportunity.');
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $role = strtolower(trim((string)($input['role'] ?? '')));
        if (!in_array($role, ['scorer', 'umpire', 'commentator'], true)) {
            oppError(400, 'Select a valid official role (scorer, umpire or commentator).');
            exit;
        }
        $title = trim((string)($input['title'] ?? ''));
        $matchDate = trim((string)($input['match_date'] ?? ''));
        $matchTime = trim((string)($input['match_time'] ?? ''));
        $city = trim((string)($input['city'] ?? ''));
        $groundName = trim((string)($input['ground_name'] ?? ''));
        $desc = trim((string)($input['description'] ?? ''));
        $feeRaw = $input['fee_amount'] ?? '';
        $feeUnit = strtolower(trim((string)($input['fee_unit'] ?? 'match')));
        $slots = max(1, min(20, (int)($input['slots'] ?? 1)));

        if ($title === '' || mb_strlen($title) > 160) { oppError(400, 'Enter a title (up to 160 chars).'); exit; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $matchDate)) { oppError(400, 'Select a valid match date.'); exit; }
        if ($city === '' || mb_strlen($city) > 100) { oppError(400, 'Enter a city name.'); exit; }
        if (!in_array($feeUnit, ['match', 'day', 'hour'], true)) $feeUnit = 'match';
        $feeVal = null;
        if ($feeRaw !== '' && $feeRaw !== null) {
            if (!is_numeric($feeRaw) || (float)$feeRaw < 0 || (float)$feeRaw > 9999999) {
                oppError(400, 'Enter a valid fee amount.');
                exit;
            }
            $feeVal = round((float)$feeRaw, 2);
        }

        $stmt = $pdo->prepare("INSERT INTO official_opportunities (posted_by, role, title, match_date, match_time, city, ground_name, fee_amount, fee_unit, description, slots, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open')");
        $stmt->execute([
            (int)$authUser['id'], $role, $title, $matchDate,
            $matchTime !== '' ? mb_substr($matchTime, 0, 40) : null,
            $city,
            $groundName !== '' ? mb_substr($groundName, 0, 150) : null,
            $feeVal, $feeUnit,
            $desc !== '' ? mb_substr($desc, 0, 500) : null,
            $slots
        ]);
        $oppId = (int)$pdo->lastInsertId();
        $roleLabel = $role === 'scorer' ? 'Scorer' : ($role === 'umpire' ? 'Umpire' : 'Commentator');
        $feePart = $feeVal !== null ? ' · ₹' . number_format($feeVal, ($feeVal == floor($feeVal)) ? 0 : 2) . '/' . $feeUnit : '';
        $cityNorm = mb_strtolower(trim($city));
        $posterId = (int)$authUser['id'];
        $posterName = trim((string)($authUser['name'] ?? 'An organizer'));
        $notifiedCount = 0;
        try {
            if (mb_strlen($cityNorm) >= 3) {
                $targetStmt = $pdo->prepare("SELECT DISTINCT r.user_id
                    FROM cricket_role_profiles r
                    JOIN users u ON u.id = r.user_id
                    WHERE r.role = ? AND r.status = 'approved' AND r.user_id <> ?
                      AND (
                          LOWER(TRIM(r.service_location)) = ?
                          OR LOWER(TRIM(r.service_location)) LIKE ?
                          OR LOWER(TRIM(COALESCE(u.city, ''))) = ?
                      )
                    LIMIT 100");
                $targetStmt->execute([$role, $posterId, $cityNorm, '%' . $cityNorm . '%', $cityNorm]);
            } else {
                $targetStmt = $pdo->prepare("SELECT DISTINCT r.user_id
                    FROM cricket_role_profiles r
                    JOIN users u ON u.id = r.user_id
                    WHERE r.role = ? AND r.status = 'approved' AND r.user_id <> ?
                      AND (LOWER(TRIM(r.service_location)) = ? OR LOWER(TRIM(COALESCE(u.city, ''))) = ?)
                    LIMIT 100");
                $targetStmt->execute([$role, $posterId, $cityNorm, $cityNorm]);
            }
            $targets = $targetStmt->fetchAll(PDO::FETCH_COLUMN);
            $filteredTargets = cricFilterRecipientsBySetting($pdo, $targets, 'tourn_officials');
            $notifMsg = "New {$roleLabel} gig in {$city}: {$title}{$feePart}";
            foreach ($filteredTargets as $tid) {
                oppNotifyUser($pdo, (int)$tid, "opp_new:{$oppId}:{$tid}", $notifMsg, 'tourn_officials');
                $notifiedCount++;
            }
        } catch (Throwable $e) {
            error_log('Opportunity broadcast notify failed: ' . $e->getMessage());
        }
        try {
            cricNotifyAdmins($pdo, 'official_opportunity', $oppId, "New {$roleLabel} Opportunity", substr("{$posterName} posted in {$city}: {$title}{$feePart}", 0, 255), false);
        } catch (Throwable $e) {
            error_log('Opportunity admin notify failed: ' . $e->getMessage());
        }

        $respMsg = $notifiedCount > 0
            ? "Opportunity posted! {$notifiedCount} {$roleLabel}" . ($notifiedCount === 1 ? '' : 's') . " in {$city} notified."
            : 'Opportunity posted!';
        echo json_encode(['status' => 'success', 'id' => $oppId, 'notified_count' => $notifiedCount, 'message' => $respMsg]);
        exit;
    }

    if ($action === 'apply_official_opportunity') {
        $authUser = requireAuthenticatedUser($pdo, 'Sign in to apply for this opportunity.');
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $oppId = (int)($input['opportunity_id'] ?? 0);
        $note = trim((string)($input['note'] ?? ''));
        if ($oppId <= 0) { oppError(400, 'Invalid opportunity.'); exit; }

        $st = $pdo->prepare("SELECT id, posted_by, role, title, status FROM official_opportunities WHERE id = ? LIMIT 1");
        $st->execute([$oppId]);
        $opp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$opp) { oppError(404, 'Opportunity not found.'); exit; }
        if ($opp['status'] !== 'open') { oppError(409, 'This opportunity is closed.'); exit; }
        if ((int)$opp['posted_by'] === (int)$authUser['id']) { oppError(409, 'You cannot apply to your own post.'); exit; }

        $ins = $pdo->prepare("INSERT INTO official_opportunity_applications (opportunity_id, applicant_user_id, note, status)
            VALUES (?, ?, ?, 'pending')
            ON DUPLICATE KEY UPDATE note = VALUES(note), status = IF(status = 'accepted', status, 'pending')");
        $ins->execute([$oppId, (int)$authUser['id'], $note !== '' ? mb_substr($note, 0, 300) : null]);

        $applicantName = trim((string)($authUser['name'] ?? 'An official'));
        oppNotifyUser($pdo, (int)$opp['posted_by'], "opp_apply:{$oppId}:{$authUser['id']}", "{$applicantName} applied for your {$opp['role']} post: {$opp['title']}", 'tourn_officials');
        echo json_encode(['status' => 'success', 'message' => 'Application submitted!']);
        exit;
    }

    if ($action === 'get_opportunity_applications') {
        $authUser = requireAuthenticatedUser($pdo, 'Sign in to view applications.');
        $oppId = (int)($_GET['opportunity_id'] ?? 0);
        if ($oppId <= 0) { oppError(400, 'Invalid opportunity.'); exit; }

        $st = $pdo->prepare("SELECT id, posted_by, role, title, slots, status FROM official_opportunities WHERE id = ? LIMIT 1");
        $st->execute([$oppId]);
        $opp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$opp) { oppError(404, 'Opportunity not found.'); exit; }
        if ((int)$opp['posted_by'] !== (int)$authUser['id'] && !$isAdmin) {
            oppError(403, 'Only the organizer can view applicants.');
            exit;
        }

        $q = $pdo->prepare("SELECT a.id, a.applicant_user_id, a.note, a.status, a.created_at, a.decided_at,
            u.name, u.city, u.profile_image, u.mobile,
            r.service_location, r.experience_years, r.fees_per_match, r.contact_phone, r.status AS role_status
            FROM official_opportunity_applications a
            JOIN users u ON u.id = a.applicant_user_id
            LEFT JOIN cricket_role_profiles r ON r.user_id = a.applicant_user_id AND r.role = ?
            WHERE a.opportunity_id = ?
            ORDER BY FIELD(a.status, 'pending', 'accepted', 'rejected'), a.created_at DESC");
        $q->execute([$opp['role'], $oppId]);
        $apps = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($apps as &$a) {
            $a['id'] = (int)$a['id'];
            $a['applicant_user_id'] = (int)$a['applicant_user_id'];
            $a['contact_mobile'] = trim((string)($a['contact_phone'] ?: $a['mobile'] ?: ''));
            unset($a['mobile']);
        }
        unset($a);
        echo json_encode(['status' => 'success', 'opportunity' => $opp, 'data' => $apps]);
        exit;
    }

    if ($action === 'decide_official_application') {
        $authUser = requireAuthenticatedUser($pdo, 'Sign in to update applications.');
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $appId = (int)($input['application_id'] ?? 0);
        $decision = strtolower(trim((string)($input['decision'] ?? '')));
        if ($appId <= 0 || !in_array($decision, ['accepted', 'rejected'], true)) {
            oppError(400, 'Select a valid decision.');
            exit;
        }

        $st = $pdo->prepare("SELECT a.id, a.opportunity_id, a.applicant_user_id, o.posted_by, o.title, o.role
            FROM official_opportunity_applications a
            JOIN official_opportunities o ON o.id = a.opportunity_id
            WHERE a.id = ? LIMIT 1");
        $st->execute([$appId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { oppError(404, 'Application not found.'); exit; }
        if ((int)$row['posted_by'] !== (int)$authUser['id'] && !$isAdmin) {
            oppError(403, 'Only the organizer can accept or reject applicants.');
            exit;
        }

        $upd = $pdo->prepare("UPDATE official_opportunity_applications SET status = ?, decided_at = NOW() WHERE id = ?");
        $upd->execute([$decision, $appId]);

        $word = $decision === 'accepted' ? 'accepted' : 'not selected';
        oppNotifyUser($pdo, (int)$row['applicant_user_id'], "opp_decision:{$row['opportunity_id']}:{$row['applicant_user_id']}:{$decision}", "Your application for {$row['role']} ({$row['title']}) was {$word}.", 'tourn_officials');
        echo json_encode(['status' => 'success', 'decision' => $decision]);
        exit;
    }

    if ($action === 'close_official_opportunity') {
        $authUser = requireAuthenticatedUser($pdo, 'Sign in to manage your post.');
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $oppId = (int)($input['opportunity_id'] ?? 0);
        $newStatus = strtolower(trim((string)($input['status'] ?? 'closed')));
        if ($oppId <= 0 || !in_array($newStatus, ['open', 'closed'], true)) {
            oppError(400, 'Invalid request.');
            exit;
        }
        $st = $pdo->prepare("SELECT id, posted_by FROM official_opportunities WHERE id = ? LIMIT 1");
        $st->execute([$oppId]);
        $opp = $st->fetch(PDO::FETCH_ASSOC);
        if (!$opp) { oppError(404, 'Opportunity not found.'); exit; }
        if ((int)$opp['posted_by'] !== (int)$authUser['id'] && !$isAdmin) {
            oppError(403, 'Only the organizer can update this post.');
            exit;
        }
        $pdo->prepare("UPDATE official_opportunities SET status = ? WHERE id = ?")->execute([$newStatus, $oppId]);
        echo json_encode(['status' => 'success', 'new_status' => $newStatus]);
        exit;
    }

    oppError(400, 'Unknown opportunities action.');
} catch (PDOException $e) {
    error_log('Official opportunities error: ' . $e->getMessage());
    oppError(500, 'Opportunities service unavailable.');
}
