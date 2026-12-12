<?php
require_once __DIR__.'/core/Auth.php';
require_once __DIR__.'/core/AttendanceLive.php';

bo_require_login();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

$actor = (int) bo_user()['id'];
$csrf = $_SESSION['al_csrf'] ?? '';
if ($csrf === '' || !hash_equals($csrf, (string) ($_POST['csrf'] ?? '')) ||
    !bo_exec("SELECT id FROM bo_users WHERE id=? AND is_active=1 AND LOWER(TRIM(role_key))='owner'", [$actor])->fetchColumn()) {
    http_response_code(403);
    exit('Akses ditolak.');
}

al_schema();
$token = bin2hex(random_bytes(32));
bo_exec("INSERT INTO bo_live_accounts (employee_key,password_hash,token_hash,expires_at)
    VALUES (?, '', ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))
    ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at),challenge_hash=NULL",
    ['owner-test:'.$actor, hash('sha256', $token)]);
header('Location: https://absen.adena.co.id/?mode=owner-test#'.$token, true, 303);
exit;
