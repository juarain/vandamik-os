// VAN DAMIK STOCK INPUT — app shell, navigation and routes.
// Menus only follow permissions for convenience; every permission is enforced again by the API.
import { html, render, useState, useEffect, boot, session, can, allOutlets, useRoute, match, ApiError } from './lib.js';
import { Icon, Sheet, Toasts, StatePage, DevBanner, Empty, NetBanner, PortalLinks, OutletPicker, ChooseOutlet } from './ui.js';
import { Home } from './pages/home.js';
import { Orders, DeliveryPage } from './pages/deliveries.js';
import { CountPage, CountList, CountReview } from './pages/counts.js';
import { ReportsPage, ReportPage } from './pages/reports.js';
import { ReviewQueue, CheckItems, SettingsPage, ActivityPage } from './pages/manage.js';

const LOGO = 'assets/logo.png';
const reviewer = () => can('stock.review');

const NAV = [
  { href: '#/', label: 'Beranda', icon: 'home', show: () => true, match: (p) => p === '/' },
  { href: '#/periksa', label: 'Periksa', icon: 'clipboard', show: reviewer, match: (p) => p.startsWith('/periksa') || p === '/hitung/riwayat' },
  { href: '#/barang', label: 'Barang Datang', short: 'Barang', icon: 'truck', show: () => true, match: (p) => p.startsWith('/barang') },
  { href: '#/hitung', label: 'Hitung Stok', short: 'Hitung', icon: 'box', show: () => true, match: (p) => p === '/hitung' },
  { href: '#/lapor', label: 'Lapor Stok', short: 'Lapor', icon: 'camera', show: () => true, match: (p) => p === '/lapor' || p.startsWith('/laporan') },
  { group: 'Kelola', href: '#/daftar-hitung', label: 'Daftar Hitung', icon: 'list', show: () => can('items.manage'), match: (p) => p === '/daftar-hitung' },
  { href: '#/pengaturan', label: 'Pengaturan', icon: 'settings', show: () => can('settings.manage'), match: (p) => p === '/pengaturan' },
  { href: '#/aktivitas', label: 'Riwayat', icon: 'file', show: () => can('audit.view'), match: (p) => p === '/aktivitas' },
];

const staff = () => can('stock.input');
const ROUTES = [
  ['/', Home, staff],
  ['/barang', Orders, staff],
  ['/barang/:id', DeliveryPage, staff],
  ['/hitung', (p) => (allOutlets() ? html`<${ChooseOutlet} what="menghitung stok" />` : html`<${CountPage} ...${p} />`), staff],
  ['/hitung/riwayat', CountList, reviewer],
  ['/lapor', ReportsPage, staff],
  ['/laporan/:id', ReportPage, staff],
  ['/periksa', ReviewQueue, reviewer],
  ['/periksa/hitung/:id', CountReview, staff],
  ['/daftar-hitung', (p) => (allOutlets() ? html`<${ChooseOutlet} what="mengatur daftar hitung" />` : html`<${CheckItems} ...${p} />`), () => can('items.manage')],
  ['/pengaturan', (p) => (allOutlets() ? html`<${ChooseOutlet} what="mengubah aturannya" />` : html`<${SettingsPage} ...${p} />`), () => can('settings.manage')],
  ['/aktivitas', ActivityPage, () => can('audit.view')],
];

function UserCard() {
  const u = session.me.user;
  return html`<div class="row" style="padding:2px 4px 10px">
    <span class="avatar">${(u.name || '?').slice(0, 1).toUpperCase()}</span>
    <div class="grow"><b class="ellipsis" style="display:block">${u.name}</b><span class="subtle">${u.role.label}</span></div>
  </div>`;
}

