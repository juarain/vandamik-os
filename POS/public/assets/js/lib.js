// Core helpers: rendering, API client (Portal session cookie), hash router, formatting, toasts.
import { h, render, Fragment, cloneElement } from '../vendor/preact.module.js';
import { useState, useEffect, useRef, useMemo, useCallback, useReducer } from '../vendor/hooks.module.js';
import htm from '../vendor/htm.module.js';

export const html = htm.bind(h);
export { h, render, Fragment, cloneElement, useState, useEffect, useRef, useMemo, useCallback, useReducer };

// ------------------------------------------------------------------ session

export const session = { config: null, me: null, devUser: null, device: null };

const RETURN_KEY = 'vdos-return-hash';

function storage(fn) {
  try { return fn(window.localStorage); } catch { return null; }
}

// ------------------------------------------------------------------ outlet (cabang)

// One cookie for all Van Damik apps, so the choice is kept when switching apps. It only says what the user
// wants to see: the server checks on every request whether this user may use that outlet.
const OUTLET_KEY = 'vdos_outlet';
function wantedOutlet() {
  const m = typeof document === 'undefined' ? null : document.cookie.match(/(?:^|; )vdos_outlet=([0-9]+|all)/);
  return m ? m[1] : null;
}
function rememberOutlet(value) {
  const host = location.hostname;
  const domain = /^[0-9.]+$|^localhost$/.test(host) ? '' : '; domain=.' + host.split('.').slice(1).join('.');
  document.cookie = `${OUTLET_KEY}=${value ?? ''}; path=/; max-age=${value ? 31536000 : 0}; samesite=lax${domain}${location.protocol === 'https:' ? '; secure' : ''}`;
}
/** The outlet on the screen now, from the server: { current, all, items, timezone, today, … } */
export const outlet = () => session.me?.outlet || null;
/** True while several outlets are shown together: rows then say which outlet they belong to. */
export const allOutlets = () => !!outlet()?.all;
/** Switches to another outlet ("all" = every outlet) and starts again from the first page. */
export function chooseOutlet(value) {
  rememberOutlet(value);
  history.replaceState(null, '', location.pathname + '#/');
  location.reload();
}

export class ApiError extends Error {
  constructor(status, code, message, extra = {}) {
    super(message);
    this.status = status;
    this.code = code;
    this.fields = extra.fields || null;
    this.details = extra;
  }
}

/** Sends the user to the Portal to sign in, then back here via the Portal's /buka/<module> launcher. */
export function goToPortalLogin() {
  const c = session.config;
  storage((s) => s.setItem(RETURN_KEY, location.hash || ''));
  if (!c || !c.portal_url) {
    throw new ApiError(503, 'portal_not_configured', 'Alamat Portal belum diatur (PORTAL_URL).');
  }
  location.href = `${c.portal_url}/masuk?redirect_url=${encodeURIComponent('/buka/' + c.module_key)}`;
}

export function portalHome() {
  return session.config?.portal_url ? session.config.portal_url + '/dashboard' : '/';
}

/** Boot sequence: public config → /me (the Portal session cookie is sent by the browser). No session → Portal login. */
export async function boot() {
  let res;
  try {
    res = await fetch('api/config', { headers: { Accept: 'application/json' }, cache: 'no-store' });
  } catch {
    throw new ApiError(0, 'network', 'Server aplikasi tidak dapat dihubungi. Periksa internet lalu coba lagi.');
  }
  const body = await res.json().catch(() => null);
  if (!body?.ok) {
    throw new ApiError(res.status, res.status >= 500 ? 'backend_down' : 'config_failed', 'Server aplikasi belum siap (HTTP ' + res.status + '). Coba lagi beberapa saat.');
  }
  session.config = body.data;
  if (body.data.server_time) syncClock(body.data.server_time);

  if (session.config.dev_auth) {
    session.devUser = storage((s) => s.getItem('vdos-dev-user')) || 'owner';
  }

  let me;
  try {
    me = await api('me');
  } catch (e) {
    if (e.status === 401 && !session.config.dev_auth) {
      goToPortalLogin();
      return new Promise(() => {}); // navigating away
    }
    throw e;
  }
  session.me = me;
  // Someone with open work is kept at that outlet: remember what the server decided.
  const want = wantedOutlet();
  if (want && me.outlet && !me.outlet.all && me.outlet.current && String(me.outlet.current.id) !== want) {
    rememberOutlet(me.outlet.current.id);
    if (want !== 'all' && me.outlet.items.length > 1) setTimeout(() => toast(`Anda masih bertugas di cabang ${me.outlet.current.name}.`), 400);
  }
  const back = storage((s) => s.getItem(RETURN_KEY));
  if (back) {
    storage((s) => s.removeItem(RETURN_KEY));
    if (!location.hash || location.hash === '#/' ) location.hash = back;
  }
  return me;
}

