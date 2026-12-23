// Company, company signature, rules, outlets for contracts, and the history of everything.
import { html, api, useApi, useState, useEffect, useRef, session, outlet, can, errorFields, toast, toastError, dateTime, navigate } from '../lib.js';
import { Icon, Button, Field, Input, Textarea, Switch, Select, Loading, ErrorBox, Alert, PageHead, Badge, Sheet, Photo, Pager, Empty, ConfirmSheet, MoreMenu, TimeInput, WeekdayPicker, normalizeTime } from '../ui.js';
import { Fold } from '../kit.js';
import { RegionFields } from '../parts.js';
import { History } from './contracts.js';

const upload = (file) => { const f = new FormData(); f.append('file', file); return f; };

// ------------------------------------------------------------------ settings

export function Settings() {
  const { data, error, reload } = useApi('settings');
  const [s, setS] = useState(null);
  useEffect(() => { if (data) setS(data); }, [data]);
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (!s) return html`<${Loading} />`;
  const edit = can('settings.manage');
  return html`<${PageHead} title="Pengaturan" subtitle="Data perusahaan yang tercetak di kontrak" />
    <div class="stack-lg">${edit ? null : html`<${Alert} kind="info">Hanya Owner yang dapat mengubah pengaturan ini.<//>`}
      <${Company} s=${s} setS=${setS} edit=${edit} /><${Signature} s=${s} setS=${setS} edit=${edit} /><${LogoCard} s=${s} setS=${setS} edit=${edit} /><${Rules} s=${s} setS=${setS} edit=${edit} /></div>`;
}

function useForm(initial, path, setS, message) {
  const [f, setF] = useState(initial);
  const [err, setErr] = useState(null);
  const dirty = JSON.stringify(f) !== JSON.stringify(initial);
  const save = async () => { setErr(null); try { setS(await api(path, { method: 'PUT', body: f })); toast(message, 'success'); } catch (e) { setErr(e); } };
  return { f, set: (p) => setF({ ...f, ...p }), errs: errorFields(err) || {}, err, dirty, save };
}

function Company({ s, setS, edit }) {
  const { f, set, errs, err, dirty, save } = useForm(s.company, 'settings/company', setS, 'Data perusahaan tersimpan.');
  const field = (k, label, props = {}, hint) => html`<${Field} label=${label} error=${errs[k]} hint=${hint}><${Input} value=${f[k] || ''} onInput=${(v) => set({ [k]: v })} invalid=${!!errs[k]} disabled=${!edit} maxlength="120" ...${props} /><//>`;
  return html`<section class="card"><div class="card-head"><h2>Data perusahaan</h2></div><div class="card-body stack">
    ${field('company_name', 'Nama perusahaan atau badan usaha')}${field('representative_name', 'Nama pemilik atau wakil perusahaan', {}, 'Tercetak di bawah tanda tangan perusahaan.')}${field('representative_position', 'Jabatan penandatangan', { placeholder: 'Contoh: Pemilik' })}
    ${field('company_phone', 'Nomor telepon (opsional)', { type: 'tel', maxlength: 32 })}${field('company_email', 'Email (opsional)', { type: 'email' })}
    <p class="subtle">Alamat perusahaan dan kota tempat kontrak dibuat diambil dari <a href="#/cabang">data cabang</a> tempat karyawan bekerja.</p>
    <${ErrorBox} error=${err} />${edit ? html`<${Button} kind="primary" disabled=${!dirty} onClick=${save}>Simpan data perusahaan<//>` : null}</div></section>`;
}

