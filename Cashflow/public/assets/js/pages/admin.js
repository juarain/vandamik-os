import { html, useState, useApi, api, dateTime, dateOnly, todayLocal, toast, errorFields, rupiah, allOutlets } from '../lib.js';
import { Loading, ErrorBox, Empty, Button, PageHead, Field, Input, MoneyInput, Alert, Pager, SubNav, ChooseOutlet, outletLabel } from '../ui.js';
import { useDraft, DraftNote } from '../kit.js';

function Tabs({ on }) {
  return html`<${SubNav} items=${[
    { href: '#/pengaturan', label: 'Saldo awal', on: on === 'set' },
    { href: '#/pengaturan/reset', label: 'Reset Data', on: on === 'reset' },
  ]} />`;
}

export function SettingsPage() {
  return allOutlets() ? html`<${ChooseOutlet} what="mengatur saldo awalnya" />` : html`<${SettingsLoad} />`;
}

function SettingsLoad() {
  const { data, error, reload } = useApi('settings');
  if (!data) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="4" />`;
  return html`<${SettingsForm} data=${data} reload=${reload} />`;
}

function SettingsForm({ data, reload }) {
  const start = { start_date: data.start_date, opening_balance: String(data.opening_balance) };
  const [f, setF, draft] = useDraft('pengaturan-cashflow', start);
  const [err, setErr] = useState(null);
  const fields = errorFields(err);
  const set = (k) => (v) => setF((x) => ({ ...x, [k]: v }));
  const changed = f.start_date !== start.start_date || (f.opening_balance || '0') !== start.opening_balance;
  const save = async () => {
    setErr(null);
    try {
      const r = await api('settings', { method: 'PUT', body: { start_date: f.start_date, opening_balance: f.opening_balance || 0 } });
      setF({ start_date: r.start_date, opening_balance: String(r.opening_balance) });
      draft.clear();
      await reload();
      toast('Pengaturan disimpan.', 'success');
    } catch (e) { setErr(e); }
  };
  return html`<div>
    <${PageHead} title="Pengaturan" subtitle="Tunai, bank, dan e-wallet digabung jadi satu saldo untuk cabang ini." />
    <${Tabs} on="set" />
    <section class="card card-pad stack">
      <${DraftNote} draft=${draft} onReset=${() => setF(start)} />
      <div class="between"><span class="muted">Saldo kas sekarang</span><b class="money" style="font-size:20px">${rupiah(data.balance)}</b></div>
      <${Field} label="Mulai dihitung sejak tanggal" hint="Penjualan POS, kas shift, dan pembelian dicatat mulai tanggal ini." error=${fields.start_date}>
        <${Input} type="date" value=${f.start_date} max=${todayLocal()} onInput=${set('start_date')} invalid=${!!fields.start_date} /><//>
      <${Field} label="Saldo awal" hint=${'Jumlah semua uang usaha (laci + bank + e-wallet) pada ' + dateOnly(f.start_date) + ', sebelum ada transaksi hari itu.'} error=${fields.opening_balance}>
        <${MoneyInput} value=${f.opening_balance} onInput=${set('opening_balance')} placeholder="0" invalid=${!!fields.opening_balance} /><//>
      ${err && !Object.keys(fields).length ? html`<${ErrorBox} error=${err} />` : null}
      <div><${Button} kind="primary" disabled=${!changed} onClick=${save}>Simpan<//></div>
    </section>
    <p class="subtle" style="margin-top:10px">Setoran uang laci ke bank tidak dicatat sebagai transaksi, karena uang usaha Anda tidak bertambah atau berkurang.</p>
  </div>`;
}

export function ResetPage() {
  return allOutlets() ? html`<${ChooseOutlet} what="menghapus datanya" />` : html`<${ResetForm} />`;
}

function ResetForm() {
  const { data, error, loading, reload } = useApi('settings/reset');
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const go = async () => {
    setBusy(true);
    setErr(null);
    try {
      const r = await api('settings/reset', { method: 'POST', body: { confirm: text } });
      toast(`${r.deleted} transaksi Cashflow dihapus.`, 'success');
      setText('');
      reload();
    } catch (e) { setErr(e); }
    setBusy(false);
  };
  return html`<div>
    <${PageHead} title="Pengaturan" subtitle="Hapus data uji atau mulai ulang pencatatan." />
    <${Tabs} on="reset" />
    ${loading && !data ? html`<${Loading} rows="2" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<section class="card card-pad stack danger-zone">
      <h3>Reset Data Cashflow</h3>
      <${Alert} kind="danger">Menghapus PERMANEN ${data.entries} transaksi Cashflow di cabang ini (${data.manual} manual, ${data.purchase} pembayaran pembelian, ${data.pos} dari POS, ${data.stock} Food Waste). Saldo awal, kategori, pengaturan, dan log aktivitas tetap. Data POS, Inventory, dan Stock Input tidak tersentuh.<//>
      <p class="subtle">Transaksi POS sejak tanggal mulai yang masih ada di POS akan tercatat ulang otomatis saat halaman dibuka. Pakai ini misalnya setelah Reset Data di POS.</p>
      <${Field} label="Ketik RESET untuk melanjutkan" error=${errorFields(err).confirm}><${Input} value=${text} onInput=${setText} autocomplete="off" /><//>
      ${err && !errorFields(err).confirm ? html`<${ErrorBox} error=${err} />` : null}
      <div><${Button} kind="danger" icon="trash" loading=${busy} disabled=${text !== 'RESET'} onClick=${go}>Hapus semua transaksi Cashflow<//></div>
    </section>`}
  </div>`;
}

const ACTIONS = {
  'entry.income_created': 'Mencatat uang masuk',
  'entry.expense_created': 'Mencatat uang keluar',
  'entry.transfer_created': 'Memindahkan saldo',
  'entry.reversed': 'Membatalkan transaksi',
  'purchase.paid': 'Membayar pembelian',
  'purchase.refunded': 'Mencatat pengembalian dana pembelian',
  'account.created': 'Menambah akun',
  'account.updated': 'Mengubah akun',
  'account.activated': 'Mengaktifkan akun',
  'account.deactivated': 'Menonaktifkan akun',
  'account.deleted': 'Menghapus akun',
  'category.created': 'Menambah kategori',
  'category.renamed': 'Mengganti nama kategori',
  'category.activated': 'Mengaktifkan kategori',
  'category.deactivated': 'Menonaktifkan kategori',
  'category.deleted': 'Menghapus kategori',
  'settings.updated': 'Mengubah pengaturan',
  'accounts.merged': 'Semua akun digabung jadi satu saldo',
  'data.reset': 'Reset Data Cashflow',
};

function detail(a) {
  const c = a.context || {};
  if (c.amount !== undefined) return rupiah(c.amount) + (c.account ? ' · ' + c.account : '') + (c.reason ? ' · Alasan: ' + c.reason : '');
  if (c.reason) return 'Alasan: ' + c.reason;
  if (a.action === 'account.updated') return Object.entries(c).map(([k, v]) => `${k}: ${v.from} → ${v.to}`).join(' · ');
  if (a.action === 'accounts.merged') return 'Saldo ' + rupiah(c.balance);
  if (c.from && c.to) return `${c.from} → ${c.to}`;
  return '';
}

export function AuditLog() {
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } = useApi('audit-logs', { page });
  return html`<div>
    <${PageHead} title="Log Aktivitas" subtitle="Siapa mencatat, mengubah, atau membatalkan apa." />
    ${loading && !data ? html`<${Loading} rows="6" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data.items.length === 0 ? html`<${Empty} icon="shield" title="Belum ada aktivitas" />` : html`
      <ul class="list card">${data.items.map((a) => html`<li class="list-item static top">
        <div class="grow"><div class="title">${ACTIONS[a.action] || a.action}${a.target_label ? ' · ' + a.target_label : ''}</div>
          <div class="meta">${a.actor_name || 'Sistem'} · ${dateTime(a.created_at)}${outletLabel(a.outlet_name) ? ' · ' + a.outlet_name : ''}${detail(a) ? ' · ' + detail(a) : ''}</div></div>
      </li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}