function Shell() {
  const route = useRoute();
  const [menu, setMenu] = useState(false);
  const p = route.path;
  let page = null;
  for (const [pattern, Comp, allowed] of ROUTES) {
    const params = match(pattern, p);
    if (params) {
      page = allowed() ? html`<${Comp} params=${params} query=${route.query} key=${p + '?' + JSON.stringify(route.query)} />`
        : html`<${Empty} icon="lock" title="Halaman ini tidak tersedia untuk Anda">Hubungi Owner atau Admin jika membutuhkan akses.<//>`;
      break;
    }
  }
  if (!page) page = html`<${Empty} icon="search" title="Halaman tidak ditemukan"><a href="#/">Ke beranda</a><//>`;

  const nav = NAV.filter((n) => n.show());
  const bottom = nav.filter((n) => (reviewer() ? ['#/', '#/periksa', '#/barang', '#/hitung'] : ['#/', '#/barang', '#/hitung', '#/lapor']).includes(n.href));
  const hasMore = nav.some((n) => !bottom.includes(n));

  return html`<${DevBanner} />
  <div class="shell">
    <nav class="sidebar" aria-label="Menu utama">
      <div class="brand"><img src=${LOGO} alt="" width="40" height="40" /><div><b>Stock Input</b><small>Van Damik OS</small></div></div>
      ${nav.map((n) => html`${n.group ? html`<div class="group">${n.group}</div>` : null}<a href=${n.href} class=${n.match(p) ? 'active' : ''} aria-current=${n.match(p) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <div style="margin-top:auto;padding-top:16px" class="stack-sm">
        <${UserCard} />
        <${PortalLinks} sidebar />
      </div>
    </nav>
    <div class="main">
      <header class="topbar no-print">
        <img class="logo" src=${LOGO} alt="Van Damik Stock Input" width="34" height="34" />
        <div class="title grow">Stock Input<small>${session.me.user.name} · ${session.me.user.role.label}</small></div>
        <${OutletPicker} />
      </header>
      <${NetBanner} />
      <main class="content" id="main">${page}</main>
    </div>
  </div>
  <nav class="bottom-nav no-print" aria-label="Navigasi">
    ${bottom.map((b) => html`<a href=${b.href} class=${b.match(p) ? 'active' : ''} aria-current=${b.match(p) ? 'page' : undefined}><${Icon} name=${b.icon} /><span>${b.short || b.label}</span></a>`)}
    <button type="button" onClick=${() => setMenu(true)}><${Icon} name=${hasMore ? 'list' : 'grid'} /><span>Menu</span></button>
  </nav>
  ${menu ? html`<${Sheet} title="Menu" onClose=${() => setMenu(false)}>
    <${UserCard} />
    ${hasMore ? html`<ul class="list card">${nav.map((n) => html`<li><a class="list-item" href=${n.href} onClick=${() => setMenu(false)}><${Icon} name=${n.icon} /><span class="grow title">${n.label}</span><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>` : null}
    <div style="margin-top:14px"><${PortalLinks} /></div>
  <//>` : null}
  <${Toasts} />`;
}

const DENIED = {
  module_forbidden: ['Akses ditolak', 'Anda belum diberi akses ke Stock Input. Minta Owner menambahkannya di Portal.'],
  module_unavailable: ['Aplikasi belum diaktifkan', 'Owner perlu mengaktifkan aplikasi ini di Portal → Pengaturan Modul.'],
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
  useEffect(() => {
    boot().then(() => setState({ phase: 'ready' })).catch((error) => setState({ phase: 'error', error }));
  }, []);
  if (state.phase === 'loading') {
    return html`<div class="boot"><img class="boot-logo" src=${LOGO} alt="" width="80" height="80" /><p>Memuat aplikasi…</p></div>`;
  }
  if (state.phase === 'error') {
    const e = state.error;
    const [title, message] = (e instanceof ApiError && DENIED[e.code]) || ['Aplikasi belum dapat dibuka', e?.message || 'Terjadi kesalahan.'];
    return html`<${StatePage} logo=${LOGO} title=${title} message=${message} error=${e} />`;
  }
  return html`<${Shell} />`;
}

render(html`<${Root} />`, document.getElementById('app'));
