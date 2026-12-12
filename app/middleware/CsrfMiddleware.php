<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Services\SecurityService;

final class CsrfMiddleware
{
    public static function requireValidToken(): void
    {
        start_secure_session();
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }

        $token = $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? $_POST['csrf_token']
            ?? null;

        if (!SecurityService::verifyCsrf(is_string($token) ? $token : null)) {
            json_response(['ok' => false, 'error' => 'Invalid or missing CSRF token. Refresh the page and retry.'], 403);
        }
    }
}
