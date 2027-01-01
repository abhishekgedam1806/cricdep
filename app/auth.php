<?php
// Authentication endpoints. Configuration is supplied through server environment variables.
if (session_status() === PHP_SESSION_NONE) {
    $sessionDir = __DIR__ . '/sessions';
    if (is_dir($sessionDir) && is_writable($sessionDir)) session_save_path($sessionDir);
    ini_set('session.gc_maxlifetime', 2592000);
    session_set_cookie_params([
        'lifetime' => 2592000, 'path' => '/', 'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax'
    ]);
    session_start();
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notify-helper.php';
// Reject legacy admin sessions even when this endpoint is called directly.
if (!empty($_SESSION['user_id']) && empty($_SESSION['admin_mfa'])) {
    $check = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $check->execute([(int)$_SESSION['user_id']]);
    if (in_array(strtolower((string)$check->fetchColumn()), ['admin', 'super_admin'], true))
        unset($_SESSION['user_id'], $_SESSION['role']);
}
header('Cache-Control: no-store');

function cricAuthConfig($key) {
    return trim((string)(getenv('CRIC_' . $key) ?: ''));
}
function cricAuthBase() {
    $base = rtrim(cricAuthConfig('AUTH_BASE_URL'), '/');
    if (!$base || !preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-z0-9_/-]+)?$~i', $base)
        && !preg_match('~^http://(?:localhost|127\.0\.0\.1)(?::[0-9]+)?(?:/[a-z0-9_/-]+)?$~i', $base)) {
        throw new RuntimeException('Configure CRIC_AUTH_BASE_URL on the server.');
    }
    return $base;
}
function cricAuthTables($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_credentials (
        user_id INT PRIMARY KEY, email VARCHAR(254) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_google (
        google_sub VARCHAR(255) PRIMARY KEY, user_id INT NOT NULL UNIQUE, email VARCHAR(254) NOT NULL UNIQUE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_tokens (
        token_hash CHAR(64) PRIMARY KEY, purpose VARCHAR(20) NOT NULL,
        email VARCHAR(254) NOT NULL, payload LONGTEXT NOT NULL, expires_at DATETIME NOT NULL,
        KEY token_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_rate (
        bucket CHAR(64) PRIMARY KEY, attempts INT NOT NULL, expires_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=ascii");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_firebase (
        firebase_uid VARCHAR(128) PRIMARY KEY, user_id INT NOT NULL, provider VARCHAR(40) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY firebase_user_id (user_id),
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
}
function cricAuthRate($pdo, $key, $limit = 12) {
    $bucket = hash('sha256', $key . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $s = $pdo->prepare("INSERT INTO auth_rate (bucket, attempts, expires_at)
        VALUES (?, 1, DATE_ADD(NOW(), INTERVAL 15 MINUTE))
        ON DUPLICATE KEY UPDATE attempts = IF(expires_at <= NOW(), 1, attempts + 1),
        expires_at = IF(expires_at <= NOW(), DATE_ADD(NOW(), INTERVAL 15 MINUTE), expires_at)");
    $s->execute([$bucket]);
    $s = $pdo->prepare("SELECT attempts FROM auth_rate WHERE bucket = ?");
    $s->execute([$bucket]);
    if ((int)$s->fetchColumn() > $limit) throw new InvalidArgumentException('Too many attempts. Try again in 15 minutes.');
}
function cricAuthEmail($email) {
    if (!is_string($email)) throw new InvalidArgumentException('Enter a valid email.');
    $email = strtolower(trim($email));
    if (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email.');
    return $email;
}
function cricAuthPassword($password) {
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72)
        throw new InvalidArgumentException('Use a password between 12 and 72 bytes.');
    return password_hash($password, PASSWORD_DEFAULT);
}
function cricAuthUser($pdo, $id) {
    $s = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $s->execute([(int)$id]);
    $u = $s->fetch(PDO::FETCH_ASSOC);
    if (!$u || ($u['status'] ?? 'active') !== 'active') throw new InvalidArgumentException('Account unavailable.');
    unset($u['password'], $u['password_hash'], $u['reset_token']);
    return $u;
}
function cricAuthIsAdmin($user) {
    return in_array(strtolower((string)($user['role'] ?? '')), ['admin', 'super_admin'], true);
}
function cricAuthBegin($pdo, $id) {
    $user = cricAuthUser($pdo, $id);
    if (cricAuthIsAdmin($user)) {
        if (!preg_match('/^[0-9]{10}$/', (string)($user['mobile'] ?? '')))
            throw new InvalidArgumentException('Admin mobile must be configured by the operator.');
        session_regenerate_id(true);
        unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['admin_mfa']);
        $_SESSION['pending_admin_mfa'] = ['id' => (int)$id, 'time' => time()];
        return ['status' => 'success', 'mfaRequired' => true];
    }
    return ['status' => 'success', 'user' => cricAuthSignIn($pdo, $id)];
}
function cricAuthPendingAdmin($pdo) {
    $pending = $_SESSION['pending_admin_mfa'] ?? [];
    if (empty($pending['id']) || time() - ($pending['time'] ?? 0) > 300)
        throw new InvalidArgumentException('Admin verification expired. Sign in again.');
    $user = cricAuthUser($pdo, $pending['id']);
    if (!cricAuthIsAdmin($user)) throw new InvalidArgumentException('Account unavailable.');
    return $user;
}
function cricAuthSignIn($pdo, $id, $adminMfa = false) {
    $user = cricAuthUser($pdo, $id);
    if (cricAuthIsAdmin($user) && !$adminMfa) throw new InvalidArgumentException('Admin requires two-step sign-in.');
    $isNewSignIn = ((int)($_SESSION['user_id'] ?? 0) !== (int)$user['id']);
    session_regenerate_id(true);
    $_SESSION['admin_mfa'] = $adminMfa;
    unset($_SESSION['pending_admin_mfa']);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['role'] = $user['role'] ?? 'user';
    unset($_SESSION['verified_mobile']);
    if ($isNewSignIn && (int)($GLOBALS['cric_just_welcomed_user_id'] ?? 0) !== (int)$user['id']) {
        try {
            cricNotifyInbox($pdo, [(int)$user['id']], 'login:' . hash('sha256', session_id()), 'You signed in to CricketDep.');
        } catch (Throwable $ignore) {}
    }
    return $user;
}
function cricAuthToken($pdo, $purpose, $email, $payload) {
    $token = bin2hex(random_bytes(32));
    $s = $pdo->prepare("INSERT INTO auth_tokens (token_hash, purpose, email, payload, expires_at)
        VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))");
    $s->execute([hash('sha256', $token), $purpose, $email, json_encode($payload)]);
    return $token;
}
function cricAuthMail($email, $purpose, $token) {
    $base = cricAuthBase();
    $from = cricAuthConfig('MAIL_FROM');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Configure CRIC_MAIL_FROM and PHP mail delivery.');
    $url = $base . '/app/auth.php?action=consume&token=' . rawurlencode($token) . '&purpose=' . rawurlencode($purpose);
    $subject = $purpose === 'reset' ? 'Reset your Cricboard password' : 'Verify your Cricboard email';
    if (!mail($email, $subject, "Open this link within 30 minutes:\n" . $url . "\n", 'From: ' . $from))
        throw new RuntimeException('Email delivery is unavailable.');
}
function cricAuthHttp($url, $fields = null, $headers = [], $basic = null) {
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required.');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers
    ]);
    if ($fields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    if ($basic !== null) curl_setopt($ch, CURLOPT_USERPWD, $basic);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($json)) throw new RuntimeException('Authentication provider unavailable or verification failed.');
    return $json;
}
function cricAuthTwilio($mobile, $code = null) {
    if (!preg_match('/^[0-9]{10}$/', $mobile)) throw new InvalidArgumentException('Enter a valid 10-digit Indian mobile number.');
    $sid = cricAuthConfig('TWILIO_ACCOUNT_SID');
    $secret = cricAuthConfig('TWILIO_AUTH_TOKEN');
    $service = cricAuthConfig('TWILIO_VERIFY_SERVICE_SID');
    if (!$sid || !$secret || !$service) throw new RuntimeException('Mobile OTP is not configured.');
    $url = 'https://verify.twilio.com/v2/Services/' . rawurlencode($service);
    $fields = ['To' => '+91' . $mobile];
    if ($code === null) {
        $fields['Channel'] = 'sms';
        $result = cricAuthHttp($url . '/Verifications', $fields, [], $sid . ':' . $secret);
        if (($result['status'] ?? '') !== 'pending') throw new RuntimeException('Could not send OTP.');
    } else {
        if (!preg_match('/^[0-9]{4,10}$/', $code)) throw new InvalidArgumentException('Invalid OTP.');
        $fields['Code'] = $code;
        $result = cricAuthHttp($url . '/VerificationCheck', $fields, [], $sid . ':' . $secret);
        if (($result['status'] ?? '') !== 'approved') throw new InvalidArgumentException('Invalid or expired OTP.');
    }
}
function cricAuthWhatsAppOtpTtl() {
    $ttl = (int)(cricAuthConfig('WABA_OTP_TTL_SECONDS') ?: 300);
    return max(60, min(5400, $ttl));
}
function cricAuthSendWhatsAppOtp($mobile, $otp) {
    if (!preg_match('/^[0-9]{10}$/', $mobile)) throw new InvalidArgumentException('Enter a valid 10-digit Indian mobile number.');
    $accessToken = cricAuthConfig('WABA_ACCESS_TOKEN');
    $phoneNumberId = cricAuthConfig('WABA_PHONE_NUMBER_ID');
    $template = cricAuthConfig('WABA_OTP_TEMPLATE_NAME');
    $language = cricAuthConfig('WABA_OTP_LANGUAGE') ?: 'en_US';
    $version = cricAuthConfig('WABA_GRAPH_VERSION') ?: 'v27.0';
    if (!$accessToken || !$phoneNumberId || !$template)
        throw new RuntimeException('WhatsApp OTP is not configured on the server.');
    if (!preg_match('/^[a-z0-9_]{1,512}$/i', $template)
        || !preg_match('/^[a-z]{2}_[A-Z]{2}$/', $language)
        || !preg_match('/^v[0-9]+\.[0-9]+$/', $version))
        throw new RuntimeException('WhatsApp OTP configuration is invalid.');
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for WhatsApp OTP.');

    $payload = [
        'messaging_product' => 'whatsapp',
        'recipient_type' => 'individual',
        'to' => '91' . $mobile,
        'type' => 'template',
        'template' => [
            'name' => $template,
            'language' => ['code' => $language],
            'components' => [
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $otp]]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => $otp]]]
            ]
        ]
    ];
    $url = 'https://graph.facebook.com/' . $version . '/' . rawurlencode($phoneNumberId) . '/messages';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload)
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlFailed = $body === false;
    curl_close($ch);
    $result = is_string($body) ? json_decode($body, true) : null;
    if ($curlFailed || $status < 200 || $status >= 300 || empty($result['messages'][0]['id'])) {
        $errorCode = is_array($result) ? (string)($result['error']['code'] ?? '') : '';
        error_log('WABA OTP send failed with HTTP ' . $status . ($errorCode !== '' ? ', Meta code ' . $errorCode : ''));
        throw new RuntimeException('WhatsApp OTP could not be sent. Check the WABA sender and approved authentication template.');
    }
}
function cricAuthCreateUser($pdo, $name, $email) {
    $mobile = 'E_' . bin2hex(random_bytes(8));
    $s = $pdo->prepare("INSERT INTO users (name, mobile, email, role, status) VALUES (?, ?, ?, 'user', 'active')");
    $s->execute([$name, $mobile, $email]);
    return (int)$pdo->lastInsertId();
}
function cricAuthFirebaseIdentity($idToken) {
    if (!is_string($idToken) || strlen($idToken) < 100 || strlen($idToken) > 5000)
        throw new InvalidArgumentException('Firebase sign-in expired. Sign in again.');
    $config = json_decode((string)file_get_contents(__DIR__ . '/firebase-config.json'), true);
    $apiKey = (string)($config['apiKey'] ?? '');
    if (!$apiKey) throw new RuntimeException('Firebase web API key is not configured.');
    $ch = curl_init('https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode($apiKey));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['idToken' => $idToken])
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $result = is_string($body) ? json_decode($body, true) : null;
    $user = $result['users'][0] ?? null;
    if ($status !== 200 || !is_array($user) || empty($user['localId']))
        throw new InvalidArgumentException('Firebase sign-in expired or could not be verified. Sign in again.');
    $user['email'] = isset($user['email']) ? strtolower(trim((string)$user['email'])) : '';
    $user['phoneNumber'] = isset($user['phoneNumber']) ? trim((string)$user['phoneNumber']) : '';
    $user['emailVerified'] = !empty($user['emailVerified']);
    return $user;
}
function cricAuthDemoOtpEnabled() {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\\d+$/', '', $host);
    return in_array($host, ['localhost', '127.0.0.1', '::1', 'cricdemo.solocomdigi.com'], true)
        || (bool)preg_match('/^[a-z0-9-]+\\.ngrok(?:-free)?\\.(?:app|io|dev)$/i', $host);
}
function cricAuthLocalAdminDemoEnabled() {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\\d+$/', '', $host);
    return in_array($host, ['localhost', '127.0.0.1', '::1', 'cricdemo.solocomdigi.com'], true);
}
function cricAuthOnboardingFields($data, $includeDefaultsForNewInsert = false) {
    $fields = [];
    foreach ([
        'country' => 100, 'state' => 100, 'city' => 100, 'dob' => 20,
        'batting_style' => 50, 'bowling_style' => 50, 'cricket_role' => 50,
        'favorite_shot' => 100
    ] as $key => $maxLen) {
        if (array_key_exists($key, $data)) {
            $val = preg_replace('/\s+/u', ' ', trim((string)$data[$key]));
            if ($val !== null) {
                if (mb_strlen($val, 'UTF-8') > $maxLen || preg_match('/[<>\x00-\x1F]/u', $val)) {
                    throw new InvalidArgumentException("Invalid {$key} value.");
                }
                if ($val !== '' || $includeDefaultsForNewInsert) {
                    $fields[$key] = $val;
                }
            }
        } elseif ($includeDefaultsForNewInsert) {
            $fields[$key] = '';
        }
    }
    if (array_key_exists('jersey_number', $data)) {
        $jn = preg_replace('/\D/', '', trim((string)$data['jersey_number']));
        if (strlen($jn) > 4) throw new InvalidArgumentException('Jersey number can be up to 4 digits.');
        if ($jn !== '' || $includeDefaultsForNewInsert) $fields['jersey_number'] = $jn;
    } elseif ($includeDefaultsForNewInsert) {
        $fields['jersey_number'] = '';
    }
    if (array_key_exists('privacy_profile', $data)) {
        $pp = strtolower(trim((string)$data['privacy_profile']));
        if (in_array($pp, ['public', 'private'], true)) {
            $fields['privacy_profile'] = $pp;
        }
    } elseif ($includeDefaultsForNewInsert) {
        $fields['privacy_profile'] = 'public';
    }
    $image = (string)($data['profile_image'] ?? '');
    if ($image !== '') {
        if (strlen($image) > 2800000 || !preg_match('~^data:image/(?:png|jpeg|webp);base64,[A-Za-z0-9+/=]+$~', $image)) {
            throw new InvalidArgumentException('Profile photo is invalid or too large.');
        }
        $fields['profile_image'] = $image;
    } elseif ($includeDefaultsForNewInsert) {
        $fields['profile_image'] = null;
    }
    return $fields;
}
function cricAuthFirebaseSession($pdo, $data) {
    $identity = cricAuthFirebaseIdentity($data['idToken'] ?? '');
    $uid = (string)$identity['localId'];
    $email = (string)$identity['email'];
    $phone = (string)$identity['phoneNumber'];
    $name = trim((string)($data['displayName'] ?? ''));
    if (mb_strlen($name) > 100) throw new InvalidArgumentException('Name is too long.');

    $mapped = $pdo->prepare('SELECT user_id FROM auth_firebase WHERE firebase_uid = ? LIMIT 1');
    $mapped->execute([$uid]);
    $userId = (int)$mapped->fetchColumn();
    $createdNewUser = false;
    if (!$userId) {
        $legacySessionId = (int)($_SESSION['user_id'] ?? 0);
        if (!$userId && $email && !empty($data['legacySession']) && $legacySessionId) {
            $legacyUser = cricAuthUser($pdo, $legacySessionId);
            if (strtolower(trim((string)($legacyUser['email'] ?? ''))) === $email) $userId = $legacySessionId;
        }
        if (!$userId && $email && !$identity['emailVerified'] && !$phone)
            throw new InvalidArgumentException('Verify your email before continuing.');
        $matches = [];
        if (!$userId && $email && $identity['emailVerified']) {
            $find = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) ORDER BY id LIMIT 2');
            $find->execute([$email]);
            $matches = array_merge($matches, array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN)));
        }
        if (!$userId && $phone && preg_match('/^\+91[6-9][0-9]{9}$/', $phone)) {
            $digits = substr($phone, 1);
            $tenDigits = substr($digits, -10);
            $find = $pdo->prepare("SELECT id FROM users WHERE REPLACE(REPLACE(REPLACE(mobile, '+', ''), ' ', ''), '-', '') IN (?, ?) ORDER BY id LIMIT 2");
            $find->execute([$digits, $tenDigits]);
            $matches = array_merge($matches, array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN)));
        } elseif ($phone) {
            throw new InvalidArgumentException('Only valid Indian mobile numbers can sign in here.');
        }
        $matches = array_values(array_unique(array_filter($matches)));
        if (!$userId && count($matches) > 1) throw new InvalidArgumentException('This email and mobile belong to different CricketDep accounts. Contact support to link them.');
        if (!$userId && $matches) {
            $userId = (int)$matches[0];
            $pdo->prepare("UPDATE users SET role = 'user' WHERE id = ? AND role = 'guest'")->execute([$userId]);
        } elseif (!$userId) {
            if (!$name) return ['status' => 'success', 'profileRequired' => true];
            if (!$email && !$phone) throw new InvalidArgumentException('Firebase account has no verified email or mobile number.');
            if (!$email && !$identity['emailVerified'] && !preg_match('/^\+91[6-9][0-9]{9}$/', $phone))
                throw new InvalidArgumentException('Verify your email or mobile before continuing.');
            $mobile = $phone ?: ('E_' . bin2hex(random_bytes(8)));
            $create = $pdo->prepare("INSERT INTO users (name, mobile, email, city, state, country, dob, batting_style, bowling_style, cricket_role, jersey_number, favorite_shot, role, status) VALUES (?, ?, ?, '', '', '', '', '', '', '', '', '', 'user', 'active')");
            $create->execute([$name, $mobile, $email ?: null]);
            $userId = (int)$pdo->lastInsertId();
            $createdNewUser = true;
        }
        $provider = (string)($identity['providerUserInfo'][0]['providerId'] ?? 'firebase');
        $link = $pdo->prepare('INSERT INTO auth_firebase (firebase_uid, user_id, provider) VALUES (?, ?, ?)');
        $link->execute([$uid, $userId, substr($provider, 0, 40)]);
    }
    if ($createdNewUser) {
        $GLOBALS['cric_just_welcomed_user_id'] = $userId;
        cricNotifyInbox($pdo, [$userId], 'welcome', 'Welcome to CricketDep! Your account is ready.');
        cricNotifyAdmins($pdo, 'player_added', $userId, 'New player registered', "{$name}" . ($email ? " ({$email})" : ($phone ? " ({$phone})" : '')) . " joined CricketDep [#{$userId}].", false);
    }

    cricAuthUser($pdo, $userId);
    $onboardingFields = cricAuthOnboardingFields($data, false);
    if ($onboardingFields) {
        $sets = [];
        $values = [];
        foreach ($onboardingFields as $column => $value) {
            $sets[] = '`' . $column . '` = ?';
            $values[] = $value;
        }
        $values[] = $userId;
        $update = $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?');
        $update->execute($values);
    }
    if ((int)($_SESSION['user_id'] ?? 0) === $userId && cricAuthIsAdmin(cricAuthUser($pdo, $userId)) && !empty($_SESSION['admin_mfa'])) {
        return ['status' => 'success', 'user' => cricAuthUser($pdo, $userId)];
    }
    $authRes = cricAuthBegin($pdo, $userId);
    if ($createdNewUser && empty($authRes['mfaRequired'])) {
        $authRes['isNewUser'] = true;
    }
    return $authRes;
}
function cricAuthRedirect($suffix = '') {
    header('Location: ' . cricAuthBase() . '/?auth=' . rawurlencode($suffix), true, 303);
    exit;
}

