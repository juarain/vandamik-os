import { html, useEffect, useState, api, session, navigate, toast, formatLongDate, firstName, ApiError, signOut } from '../lib.js';
import { Icon, Badge, Empty, ModuleIcon, Loading } from '../ui.js';

export const MODULE_STATUS = {
  active: ['Aktif', 'success'],
  coming_soon: ['Segera Hadir', 'warning'],
  unavailable: ['Belum Tersedia', ''],
};

const LAUNCH_MESSAGES = {
  'akses-ditolak': 'Anda tidak memiliki akses ke aplikasi tersebut. Hubungi Owner atau Admin bila memerlukannya.',
  'belum-tersedia': 'Aplikasi tersebut belum tersedia.',
  'tidak-ditemukan': 'Aplikasi tidak ditemukan.',
  'akun-nonaktif': 'Akun Anda sedang dinonaktifkan.',
  'terlalu-cepat': 'Terlalu banyak percobaan membuka aplikasi. Tunggu sebentar.',
  gagal: 'Aplikasi belum bisa dibuka. Coba lagi beberapa saat.',
};

/** One app: the whole card is the button. On phones it is a compact row, on wider screens a card. */
function AppCard({ module }) {
  const live = module.status === 'active';
  const [opening, setOpening] = useState(false);
  const [label, tone] = MODULE_STATUS[module.status] || MODULE_STATUS.unavailable;
  // Coming back with the Back button shows this page from the browser's memory: stop the spinner.
  useEffect(() => { const on = () => setOpening(false); window.addEventListener('pageshow', on); return () => window.removeEventListener('pageshow', on); }, []);
  const body = html`<span class=${'app-icon' + (live ? ' live' : '')}><${ModuleIcon} icon=${module.icon} /></span>
    <span class="app-text"><b>${module.name}</b><span class="muted">${module.description}</span>${module.notice ? html`<span class="app-note">${module.notice}</span>` : null}</span>`;
  if (!live) return html`<div class="card app-card" aria-disabled="true">${body}<${Badge} kind=${tone}>${label}<//></div>`;
  return html`<a class="card app-card live" href=${'/buka/' + module.key} target=${module.open_in_new_tab ? '_blank' : undefined} rel=${module.open_in_new_tab ? 'noopener noreferrer' : undefined}
    onClick=${() => { if (!module.open_in_new_tab) setOpening(true); }}>${body}
    ${opening ? html`<span class="spinner" style="color:var(--brand-600)" />` : html`<${Icon} name="chevR" class="chev" />`}<span class="sr-only">Buka aplikasi${module.open_in_new_tab ? ' (tab baru)' : ''}</span></a>`;
}

export function Dashboard({ query }) {
  const me = session.me;
  useEffect(() => {
    if (query.pesan) {
      toast(LAUNCH_MESSAGES[query.pesan] || LAUNCH_MESSAGES.gagal, 'error');
      navigate('/dashboard', { replace: true });
    }
  }, []);
  const { user, capabilities } = me;
  // Staff only see what they can really open; Owner/Admin also see what still has to be switched on.
  const usable = me.modules.filter((m) => m.status === 'active');
  const modules = user.role.key === 'staff' && usable.length ? usable : me.modules;
  const notReady = modules.filter((m) => m.status !== 'active').length;
  return html`<div>
    <div style="margin-bottom:20px">
      <h1 style="font-size:24px">Halo, ${firstName(user.full_name)}</h1>
      <p class="muted" style="margin-top:2px">${formatLongDate(new Date())} · ${user.job_title || user.role.name}</p>
    </div>
    <section aria-labelledby="apps-title">
      <div class="between" style="margin-bottom:14px;flex-wrap:wrap">
        <h2 id="apps-title">Pilih aplikasi</h2>
        ${capabilities.manage_modules && notReady > 0 ? html`<a href="/modul" class="link-btn"><${Icon} name="settings" size="16" /> ${notReady} aplikasi belum aktif</a>` : null}
      </div>
      ${modules.length === 0
        ? html`<div class="card"><${Empty} icon="grid" title="Belum ada aplikasi untuk Anda">Minta Owner atau Admin memberikan akses ke aplikasi yang Anda butuhkan. Setelah diberikan, aplikasi langsung muncul di sini.<//></div>`
        : html`<div class="app-grid">${modules.map((m) => html`<${AppCard} key=${m.key} module=${m} />`)}</div>`}
    </section>
  </div>`;
}

/**
 * /buka/<app> — asks the API (fresh, never cached) whether this user may open the app now,
 * then goes to the app's address. A revoked permission blocks the very next click.
 */
export function Launcher({ params }) {
  useEffect(() => {
    const back = (reason) => navigate('/dashboard?pesan=' + reason, { replace: true });
    if (!/^[a-z][a-z0-9_]{1,31}$/.test(params.key)) { back('tidak-ditemukan'); return; }
    api(`/v1/me/modules/${params.key}/launch`).then((t) => location.replace(t.url)).catch((e) => {
      const map = { module_forbidden: 'akses-ditolak', module_unavailable: 'belum-tersedia', module_not_found: 'tidak-ditemukan', account_inactive: 'akun-nonaktif', rate_limited: 'terlalu-cepat' };
      back((e instanceof ApiError && map[e.code]) || 'gagal');
    });
  }, []);
  return html`<div style="padding:48px 0"><${Loading} rows="1" /><p class="muted" style="text-align:center;margin-top:12px">Membuka aplikasi…</p></div>`;
}

const TITLES = {
  not_registered: 'Akun belum terdaftar',
  session_invalid: 'Sesi tidak valid',
  session_expired: 'Sesi berakhir',
  account_inactive: 'Akun sedang dinonaktifkan',
  email_unverified: 'Email belum terverifikasi',
  account_conflict: 'Akun perlu diperiksa Admin',
};

/** Shown instead of a page when the API refuses this account or cannot be reached. */
export function AccessProblem({ error }) {
  const denied = error instanceof ApiError && (error.status === 403 || error.status === 401);
  return html`<div class="state-page"><div class="state-card">
    <span class="icon-chip" style="margin:0 auto 14px"><${Icon} name=${denied ? 'shield' : 'alert'} /></span>
    <h1>${denied ? TITLES[error.code] || 'Akses ditolak' : 'Layanan belum dapat dihubungi'}</h1>
    <p>${error.message}</p>
    ${!denied ? html`<p class="subtle" style="margin-top:-8px">Kode: ${error.code}. Muat ulang halaman ini dalam beberapa saat.</p>` : null}
    <div class="stack">
      ${!denied ? html`<button class="btn btn-primary btn-block" onClick=${() => location.reload()}>Muat ulang</button>` : null}
      <button class="btn btn-block" onClick=${signOut}><${Icon} name="logout" />Keluar</button>
    </div>
  </div></div>`;
}

export function NoPermission({ message = 'Halaman ini hanya untuk Owner atau Admin.' }) {
  return html`<div class="card"><${Empty} icon="lock" title="Tidak ada akses">${message}<//></div>`;
}
