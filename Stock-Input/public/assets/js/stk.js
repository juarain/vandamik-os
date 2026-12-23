// Shared pieces of VAN DAMIK STOCK INPUT: status badges, dates, date ranges, photos.
import { html, useState, session, api, dateOnly, todayLocal, addDays, serverNow, outletTz } from './lib.js';
import { Icon, Button, Badge, Photo, Select, Input, Field } from './ui.js';
import { CameraScreen } from './kit.js';
import { addUpload, UploadTile } from './upload.js';

export const DAYS = ['', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
export const DAYS_SHORT = ['', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

/** Weekday (1 = Senin … 7 = Minggu) of a local business date "YYYY-MM-DD". */
function weekday(date) {
  const [y, m, d] = date.split('-').map(Number);
  const w = new Date(Date.UTC(y, m - 1, d, 12)).getUTCDay();
  return w === 0 ? 7 : w;
}
export const longDate = (date) => (date ? DAYS[weekday(date)] + ', ' + dateOnly(date) : '—');

const badge = (map) => ({ status }) => { const [k, l] = map[status] || ['', status]; return html`<${Badge} kind=${k}>${l}<//>`; };

export const OrderBadge = badge({ waiting: ['info', 'Belum dicek'], draft: ['warning', 'Sedang dicek'], submitted: ['info', 'Menunggu Admin'], rejected: ['danger', 'Cek ulang'], approved: ['success', 'Selesai'], cancelled: ['', 'Dibatalkan'] });
export const CountBadge = badge({ new: ['', 'Belum dihitung'], draft: ['warning', 'Sedang dihitung'], submitted: ['info', 'Menunggu Admin'], approved: ['success', 'Disetujui'], rejected: ['danger', 'Hitung ulang'] });
export const ReportBadge = badge({ open: ['warning', 'Belum ditangani'], done: ['success', 'Sudah ditangani'], cancelled: ['', 'Dibatalkan'] });

/** Text printed on a photo taken in the app: what, who, when (server time). */
export function photoStamp(...lines) {
  return () => {
    const t = serverNow().toLocaleString('id-ID', { timeZone: outletTz(), weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    return [...lines.filter(Boolean), session.me.user.name + ' · ' + t];
  };
}

/** Multipart body for a photo. */
export function photoForm(file, info, fields = {}) {
  const form = new FormData();
  for (const [k, v] of Object.entries(fields)) if (v !== null && v !== undefined && v !== '') form.append(k, v);
  if (file) form.append('file', file, file.name || 'foto.jpg');
  if (info) form.append('photo_live', info.live ? '1' : '0');
  return form;
}

/** Small photos in a row; tap to enlarge, x to delete. uploads = photos that are still on their way. */
export function PhotoRow({ photos, uploads = [], onView, onRemove, onRemoved }) {
  const [gone, setGone] = useState(null);
  if (!photos?.length && !uploads.length) return null;
  const remove = async (p) => { setGone(p.id); try { await onRemove(p); } finally { setGone(null); } };
  return html`<div class="photo-row">
    ${(photos || []).map((p) => html`<div class=${'ph' + (gone === p.id ? ' is-busy' : '')} key=${p.id}>
      <${Photo} src=${p.url} onClick=${() => onView(p.url)} alt="Foto" />
      ${onRemove ? html`<button type="button" class="ph-x" aria-label="Hapus foto" disabled=${gone !== null} onClick=${() => remove(p)}>${gone === p.id ? html`<span class="spinner" />` : html`<${Icon} name="x" size="14" />`}</button>` : null}
    </div>`)}
    ${uploads.map((j) => html`<${UploadTile} key=${j.key} job=${j} onRemove=${onRemoved} />`)}
  </div>`;
}

/**
 * Button that opens the camera; the photo starts uploading at once and the user goes on working.
 *   to: { group, meta, path, remove }  where the photo goes; remove(id) = address to delete it again
 */
export function PhotoButton({ to, label, title, hint, stamp, kind = '', block, onTaken }) {
  const [open, setOpen] = useState(false);
  const taken = async (file, info) => {
    addUpload({
      group: to.group, meta: to.meta, file,
      send: (j, net) => api(to.path, { method: 'POST', form: photoForm(file, info, { upload_key: j.key }), ...net }),
      discard: (r) => api(to.remove(r.photo.id), { method: 'DELETE' }),
      photo: (r) => r.photo.url,
    });
    onTaken?.();
  };
  return html`<${Button} kind=${kind} block=${block} icon="camera" onClick=${() => { setOpen(true); }}>${label}<//>
    ${open ? html`<${CameraScreen} title=${title || label} hint=${hint} stamp=${stamp} onDone=${taken} onClose=${() => setOpen(false)} />` : null}`;
}

function rangeOf(key) {
  const t = todayLocal();
  const first = t.slice(0, 8) + '01';
  if (key === 'today') return { from: t, to: t };
  if (key === 'month') return { from: first, to: t };
  if (key === 'last_month') return { from: addDays(first, -1).slice(0, 8) + '01', to: addDays(first, -1) };
  if (key === '30') return { from: addDays(t, -29), to: t };
  return { from: addDays(t, -6), to: t };
}

/** [range, control]: one dropdown; the two date fields only appear for "Pilih tanggal". */
export function useRange(initial = '7', onChange) {
  const [key, setKey] = useState(initial);
  const [range, setRange] = useState(rangeOf(initial));
  const put = (r) => { setRange(r); onChange?.(); };
  const control = html`<div class="stack-sm">
    <${Select} aria-label="Rentang tanggal" value=${key} onChange=${(k) => { setKey(k); if (k !== 'custom') put(rangeOf(k)); }} options=${[
      { value: 'today', label: 'Hari ini' }, { value: '7', label: '7 hari terakhir' }, { value: '30', label: '30 hari terakhir' },
      { value: 'month', label: 'Bulan ini' }, { value: 'last_month', label: 'Bulan lalu' }, { value: 'custom', label: 'Pilih tanggal…' },
    ]} />
    ${key === 'custom' ? html`<div class="toolbar-row">
      <${Field} label="Dari"><${Input} type="date" value=${range.from} max=${range.to} onInput=${(v) => v && put({ ...range, from: v })} /><//>
      <${Field} label="Sampai"><${Input} type="date" value=${range.to} min=${range.from} onInput=${(v) => v && put({ ...range, to: v })} /><//>
    </div>` : null}
  </div>`;
  return [range, control];
}

/** 12.5000 → "12.5" for a number field that shows Indonesian decimals. */
export const plainQty = (v) => (v === null || v === undefined ? '' : String(Number(v)).replace('.', ','));
