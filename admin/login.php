<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;
use App\Middleware\RateLimitMiddleware;
use App\Models\Admin;
use App\Services\SecurityService;

start_secure_session();
send_security_headers();

if (!empty($_SESSION['admin_id'])) {
    header('Location: ' . app_url('admin/index.php'));
    exit;
}

$error = null;
$usernameVal = '';

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    RateLimitMiddleware::enforce('admin_login', 10, 300);

    $csrf = (string) ($_POST['csrf_token'] ?? '');
    $usernameVal = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!SecurityService::verifyCsrf($csrf)) {
        $error = 'Invalid security token. Please reload and try again.';
    } elseif ($usernameVal === '' || $password === '') {
        $error = 'Username/email and password are required.';
    } else {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'SELECT id, username, email, full_name, password_hash, role, is_active
                 FROM admin_users
                 WHERE username = :u1 OR email = :u2
                 LIMIT 1'
            );
            $stmt->execute(['u1' => $usernameVal, 'u2' => $usernameVal]);
            $admin = $stmt->fetch();

            if (!$admin || (int) $admin['is_active'] !== 1 || !SecurityService::verifyPassword($password, (string) $admin['password_hash'])) {
                $error = 'Invalid administrator credentials.';
            } else {
                session_regenerate_id(true);
                $_SESSION['admin_id'] = (int) $admin['id'];
                $_SESSION['admin_role'] = (string) $admin['role'];
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                $pdo->prepare('UPDATE admin_users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id')
                    ->execute(['ip' => get_client_ip(), 'id' => $admin['id']]);

                Admin::logAction($pdo, (int) $admin['id'], 'admin_login', 'admin', (string) $admin['id'], 'Administrator logged in');

                header('Location: ' . app_url('admin/index.php'));
                exit;
            }
        } catch (\Throwable $e) {
            $error = 'Authentication service unavailable. Ensure database setup is complete.';
        }
    }
}

$csrfToken = SecurityService::csrfToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Login — DEE MESSAGING</title>
  <link rel="icon" type="image/svg+xml" href="<?= e(app_url('public/assets/favicon.svg')) ?>">
  <link rel="stylesheet" href="<?= e(app_url('public/css/liquid-glass.css')) ?>">
</head>
<body>
  <div class="liquid-ambient"></div>
  <main style="position:relative;z-index:1;min-height:100dvh;display:flex;align-items:center;justify-content:center;padding:24px;">
    <section class="glass-strong" style="width:100%;max-width:420px;border-radius:var(--radius-xl);padding:32px;">
      <div style="text-align:center;margin-bottom:22px;">
        <img src="<?= e(app_url('public/assets/logo.svg')) ?>" alt="DEE MESSAGING" style="width:62px;height:62px;margin-bottom:10px;">
        <h1 style="margin:0;font-size:1.45rem;font-weight:800;">DEE Admin Console</h1>
        <p style="margin:6px 0 0;font-size:0.86rem;color:var(--text-secondary);">Role-protected platform administration</p>
      </div>

      <?php if ($error): ?>
        <div style="padding:11px 14px;border-radius:12px;margin-bottom:16px;background:rgba(255,69,58,0.16);border:1px solid rgba(255,69,58,0.45);font-size:0.86rem;">
          <?= e($error) ?>
        </div>
      <?php endif; ?>

      <form method="POST" style="display:flex;flex-direction:column;gap:14px;">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:5px;">Admin Username or Email</label>
          <input type="text" name="username" class="glass-input" value="<?= e($usernameVal) ?>" required autofocus>
        </div>
        <div>
          <label style="display:block;font-size:0.8rem;font-weight:600;margin-bottom:5px;">Password</label>
          <input type="password" name="password" class="glass-input" required>
        </div>
        <button type="submit" class="btn btn-primary" style="width:100%;padding:12px;">Sign In to Dashboard</button>
      </form>

      <div style="margin-top:20px;padding-top:14px;border-top:1px solid var(--divider);display:flex;justify-content:space-between;font-size:0.8rem;color:var(--text-muted);">
        <a href="<?= e(app_url('public/login.php')) ?>" style="color:var(--accent-cyan);text-decoration:none;">← Back to Messaging</a>
        <span>Run <code>install/setup.php</code> for first admin</span>
      </div>
    </section>
  </main>
  <script>
    document.documentElement.setAttribute('data-theme', localStorage.getItem('dee_theme') || 'dark');
  </script>
</body>
</html>
