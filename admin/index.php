<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Middleware\AdminAuthMiddleware;
use App\Services\SecurityService;

start_secure_session();
send_security_headers();

$admin = AdminAuthMiddleware::requireAdmin(false);
$csrfToken = SecurityService::csrfToken();

$boot = [
    'admin' => $admin,
    'csrfToken' => $csrfToken,
    'apiUrl' => app_url('api/index.php'),
    'loginUrl' => app_url('admin/login.php'),
    'logoutUrl' => app_url('admin/logout.php?csrf=' . rawurlencode($csrfToken)),
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Administrator Dashboard — DEE MESSAGING</title>
  <link rel="icon" type="image/svg+xml" href="<?= e(app_url('public/assets/favicon.svg')) ?>">
  <link rel="stylesheet" href="<?= e(app_url('public/css/liquid-glass.css')) ?>">
  <link rel="stylesheet" href="<?= e(app_url('public/css/admin.css')) ?>">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
</head>
<body>
  <div class="liquid-ambient"></div>
  <div id="toastContainer" class="toast-container"></div>

  <div class="admin-shell">
    <aside class="admin-nav glass-panel">
      <div style="display:flex;align-items:center;gap:10px;padding:4px 8px 16px;border-bottom:1px solid var(--divider);margin-bottom:6px;">
        <img src="<?= e(app_url('public/assets/logo.svg')) ?>" alt="DEE" style="width:36px;height:36px;">
        <div>
          <div style="font-weight:800;font-size:0.96rem;">DEE Admin</div>
          <div style="font-size:0.74rem;color:var(--text-muted);"><?= e($admin['username']) ?> · <?= e($admin['role']) ?></div>
        </div>
      </div>

      <button type="button" class="admin-nav-btn active" data-tab="overview">📊 Overview &amp; Stats</button>
      <button type="button" class="admin-nav-btn" data-tab="users">👥 User Management</button>
      <button type="button" class="admin-nav-btn" data-tab="devices">💻 Devices &amp; Sessions</button>
      <button type="button" class="admin-nav-btn" data-tab="locations">🌍 Device Locations</button>
      <button type="button" class="admin-nav-btn" data-tab="badges">✅ Verification Badges</button>
      <button type="button" class="admin-nav-btn" data-tab="reports">🚩 Reports &amp; Moderation</button>
      <button type="button" class="admin-nav-btn" data-tab="settings">⏱ Retention &amp; Audit Log</button>

      <div style="margin-top:auto;padding-top:14px;border-top:1px solid var(--divider);display:flex;flex-direction:column;gap:8px;">
        <button type="button" id="btnAdminTheme" class="btn btn-glass" style="width:100%;">◐ Toggle Theme</button>
        <a href="<?= e($boot['logoutUrl']) ?>" class="btn btn-danger" style="width:100%;">Sign Out</a>
      </div>
    </aside>

    <main class="admin-main">
      <header class="admin-topbar glass-panel">
        <div>
          <h1 id="adminPageTitle" style="margin:0;font-size:1.3rem;font-weight:800;">Platform Overview</h1>
          <div style="font-size:0.82rem;color:var(--text-muted);">Live DEE MESSAGING telemetry, moderation, device security &amp; badge management</div>
        </div>
        <div style="display:flex;gap:8px;">
          <button type="button" id="btnRefreshAdmin" class="btn btn-glass">↻ Refresh Data</button>
          <a href="<?= e(app_url('index.php')) ?>" class="btn btn-primary" target="_blank">Open Chat App</a>
        </div>
      </header>

      <!-- TAB: OVERVIEW -->
      <section id="tab-overview" class="admin-tab-pane">
        <div id="statsGrid" class="stats-grid"></div>
      </section>

      <!-- TAB: USERS -->
      <section id="tab-users" class="admin-tab-pane hidden">
        <div class="admin-card glass-panel">
          <div class="admin-toolbar">
            <div style="display:flex;gap:8px;flex-wrap:wrap;flex:1;">
              <input type="text" id="adminUserSearch" class="glass-input" style="max-width:300px;" placeholder="Search by name, email, or exact 5-char ID...">
              <select id="adminUserFilter" class="glass-select" style="max-width:190px;">
                <option value="all">All Users</option>
                <option value="online">Online Now</option>
                <option value="active">Active (7d)</option>
                <option value="inactive">Inactive</option>
                <option value="suspended">Suspended / Banned</option>
                <option value="reported">Reported Accounts</option>
              </select>
              <button type="button" id="btnSearchUsers" class="btn btn-primary">Search</button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="glass-table">
              <thead>
                <tr>
                  <th>User</th>
                  <th>5-Char ID</th>
                  <th>Status</th>
                  <th>Badges</th>
                  <th>Reports / Sessions</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody id="adminUsersBody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB: DEVICES & SESSIONS -->
      <section id="tab-devices" class="admin-tab-pane hidden">
        <div class="admin-card glass-panel" style="margin-bottom:16px;">
          <div class="admin-toolbar">
            <h2 style="margin:0;font-size:1.05rem;">Active Login Sessions</h2>
            <div style="display:flex;gap:8px;">
              <input type="text" id="adminDeviceSearch" class="glass-input" style="max-width:260px;" placeholder="Filter by user, ID, IP, device...">
              <button type="button" id="btnSearchDevices" class="btn btn-primary">Filter</button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="glass-table">
              <thead>
                <tr>
                  <th>User</th>
                  <th>Device &amp; Type</th>
                  <th>Browser / OS</th>
                  <th>IP &amp; Approx. Location</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody id="adminSessionsBody"></tbody>
            </table>
          </div>
        </div>

        <div class="admin-card glass-panel">
          <h2 style="margin:0 0 14px;font-size:1.05rem;">Registered Devices &amp; Hardware Bans</h2>
          <div class="table-wrap">
            <table class="glass-table">
              <thead>
                <tr>
                  <th>User</th>
                  <th>Device</th>
                  <th>Browser / OS</th>
                  <th>IP &amp; Approx. Location</th>
                  <th>Status</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody id="adminDevicesBody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB: DEVICE LOCATIONS -->
      <section id="tab-locations" class="admin-tab-pane hidden">
        <div class="location-notice glass-panel">
          <div>
            <strong>Approximate IP-Based Location Monitoring</strong>
            <p style="margin:4px 0 0;font-size:0.82rem;color:var(--text-secondary);line-height:1.45;">
              Locations shown below are country- and network-level estimates derived from sign-in IP addresses via IPinfo Lite for account security and device monitoring.
              IP geolocation is approximate and may reflect VPNs, mobile carriers, proxies, or ISP gateways — it never uses GPS or exact physical coordinates.
            </p>
          </div>
          <span id="ipinfoConfigPill" class="status-pill reviewed" style="flex-shrink:0;">Checking IPinfo...</span>
        </div>

        <div id="locOverviewStats" class="stats-grid"></div>

        <div class="locations-visual-grid">
          <div class="admin-card glass-panel">
            <div class="admin-toolbar" style="margin-bottom:10px;">
              <div>
                <h2 style="margin:0;font-size:1.05rem;">Country-Level Activity Map</h2>
                <div style="font-size:0.78rem;color:var(--text-muted);">Aggregated approximate IP-based country totals (click any country marker to filter)</div>
              </div>
              <button type="button" id="btnResetMapView" class="btn btn-glass" style="padding:6px 12px;font-size:0.78rem;">Reset View</button>
            </div>
            <div id="locationMap" class="location-map-canvas" aria-label="Approximate IP-based country activity map"></div>
          </div>

          <div class="admin-card glass-panel" style="display:flex;flex-direction:column;min-height:0;">
            <div class="admin-toolbar" style="margin-bottom:10px;">
              <div>
                <h2 style="margin:0;font-size:1.05rem;">Country Activity Summary</h2>
                <div style="font-size:0.78rem;color:var(--text-muted);">Detected users &amp; devices by country</div>
              </div>
            </div>
            <div id="countrySummaryList" class="country-summary-list"></div>
          </div>
        </div>

        <div class="admin-card glass-panel">
          <div class="admin-toolbar" style="margin-bottom:12px;">
            <div>
              <h2 style="margin:0;font-size:1.05rem;">Sign-In &amp; Device Location Log</h2>
              <div style="font-size:0.78rem;color:var(--text-muted);">Search users, filter by country, date, device status, or concurrent sessions</div>
            </div>
          </div>

          <form id="locationFiltersForm" class="loc-filters-bar">
            <input type="text" id="locSearchInput" class="glass-input" placeholder="Search username, 5-char ID, IP, device, ISP...">
            <select id="locCountryFilter" class="glass-select">
              <option value="">All Countries</option>
              <option value="__PRIVATE__">Local / Private IP</option>
              <option value="__UNKNOWN__">Unavailable / Pending</option>
            </select>
            <select id="locStatusFilter" class="glass-select">
              <option value="all">All Statuses</option>
              <option value="active">Active Sessions</option>
              <option value="inactive">Inactive / Expired</option>
              <option value="banned">Banned Devices</option>
            </select>
            <input type="date" id="locDateFrom" class="glass-input" title="Login date from" aria-label="Login date from">
            <input type="date" id="locDateTo" class="glass-input" title="Login date to" aria-label="Login date to">
            <label class="loc-checkbox-pill">
              <input type="checkbox" id="locMultiSessionOnly">
              <span>Multi-session only</span>
            </label>
            <div style="display:flex;gap:6px;">
              <button type="submit" class="btn btn-primary" style="padding:9px 16px;font-size:0.84rem;">Apply</button>
              <button type="button" id="btnResetLocFilters" class="btn btn-glass" style="padding:9px 14px;font-size:0.84rem;">Reset</button>
            </div>
          </form>

          <div class="table-wrap">
            <table class="glass-table">
              <thead>
                <tr>
                  <th>User &amp; 5-Char ID</th>
                  <th>Device</th>
                  <th>IP &amp; Network / ASN</th>
                  <th>Approx. Location</th>
                  <th>Login &amp; Last Activity</th>
                  <th>Session Status</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody id="adminLocationsBody"></tbody>
            </table>
          </div>

          <div id="locPaginationBar" class="pagination-bar"></div>
        </div>
      </section>

      <!-- TAB: VERIFICATION BADGES -->
      <section id="tab-badges" class="admin-tab-pane hidden">
        <div class="admin-card glass-panel" style="margin-bottom:16px;">
          <h2 style="margin:0 0 12px;font-size:1.05rem;">Create Verification Badge / Tag</h2>
          <form id="createBadgeForm" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end;">
            <div>
              <label style="display:block;font-size:0.78rem;margin-bottom:4px;">Badge Name</label>
              <input type="text" id="badgeName" class="glass-input" placeholder="e.g. Verified Partner" required>
            </div>
            <div>
              <label style="display:block;font-size:0.78rem;margin-bottom:4px;">Tag Label</label>
              <input type="text" id="badgeTag" class="glass-input" placeholder="e.g. Partner" required>
            </div>
            <div>
              <label style="display:block;font-size:0.78rem;margin-bottom:4px;">Badge Color</label>
              <input type="color" id="badgeColor" class="glass-input" value="#0A84FF" style="height:42px;padding:4px;">
            </div>
            <div>
              <label style="display:block;font-size:0.78rem;margin-bottom:4px;">Description</label>
              <input type="text" id="badgeDesc" class="glass-input" placeholder="Short explanation">
            </div>
            <button type="submit" class="btn btn-primary">Create Badge</button>
          </form>
        </div>

        <div class="admin-card glass-panel">
          <h2 style="margin:0 0 12px;font-size:1.05rem;">Available Verification Badges</h2>
          <div id="badgesListGrid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;"></div>
        </div>
      </section>

      <!-- TAB: REPORTS -->
      <section id="tab-reports" class="admin-tab-pane hidden">
        <div class="admin-card glass-panel">
          <div class="admin-toolbar">
            <h2 style="margin:0;font-size:1.05rem;">User &amp; Message Reports</h2>
            <select id="adminReportFilter" class="glass-select" style="max-width:190px;">
              <option value="all">All Reports</option>
              <option value="pending">Pending</option>
              <option value="reviewed">Reviewed</option>
              <option value="action_taken">Action Taken</option>
              <option value="dismissed">Dismissed</option>
            </select>
          </div>
          <div class="table-wrap">
            <table class="glass-table">
              <thead>
                <tr>
                  <th>Reported User</th>
                  <th>Reporter</th>
                  <th>Reason &amp; Evidence</th>
                  <th>Status</th>
                  <th>Moderation Actions</th>
                </tr>
              </thead>
              <tbody id="adminReportsBody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB: RETENTION & AUDIT LOG -->
      <section id="tab-settings" class="admin-tab-pane hidden">
        <div class="admin-card glass-panel" style="margin-bottom:16px;">
          <h2 style="margin:0 0 10px;font-size:1.05rem;">Automatic Message Expiration Policy</h2>
          <p style="margin:0 0 14px;font-size:0.86rem;color:var(--text-secondary);">
            Default policy is <strong>72 hours (3 days)</strong>. Expired messages and physical media files are permanently purged by <code>cron/cleanup_expired_messages.php</code>.
          </p>
          <form id="retentionForm" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <label style="font-size:0.86rem;font-weight:600;">Retention Period (Hours):</label>
            <input type="number" id="retentionHoursInput" class="glass-input" style="max-width:130px;" min="1" max="8760" value="72" required>
            <button type="submit" class="btn btn-primary">Save Policy</button>
            <button type="button" id="btnRunCleanupNow" class="btn btn-danger">Run Expired Cleanup Now</button>
          </form>
        </div>

        <div class="admin-card glass-panel">
          <h2 style="margin:0 0 12px;font-size:1.05rem;">Administrative Audit Log</h2>
          <div class="table-wrap">
            <table class="glass-table">
              <thead>
                <tr>
                  <th>Time</th>
                  <th>Admin</th>
                  <th>Action</th>
                  <th>Target</th>
                  <th>Description</th>
                </tr>
              </thead>
              <tbody id="adminAuditBody"></tbody>
            </table>
          </div>
        </div>
      </section>
    </main>
  </div>

  <!-- Assign Badge Modal -->
  <div id="assignBadgeModal" class="modal-backdrop">
    <div class="modal-card glass-strong">
      <div class="modal-header">
        <h3 id="assignBadgeTitle" class="modal-title">Manage Verification Badges</h3>
        <button type="button" class="icon-btn" data-close-modal="assignBadgeModal" style="width:30px;height:30px;">✕</button>
      </div>
      <div id="assignBadgeBody" style="display:flex;flex-direction:column;gap:10px;"></div>
    </div>
  </div>

  <!-- User Login & Approximate Location History Modal -->
  <div id="userLocationHistoryModal" class="modal-backdrop">
    <div class="modal-card glass-strong" style="max-width:860px;">
      <div class="modal-header">
        <div>
          <h3 id="userHistoryTitle" class="modal-title">Login &amp; Approximate Location History</h3>
          <div id="userHistorySubtitle" style="font-size:0.8rem;color:var(--text-muted);margin-top:2px;"></div>
        </div>
        <button type="button" class="icon-btn" data-close-modal="userLocationHistoryModal" style="width:32px;height:32px;">✕</button>
      </div>

      <div id="userHistoryActiveSessions" style="margin-bottom:16px;"></div>

      <div style="font-size:0.74rem;text-transform:uppercase;letter-spacing:0.05em;color:var(--text-muted);font-weight:700;margin-bottom:8px;">
        Sign-In History (Approximate IP-Based Locations)
      </div>
      <div class="table-wrap">
        <table class="glass-table">
          <thead>
            <tr>
              <th>Login / Last Seen</th>
              <th>Device</th>
              <th>IP &amp; Network</th>
              <th>Approx. Country</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody id="userHistoryTableBody"></tbody>
        </table>
      </div>
      <div id="userHistoryPagination" class="pagination-bar" style="margin-top:12px;"></div>
    </div>
  </div>

  <script>
    window.DEE_BOOT = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  </script>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
  <script src="<?= e(app_url('public/js/country-centroids.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/api.js')) ?>"></script>
  <script src="<?= e(app_url('public/js/admin.js')) ?>"></script>
</body>
</html>