function Signature({ s, setS, edit }) {
  const input = useRef(null);
  const [file, setFile] = useState(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const pick = (f) => { setErr(null); if (!f) return; if (f.type !== 'image/png') { setErr({ message: 'Pilih file PNG, sebaiknya dengan latar transparan.' }); return; } if (f.size > 8 * 1048576) { setErr({ message: 'Ukuran file paling besar 8 MB.' }); return; } setFile({ f, url: URL.createObjectURL(f) }); };
  const close = () => { URL.revokeObjectURL(file.url); setFile(null); };
  const save = async () => { setBusy(true); setErr(null); try { setS(await api('signatures', { method: 'POST', form: upload(file.f) })); toast('Tanda tangan baru dipakai untuk kontrak berikutnya.', 'success'); close(); } catch (e) { setErr({ message: errorFields(e)?.file || e.message }); } setBusy(false); };
  const cur = s.signature;
  return html`<section class="card"><div class="card-head"><h2>Tanda tangan perusahaan</h2></div><div class="card-body stack">
    <p class="subtle">Dipakai otomatis di setiap kontrak baru yang diterbitkan. Kontrak lama tetap memakai tanda tangan yang berlaku saat itu.</p>
    ${cur ? html`<div class="sig-box"><${Photo} src=${cur.url} alt="Tanda tangan perusahaan" class="sig-img" /></div><p class="subtle">Versi ${cur.id} atas nama ${cur.signer_name}, ${cur.signer_position}. Diunggah ${cur.uploaded_by}, ${dateTime(cur.created_at)}.</p>` : html`<${Alert} kind="warning">Belum ada tanda tangan. Kontrak belum bisa diterbitkan.<//>`}
    ${!file ? html`<${ErrorBox} error=${err} />` : null}
    ${edit ? html`<div><${Button} kind=${cur ? '' : 'primary'} icon="image" onClick=${() => { input.current.click(); }}>${cur ? 'Ganti tanda tangan' : 'Unggah tanda tangan'}<//></div><input ref=${input} type="file" accept="image/png" hidden onChange=${(e) => { const f = e.currentTarget.files[0]; e.currentTarget.value = ''; pick(f); }} />` : null}
    ${s.signatures.length > 1 ? html`<${Fold} title="Versi tanda tangan" hint=${s.signatures.length + ' versi tersimpan'}><ul class="list">${s.signatures.map((v) => html`<li><div class="list-item static"><div class="sig-box small"><${Photo} src=${v.url} alt=${'Versi ' + v.id} class="sig-img" /></div><div class="grow"><div class="title">Versi ${v.id}</div><div class="meta">${v.signer_name}</div><div class="meta">${dateTime(v.created_at)} · ${v.used} kontrak</div></div>
      ${v.is_default ? html`<${Badge} kind="success">Dipakai<//>` : edit ? html`<${Button} size="sm" onClick=${async () => { try { setS(await api(`signatures/${v.id}/default`, { method: 'PUT' })); toast('Tanda tangan versi ' + v.id + ' dipakai lagi.', 'success'); } catch (e) { toastError(e); } }}>Pakai lagi<//>` : null}</div></li>`)}</ul><//>` : null}
    ${file ? html`<${Sheet} title="Pakai tanda tangan ini?" guard=${false} onClose=${busy ? null : close} footer=${html`<${Button} disabled=${busy} onClick=${close}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Pakai<//>`}><div class="stack"><div class="sig-box checker"><img class="sig-img" src=${file.url} alt="Pratinjau tanda tangan" /></div><p class="subtle">Kotak-kotak abu-abu menandakan latar transparan. Latar putih dibuat transparan otomatis.</p><${ErrorBox} error=${err} /></div><//>` : null}
  </div></section>`;
}

function LogoCard({ s, setS, edit }) {
  const input = useRef(null);
  const run = async (fn, msg) => { try { setS(await fn()); toast(msg, 'success'); } catch (e) { toast(errorFields(e)?.file || e.message, 'error'); } };
  return html`<section class="card"><div class="card-head"><h2>Logo perusahaan</h2></div><div class="card-body stack"><div class="sig-box">${s.logo ? html`<${Photo} src=${s.logo} alt="Logo" class="sig-img" />` : html`<img class="sig-img" src="assets/vandamik.png" alt="Logo Van Damik" />`}</div>
    ${edit ? html`<div class="btn-row"><${Button} icon="image" onClick=${() => { input.current.click(); }}>Ganti logo<//>${s.logo ? html`<${Button} onClick=${() => run(() => api('settings/logo', { method: 'DELETE' }), 'Logo bawaan dipakai lagi.')}>Pakai logo bawaan<//>` : null}</div>
    <input ref=${input} type="file" accept="image/png,image/jpeg,image/webp" hidden onChange=${(e) => { const f = e.currentTarget.files[0]; e.currentTarget.value = ''; if (f) run(() => api('settings/logo', { method: 'POST', form: upload(f) }), 'Logo tersimpan untuk kontrak berikutnya.'); }} />` : null}</div></section>`;
}

function Rules({ s, setS, edit }) {
  const { f, set, errs, err, dirty, save } = useForm(s.rules, 'settings/rules', setS, 'Aturan tersimpan.');
  const num = (k, label, hint) => html`<${Field} label=${label} error=${errs[k]} hint=${hint}><${Input} inputmode="numeric" value=${f[k]} disabled=${!edit} invalid=${!!errs[k]} onInput=${(v) => set({ [k]: v.replace(/\D/g, '').slice(0, 4) })} /><//>`;
  return html`<${Fold} title="Aturan link, nomor, dan data pribadi" hint="Bisa dibiarkan seperti sekarang"><div class="stack">
    ${num('link_days', 'Link berlaku berapa hari', 'Setelah itu kontrak menjadi Kedaluwarsa sampai link dibuat ulang.')}${num('download_days', 'Karyawan bisa mengunduh salinan selama (hari)', 'Dihitung sejak kontrak ditandatangani.')}
    ${num('purge_days', 'Hapus data pribadi kontrak batal setelah (hari)', 'Berlaku untuk kontrak dibatalkan atau kedaluwarsa. Kontrak selesai tidak pernah dihapus otomatis.')}
    <${Field} label="Format nomor kontrak" error=${errs.number_format} hint="{NO} nomor urut, {BULAN} angka Romawi, {TAHUN} tahun."><${Input} value=${f.number_format} disabled=${!edit} invalid=${!!errs.number_format} onInput=${(v) => set({ number_format: v })} maxlength="60" /><//>
    <${Switch} label="Periksa data sebelum tanda tangan" hint="Calon karyawan menunggu sampai admin menekan Data benar." checked=${f.review_data} disabled=${!edit} onChange=${(v) => set({ review_data: v })} />
    <${Switch} label="Admin boleh menerbitkan kontrak" hint="Admin bisa memakai tanda tangan perusahaan dan mengirim link. Kalau mati, hanya Owner." checked=${f.admin_can_issue} disabled=${!edit} onChange=${(v) => set({ admin_can_issue: v })} />
    <${ErrorBox} error=${err} />${edit ? html`<${Button} kind="primary" disabled=${!dirty} onClick=${save}>Simpan aturan<//>` : null}</div><//>`;
}

// ------------------------------------------------------------------ outlets

export function Outlets() {
  const { data, error, reload } = useApi('outlets');
  const [add, setAdd] = useState(false);
  const owner = session.me.user.role.key === 'owner';
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  return html`<${PageHead} title="Cabang" subtitle="Alamat dan jam kerja yang tercetak di kontrak" actions=${owner ? html`<${Button} kind="primary" icon="plus" onClick=${() => { setAdd(true); }}>Tambah cabang<//>` : null} />
    ${data ? html`<ul class="list card">${data.map((o) => html`<li><a class="list-item" href=${'#/cabang/' + o.id}><${Icon} name="store" /><div class="grow"><div class="title">${o.name}</div><div class="meta">${o.profile.address ? `${o.profile.address}, ${o.region}` : 'Alamat belum diisi'}</div></div>
      ${!o.active ? html`<${Badge}>Nonaktif<//>` : o.missing.length ? html`<${Badge} kind="warning">Belum lengkap<//>` : html`<${Badge} kind="success">Lengkap<//>`}<${Icon} name="chevR" class="chev" /></a></li>`)}</ul>` : html`<${Loading} />`}
    ${add ? html`<${NameSheet} title="Tambah cabang" label="Tambah" onClose=${() => setAdd(false)} save=${async (name) => { const o = await api('outlets', { method: 'POST', body: { name } }); toast('Cabang ditambahkan. Lengkapi datanya.', 'success'); navigate('/cabang/' + o.id); }} />` : null}`;
}

function NameSheet({ title, label, initial = '', onClose, save }) {
  const [name, setName] = useState(initial);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const go = async () => { setBusy(true); setErr(null); try { await save(name); onClose(); } catch (e) { setErr(e); setBusy(false); } };
  const f = errorFields(err)?.name;
  return html`<${Sheet} title=${title} onClose=${busy ? null : onClose} footer=${html`<${Button} disabled=${busy} onClick=${onClose}>Batal<//><${Button} kind="primary" loading=${busy} disabled=${!name.trim()} onClick=${go}>${label}<//>`}><div class="stack">
    <${Field} label="Nama cabang" error=${f} hint=${name.trim() ? html`Nama lengkapnya: <b>${outlet().organization} · ${name.trim()}</b>` : `Cukup nama cabangnya. ${outlet().organization} ditambahkan otomatis.`}><${Input} value=${name} onInput=${setName} maxlength="80" placeholder="Outlet - Buduk" /><//>${err && !f ? html`<${ErrorBox} error=${err} />` : null}</div><//>`;
}

const hm = (t) => (t ? t.slice(0, 5) : '');
/** "08:00" + "16:00" → 8 jam; an end before the start is on the next day. */
function spanNote(from, to) {
  const a = normalizeTime(from); const b = normalizeTime(to);
  if (!a || !b || a === b) return null;
  const mins = (s) => Number(s.slice(0, 2)) * 60 + Number(s.slice(3));
  const d = (mins(b) - mins(a) + 1440) % 1440;
  const len = `${Math.floor(d / 60)} jam${d % 60 ? ' ' + (d % 60) + ' menit' : ''}`;
  return b < a ? `Selesai keesokan harinya (melewati tengah malam) · ${len}` : len;
}

export function OutletForm({ params }) {
  const [o, setO] = useState(null);
  const [f, setF] = useState(null);
  const [err, setErr] = useState(null);
  const [failed, setFailed] = useState(null);
  const [sheet, setSheet] = useState(null);
  const show = (x) => { setO(x); setF({ ...x.profile, address: x.profile.address || x.suggest.address || '', work_weekdays: x.profile.work_weekdays || '', open_time: hm(x.profile.open_time || x.suggest.open_time), close_time: hm(x.profile.close_time || x.suggest.close_time), shift_start: hm(x.profile.shift_start), shift_end: hm(x.profile.shift_end) }); };
  useEffect(() => { api('outlets/' + params.id).then(show).catch(setFailed); }, [params.id]);
  if (failed) return html`<${PageHead} title="Cabang" back="#/cabang" /><${ErrorBox} error=${failed} />`;
  if (!o) return html`<${Loading} />`;
  const errs = errorFields(err) || {};
  const owner = session.me.user.role.key === 'owner';
  const set = (p) => setF({ ...f, ...p });
  const save = async () => {
    setErr(null);
    try { show(await api('outlets/' + o.id, { method: 'PUT', body: f })); toast('Data cabang tersimpan. Kontrak yang sudah terbit tidak berubah.', 'success'); } catch (e) { setErr(e); setTimeout(() => document.querySelector('.field .error')?.closest('.field')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 50); }
  };
  const inp = (k, label, props = {}, hint) => html`<${Field} label=${label} error=${errs[k]} hint=${hint}><${Input} value=${f[k] || ''} onInput=${(v) => set({ [k]: v })} invalid=${!!errs[k]} ...${props} /><//>`;
  const time = (k, label) => html`<${Field} label=${label} error=${errs[k]}><${TimeInput} value=${f[k] || ''} onInput=${(v) => set({ [k]: v })} invalid=${!!errs[k]} aria-label=${label} /><//>`;
  const note = (a, b) => { const t = spanNote(f[a], f[b]); return t ? html`<p class="subtle" style="margin:-4px 0 0">${t}</p>` : null; };
  return html`<${PageHead} title=${o.name} subtitle=${o.active ? 'Data cabang untuk kontrak' : 'Cabang nonaktif'} back="#/cabang" actions=${owner ? html`<${MoreMenu} down items=${[{ label: 'Ganti nama', icon: 'edit', onClick: () => setSheet('name') }, { label: o.active ? 'Nonaktifkan cabang' : 'Aktifkan cabang', icon: o.active ? 'ban' : 'check', danger: o.active, onClick: () => setSheet('status') }]} />` : null} />
    <div class="stack-lg">
      <section class="card card-pad stack"><h2>Alamat</h2>
        <${Field} label="Alamat lengkap" error=${errs.address} hint="Jalan, nomor, dan desa. Wilayahnya dipilih di bawah."><${Textarea} value=${f.address} onInput=${(v) => set({ address: v })} rows="2" maxlength="400" invalid=${!!errs.address} /><//>
        <${RegionFields} districtOptional value=${{ province: f.province_code, regency: f.regency_code, district: f.district }} errors=${{ province: errs.province_code, regency: errs.regency_code, district: errs.district }}
          set=${(p) => set({ ...('province' in p ? { province_code: p.province } : {}), ...('regency' in p ? { regency_code: p.regency } : {}), ...('district' in p ? { district: p.district } : {}) })} />
        ${inp('pic_name', 'Nama penanggung jawab cabang', { maxlength: 120 })}</section>
      <section class="card card-pad stack"><h2>Hari dan jam kerja</h2>
        ${o.legacy ? html`<${Alert} kind="warning">Data lama: hari kerja "${o.legacy.work_days || '-'}", jam operasional "${o.legacy.open_hours || '-'}". Pilih hari dan jam di bawah lalu simpan, supaya kontrak memakai data yang terstruktur.<//>` : null}
        <${Field} label="Hari kerja" error=${errs.work_weekdays} hint="Ketuk hari yang menjadi hari kerja."><${WeekdayPicker} label="Hari kerja" value=${f.work_weekdays} onChange=${(v) => set({ work_weekdays: v })} invalid=${!!errs.work_weekdays} /><//>
        <p class="subtle" style="margin:0">Format 24 jam, contoh 08:00 atau 22:30. Jam selesai yang lebih kecil dari jam mulai berarti keesokan harinya.</p>
        <div class="grid-2">${time('open_time', 'Jam buka')}${time('close_time', 'Jam tutup')}</div>${note('open_time', 'close_time')}
        <div class="grid-2">${time('shift_start', 'Jam masuk')}${time('shift_end', 'Jam selesai')}</div>${note('shift_start', 'shift_end')}
        <${Field} label="Informasi lain (opsional)" error=${errs.other_info} hint="Kalau diisi, tercetak sebagai pasal Ketentuan Khusus Cabang."><${Textarea} value=${f.other_info || ''} onInput=${(v) => set({ other_info: v })} rows="3" maxlength="1000" /><//></section>
      <${ErrorBox} error=${err} /><div class="sticky-foot"><${Button} kind="primary" block onClick=${save}>Simpan data cabang<//></div></div>
    ${sheet === 'name' ? html`<${NameSheet} title="Ganti nama cabang" label="Simpan" initial=${o.name} onClose=${() => setSheet(null)} save=${async (name) => { const r = await api('outlets/' + o.id, { method: 'PATCH', body: { name } }); setO({ ...o, name: r.name }); toast('Nama cabang diganti di semua aplikasi.', 'success'); }} />` : null}
    ${sheet === 'status' ? html`<${ConfirmSheet} title=${o.active ? 'Nonaktifkan cabang?' : 'Aktifkan cabang?'} kind=${o.active ? 'danger' : 'primary'} message=${o.active ? 'Cabang ini tidak bisa dipilih lagi di semua aplikasi Van Damik. Kontrak, penjualan, dan data lamanya tetap tersimpan.' : 'Cabang ini bisa dipakai lagi di semua aplikasi Van Damik.'} confirmLabel=${o.active ? 'Nonaktifkan' : 'Aktifkan'} onClose=${() => setSheet(null)}
      onConfirm=${async () => { const r = await api('outlets/' + o.id, { method: 'PATCH', body: { status: o.active ? 'inactive' : 'active' } }); setO({ ...o, active: r.active }); toast(r.active ? 'Cabang aktif lagi.' : 'Cabang dinonaktifkan.', 'success'); }} />` : null}`;
}

// ------------------------------------------------------------------ history

export function ActivityPage() {
  const [f, setF] = useState({ group: '', page: 1 });
  const { data, error, reload } = useApi('activity', f);
  return html`<${PageHead} title="Riwayat aktivitas" subtitle="Siapa melakukan apa, dan kapan" />
    <div class="toolbar"><div class="filters"><${Select} aria-label="Bagian" value=${f.group} onChange=${(v) => setF({ group: v, page: 1 })} placeholder="Semua bagian" options=${Object.entries(data?.groups || {}).map(([value, label]) => ({ value, label }))} /></div></div>
    <${ErrorBox} error=${error} onRetry=${reload} />
    ${data ? (data.items.length ? html`<section class="card card-pad"><${History} items=${data.items} showTarget /></section><${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${(p) => setF({ ...f, page: p })} />` : html`<${Empty} icon="clock" title="Belum ada aktivitas" />`) : error ? null : html`<${Loading} />`}`;
}
