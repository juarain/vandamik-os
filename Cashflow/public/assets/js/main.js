// VAN DAMIK CASHFLOW — app shell, navigation and routes.
import { html, render, useState, useEffect, boot, session, can, useRoute, match, ApiError } from './lib.js';
import { Icon, Sheet, Toasts, StatePage, DevBanner, Empty, NetBanner, PortalLinks, OutletPicker } from './ui.js';
import { Dashboard } from './pages/dashboard.js';
import { Entries } from './pages/entries.js';
import { Purchases, PurchaseDetail } from './pages/purchases.js';
import { Categories } from './pages/master.js';
import { SettingsPage, ResetPage, AuditLog } from './pages/admin.js';
import { RecordSheet, canRecord } from './cf.js';

const LOGO = 'assets/logo.svg';

const NAV = [
  { href: '#/', label: 'Ringkasan', icon: 'home', cap: 'cashflow.view', match: (p) => p === '/' },
  { href: '#/riwayat', label: 'Riwayat Transaksi', icon: 'list', cap: 'cashflow.view', match: (p) => p === '/riwayat' },
  { href: '#/pembelian', label: 'Pembayaran Pembelian', icon: 'cart', cap: 'cashflow.view', match: (p) => p.startsWith('/pembelian') },
  { href: '#/kategori', label: 'Kategori', icon: 'tag', cap: 'cashflow.view', match: (p) => p === '/kategori' },
  { group: 'Kelola', href: '#/log', label: 'Log Aktivitas', icon: 'shield', cap: 'audit.view', match: (p) => p === '/log' },
  { href: '#/pengaturan', label: 'Pengaturan', icon: 'settings', cap: 'settings.manage', match: (p) => p.startsWith('/pengaturan') },
];

const ROUTES = [
  ['/', Dashboard, 'cashflow.view'],
  ['/riwayat', Entries, 'cashflow.view'],
  ['/pembelian', Purchases, 'cashflow.view'],
  ['/pembelian/:id', PurchaseDetail, 'cashflow.view'],
  ['/akun', Categories, 'cashflow.view'], // old link: there are no separate accounts any more
  ['/kategori', Categories, 'cashflow.view'],
  ['/log', AuditLog, 'audit.view'],
  ['/pengaturan', SettingsPage, 'settings.manage'],
  ['/pengaturan/reset', ResetPage, 'settings.manage'],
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
      ${NAV.filter((n) => can(n.cap)).map((n) => html`<li><a class="list-item" href=${n.href} onClick=${onClose} aria-current=${n.match(path) ? 'page' : undefined}>
        <${Icon} name=${n.icon} /><span class="grow title">${n.label}</span><${Icon} name="chevR" class="chev" /></a></li>`)}
    </ul>
    <div style="margin-top:14px"><${PortalLinks} /></div>
  <//>`;
}

function NoAccess() {
  return html`<${Empty} icon="lock" title="Cashflow hanya untuk Owner dan Admin">
    Akun Anda bisa membuka aplikasi ini, tetapi belum punya izin melihat keuangan. Kas masuk/keluar shift tetap dicatat lewat POS. Hubungi Owner bila perlu akses.<//>`;
}

function Shell() {
  const route = useRoute();
  const [menu, setMenu] = useState(false);
  const [record, setRecord] = useState(false);
  const [bump, setBump] = useState(0);
  const p = route.path;
  let page = null;
  if (!can('cashflow.view')) {
    page = html`<${NoAccess} />`;
  } else {
    for (const [pattern, Comp, cap] of ROUTES) {
      const params = match(pattern, p);
      if (params) {
        page = can(cap) ? html`<${Comp} params=${params} query=${route.query} key=${p + '|' + bump} />`
          : html`<${Empty} icon="lock" title="Halaman ini tidak tersedia untuk Anda">Hubungi Owner jika Anda membutuhkan akses.<//>`;
        break;
      }
    }
  }
  if (!page) page = html`<${Empty} icon="search" title="Halaman tidak ditemukan"><a href="#/">Ke Ringkasan</a><//>`;

  const bottom = can('cashflow.view') ? [
    { href: '#/', label: 'Ringkasan', icon: 'home', on: p === '/' },
    { href: '#/riwayat', label: 'Riwayat', icon: 'list', on: p === '/riwayat' },
    canRecord() && { label: 'Catat', icon: 'plus', fab: true, onClick: () => setRecord(true) },
    { href: '#/pembelian', label: 'Pembelian', icon: 'cart', on: p.startsWith('/pembelian') },
  ].filter(Boolean) : [];

  return html`<${DevBanner} />
  <div class="shell">
    <nav class="sidebar" aria-label="Menu utama">
      <div class="brand"><img src=${LOGO} alt="" width="40" height="40" /><div><b>Cashflow</b><small>Van Damik OS</small></div></div>
      ${canRecord() ? html`<button type="button" class="btn btn-primary btn-block" style="margin:4px 0 10px" onClick=${() => setRecord(true)}><${Icon} name="plus" />Catat transaksi</button>` : null}
      ${NAV.filter((n) => can(n.cap)).map((n) => html`${n.group ? html`<div class="group">${n.group}</div>` : null}
        <a href=${n.href} class=${n.match(p) ? 'active' : ''} aria-current=${n.match(p) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <div style="margin-top:auto;padding-top:16px" class="stack-sm">
        <${UserCard} />
        <${PortalLinks} sidebar />
      </div>
    </nav>
    <div class="main">
      <header class="topbar no-print">
        <img class="logo" src=${LOGO} alt="Van Damik Cashflow" width="34" height="34" />
        <div class="title grow">Cashflow<small>${session.me.user.name} · ${session.me.user.role.label}</small></div>
        <${OutletPicker} />
      </header>
      <${NetBanner} />
      <main class="content" id="main">${page}</main>
    </div>
  </div>
  <nav class="bottom-nav no-print" aria-label="Navigasi">
    ${bottom.map((b) => b.fab
      ? html`<button type="button" class="fab" onClick=${b.onClick}><span class="fab-dot"><${Icon} name=${b.icon} /></span><span>${b.label}</span></button>`
      : html`<a href=${b.href} class=${b.on ? 'active' : ''} aria-current=${b.on ? 'page' : undefined}><${Icon} name=${b.icon} /><span>${b.label}</span></a>`)}
    <button type="button" onClick=${() => setMenu(true)}><${Icon} name="list" /><span>Menu</span></button>
  </nav>
  ${menu ? html`<${MenuSheet} onClose=${() => setMenu(false)} path=${p} />` : null}
  ${record ? html`<${RecordSheet} onClose=${() => setRecord(false)} onDone=${() => setBump((x) => x + 1)} />` : null}
  <${Toasts} />`;
}

const DENIED = {
  module_forbidden: ['Akses ditolak', 'Anda belum diberi akses ke aplikasi Cashflow. Minta Owner menambahkannya di Portal.'],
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
