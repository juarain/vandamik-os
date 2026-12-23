// VAN DAMIK POS — two areas: POS/KASIR (touchscreen) and BACKOFFICE (mobile-first).
import { html, render, useState, useEffect, boot, session, can, useRoute, match, ApiError } from './lib.js';
import { Icon, Sheet, Toasts, StatePage, DevBanner, Empty, NetBanner, PortalLinks, OutletPicker } from './ui.js';
import { Kasir } from './pages/kasir.js';
import { Products, ProductEditor, Categories, VariantsOverview, AddonGroups, BomOverview } from './pages/bo-menu.js';
import { Dashboard, Transactions, ManualTransaction, Shifts, Reports, StockPage, PaymentMethodsPage, SettingsPage, ResetPage, AuditLog, CashCategoriesPage } from './pages/bo.js';

const LOGO = 'assets/logo.png';

// Short, plain names. Related pages are grouped behind one item (tabs inside the page).
const MENU_PAGES = ['/bo/produk', '/bo/kategori', '/bo/variasi', '/bo/addon', '/bo/bom'];
const NAV = [
  { href: '#/bo', label: 'Dashboard', icon: 'home', cap: 'reports.view', m: (p) => p === '/bo' },
  { href: '#/kasir', label: 'Buka Kasir', icon: 'cart', cap: 'pos.sell', m: () => false },
  { href: '#/bo/produk', label: 'Produk', icon: 'grid', cap: 'catalog.manage', m: (p) => MENU_PAGES.some((x) => p.startsWith(x)) },
  { href: '#/bo/stok', label: 'Stok', icon: 'box', cap: 'stock.view', m: (p) => p === '/bo/stok' },
  { group: 'Penjualan', href: '#/bo/transaksi', label: 'Transaksi', icon: 'receipt', cap: ['transactions.view_all', 'transactions.view_own'], m: (p) => p === '/bo/transaksi' || p === '/bo/manual' },
  { href: '#/bo/shift', label: 'Shift Kasir', icon: 'clock', cap: 'pos.sell', m: (p) => p === '/bo/shift' },
  { href: '#/bo/laporan', label: 'Laporan', icon: 'chart', cap: 'reports.view', m: (p) => p === '/bo/laporan' },
  { group: 'Kelola', href: '#/bo/kas-kategori', label: 'Kategori Kas', icon: 'wallet', cap: 'cash.categories', m: (p) => p === '/bo/kas-kategori' },
  { href: '#/bo/pengaturan', label: 'Pengaturan', icon: 'settings', cap: 'settings.manage', m: (p) => ['/bo/pengaturan', '/bo/pembayaran', '/bo/reset'].includes(p) },
  { href: '#/bo/pembayaran', label: 'Metode Pembayaran', icon: 'wallet', cap: 'reports.view', hideFor: 'settings.manage', m: (p) => p === '/bo/pembayaran' },
  { href: '#/bo/audit', label: 'Log Aktivitas', icon: 'shield', cap: 'audit.view', m: (p) => p === '/bo/audit' },
];
const allowed = (c) => (Array.isArray(c) ? c.some(can) : can(c));
const visible = (n) => allowed(n.cap) && !(n.hideFor && can(n.hideFor));

const ROUTES = [
  ['/bo', Dashboard, ['reports.view', 'catalog.manage', 'transactions.manual', 'settings.manage', 'transactions.view_all']],
  ['/bo/produk', Products, 'catalog.manage'],
  ['/bo/produk/:id', ProductEditor, 'catalog.manage'],
  ['/bo/kategori', Categories, 'catalog.manage'],
  ['/bo/variasi', VariantsOverview, 'catalog.manage'],
  ['/bo/addon', AddonGroups, 'catalog.manage'],
  ['/bo/bom', BomOverview, 'catalog.manage'],
  ['/bo/stok', StockPage, 'stock.view'],
  ['/bo/transaksi', Transactions, ['transactions.view_all', 'transactions.view_own']],
  ['/bo/manual', ManualTransaction, 'transactions.manual'],
  ['/bo/shift', Shifts, 'pos.sell'],
  ['/bo/laporan', Reports, 'reports.view'],
  ['/bo/kas-kategori', CashCategoriesPage, 'cash.categories'],
  ['/bo/pembayaran', PaymentMethodsPage, ['settings.manage', 'reports.view']],
  ['/bo/pengaturan', SettingsPage, 'settings.manage'],
  ['/bo/reset', ResetPage, 'settings.manage'],
  ['/bo/audit', AuditLog, 'audit.view'],
];

