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

$pdo->exec("CREATE TABLE IF NOT EXISTS ground_listing_details (
    ground_id INT NOT NULL PRIMARY KEY,
    owner_user_id INT DEFAULT NULL,
    contact_name VARCHAR(120) NOT NULL DEFAULT '',
    contact_phone VARCHAR(40) NOT NULL DEFAULT '',
    fee_per_hour DECIMAL(10,2) DEFAULT NULL,
    fee_per_match DECIMAL(10,2) DEFAULT NULL,
    fee_per_day DECIMAL(10,2) DEFAULT NULL,
    services TEXT DEFAULT NULL,
    ground_size VARCHAR(120) NOT NULL DEFAULT '',
    description VARCHAR(600) NOT NULL DEFAULT '',
    availability VARCHAR(255) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY ground_listing_owner (owner_user_id),
    CONSTRAINT ground_listing_ground_fk FOREIGN KEY (ground_id) REFERENCES grounds(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$detailCols = $pdo->query("SHOW COLUMNS FROM ground_listing_details")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
foreach ([
    'fee_per_hour' => 'DECIMAL(10,2) DEFAULT NULL',
    'services' => 'TEXT DEFAULT NULL',
    'ground_size' => "VARCHAR(120) NOT NULL DEFAULT ''",
    'description' => "VARCHAR(600) NOT NULL DEFAULT ''",
    'map_link' => "VARCHAR(500) NOT NULL DEFAULT ''"
] as $colName => $colDef) {
    if (!isset($detailCols[$colName])) {
        $pdo->exec("ALTER TABLE ground_listing_details ADD COLUMN $colName $colDef");
    }
}

function groundExtractCoords($latIn, $lngIn, $mapLink = '') {
    $lat = ($latIn !== null && trim((string)$latIn) !== '' && is_numeric($latIn)) ? (float)$latIn : null;
    $lng = ($lngIn !== null && trim((string)$lngIn) !== '' && is_numeric($lngIn)) ? (float)$lngIn : null;
    if (($lat === null || $lng === null) && trim((string)$mapLink) !== '') {
        $src = trim((string)$mapLink);
        if (preg_match('/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/', $src, $m)
            || preg_match('/[?&](?:q|ll|query|destination|center)=(-?\d{1,2}\.\d+)(?:%2C|,)\s*(-?\d{1,3}\.\d+)/i', $src, $m)
            || preg_match('/^\s*(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)\s*$/', $src, $m)) {
            $lat = (float)$m[1];
            $lng = (float)$m[2];
        }
    }
    if ($lat !== null && ($lat < -90 || $lat > 90)) $lat = null;
    if ($lng !== null && ($lng < -180 || $lng > 180)) $lng = null;
    if ($lat === null || $lng === null) return [null, null];
    return [round($lat, 8), round($lng, 8)];
}

function groundHaversineKm($lat1, $lng1, $lat2, $lng2) {
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2)
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
    return round(2 * $r * asin(min(1, sqrt($a))), 2);
}

function groundMatchStartedScoring($matchData) {
    if (!is_array($matchData)) return false;
    foreach (($matchData['teamScoreboard'] ?? []) as $sb) {
        if (!is_array($sb)) continue;
        if ((int)($sb['ballsPlayed'] ?? 0) > 0 || (int)($sb['totalRunScored'] ?? 0) > 0 || (int)($sb['wicketFall'] ?? $sb['totalWicket'] ?? 0) > 0) {
            return true;
        }
    }
    return !empty($matchData['commentaryHistory']);
}

function groundGetActiveLiveCounts($pdo) {
    $byId = [];
    $byName = [];
    $rows = $pdo->query("SELECT ground_id, venue, match_data FROM matches WHERE status = 'running'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $d = json_decode($r['match_data'] ?? '', true);
        if (!groundMatchStartedScoring($d)) continue;
        $gid = (int)($r['ground_id'] ?? 0);
        $vKey = strtolower(trim((string)($r['venue'] ?? '')));
        if ($gid > 0) $byId[$gid] = ($byId[$gid] ?? 0) + 1;
        if ($vKey !== '') $byName[$vKey] = ($byName[$vKey] ?? 0) + 1;
    }
    return [$byId, $byName];
}

$pdo->exec("CREATE TABLE IF NOT EXISTS ground_media (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ground_id INT NOT NULL,
    user_id INT DEFAULT NULL,
    image_url VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ground_media_ground (ground_id, id),
    CONSTRAINT ground_media_ground_fk FOREIGN KEY (ground_id) REFERENCES grounds(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS ground_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ground_id INT NOT NULL,
    user_id INT NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    comment VARCHAR(1200) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY ground_review_once (ground_id, user_id),
    KEY ground_review_feed (ground_id, created_at),
    CONSTRAINT ground_reviews_ground_fk FOREIGN KEY (ground_id) REFERENCES grounds(id) ON DELETE CASCADE,
    CONSTRAINT ground_reviews_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS ground_review_photos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    review_id BIGINT UNSIGNED NOT NULL,
    image_url VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ground_review_photo_review (review_id, id),
    CONSTRAINT ground_review_photo_fk FOREIGN KEY (review_id) REFERENCES ground_reviews(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS ground_bookings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ground_id INT NOT NULL,
    user_id INT NOT NULL,
    booking_date DATE NOT NULL,
    slot ENUM('morning','afternoon','evening','full_day') NOT NULL,
    rate_type ENUM('match','hour','day') NOT NULL DEFAULT 'match',
    estimated_fee DECIMAL(10,2) DEFAULT NULL,
    team_name VARCHAR(120) DEFAULT NULL,
    contact_phone VARCHAR(30) DEFAULT NULL,
    notes VARCHAR(400) DEFAULT NULL,
    status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    decided_by INT DEFAULT NULL,
    decided_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_gb_ground_date (ground_id, booking_date, status),
    INDEX idx_gb_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function groundFormatCode($groundId) {
    $id = (int)$groundId;
    return $id > 0 ? ('CD-G' . str_pad((string)$id, 4, '0', STR_PAD_LEFT)) : '';
}

function groundReply($status, $payload = [], $code = 200) {
    http_response_code($code);
    echo json_encode(['status' => $status] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function groundSaveImages($files, $prefix, $maxFiles = 6) {
    if (empty($files['name'])) return [];
    $root = dirname(__DIR__);
    $relDir = 'uploads/grounds/' . date('Y/m');
    $absDir = $root . '/' . $relDir;
    if (!is_dir($absDir) && !mkdir($absDir, 0775, true) && !is_dir($absDir)) {
        throw new RuntimeException('Could not create image storage folder.');
    }

    $names = is_array($files['name']) ? $files['name'] : [$files['name']];
    $tmpNames = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
    $errors = is_array($files['error']) ? $files['error'] : [$files['error']];
    $paths = [];
    $count = min(count($names), $maxFiles);
    for ($i = 0; $i < $count; $i++) {
        if (($errors[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if (($errors[$i] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw new RuntimeException('One of the photos could not be uploaded.');
        $tmp = $tmpNames[$i] ?? '';
        if (!$tmp || !is_uploaded_file($tmp)) throw new RuntimeException('Invalid photo upload.');
        if (filesize($tmp) > 8 * 1024 * 1024) throw new RuntimeException('Each photo must be under 8 MB.');
        $info = @getimagesize($tmp);
        if (!$info || empty($info['mime']) || !in_array($info['mime'], ['image/jpeg','image/png','image/webp','image/gif'], true)) {
            throw new RuntimeException('Please upload JPG, PNG, WEBP or GIF photos only.');
        }
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring(file_get_contents($tmp)) : false;
        $basename = $prefix . '_' . bin2hex(random_bytes(8));
        if ($image && function_exists('imagewebp')) {
            $gw = imagesx($image);
            $gh = imagesy($image);
            if ($gw > 1080 || $gh > 1080) {
                if ($gw >= $gh) { $nw = 1080; $nh = max(1, (int)round(($gh / $gw) * 1080)); }
                else { $nh = 1080; $nw = max(1, (int)round(($gw / $gh) * 1080)); }
                $resized = imagecreatetruecolor($nw, $nh);
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $nw, $nh, $gw, $gh);
                imagedestroy($image);
                $image = $resized;
            }
            if (function_exists('imagepalettetotruecolor')) @imagepalettetotruecolor($image);
            imagealphablending($image, true);
            imagesavealpha($image, true);
            $filename = $basename . '.webp';
            $saved = imagewebp($image, $absDir . '/' . $filename, 75);
            imagedestroy($image);
            if (!$saved) throw new RuntimeException('Could not process one of the photos.');
        } else {
            $ext = $info['mime'] === 'image/png' ? 'png' : ($info['mime'] === 'image/gif' ? 'gif' : ($info['mime'] === 'image/webp' ? 'webp' : 'jpg'));
            $filename = $basename . '.' . $ext;
            if (!move_uploaded_file($tmp, $absDir . '/' . $filename)) throw new RuntimeException('Could not save one of the photos.');
        }
        $paths[] = $relDir . '/' . $filename;
    }
    return $paths;
}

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

function groundNotifyAdmins($pdo, $groundId, $groundName, $city, $addedByName = '') {
    $byTxt = trim($addedByName) !== '' ? " by {$addedByName}" : '';
    $locTxt = trim($city) !== '' ? " ({$city})" : '';
    $title = 'New ground added';
    $msg = "{$groundName}{$locTxt} [#" . (int)$groundId . "] was added{$byTxt}.";
    cricNotifyAdmins($pdo, 'ground_added', (int)$groundId, $title, $msg, true, ['ground_id' => (int)$groundId]);
    try {
        $pdo->prepare("INSERT INTO activity_logs (user_id, action, ip_address) VALUES (?, ?, ?)")
            ->execute([null, $msg, $_SERVER['REMOTE_ADDR'] ?? '']);
    } catch (Throwable $ignore) {}
}

function groundGetViewer($pdo, $userId) {
    if ($userId < 1) return null;
    $st = $pdo->prepare("SELECT id, name, role, status FROM users WHERE id = ? AND status = 'active' LIMIT 1");
    $st->execute([$userId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

function groundIsAdminUser($viewer) {
    return is_array($viewer) && in_array($viewer['role'] ?? '', ['admin', 'super_admin'], true);
}

$action = (string)($_GET['action'] ?? 'list');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$userId = (int)($_SESSION['user_id'] ?? 0);
$viewer = groundGetViewer($pdo, $userId);
$isAdmin = groundIsAdminUser($viewer);
$userId = $viewer ? (int)$viewer['id'] : 0;

try {
    if ($action === 'list' && $method === 'GET') {
        $q = trim((string)($_GET['q'] ?? ''));
        $city = trim((string)($_GET['city'] ?? ''));
        $sort = strtolower(trim((string)($_GET['sort'] ?? 'popular')));
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 60)));
        [$userLat, $userLng] = groundExtractCoords($_GET['lat'] ?? null, $_GET['lng'] ?? null, '');
        $where = ["g.status = 'approved'"];
        $params = [];
        if ($q !== '') {
            $parsedGid = preg_match('/^(?:CD-?G)?0*([1-9]\d*)$/i', $q, $gm) ? (int)$gm[1] : 0;
            $where[] = "(g.name LIKE ? OR COALESCE(g.area,'') LIKE ? OR COALESCE(g.address,'') LIKE ? OR COALESCE(g.city,'') LIKE ? OR g.id = ?)";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like, $parsedGid);
        }
        if ($city !== '' && strtolower($city) !== 'all cities') {
            $where[] = 'g.city LIKE ?';
            $params[] = '%' . $city . '%';
        }
        $orderBy = $sort === 'newest'
            ? "g.id DESC"
            : "match_count DESC, rating DESC, g.id DESC";
        $sql = "SELECT g.id,g.name,g.area,g.city,g.address,g.latitude,g.longitude,g.photo,g.pitch_type,g.facilities,g.contact_details,g.created_by,g.created_at,
                    d.owner_user_id,d.contact_name,d.contact_phone,d.fee_per_hour,d.fee_per_match,d.fee_per_day,d.services,d.ground_size,d.availability,d.map_link,
                    (SELECT COUNT(*) FROM matches m WHERE m.ground_id=g.id OR (LOWER(TRIM(m.venue))=LOWER(TRIM(g.name)) AND g.name<>'')) AS match_count,
                    COALESCE((SELECT AVG(r.rating) FROM ground_reviews r WHERE r.ground_id=g.id),0) AS rating,
                    (SELECT COUNT(*) FROM ground_reviews r WHERE r.ground_id=g.id) AS review_count,
                    (SELECT gm.image_url FROM ground_media gm WHERE gm.ground_id=g.id ORDER BY gm.id ASC LIMIT 1) AS gallery_cover
                FROM grounds g LEFT JOIN ground_listing_details d ON d.ground_id=g.id
                WHERE " . implode(' AND ', $where) . " ORDER BY $orderBy LIMIT 100";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        [$liveById, $liveByName] = groundGetActiveLiveCounts($pdo);
        foreach ($rows as &$row) {
            $gid = (int)$row['id'];
            $row['ground_code'] = groundFormatCode($gid);
            $nKey = strtolower(trim((string)($row['name'] ?? '')));
            $row['live_match_count'] = max($liveById[$gid] ?? 0, $nKey !== '' ? ($liveByName[$nKey] ?? 0) : 0);
            $row['match_count'] = (int)$row['match_count'];
            $row['is_new_ground'] = ($row['match_count'] < 5);
            $row['review_count'] = (int)$row['review_count'];
            if ($userLat !== null && $userLng !== null && $row['latitude'] !== null && $row['longitude'] !== null && is_numeric($row['latitude']) && is_numeric($row['longitude'])) {
                $row['distance_km'] = groundHaversineKm($userLat, $userLng, (float)$row['latitude'], (float)$row['longitude']);
            } else {
                $row['distance_km'] = null;
            }
        }
        unset($row);
        if ($userLat !== null && $userLng !== null) {
            usort($rows, function ($a, $b) {
                $da = $a['distance_km']; $db = $b['distance_km'];
                if ($da !== null && $db !== null) return $da <=> $db;
                if ($da !== null) return -1;
                if ($db !== null) return 1;
                return ($b['live_match_count'] <=> $a['live_match_count']) ?: ($b['id'] <=> $a['id']);
            });
        } elseif ($sort !== 'newest') {
            usort($rows, fn($a, $b) => ($b['live_match_count'] <=> $a['live_match_count']) ?: ($b['match_count'] <=> $a['match_count']) ?: ($b['rating'] <=> $a['rating']) ?: ($b['id'] <=> $a['id']));
        }
        $rows = array_slice($rows, 0, $limit);
        $cities = $pdo->query("SELECT DISTINCT TRIM(city) AS city FROM grounds WHERE status='approved' AND TRIM(COALESCE(city,''))<>'' ORDER BY city ASC")->fetchAll(PDO::FETCH_COLUMN);
        groundReply('success', ['data' => $rows, 'filters' => ['cities' => $cities], 'gps_active' => ($userLat !== null && $userLng !== null)]);
    }

    if ($action === 'owners' && $method === 'GET') {
        if (!$isAdmin) groundReply('error', ['message' => 'Admin access required.'], 403);
        $rows = $pdo->query("SELECT id, name, city, role FROM users WHERE status = 'active' ORDER BY name ASC, id ASC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
        groundReply('success', ['data' => $rows]);
    }

    if ($action === 'detail' && $method === 'GET') {
        $id = (int)($_GET['id'] ?? 0);
        $statusWhere = $isAdmin ? '' : " AND g.status='approved'";
        $st = $pdo->prepare("SELECT g.*,d.owner_user_id,d.contact_name,d.contact_phone,d.fee_per_hour,d.fee_per_match,d.fee_per_day,d.services,d.ground_size,d.description,d.availability,d.map_link,
                COALESCE(d.owner_user_id, g.created_by) AS listed_by_id,
                lu.name AS listed_by_name,
                COALESCE((SELECT AVG(r.rating) FROM ground_reviews r WHERE r.ground_id=g.id),0) AS rating,
                (SELECT COUNT(*) FROM ground_reviews r WHERE r.ground_id=g.id) AS review_count,
                (SELECT COUNT(*) FROM matches m WHERE m.ground_id=g.id OR (LOWER(TRIM(m.venue))=LOWER(TRIM(g.name)) AND g.name<>'')) AS match_count
            FROM grounds g
            LEFT JOIN ground_listing_details d ON d.ground_id=g.id
            LEFT JOIN users lu ON lu.id=COALESCE(d.owner_user_id, g.created_by)
            WHERE g.id=? $statusWhere LIMIT 1");
        $st->execute([$id]);
        $ground = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ground) groundReply('error', ['message' => 'Ground not found.'], 404);
        $ground['ground_code'] = groundFormatCode($id);
        $ownerId = (int)($ground['owner_user_id'] ?? $ground['created_by'] ?? 0);
        $ground['can_edit'] = ($userId > 0 && ($ownerId === $userId || $isAdmin));
        $ground['is_admin'] = $isAdmin;
        $ground['is_new_ground'] = ((int)$ground['match_count'] < 5);
        [$liveById, $liveByName] = groundGetActiveLiveCounts($pdo);
        $nKey = strtolower(trim((string)($ground['name'] ?? '')));
        $ground['live_match_count'] = max($liveById[$id] ?? 0, $nKey !== '' ? ($liveByName[$nKey] ?? 0) : 0);

        $photos = $pdo->prepare('SELECT id, image_url FROM ground_media WHERE ground_id=? ORDER BY id DESC');
        $photos->execute([$id]);
        $mediaRows = $photos->fetchAll(PDO::FETCH_ASSOC);
        $ground['media'] = array_map(fn($m) => ['id' => (int)$m['id'], 'image_url' => $m['image_url']], $mediaRows);
        $ground['photos'] = array_column($mediaRows, 'image_url');
        if (!$ground['photos'] && !empty($ground['photo'])) $ground['photos'][] = $ground['photo'];

        $reviews = $pdo->prepare("SELECT r.id,r.user_id,r.rating,r.comment,r.created_at,u.name,u.profile_image
            FROM ground_reviews r JOIN users u ON u.id=r.user_id WHERE r.ground_id=? ORDER BY r.created_at DESC LIMIT 80");
        $reviews->execute([$id]);
        $reviewRows = $reviews->fetchAll(PDO::FETCH_ASSOC);
        if ($reviewRows) {
            $ids = array_map(fn($r) => (int)$r['id'], $reviewRows);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $photoQuery = $pdo->prepare("SELECT review_id,image_url FROM ground_review_photos WHERE review_id IN ($marks) ORDER BY id ASC");
            $photoQuery->execute($ids);
            $photoMap = [];
            foreach ($photoQuery->fetchAll(PDO::FETCH_ASSOC) as $p) $photoMap[(int)$p['review_id']][] = $p['image_url'];
            foreach ($reviewRows as &$r) {
                $r['photos'] = $photoMap[(int)$r['id']] ?? [];
                $r['rating'] = (int)$r['rating'];
            }
            unset($r);
        }
        $ground['reviews'] = $reviewRows;
        groundReply('success', ['data' => $ground]);
    }

    if ($action === 'register' && $method === 'POST') {
        if ($userId < 1) groundReply('error', ['message' => 'Sign in to register a ground.'], 401);
        $name = trim((string)($_POST['name'] ?? ''));
        $area = trim((string)($_POST['area'] ?? ''));
        $city = trim((string)($_POST['city'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $pitch = trim((string)($_POST['pitch_type'] ?? 'Turf'));
        $facilities = trim((string)($_POST['facilities'] ?? ''));
        $services = trim((string)($_POST['services'] ?? ''));
        $groundSize = trim((string)($_POST['ground_size'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $phone = trim((string)($_POST['contact_phone'] ?? ''));
        $contactName = trim((string)($_POST['contact_name'] ?? ''));
        $feeHour = trim((string)($_POST['fee_per_hour'] ?? ''));
        $feeMatch = trim((string)($_POST['fee_per_match'] ?? ''));
        $feeDay = trim((string)($_POST['fee_per_day'] ?? ''));
        $availability = trim((string)($_POST['availability'] ?? ''));
        $mapLink = trim((string)($_POST['map_link'] ?? ''));
        if ($mapLink !== '' && strlen($mapLink) <= 500 && !preg_match('#^(https?://|-?\d{1,2}\.\d+\s*,\s*-?\d{1,3}\.\d+)#i', $mapLink)) {
            groundReply('error', ['message' => 'Enter a valid Google Maps link or GPS coordinates.'], 422);
        }
        [$lat, $lng] = groundExtractCoords($_POST['latitude'] ?? null, $_POST['longitude'] ?? null, $mapLink);
        if ($name === '' || $area === '' || $city === '' || $address === '' || $phone === '') {
            groundReply('error', ['message' => 'Ground name, area, city, address and contact number are required.'], 422);
        }
        if (strlen($name) > 150 || strlen($area) > 100 || strlen($city) > 100 || strlen($address) > 255 || strlen($phone) > 40 || strlen($groundSize) > 120 || strlen($description) > 600 || strlen($mapLink) > 500) {
            groundReply('error', ['message' => 'One or more fields are too long.'], 422);
        }
        foreach ([$feeHour, $feeMatch, $feeDay] as $feeVal) {
            if ($feeVal !== '' && (!is_numeric($feeVal) || (float)$feeVal < 0)) {
                groundReply('error', ['message' => 'Rates must be valid non-negative amounts.'], 422);
            }
        }
        $normalized = preg_replace('/[^a-z0-9]/', '', strtolower($name));
        $dup = $pdo->prepare('SELECT id,name FROM grounds WHERE normalized_name=? AND LOWER(city)=LOWER(?) LIMIT 1');
        $dup->execute([$normalized, $city]);
        if ($existing = $dup->fetch(PDO::FETCH_ASSOC)) groundReply('error', ['message' => 'This ground is already listed in ' . $city . '.'], 409);

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare("INSERT INTO grounds (name,normalized_name,area,city,address,latitude,longitude,pitch_type,facilities,contact_details,created_by,status)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,'approved')");
            $ins->execute([$name,$normalized,$area,$city,$address,$lat,$lng,$pitch,$facilities,$phone,$userId]);
            $id = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO ground_listing_details (ground_id,owner_user_id,contact_name,contact_phone,fee_per_hour,fee_per_match,fee_per_day,services,ground_size,description,availability,map_link) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id,$userId,$contactName,$phone,$feeHour === '' ? null : (float)$feeHour,$feeMatch === '' ? null : (float)$feeMatch,$feeDay === '' ? null : (float)$feeDay,$services,$groundSize,$description,$availability,$mapLink]);
            $images = groundSaveImages($_FILES['photos'] ?? [], 'ground');
            if ($images) {
                $media = $pdo->prepare('INSERT INTO ground_media (ground_id,user_id,image_url) VALUES (?,?,?)');
                foreach ($images as $image) $media->execute([$id,$userId,$image]);
                $pdo->prepare('UPDATE grounds SET photo=? WHERE id=?')->execute([$images[0],$id]);
            }
            try { $pdo->prepare("INSERT IGNORE INTO venues (name,location,status) VALUES (?,?,'active')")->execute([$name,$area . ', ' . $city]); } catch (Throwable $ignore) {}
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        groundNotifyAdmins($pdo, $id, $name, $city, (string)($viewer['name'] ?? $contactName));
        groundReply('success', ['message' => 'Ground listed successfully.', 'ground_id' => $id]);
    }

    if ($action === 'update' && $method === 'POST') {
        if ($userId < 1) groundReply('error', ['message' => 'Sign in to update this ground.'], 401);
        $id = (int)($_POST['ground_id'] ?? 0);
        if ($id < 1) groundReply('error', ['message' => 'Invalid ground.'], 422);
        $check = $pdo->prepare("SELECT g.id, g.photo, g.status, g.created_by, d.owner_user_id FROM grounds g LEFT JOIN ground_listing_details d ON d.ground_id=g.id WHERE g.id=? LIMIT 1");
        $check->execute([$id]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        if (!$row) groundReply('error', ['message' => 'Ground not found.'], 404);
        $ownerId = (int)($row['owner_user_id'] ?? $row['created_by'] ?? 0);
        if ($ownerId !== $userId && !$isAdmin) {
            groundReply('error', ['message' => 'Only the ground owner or admin can edit this listing.'], 403);
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $area = trim((string)($_POST['area'] ?? ''));
        $city = trim((string)($_POST['city'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $pitch = trim((string)($_POST['pitch_type'] ?? 'Turf'));
        $facilities = trim((string)($_POST['facilities'] ?? ''));
        $services = trim((string)($_POST['services'] ?? ''));
        $groundSize = trim((string)($_POST['ground_size'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $phone = trim((string)($_POST['contact_phone'] ?? ''));
        $contactName = trim((string)($_POST['contact_name'] ?? ''));
        $feeHour = trim((string)($_POST['fee_per_hour'] ?? ''));
        $feeMatch = trim((string)($_POST['fee_per_match'] ?? ''));
        $feeDay = trim((string)($_POST['fee_per_day'] ?? ''));
        $availability = trim((string)($_POST['availability'] ?? ''));
        $mapLink = trim((string)($_POST['map_link'] ?? ''));
        if ($mapLink !== '' && strlen($mapLink) <= 500 && !preg_match('#^(https?://|-?\d{1,2}\.\d+\s*,\s*-?\d{1,3}\.\d+)#i', $mapLink)) {
            groundReply('error', ['message' => 'Enter a valid Google Maps link or GPS coordinates.'], 422);
        }
        [$lat, $lng] = groundExtractCoords($_POST['latitude'] ?? null, $_POST['longitude'] ?? null, $mapLink);
        if ($isAdmin) {
            if ($name === '' || $city === '') {
                groundReply('error', ['message' => 'Ground name and city are required.'], 422);
            }
        } elseif ($name === '' || $area === '' || $city === '' || $address === '' || $phone === '') {
            groundReply('error', ['message' => 'Ground name, area, city, address and contact number are required.'], 422);
        }
        if (strlen($name) > 150 || strlen($area) > 100 || strlen($city) > 100 || strlen($address) > 255 || strlen($phone) > 40 || strlen($groundSize) > 120 || strlen($description) > 600 || strlen($mapLink) > 500) {
            groundReply('error', ['message' => 'One or more fields are too long.'], 422);
        }
        foreach ([$feeHour, $feeMatch, $feeDay] as $feeVal) {
            if ($feeVal !== '' && (!is_numeric($feeVal) || (float)$feeVal < 0)) {
                groundReply('error', ['message' => 'Rates must be valid non-negative amounts.'], 422);
            }
        }
        $nextStatus = (string)($row['status'] ?? 'approved');
        $nextOwnerId = $row['owner_user_id'] !== null ? (int)$row['owner_user_id'] : null;
        if ($isAdmin) {
            if (array_key_exists('status', $_POST)) {
                $candStatus = strtolower(trim((string)$_POST['status']));
                if (!in_array($candStatus, ['approved', 'pending', 'hidden'], true)) {
                    groundReply('error', ['message' => 'Select a valid listing status.'], 422);
                }
                $nextStatus = $candStatus;
            }
            if (array_key_exists('owner_user_id', $_POST)) {
                $rawOwner = trim((string)$_POST['owner_user_id']);
                if ($rawOwner === '' || $rawOwner === '0') {
                    $nextOwnerId = null;
                } else {
                    $candOwner = (int)$rawOwner;
                    $chkOwner = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' LIMIT 1");
                    $chkOwner->execute([$candOwner]);
                    if (!$chkOwner->fetchColumn()) {
                        groundReply('error', ['message' => 'Selected owner account was not found.'], 422);
                    }
                    $nextOwnerId = $candOwner;
                }
            }
        }
        $deleteIds = [];
        if (!empty($_POST['delete_media_ids'])) {
            $deleteIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_POST['delete_media_ids'])), fn($x) => $x > 0)));
        }
        $normalized = preg_replace('/[^a-z0-9]/', '', strtolower($name));
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE grounds SET name=?,normalized_name=?,area=?,city=?,address=?,latitude=?,longitude=?,pitch_type=?,facilities=?,contact_details=?,status=? WHERE id=?')
                ->execute([$name,$normalized,$area,$city,$address,$lat,$lng,$pitch,$facilities,$phone !== '' ? $phone : null,$nextStatus,$id]);
            $pdo->prepare('INSERT INTO ground_listing_details (ground_id,owner_user_id,contact_name,contact_phone,fee_per_hour,fee_per_match,fee_per_day,services,ground_size,description,availability,map_link)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE owner_user_id=VALUES(owner_user_id),contact_name=VALUES(contact_name),contact_phone=VALUES(contact_phone),fee_per_hour=VALUES(fee_per_hour),fee_per_match=VALUES(fee_per_match),fee_per_day=VALUES(fee_per_day),services=VALUES(services),ground_size=VALUES(ground_size),description=VALUES(description),availability=VALUES(availability),map_link=VALUES(map_link)')
                ->execute([$id,$nextOwnerId,$contactName,$phone,$feeHour === '' ? null : (float)$feeHour,$feeMatch === '' ? null : (float)$feeMatch,$feeDay === '' ? null : (float)$feeDay,$services,$groundSize,$description,$availability,$mapLink]);
            if ($deleteIds) {
                $ph = implode(',', array_fill(0, count($deleteIds), '?'));
                $qDel = $pdo->prepare("SELECT id, image_url FROM ground_media WHERE ground_id = ? AND id IN ($ph)");
                $qDel->execute(array_merge([$id], $deleteIds));
                $toDelete = $qDel->fetchAll(PDO::FETCH_ASSOC);
                if ($toDelete) {
                    $delIdsValid = array_map(fn($x) => (int)$x['id'], $toDelete);
                    $ph2 = implode(',', array_fill(0, count($delIdsValid), '?'));
                    $pdo->prepare("DELETE FROM ground_media WHERE ground_id = ? AND id IN ($ph2)")->execute(array_merge([$id], $delIdsValid));
                    $rootDir = realpath(dirname(__DIR__) . '/uploads/grounds');
                    foreach ($toDelete as $td) {
                        $rel = str_replace(['\\', "\0"], ['/', ''], (string)$td['image_url']);
                        if ($rootDir && strpos($rel, 'uploads/grounds/') === 0) {
                            $abs = realpath(dirname(__DIR__) . '/' . $rel);
                            if ($abs && strpos($abs, $rootDir) === 0 && is_file($abs)) @unlink($abs);
                        }
                    }
                }
            }
            $images = groundSaveImages($_FILES['photos'] ?? [], 'ground');
            if ($images) {
                $media = $pdo->prepare('INSERT INTO ground_media (ground_id,user_id,image_url) VALUES (?,?,?)');
                foreach ($images as $image) $media->execute([$id,$userId,$image]);
            }
            $firstMedia = $pdo->prepare('SELECT image_url FROM ground_media WHERE ground_id = ? ORDER BY id ASC LIMIT 1');
            $firstMedia->execute([$id]);
            $coverUrl = (string)($firstMedia->fetchColumn() ?: '');
            if ($coverUrl !== '') {
                $pdo->prepare('UPDATE grounds SET photo=? WHERE id=?')->execute([$coverUrl,$id]);
            } elseif ($deleteIds) {
                $pdo->prepare("UPDATE grounds SET photo='assets/images/ground.jpg' WHERE id=?")->execute([$id]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        groundReply('success', ['message' => 'Ground details updated.', 'ground_id' => $id]);
    }

    if ($action === 'review' && $method === 'POST') {
        if ($userId < 1) groundReply('error', ['message' => 'Sign in to add a review.'], 401);
        $id = (int)($_POST['ground_id'] ?? 0);
        $rating = (int)($_POST['rating'] ?? 0);
        $comment = trim((string)($_POST['comment'] ?? ''));
        if ($id < 1 || $rating < 1 || $rating > 5) groundReply('error', ['message' => 'Choose a rating from 1 to 5.'], 422);
        $check = $pdo->prepare("SELECT id FROM grounds WHERE id=? AND status='approved'");
        $check->execute([$id]);
        if (!$check->fetchColumn()) groundReply('error', ['message' => 'Ground not found.'], 404);
        $images = groundSaveImages($_FILES['photos'] ?? [], 'ground_review');
        if ($comment === '' && !$images) groundReply('error', ['message' => 'Add a comment or at least one photo.'], 422);
        $pdo->beginTransaction();
        try {
            $save = $pdo->prepare('INSERT INTO ground_reviews (ground_id,user_id,rating,comment) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE rating=VALUES(rating),comment=VALUES(comment),updated_at=CURRENT_TIMESTAMP');
            $save->execute([$id,$userId,$rating,$comment]);
            $reviewId = (int)$pdo->lastInsertId();
            if ($reviewId < 1) {
                $find = $pdo->prepare('SELECT id FROM ground_reviews WHERE ground_id=? AND user_id=?');
                $find->execute([$id,$userId]);
                $reviewId = (int)$find->fetchColumn();
            }
            if ($images) {
                $addPhoto = $pdo->prepare('INSERT INTO ground_review_photos (review_id,image_url) VALUES (?,?)');
                foreach ($images as $image) $addPhoto->execute([$reviewId,$image]);
            }
            $pdo->commit();
            try {
                $gNameStmt = $pdo->prepare("SELECT name FROM grounds WHERE id = ? LIMIT 1");
                $gNameStmt->execute([$id]);
                $gNameTxt = (string)($gNameStmt->fetchColumn() ?: "Ground #{$id}");
                $revBy = trim((string)($viewer['name'] ?? "User #{$userId}"));
                cricNotifyAdmins($pdo, 'ground_review', $id, 'New ground review', "{$revBy} rated {$gNameTxt} {$rating}/5 stars.", false);
            } catch (Throwable $ignore) {}
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        groundReply('success', ['message' => 'Your review was added.']);
    }

    if ($action === 'bookings' && $method === 'GET') {
        $id = (int)($_GET['ground_id'] ?? 0);
        $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
        if ($id < 1) groundReply('error', ['message' => 'Invalid ground ID.'], 400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

        $gStmt = $pdo->prepare("SELECT g.id, g.name, d.owner_user_id FROM grounds g LEFT JOIN ground_listing_details d ON d.ground_id = g.id WHERE g.id = ? LIMIT 1");
        $gStmt->execute([$id]);
        $gRow = $gStmt->fetch(PDO::FETCH_ASSOC);
        if (!$gRow) groundReply('error', ['message' => 'Ground not found.'], 404);

        $viewer = groundGetViewer($pdo, $userId);
        $canManage = $userId > 0 && ((int)($gRow['owner_user_id'] ?? 0) === $userId || groundIsAdminUser($viewer));

        $tkStmt = $pdo->prepare("SELECT slot FROM ground_bookings WHERE ground_id = ? AND booking_date = ? AND status = 'approved'");
        $tkStmt->execute([$id, $date]);
        $approvedSlots = array_values(array_unique($tkStmt->fetchAll(PDO::FETCH_COLUMN)));
        $takenSlots = in_array('full_day', $approvedSlots, true)
            ? ['morning', 'afternoon', 'evening', 'full_day']
            : $approvedSlots;
        if (!empty($approvedSlots) && !in_array('full_day', $takenSlots, true)) {
            $takenSlots[] = 'full_day';
        }

        $myBookings = [];
        if ($userId > 0) {
            $myStmt = $pdo->prepare("SELECT id, ground_id, booking_date, slot, rate_type, estimated_fee, team_name, contact_phone, notes, status, created_at FROM ground_bookings WHERE ground_id = ? AND user_id = ? ORDER BY booking_date DESC, id DESC LIMIT 30");
            $myStmt->execute([$id, $userId]);
            $myBookings = $myStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $manageBookings = [];
        if ($canManage) {
            $mgStmt = $pdo->prepare("SELECT b.id, b.ground_id, b.user_id, b.booking_date, b.slot, b.rate_type, b.estimated_fee, b.team_name, b.contact_phone, b.notes, b.status, b.created_at, u.name AS user_name, u.mobile AS user_mobile
                FROM ground_bookings b
                JOIN users u ON u.id = b.user_id
                WHERE b.ground_id = ?
                ORDER BY FIELD(b.status, 'pending', 'approved', 'rejected', 'cancelled'), b.booking_date ASC, b.id DESC LIMIT 60");
            $mgStmt->execute([$id]);
            $manageBookings = $mgStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($manageBookings as &$mb) {
                $mb['contact_phone'] = trim((string)($mb['contact_phone'] ?: $mb['user_mobile'] ?: ''));
                unset($mb['user_mobile']);
            }
            unset($mb);
        }

        groundReply('success', [
            'date' => $date,
            'taken_slots' => $takenSlots,
            'can_manage' => $canManage,
            'my_bookings' => $myBookings,
            'manage_bookings' => $manageBookings
        ]);
    }

    if ($action === 'my_bookings' && $method === 'GET') {
        if ($userId < 1) groundReply('error', ['message' => 'Sign in to view your bookings.'], 401);
        $st = $pdo->prepare("SELECT b.*, g.name AS ground_name, g.city FROM ground_bookings b JOIN grounds g ON g.id = b.ground_id WHERE b.user_id = ? ORDER BY b.booking_date DESC, b.id DESC LIMIT 50");
        $st->execute([$userId]);
        groundReply('success', ['data' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'book' && $method === 'POST') {
        if ($userId < 1) groundReply('error', ['message' => 'Sign in to request a ground booking.'], 401);
        $raw = json_decode(file_get_contents('php://input'), true);
        $in = is_array($raw) ? $raw : $_POST;
        $groundId = (int)($in['ground_id'] ?? 0);
        $date = trim((string)($in['booking_date'] ?? ''));
        $slot = strtolower(trim((string)($in['slot'] ?? '')));
        $rateType = strtolower(trim((string)($in['rate_type'] ?? 'match')));
        $teamName = trim((string)($in['team_name'] ?? ''));
        $phone = trim((string)($in['contact_phone'] ?? ''));
        $notes = trim((string)($in['notes'] ?? ''));

        if ($groundId < 1) groundReply('error', ['message' => 'Invalid ground.'], 400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < date('Y-m-d')) {
            groundReply('error', ['message' => 'Choose today or a future date.'], 422);
        }
        if (!in_array($slot, ['morning', 'afternoon', 'evening', 'full_day'], true)) {
            groundReply('error', ['message' => 'Select a valid time slot.'], 422);
        }
        if (!in_array($rateType, ['match', 'hour', 'day'], true)) $rateType = 'match';

        $gStmt = $pdo->prepare("SELECT g.id, g.name, g.city, d.owner_user_id, d.fee_per_match, d.fee_per_hour, d.fee_per_day FROM grounds g LEFT JOIN ground_listing_details d ON d.ground_id = g.id WHERE g.id = ? AND g.status = 'approved' LIMIT 1");
        $gStmt->execute([$groundId]);
        $gRow = $gStmt->fetch(PDO::FETCH_ASSOC);
        if (!$gRow) groundReply('error', ['message' => 'Ground not found.'], 404);

        $estFee = null;
        if ($slot === 'full_day' && $gRow['fee_per_day'] !== null) $estFee = (float)$gRow['fee_per_day'];
        elseif ($rateType === 'day' && $gRow['fee_per_day'] !== null) $estFee = (float)$gRow['fee_per_day'];
        elseif ($rateType === 'hour' && $gRow['fee_per_hour'] !== null) $estFee = (float)$gRow['fee_per_hour'];
        elseif ($gRow['fee_per_match'] !== null) $estFee = (float)$gRow['fee_per_match'];

        $pdo->beginTransaction();
        try {
            $conflictSql = $slot === 'full_day'
                ? "SELECT COUNT(*) FROM ground_bookings WHERE ground_id = ? AND booking_date = ? AND status = 'approved'"
                : "SELECT COUNT(*) FROM ground_bookings WHERE ground_id = ? AND booking_date = ? AND status = 'approved' AND slot IN (?, 'full_day')";
            $cStmt = $pdo->prepare($conflictSql);
            $cStmt->execute($slot === 'full_day' ? [$groundId, $date] : [$groundId, $date, $slot]);
            if ((int)$cStmt->fetchColumn() > 0) {
                $pdo->rollBack();
                groundReply('error', ['message' => 'This slot is already booked on the selected date.'], 409);
            }

            $ins = $pdo->prepare("INSERT INTO ground_bookings (ground_id, user_id, booking_date, slot, rate_type, estimated_fee, team_name, contact_phone, notes, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')");
            $ins->execute([
                $groundId, $userId, $date, $slot, $rateType, $estFee,
                $teamName !== '' ? mb_substr($teamName, 0, 120) : null,
                $phone !== '' ? mb_substr($phone, 0, 30) : null,
                $notes !== '' ? mb_substr($notes, 0, 400) : null
            ]);
            $bookingId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $viewer = groundGetViewer($pdo, $userId);
        $requesterName = trim((string)($viewer['name'] ?? 'A player'));
        $slotLabel = str_replace('_', ' ', ucfirst($slot));
        try {
            $ownerUid = (int)($gRow['owner_user_id'] ?? 0);
            if ($ownerUid > 0 && $ownerUid !== $userId) {
                cricNotifyInbox($pdo, [$ownerUid], "ground_booking_new:{$bookingId}", "{$requesterName} requested {$slotLabel} slot at {$gRow['name']} on {$date}.", [
                    'meta' => ['ground_id' => $groundId],
                    'reset_unread' => true,
                ]);
            }
            cricNotifyAdmins($pdo, 'ground_booking', $groundId, "Booking Request: {$gRow['name']}", "{$requesterName} requested {$slotLabel} on {$date}.", false);
        } catch (Throwable $e) {}

        groundReply('success', ['booking_id' => $bookingId, 'message' => 'Booking request sent! Waiting for ground owner approval.']);
    }

    if ($action === 'booking_decision' && $method === 'POST') {
        if ($userId < 1) groundReply('error', ['message' => 'Sign in to update booking status.'], 401);
        $raw = json_decode(file_get_contents('php://input'), true);
        $in = is_array($raw) ? $raw : $_POST;
        $bookingId = (int)($in['booking_id'] ?? 0);
        $decision = strtolower(trim((string)($in['decision'] ?? '')));
        if ($bookingId < 1 || !in_array($decision, ['approved', 'rejected', 'cancelled'], true)) {
            groundReply('error', ['message' => 'Invalid booking decision.'], 400);
        }

        $st = $pdo->prepare("SELECT b.*, g.name AS ground_name, d.owner_user_id FROM ground_bookings b JOIN grounds g ON g.id = b.ground_id LEFT JOIN ground_listing_details d ON d.ground_id = b.ground_id WHERE b.id = ? LIMIT 1");
        $st->execute([$bookingId]);
        $bRow = $st->fetch(PDO::FETCH_ASSOC);
        if (!$bRow) groundReply('error', ['message' => 'Booking not found.'], 404);

        $viewer = groundGetViewer($pdo, $userId);
        $isOwnerOrAdmin = ((int)($bRow['owner_user_id'] ?? 0) === $userId) || groundIsAdminUser($viewer);
        $isRequester = ((int)$bRow['user_id'] === $userId);

        if ($decision === 'cancelled') {
            if (!$isRequester && !$isOwnerOrAdmin) groundReply('error', ['message' => 'Not allowed to cancel this booking.'], 403);
        } else {
            if (!$isOwnerOrAdmin) groundReply('error', ['message' => 'Only the ground owner or admin can approve or reject bookings.'], 403);
        }

        $pdo->beginTransaction();
        try {
            if ($decision === 'approved') {
                $conflictSql = $bRow['slot'] === 'full_day'
                    ? "SELECT COUNT(*) FROM ground_bookings WHERE ground_id = ? AND booking_date = ? AND status = 'approved' AND id <> ?"
                    : "SELECT COUNT(*) FROM ground_bookings WHERE ground_id = ? AND booking_date = ? AND status = 'approved' AND id <> ? AND slot IN (?, 'full_day')";
                $cStmt = $pdo->prepare($conflictSql);
                $cStmt->execute($bRow['slot'] === 'full_day'
                    ? [(int)$bRow['ground_id'], $bRow['booking_date'], $bookingId]
                    : [(int)$bRow['ground_id'], $bRow['booking_date'], $bookingId, $bRow['slot']]);
                if ((int)$cStmt->fetchColumn() > 0) {
                    $pdo->rollBack();
                    groundReply('error', ['message' => 'Cannot approve: another booking already holds this slot.'], 409);
                }
            }
            $pdo->prepare("UPDATE ground_bookings SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")
                ->execute([$decision, $userId, $bookingId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        if ((int)$bRow['user_id'] !== $userId) {
            try {
                $slotLabel = str_replace('_', ' ', ucfirst((string)$bRow['slot']));
                cricNotifyInbox($pdo, [(int)$bRow['user_id']], "ground_booking_status:{$bookingId}:{$decision}", "Your {$slotLabel} booking at {$bRow['ground_name']} ({$bRow['booking_date']}) was {$decision}.", [
                    'meta' => ['ground_id' => (int)$bRow['ground_id']],
                    'reset_unread' => true,
                ]);
            } catch (Throwable $e) {}
        }

        groundReply('success', ['status_updated' => $decision, 'message' => "Booking {$decision}."]);
    }

    groundReply('error', ['message' => 'Unsupported ground request.'], 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    groundReply('error', ['message' => $e->getMessage()], 500);
}
