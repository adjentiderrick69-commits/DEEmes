<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\AuthController;
use App\Middleware\CsrfMiddleware;

start_secure_session();
send_security_headers();

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    CsrfMiddleware::requireValidToken();
    AuthController::logoutCurrentSession();
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        json_response(['ok' => true, 'redirect' => app_url('public/login.php')]);
    }
    header('Location: ' . app_url('public/login.php'));
    exit;
}

// Allow safe GET logout only if csrf token matches query param
$token = (string) ($_GET['csrf'] ?? '');
if ($token !== '' && \App\Services\SecurityService::verifyCsrf($token)) {
    AuthController::logoutCurrentSession();
}

header('Location: ' . app_url('public/login.php'));
exit;
