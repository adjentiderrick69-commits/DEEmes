/**
 * DEE MESSAGING - Administrator Dashboard Controller
 */
(() => {
  const $ = (id) => document.getElementById(id);
  let activeTab = 'overview';
  let allBadges = [];
  let cachedUsers = [];
  let locPage = 1;
  let locMap = null;
  let locMarkersLayer = null;
  let historyTargetUserId = null;
  let historyPage = 1;

  async function init() {
    const savedTheme = localStorage.getItem('dee_theme') || 'dark';
    document.documentElement.setAttribute('data-theme', savedTheme);

    document.querySelectorAll('.admin-nav-btn').forEach((btn) => {
      btn.addEventListener('click', () => switchTab(btn.getAttribute('data-tab')));
    });

    $('btnAdminTheme')?.addEventListener('click', () => {
      const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      localStorage.setItem('dee_theme', next);
    });

    $('btnRefreshAdmin')?.addEventListener('click', refreshCurrentTab);
    $('btnSearchUsers')?.addEventListener('click', loadUsers);
    $('adminUserFilter')?.addEventListener('change', loadUsers);
    $('adminUserSearch')?.addEventListener('keydown', (e) => { if (e.key === 'Enter') loadUsers(); });

    $('btnSearchDevices')?.addEventListener('click', loadDevices);
    $('adminReportFilter')?.addEventListener('change', loadReports);

    // Device Locations filters & map reset
    $('locationFiltersForm')?.addEventListener('submit', (e) => {
      e.preventDefault();
      locPage = 1;
      loadDeviceLocations(1);
    });
    $('locCountryFilter')?.addEventListener('change', () => { locPage = 1; loadDeviceLocations(1); });
    $('locStatusFilter')?.addEventListener('change', () => { locPage = 1; loadDeviceLocations(1); });
    $('locMultiSessionOnly')?.addEventListener('change', () => { locPage = 1; loadDeviceLocations(1); });
    $('btnResetLocFilters')?.addEventListener('click', () => {
      $('locationFiltersForm')?.reset();
      locPage = 1;
      loadDeviceLocations(1);
    });
    $('btnResetMapView')?.addEventListener('click', () => {
      if (locMap) locMap.setView([20, 10], 2);
    });

    $('createBadgeForm')?.addEventListener('submit', createBadge);
    $('retentionForm')?.addEventListener('submit', saveRetention);
    $('btnRunCleanupNow')?.addEventListener('click', runCleanupNow);

    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => $(btn.getAttribute('data-close-modal'))?.classList.remove('open'));
    });
    document.querySelectorAll('.modal-backdrop').forEach((bg) => {
      bg.addEventListener('click', (e) => {
        if (e.target === bg) bg.classList.remove('open');
      });
    });

    await loadBadges();
    await loadStats();
  }

  async function switchTab(tab) {
    activeTab = tab;
    document.querySelectorAll('.admin-nav-btn').forEach((b) => b.classList.toggle('active', b.getAttribute('data-tab') === tab));
    document.querySelectorAll('.admin-tab-pane').forEach((p) => p.classList.toggle('hidden', p.id !== `tab-${tab}`));

    const titles = {
      overview: 'Platform Overview',
      users: 'User Management',
      devices: 'Devices & Active Sessions',
      locations: 'Device Locations & Country Activity',
      badges: 'Verification Badges',
      reports: 'Reports & Moderation',
      settings: 'Message Retention & Audit Log',
    };
    $('adminPageTitle').textContent = titles[tab] || 'Admin Dashboard';
    await refreshCurrentTab();
  }

  async function refreshCurrentTab() {
    if (activeTab === 'overview') await loadStats();
    else if (activeTab === 'users') await loadUsers();
    else if (activeTab === 'devices') await loadDevices();
    else if (activeTab === 'locations') await loadDeviceLocations(locPage);
    else if (activeTab === 'badges') await loadBadges();
    else if (activeTab === 'reports') await loadReports();
    else if (activeTab === 'settings') { await loadStats(); await loadAuditLogs(); }
  }

  async function loadStats() {
    try {
      const res = await window.DeeApi.get('/admin/stats');
      const s = res.stats;
      $('retentionHoursInput').value = s.message_retention_hours || 72;

      const cards = [
        { label: 'Total Users', val: s.total_users, color: 'var(--accent-cyan)' },
        { label: 'Online Right Now', val: s.online_users, color: 'var(--accent-green)' },
        { label: 'Active Users (7d)', val: s.active_users, color: 'var(--accent-blue)' },
        { label: 'Inactive Users', val: s.inactive_users, color: 'var(--text-secondary)' },
        { label: 'Active Messages', val: s.total_messages, color: '#A855F7' },
        { label: 'Active Devices', val: s.active_devices, color: '#38BDF8' },
        { label: 'Reported Users', val: s.total_reported_users, color: 'var(--accent-orange)' },
        { label: 'Suspended / Banned', val: s.suspended_users, color: 'var(--accent-red)' },
        { label: 'Pending Reports', val: s.pending_reports, color: '#F97316' },
        { label: 'Auto-Delete Window', val: `${s.message_retention_hours}h`, color: '#22D3EE' },
      ];

      $('statsGrid').innerHTML = cards.map((c) => `
        <div class="stat-card glass-panel">
          <span class="stat-label">${c.label}</span>
          <span class="stat-value" style="color:${c.color};">${window.escHtml(c.val)}</span>
        </div>
      `).join('');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function loadUsers() {
    try {
      const res = await window.DeeApi.get('/admin/users', {
        q: $('adminUserSearch').value.trim(),
        filter: $('adminUserFilter').value,
      });
      cachedUsers = res.users || [];
      const tbody = $('adminUsersBody');

      if (!cachedUsers.length) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--text-muted);padding:24px;">No users match this filter.</td></tr>';
        return;
      }

      tbody.innerHTML = cachedUsers.map((u) => `
        <tr>
          <td>
            <div style="display:flex;align-items:center;gap:10px;">
              <span class="avatar-wrap">
                <span class="avatar sm">${u.avatar_url ? `<img src="${window.escHtml(u.avatar_url)}" alt="">` : window.escHtml((u.display_name || 'U').charAt(0).toUpperCase())}</span>
                <span class="online-dot ${u.is_online ? '' : 'hidden'}"></span>
              </span>
              <div>
                <div style="font-weight:700;">${window.escHtml(u.display_name)}</div>
                <div style="font-size:0.76rem;color:var(--text-muted);">${window.escHtml(u.email)}</div>
              </div>
            </div>
          </td>
          <td><span class="code-pill">${window.escHtml(u.user_code)}</span></td>
          <td>
            <span class="status-pill ${window.escHtml(u.status)}">${window.escHtml(u.status)}</span>
            ${u.suspension_reason ? `<div style="font-size:0.72rem;color:var(--text-muted);margin-top:3px;">${window.escHtml(u.suspension_reason)}</div>` : ''}
          </td>
          <td>
            <div style="display:flex;flex-wrap:wrap;gap:4px;">
              ${(u.badges || []).map((b) => `<span class="v-badge" style="background:${window.escHtml(b.color_hex)}">✓ ${window.escHtml(b.tag_label)}</span>`).join('') || '<span style="color:var(--text-muted);font-size:0.78rem;">None</span>'}
            </div>
          </td>
          <td style="font-size:0.82rem;">
            <div>Reports: <strong>${u.report_count}</strong></div>
            <div>Sessions: <strong>${u.active_sessions}</strong></div>
          </td>
          <td>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-glass" style="padding:5px 10px;font-size:0.76rem;" data-manage-badges="${u.id}">Badges</button>
              <button type="button" class="btn btn-glass" style="padding:5px 10px;font-size:0.76rem;" data-view-user-loc="${u.id}">Locations</button>
              ${u.status === 'active'
                ? `<button type="button" class="btn btn-danger" style="padding:5px 10px;font-size:0.76rem;" data-user-status="${u.id}" data-status="suspended">Suspend</button>
                   <button type="button" class="btn btn-danger" style="padding:5px 10px;font-size:0.76rem;" data-user-status="${u.id}" data-status="banned">Ban</button>`
                : `<button type="button" class="btn btn-success" style="padding:5px 10px;font-size:0.76rem;" data-user-status="${u.id}" data-status="active">Restore</button>`
              }
            </div>
          </td>
        </tr>
      `).join('');

      tbody.querySelectorAll('[data-user-status]').forEach((btn) => {
        btn.addEventListener('click', () => changeUserStatus(Number(btn.getAttribute('data-user-status')), btn.getAttribute('data-status')));
      });
      tbody.querySelectorAll('[data-manage-badges]').forEach((btn) => {
        btn.addEventListener('click', () => openAssignBadgesModal(Number(btn.getAttribute('data-manage-badges'))));
      });
      tbody.querySelectorAll('[data-view-user-loc]').forEach((btn) => {
        btn.addEventListener('click', () => openUserLocationHistory(Number(btn.getAttribute('data-view-user-loc')), 1));
      });
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function changeUserStatus(userId, status) {
    let reason = '';
    if (status !== 'active') {
      reason = prompt(`Enter reason to ${status} user #${userId}:`, 'Violation of platform rules') || '';
      if (reason === '') return;
    }
    try {
      await window.DeeApi.post('/admin/users/status', { user_id: userId, status, reason });
      window.DeeToast.show(`User #${userId} marked as ${status}.`, 'success');
      await loadUsers();
      await loadStats();
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function loadDevices() {
    try {
      const res = await window.DeeApi.get('/admin/devices', { q: $('adminDeviceSearch').value.trim() });
      const sessions = res.active_sessions || [];
      const devices = res.devices || [];

      $('adminSessionsBody').innerHTML = sessions.length ? sessions.map((s) => `
        <tr>
          <td>
            <strong>${window.escHtml(s.display_name)}</strong>
            <span class="code-pill" style="font-size:0.7rem;">${window.escHtml(s.user_code)}</span>
            ${Number(s.user_active_sessions) > 1 ? `<div style="margin-top:3px;"><span class="multi-session-pill">${Number(s.user_active_sessions)} active sessions</span></div>` : ''}
          </td>
          <td>${window.escHtml(s.device_name)} <span style="color:var(--text-muted);">(${window.escHtml(s.device_type)})</span></td>
          <td>${window.escHtml(s.browser)} · ${window.escHtml(s.os)}</td>
          <td style="font-size:0.8rem;">
            <div>${window.escHtml(s.ip_address)}</div>
            <div style="color:var(--accent-cyan);font-size:0.75rem;">${formatApproxLocationInline(s)}</div>
            <div style="color:var(--text-muted);font-size:0.73rem;">Active: ${window.escHtml(s.last_activity_at)}</div>
          </td>
          <td>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-glass" style="padding:5px 10px;font-size:0.76rem;" data-view-user-loc="${s.user_id}">History</button>
              <button type="button" class="btn btn-danger" style="padding:5px 11px;font-size:0.76rem;" data-revoke-sess="${s.id}">Revoke</button>
            </div>
          </td>
        </tr>
      `).join('') : '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);padding:20px;">No active sessions.</td></tr>';

      $('adminDevicesBody').innerHTML = devices.length ? devices.map((d) => `
        <tr>
          <td><strong>${window.escHtml(d.display_name)}</strong> <span class="code-pill" style="font-size:0.7rem;">${window.escHtml(d.user_code)}</span></td>
          <td>${window.escHtml(d.device_name)} (${window.escHtml(d.device_type)})</td>
          <td>${window.escHtml(d.browser)} · ${window.escHtml(d.os)}</td>
          <td style="font-size:0.8rem;">
            <div>${window.escHtml(d.ip_address)}</div>
            <div style="color:var(--accent-cyan);font-size:0.75rem;">${formatApproxLocationInline(d)}</div>
          </td>
          <td><span class="status-pill ${Number(d.is_banned) ? 'banned' : 'active'}">${Number(d.is_banned) ? 'Banned' : 'Allowed'}</span></td>
          <td>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-glass" style="padding:5px 10px;font-size:0.76rem;" data-view-user-loc="${d.user_id}">History</button>
              ${Number(d.is_banned)
                ? `<button type="button" class="btn btn-success" style="padding:5px 11px;font-size:0.76rem;" data-ban-dev="${d.id}" data-ban="0">Unban Device</button>`
                : `<button type="button" class="btn btn-danger" style="padding:5px 11px;font-size:0.76rem;" data-ban-dev="${d.id}" data-ban="1">Ban Device</button>`
              }
            </div>
          </td>
        </tr>
      `).join('') : '<tr><td colspan="6" style="text-align:center;color:var(--text-muted);padding:20px;">No registered devices yet.</td></tr>';

      document.querySelectorAll('#tab-devices [data-view-user-loc]').forEach((btn) => {
        btn.addEventListener('click', () => openUserLocationHistory(Number(btn.getAttribute('data-view-user-loc')), 1));
      });

      document.querySelectorAll('[data-revoke-sess]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          await window.DeeApi.post('/admin/sessions/revoke', { session_id: Number(btn.getAttribute('data-revoke-sess')) });
          window.DeeToast.show('Session revoked and disconnected.', 'success');
          loadDevices();
        });
      });

      document.querySelectorAll('[data-ban-dev]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const ban = btn.getAttribute('data-ban') === '1';
          const reason = ban ? (prompt('Reason for banning this device:', 'Abuse / unauthorized access') || 'Policy violation') : '';
          await window.DeeApi.post('/admin/devices/ban', { device_id: Number(btn.getAttribute('data-ban-dev')), ban, reason });
          window.DeeToast.show(ban ? 'Device permanently banned.' : 'Device unbanned.', 'success');
          loadDevices();
        });
      });
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function loadBadges() {
    try {
      const res = await window.DeeApi.get('/admin/badges');
      allBadges = res.badges || [];
      const grid = $('badgesListGrid');
      if (!grid) return;
      grid.innerHTML = allBadges.map((b) => `
        <div class="glass-panel" style="padding:14px;border-radius:16px;display:flex;flex-direction:column;gap:6px;">
          <div style="display:flex;align-items:center;justify-content:space-between;">
            <strong>${window.escHtml(b.name)}</strong>
            <span class="v-badge" style="background:${window.escHtml(b.color_hex)}">✓ ${window.escHtml(b.tag_label)}</span>
          </div>
          <div style="font-size:0.8rem;color:var(--text-secondary);">${window.escHtml(b.description || '')}</div>
        </div>
      `).join('');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function createBadge(e) {
    e.preventDefault();
    try {
      await window.DeeApi.post('/admin/badges/create', {
        name: $('badgeName').value.trim(),
        tag_label: $('badgeTag').value.trim(),
        color_hex: $('badgeColor').value,
        description: $('badgeDesc').value.trim(),
      });
      $('createBadgeForm').reset();
      window.DeeToast.show('Verification badge created!', 'success');
      await loadBadges();
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  function openAssignBadgesModal(userId) {
    const user = cachedUsers.find((u) => Number(u.id) === Number(userId));
    if (!user) return;
    $('assignBadgeTitle').textContent = `Verification Badges — ${user.display_name} (${user.user_code})`;
    const userBadgeIds = new Set((user.badges || []).map((b) => Number(b.id)));

    const body = $('assignBadgeBody');
    body.innerHTML = allBadges.map((b) => {
      const has = userBadgeIds.has(Number(b.id));
      return `
        <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 12px;border-radius:14px;background:var(--glass-bg-elevated);border:1px solid var(--glass-border);">
          <div>
            <span class="v-badge" style="background:${window.escHtml(b.color_hex)}">✓ ${window.escHtml(b.tag_label)}</span>
            <span style="margin-left:8px;font-weight:600;font-size:0.88rem;">${window.escHtml(b.name)}</span>
          </div>
          <button type="button" class="btn ${has ? 'btn-danger' : 'btn-primary'}" style="padding:5px 12px;font-size:0.78rem;" data-toggle-badge="${b.id}" data-act="${has ? 'remove' : 'assign'}">
            ${has ? 'Remove' : 'Assign'}
          </button>
        </div>
      `;
    }).join('');

    body.querySelectorAll('[data-toggle-badge]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const badgeId = Number(btn.getAttribute('data-toggle-badge'));
        const action = btn.getAttribute('data-act');
        const res = await window.DeeApi.post('/admin/badges/assign', { user_id: user.id, badge_id: badgeId, action });
        user.badges = res.badges || [];
        window.DeeToast.show(action === 'assign' ? 'Verification badge assigned!' : 'Badge removed.', 'success');
        openAssignBadgesModal(user.id);
        loadUsers();
      });
    });

    $('assignBadgeModal').classList.add('open');
  }

  async function loadReports() {
    try {
      const res = await window.DeeApi.get('/admin/reports', { status: $('adminReportFilter').value });
      const rows = res.reports || [];
      const tbody = $('adminReportsBody');

      tbody.innerHTML = rows.length ? rows.map((r) => `
        <tr>
          <td>
            <strong>${window.escHtml(r.reported_name)}</strong>
            <span class="code-pill" style="font-size:0.7rem;">${window.escHtml(r.reported_code)}</span>
            <div style="font-size:0.74rem;color:var(--text-muted);">Account: ${window.escHtml(r.reported_status)}</div>
          </td>
          <td>${window.escHtml(r.reporter_name)} <span style="color:var(--text-muted);">(${window.escHtml(r.reporter_code)})</span></td>
          <td style="max-width:300px;">
            <div style="font-weight:700;">${window.escHtml(r.reason)}</div>
            ${r.details ? `<div style="font-size:0.8rem;color:var(--text-secondary);">${window.escHtml(r.details)}</div>` : ''}
            ${r.message_body ? `<div style="font-size:0.76rem;padding:4px 8px;margin-top:4px;border-radius:8px;background:var(--glass-bg-elevated);">Msg: "${window.escHtml(r.message_body)}"</div>` : ''}
          </td>
          <td><span class="status-pill ${window.escHtml(r.status)}">${window.escHtml(r.status)}</span></td>
          <td>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-glass" style="padding:5px 9px;font-size:0.75rem;" data-mod-rep="${r.id}" data-st="dismissed" data-act="none">Dismiss</button>
              <button type="button" class="btn btn-danger" style="padding:5px 9px;font-size:0.75rem;" data-mod-rep="${r.id}" data-st="action_taken" data-act="suspend">Suspend User</button>
              <button type="button" class="btn btn-danger" style="padding:5px 9px;font-size:0.75rem;" data-mod-rep="${r.id}" data-st="action_taken" data-act="ban">Ban User</button>
            </div>
          </td>
        </tr>
      `).join('') : '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);padding:24px;">No reports found.</td></tr>';

      tbody.querySelectorAll('[data-mod-rep]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const reportId = Number(btn.getAttribute('data-mod-rep'));
          const status = btn.getAttribute('data-st');
          const act = btn.getAttribute('data-act');
          const notes = prompt('Admin moderation notes (optional):', '') || '';
          await window.DeeApi.post('/admin/reports/resolve', {
            report_id: reportId,
            status,
            moderate_action: act,
            admin_notes: notes,
          });
          window.DeeToast.show('Moderation action recorded.', 'success');
          loadReports();
          loadStats();
        });
      });
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function saveRetention(e) {
    e.preventDefault();
    try {
      const hours = Number($('retentionHoursInput').value);
      await window.DeeApi.post('/admin/settings', { message_retention_hours: hours });
      window.DeeToast.show(`Message auto-delete retention updated to ${hours} hours.`, 'success');
      loadAuditLogs();
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function runCleanupNow() {
    try {
      const res = await window.DeeApi.post('/admin/cleanup', {});
      const c = res.cleanup;
      window.DeeToast.show(`Purged ${c.deleted_messages} expired message(s) and ${c.deleted_files} file(s).`, 'success', 4500);
      loadStats();
      loadAuditLogs();
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function loadAuditLogs() {
    try {
      const res = await window.DeeApi.get('/admin/actions');
      const rows = res.actions || [];
      $('adminAuditBody').innerHTML = rows.length ? rows.map((a) => `
        <tr>
          <td style="white-space:nowrap;font-size:0.8rem;color:var(--text-muted);">${window.escHtml(a.created_at)}</td>
          <td><strong>${window.escHtml(a.admin_username)}</strong></td>
          <td><span class="code-pill" style="font-size:0.72rem;">${window.escHtml(a.action_type)}</span></td>
          <td>${window.escHtml(a.target_type)} #${window.escHtml(a.target_id)}</td>
          <td>${window.escHtml(a.description)}</td>
        </tr>
      `).join('') : '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);padding:20px;">No administrative actions logged yet.</td></tr>';
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  // ==========================================================================
  // Device Locations, Country Activity Map & User Login History
  // ==========================================================================
  function formatApproxLocationInline(row) {
    if (row.country) {
      const code = row.country_code ? ` (${row.country_code})` : '';
      return `≈ ${window.escHtml(row.country)}${window.escHtml(code)}`;
    }
    if (row.lookup_status === 'private_ip') {
      return 'Local / Private IP';
    }
    if (row.lookup_status === 'not_configured') {
      return 'IPinfo token not set';
    }
    return 'Approx. location unavailable';
  }

  function formatLocationCellHtml(r) {
    if (r.country || r.country_code) {
      const codeTag = r.country_code ? `<span class="country-code-tag">${window.escHtml(r.country_code)}</span>` : '';
      const cont = r.continent ? `<div style="font-size:0.73rem;color:var(--text-muted);margin-top:2px;">${window.escHtml(r.continent)} · Approx. IP</div>` : '<div style="font-size:0.72rem;color:var(--text-muted);">Approx. IP location</div>';
      return `<div style="display:flex;align-items:center;gap:6px;">${codeTag}<strong>${window.escHtml(r.country || r.country_code)}</strong></div>${cont}`;
    }
    if (r.lookup_status === 'private_ip') {
      return `<span class="status-pill reviewed">Local / Private IP</span>`;
    }
    if (r.lookup_status === 'not_configured') {
      return `<span class="status-pill pending">Token Not Configured</span>`;
    }
    if (r.lookup_status === 'rate_limited') {
      return `<span class="status-pill pending">Rate Limited</span>`;
    }
    return `<span style="color:var(--text-muted);font-size:0.8rem;">Unavailable</span>`;
  }

  function ensureLocationMap() {
    const mapEl = $('locationMap');
    if (!mapEl || typeof window.L === 'undefined') return null;

    if (!locMap) {
      locMap = window.L.map(mapEl, {
        center: [20, 10],
        zoom: 2,
        minZoom: 2,
        maxZoom: 6,
        worldCopyJump: true,
      });

      window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 6,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors | Approximate IP country data by IPinfo Lite',
      }).addTo(locMap);

      locMarkersLayer = window.L.layerGroup().addTo(locMap);
    }

    // Ensure Leaflet recalculates dimensions once the tab is visible
    setTimeout(() => locMap && locMap.invalidateSize(), 60);
    return locMap;
  }

  function renderLocationMapMarkers(countriesSummary) {
    const map = ensureLocationMap();
    if (!map || !locMarkersLayer) return;

    locMarkersLayer.clearLayers();
    const centroids = window.DEE_COUNTRY_CENTROIDS || {};
    const points = [];

    for (const c of countriesSummary || []) {
      const code = String(c.country_code || '').toUpperCase();
      const coords = centroids[code];
      if (!coords) continue;

      points.push(coords);
      const weight = Math.max(c.user_count || 0, c.device_count || 0, 1);
      const radius = Math.min(28, 9 + Math.round(Math.sqrt(weight) * 4.5));

      const marker = window.L.circleMarker(coords, {
        radius,
        color: '#38BDF8',
        weight: 2,
        fillColor: '#0A84FF',
        fillOpacity: 0.48,
      });

      const popupHtml = `
        <div style="min-width:190px;font-family:var(--font-sans);">
          <div style="font-weight:800;font-size:0.94rem;margin-bottom:4px;">
            ${window.escHtml(c.country)} <span style="opacity:0.75;">(${window.escHtml(code)})</span>
          </div>
          <div style="font-size:0.72rem;color:#94A3B8;margin-bottom:8px;">
            Approximate IP-based country activity
          </div>
          <div style="font-size:0.8rem;display:grid;grid-template-columns:1fr auto;gap:3px 12px;">
            <span>Detected Users:</span><strong>${c.user_count}</strong>
            <span>Detected Devices:</span><strong>${c.device_count}</strong>
            <span>Active Sessions:</span><strong>${c.active_session_count}</strong>
            <span>Logged Sign-Ins:</span><strong>${c.login_count}</strong>
          </div>
          <button type="button" class="btn btn-primary" style="margin-top:10px;width:100%;padding:6px 10px;font-size:0.76rem;" data-map-filter-cc="${window.escHtml(code)}">
            Filter Table by ${window.escHtml(code)}
          </button>
        </div>
      `;

      marker.bindPopup(popupHtml);
      marker.on('popupopen', () => {
        setTimeout(() => {
          document.querySelectorAll('[data-map-filter-cc]').forEach((btn) => {
            btn.onclick = () => {
              const cc = btn.getAttribute('data-map-filter-cc');
              const sel = $('locCountryFilter');
              if (sel) sel.value = cc;
              locPage = 1;
              loadDeviceLocations(1);
            };
          });
        }, 20);
      });
      marker.addTo(locMarkersLayer);
    }

    if (points.length === 1) {
      map.setView(points[0], 4);
    } else if (points.length > 1) {
      map.fitBounds(window.L.latLngBounds(points), { padding: [36, 36], maxZoom: 4 });
    }
  }

  function renderCountrySummaryList(countriesSummary) {
    const wrap = $('countrySummaryList');
    if (!wrap) return;
    const selectedCc = ($('locCountryFilter')?.value || '').toUpperCase();

    if (!countriesSummary || !countriesSummary.length) {
      wrap.innerHTML = `<div style="padding:24px 12px;text-align:center;color:var(--text-muted);font-size:0.84rem;">
        No country-level IP data recorded yet for the active filter. Sign-ins from public IPs with a configured IPinfo token will appear here.
      </div>`;
      return;
    }

    wrap.innerHTML = countriesSummary.map((c) => `
      <div class="country-summary-item ${selectedCc === c.country_code ? 'selected' : ''}" data-select-country="${window.escHtml(c.country_code)}">
        <div style="display:flex;align-items:center;gap:10px;min-width:0;">
          <span class="country-code-tag">${window.escHtml(c.country_code)}</span>
          <div style="min-width:0;">
            <div style="font-weight:700;font-size:0.88rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${window.escHtml(c.country)}</div>
            <div style="font-size:0.74rem;color:var(--text-muted);">${c.user_count} ${c.user_count === 1 ? 'user' : 'users'} · ${c.device_count} ${c.device_count === 1 ? 'device' : 'devices'}</div>
          </div>
        </div>
        <div style="text-align:right;flex-shrink:0;">
          <div style="font-weight:800;font-size:0.86rem;color:var(--accent-green);">${c.active_session_count} active</div>
          <div style="font-size:0.71rem;color:var(--text-muted);">${c.login_count} logins</div>
        </div>
      </div>
    `).join('');

    wrap.querySelectorAll('[data-select-country]').forEach((item) => {
      item.addEventListener('click', () => {
        const cc = item.getAttribute('data-select-country') || '';
        const sel = $('locCountryFilter');
        if (sel) {
          sel.value = sel.value === cc ? '' : cc;
        }
        locPage = 1;
        loadDeviceLocations(1);
      });
    });
  }

  async function loadDeviceLocations(page = 1) {
    locPage = page;
    try {
      const res = await window.DeeApi.get('/admin/locations', {
        q: $('locSearchInput')?.value.trim() || '',
        country: $('locCountryFilter')?.value || '',
        status: $('locStatusFilter')?.value || 'all',
        date_from: $('locDateFrom')?.value || '',
        date_to: $('locDateTo')?.value || '',
        multi_session: $('locMultiSessionOnly')?.checked ? '1' : '',
        page: locPage,
        per_page: 20,
      });

      const ov = res.overview || {};
      const pill = $('ipinfoConfigPill');
      if (pill) {
        pill.className = `status-pill ${ov.ipinfo_configured ? 'active' : 'pending'}`;
        pill.textContent = ov.ipinfo_configured ? 'IPinfo Lite Ready' : 'IPinfo Token Pending (.env)';
      }

      const statCards = [
        { label: 'Detected Countries', val: ov.distinct_countries ?? 0, color: 'var(--accent-cyan)' },
        { label: 'Active Sessions', val: ov.active_sessions ?? 0, color: 'var(--accent-green)' },
        { label: 'Multi-Session Accounts', val: ov.multi_session_accounts ?? 0, color: 'var(--accent-orange)' },
        { label: 'Logged Sign-Ins', val: ov.total_records ?? 0, color: 'var(--accent-blue)' },
      ];
      $('locOverviewStats').innerHTML = statCards.map((c) => `
        <div class="stat-card glass-panel">
          <span class="stat-label">${c.label}</span>
          <span class="stat-value" style="color:${c.color};">${window.escHtml(c.val)}</span>
        </div>
      `).join('');

      // Populate country filter dropdown while preserving selected value
      const sel = $('locCountryFilter');
      if (sel) {
        const currentVal = sel.value;
        const opts = [
          '<option value="">All Countries</option>',
          '<option value="__PRIVATE__">Local / Private IP</option>',
          '<option value="__UNKNOWN__">Unavailable / Pending</option>',
        ];
        (res.available_countries || []).forEach((c) => {
          opts.push(`<option value="${window.escHtml(c.country_code)}">${window.escHtml(c.country)} (${window.escHtml(c.country_code)})</option>`);
        });
        sel.innerHTML = opts.join('');
        sel.value = currentVal;
      }

      renderLocationMapMarkers(res.countries_summary || []);
      renderCountrySummaryList(res.countries_summary || []);

      const records = res.records || [];
      const tbody = $('adminLocationsBody');
      if (!records.length) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--text-muted);padding:26px;">No device location records match your filters.</td></tr>';
      } else {
        tbody.innerHTML = records.map((r) => `
          <tr>
            <td>
              <div style="font-weight:700;">${window.escHtml(r.display_name)}</div>
              <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;margin-top:3px;">
                <span class="code-pill" style="font-size:0.7rem;padding:1px 7px;">${window.escHtml(r.user_code)}</span>
                ${r.is_multi_session ? `<span class="multi-session-pill" title="Account currently has ${r.active_session_count} active sessions">⚡ ${r.active_session_count} active</span>` : ''}
              </div>
            </td>
            <td>
              <div style="font-weight:600;">${window.escHtml(r.device_name || 'Unknown Device')}</div>
              <div style="font-size:0.75rem;color:var(--text-muted);">${window.escHtml(r.browser || '—')} · ${window.escHtml(r.os || '—')}</div>
            </td>
            <td style="font-size:0.8rem;">
              <div style="font-family:var(--font-mono);font-weight:600;">${window.escHtml(r.ip_address)}</div>
              <div style="font-size:0.74rem;color:var(--text-muted);">
                ${r.asn || r.as_name ? `${window.escHtml(r.asn || '')}${r.asn && r.as_name ? ' · ' : ''}${window.escHtml(r.as_name || '')}` : 'Network info unavailable'}
              </div>
            </td>
            <td>${formatLocationCellHtml(r)}</td>
            <td style="font-size:0.78rem;white-space:nowrap;">
              <div>In: <strong>${window.escHtml(r.login_at)}</strong></div>
              <div style="color:var(--text-muted);">Seen: ${window.escHtml(r.last_seen_at)}</div>
            </td>
            <td>
              <span class="status-pill ${window.escHtml(r.session_status)}">${window.escHtml(r.session_status)}</span>
            </td>
            <td>
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <button type="button" class="btn btn-glass" style="padding:5px 10px;font-size:0.75rem;" data-loc-history="${r.user_id}">History</button>
                ${r.is_session_active && r.session_id
                  ? `<button type="button" class="btn btn-danger" style="padding:5px 10px;font-size:0.75rem;" data-loc-revoke="${r.session_id}">Revoke</button>`
                  : ''}
              </div>
            </td>
          </tr>
        `).join('');

        tbody.querySelectorAll('[data-loc-history]').forEach((btn) => {
          btn.addEventListener('click', () => openUserLocationHistory(Number(btn.getAttribute('data-loc-history')), 1));
        });
        tbody.querySelectorAll('[data-loc-revoke]').forEach((btn) => {
          btn.addEventListener('click', async () => {
            await window.DeeApi.post('/admin/sessions/revoke', { session_id: Number(btn.getAttribute('data-loc-revoke')) });
            window.DeeToast.show('Session revoked and disconnected.', 'success');
            loadDeviceLocations(locPage);
          });
        });
      }

      const pg = res.pagination || { page: 1, total_pages: 1, total: records.length, per_page: 20 };
      const pgBar = $('locPaginationBar');
      if (pgBar) {
        pgBar.innerHTML = `
          <span>Showing page <strong>${pg.page}</strong> of <strong>${pg.total_pages}</strong> (${pg.total} total record${pg.total === 1 ? '' : 's'})</span>
          <div class="pagination-controls">
            <button type="button" class="btn btn-glass" style="padding:5px 12px;font-size:0.78rem;" id="btnLocPrev" ${pg.page <= 1 ? 'disabled' : ''}>← Prev</button>
            <button type="button" class="btn btn-glass" style="padding:5px 12px;font-size:0.78rem;" id="btnLocNext" ${pg.page >= pg.total_pages ? 'disabled' : ''}>Next →</button>
          </div>
        `;
        $('btnLocPrev')?.addEventListener('click', () => loadDeviceLocations(Math.max(1, pg.page - 1)));
        $('btnLocNext')?.addEventListener('click', () => loadDeviceLocations(Math.min(pg.total_pages, pg.page + 1)));
      }
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  async function openUserLocationHistory(userId, page = 1) {
    historyTargetUserId = userId;
    historyPage = page;
    try {
      const res = await window.DeeApi.get('/admin/locations/user-history', { user_id: userId, page, per_page: 20 });
      const u = res.user;
      $('userHistoryTitle').textContent = `${u.display_name} (${u.user_code}) — Login & Location History`;
      $('userHistorySubtitle').innerHTML = `${window.escHtml(u.email)} · Account: <strong>${window.escHtml(u.status)}</strong> · ${res.active_session_count} active session(s) ${res.is_multi_session ? '<span class="multi-session-pill" style="margin-left:6px;">Multiple active sessions detected</span>' : ''}`;

      const activeWrap = $('userHistoryActiveSessions');
      const activeList = res.active_sessions || [];
      if (activeList.length) {
        activeWrap.innerHTML = `
          <div style="font-size:0.74rem;text-transform:uppercase;letter-spacing:0.05em;color:var(--text-muted);font-weight:700;margin-bottom:8px;">
            Currently Active Sessions (${activeList.length})
          </div>
          <div class="active-session-chip-grid">
            ${activeList.map((s) => `
              <div class="active-session-card">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
                  <strong>${window.escHtml(s.device_name)}</strong>
                  <button type="button" class="btn btn-danger" style="padding:3px 8px;font-size:0.7rem;" data-hist-revoke="${s.id}">Revoke</button>
                </div>
                <div style="color:var(--text-muted);font-size:0.74rem;">${window.escHtml(s.browser)} · ${window.escHtml(s.os)}</div>
                <div style="font-family:var(--font-mono);font-size:0.76rem;">${window.escHtml(s.ip_address)}</div>
                <div style="color:var(--accent-cyan);font-size:0.75rem;">${formatApproxLocationInline(s)} ${s.asn ? `· ${window.escHtml(s.asn)}` : ''}</div>
                <div style="color:var(--text-muted);font-size:0.72rem;">Last active: ${window.escHtml(s.last_activity_at)}</div>
              </div>
            `).join('')}
          </div>
        `;
        activeWrap.querySelectorAll('[data-hist-revoke]').forEach((btn) => {
          btn.addEventListener('click', async () => {
            await window.DeeApi.post('/admin/sessions/revoke', { session_id: Number(btn.getAttribute('data-hist-revoke')) });
            window.DeeToast.show('Session revoked.', 'success');
            openUserLocationHistory(historyTargetUserId, historyPage);
            if (activeTab === 'locations') loadDeviceLocations(locPage);
            if (activeTab === 'devices') loadDevices();
          });
        });
      } else {
        activeWrap.innerHTML = '<div style="font-size:0.82rem;color:var(--text-muted);margin-bottom:10px;">No active sessions right now.</div>';
      }

      const histRows = res.history || [];
      $('userHistoryTableBody').innerHTML = histRows.length ? histRows.map((h) => `
        <tr>
          <td style="font-size:0.78rem;white-space:nowrap;">
            <div>In: <strong>${window.escHtml(h.login_at)}</strong></div>
            <div style="color:var(--text-muted);">Seen: ${window.escHtml(h.last_seen_at)}</div>
          </td>
          <td style="font-size:0.8rem;">
            <div><strong>${window.escHtml(h.device_name || 'Unknown')}</strong></div>
            <div style="color:var(--text-muted);font-size:0.73rem;">${window.escHtml(h.browser || '—')} · ${window.escHtml(h.os || '—')}</div>
          </td>
          <td style="font-size:0.78rem;">
            <div style="font-family:var(--font-mono);">${window.escHtml(h.ip_address)}</div>
            <div style="color:var(--text-muted);font-size:0.72rem;">${h.asn || h.as_name ? `${window.escHtml(h.asn || '')}${h.asn && h.as_name ? ' · ' : ''}${window.escHtml(h.as_name || '')}` : '—'}</div>
          </td>
          <td>${formatLocationCellHtml(h)}</td>
          <td><span class="status-pill ${window.escHtml(h.session_status)}">${window.escHtml(h.session_status)}</span></td>
        </tr>
      `).join('') : '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);padding:18px;">No sign-in location records for this user yet.</td></tr>';

      const pg = res.pagination || { page: 1, total_pages: 1, total: histRows.length };
      const pgWrap = $('userHistoryPagination');
      if (pgWrap) {
        pgWrap.innerHTML = `
          <span>Page <strong>${pg.page}</strong> of <strong>${pg.total_pages}</strong> (${pg.total} records)</span>
          <div class="pagination-controls">
            <button type="button" class="btn btn-glass" style="padding:4px 10px;font-size:0.76rem;" id="btnHistPrev" ${pg.page <= 1 ? 'disabled' : ''}>← Prev</button>
            <button type="button" class="btn btn-glass" style="padding:4px 10px;font-size:0.76rem;" id="btnHistNext" ${pg.page >= pg.total_pages ? 'disabled' : ''}>Next →</button>
          </div>
        `;
        $('btnHistPrev')?.addEventListener('click', () => openUserLocationHistory(historyTargetUserId, Math.max(1, pg.page - 1)));
        $('btnHistNext')?.addEventListener('click', () => openUserLocationHistory(historyTargetUserId, Math.min(pg.total_pages, pg.page + 1)));
      }

      $('userLocationHistoryModal')?.classList.add('open');
    } catch (err) {
      window.DeeToast.show(err.message, 'error');
    }
  }

  document.addEventListener('DOMContentLoaded', init);
})();