export function setDevUser(key) {
  storage((s) => s.setItem('vdos-dev-user', key));
  location.reload();
}

export function can(cap) {
  return !!session.me?.user?.capabilities?.includes(cap);
}

async function authHeaders() {
  const want = wantedOutlet();
  return { ...(session.config?.dev_auth ? { 'X-Dev-User': session.devUser || 'owner' } : {}), ...(want ? { 'X-Outlet': want } : {}), ...(session.device ? { 'X-Device': session.device } : {}) };
}

const STALL_MS = 60000;
/** Like fetch, but reports how much was sent (fetch cannot). A connection that stands still for a minute counts as lost. */
function sendWithProgress(url, { method, headers, body, onProgress, signal }) {
  return new Promise((resolve, reject) => {
    const x = new XMLHttpRequest();
    let stall = null;
    const watch = () => { clearTimeout(stall); stall = setTimeout(() => x.abort(), STALL_MS); };
    const lost = () => { clearTimeout(stall); reject(new Error('network')); };
    x.open(method, url);
    for (const [k, v] of Object.entries(headers)) x.setRequestHeader(k, v);
    x.upload.onprogress = (e) => { watch(); if (e.lengthComputable) onProgress?.(e.loaded / e.total); };
    x.onload = () => { clearTimeout(stall); resolve(new Response(x.responseText || null, { status: x.status })); };
    x.onerror = lost;
    x.onabort = lost;
    if (signal) { if (signal.aborted) { lost(); return; } signal.addEventListener('abort', () => x.abort()); }
    watch();
    x.send(body);
  });
}

/**
 * api('purchases', { method: 'POST', body }) → data, or throws ApiError.
 * Pass form: FormData for uploads, raw: true to get the Response (downloads).
 * onProgress(0…1) and signal (AbortSignal) are for photo uploads.
 */
export async function api(path, { method = 'GET', body, form, raw = false, query, onProgress, signal } = {}) {
  const headers = { Accept: 'application/json', ...(await authHeaders()) };
  let payload;
  if (form) payload = form;
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let url = 'api/' + path.replace(/^\//, '');
  if (query) {
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries(query)) if (v !== undefined && v !== null && v !== '') q.set(k, v);
    const s = q.toString();
    if (s) url += (url.includes('?') ? '&' : '?') + s;
  }

  let res;
  try {
    res = onProgress ? await sendWithProgress(url, { method, headers, body: payload, onProgress, signal })
      : await fetch(url, { method, headers, body: payload, credentials: 'same-origin', signal });
  } catch {
    if (signal?.aborted) throw new ApiError(0, 'aborted', 'Dibatalkan.');
    setNet({ server: navigator.onLine === false ? 'offline' : 'unreachable' });
    throw new ApiError(0, 'network', navigator.onLine === false
      ? 'Internet terputus. Data yang belum terkirim tidak hilang — kirim ulang setelah internet kembali.'
      : 'Server tidak dapat dihubungi. Periksa internet lalu coba lagi.');
  }
  if (method !== 'GET') dataCache.clear(); // anything written may change any list: never show an old one
  if (raw && res.ok) { setNet({ server: 'ok' }); return res; }

  const data = await res.json().catch(() => null);
  // 502/503/504 without our JSON = hosting/proxy problem; 503 with our JSON = database/Portal down.
  setNet({ server: res.status >= 502 && res.status <= 504 ? 'down' : 'ok' });
  if (data?.ok) return data.data;
  if (!data && res.status >= 500) {
    throw new ApiError(res.status, 'backend_down', 'Server sedang bermasalah (HTTP ' + res.status + '). Coba lagi beberapa saat.');
  }
  const err = data?.error || {};
  if (err.code === 'outlet_forbidden' && wantedOutlet()) {
    // The remembered outlet is no longer theirs (or belonged to another account on this device).
    rememberOutlet(null);
    if (session.me) { location.reload(); return new Promise(() => {}); }
    return api(path, { method, body, form, raw, query, onProgress, signal });
  }
  if (res.status === 401 && session.me) {
    setTimeout(goToPortalLogin, 1200);
  }
  throw new ApiError(res.status, err.code || 'http_' + res.status, err.message || `Terjadi kesalahan (HTTP ${res.status}).`, err);
}

