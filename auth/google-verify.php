<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\AuthController;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimitMiddleware;

start_secure_session();
send_security_headers();

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

CsrfMiddleware::requireValidToken();
RateLimitMiddleware::enforce('google_gis_verify', 20, 300);
AuthController::handleGisVerify();
