// Overview, list and detail of contracts.
import { html, api, useApi, useState, useEffect, useRef, useMedia, rupiah, dateOnly, dateTime, navigate, can, session, toast, toastError, download, relative } from '../lib.js';
import { Icon, Button, LinkButton, Select, SearchBox, Empty, Loading, ErrorBox, Alert, PageHead, Pager, Sheet, ConfirmSheet, MoreMenu, Photo, Badge } from '../ui.js';
import { Fold } from '../kit.js';
import { StatusBadge, STATUS, TYPE_SHORT, DocView, phone } from '../parts.js';
import { openPreview } from './preview.js';

export const WHERE = { settings: ['Lengkapi di Pengaturan', '#/pengaturan'], outlet: ['Lengkapi data cabang', '#/cabang'] };

// ------------------------------------------------------------------ overview

const CARDS = [['waiting_data', 'user'], ['waiting_signature', 'edit'], ['completed', 'checkCircle'], ['expired', 'clock'], ['cancelled', 'ban']];

export function Home() {
  const { data, error, loading, reload } = useApi('dashboard');
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (!data) return html`<${Loading} />`;
  const { company, outlets } = data.setup;
  return html`<div class=${'stack-lg' + (loading ? ' is-reloading' : '')}>
    <${PageHead} title="Kontrak kerja" subtitle="Buat, kirim, dan simpan kontrak karyawan" actions=${html`<${LinkButton} kind="primary" icon="plus" href="#/kontrak/baru">Buat kontrak<//>`} />
    ${company.length || outlets.length ? html`<section class="card setup"><div class="card-head"><h2>Siapkan dulu sebelum menerbitkan kontrak</h2></div><ul class="list">
      ${company.length ? html`<li><a class="list-item" href="#/pengaturan"><${Icon} name="sliders" /><div class="grow"><div class="title">Data perusahaan</div><div class="meta">Belum ada: ${company.map((m) => m.label.toLowerCase()).join(', ')}</div></div><${Icon} name="chevR" class="chev" /></a></li>` : null}
      ${outlets.map((o) => html`<li><a class="list-item" href=${'#/cabang/' + o.id}><${Icon} name="store" /><div class="grow"><div class="title">${o.name}</div><div class="meta">${o.missing} data cabang belum diisi</div></div><${Icon} name="chevR" class="chev" /></a></li>`)}
    </ul></section>` : null}
    <div class="counters">
      <a class="card stat" href="#/kontrak"><div class="label">Total kontrak dibuat</div><div class="value">${data.total}</div></a>
      ${CARDS.map(([k, icon]) => html`<a class="card stat" href=${'#/kontrak?status=' + k}><div class="label">${STATUS[k][1]}</div><div class="value">${data.counts[k]}</div><${Icon} name=${icon} /></a>`)}
    </div>
    <section class="card"><div class="card-head"><h2>Terbaru</h2>${data.total > data.latest.length ? html`<a href="#/kontrak">Lihat semua</a>` : null}</div>
      ${data.latest.length ? html`<${Rows} items=${data.latest} />` : html`<${Empty} icon="file" title="Belum ada kontrak">Tekan Buat kontrak untuk memulai.<//>`}</section>
  </div>`;
}

// ------------------------------------------------------------------ list

function Rows({ items }) {
  return html`<ul class="list">${items.map((c) => html`<li><a class="list-item" href=${'#/kontrak/' + c.id}>
    <div class="grow"><div class="title">${c.candidate_name}</div><div class="meta">${c.position} · ${c.outlet_name}</div><div class="meta">${rupiah(c.salary)}/bulan · ${c.number || 'belum bernomor'}</div></div>
    <div class="right"><${StatusBadge} status=${c.status} /><span class="subtle">${dateTime(c.created_at).split(',')[0].replace(/ pukul.*/, '')}</span></div><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>`;
}

function Table({ items, onAction }) {
  return html`<div class="table-wrap"><table class="table contracts"><thead><tr><th>Nomor</th><th>Calon karyawan</th><th>Cabang</th><th>Posisi</th><th class="num">Gaji/bulan</th><th>Dibuat</th><th>Status</th><th><span class="sr-only">Aksi</span></th></tr></thead>
    <tbody>${items.map((c) => html`<tr onClick=${(e) => { if (!e.target.closest('a,button,summary,details')) navigate('/kontrak/' + c.id); }}>
      <td>${c.number || html`<span class="subtle">Belum ada</span>`}</td><td><a href=${'#/kontrak/' + c.id}><b>${c.candidate_name}</b></a></td><td>${c.outlet_name}</td><td>${c.position}</td><td class="num">${rupiah(c.salary)}</td>
      <td>${dateOnly(new Date(c.created_at.replace(' ', 'T') + 'Z').toLocaleDateString('en-CA', { timeZone: session.me.outlet.timezone }))}</td><td><${StatusBadge} status=${c.status} /></td>
      <td class="act"><${MoreMenu} iconOnly down size="sm" label=${'Aksi untuk ' + c.candidate_name} items=${rowActions(c, onAction)} /></td></tr>`)}</tbody></table></div>`;
}

const LIVE = ['waiting_data', 'data_complete', 'waiting_signature'];
function rowActions(c, act) {
  const issuer = can('contracts.issue');
  return [
    { label: 'Lihat detail', icon: 'eye', onClick: () => navigate('/kontrak/' + c.id) },
    { label: 'Preview kontrak', icon: 'file', onClick: () => act('preview', c) },
    { label: 'Salin link', icon: 'link', hidden: !issuer || !(LIVE.includes(c.status) || c.status === 'completed'), onClick: () => act('copy', c) },
    { label: 'Edit draft', icon: 'edit', hidden: c.status !== 'draft', onClick: () => navigate(`/kontrak/${c.id}/ubah`) },
    { label: 'Buat ulang link', icon: 'refresh', hidden: !issuer || !(LIVE.includes(c.status) || ['expired', 'completed'].includes(c.status)), onClick: () => act('renew', c) },
    { label: 'Nonaktifkan link', icon: 'ban', danger: true, hidden: !issuer || !LIVE.includes(c.status), onClick: () => act('disable', c) },
    { label: 'Download PDF', icon: 'download', onClick: () => act('pdf', c) },
    { label: 'Riwayat aktivitas', icon: 'clock', onClick: () => navigate(`/kontrak/${c.id}?riwayat=1`) },
  ];
}

export function List({ query }) {
  const phoneSize = useMedia('(max-width: 1099px)');
  const [f, setF] = useState({ search: '', outlet_id: '', status: query.status || '', from: '', to: '', page: 1 });
  const set = (patch) => setF({ ...f, page: 1, ...patch });
  const { data, error, loading, reload } = useApi('contracts', f);
  const { data: outlets } = useApi('outlets');
  const [sheet, setSheet] = useState(null);
  const act = async (kind, c) => {
    try {
      if (kind === 'pdf') await download(`contracts/${c.id}/pdf`, null, 'kontrak.pdf');
      else if (kind === 'copy') await copyLink(await api('contracts/' + c.id));
      else setSheet({ kind, c });
    } catch (e) { toastError(e); }
  };
  const filtered = f.search || f.outlet_id || f.status || f.from || f.to;
  return html`<${PageHead} title="Daftar kontrak" actions=${html`<${LinkButton} kind="primary" icon="plus" href="#/kontrak/baru">Buat kontrak<//>`} />
    <div class="toolbar"><div class="filters">
      <${SearchBox} value=${f.search} onInput=${(v) => set({ search: v })} placeholder="Cari nama, nomor, atau posisi" />
      <${Select} aria-label="Cabang" value=${f.outlet_id} onChange=${(v) => set({ outlet_id: v })} placeholder="Semua cabang" options=${(outlets || []).map((o) => ({ value: o.id, label: o.name }))} />
      <${Select} aria-label="Status" value=${f.status} onChange=${(v) => set({ status: v })} placeholder="Semua status" options=${Object.entries(STATUS).map(([k, v]) => ({ value: k, label: v[1] }))} />
      <label class="date-pick"><span>Dibuat dari</span><input class="input" type="date" value=${f.from} onChange=${(e) => set({ from: e.currentTarget.value })} /></label>
      <label class="date-pick"><span>sampai</span><input class="input" type="date" value=${f.to} min=${f.from} onChange=${(e) => set({ to: e.currentTarget.value })} /></label>
    </div></div>
    <${ErrorBox} error=${error} onRetry=${reload} />
    ${!data ? (error ? null : html`<${Loading} />`) : html`<section class=${'card' + (loading ? ' is-reloading' : '')}>
      ${data.items.length ? (phoneSize ? html`<${Rows} items=${data.items} />` : html`<${Table} items=${data.items} onAction=${act} />`)
        : html`<${Empty} icon=${filtered ? 'search' : 'file'} title=${filtered ? 'Tidak ada kontrak yang cocok' : 'Belum ada kontrak'}>${filtered ? html`<button class="link" onClick=${() => setF({ search: '', outlet_id: '', status: '', from: '', to: '', page: 1 })}>Hapus semua filter</button>` : null}<//>`}
    </section><${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${(p) => setF({ ...f, page: p })} />`}
    ${sheet?.kind === 'preview' ? html`<${PreviewSheet} id=${sheet.c.id} onClose=${() => setSheet(null)} />` : null}
    ${sheet?.kind === 'renew' ? html`<${RenewSheet} c=${sheet.c} onClose=${() => setSheet(null)} onDone=${reload} />` : null}
    ${sheet?.kind === 'disable' ? html`<${DisableSheet} c=${sheet.c} onClose=${() => setSheet(null)} onDone=${reload} />` : null}`;
}

// ------------------------------------------------------------------ shared actions

export async function copyLink(c) {
  if (!c.link?.url) { toast(c.link ? 'Link ini sudah tidak aktif. Buat ulang link dulu.' : 'Link belum dibuat.', 'error'); return; }
  try {
    await navigator.clipboard.writeText(c.link.url);
    toast('Link disalin. Kirim hanya kepada ' + c.candidate_name + '.', 'success');
    api(`contracts/${c.id}/link-copied`, { method: 'POST' }).catch(() => {});
  } catch { toast('Tidak bisa menyalin otomatis. Tekan lama link di halaman detail, lalu salin.', 'error'); }
}

const Logo = () => html`<${Photo} src="settings/logo" alt="Logo perusahaan" class="logo-img" />`;

export function Preview({ id, stamp }) {
  const { data, error, reload } = useApi(`contracts/${id}/preview`, { v: stamp });
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (!data) return html`<${Loading} />`;
  const done = data.final && { company: 'Sudah ditandatangani', employee: 'Sudah ditandatangani' };
  return html`<${DocView} doc=${data.document} signNote=${done || { company: 'Tanda tangan perusahaan dibubuhkan otomatis' }} logo=${data.document.logo_file_id === null ? html`<img class="logo-img" src="assets/vandamik.png" alt="Van Damik" />` : html`<${Logo} />`} />`;
}

export function PreviewSheet({ id, onClose }) {
  return html`<${Sheet} title="Preview kontrak" wide onClose=${onClose} footer=${html`<${Button} icon="eye" onClick=${() => openPreview({ contractId: id })}>Lihat Preview (tab baru)<//><${Button} icon="download" onClick=${() => download(`contracts/${id}/pdf`, null, 'kontrak.pdf')}>Download PDF<//><${Button} kind="primary" onClick=${() => onClose()}>Tutup<//>`}>
    <${Preview} id=${id} /><//>`;
}

function RenewSheet({ c, onClose, onDone }) {
  return html`<${ConfirmSheet} title="Buat ulang link?" message=${'Link lama langsung berhenti bekerja. Kirim link yang baru kepada ' + c.candidate_name + '.'} confirmLabel="Buat link baru" onClose=${onClose}
    onConfirm=${async () => { const r = await api(`contracts/${c.id}/renew-link`, { method: 'POST' }); toast('Link baru sudah dibuat.', 'success'); onDone(r); }} />`;
}
function DisableSheet({ c, onClose, onDone }) {
  return html`<${ConfirmSheet} title="Nonaktifkan link?" kind="danger" message=${c.candidate_name + ' tidak bisa lagi membuka kontraknya sampai Anda membuat link baru.'} confirmLabel="Nonaktifkan" onClose=${onClose}
    onConfirm=${async () => { const r = await api(`contracts/${c.id}/disable-link`, { method: 'POST' }); toast('Link sudah dinonaktifkan.', 'success'); onDone(r); }} />`;
}

// ------------------------------------------------------------------ detail

const STEPS = [['draft', 'Draft'], ['waiting_data', 'Isi data'], ['data_complete', 'Data lengkap'], ['waiting_signature', 'Tanda tangan'], ['completed', 'Selesai']];
function Progress({ c }) {
  if (['expired', 'cancelled'].includes(c.status)) return null;
  const at = STEPS.findIndex(([k]) => k === c.status);
  return html`<ol class="steps" aria-label=${'Tahap: ' + c.status_label}>${STEPS.map(([, label], i) => html`<li class=${i < at || c.status === 'completed' ? 'done' : i === at ? 'now' : ''} aria-current=${i === at ? 'step' : undefined}><span>${i < at || c.status === 'completed' ? html`<${Icon} name="check" size="14" class="" />` : i + 1}</span>${label}</li>`)}</ol>`;
}

function LinkCard({ c, set, setSheet }) {
  const l = c.link;
  const issuer = can('contracts.issue');
  if (!l || c.status === 'cancelled') return null;
  const wa = l.url ? `https://wa.me/${(c.candidate_phone || '').replace(/\D/g, '')}?text=${encodeURIComponent(`Halo ${c.candidate_name}, berikut link kontrak kerja Anda sebagai ${c.position}. Isi data, baca kontraknya, lalu tanda tangani lewat link ini:\n\n${l.url}\n\nLink ini khusus untuk Anda, jangan diteruskan ke orang lain.`)}` : null;
  return html`<section class="card link-card"><div class="card-head"><h2>Link calon karyawan</h2><${Badge} kind=${l.state === 'active' ? 'success' : 'danger'}>${{ active: 'Aktif', revoked: 'Tidak aktif', expired: 'Kedaluwarsa' }[l.state]}<//></div><div class="card-body stack">
    ${l.url ? html`<div class="link-box">${l.url}</div>
      <div class="btn-row"><${Button} kind="primary" icon="link" onClick=${() => copyLink(c)}>Salin link<//><a class="btn" href=${wa} target="_blank" rel="noopener noreferrer"><${Icon} name="send" />Kirim WhatsApp</a></div>` : null}
    ${!issuer ? html`<p class="subtle">Isi link hanya terlihat oleh Owner dan Admin yang boleh menerbitkan kontrak.</p>` : null}
    <dl class="kv"><dt>${l.state === 'active' ? 'Berlaku sampai' : 'Masa berlaku'}</dt><dd>${dateTime(l.expires_at)}</dd><dt>Dibuka</dt><dd>${l.open_count ? `${l.open_count} kali, terakhir ${relative(l.last_opened_at)}` : 'Belum pernah'}</dd></dl>
    ${issuer ? html`<div class="btn-row"><${Button} icon="refresh" onClick=${() => { setSheet('renew'); }}>Buat ulang link<//>${l.state === 'active' ? html`<${Button} icon="ban" onClick=${() => { setSheet('disable'); }}>Nonaktifkan<//>` : null}</div>` : null}
  </div></section>`;
}

function CandidateCard({ c, set, setSheet }) {
  const k = c.candidate;
  const [nik, setNik] = useState(null);
  if (!k) return html`<section class="card"><div class="card-head"><h2>Data calon karyawan</h2></div><div class="card-body stack-sm"><b>${c.candidate_name}</b>${c.candidate_phone ? html`<span>${phone(c.candidate_phone)}</span>` : null}
    <span class="subtle">${c.purged_at ? 'Data pribadi sudah dihapus pada ' + dateTime(c.purged_at) + '.' : 'Belum mengisi data.'}</span></div></section>`;
  return html`<section class="card"><div class="card-head"><h2>Data calon karyawan</h2></div><div class="card-body stack">
    <dl class="kv"><dt>Nama lengkap</dt><dd>${k.full_name}</dd><dt>Nama panggilan</dt><dd>${k.nick_name}</dd><dt>Tempat, tanggal lahir</dt><dd>${k.birth}${k.age !== null ? ` (${k.age} tahun)` : ''}</dd>
      <dt>Alamat</dt><dd>${k.address}</dd><dt>WhatsApp</dt><dd><a href=${'https://wa.me/' + k.whatsapp.replace(/\D/g, '')} target="_blank" rel="noopener noreferrer">${phone(k.whatsapp)}</a></dd>
      <dt>Identitas</dt><dd>${k.id_type === 'ktp' ? 'KTP' : 'Kartu pelajar'}</dd>
      ${k.nik_masked ? html`<dt>NIK</dt><dd>${nik || html`${k.nik_masked} <button class="link" onClick=${async () => { try { setNik((await api(`contracts/${c.id}/identity-number`, { method: 'POST' })).nik); } catch (e) { toastError(e); } }}>Lihat</button>`}</dd>` : null}
    </dl>
    ${k.has_photo ? html`<${Button} icon="image" onClick=${() => { setSheet('identity'); }}>Lihat foto ${k.id_type === 'ktp' ? 'KTP' : 'kartu pelajar'}<//>` : html`<p class="subtle">Foto identitas ${c.purged_at ? 'sudah dihapus pada ' + dateTime(c.purged_at) : 'tidak ada'}.</p>`}
    ${k.changes?.length ? html`<${Fold} title="Isian asli sebelum dirapikan" hint=${k.changes.length + ' perubahan'}><ul class="plain-list stack-sm">${k.changes.map((x) => html`<li><b>${x.label}</b><br /><span class="subtle">${x.from}</span><br />menjadi ${x.to}</li>`)}</ul><//>` : null}
    ${['data_complete', 'waiting_signature'].includes(c.status) ? html`<div class="btn-row">
      <${Button} icon="undo" onClick=${() => { setSheet('correct'); }}>Minta data diperbaiki<//>
      ${c.needs_review ? html`<${Button} kind="primary" icon="check" onClick=${async () => { try { set(await api(`contracts/${c.id}/approve-data`, { method: 'POST' })); toast('Data disetujui. Calon karyawan bisa menandatangani.', 'success'); } catch (e) { toastError(e); } }}>Data benar<//>` : null}</div>` : null}
  </div></section>`;
}

const contextText = (a) => {
  const x = a.context || {};
  if (a.action === 'contract.cancelled') return x.reason;
  if (a.action === 'data.returned') return x.note;
  if (x.document_version) return `Naskah versi ${x.document_version}${x.company_signature ? `, tanda tangan perusahaan versi ${x.company_signature}` : ''}`;
  return null;
};
export function History({ items, showTarget }) {
  return html`<ul class="timeline">${items.map((a) => html`<li><b>${a.label}</b>${a.to_status && a.from_status !== a.to_status ? html` <span class="subtle">(${a.from_status} menjadi ${a.to_status})</span>` : null}
    ${showTarget && a.target_label ? html`<div>${a.target_type === 'contract' ? html`<a href=${'#/kontrak/' + a.target_id}>${a.target_label}</a>` : a.target_label}</div>` : null}
    ${contextText(a) ? html`<div>${contextText(a)}</div>` : null}<div class="subtle">${a.actor_name}${a.actor_type === 'candidate' ? ' (calon karyawan)' : ''} · ${dateTime(a.created_at)}</div></li>`)}</ul>`;
}

function HistoryCard({ id, stamp, open }) {
  const ref = useRef(null);
  const { data, error, reload } = useApi(`contracts/${id}/history`, { v: stamp });
  useEffect(() => { if (open && data) ref.current?.scrollIntoView({ block: 'start' }); }, [!!data]);
  return html`<section class="card" ref=${ref}><div class="card-head"><h2>Riwayat aktivitas</h2></div><div class="card-body">${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : data ? html`<${History} items=${data.items} />` : html`<${Loading} rows=${2} />`}</div></section>`;
}

export function Detail({ params, query }) {
  const [c, set] = useState(null);
  const [error, setError] = useState(null);
  const [sheet, setSheet] = useState(null);
  const [stamp, setStamp] = useState(0);
  const load = () => { setError(null); return api('contracts/' + params.id).then((x) => { set(x); setStamp((s) => s + 1); }).catch(setError); };
  useEffect(() => { load(); }, [params.id]);
  // The candidate works on this contract at the same moment: look again when the admin comes back to the tab.
  useEffect(() => { const f = () => { if (!document.hidden) load(); }; document.addEventListener('visibilitychange', f); return () => document.removeEventListener('visibilitychange', f); }, [params.id]);
  const update = (x) => { set(x); setStamp((s) => s + 1); };
  if (error) return html`<${PageHead} title="Kontrak" back="#/kontrak" /><${ErrorBox} error=${error} onRetry=${load} />`;
  if (!c) return html`<${Loading} />`;
  const issuer = can('contracts.issue');
  const live = LIVE.includes(c.status);
  const ended = ['completed', 'cancelled', 'expired'].includes(c.status);
  const post = (path, message) => async () => { update(await api(`contracts/${c.id}/${path}`, { method: 'POST' })); toast(message, 'success'); };
  const close = () => setSheet(null);
  return html`<${PageHead} title=${c.candidate_name} subtitle=${`${c.position} · ${c.outlet_name}`} back="#/kontrak" />
    <div class="detail">
      <div class="stack-lg">
        <section class="card card-pad stack"><div class="between"><${StatusBadge} status=${c.status} /><span class="subtle">${c.number || 'Nomor dibuat saat terbit'}</span></div><${Progress} c=${c} />
          ${c.status === 'draft' && c.missing.length ? html`<${Alert} kind="warning"><b>Belum bisa diterbitkan.</b> Masih kosong: ${c.missing.map((m) => m.label.toLowerCase()).join(', ')}.<//>` : null}
          ${c.status === 'cancelled' ? html`<${Alert} kind="danger">Dibatalkan ${dateTime(c.cancelled_at)}. Alasan: ${c.cancel_reason}<//>` : null}
          ${c.status === 'expired' ? html`<${Alert} kind="warning">Masa berlaku link sudah habis. Buat ulang link untuk melanjutkan dari langkah terakhir.<//>` : null}
          ${c.needs_review ? html`<${Alert} kind="info">Calon karyawan menunggu datanya diperiksa. Cocokkan dengan foto identitas, lalu tekan Data benar.<//>` : null}
          <div class="btn-row">
            ${c.status === 'draft' ? html`<${LinkButton} kind=${c.missing.length || !issuer ? 'primary' : ''} icon="edit" href=${`#/kontrak/${c.id}/ubah`}>Edit draft<//>` : null}
            ${c.status === 'draft' && issuer && !c.missing.length ? html`<${Button} kind="primary" icon="link" onClick=${() => { setSheet('issue'); }}>Generate Link Kontrak<//>` : null}
            <${Button} icon="file" onClick=${() => { setSheet('preview'); }}>Preview<//>
            <${Button} kind=${c.status === 'completed' ? 'primary' : ''} icon="download" onClick=${() => download(`contracts/${c.id}/pdf`, null, 'kontrak.pdf')}>${c.status === 'completed' ? 'Download PDF' : 'PDF draf'}<//>
            <${MoreMenu} down items=${[
              { label: 'Tarik menjadi draft', icon: 'undo', hidden: !issuer || !(live || c.status === 'expired'), onClick: () => setSheet('withdraw') },
              { label: 'Buat revisi', icon: 'edit', hidden: !ended || c.revisions.some((r) => r.status !== 'cancelled'), onClick: () => setSheet('revise') },
              { label: 'Hapus data identitas', icon: 'trash', danger: true, hidden: !ended || !!c.purged_at || session.me.user.role.key !== 'owner', onClick: () => setSheet('purge') },
              { label: 'Batalkan kontrak', icon: 'ban', danger: true, hidden: ['completed', 'cancelled'].includes(c.status) || (c.status !== 'draft' && !issuer), onClick: () => setSheet('cancel') },
            ]} />
          </div>
          ${c.status === 'draft' && !issuer ? html`<p class="subtle">Setelah draft lengkap, Owner yang menerbitkannya dengan tanda tangan perusahaan.</p>` : null}
        </section>
        <${LinkCard} c=${c} set=${update} setSheet=${setSheet} />
        <${CandidateCard} c=${c} set=${update} setSheet=${setSheet} />
      </div>
      <div class="stack-lg">
        <section class="card"><div class="card-head"><h2>Pekerjaan</h2></div><div class="card-body"><dl class="kv">
          <dt>Jabatan</dt><dd>${c.position}</dd><dt>Cabang</dt><dd>${c.outlet_snapshot?.name || c.outlet_name}</dd><dt>Gaji per bulan</dt><dd>${c.salary_text}</dd><dt>Jenis</dt><dd>${TYPE_SHORT[c.contract_type]}</dd>
          <dt>Mulai kerja</dt><dd>${dateOnly(c.start_date)}</dd>${c.end_date ? html`<dt>Selesai</dt><dd>${dateOnly(c.end_date)}</dd>` : null}
          ${c.extra_terms ? html`<dt>Ketentuan tambahan</dt><dd style="white-space:pre-line">${c.extra_terms}</dd>` : null}</dl></div></section>
        ${c.signing ? html`<section class="card"><div class="card-head"><h2>Bukti tanda tangan</h2></div><div class="card-body stack"><dl class="kv">
          <dt>Karyawan</dt><dd>${c.signing.signer_name}</dd><dt>Waktu</dt><dd>${dateTime(c.signing.signed_at)}</dd><dt>Diterbitkan oleh</dt><dd>${c.issued_by}, ${dateTime(c.issued_at)}</dd>
          <dt>Naskah</dt><dd>Versi ${c.document?.version || '-'}</dd><dt>Tanda tangan perusahaan</dt><dd>Versi ${c.signing.company_signature}</dd><dt>Alamat IP</dt><dd>${c.signing.ip}</dd></dl>
          <${Fold} title="Kode periksa dokumen" hint="Untuk memastikan PDF tidak diubah"><p class="subtle">Naskah (SHA-256)</p><div class="link-box">${c.signing.document_sha256}</div><p class="subtle" style="margin-top:8px">File PDF (SHA-256)</p><div class="link-box">${c.final_sha256}</div><p class="subtle" style="margin-top:8px">Perangkat: ${c.signing.user_agent}</p><//></div></section>` : null}
        ${c.revision_of || c.revisions.length ? html`<section class="card"><div class="card-head"><h2>Revisi</h2></div><ul class="list">
          ${c.revision_of ? html`<li><a class="list-item" href=${'#/kontrak/' + c.revision_of.id}><div class="grow"><div class="title">Revisi dari ${c.revision_of.number || 'kontrak sebelumnya'}</div></div><${Icon} name="chevR" class="chev" /></a></li>` : null}
          ${c.revisions.map((r) => html`<li><a class="list-item" href=${'#/kontrak/' + r.id}><div class="grow"><div class="title">${r.number || 'Draft revisi'}</div></div><${StatusBadge} status=${r.status} /><${Icon} name="chevR" class="chev" /></a></li>`)}</ul></section>` : null}
        <${HistoryCard} id=${c.id} stamp=${stamp} open=${!!query.riwayat} />
      </div>
    </div>
    ${sheet === 'preview' ? html`<${PreviewSheet} id=${c.id} onClose=${close} />` : null}
    ${sheet === 'identity' ? html`<${Sheet} title=${c.candidate.id_type === 'ktp' ? 'Foto KTP' : 'Foto kartu pelajar'} wide onClose=${close}><${Photo} src=${`contracts/${c.id}/identity?v=${stamp}`} class="photo-full" /><p class="subtle" style="margin-top:10px">Setiap kali foto ini dibuka, tercatat di riwayat.</p><//>` : null}
    ${sheet === 'issue' ? html`<${IssueSheet} c=${c} onClose=${close} onDone=${update} />` : null}
    ${sheet === 'renew' ? html`<${RenewSheet} c=${c} onClose=${close} onDone=${update} />` : null}
    ${sheet === 'disable' ? html`<${DisableSheet} c=${c} onClose=${close} onDone=${update} />` : null}
    ${sheet === 'withdraw' ? html`<${ConfirmSheet} title="Tarik menjadi draft?" message="Link langsung berhenti bekerja. Setelah diubah, terbitkan lagi dan kirim link yang baru." confirmLabel="Tarik" onClose=${close} onConfirm=${post('withdraw', 'Kontrak kembali menjadi draft.')} />` : null}
    ${sheet === 'purge' ? html`<${ConfirmSheet} title="Hapus data identitas?" kind="danger" message=${c.status === 'completed' ? 'Foto identitas dan NIK dihapus permanen dari sistem. PDF kontrak yang sudah ditandatangani tetap ada.' : 'Semua data pribadi calon karyawan di kontrak ini dihapus permanen.'} confirmLabel="Hapus permanen" onClose=${close} onConfirm=${post('purge', 'Data identitas sudah dihapus.')} />` : null}
    ${sheet === 'revise' ? html`<${ConfirmSheet} title="Buat revisi?" message="Kontrak ini tidak berubah. Sistem membuat draft baru dengan isi yang sama, lalu Anda ubah dan terbitkan dengan nomor baru." confirmLabel="Buat draft revisi" onClose=${close}
      onConfirm=${async () => { const n = await api(`contracts/${c.id}/revise`, { method: 'POST' }); navigate(`/kontrak/${n.id}/ubah`); }} />` : null}
    ${sheet === 'cancel' ? html`<${ConfirmSheet} title="Batalkan kontrak?" kind="danger" reason reasonRequired message="Kontrak yang dibatalkan tidak bisa dilanjutkan lagi." confirmLabel="Batalkan kontrak" onClose=${close}
      onConfirm=${async (reason) => { update(await api(`contracts/${c.id}/cancel`, { method: 'POST', body: { reason } })); toast('Kontrak dibatalkan.', 'success'); }} />` : null}
    ${sheet === 'correct' ? html`<${ConfirmSheet} title="Minta data diperbaiki" reason reasonRequired reasonLabel="Catatan untuk calon karyawan" message="Calon karyawan melihat catatan ini saat membuka linknya lagi." confirmLabel="Kirim catatan" onClose=${close}
      onConfirm=${async (note) => { update(await api(`contracts/${c.id}/ask-correction`, { method: 'POST', body: { note } })); toast('Catatan tersimpan. Beri tahu calon karyawan untuk membuka linknya lagi.', 'success'); }} />` : null}`;
}

export function IssueSheet({ c, onClose, onDone }) {
  return html`<${ConfirmSheet} title="Terbitkan kontrak ini?" confirmLabel="Generate Link Kontrak" onClose=${onClose}
    message=${`Kontrak untuk ${c.candidate_name} sebagai ${c.position} dengan gaji ${c.salary_text} per bulan memakai tanda tangan perusahaan. Setelah ini isinya terkunci dan link bisa dikirim.`}
    onConfirm=${async () => { const r = await api(`contracts/${c.id}/issue`, { method: 'POST' }); toast('Link kontrak sudah dibuat. Salin atau kirim lewat WhatsApp.', 'success'); onDone(r); }} />`;
}
