// Van Damik OS Portal (cPanel edition) — shell, guard and routes.
// Every private page needs a session (HttpOnly cookie set by the API), every permission is
// decided by the PHP API, and /buka/<app> re-checks access before redirecting.
import { html, render, useState, useEffect, useRef, checkSession, onSessionChange, session, useRoute, match, navigate, safeRedirectPath, signOut } from './lib.js';
import { Icon, Toasts, Avatar, Sheet, Button } from './ui.js';
import { SignInPage, ForgotPasswordPage, ActivatePage, ResetPasswordPage, SetupOwnerPage } from './pages/auth.js';
import { Dashboard, Launcher, AccessProblem, NoPermission } from './pages/dashboard.js';
import { UserList, InviteUser, UserDetail } from './pages/users.js';
import { OutletsPage } from './pages/outlets.js';
import { ModulesPage, LogPage, ProfilePage } from './pages/settings.js';

const LOGO = '/assets/logo.png';
const PUBLIC_PAGES = {
  '/masuk': SignInPage,
  '/lupa-password': ForgotPasswordPage,
  '/aktivasi-akun': ActivatePage,
  '/reset-password': ResetPasswordPage,
  '/siapkan-owner': SetupOwnerPage,
};
const PUBLIC = Object.keys(PUBLIC_PAGES);

function navItems(c) {
  const items = [{ href: '/dashboard', label: 'Aplikasi', icon: 'grid' }];
  if (c?.manage_users) items.push({ href: '/pengguna', label: 'Manajemen Pengguna', icon: 'users' });
  if (c?.manage_users) items.push({ href: '/cabang', label: 'Cabang', icon: 'store' });
  if (c?.manage_users || c?.manage_modules) items.push({ href: '/modul', label: 'Pengaturan Modul', icon: 'settings' });
  if (c?.view_audit_log) items.push({ href: '/log-aktivitas', label: 'Log Aktivitas', icon: 'clock' });
  items.push({ href: '/profil', label: 'Profil Saya', icon: 'user' });
  return items;
}

const ROUTES = [
  ['/dashboard', Dashboard, null],
  ['/buka/:key', Launcher, null],
  ['/pengguna', UserList, 'manage_users'],
  ['/pengguna/undang', InviteUser, 'manage_users'],
  ['/pengguna/:id', UserDetail, 'manage_users'],
  ['/cabang', OutletsPage, 'manage_users'],
  ['/modul', ModulesPage, ['manage_users', 'manage_modules']],
  ['/log-aktivitas', LogPage, 'view_audit_log'],
  ['/profil', ProfilePage, null],
];

function UserMenu({ user }) {
  const [open, setOpen] = useState(false);
  const ref = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => { if (e.key === 'Escape' || (e.type === 'mousedown' && !ref.current?.contains(e.target))) setOpen(false); };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', close); };
  }, [open]);
  return html`<div class="user-menu" ref=${ref}>
    <button type="button" class="user-menu-btn" aria-expanded=${open} aria-haspopup="menu" onClick=${() => setOpen(!open)}>
      <${Avatar} name=${user.full_name} src=${user.avatar_url} size="34" />
      <span class="hide-sm" style="text-align:left;line-height:1.2"><b class="ellipsis" style="display:block;max-width:11rem;font-size:14px">${user.full_name}</b><span class="subtle" style="font-size:12px">${user.role.name}</span></span>
      <${Icon} name="chevD" size="16" /><span class="sr-only">Menu akun</span>
    </button>
    ${open ? html`<div role="menu" class="user-menu-pop">
      <div style="padding:8px 12px"><b class="ellipsis" style="display:block;font-size:14px">${user.full_name}</b><span class="subtle ellipsis" style="display:block">${user.email}</span></div>
      <div class="divider" />
      <a role="menuitem" href="/profil" class="menu-item" onClick=${() => setOpen(false)}><${Icon} name="user" size="20" />Profil Saya</a>
      <button role="menuitem" class="menu-item danger" onClick=${signOut}><${Icon} name="logout" size="20" />Keluar</button>
    </div>` : null}
  </div>`;
}

