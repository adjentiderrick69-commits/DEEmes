<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\SecurityService;

start_secure_session();
send_security_headers();

$token = $_POST['csrf_token'] ?? $_GET['csrf'] ?? '';
if (is_string($token) && SecurityService::verifyCsrf($token)) {
    unset($_SESSION['admin_id'], $_SESSION['admin_role']);
    session_regenerate_id(true);
}

header('Location: ' . app_url('admin/login.php'));
exit;
