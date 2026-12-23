// VAN DAMIK INVENTORY & PURCHASE — app shell, navigation and routes.
import { html, render, useState, useEffect, boot, session, can, allOutlets, useRoute, match, ApiError } from './lib.js';
import { Icon, Sheet, Toasts, StatePage, DevBanner, Empty, NetBanner, PortalLinks, OutletPicker, ChooseOutlet } from './ui.js';
import { Home } from './pages/home.js';
import { PurchaseForm } from './pages/purchase-form.js';
import { PurchaseList, PurchaseDetail } from './pages/purchases.js';
import { RequestOrderList, RequestOrderForm, RequestOrderDetail } from './pages/request-orders.js';
import { StockList, StockDetail } from './pages/stock.js';
import { Items, Suppliers, SupplierPage, Categories, UnitsPage } from './pages/master.js';
import { StockOpname, Reports, AuditLog, SettingsPage } from './pages/admin.js';

const LOGO = 'assets/logo.png';

// Short, plain names. Related pages are grouped (Data Master has tabs inside), so the menu stays small.
const NAV = [
  { href: '#/', label: 'Ringkasan', icon: 'home', cap: 'stock.view', match: (p) => p === '/' },
  { href: '#/ro', label: 'Request Order', icon: 'clipboard', cap: 'purchase.create', match: (p) => p.startsWith('/ro') },
  { href: '#/beli', label: 'Pembelian', icon: 'cart', cap: 'purchase.create', match: (p) => p.startsWith('/beli') || p === '/penerimaan' },
  { href: '#/stok', label: 'Stok Bahan', icon: 'box', cap: 'stock.view', match: (p) => p.startsWith('/stok') },
  { href: '#/penyesuaian', label: 'Stok Opname', icon: 'sliders', cap: 'stock.adjust', match: (p) => p === '/penyesuaian' },
  { group: 'Kelola', href: '#/master/bahan', label: 'Data Master', icon: 'layers', cap: 'master.manage', match: (p) => p.startsWith('/master') && p !== '/master/kategori' },
  { href: '#/master/kategori', label: 'Kategori Bahan', icon: 'tag', cap: 'master.manage', match: (p) => p === '/master/kategori' },
  { href: '#/laporan', label: 'Laporan', icon: 'chart', cap: 'reports.view', match: (p) => p === '/laporan' },
  { href: '#/audit', label: 'Log Aktivitas', icon: 'shield', cap: 'audit.view', match: (p) => p === '/audit' },
  { href: '#/pengaturan', label: 'Pengaturan', icon: 'settings', cap: 'settings.manage', match: (p) => p === '/pengaturan' },
];

const allowed = (item) => (Array.isArray(item.cap) ? item.cap.some(can) : can(item.cap));

/** Pages that write stock or an order: always for one outlet. */
const ONE_OUTLET = { '/ro/baru': 'membuat Request Order', '/ro/:id/ubah': 'mengubahnya', '/beli/baru': 'mencatat pembelian', '/beli/:id/ubah': 'mengubahnya', '/penyesuaian': 'stok opname' };

const ROUTES = [
  ['/', Home, 'stock.view'],
  ['/ro', RequestOrderList, 'purchase.create'],
  ['/ro/baru', RequestOrderForm, 'purchase.create'],
  ['/ro/:id', RequestOrderDetail, 'purchase.create'],
  ['/ro/:id/ubah', RequestOrderForm, 'purchase.create'],
  ['/beli', PurchaseList, 'purchase.create'],
  ['/beli/baru', PurchaseForm, 'purchase.create'],
  ['/beli/:id', PurchaseDetail, 'purchase.create'],
  ['/beli/:id/ubah', PurchaseForm, 'purchase.create'],
  ['/stok', StockList, 'stock.view'],
  ['/stok/:id', StockDetail, 'stock.view'],
  // Old address of "Penerimaan & Verifikasi": now a filter of the purchase list.
  ['/penerimaan', (p) => html`<${PurchaseList} ...${p} query=${{ ...p.query, status: p.query.status || 'submitted' }} />`, ['purchase.review', 'purchase.receive']],
  ['/master/bahan', Items, 'master.manage'],
  ['/master/supplier', Suppliers, 'master.manage'],
  ['/master/supplier/:id', SupplierPage, 'master.manage'],
  ['/master/kategori', Categories, 'master.manage'],
  ['/master/satuan', UnitsPage, 'master.manage'],
  ['/penyesuaian', StockOpname, 'stock.adjust'],
  ['/laporan', Reports, 'reports.view'],
  ['/audit', AuditLog, 'audit.view'],
  ['/pengaturan', SettingsPage, 'settings.manage'],
];

