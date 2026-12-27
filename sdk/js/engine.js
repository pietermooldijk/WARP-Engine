/**
 * Gamet Studios WARP Engine v3 — Frontend App-SDK (Build-frei, Native ES Module)
 *
 * 100 % abwärtskompatibel zu `import { gsEngine } from '/assets/js/core/engine.js'`
 * und `import { warp } from '/sdk/js/engine.js'`.
 */

let _csrf = '';

export function esc(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

async function parseJson(res) {
  const txt = await res.text();
  try {
    return JSON.parse(txt);
  } catch {
    throw new Error(`HTTP ${res.status}: ${txt.replace(/<[^>]+>/g, ' ').trim().slice(0, 160)}`);
  }
}

export async function request(url, { method = 'GET', body = null, headers = {} } = {}) {
  const init = {
    method,
    cache: 'no-store',
    credentials: 'same-origin',
    headers: { ...headers },
  };
  if (method !== 'GET' && body !== null) {
    init.headers['Content-Type'] = 'application/json';
    if (_csrf) init.headers['X-CSRF-Token'] = _csrf;
    init.body = JSON.stringify(body);
  }
  const res = await fetch(url, init);
  const data = await parseJson(res);
  if (data.csrf) _csrf = data.csrf;
  if (!res.ok || data.ok === false) {
    throw new Error(data.error || `Request fehlgeschlagen (HTTP ${res.status})`);
  }
  return data;
}

export async function api(action, payload = null, { app = '', method = null } = {}) {
  const httpMethod = method || (payload ? 'POST' : 'GET');
  const params = new URLSearchParams();
  if (app) params.set('app', app);
  if (httpMethod === 'GET' && action) params.set('action', action);

  if (httpMethod === 'GET' && payload && typeof payload === 'object') {
    for (const [k, v] of Object.entries(payload)) {
      if (v !== undefined && v !== null) params.set(k, String(v));
    }
  }

  const url = `/api/app.php${params.toString() ? '?' + params.toString() : ''}`;
  if (httpMethod === 'GET') {
    return request(url, { method: 'GET' });
  }
  return request(url, {
    method: httpMethod,
    body: { action, ...(payload || {}), csrf: _csrf },
  });
}

export async function auth() {
  return api('engine_info', null, { method: 'GET' });
}

export async function login(email, password, totp = undefined) {
  return request('/api/v1/auth/login', {
    method: 'POST',
    body: { email, password, ...(totp ? { totp } : {}) },
  });
}

export async function logout() {
  return request('/api/v1/auth/logout', { method: 'POST', body: {} });
}

export const store = {
  list: (ns) => api('store_list', { ns }, { method: 'GET' }),
  query: (ns, opts = {}) => api('store_query', { ns, ...opts }, { method: 'GET' }),
  get: (ns, key) => api('store_get', { ns, key }, { method: 'GET' }),
  put: (ns, key, data) => api('store_put', { ns, key, data }, { method: 'POST' }),
  patch: (ns, key, patch) => api('store_patch', { ns, key, patch }, { method: 'POST' }),
  remove: (ns, key) => api('store_delete', { ns, key }, { method: 'POST' }),
  namespaces: () => api('store_namespaces', null, { method: 'GET' }),
};

export const redirects = {
  list: () => request('/api/v1/redirects'),
  save: (rule) => request('/api/v1/redirects', { method: 'POST', body: rule }),
};

export const webhooks = {
  list: () => request('/api/v1/webhooks'),
  create: (cfg) => request('/api/v1/webhooks', { method: 'POST', body: cfg }),
};

export function subscribeEvents(onEvent) {
  const es = new EventSource('/api/v1/events/stream', { withCredentials: true });
  es.onmessage = (e) => {
    try {
      onEvent(JSON.parse(e.data));
    } catch {
      onEvent({ raw: e.data });
    }
  };
  return () => es.close();
}

export function createStore(initial = {}) {
  let state = { ...initial };
  const listeners = new Set();
  return {
    get: () => state,
    set: (patch) => {
      state = { ...state, ...(typeof patch === 'function' ? patch(state) : patch) };
      listeners.forEach((fn) => fn(state));
    },
    subscribe: (fn) => {
      listeners.add(fn);
      return () => listeners.delete(fn);
    },
  };
}

export function createEvents() {
  const map = new Map();
  return {
    on: (ev, fn) => {
      if (!map.has(ev)) map.set(ev, new Set());
      map.get(ev).add(fn);
      return () => map.get(ev)?.delete(fn);
    },
    emit: (ev, payload) => map.get(ev)?.forEach((fn) => fn(payload)),
  };
}

export function createRouter() {
  const routes = [];
  const resolve = () => {
    const hash = location.hash.replace(/^#/, '') || '/';
    const hit = routes.find((r) => r.path === hash) || routes.find((r) => r.path === '*');
    if (hit) hit.handler({ path: hash });
  };
  return {
    add: (path, handler) => routes.push({ path, handler }),
    start: () => {
      window.addEventListener('hashchange', resolve);
      resolve();
    },
  };
}

export function toast(message, type = 'info') {
  const el = document.createElement('div');
  el.textContent = message;
  Object.assign(el.style, {
    position: 'fixed',
    right: '1rem',
    bottom: '1rem',
    zIndex: '99999',
    padding: '0.65rem 1rem',
    borderRadius: '10px',
    fontSize: '13px',
    fontWeight: '600',
    color: '#fff',
    background: type === 'error' ? '#dc2626' : type === 'success' ? '#16a34a' : '#18181b',
    border: '1px solid rgba(255,255,255,0.16)',
    boxShadow: '0 10px 30px rgba(0,0,0,0.45)',
  });
  document.body.appendChild(el);
  setTimeout(() => el.remove(), 3200);
}

export function hotkey(combo, handler) {
  const parts = combo.toLowerCase().split('+');
  const key = parts.pop();
  const needMod = parts.includes('mod');
  const listener = (e) => {
    if (needMod && !(e.metaKey || e.ctrlKey)) return;
    if (e.key.toLowerCase() === key) {
      e.preventDefault();
      handler(e);
    }
  };
  window.addEventListener('keydown', listener);
  return () => window.removeEventListener('keydown', listener);
}

export const ui = { toast };
export const gsEngine = {
  api,
  request,
  auth,
  login,
  logout,
  store,
  redirects,
  webhooks,
  subscribeEvents,
  createStore,
  createEvents,
  createRouter,
  hotkey,
  toast,
  ui,
  esc,
};
export const warp = gsEngine;
export default gsEngine;