function Shell({ route }) {
  const me = session.me;
  const [menu, setMenu] = useState(false);
  const caps = me.capabilities;
  let page = null;
  for (const [pattern, Comp, need] of ROUTES) {
    const params = match(pattern, route.path);
    if (params) {
      const ok = !need || (Array.isArray(need) ? need.some((k) => caps[k]) : caps[need]);
      page = ok ? html`<${Comp} params=${params} query=${route.query} key=${route.path + JSON.stringify(route.query)} />` : html`<${NoPermission} />`;
      break;
    }
  }
  if (!page) page = html`<${NoPermission} message="Halaman tidak ditemukan." />`;
  if (route.path.startsWith('/buka/')) return page;
  const items = navItems(caps);
  const active = (href) => route.path === href || (href !== '/dashboard' && route.path.startsWith(href + '/'));
  return html`<div class="shell">
    <nav class="sidebar" aria-label="Navigasi utama">
      <a href="/dashboard" class="brand"><img src=${LOGO} alt="" width="40" height="40" /><div><b style="font-size:16px">Van Damik OS</b></div></a>
      ${items.map((n) => html`<a href=${n.href} class=${active(n.href) ? 'active' : ''} aria-current=${active(n.href) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <p class="subtle" style="margin-top:auto;padding:12px">Van Damik OS</p>
    </nav>
    <div class="main">
      <header class="topbar portal-top">
        ${items.length > 2 ? html`<button type="button" class="btn btn-ghost btn-icon mobile-only" aria-label="Buka menu" onClick=${() => setMenu(true)}><${Icon} name="list" /></button>` : null}
        <a href="/dashboard" class="row mobile-only" style="gap:10px;text-decoration:none;color:inherit"><img src=${LOGO} alt="Van Damik" width="32" height="32" style="border-radius:22%" /><b>Van Damik OS</b></a>
        <div style="margin-left:auto"><${UserMenu} user=${me.user} /></div>
      </header>
      <main class="content portal-content" id="konten">${page}</main>
    </div>
  </div>
  ${menu ? html`<${Sheet} title="Menu" onClose=${() => setMenu(false)}>
    <ul class="list card">${items.map((n) => html`<li><a class="list-item" href=${n.href} onClick=${() => setMenu(false)}><${Icon} name=${n.icon} /><span class="grow title">${n.label}</span><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
    <div style="margin-top:14px"><${Button} block kind="danger" icon="logout" onClick=${signOut}>Keluar<//></div>
  <//>` : null}
  <${Toasts} />`;
}

function Root() {
  const route = useRoute();
  // checking → in | out | error. The API answers whether the session cookie is valid.
  const [auth, setAuth] = useState({ phase: 'checking' });
  const isPublic = PUBLIC.includes(route.path);

  useEffect(() => {
    checkSession().then((ok) => setAuth({ phase: ok ? 'in' : 'out' })).catch((error) => setAuth({ phase: 'error', error }));
    return onSessionChange((me) => setAuth({ phase: me ? 'in' : 'out' }));
  }, []);

  // Guard on every navigation: private pages need a session; signed-in users skip /masuk.
  useEffect(() => {
    if (auth.phase === 'checking') return;
    if (route.path === '/keluar') { signOut(); return; }
    if (auth.phase === 'error') return;
    if (route.path === '/' || route.path === '') { navigate('/dashboard', { replace: true }); return; }
    if (auth.phase === 'out' && !isPublic) {
      const back = route.path + (location.search || '');
      navigate('/masuk' + (back && back !== '/dashboard' ? '?redirect_url=' + encodeURIComponent(back) : ''), { replace: true });
      return;
    }
    if (auth.phase === 'in' && (route.path === '/masuk' || route.path === '/lupa-password')) {
      if (session.finishing) { session.finishing = false; return; }
      const to = safeRedirectPath();
      if (to.startsWith('/buka/')) location.href = to; else navigate(to, { replace: true });
    }
  }, [auth.phase, route.path]);

  if (auth.phase === 'checking' || route.path === '/keluar') return html`<div class="boot"><img class="boot-logo" src=${LOGO} alt="" width="80" height="80" /><p>${route.path === '/keluar' ? 'Keluar…' : 'Memuat…'}</p></div>`;
  if (isPublic) {
    const Page = PUBLIC_PAGES[route.path];
    return html`<${Page} query=${route.query} key=${route.path} /><${Toasts} />`;
  }
  if (auth.phase === 'error') return html`<${AccessProblem} error=${auth.error} />`;
  if (auth.phase === 'out' || !session.me) return html`<div class="boot"><p>Mengalihkan ke halaman masuk…</p></div>`;
  return html`<${Shell} route=${route} />`;
}

render(html`<${Root} />`, document.getElementById('app'));
