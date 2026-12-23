// Cabang: list, add, edit. The location is one field (Google Maps link or address); every rule is checked by the API.
import { html, useState, useApi, api, toast, errorFields, session } from '../lib.js';
import { Icon, Button, Badge, Field, Input, Select, Empty, Loading, ErrorBox, Sheet, ConfirmSheet } from '../ui.js';
import { useDraft, DraftNote } from '../kit.js';

const ZONES = [['Asia/Jakarta', 'WIB (Jakarta)'], ['Asia/Makassar', 'WITA (Makassar)'], ['Asia/Jayapura', 'WIT (Jayapura)']].map(([value, label]) => ({ value, label }));
const EMPTY = { name: '', phone: '', location: '', timezone: 'Asia/Makassar', open_time: '', close_time: '', closing_start_time: '', day_cutoff: '02:00' };
const hours = (o) => (o.open_time || o.close_time ? `${o.open_time || '…'}–${o.close_time || '…'}` : 'Jam buka belum diisi');

/** Opens Google Maps in a new tab; only shown when the API made a valid address for it. */
export function MapsLink({ outlet, label = 'Buka di Google Maps' }) {
  if (!outlet.maps_url) return null;
  return html`<a class="btn btn-sm" href=${outlet.maps_url} target="_blank" rel="noopener noreferrer"><${Icon} name="pin" />${label}</a>`;
}

