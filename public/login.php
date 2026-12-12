<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Middleware\AuthMiddleware;
use App\Services\GoogleAuthService;
use App\Services\SecurityService;

start_secure_session();
send_security_headers();

if (AuthMiddleware::currentUserOrNull() !== null) {
    header('Location: ' . app_url('index.php'));
    exit;
}

$authError = $_SESSION['auth_error'] ?? null;
unset($_SESSION['auth_error']);

$googleClientId = trim((string) app_config('google.client_id', ''));
$isOAuthReady = GoogleAuthService::isConfigured();
$csrfToken = SecurityService::csrfToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>Sign In — DEE MESSAGING</title>
  <link rel="icon" type="image/svg+xml" href="<?= e(app_url('public/assets/favicon.svg')) ?>">
  <link rel="stylesheet" href="<?= e(app_url('public/css/liquid-glass.css')) ?>">
  <?php if ($googleClientId !== ''): ?>
  <script src="https://accounts.google.com/gsi/client" async defer></script>
  <?php endif; ?>
  <style>
    .login-stage {
      position: relative;
      z-index: 1;
      min-height: 100dvh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 24px;
    }
    .login-card {
      width: 100%;
      max-width: 440px;
      border-radius: var(--radius-xl);
      padding: 36px 32px;
      text-align: center;
      position: relative;
    }
    .login-logo {
      width: 78px;
      height: 78px;
      margin: 0 auto 16px;
      display: block;
      filter: drop-shadow(0 14px 28px rgba(10, 132, 255, 0.36));
    }
    .login-title {
      margin: 0 0 6px;
      font-size: 1.75rem;
      font-weight: 800;
      letter-spacing: -0.03em;
    }
    .login-sub {
      margin: 0 0 26px;
      font-size: 0.94rem;
      color: var(--text-secondary);
      line-height: 1.5;
    }
    .google-oauth-btn {
      width: 100%;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 12px;
      padding: 14px 20px;
      border-radius: var(--radius-pill);
      background: #FFFFFF;
      color: #0F172A;
      font-weight: 700;
      font-size: 0.98rem;
      border: 1px solid rgba(15, 23, 42, 0.1);
      box-shadow: 0 10px 28px rgba(0, 0, 0, 0.22);
      text-decoration: none;
      cursor: pointer;
      transition: transform 0.2s var(--ease-spring), box-shadow 0.2s;
    }
    .google-oauth-btn:hover {
      transform: translateY(-2px);
      box-shadow: 0 14px 34px rgba(10, 132, 255, 0.32);
    }
    .feature-pills {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 8px;
      margin-top: 24px;
    }
    .feature-pill {
      font-size: 0.75rem;
      font-weight: 600;
      color: var(--text-secondary);
      padding: 5px 11px;
      border-radius: var(--radius-pill);
      background: var(--glass-bg-elevated);
      border: 1px solid var(--glass-border);
    }
    .alert-box {
      text-align: left;
      padding: 12px 14px;
      border-radius: var(--radius-sm);
      font-size: 0.85rem;
      margin-bottom: 18px;
      line-height: 1.45;
    }
    .alert-error {
      background: rgba(255, 69, 58, 0.16);
      border: 1px solid rgba(255, 69, 58, 0.42);
      color: #FCA5A5;
    }
    [data-theme="light"] .alert-error { color: #991B1B; }
    .alert-warn {
      background: rgba(255, 159, 10, 0.15);
      border: 1px solid rgba(255, 159, 10, 0.4);
      color: var(--text-primary);
    }
    .gis-wrap {
      margin-top: 14px;
      display: flex;
      justify-content: center;
    }
    .login-footer {
      margin-top: 24px;
      padding-top: 16px;
      border-top: 1px solid var(--divider);
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 0.8rem;
      color: var(--text-muted);
    }
    .login-footer a {
      color: var(--accent-cyan);
      text-decoration: none;
      font-weight: 600;
    }
  </style>
</head>
<body>
  <div class="liquid-ambient"></div>

  <main class="login-stage">
    <section class="login-card glass-strong">
      <button type="button" id="themeBtn" class="icon-btn" style="position:absolute;top:18px;right:18px;" title="Toggle Light/Dark Mode">◐</button>

      <img class="login-logo" src="<?= e(app_url('public/assets/logo.svg')) ?>" alt="DEE MESSAGING Logo">
      <h1 class="login-title">DEE MESSAGING</h1>
      <p class="login-sub">Private real-time messaging, WebRTC voice &amp; video calls, locked chats, and automatic 3-day message disappearance.</p>

      <?php if ($authError): ?>
        <div class="alert-box alert-error"><?= e($authError) ?></div>
      <?php endif; ?>

      <div id="gisErrorBox" class="alert-box alert-error hidden"></div>

      <?php if (!$isOAuthReady): ?>
        <div class="alert-box alert-warn">
          <strong>Google OAuth 2.0 setup required:</strong><br>
          Add your real <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> (see <code>README.md</code>) to enable Google sign-in.
        </div>
      <?php endif; ?>

      <a class="google-oauth-btn" href="<?= e(app_url('auth/google-login.php')) ?>">
        <svg width="20" height="20" viewBox="0 0 48 48" aria-hidden="true">
          <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
          <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
          <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
          <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
        </svg>
        <span>Continue with Google</span>
      </a>

      <?php if ($googleClientId !== ''): ?>
        <div class="gis-wrap">
          <div id="g_id_onload"
               data-client_id="<?= e($googleClientId) ?>"
               data-context="signin"
               data-ux_mode="popup"
               data-callback="handleDeeGoogleCredential"
               data-auto_prompt="false"></div>
          <div class="g_id_signin"
               data-type="standard"
               data-shape="pill"
               data-theme="outline"
               data-text="continue_with"
               data-size="large"
               data-logo_alignment="left"></div>
        </div>
      <?php endif; ?>

      <div class="feature-pills">
        <span class="feature-pill">5-Char Unique IDs</span>
        <span class="feature-pill">72h Auto-Delete</span>
        <span class="feature-pill">WebRTC HD Calls</span>
        <span class="feature-pill">Locked Chats</span>
      </div>

      <p style="margin:18px 0 0;font-size:0.74rem;color:var(--text-muted);line-height:1.45;">
        <strong>Privacy &amp; Security Notice:</strong> When you sign in, DEE MESSAGING records basic device details and approximate IP-based country/network information for account security, session protection, and device monitoring. Precise GPS or browser location permissions are never requested.
      </p>

      <div class="login-footer">
        <span>Secured by Google OAuth 2.0</span>
        <a href="<?= e(app_url('admin/login.php')) ?>">Admin Portal →</a>
      </div>
    </section>
  </main>

  <script>
    const savedTheme = localStorage.getItem('dee_theme') || 'dark';
    document.documentElement.setAttribute('data-theme', savedTheme);
    document.getElementById('themeBtn')?.addEventListener('click', () => {
      const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      localStorage.setItem('dee_theme', next);
    });

    window.handleDeeGoogleCredential = async function (response) {
      const errBox = document.getElementById('gisErrorBox');
      errBox.classList.add('hidden');
      try {
        const res = await fetch(<?= json_encode(app_url('auth/google-verify.php')) ?>, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': <?= json_encode($csrfToken) ?>,
            'Accept': 'application/json'
          },
          credentials: 'same-origin',
          body: JSON.stringify({ credential: response.credential })
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          throw new Error(data.error || 'Google verification failed.');
        }
        window.location.href = data.redirect || <?= json_encode(app_url('index.php')) ?>;
      } catch (err) {
        errBox.textContent = err.message || 'Unable to sign in with Google.';
        errBox.classList.remove('hidden');
      }
    };
  </script>
</body>
</html>