$authAction = $_GET['action'] ?? '';
$legacyActions = ['send_otp', 'verify_otp', 'register', 'verify_otp_and_link'];
$isLegacy = isset($action) && in_array($action, $legacyActions, true) && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'api.php';
if ($isLegacy) $authAction = $action;
try {
    cricAuthTables($pdo);
    if ($authAction === 'current_user' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        header('Content-Type: application/json');
        $id = (int)($_SESSION['user_id'] ?? 0);
        if (!$id) throw new InvalidArgumentException('Sign in first.');
        $isNewOnboarding = !empty($_SESSION['cric_new_onboarding']) && (int)$_SESSION['cric_new_onboarding'] === $id;
        unset($_SESSION['cric_new_onboarding']);
        echo json_encode(['status' => 'success', 'isNewUser' => $isNewOnboarding, 'user' => cricAuthUser($pdo, $id)]);
        exit;
    }
    if ($authAction === 'google_start') {
        $client = cricAuthConfig('GOOGLE_CLIENT_ID');
        if (!$client || !cricAuthConfig('GOOGLE_CLIENT_SECRET')) throw new RuntimeException('Google sign-in is not configured.');
        $redirect = cricAuthBase() . '/app/google-callback.php';
        $state = bin2hex(random_bytes(32));
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $linkId = ($_GET['link'] ?? '') === '1' ? (int)($_SESSION['user_id'] ?? 0) : 0;
        if (($_GET['link'] ?? '') === '1' && !$linkId) throw new InvalidArgumentException('Sign in first.');
        if ($linkId) cricAuthUser($pdo, $linkId);
        $_SESSION['google_oauth'] = ['state' => $state, 'verifier' => $verifier, 'time' => time(), 'link_id' => $linkId];
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $params = ['client_id' => $client, 'redirect_uri' => $redirect, 'response_type' => 'code',
            'scope' => 'openid email profile', 'state' => $state, 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256', 'prompt' => 'select_account'];
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params), true, 302);
        exit;
    }
    if ($authAction === 'google_callback') {
        $flow = $_SESSION['google_oauth'] ?? [];
        unset($_SESSION['google_oauth']);
        if (empty($flow['state']) || !hash_equals($flow['state'], (string)($_GET['state'] ?? ''))
            || time() - ($flow['time'] ?? 0) > 600 || empty($_GET['code'])) throw new InvalidArgumentException('Google sign-in expired or cancelled.');
        $tokens = cricAuthHttp('https://oauth2.googleapis.com/token', [
            'code' => (string)$_GET['code'], 'client_id' => cricAuthConfig('GOOGLE_CLIENT_ID'),
            'client_secret' => cricAuthConfig('GOOGLE_CLIENT_SECRET'), 'code_verifier' => $flow['verifier'],
            'redirect_uri' => cricAuthBase() . '/app/google-callback.php', 'grant_type' => 'authorization_code'
        ]);
        if (empty($tokens['access_token'])) throw new RuntimeException('Google token exchange failed.');
        $info = cricAuthHttp('https://openidconnect.googleapis.com/v1/userinfo', null,
            ['Authorization: Bearer ' . $tokens['access_token']]);
        if (empty($info['sub']) || empty($info['email_verified'])) throw new InvalidArgumentException('Google email is not verified.');
        $email = cricAuthEmail($info['email'] ?? '');
        $sub = (string)$info['sub'];
        $pdo->beginTransaction();
        $createdGoogleUser = false;
        $s = $pdo->prepare("SELECT user_id FROM auth_google WHERE google_sub = ? FOR UPDATE");
        $s->execute([$sub]);
        $id = (int)$s->fetchColumn();
        if ($id && !empty($flow['link_id']) && $id !== (int)$flow['link_id'])
            throw new InvalidArgumentException('Google account is already linked.');
        if (!$id) {
            $s = $pdo->prepare("SELECT user_id FROM auth_credentials WHERE email = ? FOR UPDATE");
            $s->execute([$email]);
            $id = (int)$s->fetchColumn();
            $linkId = (int)($flow['link_id'] ?? 0);
            if ($linkId) {
                if ((int)($_SESSION['user_id'] ?? 0) !== $linkId || ($id && $id !== $linkId))
                    throw new InvalidArgumentException('Google account cannot be linked.');
                $id = $linkId;
            }
            if (!$id) {
                $id = cricAuthCreateUser($pdo, mb_substr((string)($info['name'] ?? 'Player'), 0, 100), $email);
                $createdGoogleUser = true;
            }
            $s = $pdo->prepare("INSERT INTO auth_google (google_sub, user_id, email) VALUES (?, ?, ?)");
            $s->execute([$sub, $id, $email]);
        }
        cricAuthUser($pdo, $id);
        $pdo->commit();
        if ($createdGoogleUser) {
            $_SESSION['cric_new_onboarding'] = $id;
            $GLOBALS['cric_just_welcomed_user_id'] = $id;
            cricNotifyInbox($pdo, [$id], 'welcome', 'Welcome to CricketDep! Your account is ready.');
            $gName = mb_substr((string)($info['name'] ?? 'Player'), 0, 100);
            cricNotifyAdmins($pdo, 'player_added', $id, 'New player registered (Google)', "{$gName} ({$email}) joined via Google [#{$id}].", false);
        }
        $result = cricAuthBegin($pdo, $id);
        cricAuthRedirect(!empty($result['mfaRequired']) ? 'mfa' : 'google');
    }
    if ($authAction === 'consume') {
        $token = (string)($_GET['token'] ?? '');
        $purpose = (string)($_GET['purpose'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || !in_array($purpose, ['signup', 'link', 'reset'], true))
            throw new InvalidArgumentException('Invalid link.');
        // Display a confirmation form first so email link scanners cannot consume tokens.
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            header('Content-Type: text/html; charset=utf-8');
            header('Referrer-Policy: no-referrer');
            echo '<!doctype html><meta name="viewport" content="width=device-width"><title>Cricboard verification</title><form method="post"><h2>Confirm Cricboard ' . htmlspecialchars($purpose) . '</h2>';
            echo '<label>Password <input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>';
            echo '<button type="submit">Confirm</button></form>';
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new InvalidArgumentException('Invalid request.');
        $pdo->beginTransaction();
        $s = $pdo->prepare("SELECT * FROM auth_tokens WHERE token_hash = ? AND purpose = ? AND expires_at > NOW() FOR UPDATE");
        $s->execute([hash('sha256', $token), $purpose]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new InvalidArgumentException('Link expired or already used.');
        $payload = json_decode($row['payload'], true) ?: [];
        if ($purpose === 'reset') {
            $hash = cricAuthPassword($_POST['password'] ?? '');
            $s = $pdo->prepare("UPDATE auth_credentials SET password_hash = ? WHERE email = ?");
            $s->execute([$hash, $row['email']]);
            $s = $pdo->prepare("DELETE FROM auth_tokens WHERE email = ? AND purpose = 'reset'");
            $s->execute([$row['email']]);
        } else {
            if (!is_string($_POST['password'] ?? null) || strlen($_POST['password']) > 72
                || !password_verify($_POST['password'], $payload['password_hash'] ?? ''))
                throw new InvalidArgumentException('Password does not match the one entered during setup.');
            $s = $pdo->prepare("SELECT user_id FROM auth_credentials WHERE email = ?");
            $s->execute([$row['email']]);
            if ($s->fetchColumn()) throw new InvalidArgumentException('Email already registered.');
            if ($purpose === 'link') {
                $id = (int)($payload['user_id'] ?? 0);
            } else {
                $s = $pdo->prepare("INSERT INTO users (name, mobile, email, profile_image, country, state, city, role, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'user', 'active')");
                $s->execute([$payload['name'], $payload['mobile'], $row['email'], $payload['profile_image'] ?? null,
                    $payload['country'] ?? '', $payload['state'] ?? '', $payload['city'] ?? '']);
                $id = (int)$pdo->lastInsertId();
            }
            cricAuthUser($pdo, $id);
            $s = $pdo->prepare("INSERT INTO auth_credentials (user_id, email, password_hash) VALUES (?, ?, ?)");
            $s->execute([$id, $row['email'], $payload['password_hash']]);
        }
        $s = $pdo->prepare("DELETE FROM auth_tokens WHERE token_hash = ?");
        $s->execute([hash('sha256', $token)]);
        $pdo->commit();
        if ($purpose === 'signup' && !empty($id)) {
            cricNotifyInbox($pdo, [(int)$id], 'welcome', 'Welcome to CricketDep! Your account is ready.');
            $eName = trim((string)($payload['name'] ?? 'Player'));
            cricNotifyAdmins($pdo, 'player_added', (int)$id, 'New player registered (Email)', "{$eName} ({$row['email']}) verified signup [#{$id}].", false);
        }
        cricAuthRedirect('verified');
    }
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0)
        throw new InvalidArgumentException('JSON POST required.');
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    if ($authAction === 'firebase_session') {
        cricAuthRate($pdo, 'firebase_session', 30);
        echo json_encode(cricAuthFirebaseSession($pdo, $data));
    } elseif ($authAction === 'password_login') {
        $email = cricAuthEmail($data['email'] ?? '');
        cricAuthRate($pdo, 'password_login');
        $s = $pdo->prepare("SELECT user_id, password_hash FROM auth_credentials WHERE email = ?");
        $s->execute([$email]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        $password = $data['password'] ?? '';
        if (!$row || !is_string($password) || strlen($password) > 72 || !password_verify($password, $row['password_hash']))
            throw new InvalidArgumentException('Invalid email or password.');
        echo json_encode(cricAuthBegin($pdo, $row['user_id']));
    } elseif ($authAction === 'mfa_send' || $authAction === 'mfa_verify') {
        cricAuthRate($pdo, $authAction, 10);
        $user = cricAuthPendingAdmin($pdo);
        $mobile = (string)$user['mobile'];
        if ($authAction === 'mfa_send') {
            if (cricAuthDemoOtpEnabled()) {
                $_SESSION['pending_admin_mfa']['demo'] = true;
                $_SESSION['pending_admin_mfa']['sent'] = true;
                echo json_encode(['status' => 'success', 'message' => 'Local demo security code is 1234.']);
            } else {
                cricAuthTwilio($mobile);
                $_SESSION['pending_admin_mfa']['demo'] = false;
                $_SESSION['pending_admin_mfa']['sent'] = true;
                echo json_encode(['status' => 'success', 'message' => 'Code sent.']);
            }
        } else {
            if (empty($_SESSION['pending_admin_mfa']['sent'])) throw new InvalidArgumentException('Send a code first.');
            $otp = trim((string)($data['otp'] ?? ''));
            if (!empty($_SESSION['pending_admin_mfa']['demo']) && cricAuthDemoOtpEnabled()) {
                if ($otp !== '1234') throw new InvalidArgumentException('Invalid or expired demo security code. Request a new code and use 1234.');
            } else {
                cricAuthTwilio($mobile, $otp);
            }
            echo json_encode(['status' => 'success', 'user' => cricAuthSignIn($pdo, $user['id'], true)]);
        }
    } elseif ($authAction === 'admin_demo_send_otp' || $authAction === 'admin_demo_verify_otp') {
        if (!cricAuthLocalAdminDemoEnabled())
            throw new InvalidArgumentException('Demo admin sign-in is available only on localhost.');
        cricAuthRate($pdo, $authAction, 6);
        $mobile = preg_replace('/\\D/', '', (string)($data['mobile'] ?? ''));
        if (!in_array($mobile, ['8888888888', '7777777777'], true))
            throw new InvalidArgumentException('Use demo admin mobile 8888888888 or 7777777777.');
        if ($authAction === 'admin_demo_send_otp') {
            $_SESSION['pending_demo_admin_mobile'] = ['mobile' => $mobile, 'time' => time()];
            echo json_encode(['status' => 'success', 'message' => 'Local demo security code is 1234.']);
        } else {
            $pending = $_SESSION['pending_demo_admin_mobile'] ?? [];
            $otp = trim((string)($data['otp'] ?? ''));
            if (empty($pending['mobile']) || !hash_equals((string)$pending['mobile'], $mobile)
                || time() - (int)($pending['time'] ?? 0) > 600 || $otp !== '1234') {
                throw new InvalidArgumentException('Invalid or expired demo OTP. Request a new code and use 1234.');
            }
            $s = $pdo->prepare("SELECT id FROM users WHERE mobile = ? AND LOWER(role) IN ('admin', 'super_admin') AND status = 'active' LIMIT 1");
            $s->execute([$mobile]);
            $id = (int)$s->fetchColumn();
            if (!$id) throw new InvalidArgumentException('This demo mobile is not linked to an active admin account.');
            unset($_SESSION['pending_demo_admin_mobile']);
            echo json_encode(['status' => 'success', 'user' => cricAuthSignIn($pdo, $id, true)]);
        }
    } elseif ($authAction === 'password_signup' || $authAction === 'link_password') {
        cricAuthRate($pdo, $authAction, 6);
        $email = cricAuthEmail($data['email'] ?? '');
        $hash = cricAuthPassword($data['password'] ?? '');
        $s = $pdo->prepare("SELECT user_id FROM auth_credentials WHERE email = ?");
        $s->execute([$email]);
        if ($s->fetchColumn()) throw new InvalidArgumentException('Email already registered.');
        $s = $pdo->prepare("SELECT user_id FROM auth_google WHERE email = ?");
        $googleId = (int)$s->fetchColumn();
        if ($authAction === 'link_password') {
            $id = (int)($_SESSION['user_id'] ?? 0);
            if ($googleId && $googleId !== $id) throw new InvalidArgumentException('Email already registered.');
            if (!$id) throw new InvalidArgumentException('Sign in first.');
            cricAuthUser($pdo, $id);
            $payload = ['user_id' => $id, 'password_hash' => $hash];
            $purpose = 'link';
        } else {
            if ($googleId) throw new InvalidArgumentException('Email already registered. Sign in with Google.');
            $name = trim((string)($data['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) throw new InvalidArgumentException('Enter your name.');
            $proof = $_SESSION['verified_mobile'] ?? [];
            if (empty($proof['mobile']) || time() - ($proof['time'] ?? 0) > 600)
                throw new InvalidArgumentException('Verify your mobile first.');
            $s = $pdo->prepare("SELECT id FROM users WHERE mobile = ?");
            $s->execute([$proof['mobile']]);
            if ($s->fetchColumn()) throw new InvalidArgumentException('Mobile already registered. Sign in with mobile OTP.');
            $photo = $data['profile_image'] ?? '';
            if (!is_string($photo) || strlen($photo) > 3000000) throw new InvalidArgumentException('Invalid profile photo.');
            if ($photo !== '') {
                if (!preg_match('~^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$~', $photo, $m))
                    throw new InvalidArgumentException('Invalid profile photo.');
                $bytes = base64_decode($m[1], true);
                $size = $bytes === false ? false : @getimagesizefromstring($bytes);
                if (!$size || ($size['mime'] ?? '') !== 'image/jpeg' || $size[0] > 1024 || $size[1] > 1024)
                    throw new InvalidArgumentException('Invalid profile photo.');
            }
            $location = [];
            foreach (['country', 'state', 'city'] as $key) {
                $value = $data[$key] ?? '';
                if (!is_string($value) || mb_strlen($value) > 100 || preg_match('/[<>\x00-\x1F]/', $value))
                    throw new InvalidArgumentException('Invalid location.');
                $location[$key] = trim($value);
            }
            $payload = ['name' => $name, 'password_hash' => $hash, 'mobile' => $proof['mobile'],
                'profile_image' => $photo] + $location;
            $purpose = 'signup';
        }
        $token = cricAuthToken($pdo, $purpose, $email, $payload);
        cricAuthMail($email, $purpose, $token);
        echo json_encode(['status' => 'success', 'message' => 'Check your email for the verification link.']);
    } elseif ($authAction === 'forgot_password') {
        cricAuthRate($pdo, 'forgot_password', 6);
        $email = cricAuthEmail($data['email'] ?? '');
        $s = $pdo->prepare("SELECT user_id FROM auth_credentials WHERE email = ?");
        $s->execute([$email]);
        if ($s->fetchColumn()) {
            $token = cricAuthToken($pdo, 'reset', $email, []);
            try { cricAuthMail($email, 'reset', $token); } catch (Throwable $e) { error_log('Cricboard password reset email failed.'); }
        }
        echo json_encode(['status' => 'success', 'message' => 'If the account exists, a reset link will be sent.']);
    } elseif ($authAction === 'send_otp') {
        cricAuthRate($pdo, 'send_otp', 6);
        $mobile = preg_replace('/\\D/', '', (string)($data['mobile'] ?? ''));
        if (!preg_match('/^[6-9][0-9]{9}$/', $mobile)) throw new InvalidArgumentException('Enter a valid 10-digit Indian mobile number.');
        $channel = strtolower(trim((string)($data['channel'] ?? 'sms')));
        if (!in_array($channel, ['sms', 'whatsapp'], true)) throw new InvalidArgumentException('Choose SMS or WhatsApp for the OTP.');
        if (cricAuthDemoOtpEnabled()) {
            $_SESSION['demo_mobile_otp'] = ['mobile' => $mobile, 'channel' => $channel, 'time' => time()];
            echo json_encode(['status' => 'success', 'demo' => true, 'message' => 'Demo OTP is 123456.']);
        } elseif ($channel === 'whatsapp') {
            cricAuthRate($pdo, 'send_whatsapp_otp_' . $mobile, 3);
            $otp = (string)random_int(100000, 999999);
            cricAuthSendWhatsAppOtp($mobile, $otp);
            unset($_SESSION['demo_mobile_otp']);
            $_SESSION['whatsapp_mobile_otp'] = [
                'mobile' => $mobile, 'hash' => password_hash($otp, PASSWORD_DEFAULT),
                'time' => time(), 'attempts' => 0
            ];
            echo json_encode(['status' => 'success', 'channel' => 'whatsapp', 'message' => 'OTP sent to your WhatsApp.']);
        } else {
            cricAuthTwilio($mobile);
            echo json_encode(['status' => 'success', 'message' => 'OTP sent.']);
        }
    } elseif ($authAction === 'verify_phone') {
        cricAuthRate($pdo, 'verify_phone', 20);
        $mobile = trim((string)($data['mobile'] ?? ''));
        cricAuthTwilio($mobile, trim((string)($data['otp'] ?? '')));
        $_SESSION['verified_mobile'] = ['mobile' => $mobile, 'time' => time()];
        echo json_encode(['status' => 'success', 'message' => 'Mobile verified.']);
    } elseif ($authAction === 'verify_otp' || $authAction === 'verify_otp_and_link') {
        cricAuthRate($pdo, 'verify_otp', 20);
        $mobile = preg_replace('/\\D/', '', (string)($data['mobile'] ?? ''));
        $otp = trim((string)($data['otp'] ?? ''));
        $channel = strtolower(trim((string)($data['channel'] ?? 'sms')));
        if (!in_array($channel, ['sms', 'whatsapp'], true)) throw new InvalidArgumentException('Choose SMS or WhatsApp for the OTP.');
        if ($authAction === 'verify_otp' && cricAuthDemoOtpEnabled()) {
            $pending = $_SESSION['demo_mobile_otp'] ?? [];
            if (!preg_match('/^[6-9][0-9]{9}$/', $mobile) || $otp !== '123456'
                || empty($pending['mobile']) || !hash_equals((string)$pending['mobile'], $mobile)
                || (($pending['channel'] ?? 'sms') !== $channel)
                || time() - (int)($pending['time'] ?? 0) > 600) {
                throw new InvalidArgumentException('Invalid or expired demo OTP. Request a new code and use 123456.');
            }
            unset($_SESSION['demo_mobile_otp']);
        } elseif ($channel === 'whatsapp' && $authAction === 'verify_otp') {
            cricAuthRate($pdo, 'verify_whatsapp_otp_' . $mobile, 10);
            $pending = $_SESSION['whatsapp_mobile_otp'] ?? [];
            $validRequest = preg_match('/^[6-9][0-9]{9}$/', $mobile)
                && preg_match('/^[0-9]{6}$/', $otp)
                && !empty($pending['mobile']) && hash_equals((string)$pending['mobile'], $mobile)
                && !empty($pending['hash'])
                && time() - (int)($pending['time'] ?? 0) <= cricAuthWhatsAppOtpTtl()
                && (int)($pending['attempts'] ?? 0) < 5;
            if (!$validRequest || !password_verify($otp, (string)($pending['hash'] ?? ''))) {
                if (!empty($pending['mobile']) && hash_equals((string)$pending['mobile'], $mobile)) {
                    $pending['attempts'] = (int)($pending['attempts'] ?? 0) + 1;
                    if ($pending['attempts'] >= 5) unset($_SESSION['whatsapp_mobile_otp']);
                    else $_SESSION['whatsapp_mobile_otp'] = $pending;
                }
                throw new InvalidArgumentException('Invalid or expired WhatsApp OTP. Request a new code.');
            }
            unset($_SESSION['whatsapp_mobile_otp']);
        } else {
            cricAuthTwilio($mobile, $otp);
        }
        if ($authAction === 'verify_otp_and_link') {
            if (empty($_SESSION['user_id'])) throw new InvalidArgumentException('Sign in first.');
            $id = (int)($_SESSION['user_id'] ?? 0);
            $s = $pdo->prepare("SELECT id FROM users WHERE mobile = ? AND id = ?");
            $s->execute([$mobile, $id]);
            if (!$s->fetchColumn()) throw new InvalidArgumentException('This mobile is not linked to your account.');
            echo json_encode(['status' => 'success', 'player_id' => $id]);
        } else {
            $tenM = strlen($mobile) === 12 && strpos($mobile, '91') === 0 ? substr($mobile, 2) : $mobile;
            $s = $pdo->prepare("SELECT id FROM users WHERE REPLACE(REPLACE(REPLACE(mobile, '+', ''), ' ', ''), '-', '') IN (?, ?) ORDER BY id ASC LIMIT 1");
            $s->execute([$tenM, '91' . $tenM]);
            $id = (int)$s->fetchColumn();
            if ($id) {
                $pdo->prepare("UPDATE users SET role = 'user' WHERE id = ? AND role = 'guest'")->execute([$id]);
                $user = cricAuthUser($pdo, $id);
                if (cricAuthIsAdmin($user)) throw new InvalidArgumentException('Admins must sign in with email or Google and a second code.');
                echo json_encode(['status' => 'success', 'isNewUser' => false] + cricAuthBegin($pdo, $id));
            }
            else {
                $_SESSION['verified_mobile'] = ['mobile' => $mobile, 'time' => time()];
                echo json_encode(['status' => 'success', 'isNewUser' => true]);
            }
        }
    } elseif ($authAction === 'register') {
        $proof = $_SESSION['verified_mobile'] ?? [];
        $mobile = trim((string)($data['mobile'] ?? ''));
        if (empty($proof['mobile']) || !hash_equals($proof['mobile'], $mobile) || time() - ($proof['time'] ?? 0) > 600)
            throw new InvalidArgumentException('Verify your mobile first.');
        $name = trim((string)($data['name'] ?? ''));
        if (!$name || mb_strlen($name) > 100) throw new InvalidArgumentException('Enter your name.');
        $extra = cricAuthOnboardingFields($data, true);
        $cols = ['name', 'mobile', 'role', 'status'];
        $vals = [$name, $mobile, 'user', 'active'];
        foreach ($extra as $col => $val) {
            $cols[] = $col;
            $vals[] = $val;
        }
        $colSql = implode(', ', array_map(fn($c) => '`' . $c . '`', $cols));
        $phSql = implode(', ', array_fill(0, count($cols), '?'));
        $s = $pdo->prepare("INSERT INTO users ({$colSql}) VALUES ({$phSql})");
        $s->execute($vals);
        $id = (int)$pdo->lastInsertId();
        $GLOBALS['cric_just_welcomed_user_id'] = $id;
        cricNotifyInbox($pdo, [$id], 'welcome', 'Welcome to CricketDep! Your account is ready.');
        $cityNote = !empty($extra['city']) ? ", {$extra['city']}" : '';
        cricNotifyAdmins($pdo, 'player_added', $id, 'New player registered', "{$name} ({$mobile}{$cityNote}) registered [#{$id}].", false);
        echo json_encode(['status' => 'success', 'user' => cricAuthSignIn($pdo, $id)]);
    } else throw new InvalidArgumentException('Unknown authentication action.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (in_array($authAction, ['google_start', 'google_callback'], true)) {
        error_log('Cricboard Google authentication failed.');
        try { cricAuthRedirect('google_error'); } catch (Throwable $ignored) { http_response_code(503); echo 'Google sign-in is not configured.'; exit; }
    }
    if ($authAction === 'consume') {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e instanceof InvalidArgumentException ? $e->getMessage() : 'Verification could not be completed.';
    } else {
        header('Content-Type: application/json');
        if (!($e instanceof InvalidArgumentException)) error_log('Cricboard authentication failed: ' . get_class($e));
        echo json_encode(['status' => 'error', 'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Authentication service unavailable. Check server configuration.']);
    }
}