export function OutletsPage() {
  const { data, error, loading, reload } = useApi('/v1/admin/outlets');
  const [edit, setEdit] = useState(null);
  if (loading && !data) return html`<${Loading} />`;
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  return html`<div>
    <div class="page-head"><div class="grow"><h1>Cabang</h1><p>Semua cabang ${data.organization}: lokasi, jam kerja, dan aturan hari.</p></div>
      ${data.can_create ? html`<${Button} kind="primary" icon="plus" onClick=${() => { setEdit({}); }}>Tambah Cabang<//>` : null}</div>
    ${data.items.length === 0 ? html`<div class="card"><${Empty} icon="store" title="Belum ada cabang">Owner belum menempatkan Anda di cabang mana pun.<//></div>` : html`
      <div class="stack">${data.items.map((o) => html`<section class="card" key=${o.id}>
        <div class="card-head"><div class="grow"><h2 style="font-size:16px;overflow-wrap:anywhere">${o.name}</h2><span class="subtle">${o.organization}</span></div><${Badge} kind=${o.status === 'active' ? 'success' : ''}>${o.status === 'active' ? 'Aktif' : 'Nonaktif'}<//></div>
        <div class="card-body stack">
          <dl class="kv">
            <dt>Lokasi</dt><dd>${o.location_kind === 'maps_link' ? 'Link Google Maps tersimpan' : o.location || 'Belum diisi'}</dd>
            <dt>Jam buka</dt><dd>${hours(o)}</dd>
            <dt>Mulai tutup toko</dt><dd>${o.closing_start_time || 'Kapan saja'}</dd>
            <dt>Ganti hari</dt><dd>${o.day_cutoff}</dd>
            <dt>Pengguna</dt><dd>${o.user_count}</dd>
          </dl>
          <div class="btn-row"><${Button} size="sm" icon="edit" onClick=${() => { setEdit(o); }}>Ubah<//><${MapsLink} outlet=${o} /></div>
        </div>
      </section>`)}</div>`}
    ${edit ? html`<${OutletSheet} organization=${data.organization} outlet=${edit.id ? edit : null} onClose=${() => setEdit(null)} onSaved=${() => { setEdit(null); reload(); }} />` : null}
  </div>`;
}

function OutletSheet({ outlet, organization, onClose, onSaved }) {
  const owner = session.me.user.role.key === 'owner';
  const start = outlet ? Object.fromEntries(Object.keys(EMPTY).map((k) => [k, outlet[k] ?? ''])) : EMPTY;
  const [f, setF, draft] = useDraft(outlet ? 'cabang-' + outlet.id : 'cabang-baru', start);
  const [err, setErr] = useState(null);
  const [off, setOff] = useState(false);
  const fields = errorFields(err);
  const set = (k) => (v) => setF((x) => ({ ...x, [k]: v }));
  const nullable = (v) => (v === '' ? null : v);
  const save = async () => {
    setErr(null);
    const body = { phone: nullable(f.phone), location: nullable(f.location), timezone: f.timezone, open_time: nullable(f.open_time), close_time: nullable(f.close_time),
      closing_start_time: nullable(f.closing_start_time), day_cutoff: f.day_cutoff };
    if (owner) body.name = f.name;
    try {
      await api('/v1/admin/outlets' + (outlet ? '/' + outlet.id : ''), { method: outlet ? 'PATCH' : 'POST', body });
      draft.clear();
      toast(outlet ? 'Cabang disimpan.' : 'Cabang baru ditambahkan. Tempatkan karyawan di cabang ini lewat Manajemen Pengguna.', 'success');
      onSaved();
    } catch (e) { setErr(e); }
  };
  const status = async (to) => { await api('/v1/admin/outlets/' + outlet.id, { method: 'PATCH', body: { status: to } }); toast(to === 'active' ? 'Cabang diaktifkan.' : 'Cabang dinonaktifkan.', 'success'); onSaved(); };
  const time = (k, label, hint) => html`<${Field} label=${label} hint=${hint} error=${fields[k]}><${Input} type="time" value=${f[k]} onInput=${set(k)} invalid=${!!fields[k]} /><//>`;
  return html`<${Sheet} title=${outlet ? 'Ubah cabang' : 'Tambah cabang'} onClose=${onClose} footer=${html`<${Button} onClick=${onClose}>Batal<//><${Button} kind="primary" disabled=${!f.name.trim()} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      ${err && !err.fields ? html`<${ErrorBox} error=${err} />` : null}
      <${Field} label="Nama cabang" error=${fields.name} hint=${f.name.trim() ? html`Nama lengkapnya: <b>${organization} · ${f.name.trim()}</b>` : `Cukup nama cabangnya. ${organization} ditambahkan otomatis.`}><${Input} value=${f.name} onInput=${set('name')} disabled=${!owner} invalid=${!!fields.name} maxlength="80" placeholder="Outlet - Buduk" /><//>
      <${Field} label="Lokasi" error=${fields.location} hint="Tempel link Google Maps (tombol Bagikan), atau tulis alamatnya."><${Input} value=${f.location} onInput=${set('location')} invalid=${!!fields.location} placeholder="https://maps.app.goo.gl/… atau Jl. …" maxlength="600" /><//>
      ${outlet && f.location === (outlet.location ?? '') ? html`<div><${MapsLink} outlet=${outlet} label="Lihat lokasi di Google Maps" /></div>` : null}
      <${Field} label="Nomor telepon (opsional)" error=${fields.phone}><${Input} type="tel" value=${f.phone} onInput=${set('phone')} invalid=${!!fields.phone} /><//>
      <div class="grid-2">${time('open_time', 'Jam buka')}${time('close_time', 'Jam tutup')}</div>
      ${time('closing_start_time', 'Tutup toko boleh dimulai pukul', 'Sebelum jam ini karyawan belum bisa memulai tutup toko. Kosongkan bila boleh kapan saja.')}
      <div class="grid-2">
        <${Field} label="Zona waktu" error=${fields.timezone}><${Select} value=${f.timezone} onChange=${set('timezone')} options=${ZONES} /><//>
        ${time('day_cutoff', 'Batas ganti hari')}
      </div>
      <p class="subtle">Pekerjaan sebelum jam batas ganti hari masih dihitung ke tanggal sebelumnya.</p>
      ${outlet && owner ? html`<div class="divider" />${outlet.status === 'active'
        ? html`<div><${Button} kind="danger" size="sm" onClick=${() => { setOff(true); }}>Nonaktifkan cabang<//></div>`
        : html`<div><${Button} size="sm" onClick=${() => status('active')}>Aktifkan lagi<//></div>`}` : null}
    </div>
    ${off ? html`<${ConfirmSheet} title=${'Nonaktifkan ' + outlet.name + '?'} kind="danger" confirmLabel="Ya, nonaktifkan" message="Karyawan tidak bisa lagi bekerja di cabang ini. Semua riwayatnya tetap tersimpan dan bisa dilihat Owner." onClose=${() => setOff(false)} onConfirm=${() => status('inactive')} />` : null}
  <//>`;
}

/** Tick boxes for the outlets a person works in. items: [{ id, name, status, granted, editable }] */
export function OutletChecks({ items, value, onChange, disabled }) {
  return html`<div class="grid-2 collapse">${items.map((o) => html`<label class="check module-check" style=${o.editable === false ? 'opacity:.6' : ''}>
    <input type="checkbox" checked=${value.includes(o.id)} disabled=${disabled || o.editable === false} onChange=${(e) => onChange(e.currentTarget.checked ? [...value, o.id] : value.filter((x) => x !== o.id))} />
    <${Icon} name="store" size="20" /><span>${o.name}${o.status === 'inactive' ? ' (nonaktif)' : ''}</span></label>`)}</div>`;
}