/** Backoffice is for whoever manages something. A cashier only has the cashier screen, no "dashboard". */
const canBackoffice = () => ['catalog.manage', 'reports.view', 'transactions.manual', 'settings.manage', 'transactions.view_all'].some(can);

function Backoffice({ route }) {
  const [menu, setMenu] = useState(false);
  const p = route.path;
  let page = null;
  for (const [pattern, Comp, cap] of ROUTES) {
    const params = match(pattern, p);
    if (params) {
      page = allowed(cap) ? html`<${Comp} params=${params} query=${route.query} key=${p} />` : html`<${Empty} icon="lock" title="Halaman ini tidak tersedia untuk Anda">Hubungi Owner jika membutuhkan akses.<//>`;
      break;
    }
  }
  if (!page) page = html`<${Empty} icon="search" title="Halaman tidak ditemukan">Pilih menu lain.<//>`;
  const nav = NAV.filter(visible);
  const u = session.me.user;
  const bottom = [
    can('reports.view') && { href: '#/bo', label: 'Dashboard', icon: 'home', on: p === '/bo' },
    can('pos.sell') && { href: '#/kasir', label: 'Kasir', icon: 'cart', on: false, fab: true },
    can('catalog.manage') && { href: '#/bo/produk', label: 'Produk', icon: 'grid', on: MENU_PAGES.some((x) => p.startsWith(x)) },
    (can('transactions.view_all') || can('transactions.view_own')) && { href: '#/bo/transaksi', label: 'Transaksi', icon: 'receipt', on: p === '/bo/transaksi' },
  ].filter(Boolean);

  return html`<${DevBanner} />
  <div class="shell">
    <nav class="sidebar" aria-label="Menu Backoffice">
      <div class="brand"><img src=${LOGO} alt="" width="36" height="36" /><div><b>Van Damik POS</b><small>Backoffice</small></div></div>
      ${nav.map((n) => html`${n.group ? html`<div class="group">${n.group}</div>` : null}<a href=${n.href} class=${n.m(p) ? 'active' : ''} aria-current=${n.m(p) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <div style="margin-top:auto;padding-top:16px" class="stack-sm">
        <div class="row" style="padding:4px 10px"><div class="grow"><b class="ellipsis" style="display:block">${u.name}</b><span class="subtle">${u.role.label}</span></div></div>
        <${PortalLinks} sidebar />
      </div>
    </nav>
    <div class="main">
      <header class="topbar no-print"><img class="logo" src=${LOGO} alt="Van Damik POS" width="34" height="34" /><div class="title grow">Van Damik POS<small>${u.name} · ${u.role.label}</small></div><${OutletPicker} /></header>
      <${NetBanner} />
      <main class="content">${page}</main>
    </div>
  </div>
  <nav class="bottom-nav no-print" aria-label="Navigasi">
    ${bottom.map((b) => html`<a href=${b.href} class=${(b.on ? 'active ' : '') + (b.fab ? 'fab' : '')}>${b.fab ? html`<span class="fab-dot"><${Icon} name=${b.icon} /></span>` : html`<${Icon} name=${b.icon} />`}<span>${b.label}</span></a>`)}
    <button type="button" onClick=${() => setMenu(true)}><${Icon} name="list" /><span>Menu</span></button>
  </nav>
  ${menu ? html`<${Sheet} title="Menu" onClose=${() => setMenu(false)}>
    <ul class="list card">${nav.map((n) => html`<li><a class="list-item" href=${n.href} onClick=${() => setMenu(false)}><${Icon} name=${n.icon} /><span class="grow title">${n.label}</span><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
    <div style="margin-top:14px"><${PortalLinks} /></div>
  <//>` : null}
  <${Toasts} />`;
}

/** Start page of a role, decided BEFORE the first render (no empty frame, no redirect flash). */
function startHash() {
  return can('pos.sell') ? '#/kasir' : '#/bo';
}

function Shell() {
  const raw = useRoute();
  // "#/" shows the start page at once; the address is corrected without a redirect render.
  const isRoot = raw.path === '/' || raw.path === '' || (raw.path.startsWith('/bo') && !canBackoffice() && can('pos.sell'));
  useEffect(() => { if (isRoot) history.replaceState(null, '', startHash()); }, [isRoot]);
  const route = isRoot ? { path: startHash().slice(1), query: raw.query } : raw;
  const p = route.path;
  if (p === '/kasir') {
    if (!can('pos.sell')) return html`<div class="state-page"><div class="state-card"><${Empty} icon="lock" title="Anda tidak memiliki akses kasir" />${canBackoffice() ? html`<a class="btn btn-primary" href="#/bo">Ke Backoffice</a>` : html`<${PortalLinks} />`}</div></div>`;
    return html`<${DevBanner} /><div class="net-floating"><${NetBanner} /></div><${Kasir} /><${Toasts} />`;
  }
  return html`<${Backoffice} route=${route} />`;
}

const DENIED = {
  module_forbidden: ['Akses ditolak', 'Anda belum diberi akses ke Van Damik POS. Minta Owner atau Admin menambahkannya di Portal.'],
  module_unavailable: ['Aplikasi belum diaktifkan', 'Owner perlu mengaktifkan Van Damik POS di Portal → Pengaturan Modul.'],
  account_inactive: ['Akun dinonaktifkan', 'Akun Anda sedang dinonaktifkan. Hubungi Owner atau Admin.'],
  not_registered: ['Akun belum terdaftar', 'Akun Anda belum terdaftar di Van Damik OS. Hubungi Owner atau Admin.'],
  session_expired: ['Sesi berakhir', 'Mengalihkan ke halaman login Portal…'],
  session_invalid: ['Sesi tidak valid', 'Mengalihkan ke halaman login Portal…'],
  network: ['Tidak ada koneksi', 'Server aplikasi tidak dapat dihubungi. Periksa internet Anda lalu muat ulang.'],
  backend_down: ['Server sedang bermasalah', 'Server aplikasi belum bisa dihubungi. Coba lagi beberapa saat.'],
  database_unavailable: ['Database sedang bermasalah', 'Data belum bisa dibaca. Coba lagi beberapa saat.'],
};

function Root() {
  const [state, setState] = useState({ phase: 'loading' });
  useEffect(() => {
    boot().then(() => {
      const h = location.hash.replace(/^#/, '');
      if (h === '' || h === '/') history.replaceState(null, '', startHash());
      setState({ phase: 'ready' });
    }).catch((error) => setState({ phase: 'error', error }));
  }, []);
  // Exactly the same picture as the HTML shell (index.php) — nothing changes until the app is ready.
  if (state.phase === 'loading') return html`<div class="boot"><img class="boot-logo" src=${LOGO} alt="" width="80" height="80" /><p>Memuat aplikasi…</p></div>`;
  if (state.phase === 'error') {
    const e = state.error;
    const [title, message] = (e instanceof ApiError && DENIED[e.code]) || ['Aplikasi belum dapat dibuka', e?.message || 'Terjadi kesalahan.'];
    return html`<${StatePage} logo=${LOGO} title=${title} message=${message} error=${e} />`;
  }
  return html`<${Shell} />`;
}

render(html`<${Root} />`, document.getElementById('app'));