/** Downloads a file from the API (Excel export, receipt photo) using the session token. */
export async function download(path, query, fallbackName) {
  const res = await api(path, { raw: true, query });
  const blob = await res.blob();
  const cd = res.headers.get('Content-Disposition') || '';
  const name = (cd.match(/filename="([^"]+)"/) || [])[1] || fallbackName;
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 2000);
}

export async function blobUrl(path) {
  const res = await api(path, { raw: true });
  return URL.createObjectURL(await res.blob());
}

/** Idempotency key for one user action (a double tap sends the same key). */
export function uid() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
}

// ------------------------------------------------------------------ connection status (internet / server)

const netState = { online: typeof navigator === 'undefined' ? true : navigator.onLine !== false, server: 'ok' };
const netListeners = new Set();
function setNet(patch) {
  const next = { ...netState, ...patch };
  if (next.online === netState.online && next.server === netState.server) return;
  Object.assign(netState, next);
  netListeners.forEach((l) => l({ ...netState }));
}
if (typeof window !== 'undefined') {
  window.addEventListener('online', () => { setNet({ online: true }); pingServer(); });
  window.addEventListener('offline', () => setNet({ online: false, server: 'offline' }));
}
/** { online, server: 'ok'|'offline'|'unreachable'|'down' } — re-renders when it changes. */
export function useNet() {
  const [n, setN] = useState({ ...netState });
  useEffect(() => { netListeners.add(setN); setN({ ...netState }); return () => netListeners.delete(setN); }, []);
  return n;
}
/** Asks the server again (after "Coba lagi" in the connection banner). */
export async function pingServer() {
  try {
    const r = await fetch('api/health', { headers: { Accept: 'application/json' }, cache: 'no-store' });
    setNet({ online: true, server: r.ok ? 'ok' : 'down' });
  } catch {
    setNet({ server: navigator.onLine === false ? 'offline' : 'unreachable' });
  }
}

// ------------------------------------------------------------------ server clock

let clockOffset = 0;
/** Remembers the difference between the server clock and this device (attendance uses server time). */
export function syncClock(serverUtc) {
  const d = parseUtc(serverUtc);
  if (d) clockOffset = d.getTime() - Date.now();
}
export function serverNow() {
  return new Date(Date.now() + clockOffset);
}

// ------------------------------------------------------------------ photos

/**
 * Shrinks a camera photo before upload (max 1600 px, JPEG): faster on mobile data and within upload
 * limits. Falls back to the original file if the browser cannot decode it.
 */
