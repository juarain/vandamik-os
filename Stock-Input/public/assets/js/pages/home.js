// Home: what has to be done now, in a few big buttons.
import { html, useApi, can, session } from '../lib.js';
import { Icon, Loading, ErrorBox, PageHead } from '../ui.js';

function Tile({ href, icon, title, text, n, tone = '' }) {
  return html`<a class=${'tile ' + tone} href=${href}>
    <span class="dot"><${Icon} name=${icon} /></span>
    <span class="grow"><b>${title}</b><small>${text}</small></span>
    ${n ? html`<span class="n">${n}</span>` : null}<${Icon} name="chevR" class="chev" />
  </a>`;
}

export function Home() {
  const { data, error, loading, reload } = useApi('home');
  if (loading && !data) return html`<${Loading} rows=${4} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  const o = data.orders;
  const c = data.count;
  const todo = o.waiting + o.draft + o.rejected;
  const p = c?.progress;
  const left = p ? p.total - p.done : 0;
  const count = {
    new: p?.total ? `${p.total} bahan perlu dihitung hari ini` : 'Tidak ada yang perlu dihitung hari ini',
    draft: `${left} dari ${p?.total} bahan belum dihitung`,
    submitted: 'Sudah dikirim, menunggu Admin',
    approved: 'Sudah disetujui Admin',
    rejected: 'Admin minta dihitung ulang' + (c?.review_note ? ': ' + c.review_note : ''),
  }[c?.status];
  const r = data.review;
  const waiting = r ? r.deliveries + r.counts + r.reports : 0;
  return html`<div class="stack">
    <${PageHead} title=${'Halo, ' + session.me.user.name.split(' ')[0]} subtitle="Pilih yang mau dikerjakan" />
    ${r ? html`<${Tile} href="#/periksa" icon="clipboard" title="Periksa" n=${waiting} tone=${waiting ? 'hot' : ''}
      text=${waiting ? [r.deliveries && `${r.deliveries} barang datang`, r.counts && `${r.counts} hitungan stok`, r.reports && `${r.reports} laporan`].filter(Boolean).join(', ') : 'Tidak ada yang menunggu'} />` : null}
    <${Tile} href="#/barang" icon="truck" title="Barang Datang" n=${todo} tone=${!r && (o.rejected || o.draft) ? 'hot' : ''}
      text=${o.rejected ? `${o.rejected} diminta cek ulang` : o.draft ? `${o.draft} belum selesai dicek` : todo ? `${todo} pesanan menunggu barang` : 'Tidak ada pesanan yang ditunggu'} />
    ${c ? html`<${Tile} href="#/hitung" icon="box" title="Hitung Stok" n=${c.attendance_required ? 0 : ['new', 'draft', 'rejected'].includes(c.status) ? left || (c.status === 'rejected' ? '!' : 0) : 0}
      tone=${!r && c.status === 'rejected' ? 'hot' : ''} text=${c.attendance_required ? 'Absen masuk dulu' : count} />` : null}
    <${Tile} href="#/lapor" icon="camera" title="Lapor Stok" text=${r ? (data.reports.open ? `${data.reports.open} laporan belum ditangani` : 'Barang habis, hampir habis, atau rusak') : 'Barang habis, hampir habis, atau rusak? Foto dan kirim'} />
    ${r?.need_cost ? html`<${Tile} href="#/lapor?status=need_cost" icon="wallet" title="Harga barang rusak" n=${r.need_cost} tone="hot" text="Isi harganya supaya masuk Cashflow sebagai Food Waste" />` : null}
    ${can('items.manage') && c && r && !r.check_items ? html`<div class="alert alert-info"><${Icon} name="info" /><div class="grow">Belum ada bahan yang dipilih untuk dihitung karyawan. <a href="#/daftar-hitung"><b>Pilih bahan sekarang</b></a></div></div>` : null}
  </div>`;
}