function UserCard() {
  const u = session.me.user;
  return html`<div class="row" style="padding:2px 4px 10px">
    <div style="width:36px;height:36px;border-radius:50%;background:var(--brand-50);color:var(--brand-800);display:flex;align-items:center;justify-content:center;font-weight:800;flex:none">${(u.name || '?').slice(0, 1).toUpperCase()}</div>
    <div class="grow"><b class="ellipsis" style="display:block">${u.name}</b><span class="subtle">${u.role.label}</span></div>
  </div>`;
}

function MenuSheet({ onClose, path }) {
  return html`<${Sheet} title="Menu" onClose=${onClose}>
    <${UserCard} />
    <ul class="list card">
      ${NAV.filter(allowed).map((n) => html`<li><a class="list-item" href=${n.href} onClick=${onClose} aria-current=${n.match(path) ? 'page' : undefined}>
        <${Icon} name=${n.icon} /><span class="grow title">${n.label}</span><${Icon} name="chevR" class="chev" /></a></li>`)}
    </ul>
    <div style="margin-top:14px"><${PortalLinks} /></div>
  <//>`;
}

function Shell() {
  const route = useRoute();
  const [menu, setMenu] = useState(false);
  let page = null;
  for (const [pattern, Comp, cap] of ROUTES) {
    const params = match(pattern, route.path);
    if (params) {
      const ok = Array.isArray(cap) ? cap.some(can) : can(cap);
      page = ok && ONE_OUTLET[pattern] && allOutlets() ? html`<${ChooseOutlet} what=${ONE_OUTLET[pattern]} />` : ok ? html`<${Comp} params=${params} query=${route.query} key=${route.path} />`
        : html`<${Empty} icon="lock" title="Halaman ini tidak tersedia untuk Anda">Hubungi Owner jika Anda membutuhkan akses.<//>`;
      break;
    }
  }
  if (!page) page = html`<${Empty} icon="search" title="Halaman tidak ditemukan"><a href="#/">Ke Ringkasan</a><//>`;

  const navItems = NAV.filter(allowed);
  const p = route.path;
  const bottom = [
    { href: '#/', label: 'Ringkasan', icon: 'home', on: p === '/' },
    { href: '#/beli', label: 'Pembelian', icon: 'cart', on: p === '/beli' || /^\/beli\/\d+/.test(p) || p === '/penerimaan', cap: 'purchase.create' },
    { href: '#/beli/baru', label: 'Beli', icon: 'plus', fab: true, cap: 'purchase.create', on: p === '/beli/baru' },
    { href: '#/stok', label: 'Stok', icon: 'box', on: p.startsWith('/stok') },
  ].filter((b) => !b.cap || can(b.cap));

  return html`<${DevBanner} />
  <div class="shell">
    <nav class="sidebar" aria-label="Menu utama">
      <div class="brand"><img src=${LOGO} alt="" width="40" height="40" /><div><b>Inventory & Purchase</b><small>Van Damik OS</small></div></div>
      ${navItems.map((n) => html`${n.group ? html`<div class="group">${n.group}</div>` : null}
        <a href=${n.href} class=${n.match(p) ? 'active' : ''} aria-current=${n.match(p) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <div style="margin-top:auto;padding-top:16px" class="stack-sm">
        <${UserCard} />
        <${PortalLinks} sidebar />
      </div>
    </nav>
    <div class="main">
      <header class="topbar no-print">
        <img class="logo" src=${LOGO} alt="Van Damik Inventory & Purchase" width="34" height="34" />
        <div class="title grow">Inventory<small>${session.me.user.name} · ${session.me.user.role.label}</small></div>
        <${OutletPicker} />
      </header>
      <${NetBanner} />
      <main class="content" id="main">${page}</main>
    </div>
  </div>
  <nav class="bottom-nav no-print" aria-label="Navigasi">
    ${bottom.map((b) => html`<a href=${b.href} class=${(b.on ? 'active ' : '') + (b.fab ? 'fab' : '')} aria-current=${b.on ? 'page' : undefined}>
      ${b.fab ? html`<span class="fab-dot"><${Icon} name=${b.icon} /></span>` : html`<${Icon} name=${b.icon} />`}<span>${b.label}</span></a>`)}
    <button type="button" onClick=${() => setMenu(true)}><${Icon} name="list" /><span>Menu</span></button>
  </nav>
  ${menu ? html`<${MenuSheet} onClose=${() => setMenu(false)} path=${p} />` : null}
  <${Toasts} />`;
}

const DENIED = {
  module_forbidden: ['Akses ditolak', 'Anda belum diberi akses ke aplikasi Inventory & Purchase. Minta Owner atau Admin menambahkannya di Portal.'],
  module_unavailable: ['Aplikasi belum diaktifkan', 'Owner perlu mengaktifkan aplikasi ini di Portal → Pengaturan Modul.'],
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
    boot().then(() => setState({ phase: 'ready' })).catch((error) => setState({ phase: 'error', error }));
  }, []);
  if (state.phase === 'loading') {
    // Exactly the same picture as the HTML shell (index.php) — nothing changes until the app is ready.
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