export async function compressImage(file, maxSide = 1600, quality = 0.82) {
  if (!file || !/^image\//.test(file.type)) return file;
  try {
    const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const scale = Math.min(1, maxSide / Math.max(bmp.width, bmp.height));
    if (scale === 1 && file.size < 900 * 1024) return file;
    const c = document.createElement('canvas');
    c.width = Math.round(bmp.width * scale);
    c.height = Math.round(bmp.height * scale);
    c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
    const blob = await new Promise((res) => c.toBlob(res, 'image/jpeg', quality));
    return blob ? new File([blob], 'foto.jpg', { type: 'image/jpeg' }) : file;
  } catch {
    return file;
  }
}

/** Photos sent from this device: shown from memory instead of downloading them again. */
const sentPhotos = new Map();
export function localPhoto(src, url) {
  if (url) {
    sentPhotos.set(src, url);
    if (sentPhotos.size > 60) { const [k, u] = sentPhotos.entries().next().value; sentPhotos.delete(k); URL.revokeObjectURL(u); }
  }
  return sentPhotos.get(src) || null;
}

// ------------------------------------------------------------------ data hook

/** Last answers of this visit. Going back to a page shows them at once (no skeleton) while it refreshes. */
const dataCache = new Map();
const CACHE_MS = 30000;
const cacheKey = (path, query) => path + '|' + JSON.stringify(query || {});

/**
 * const { data, error, loading, reload } = useApi('stock', { search })
 * The old content stays on screen while new data loads. A short connection problem during a refresh
 * keeps the content too (the connection banner tells the user), so nothing typed on the page is lost.
 */
export function useApi(path, query, deps = []) {
  const key = path ? cacheKey(path, query) : '';
  const [state, setState] = useState(() => {
    const hit = key ? dataCache.get(key) : null;
    return hit && Date.now() - hit.at < CACHE_MS ? { data: hit.data, error: null, loading: true, key } : { data: null, error: null, loading: true, key: null };
  });
  const seq = useRef(0);
  const load = useCallback(async () => {
    if (!path) return;
    const n = ++seq.current;
    setState((s) => ({ ...s, loading: true, error: null }));
    try {
      const data = await api(path, { query });
      dataCache.set(key, { data, at: Date.now() });
      if (dataCache.size > 60) dataCache.delete(dataCache.keys().next().value);
      if (n === seq.current) setState({ data, error: null, loading: false, key });
    } catch (error) {
      const offline = error.status === 0 || error.status >= 502;
      if (n === seq.current) setState((s) => (offline && s.data && s.key === key ? { ...s, loading: false } : { data: null, error, loading: false, key: null }));
    }
  }, [key, ...deps]);
  useEffect(() => { load(); }, [load]);
  return { data: state.data, error: state.error, loading: state.loading, reload: load };
}

/** True while the screen matches the media query, e.g. useMedia('(max-width: 719px)'). */
export function useMedia(query) {
  const [on, setOn] = useState(() => window.matchMedia(query).matches);
  useEffect(() => {
    const m = window.matchMedia(query);
    const f = () => setOn(m.matches);
    f();
    m.addEventListener('change', f);
    return () => m.removeEventListener('change', f);
  }, [query]);
  return on;
}
export const PHONE = '(max-width: 719px)';

// ------------------------------------------------------------------ phone "Back" closes the open layer

const layers = [];
let layerSeq = 0;
let ignorePop = 0;
if (typeof window !== 'undefined') {
  window.addEventListener('popstate', () => {
    if (ignorePop > 0) { ignorePop -= 1; return; }
    const top = layers[layers.length - 1];
    if (top && history.state?.layer !== top.id) top.back();
  });
}
/**
 * While a sheet, the camera or the crop screen is open, the phone's Back button closes that layer
 * instead of leaving the page (so a half-filled form is not lost by accident).
 * onBack() returns false to stay open (e.g. to ask "isian belum disimpan" first).
 */
export function useBackClose(onBack) {
  const cb = useRef(onBack);
  cb.current = onBack;
  useEffect(() => {
    layerSeq += 1;
    const layer = { id: 'L' + layerSeq };
    const push = () => history.pushState({ layer: layer.id }, '');
    layer.back = () => { if (cb.current?.() === false) push(); };
    layers.push(layer);
    push();
    return () => {
      const i = layers.indexOf(layer);
      if (i >= 0) layers.splice(i, 1);
      // Remove our own history entry, unless the page already moved on.
      setTimeout(() => { if (history.state?.layer === layer.id) { ignorePop += 1; history.back(); } }, 0);
    };
  }, []);
}

// ------------------------------------------------------------------ router (hash based: #/stok/12?x=1)

function parseHash() {
  const raw = location.hash.replace(/^#/, '') || '/';
  const [path, qs] = raw.split('?');
  return { path: path || '/', query: Object.fromEntries(new URLSearchParams(qs || '')) };
}

export function useRoute() {
  const [route, setRoute] = useState(parseHash());
  useEffect(() => {
    const on = () => { setRoute(parseHash()); window.scrollTo(0, 0); };
    window.addEventListener('hashchange', on);
    // The hash may have changed before this listener existed (e.g. a redirect right after the first render).
    setRoute(parseHash());
    return () => window.removeEventListener('hashchange', on);
  }, []);
  return route;
}

export function navigate(path) {
  location.hash = path;
}

/** Matches "/beli/:id" against "/beli/12" → { id: "12" } or null. */
export function match(pattern, path) {
  const p = pattern.split('/');
  const a = path.split('/');
  if (p.length !== a.length) return null;
  const params = {};
  for (let i = 0; i < p.length; i++) {
    if (p[i].startsWith(':')) params[p[i].slice(1)] = decodeURIComponent(a[i]);
    else if (p[i] !== a[i]) return null;
  }
  return params;
}

// ------------------------------------------------------------------ toasts

const toastListeners = new Set();
let toastList = [];
export function toast(message, kind = 'info') {
  const id = Math.random();
  toastList = [...toastList, { id, message, kind }];
  toastListeners.forEach((l) => l(toastList));
  setTimeout(() => {
    toastList = toastList.filter((t) => t.id !== id);
    toastListeners.forEach((l) => l(toastList));
  }, kind === 'error' ? 6000 : 3500);
}
export function useToasts() {
  const [list, setList] = useState(toastList);
  useEffect(() => { toastListeners.add(setList); setList(toastList); return () => toastListeners.delete(setList); }, []);
  return list;
}
export function toastError(e) {
  toast(e?.message || 'Terjadi kesalahan.', 'error');
}

// ------------------------------------------------------------------ formatting (Indonesia)

/** Timezone of the outlet on the screen. */
export const outletTz = () => session.me?.outlet?.timezone || session.config?.timezone || 'Asia/Makassar';

/** Rp15.000 — money values arrive as strings like "15000.00". */
export function rupiah(value) {
  const n = Number(value || 0);
  const neg = n < 0;
  const s = Math.round(Math.abs(n)).toLocaleString('id-ID');
  return (neg ? '−Rp' : 'Rp') + s;
}

/** 1.234,5 — quantities are exact decimal strings; never rounded beyond 4 decimals. */
export function qty(value) {
  if (value === null || value === undefined || value === '') return '—';
  const str = String(value);
  const neg = str.startsWith('-');
  const [int, frac] = str.replace('-', '').split('.');
  const grouped = Number(int).toLocaleString('id-ID');
  const f = (frac || '').replace(/0+$/, '');
  return (neg ? '−' : '') + grouped + (f ? ',' + f : '');
}

export function signedQty(value) {
  const s = String(value);
  return s.startsWith('-') ? qty(s) : '+' + qty(s);
}

/** Database datetimes are UTC "YYYY-MM-DD HH:MM:SS". */
export function parseUtc(dt) {
  if (!dt) return null;
  return new Date(dt.replace(' ', 'T') + (dt.length <= 19 ? 'Z' : ''));
}

export function dateTime(dt) {
  const d = parseUtc(dt);
  if (!d) return '—';
  return d.toLocaleString('id-ID', { timeZone: outletTz(), day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

export function timeOnly(dt) {
  const d = parseUtc(dt);
  return d ? d.toLocaleTimeString('id-ID', { timeZone: outletTz(), hour: '2-digit', minute: '2-digit' }) : '—';
}

/** "2026-11-05" (a local business date) → "5 Nov 2026". */
export function dateOnly(d) {
  if (!d) return '—';
  const [y, m, day] = d.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, day, 12)).toLocaleDateString('id-ID', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' });
}

/** Today's BUSINESS date of the outlet: until the cutoff (02:00 by default) it is still yesterday. */
export function todayLocal() {
  const [hh, mm] = (session.me?.outlet?.day_cutoff || '00:00').split(':').map(Number);
  return new Date(serverNow().getTime() - (hh * 60 + mm) * 60000).toLocaleDateString('en-CA', { timeZone: outletTz() });
}

export function addDays(dateStr, days) {
  const [y, m, d] = dateStr.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d + days, 12));
  return dt.toISOString().slice(0, 10);
}

export function relative(dt) {
  const d = parseUtc(dt);
  if (!d) return '—';
  const s = Math.round((Date.now() - d.getTime()) / 1000);
  if (s < 60) return 'baru saja';
  if (s < 3600) return Math.floor(s / 60) + ' menit lalu';
  if (s < 86400) return Math.floor(s / 3600) + ' jam lalu';
  if (s < 86400 * 7) return Math.floor(s / 86400) + ' hari lalu';
  return dateTime(dt);
}

/** Accepts "0,25", "0.25", "1.000" (thousands), returns a JS-free decimal string or null. */
export function normalizeDecimal(input) {
  if (input === null || input === undefined) return null;
  let s = String(input).trim().replace(/\s/g, '');
  if (s === '') return null;
  if (s.includes(',') && s.includes('.')) s = s.replace(/\./g, '').replace(',', '.');
  else if (s.includes(',')) s = s.replace(',', '.');
  return /^-?\d*\.?\d+$/.test(s) ? s : null;
}

/** Small exact decimal helpers for live previews (the server recalculates authoritatively). */
const SCALE = 10000n;
function toBig(v) {
  const s = normalizeDecimal(v);
  if (s === null) return null;
  const neg = s.startsWith('-');
  const [i, f = ''] = s.replace('-', '').split('.');
  const big = BigInt(i || '0') * SCALE + BigInt((f + '0000').slice(0, 4));
  return neg ? -big : big;
}
function fromBig(b, scale = 4) {
  const neg = b < 0n;
  const abs = neg ? -b : b;
  const i = abs / SCALE;
  const f = (abs % SCALE).toString().padStart(4, '0').slice(0, scale);
  return (neg ? '-' : '') + i.toString() + (scale ? '.' + f : '');
}
export const dec = {
  mul(a, b, scale = 4) {
    const x = toBig(a); const y = toBig(b);
    if (x === null || y === null) return null;
    const p = x * y; // scale 8
    const half = p >= 0n ? SCALE / 2n : -SCALE / 2n;
    return fromBig((p + half) / SCALE, scale);
  },
  /** a ÷ b, rounded to "scale" decimals (null when b is 0). */
  div(a, b, scale = 2) {
    const x = toBig(a); const y = toBig(b);
    if (x === null || y === null || y === 0n) return null;
    const unit = 10n ** BigInt(4 - scale);
    const q = (x * SCALE * 2n + y * unit) / (y * unit * 2n);
    return fromBig(q * unit, scale);
  },
  add(a, b) { const x = toBig(a) ?? 0n; const y = toBig(b) ?? 0n; return fromBig(x + y); },
  sub(a, b) { const x = toBig(a) ?? 0n; const y = toBig(b) ?? 0n; return fromBig(x - y); },
  cmp(a, b) { const x = toBig(a) ?? 0n; const y = toBig(b) ?? 0n; return x === y ? 0 : x > y ? 1 : -1; },
  pos(a) { const x = toBig(a); return x !== null && x > 0n; },
};

export function errorFields(e) {
  return e instanceof ApiError && e.fields ? e.fields : {};
}
