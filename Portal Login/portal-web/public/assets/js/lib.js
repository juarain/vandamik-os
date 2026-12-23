// Van Damik OS Portal (cPanel edition) — core: config, session, API client, router, formatting, toasts.
import { h, render, Fragment, cloneElement } from '../vendor/preact.module.js';
import { useState, useEffect, useRef, useMemo, useCallback, useReducer } from '../vendor/hooks.module.js';
import htm from '../vendor/htm.module.js';

export const html = htm.bind(h);
export { h, render, Fragment, cloneElement, useState, useEffect, useRef, useMemo, useCallback, useReducer };

// ------------------------------------------------------------------ config (injected by index.php, never secret)
export const config = (() => {
  try { return JSON.parse(document.getElementById('vdos-config').textContent); } catch { return {}; }
})();

export const session = { me: null, finishing: false };

export class ApiError extends Error {
  constructor(status, code, message, extra = {}) {
    super(message);
    this.status = status;
    this.code = code;
    this.fields = extra.fields || null;
    this.details = extra;
  }
}

// ------------------------------------------------------------------ session (HttpOnly cookie, set by the API)

/**
 * api('/v1/me', { method, body, query }) → data, or throws ApiError. Same-origin: the API is served at /v1,
 * and the browser sends the session cookie by itself. Page JavaScript never sees the session token.
 */
export async function api(path, { method = 'GET', body, query } = {}) {
  const headers = { Accept: 'application/json' };
  let payload;
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let url = path;
  if (query) {
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries(query)) if (v !== undefined && v !== null && v !== '') q.set(k, v);
    const s = q.toString();
    if (s) url += (url.includes('?') ? '&' : '?') + s;
  }
  let res;
  try {
    res = await fetch(url, { method, headers, body: payload, credentials: 'same-origin' });
  } catch {
    throw new ApiError(0, 'api_unreachable', 'Server tidak dapat dihubungi. Periksa koneksi internet lalu coba lagi.');
  }
  const data = await res.json().catch(() => null);
  if (data?.ok) return data.data;
  const err = data?.error || {};
  // The session ended (signed out elsewhere, deactivated, expired): go back to the sign-in page.
  if (res.status === 401 && session.me && !path.startsWith('/v1/auth/')) { session.me = null; sessionChanged(); }
  if (!data) throw new ApiError(res.status || 502, 'api_bad_response', `Server memberi jawaban yang tidak dikenali (HTTP ${res.status}).`);
  throw new ApiError(res.status, err.code || 'http_' + res.status, err.message || `Terjadi kesalahan (HTTP ${res.status}).`, err);
}

const sessionListeners = new Set();
/** Subscribes to sign-in / sign-out; returns the unsubscribe function. */
export function onSessionChange(fn) {
  sessionListeners.add(fn);
  return () => sessionListeners.delete(fn);
}
export function sessionChanged() {
  sessionListeners.forEach((fn) => fn(session.me));
}

/** Loads (and caches for this page view) the signed-in user's profile, role, capabilities and apps. */
export async function loadMe(force = false) {
  if (session.me && !force) return session.me;
  session.me = await api('/v1/me');
  return session.me;
}

/** Signed in? Answers from /v1/me: a 401 means "not signed in", any other failure is a real problem. */
export async function checkSession() {
  try {
    await loadMe(true);
    return true;
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) { session.me = null; return false; }
    throw e;
  }
}

