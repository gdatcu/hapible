/* Hapible shared client: API helper, auth, navbar, toasts, utils */
(function () {
  const API = new URL('../api/', location.href).pathname.replace(/\/?$/, '/');
  const TOKEN_KEY = 'hapible_token', USER_KEY = 'hapible_user';

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmtDate = (d) => d ? new Date(String(d).replace(' ', 'T')).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—';
  const token = () => localStorage.getItem(TOKEN_KEY);
  const me = () => { try { return JSON.parse(localStorage.getItem(USER_KEY)); } catch { return null; } };
  const ROLE_LABEL = { admin: 'Admin', employer: 'Employer', candidate: 'Candidate' };

  function toast(msg, type = 'success') {
    let box = document.getElementById('toasts');
    if (!box) { box = document.createElement('div'); box.id = 'toasts'; document.body.appendChild(box); }
    const t = document.createElement('div');
    t.className = 'toast-msg ' + type;
    t.innerHTML = `<i class="bi ${type === 'success' ? 'bi-check-circle-fill' : type === 'danger' ? 'bi-exclamation-triangle-fill' : 'bi-info-circle-fill'}"></i><span>${esc(msg)}</span>`;
    box.appendChild(t);
    setTimeout(() => { t.classList.add('out'); setTimeout(() => t.remove(), 300); }, 3800);
  }

  async function api(path, { method = 'GET', body, json, query } = {}) {
    const headers = {};
    if (token()) headers.Authorization = 'Bearer ' + token();
    let payload = body;
    if (json) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(json); }
    else if (body && !(body instanceof FormData)) payload = new URLSearchParams(body);
    const qs = query ? '?' + new URLSearchParams(query) : '';
    let res;
    try { res = await fetch(API + path + qs, { method, headers, body: payload }); }
    catch { throw new Error('Cannot reach the server. Check your connection.'); }
    let data = null;
    try { data = await res.json(); } catch { /* non-JSON */ }
    if (res.status === 401 && token()) { logout(true); throw new Error('Session expired. Please sign in again.'); }
    if (!res.ok) throw new Error((data && data.error) || `Request failed (${res.status})`);
    return data;
  }

  function logout(expired) {
    localStorage.removeItem(TOKEN_KEY); localStorage.removeItem(USER_KEY);
    location.href = 'login.html' + (expired ? '?expired=1' : '');
  }

  function saveSession(data) {
    localStorage.setItem(TOKEN_KEY, data.token);
    localStorage.setItem(USER_KEY, JSON.stringify(data.user));
  }
  /** Replace the token, e.g. after a password change signed out older sessions. */
  const setToken = (t) => { if (t) localStorage.setItem(TOKEN_KEY, t); };

  const NAV = [
    { href: 'dashboard.html', label: 'Dashboard', icon: 'bi-grid-1x2', roles: ['admin', 'employer', 'candidate'] },
    { href: 'jobs.html', label: 'Jobs', icon: 'bi-briefcase', roles: ['admin', 'employer', 'candidate'] },
    { href: 'my-applications.html', label: 'My applications', icon: 'bi-send-check', roles: ['candidate'] },
    { href: 'employer.html', label: 'Manage jobs', icon: 'bi-pencil-square', roles: ['admin', 'employer'] },
    { href: 'view-applicants.html', label: 'Applicants', icon: 'bi-people', roles: ['admin', 'employer'] },
    { href: 'applications-stats.html', label: 'Analytics', icon: 'bi-graph-up', roles: ['admin', 'employer'] },
    { href: 'admin.html', label: 'Users', icon: 'bi-shield-lock', roles: ['admin'] },
  ];

  const PUBLIC_NAV = [{ href: 'jobs.html', label: 'Browse jobs', icon: 'bi-briefcase' }];

  function renderNav(user) {
    const here = location.pathname.split('/').pop() || 'index.html';
    const el = document.getElementById('navbar');
    if (!el) return;
    const links = (user ? NAV.filter(n => n.roles.includes(user.role)) : PUBLIC_NAV).map(n =>
      `<li class="nav-item"><a class="nav-link ${here === n.href || (here === 'job.html' && n.href === 'jobs.html') ? 'active' : ''}" href="${n.href}"><i class="bi ${n.icon}"></i> ${n.label}</a></li>`).join('');
    const right = user ? `
      <div class="dropdown">
        <button class="btn user-chip dropdown-toggle" data-bs-toggle="dropdown">
          <span class="avatar">${esc((user.name || user.username || '?').charAt(0).toUpperCase())}</span>
          <span class="d-none d-md-inline">${esc(user.name || user.username)}</span>
          <span class="badge role-${esc(user.role)}">${ROLE_LABEL[user.role] || esc(user.role)}</span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><a class="dropdown-item" href="profile.html"><i class="bi bi-person"></i> My profile</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><button class="dropdown-item" id="logoutBtn"><i class="bi bi-box-arrow-right"></i> Sign out</button></li>
        </ul>
      </div>` : `<a class="btn btn-ghost" href="login.html">Sign in</a><a class="btn btn-brand" href="register.html">Get started</a>`;
    el.innerHTML = `
      <nav class="navbar navbar-expand-lg app-nav">
        <div class="container">
          <a class="navbar-brand" href="${user ? 'dashboard.html' : 'index.html'}"><span class="logo-mark">H</span> Hapible</a>
          <button class="navbar-toggler" data-bs-toggle="collapse" data-bs-target="#navc" aria-label="Menu"><i class="bi bi-list"></i></button>
          <div class="collapse navbar-collapse" id="navc">
            <ul class="navbar-nav me-auto gap-lg-1">${links}</ul>
            <div class="d-flex align-items-center gap-2">${right}</div>
          </div>
        </div>
      </nav>`;
    const lb = document.getElementById('logoutBtn');
    if (lb) lb.onclick = () => logout();
  }

  /** Call at page start. roles: allowed roles, or null for public pages. */
  async function init({ roles = null, public: isPublic = false } = {}) {
    let user = me();
    if (!isPublic) {
      if (!token() || !user) { location.replace('login.html'); return new Promise(() => {}); }
      if (roles && !roles.includes(user.role)) { location.replace('dashboard.html'); return new Promise(() => {}); }
      // Refresh profile in the background (role may have changed).
      api('users').then(u => { if (u.role !== user.role) { localStorage.setItem(USER_KEY, JSON.stringify(u)); location.reload(); } else localStorage.setItem(USER_KEY, JSON.stringify(u)); }).catch(() => {});
    } else if (!token()) user = null;
    renderNav(user);
    return user;
  }

  const STATUS_META = {
    pending: ['Pending', 'secondary'], reviewed: ['Reviewed', 'info'], shortlisted: ['Shortlisted', 'primary'],
    accepted: ['Accepted', 'success'], rejected: ['Rejected', 'danger'],
    active: ['Active', 'success'], inactive: ['Inactive', 'secondary'], expired: ['Expired', 'danger'],
  };
  const badge = (s) => { const [l, c] = STATUS_META[s] || [s, 'secondary']; return `<span class="badge soft-${c}">${esc(l)}</span>`; };
  const jobState = (j) => j.status === 'inactive' ? 'inactive' : (j.expires_at && new Date(j.expires_at + 'T23:59:59') < new Date() ? 'expired' : 'active');

  const empty = (icon, title, text = '') => `<div class="empty"><i class="bi ${icon}"></i><h5>${esc(title)}</h5><p>${esc(text)}</p></div>`;
  const skeleton = (n = 3) => Array.from({ length: n }, () => '<div class="skeleton"></div>').join('');

  /* Job details */
  const WORK_MODE = { onsite: 'On-site', hybrid: 'Hybrid', remote: 'Remote' };
  const EMP_TYPE = { full_time: 'Full-time', part_time: 'Part-time', contract: 'Contract', internship: 'Internship', temporary: 'Temporary' };
  const PERIOD = { year: 'year', month: 'month', hour: 'hour' };
  function money(n, cur) {
    try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur || 'EUR', maximumFractionDigits: 0 }).format(n); }
    catch { return `${n} ${cur || ''}`.trim(); }
  }
  /** "€4,000 – €6,000 / month", "From €4,000 / month" or '' when no salary is set. */
  function salary(j) {
    const min = j.salary_min, max = j.salary_max, per = PERIOD[j.salary_period] ? ' / ' + PERIOD[j.salary_period] : '';
    if (min == null && max == null) return '';
    if (min != null && max != null) return (min === max ? money(min, j.salary_currency) : `${money(min, j.salary_currency)} – ${money(max, j.salary_currency)}`) + per;
    return (min != null ? 'From ' + money(min, j.salary_currency) : 'Up to ' + money(max, j.salary_currency)) + per;
  }
  /** Meta line spans (location, work mode, type, salary) for a job card. */
  function jobFacts(j) {
    const s = salary(j);
    return [
      j.location ? `<span><i class="bi bi-geo-alt"></i>${esc(j.location)}</span>` : '',
      j.work_mode ? `<span><i class="bi bi-laptop"></i>${esc(WORK_MODE[j.work_mode] || j.work_mode)}</span>` : '',
      j.employment_type ? `<span><i class="bi bi-clock"></i>${esc(EMP_TYPE[j.employment_type] || j.employment_type)}</span>` : '',
      s ? `<span class="salary"><i class="bi bi-cash-stack"></i>${esc(s)}</span>` : '',
    ].join('');
  }
  const param = (k) => new URLSearchParams(location.search).get(k);
  /** Only same-folder relative pages are accepted as a post-login redirect. */
  const safeNext = (n) => (n && /^[a-z0-9-]+\.html(\?[\w=&%.-]*)?$/i.test(n)) ? n : null;

  /** Fetch a protected file and open/download it using the bearer token. */
  async function fetchBlob(path, query) {
    const res = await fetch(API + path + '?' + new URLSearchParams(query), { headers: { Authorization: 'Bearer ' + token() } });
    if (!res.ok) throw new Error('Could not load file.');
    return res.blob();
  }

  window.Hapible = { api, init, toast, esc, fmtDate, badge, jobState, empty, skeleton, saveSession, setToken, logout, me, token, fetchBlob, STATUS_META,
    WORK_MODE, EMP_TYPE, salary, jobFacts, param, safeNext };
})();
