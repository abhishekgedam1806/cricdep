<?php
// Routed through api.php so role applications use the existing account session.
if (!isset($action, $pdo) || !function_exists('getAuthenticatedSessionUser')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/notify-helper.php';
function cricketRoleError($status, $message, $code = null) {
    http_response_code($status);
    $response = ['status' => 'error', 'message' => $message];
    if ($code !== null) $response['code'] = $code;
    echo json_encode($response);
}

function verifyCricketRoleSession($viewerId, $expectedId) {
    if (!$viewerId) {
        cricketRoleError(401, 'Sign in to manage your applications.', 'session_required');
        return false;
    }
    if ((int)$expectedId !== $viewerId) {
        cricketRoleError(409, 'The account open in this browser changed. Sign in with the account you want to use.', 'account_changed');
        return false;
    }
    return true;
}

function cricketRoleText($value, $label, $max, $required = false) {
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException("Enter valid text for $label.");
    }
    $value = trim($value);
    if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $max) {
        throw new InvalidArgumentException("Enter $label using up to $max characters.");
    }
    return $value;
}

function cricketRoleRate($value, $label) {
    if ($value === null || $value === '') return null;
    if ((!is_string($value) && !is_int($value) && !is_float($value)) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string)$value)) {
        throw new InvalidArgumentException("Enter a valid non-negative amount for $label.");
    }
    return (string)$value;
}

