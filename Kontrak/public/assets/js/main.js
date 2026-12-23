// VAN DAMIK KONTRAK — app shell for Owner and Admin, navigation and routes.
// Menus only follow permissions for convenience; every permission is enforced again by the API.
import { html, render, useState, useEffect, boot, session, can, useRoute, match, ApiError } from './lib.js';
import { Icon, Sheet, Toasts, StatePage, DevBanner, Empty, NetBanner, PortalLinks } from './ui.js';
import { Home, List, Detail } from './pages/contracts.js';
import { Wizard } from './pages/wizard.js';
import { Templates, TemplateEditor } from './pages/templates.js';
import { Settings, Outlets, OutletForm, ActivityPage } from './pages/settings.js';
import { PreviewPage } from './pages/preview.js';

const LOGO = 'assets/logo.png';
const starts = (x) => (p) => p === x || p.startsWith(x + '/');

const NAV = [
  { href: '#/', label: 'Ringkasan', icon: 'home', match: (p) => p === '/', bottom: true },
  { href: '#/kontrak', label: 'Kontrak', icon: 'file', match: starts('/kontrak'), bottom: true },
  { href: '#/cabang', label: 'Cabang', icon: 'store', match: starts('/cabang'), bottom: true },
  { href: '#/template', label: 'Template', icon: 'layers', match: starts('/template') },
  { href: '#/pengaturan', label: 'Pengaturan', icon: 'sliders', match: starts('/pengaturan') },
  { href: '#/riwayat', label: 'Riwayat', icon: 'clock', match: starts('/riwayat'), show: () => can('audit.view') },
];

const ROUTES = [
  ['/', Home], ['/kontrak', List], ['/kontrak/baru', Wizard], ['/kontrak/:id', Detail], ['/kontrak/:id/ubah', Wizard],
  ['/cabang', Outlets], ['/cabang/:id', OutletForm], ['/template', Templates], ['/template/baru', TemplateEditor, () => can('settings.manage')], ['/template/:id', TemplateEditor],
  ['/pengaturan', Settings], ['/riwayat', ActivityPage, () => can('audit.view')],
];

function UserCard() {
  const u = session.me.user;
  return html`<div class="row" style="padding:2px 4px 10px"><span class="avatar">${(u.name || '?').slice(0, 1).toUpperCase()}</span><div class="grow"><b class="ellipsis" style="display:block">${u.name}</b><span class="subtle">${u.role.label}</span></div></div>`;
}

