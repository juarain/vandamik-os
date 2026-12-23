// VAN DAMIK KARYAWAN — app shell, navigation and routes.
// Menus only follow permissions for convenience; every permission is enforced again by the API.
import { html, render, useState, useEffect, boot, session, can, useRoute, match, ApiError } from './lib.js';
import { Icon, Sheet, Toasts, StatePage, DevBanner, Empty, NetBanner, PortalLinks, OutletPicker } from './ui.js';
import { Today } from './pages/today.js';
import { ReportFill, ReportList, ReportDetail } from './pages/report.js';
import { AttendanceList } from './pages/attendance.js';
import { MyPay, PayrollRuns, PayrollRun } from './pages/pay.js';
import { AdminDashboard, ActivityPage, OverridesPage, SettingsPage } from './pages/admin.js';
import { Employees, EmployeeDetail } from './pages/employees.js';
import { Checklists } from './pages/checklists.js';
import { TaskPreview } from './pages/preview.js';
import { detectDevice } from './device.js';

const LOGO = 'assets/logo.png';
// Owner and Admin manage this app; only employees have "Hari Ini", attendance and pay of their own.
const manager = () => can('hr.view');

const NAV = [
  { href: '#/', label: 'Hari Ini', icon: 'home', show: () => can('self.work'), match: (p) => p === '/' },
  { href: '#/admin', label: 'Dashboard', icon: 'home', show: manager, match: (p) => p === '/admin' },
  { href: '#/absensi', label: 'Absensi', icon: 'clock', show: () => can('self.work') || manager(), match: (p) => p === '/absensi' },
  { href: '#/laporan', label: 'Laporan Toko', icon: 'clipboard', show: () => can('reports.submit') || manager(), match: (p) => p === '/laporan' || p.startsWith('/laporan-detail') },
  { href: '#/gaji', label: 'Gaji Saya', icon: 'wallet', show: () => can('self.work'), match: (p) => p === '/gaji' },
  { group: 'Kelola', href: '#/karyawan', label: 'Karyawan', icon: 'users', show: manager, match: (p) => p.startsWith('/karyawan') },
  { href: '#/penggajian', label: 'Penggajian', icon: 'receipt', show: () => can('payroll.manage'), match: (p) => p.startsWith('/penggajian') },
  { href: '#/daftar-tugas', label: 'Daftar Tugas', icon: 'list', show: () => can('checklist.manage'), match: (p) => p.startsWith('/daftar-tugas') },
  { href: '#/pengaturan', label: 'Aturan & Lokasi', icon: 'settings', show: () => can('settings.manage'), match: (p) => p === '/pengaturan' },
  { href: '#/aktivitas', label: 'Riwayat', icon: 'file', show: () => can('audit.view'), match: (p) => p === '/aktivitas' || p === '/izin-admin' },
];

const ROUTES = [
  ['/', Today, () => can('self.work')],
  ['/laporan/:kind', ReportFill, () => can('reports.submit')],
  ['/absensi', AttendanceList, () => can('self.work') || can('hr.view')],
  ['/gaji', MyPay, () => can('self.work')],
  ['/laporan', ReportList, () => can('reports.submit') || can('hr.view')],
  ['/laporan-detail/:id', ReportDetail, () => can('reports.submit') || can('hr.view')],
  ['/admin', AdminDashboard, () => can('hr.view')],
  ['/karyawan', Employees, () => can('hr.view')],
  ['/karyawan/:id', EmployeeDetail, () => can('hr.view')],
  ['/penggajian', PayrollRuns, () => can('payroll.manage')],
  ['/penggajian/:id', PayrollRun, () => can('payroll.manage')],
  ['/daftar-tugas', Checklists, () => can('checklist.manage')],
  ['/daftar-tugas/preview', TaskPreview, () => can('checklist.manage')],
  ['/izin-admin', OverridesPage, () => can('override')],
  ['/aktivitas', ActivityPage, () => can('audit.view')],
  ['/pengaturan', SettingsPage, () => can('settings.manage')],
];

function UserCard() {
  const u = session.me.user;
  return html`<div class="row" style="padding:2px 4px 10px">
    <span class="avatar">${(u.name || '?').slice(0, 1).toUpperCase()}</span>
    <div class="grow"><b class="ellipsis" style="display:block">${u.name}</b><span class="subtle">${u.role.label}</span></div>
  </div>`;
}

/** Start page of a role, decided BEFORE the first render (no empty frame, no redirect flash). */
const startHash = () => (can('self.work') ? '#/' : '#/admin');

function Shell() {
  const raw = useRoute();
  const [menu, setMenu] = useState(false);
  // "#/" is the employee's day; managers get their dashboard at once, without a redirect render.
  const toStart = raw.path === '/' && startHash() !== '#/';
  useEffect(() => { if (toStart) history.replaceState(null, '', startHash()); }, [toStart]);
  const route = toStart ? { path: startHash().slice(1), query: raw.query } : raw;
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
  if (!page) page = html`<${Empty} icon="search" title="Halaman tidak ditemukan"><a href=${startHash()}>Ke halaman utama</a><//>`;

  const nav = NAV.filter((n) => n.show());
  const bottom = manager()
    ? nav.filter((n) => ['#/admin', '#/absensi', '#/karyawan', '#/penggajian'].includes(n.href))
    : nav.filter((n) => ['#/', '#/absensi', '#/laporan', '#/gaji'].includes(n.href));
  const SHORT = { '#/gaji': 'Gaji', '#/laporan': 'Laporan', '#/penggajian': 'Gaji' };
  const hasMore = nav.some((n) => !bottom.includes(n));

  return html`<${DevBanner} />
  <div class="shell">
    <nav class="sidebar" aria-label="Menu utama">
      <div class="brand"><img src=${LOGO} alt="" width="40" height="40" /><div><b>Karyawan</b><small>Van Damik OS</small></div></div>
      ${nav.map((n) => html`${n.group ? html`<div class="group">${n.group}</div>` : null}<a href=${n.href} class=${n.match(p) ? 'active' : ''} aria-current=${n.match(p) ? 'page' : undefined}><${Icon} name=${n.icon} />${n.label}</a>`)}
      <div style="margin-top:auto;padding-top:16px" class="stack-sm">
        <${UserCard} />
        <${PortalLinks} sidebar />
      </div>
    </nav>
    <div class="main">
      <header class="topbar no-print">
        <img class="logo" src=${LOGO} alt="Van Damik Karyawan" width="34" height="34" />
        <div class="title grow">Karyawan<small>${session.me.user.name} · ${session.me.user.role.label}</small></div>
        <${OutletPicker} />
      </header>
      <${NetBanner} />
      <main class="content" id="main">${page}</main>
    </div>
  </div>
  <nav class="bottom-nav no-print" aria-label="Navigasi">
    ${bottom.map((b) => html`<a href=${b.href} class=${b.match(p) ? 'active' : ''} aria-current=${b.match(p) ? 'page' : undefined}><${Icon} name=${b.icon} /><span>${SHORT[b.href] || b.label}</span></a>`)}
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
  module_forbidden: ['Akses ditolak', 'Anda belum diberi akses ke aplikasi Karyawan. Minta Owner menambahkannya di Portal.'],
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
    session.device = detectDevice();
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
