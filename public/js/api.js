/**
 * DEE MESSAGING - Authenticated API Client with CSRF Protection
 */
window.DeeApi = (() => {
  const boot = () => window.DEE_BOOT || {};

  function buildUrl(route, params = null) {
    const base = boot().apiUrl || '/api/index.php';
    const url = new URL(base, window.location.origin);
    url.searchParams.set('route', route);
    if (params) {
      Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') {
          url.searchParams.set(k, String(v));
        }
      });
    }
    return url.toString();
  }

  async function request(method, route, { body = null, params = null, isFormData = false } = {}) {
    const headers = {
      Accept: 'application/json',
      'X-CSRF-Token': boot().csrfToken || '',
    };

    const init = {
      method,
      headers,
      credentials: 'same-origin',
    };

    if (body !== null) {
      if (isFormData) {
        init.body = body;
      } else {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
      }
    }

    const res = await fetch(buildUrl(route, params), init);
    let data = {};
    try {
      data = await res.json();
    } catch {
      data = { ok: false, error: `Server returned HTTP ${res.status}` };
    }

    if (res.status === 401 && (data.code === 'UNAUTHORIZED' || data.code === 'ADMIN_UNAUTHORIZED')) {
      window.location.href = boot().loginUrl || window.location.href;
      throw new Error(data.error || 'Session expired');
    }

    if (!res.ok || data.ok === false) {
      const err = new Error(data.error || `Request failed (${res.status})`);
      err.code = data.code || null;
      err.status = res.status;
      err.payload = data;
      throw err;
    }

    return data;
  }

  return {
    get: (route, params = null) => request('GET', route, { params }),
    post: (route, body = {}) => request('POST', route, { body }),
    upload: (route, formData) => request('POST', route, { body: formData, isFormData: true }),
  };
})();

window.DeeToast = (() => {
  function show(message, type = 'info', duration = 3600) {
    let container = document.getElementById('toastContainer');
    if (!container) {
      container = document.createElement('div');
      container.id = 'toastContainer';
      container.className = 'toast-container';
      document.body.appendChild(container);
    }
    const el = document.createElement('div');
    el.className = `toast ${type}`;
    el.textContent = message;
    container.appendChild(el);
    setTimeout(() => {
      el.style.opacity = '0';
      el.style.transform = 'translateX(20px)';
      el.style.transition = 'all 0.25s ease';
      setTimeout(() => el.remove(), 260);
    }, duration);
  }
  return { show };
})();

window.escHtml = function escHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
};