function cricketRolePhoto($value) {
    if ($value === null) return null;
    $mimeTypes = ['jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP];
    if (!is_string($value) || !preg_match('#\Adata:image/(jpeg|png|webp);base64,#', $value, $prefix)) {
        throw new InvalidArgumentException('Choose a JPG, PNG or WebP photo.');
    }
    $maxBytes = 2 * 1024 * 1024;
    if (strlen($value) - strlen($prefix[0]) > 4 * (int)ceil($maxBytes / 3)) throw new InvalidArgumentException('Choose a photo under 2 MB.');
    $bytes = base64_decode(substr($value, strlen($prefix[0])), true);
    if ($bytes === false) throw new InvalidArgumentException('Choose a valid photo.');
    if (strlen($bytes) > $maxBytes) throw new InvalidArgumentException('Choose a photo under 2 MB.');
    $size = @getimagesizefromstring($bytes);
    if (!$size || $size[2] !== $mimeTypes[$prefix[1]] || max($size[0], $size[1]) > 800) {
        throw new InvalidArgumentException('Choose a valid photo and try uploading it again.');
    }
    return $prefix[0] . base64_encode($bytes);
}

const CRICKET_OFFICIAL_VISIBLE_MATCH = "(m.tournament_id IS NULL OR m.tournament_id = 0 OR t.privacy = 'public')";
const CRICKET_OFFICIAL_COMPLETED_MATCH = "m.status = 'completed' AND m.is_finalized = 1";
const CRICKET_OFFICIAL_MATCH_DATE = "CASE WHEN m.start_time REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'
    THEN LEFT(m.start_time, 10) ELSE DATE_FORMAT(m.created_at, '%Y-%m-%d') END";

function getCricketOfficialActivity($pdo, $userId, $role) {
    if ($role === 'commentator') {
        return ['completed_count' => 0, 'matches' => []];
    }
    $assignment = $role === 'umpire' ? 'm.umpire_user_id' : 'm.primary_scorer_id';
    $visible = "$assignment = ? AND " . CRICKET_OFFICIAL_VISIBLE_MATCH;
    $completed = CRICKET_OFFICIAL_COMPLETED_MATCH;
    $totals = $pdo->prepare("SELECT COUNT(*) FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id
        WHERE $visible AND $completed");
    $totals->execute([$userId]);
    $count = (int)$totals->fetchColumn();
    $stmt = $pdo->prepare("SELECT m.id, m.team1, m.team2, m.venue, m.start_time, m.created_at, m.status, m.match_data,
        m.tournament_id, m.series_id, sr.name AS series_name, m.round_name, m.match_order, t.name AS tournament_name
        FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id LEFT JOIN series sr ON sr.id = m.series_id WHERE $visible
        AND (m.status = 'running' OR ($completed))
        ORDER BY (m.status = 'running') DESC, m.start_time DESC, m.id DESC LIMIT 30");
    $stmt->execute([$userId]);
    $matches = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $match) {
        $data = json_decode($match['match_data'], true) ?: [];
        if ($match['status'] === 'running' && !matchHasStartedScoring($data)) continue;
        $match['match_code'] = formatMatchCode($match['id']);
        $match['match_type'] = (string)($data['matchType'] ?? $data['match_type'] ?? '');
        $match['scores'] = [];
        $ballsPerOver = max(1, (int)($data['ballsPerOver'] ?? 6));
        foreach ([0, 1] as $side) {
            $score = $data['teamScoreboard'][$side] ?? [];
            $balls = max(0, (int)($score['ballsPlayed'] ?? 0));
            $match['scores'][] = [
                'score' => isset($score['totalRunScored']) ? (int)$score['totalRunScored'] . '/' . (int)($score['wicketFall'] ?? $score['totalWicket'] ?? 0) : '—',
                'overs' => isset($score['ballsPlayed']) ? intdiv($balls, $ballsPerOver) . '.' . ($balls % $ballsPerOver) : null,
            ];
        }
        $match['result'] = $match['status'] === 'completed' ? (string)($data['verdict'] ?? '') : '';
        unset($match['match_data']);
        $matches[] = $match;
    }
    return ['completed_count' => $count, 'matches' => $matches];
}

function getCricketOfficialReviews($pdo, $userId) {
    $reviewSource = "FROM official_reviews r JOIN users u ON u.id = r.reviewer_user_id AND u.status = 'active'
        WHERE r.official_user_id = ? AND r.rating BETWEEN 1 AND 5";
    $distribution = array_fill(1, 5, 0);
    try {
        $summary = $pdo->prepare("SELECT r.rating, COUNT(*) $reviewSource GROUP BY r.rating");
        $summary->execute([$userId]);
    } catch (PDOException $error) {
        // The existing reviews table may not exist until the first legacy review request.
        if ($error->getCode() !== '42S02') throw $error;
        return ['count' => 0, 'average' => null, 'distribution' => $distribution, 'items' => []];
    }
    $sum = 0;
    $count = 0;
    foreach ($summary->fetchAll(PDO::FETCH_KEY_PAIR) as $rating => $total) {
        $distribution[(int)$rating] = (int)$total;
        $sum += (int)$rating * (int)$total;
        $count += (int)$total;
    }
    $items = [];
    if ($count > 0) {
        $stmt = $pdo->prepare("SELECT CASE WHEN u.privacy_profile = 'public' THEN u.name ELSE 'CricketDep member' END AS reviewer_name,
            r.rating, r.comment, r.created_at $reviewSource ORDER BY r.created_at DESC, r.id DESC LIMIT 30");
        $stmt->execute([$userId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['count' => $count, 'average' => $count ? round($sum / $count, 1) : null, 'distribution' => $distribution, 'items' => $items];
}

function cricketOfficialDirectoryFilters($pdo, $role, $listed, $assignment) {
    $cities = $pdo->prepare("SELECT DISTINCT TRIM(r.service_location) AS city
        FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id
        WHERE $listed AND TRIM(r.service_location) <> '' ORDER BY city");
    $cities->execute([$role]);
    if ($assignment === null) {
        return ['cities' => $cities->fetchAll(PDO::FETCH_COLUMN), 'years' => []];
    }
    $date = CRICKET_OFFICIAL_MATCH_DATE;
    $visible = CRICKET_OFFICIAL_VISIBLE_MATCH . ' AND ' . CRICKET_OFFICIAL_COMPLETED_MATCH;
    $years = $pdo->prepare("SELECT DISTINCT LEFT(($date), 4) AS season
        FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id JOIN matches m ON $assignment = r.user_id
        LEFT JOIN tournaments t ON t.id = m.tournament_id
        WHERE $listed AND u.privacy_stats = 'public' AND $visible ORDER BY season DESC");
    $years->execute([$role]);
    return ['cities' => $cities->fetchAll(PDO::FETCH_COLUMN), 'years' => array_values(array_filter($years->fetchAll(PDO::FETCH_COLUMN)))];
}

header('Cache-Control: no-store');
$roleWrite = in_array($action, ['submit_cricket_role', 'review_cricket_role'], true);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== ($roleWrite ? 'POST' : 'GET')) {
    cricketRoleError(405, 'Method not allowed.');
    return;
}

try {
    $allowedRoles = ['scorer', 'umpire', 'commentator'];
    $viewer = getAuthenticatedSessionUser($pdo);
    if (($viewer['status'] ?? '') !== 'active') $viewer = null;
    $viewerId = (int)($viewer['id'] ?? 0);
    $roleAdmin = in_array($action, ['pending_cricket_roles', 'review_cricket_role'], true);
    if ($roleAdmin && !in_array($viewer['role'] ?? '', ['admin', 'super_admin'], true)) {
        cricketRoleError(403, 'Sign in as an administrator to review applications.');
        return;
    }

    if ($action === 'list_cricket_roles') {
        $userId = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$userId) throw new InvalidArgumentException('Select a valid player.');
        if (($_GET['scope'] ?? '') === 'mine' && !verifyCricketRoleSession($viewerId, $userId)) return;
        $own = $userId === $viewerId;
        $detailRole = $_GET['profile_role'] ?? '';
        if ($detailRole !== '' && !in_array($detailRole, $allowedRoles, true)) throw new InvalidArgumentException('Select a valid cricket role.');
        $profileFields = $detailRole === '' ? '' : ', COALESCE(r.listing_photo, u.profile_image) AS profile_image, u.privacy_stats, CASE WHEN ? > 0 THEN COALESCE(NULLIF(r.contact_phone, \'\'), u.mobile) END AS contact_mobile, CASE WHEN ? > 0 THEN COALESCE(NULLIF(r.contact_email, \'\'), u.email) END AS contact_email';
        if ($own && ($_GET['scope'] ?? '') === 'mine') $profileFields .= ', r.listing_photo';
        $profileFilter = $detailRole === '' ? '' : ' AND r.role = ?';
        $stmt = $pdo->prepare("SELECT u.name, r.role, r.status, r.service_location, r.experience, r.experience_years, r.availability,
            r.fees, r.fees_per_match, r.fees_per_day, r.qualification, r.contact_phone, r.contact_email, COALESCE(r.reviewed_at, r.submitted_at) AS member_since,
            (r.status = 'approved' AND u.privacy_profile = 'public') AS is_listed,
            CASE WHEN ? = 1 THEN r.review_note END AS review_note,
            CASE WHEN r.role = 'scorer' AND (? = 1 OR u.privacy_stats = 'public') THEN
                (SELECT COUNT(*) FROM matches m WHERE m.primary_scorer_id = r.user_id AND m.is_finalized = 1 AND m.status = 'completed')
            END AS finalized_primary_matches $profileFields
            FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id
            WHERE r.user_id = ? AND u.status = 'active'
            AND (? = 1 OR (r.status = 'approved' AND u.privacy_profile = 'public')) $profileFilter ORDER BY r.role");
        $params = [(int)$own, (int)$own];
        if ($detailRole !== '') array_push($params, $viewerId, $viewerId);
        array_push($params, $userId, (int)$own);
        if ($detailRole !== '') $params[] = $detailRole;
        $stmt->execute($params);
        $rolePrefix = ['scorer' => 'CD-SC', 'umpire' => 'CD-UM', 'commentator' => 'CD-CM'];
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($records as &$rec) {
            $rec['user_id'] = (int)$userId;
            $rec['cricket_id'] = 'CD-P' . str_pad((string)(int)$userId, 4, '0', STR_PAD_LEFT);
            $rec['official_code'] = ($rolePrefix[$rec['role']] ?? 'CD-OF') . str_pad((string)(int)$userId, 4, '0', STR_PAD_LEFT);
        }
        unset($rec);
        $response = ['status' => 'success', 'own' => $own, 'data' => $records];
        if ($detailRole !== '' && ($records[0]['status'] ?? '') === 'approved') {
            $response['activity'] = $own || $records[0]['privacy_stats'] === 'public' ? getCricketOfficialActivity($pdo, $userId, $detailRole) : null;
            $response['reviews'] = getCricketOfficialReviews($pdo, $userId);
        }
        echo json_encode($response);
        return;
    }

    if ($action === 'pending_cricket_roles') {
        $stmt = $pdo->prepare("SELECT r.user_id, r.role, r.service_location, r.experience, r.experience_years, r.availability,
            r.fees, r.fees_per_match, r.fees_per_day,
            r.qualification, r.submitted_at, u.name FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id
            WHERE r.status = 'pending' AND u.status = 'active' AND r.user_id <> ? ORDER BY r.submitted_at, r.user_id, r.role");
        $stmt->execute([$viewerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $rolePrefix = ['scorer' => 'CD-SC', 'umpire' => 'CD-UM', 'commentator' => 'CD-CM'];
        foreach ($rows as &$rw) {
            $uidInt = (int)$rw['user_id'];
            $rw['cricket_id'] = 'CD-P' . str_pad((string)$uidInt, 4, '0', STR_PAD_LEFT);
            $rw['official_code'] = ($rolePrefix[$rw['role']] ?? 'CD-OF') . str_pad((string)$uidInt, 4, '0', STR_PAD_LEFT);
        }
        unset($rw);
        echo json_encode(['status' => 'success', 'data' => $rows]);
        return;
    }

    $input = $roleWrite ? json_decode(file_get_contents('php://input'), true) : $_GET;
    if ($action === 'submit_cricket_role') {
        if (array_key_exists('expected_user_id', is_array($input) ? $input : [])) {
            $expectedId = filter_var($input['expected_user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$expectedId) throw new InvalidArgumentException('Select a valid account.');
            if (!verifyCricketRoleSession($viewerId, $expectedId)) return;
        } elseif (!$viewerId) {
            cricketRoleError(403, 'Sign in to register a cricket role.');
            return;
        }
    }
    $role = $input['role'] ?? '';
    if (!in_array($role, $allowedRoles, true)) throw new InvalidArgumentException('Select Scorer, Umpire or Commentator.');

    if ($action === 'search_cricket_roles') {
        $query = cricketRoleText($input['q'] ?? '', 'a search term', 100);
        $browse = ($input['browse'] ?? '') === '1';
        if ($query === '' && !$browse) {
            echo json_encode(['status' => 'success', 'data' => []]);
            return;
        }
        $contains = '%' . strtr($query, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
        $picker = ($input['picker'] ?? '') === '1';
        $directory = $browse && !$picker;
        $listed = "r.role = ? AND r.status = 'approved' AND u.status = 'active' AND u.privacy_profile = 'public'";
        $directoryFields = $cityFilter = $periodFilter = '';
        $periodParams = $cityParams = [];
        $assignment = $role === 'commentator' ? null : ($role === 'umpire' ? 'm.umpire_user_id' : 'm.primary_scorer_id');
        if ($directory) {
            $city = cricketRoleText($input['city'] ?? '', 'a city or service area', 100);
            $year = cricketRoleText($input['year'] ?? '', 'a season year', 4);
            $month = cricketRoleText($input['month'] ?? '', 'a month', 2);
            if ($year !== '' && !preg_match('/^[1-9][0-9]{3}$/D', $year)) throw new InvalidArgumentException('Select a valid year.');
            if ($month !== '' && !preg_match('/^(?:[1-9]|1[0-2])$/D', $month)) throw new InvalidArgumentException('Select a valid month.');

            if ($assignment === null && ($year !== '' || $month !== '')) {
                echo json_encode([
                    'status' => 'success',
                    'data' => [],
                    'filters' => cricketOfficialDirectoryFilters($pdo, $role, $listed, null)
                ]);
                return;
            }
            if ($city !== '') {
                $cityFilter = 'AND TRIM(r.service_location) = ?';
                $cityParams[] = $city;
            }
            if ($assignment === null) {
                $directoryFields = ", r.fees, r.fees_per_match, r.fees_per_day, NULL AS completed_match_count";
            } else {
                $date = CRICKET_OFFICIAL_MATCH_DATE;
                $activityWhere = CRICKET_OFFICIAL_VISIBLE_MATCH . ' AND ' . CRICKET_OFFICIAL_COMPLETED_MATCH;
                if ($year !== '') {
                    $activityWhere .= " AND LEFT(($date), 4) = ?";
                    $periodParams[] = $year;
                }
                if ($month !== '') {
                    $activityWhere .= " AND SUBSTRING(($date), 6, 2) = ?";
                    $periodParams[] = str_pad($month, 2, '0', STR_PAD_LEFT);
                }
                if ($periodParams) $periodFilter = 'HAVING completed_match_count > 0';
                $directoryFields = ", r.fees, r.fees_per_match, r.fees_per_day, CASE WHEN u.privacy_stats = 'public' THEN
                    (SELECT COUNT(*) FROM matches m LEFT JOIN tournaments t ON t.id = m.tournament_id
                        WHERE $assignment = r.user_id AND $activityWhere) END AS completed_match_count";
            }
        }
        $avatarField = $picker ? '' : ', COALESCE(r.listing_photo, u.profile_image) AS profile_image';
        $listingQuery = "SELECT u.id, u.name, r.role, r.service_location, r.availability $avatarField $directoryFields";
        if ($directory) {
            $listingQuery .= ", u.city AS account_city, CASE WHEN ? > 0 THEN COALESCE(NULLIF(r.contact_phone, ''), u.mobile) END AS contact_mobile, CASE WHEN ? > 0 THEN COALESCE(NULLIF(r.contact_email, ''), u.email) END AS contact_email FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id
                WHERE $listed $cityFilter $periodFilter";
            $stmt = $pdo->prepare("SELECT id, name, role, service_location, availability, profile_image, fees, fees_per_match, fees_per_day,
                    contact_mobile, contact_email, completed_match_count, official_rank
                FROM (SELECT listings.*, CASE WHEN completed_match_count > 0
                    THEN RANK() OVER (ORDER BY completed_match_count DESC) END AS official_rank FROM ($listingQuery) listings) ranked
                WHERE name LIKE ? ESCAPE '=' OR service_location LIKE ? ESCAPE '=' OR account_city LIKE ? ESCAPE '='
                ORDER BY completed_match_count DESC, (name = ?) DESC, name, id LIMIT 30");
        } else {
            $stmt = $pdo->prepare("$listingQuery
            FROM cricket_role_profiles r JOIN users u ON u.id = r.user_id
            WHERE $listed
            AND (u.name LIKE ? ESCAPE '=' OR r.service_location LIKE ? ESCAPE '=' OR u.city LIKE ? ESCAPE '=')
            ORDER BY (u.name = ?) DESC, u.name, u.id LIMIT 30");
        }
        $queryParams = $periodParams;
        if ($directory) array_push($queryParams, $viewerId, $viewerId);
        $queryParams = array_merge($queryParams, [$role], $cityParams, [$contains, $contains, $contains, $query]);
        $stmt->execute($queryParams);
        $response = ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
        $rolePrefix = ['scorer' => 'CD-SC', 'umpire' => 'CD-UM', 'commentator' => 'CD-CM'];
        foreach ($response['data'] as &$row) {
            $oid = (int)($row['id'] ?? 0);
            $rName = $row['role'] ?? $role;
            $row['cricket_id'] = $oid > 0 ? ('CD-P' . str_pad((string)$oid, 4, '0', STR_PAD_LEFT)) : '';
            $row['official_code'] = $oid > 0 ? (($rolePrefix[$rName] ?? 'CD-OF') . str_pad((string)$oid, 4, '0', STR_PAD_LEFT)) : '';
            if ($directory) {
                // Keep the previous scorer-only field available for older directory clients.
                $row['finalized_primary_matches'] = $role === 'scorer' ? $row['completed_match_count'] : null;
            }
        }
        unset($row);
        if ($directory) {
            $response['filters'] = cricketOfficialDirectoryFilters($pdo, $role, $listed, $assignment);
        }
        echo json_encode($response);
        return;
    }

    if ($action === 'submit_cricket_role') {
        $location = cricketRoleText($input['service_location'] ?? '', 'your service city or area', 100, true);
        $experience = cricketRoleText($input['experience'] ?? '', 'your cricket experience', 400);
        $availability = cricketRoleText($input['availability'] ?? '', 'your availability', 160, true);
        $fees = isset($input['fees']) ? cricketRoleText($input['fees'], 'your fees', 100) : null;
        $matchRate = cricketRoleRate($input['fees_per_match'] ?? null, 'fees per match');
        $dayRate = cricketRoleRate($input['fees_per_day'] ?? null, 'fees per day');
        $years = $input['experience_years'] ?? '';
        if ($years !== '') {
            $years = filter_var($years, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
            if ($years === false) throw new InvalidArgumentException('Enter whole years of experience from 0 to 100.');
        } else {
            $years = null;
        }
        $qualification = cricketRoleText($input['qualification'] ?? '', 'your qualification', 200);
        $contactPhone = cricketRoleText($input['contact_phone'] ?? '', 'a contact phone number', 30);
        $contactEmail = cricketRoleText($input['contact_email'] ?? '', 'a contact email address', 160);
        if ($contactEmail !== '' && !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid contact email address.');
        }
        $photoSubmitted = array_key_exists('listing_photo', $input);
        $listingPhoto = $photoSubmitted ? cricketRolePhoto($input['listing_photo']) : null;

        // Lock the account row so concurrent first submissions for the same role are serialized.
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, privacy_profile FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $stmt->execute([$viewerId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            $pdo->rollBack();
            cricketRoleError(403, 'Your account is unavailable.');
            return;
        }
        $stmt = $pdo->prepare('SELECT status, fees, fees_per_match, fees_per_day, experience_years, listing_photo, contact_phone, contact_email FROM cricket_role_profiles WHERE user_id = ? AND role = ? FOR UPDATE');
        $stmt->execute([$viewerId, $role]);
        $previous = $stmt->fetch(PDO::FETCH_ASSOC);
        $state = $previous['status'] ?? null;
        if ($state && !in_array($state, ['changes_requested', 'approved'], true)) {
            $pdo->rollBack();
            cricketRoleError(409, 'You already have a listing for this role.');
            return;
        }
        $fees = $fees ?? $previous['fees'] ?? '';
        if (!array_key_exists('fees_per_match', $input)) $matchRate = $previous['fees_per_match'] ?? null;
        if (!array_key_exists('fees_per_day', $input)) $dayRate = $previous['fees_per_day'] ?? null;
        if (!array_key_exists('experience_years', $input)) $years = $previous['experience_years'] ?? null;
        if (!array_key_exists('contact_phone', $input)) $contactPhone = $previous['contact_phone'] ?? null;
        else $contactPhone = $contactPhone !== '' ? $contactPhone : null;
        if (!array_key_exists('contact_email', $input)) $contactEmail = $previous['contact_email'] ?? null;
        else $contactEmail = $contactEmail !== '' ? $contactEmail : null;
        if (!$photoSubmitted) $listingPhoto = $previous['listing_photo'] ?? null;
        $stmt = $state ? $pdo->prepare("UPDATE cricket_role_profiles SET service_location = ?, experience = ?, availability = ?,
            fees = ?, fees_per_match = ?, fees_per_day = ?, experience_years = ?, qualification = ?,
            contact_phone = ?, contact_email = ?,
            listing_photo = ?, status = 'approved', review_note = NULL,
            submitted_at = IF(? = 'approved', submitted_at, CURRENT_TIMESTAMP),
            reviewed_at = IF(? = 'approved', reviewed_at, NULL), reviewed_by = IF(? = 'approved', reviewed_by, NULL) WHERE user_id = ? AND role = ?")
            : $pdo->prepare('INSERT INTO cricket_role_profiles (service_location, experience, availability, fees, fees_per_match,
                fees_per_day, experience_years, qualification, contact_phone, contact_email, listing_photo, user_id, role, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'approved\')');
        $executeParams = [$location, $experience, $availability, $fees, $matchRate, $dayRate, $years, $qualification, $contactPhone, $contactEmail, $listingPhoto];
        if ($state) {
            array_push($executeParams, $state, $state, $state, $viewerId, $role);
        } else {
            array_push($executeParams, $viewerId, $role);
        }
        $stmt->execute($executeParams);
        $pdo->commit();
        try {
            $uInfo = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
            $uInfo->execute([$viewerId]);
            $uName = trim((string)($uInfo->fetchColumn() ?: 'An official'));
            $roleLabel = ucfirst($role);
            $verb = $state ? 'updated' : 'submitted';
            cricNotifyAdmins($pdo, 'official_role', $viewerId, "Official profile {$verb}: {$roleLabel}", "{$uName} {$verb} a {$roleLabel} profile ({$location}).", false);
        } catch (Throwable $ignore) {}
        echo json_encode(['status' => 'success', 'state' => 'approved', 'listed' => $account['privacy_profile'] === 'public']);
        return;
    }

    $userId = filter_var($input['user_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$userId) throw new InvalidArgumentException('Select a valid applicant.');
    if ($userId === $viewerId) {
        cricketRoleError(403, 'Another administrator must review your application.');
        return;
    }
    $state = $input['decision'] ?? '';
    if (!in_array($state, ['approved', 'changes_requested'], true)) throw new InvalidArgumentException('Select a review decision.');
    $note = cricketRoleText($input['note'] ?? '', 'a review note', 400, $state === 'changes_requested');
    $stmt = $pdo->prepare("UPDATE cricket_role_profiles r JOIN users u ON u.id = r.user_id
        SET r.status = ?, r.review_note = ?, r.reviewed_by = ?, r.reviewed_at = CURRENT_TIMESTAMP
        WHERE r.user_id = ? AND r.role = ? AND r.status = 'pending' AND u.status = 'active'");
    $stmt->execute([$state, $note ?: null, $viewerId, $userId, $role]);
    if (!$stmt->rowCount()) {
        cricketRoleError(409, 'This application is no longer pending. Reload the queue.');
        return;
    }
    $roleLabel = ucfirst($role);
    $statusText = $state === 'approved'
        ? "Your {$roleLabel} official profile has been approved!"
        : "Update needed for your {$roleLabel} official profile" . ($note !== '' ? ": {$note}" : '.');
    cricNotifyInbox($pdo, [$userId], "role_review:{$role}:{$state}", $statusText, [
        'meta' => ['official_role' => $role],
        'reset_unread' => true,
    ]);
    echo json_encode(['status' => 'success', 'state' => $state]);
} catch (InvalidArgumentException $error) {
    cricketRoleError(400, $error->getMessage());
} catch (PDOException $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Cricket role workflow: ' . $error->getMessage());
    cricketRoleError(500, 'Cricket roles are temporarily unavailable.');
}
