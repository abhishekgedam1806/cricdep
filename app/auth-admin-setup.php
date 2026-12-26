<?php
// Run only from a trusted operator terminal after independently verifying the admin's email and mobile.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 3 || !ctype_digit($argv[1]) || !filter_var($argv[2], FILTER_VALIDATE_EMAIL) || strlen($argv[2]) > 100) {
    fwrite(STDERR, "Usage: php auth-admin-setup.php USER_ID VERIFIED_EMAIL < password-input\n");
    exit(1);
}
$password = rtrim((string)fgets(STDIN), "\r\n");
if (strlen($password) < 12 || strlen($password) > 72) {
    fwrite(STDERR, "Password must be 12–72 bytes.\n"); exit(1);
}
require_once __DIR__ . '/db.php';
try {
    $id = (int)$argv[1];
    $email = strtolower(trim($argv[2]));
    $s = $pdo->prepare("SELECT id, role, mobile, status FROM users WHERE id = ?");
    $s->execute([$id]);
    $user = $s->fetch(PDO::FETCH_ASSOC);
    if (!$user || !in_array(strtolower($user['role']), ['admin', 'super_admin'], true)
        || $user['status'] !== 'active' || !preg_match('/^[0-9]{10}$/', (string)$user['mobile']))
        throw new RuntimeException('Admin must be active and have an independently verified Indian mobile number.');
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_credentials (
        user_id INT PRIMARY KEY, email VARCHAR(254) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $s = $pdo->prepare("INSERT INTO auth_credentials (user_id, email, password_hash) VALUES (?, ?, ?)");
    $s->execute([$id, $email, password_hash($password, PASSWORD_DEFAULT)]);
    unset($password);
    fwrite(STDOUT, "Admin password sign-in enrolled. SMS verification is required at sign-in.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Enrollment failed. Check the admin ID, mobile and existing credentials.\n");
    exit(1);
}