function Shell() {
  const route = useRoute();
  const [menu, setMenu] = useState(false);
  const p = route.path;
  useEffect(() => { window.scrollTo(0, 0); }, [p]);
  let page = html`<${Empty} icon="search" title="Halaman tidak ditemukan"><a href="#/">Ke ringkasan</a><//>`;
  for (const [pattern, Comp, allowed] of ROUTES) {
    const params = match(pattern, p);
    if (!params) continue;
    page = !allowed || allowed() ? html`<${Comp} params=${params} query=${route.query} key=${p + '?' + JSON.stringify(route.query)} />`
      : html`<${Empty} icon="lock" title="Halaman ini tidak tersedia untuk Anda">Hubungi Owner jika membutuhkan akses.<//>`;
    break;
  }
  const nav = NAV.filter((n) => !n.show || n.show());
  return html`<${DevBanner} />
  <div class="shell">
    <nav class="sidebar" aria-label="Menu utama">
      <div class="brand"><img src=${LOGO} alt="" width="40" height="40" /><div><b>Kontrak</b><small>Van Damik OS</small></div></div>
      ${nav.map((n) => html`<a href=${n.href} class=${n.match(p) ? 'active' : ''} aria-current=${n.match(p) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <div style="margin-top:auto;padding-top:16px" class="stack-sm"><${UserCard} /><${PortalLinks} sidebar /></div>
    </nav>
    <div class="main">
      <header class="topbar no-print"><img class="logo" src=${LOGO} alt="Van Damik Kontrak" width="34" height="34" /><div class="title grow">Kontrak<small>${session.me.user.name} · ${session.me.user.role.label}</small></div></header>
      <${NetBanner} />
      <main class="content" id="main">${page}</main>
    </div>
  </div>
  <nav class="bottom-nav no-print" aria-label="Navigasi">
    ${nav.filter((n) => n.bottom).map((b) => html`<a href=${b.href} class=${b.match(p) ? 'active' : ''} aria-current=${b.match(p) ? 'page' : undefined}><${Icon} name=${b.icon} /><span>${b.label}</span></a>`)}
    <button type="button" class=${nav.some((n) => !n.bottom && n.match(p)) ? 'active' : ''} onClick=${() => setMenu(true)}><${Icon} name="list" /><span>Menu</span></button>
  </nav>
  ${menu ? html`<${Sheet} title="Menu" onClose=${() => setMenu(false)}><${UserCard} />
    <ul class="list card">${nav.filter((n) => !n.bottom).map((n) => html`<li><a class="list-item" href=${n.href} onClick=${() => setMenu(false)}><${Icon} name=${n.icon} /><span class="grow title">${n.label}</span><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
    <div style="margin-top:14px"><${PortalLinks} /></div><//>` : null}
  <${Toasts} />`;
}

const DENIED = {
  module_forbidden: ['Akses ditolak', 'Anda belum diberi akses ke Kontrak. Minta Owner menambahkannya di Portal.'],
  forbidden: ['Khusus Owner dan Admin', 'Aplikasi Kontrak hanya untuk Owner dan Admin.'],
  module_unavailable: ['Aplikasi belum diaktifkan', 'Owner perlu mengaktifkan aplikasi ini di Portal, menu Pengaturan Modul.'],
  account_inactive: ['Akun dinonaktifkan', 'Akun Anda sedang dinonaktifkan. Hubungi Owner atau Admin.'],
  not_registered: ['Akun belum terdaftar', 'Akun Anda belum terdaftar di Van Damik OS. Hubungi Owner atau Admin.'],
  session_expired: ['Sesi berakhir', 'Mengalihkan ke halaman login Portal…'],
  session_invalid: ['Sesi tidak valid', 'Mengalihkan ke halaman login Portal…'],
  network: ['Tidak ada koneksi', 'Server aplikasi tidak dapat dihubungi. Periksa internet Anda lalu muat ulang.'],
  backend_down: ['Server sedang bermasalah', 'Server aplikasi belum bisa dihubungi. Coba lagi beberapa saat.'],
  database_unavailable: ['Database sedang bermasalah', 'Data belum bisa dibaca. Coba lagi beberapa saat.'],
  portal_unavailable: ['Portal tidak dapat dihubungi', 'Login Van Damik sedang tidak dapat diperiksa. Coba lagi beberapa saat.'],
};

function Root() {
  const [state, setState] = useState({ phase: 'loading' });
  useEffect(() => { boot().then(() => setState({ phase: 'ready' })).catch((error) => setState({ phase: 'error', error })); }, []);
  if (state.phase === 'loading') return html`<div class="boot"><img class="boot-logo" src=${LOGO} alt="" width="80" height="80" /><p>Memuat aplikasi…</p></div>`;
  if (state.phase === 'error') {
    const e = state.error;
    const [title, message] = (e instanceof ApiError && DENIED[e.code]) || ['Aplikasi belum dapat dibuka', e?.message || 'Terjadi kesalahan.'];
    return html`<${StatePage} logo=${LOGO} title=${title} message=${message} error=${e} />`;
  }
  return html`<${Routed} />`;
}

/** The contract preview opens in its own tab without the app's menus, so it reads (and prints) like the document. */
function Routed() {
  const route = useRoute();
  return route.path === '/pratinjau' ? html`<${PreviewPage} query=${route.query} key=${JSON.stringify(route.query)} />` : html`<${Shell} />`;
}

render(html`<${Root} />`, document.getElementById('app'));