export async function signOut() {
  try { await api('/v1/auth/logout', { method: 'POST' }); } catch { /* the cookie is removed by the server; never block signing out */ }
  session.me = null;
  sessionChanged();
  navigate('/masuk', { replace: true });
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

// ------------------------------------------------------------------ router (real paths: /masuk, /pengguna/12 …)

const listeners = new Set();
function current() {
  return { path: location.pathname.replace(/\/+$/, '') || '/', query: Object.fromEntries(new URLSearchParams(location.search)) };
}
export function navigate(to, { replace = false } = {}) {
  if (/^https?:\/\//.test(to)) { location.href = to; return; }
  history[replace ? 'replaceState' : 'pushState']({}, '', to);
  listeners.forEach((l) => l(current()));
  window.scrollTo(0, 0);
}
window.addEventListener('popstate', () => listeners.forEach((l) => l(current())));
// Internal links (<a href="/...">) are handled without a full page load.
document.addEventListener('click', (e) => {
  const a = e.target.closest && e.target.closest('a[href]');
  if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || a.target === '_blank' || a.hasAttribute('download')) return;
  const href = a.getAttribute('href');
  if (!href || !href.startsWith('/') || href.startsWith('//') || href.startsWith('/v1/') || href.startsWith('/buka/')) return;
  e.preventDefault();
  navigate(href);
});
export function useRoute() {
  const [route, setRoute] = useState(current());
  useEffect(() => { listeners.add(setRoute); return () => listeners.delete(setRoute); }, []);
  return route;
}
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

/** Only same-site paths are allowed after login (no open redirects). Same rule as the Next.js portal. */
export function safeRedirectPath() {
  const raw = new URLSearchParams(location.search).get('redirect_url');
  if (!raw) return '/dashboard';
  try {
    const target = new URL(raw, location.origin);
    if (target.origin !== location.origin) return '/dashboard';
    if (/^\/(masuk|lupa-password|aktivasi-akun|reset-password|siapkan-owner|keluar)/.test(target.pathname)) return '/dashboard';
    return target.pathname + target.search;
  } catch {
    return '/dashboard';
  }
}

/** After sign-in (the API already set the cookie): load the profile, then go where the user wanted. */
export async function finishSignIn() {
  await loadMe(true);
  session.finishing = true; // this function navigates; the page guard must not do it a second time
  sessionChanged();
  const to = safeRedirectPath();
  if (to.startsWith('/buka/')) location.href = to;
  else navigate(to, { replace: true });
}

// ------------------------------------------------------------------ data hook

export function useApi(path, query, deps = []) {
  const [state, setState] = useState({ data: null, error: null, loading: true });
  const seq = useRef(0);
  const load = useCallback(async () => {
    if (!path) return;
    const n = ++seq.current;
    setState((s) => ({ ...s, loading: true, error: null }));
    try {
      const data = await api(path, { query });
      if (n === seq.current) setState({ data, error: null, loading: false });
    } catch (error) {
      if (n === seq.current) setState({ data: null, error, loading: false });
    }
  }, [path, JSON.stringify(query || {}), ...deps]);
  useEffect(() => { load(); }, [load]);
  return { ...state, reload: load };
}

// ------------------------------------------------------------------ toasts

const toastListeners = new Set();
let toastList = [];
export function toastError(error) {
  toast(error?.message || 'Terjadi kesalahan. Coba lagi.', 'error');
}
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

export function errorFields(e) {
  return e instanceof ApiError && e.fields ? e.fields : {};
}

// ------------------------------------------------------------------ formatting (same rules as the Next.js portal)

const TZ = config.timezone || 'Asia/Makassar';
const dateTimeFormat = new Intl.DateTimeFormat('id-ID', { timeZone: TZ, day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZoneName: 'short' });
const dateFormat = new Intl.DateTimeFormat('id-ID', { timeZone: TZ, day: 'numeric', month: 'short', year: 'numeric' });
const longDateFormat = new Intl.DateTimeFormat('id-ID', { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const relativeFormat = new Intl.RelativeTimeFormat('id-ID', { numeric: 'auto' });

export const formatDateTime = (iso) => (iso ? dateTimeFormat.format(new Date(iso)) : '—');
export const formatDate = (iso) => (iso ? dateFormat.format(new Date(iso)) : '—');
export const formatLongDate = (d) => longDateFormat.format(d);
export function formatRelative(iso) {
  if (!iso) return 'Belum pernah';
  const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
  const abs = Math.abs(seconds);
  if (abs < 60) return 'Baru saja';
  if (abs < 3600) return relativeFormat.format(Math.round(seconds / 60), 'minute');
  if (abs < 86400) return relativeFormat.format(Math.round(seconds / 3600), 'hour');
  if (abs < 86400 * 30) return relativeFormat.format(Math.round(seconds / 86400), 'day');
  return formatDate(iso);
}
export const firstName = (n) => (n || '').trim().split(/\s+/)[0] || n;
export function initials(n) {
  const parts = (n || '').trim().split(/\s+/).filter(Boolean);
  return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() || '?';
}
export const nameFromLabel = (l) => (!l ? 'Sistem' : l.replace(/\s*<[^>]*>\s*$/, '').trim() || l);
