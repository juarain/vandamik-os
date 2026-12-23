// Admin: what has to be done when opening and closing the store (required, photo rule, example photo, order).
import { html, useState, useEffect, useRef, useApi, api, toast, outlet, allOutlets, dateOnly, todayLocal } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Field, Input, Textarea, Switch, Badge, PageHead, Sheet, ConfirmSheet, SubNav, Photo, MoveButtons, Segmented, Select } from '../ui.js';
import { useDraft, DraftNote, PhotoPick } from '../kit.js';
import { REPORT_KINDS, DAYS, DAYS_SHORT, photoForm, sendStaged } from '../hr.js';

const SCOPES = [{ value: 'opening', label: 'Buka Toko' }, { value: 'closing', label: 'Tutup Toko' }, { value: 'both', label: 'Keduanya' }];

// A new task asks for a photo unless the Admin switches it off; an existing task keeps its own setting.
const blank = (item, kind) => ({
  kind: item?.kind || kind, title: item?.title || '', category: item?.category || '', description: item?.description || '', instructions: item?.instructions || '',
  is_required: item ? item.is_required : true, photo_required: item ? item.photo_required : true, photo_min: item?.photo_min || 1, is_active: item ? item.is_active : true,
  freq: item?.schedule.freq || 'daily', freq_days: item?.schedule.freq_days || [], positions: item?.positions || [],
  freq_every: item?.schedule.every ? String(item.schedule.every) : '', freq_start: item?.schedule.start || todayLocal(),
  outlet_id: item ? item.outlet_id : outlet().covers_all ? null : outlet().current?.id ?? null,
});

const FREQ = [{ value: 'daily', label: 'Setiap hari' }, { value: 'weekly', label: 'Setiap minggu, pada hari tertentu' }, { value: 'monthly', label: 'Setiap bulan, pada tanggal tertentu' }, { value: 'interval', label: 'Setiap beberapa hari' }, { value: 'dates', label: 'Tanggal tertentu saja' }];
const MAX_EVERY = 365;

/** The next few due dates of "every N days from start", from today on — the same sum the server makes. */
export function intervalDates(every, start, from, n = 3) {
  const day = (s) => Math.round(Date.UTC(+s.slice(0, 4), +s.slice(5, 7) - 1, +s.slice(8, 10)) / 864e5);
  const iso = (d) => new Date(d * 864e5).toISOString().slice(0, 10);
  const e = Number(every);
  if (!Number.isInteger(e) || e < 1 || e > MAX_EVERY || !/^\d{4}-\d{2}-\d{2}$/.test(start || '')) return [];
  const diff = day(from) - day(start);
  let d = diff <= 0 ? day(start) : day(start) + Math.ceil(diff / e) * e;
  const out = [];
  for (let i = 0; i < n; i++, d += e) out.push(iso(d));
  return out;
}
export const TASK_STATUS = { upcoming: ['', 'Belum waktunya'], due: ['warning', 'Perlu dikerjakan'], done: ['success', 'Sudah dikerjakan'], late: ['danger', 'Terlambat'] };

/** When the task is due: every day, on weekdays, on dates of the month, every N days, or on chosen dates. */
function ScheduleFields({ f, set, error, fe = {} }) {
  const [date, setDate] = useState('');
  const has = (d) => f.freq_days.includes(d);
  const toggle = (d) => set({ freq_days: has(d) ? f.freq_days.filter((x) => x !== d) : [...f.freq_days, d].sort((a, b) => (a < b ? -1 : 1)) });
  const chip = (d, label, name) => html`<button type="button" key=${d} class=${'pick' + (has(d) ? ' on' : '')} aria-pressed=${has(d)} aria-label=${name} onClick=${() => toggle(d)}>${label}</button>`;
  return html`<div class="stack-sm">
    <${Field} label="Kapan dikerjakan" error=${error}><${Select} value=${f.freq} onChange=${(v) => set({ freq: v, freq_days: [], freq_start: f.freq_start || todayLocal() })} options=${FREQ} /><//>
    ${f.freq === 'interval' ? html`<${IntervalFields} f=${f} set=${set} fe=${fe} />` : null}
    ${f.freq === 'weekly' ? html`<div class="picks week-picks" role="group" aria-label="Pilih hari">${[1, 2, 3, 4, 5, 6, 7].map((d) => chip(d, DAYS_SHORT[d], DAYS[d]))}</div>` : null}
    ${f.freq === 'monthly' ? html`<div class="picks month-picks" role="group" aria-label="Pilih tanggal">${Array.from({ length: 31 }, (_, i) => chip(i + 1, i + 1, 'Tanggal ' + (i + 1)))}</div>
      <span class="subtle">Di bulan yang lebih pendek, tanggal 29–31 jatuh di hari terakhir bulan itu.</span>` : null}
    ${f.freq === 'dates' ? html`<div class="row" style="gap:8px"><${Input} type="date" aria-label="Tambah tanggal" value=${date} min=${todayLocal()} onInput=${setDate} /><${Button} icon="plus" disabled=${!date || has(date)} onClick=${() => { toggle(date); setDate(''); }}>Tambah<//></div>
      ${f.freq_days.length ? html`<div class="picks">${f.freq_days.map((d) => html`<button type="button" key=${d} class="pick on" aria-label=${'Hapus ' + dateOnly(d)} onClick=${() => toggle(d)}>${dateOnly(d)} <${Icon} name="x" size="14" class="" /></button>`)}</div>` : null}` : null}
  </div>`;
}

function IntervalFields({ f, set, fe }) {
  const every = Number(f.freq_every);
  const ok = f.freq_every !== '' && Number.isInteger(every) && every >= 1 && every <= MAX_EVERY;
  const next = ok ? intervalDates(every, f.freq_start, todayLocal()) : [];
  return html`<div class="stack-sm">
    <div class="row" style="gap:8px;align-items:flex-start">
      <${Field} label="Setiap berapa hari" error=${fe.freq_every || (f.freq_every !== '' && !ok ? 'Isi angka 1 sampai ' + MAX_EVERY + ' hari.' : null)} hint=${'1 sampai ' + MAX_EVERY + ' hari'}>
        <div class="row" style="gap:8px"><span>Setiap</span><${Input} inputmode="numeric" aria-label="Jarak hari" style="width:5.5em" value=${f.freq_every} onInput=${(v) => set({ freq_every: v.replace(/\D/g, '').slice(0, 3) })} placeholder="3" /><span>hari</span></div><//>
      <${Field} label="Mulai tanggal" error=${fe.freq_start}><${Input} type="date" aria-label="Mulai tanggal" value=${f.freq_start} onInput=${(v) => set({ freq_start: v })} /><//>
    </div>
    ${next.length ? html`<span class="subtle" data-testid="interval-summary"><b>${every === 1 ? 'Setiap hari' : 'Setiap ' + every + ' hari'}</b>, mulai ${dateOnly(f.freq_start)}. Jadwal berikutnya: ${next.map(dateOnly).join(', ')}, …</span>` : null}
  </div>`;
}

/** For which job titles the task is meant; none chosen = everybody. */
function PositionFields({ f, set, positions, error }) {
  const all = [...new Set([...positions, ...f.positions])];
  if (!all.length) return null;
  const toggle = (p) => set({ positions: f.positions.includes(p) ? f.positions.filter((x) => x !== p) : [...f.positions, p] });
  return html`<${Field} label="Untuk siapa" hint=${f.positions.length ? 'Hanya jabatan yang dipilih' : 'Semua karyawan yang bertugas. Pilih jabatan kalau hanya untuk sebagian.'} error=${error}>
    <div class="picks" role="group">${all.map((p) => html`<button type="button" key=${p} class=${'pick' + (f.positions.includes(p) ? ' on' : '')} aria-pressed=${f.positions.includes(p)} onClick=${() => toggle(p)}>${p}</button>`)}</div><//>`;
}

function ItemSheet({ kind, item, categories, positions, onClose, onDone }) {
  const [f, setF, draft] = useDraft(item ? 'tugas4-' + item.id : 'tugas4-baru-' + kind, () => blank(item, kind));
  const [picture, setPicture] = useState(null); // number of the photo that was sent before the task exists
  const [sending, setSending] = useState(null);
  const [example, setExample] = useState(item?.example_photo || null);
  const [del, setDel] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const set = (patch) => setF({ ...f, ...patch });
  const save = async () => {
    setBusy(true);
    setErr(null);
    const body = { ...f, category: f.category.trim() || null, description: f.description.trim() || null, instructions: f.instructions.trim() || null, photo_min: f.photo_required ? Number(f.photo_min) || 1 : null, outlet_id: f.outlet_id ? Number(f.outlet_id) : null, example_upload_id: picture,
      freq_every: f.freq === 'interval' && f.freq_every !== '' ? Number(f.freq_every) : undefined, freq_start: f.freq === 'interval' ? f.freq_start : undefined };
    try {
      await (item ? api('checklists/' + item.id, { method: 'PUT', body }) : api('checklists', { method: 'POST', body }));
      draft.clear();
      toast('Tugas tersimpan.', 'success');
      onDone();
      onClose();
    } catch (e) {
      if (e.code === 'photo_unavailable' || e.code === 'photo_expired') setPicture(null);
      setErr(e);
      setBusy(false);
    }
  };
  const upload = async (file, net) => {
    if (!item) { setPicture((await sendStaged('checklist_example', file, net)).id); return; }
    const r = await api(`checklists/${item.id}/example`, { method: 'POST', form: photoForm(file), ...net });
    setExample(r.example_photo);
    toast('Contoh foto tersimpan.', 'success');
    onDone();
  };
  const remove = async () => {
    if (!item) { setPicture(null); return; }
    await api(`checklists/${item.id}/example`, { method: 'DELETE' });
    setExample(null);
    onDone();
  };
  const fe = err?.fields || {};
  return html`<${Sheet} title=${item ? 'Ubah tugas' : 'Tugas baru'} onClose=${busy ? null : onClose}
    footer=${html`${item ? html`<${Button} kind="ghost" class="btn-icon" icon="trash" aria-label="Hapus tugas" disabled=${busy} onClick=${() => { setDel(true); }} />` : html`<${Button} disabled=${busy} onClick=${() => { onClose(); }}>Batal<//>`}<${Button} kind="primary" loading=${busy} disabled=${sending === 'sending' || (!item && sending === 'failed')} onClick=${save}>${sending === 'sending' ? 'Menunggu foto…' : 'Simpan'}<//>`}>
    <div class="stack">
      <${DraftNote} draft=${draft} />
      <${Field} label="Nama tugas" error=${fe.title}><${Input} value=${f.title} onInput=${(v) => set({ title: v })} maxlength="120" placeholder="Misalnya: Bersihkan meja kasir" /><//>
      <${Field} label="Dikerjakan di laporan" error=${fe.kind} hint=${f.kind === 'both' ? 'Satu tugas ini muncul di Laporan Buka Toko dan Laporan Tutup Toko.' : item && item.kind !== f.kind ? 'Tugas dipindah. Cara mengerjakan, contoh foto, dan laporan lama tetap ada.' : null}>
        <${Segmented} label="Dikerjakan di laporan" value=${f.kind} onChange=${(v) => set({ kind: v })} options=${SCOPES} /><//>
      <${ScheduleFields} f=${f} set=${set} error=${fe.freq || fe.freq_days} fe=${fe} />
      <${PositionFields} f=${f} set=${set} positions=${positions} error=${fe.positions} />
      ${outlet().items.length > 1 ? html`<${Field} label="Cabang" error=${fe.outlet_id}><${Select} value=${f.outlet_id ?? ''} onChange=${(v) => set({ outlet_id: v || null })} placeholder=${outlet().covers_all ? 'Semua cabang' : undefined}
        options=${outlet().items.map((o) => ({ value: o.id, label: o.name }))} /><//>` : null}
      <${Field} label="Cara mengerjakan (boleh kosong)"><${Textarea} value=${f.instructions} onInput=${(v) => set({ instructions: v })} maxlength="1000" rows="2" placeholder="Misalnya: lap dengan kain basah, lalu keringkan" /><//>
      <div class="field"><label>Contoh foto yang benar</label>
        <${PhotoPick} camera label="Pilih foto" hint="Foto kotak 1:1. Karyawan melihatnya saat mengerjakan tugas ini." alt="Contoh foto"
          src=${item && example ? html`<${Photo} src=${example} class="" alt="Contoh foto" />` : null} upload=${upload} remove=${remove} onState=${setSending} />
      </div>
      <${Switch} label="Wajib pakai foto" hint="Karyawan mengambil foto langsung dari kamera" checked=${f.photo_required} onChange=${(v) => set({ photo_required: v })} />
      ${f.photo_required ? html`<${Field} label="Berapa foto?" error=${fe.photo_min}><${Input} inputmode="numeric" value=${f.photo_min} onInput=${(v) => set({ photo_min: v.replace(/\D/g, '').slice(0, 2) })} /><//>` : null}
      <${Switch} label="Wajib dikerjakan" hint="Laporan tidak bisa dikirim sebelum tugas ini selesai" checked=${f.is_required} onChange=${(v) => set({ is_required: v })} />
      <${Field} label="Kelompok (boleh kosong)" hint="Misalnya: Kebersihan, Peralatan"><${Input} value=${f.category} onInput=${(v) => set({ category: v })} maxlength="60" list="kelompok-tugas" /><//>
      <datalist id="kelompok-tugas">${categories.map((c) => html`<option value=${c} />`)}</datalist>
      ${f.description ? html`<${Field} label="Keterangan tambahan"><${Textarea} value=${f.description} onInput=${(v) => set({ description: v })} maxlength="500" rows="2" /><//>` : null}
      ${item ? html`<${Switch} label="Aktif" hint="Tugas nonaktif tidak muncul di laporan baru" checked=${f.is_active} onChange=${(v) => set({ is_active: v })} />` : null}
      ${err && !err.fields ? html`<${ErrorBox} error=${err} />` : null}
    </div>
    ${del ? html`<${ConfirmSheet} title="Hapus tugas ini?" message=${'"' + item.title + '" tidak muncul lagi di laporan baru. Laporan lama tetap utuh.'} kind="danger" confirmLabel="Hapus"
      onClose=${() => setDel(false)} onConfirm=${async () => { await api('checklists/' + item.id, { method: 'DELETE' }); draft.clear(); toast('Tugas dihapus.', 'success'); onDone(); setTimeout(onClose, 0); }} />` : null}
  <//>`;
}

/**
 * The order of the tasks: drag the handle, press the arrows, or use the arrow keys on the handle. The new order is
 * on the screen at once and saved in the background; when saving fails the stored order comes back.
 */
function useOrder(items, save) {
  const [ids, setIds] = useState(null); // null = the order from the server
  const [drag, setDrag] = useState(null); // { from, to, dy, h }
  const [saving, setSaving] = useState(false);
  const rows = useRef(new Map());
  const live = useRef(null);
  const next = useRef(null);
  const running = useRef(false);
  const list = ids ? ids.map((id) => items.find((i) => i.id === id)).filter(Boolean).concat(items.filter((i) => !ids.includes(i.id))) : items;

  const store = async (order) => {
    setIds(order);
    next.current = order;
    if (running.current) return; // the newest order goes out when the running one is done
    running.current = true;
    setSaving(true);
    try {
      while (next.current) { const now = next.current; next.current = null; await save(now); }
    } catch (e) { next.current = null; toast('Urutan belum tersimpan. ' + e.message, 'error'); }
    running.current = false;
    setIds(null);
    setSaving(false);
  };
  const move = (from, to) => {
    if (to < 0 || to >= list.length || to === from) return;
    const order = list.map((i) => i.id);
    order.splice(to, 0, order.splice(from, 1)[0]);
    store(order);
  };

  const place = () => {
    const d = live.current;
    const dy = d.y - d.startY + (window.scrollY - d.scroll);
    const middle = d.boxes[d.from].top + d.boxes[d.from].height / 2 + dy;
    const at = d.boxes.findIndex((b) => middle < b.top + b.height);
    d.to = at < 0 ? d.boxes.length - 1 : at;
    setDrag({ from: d.from, to: d.to, dy, h: d.boxes[d.from].height });
  };
  const finish = (keep) => {
    const d = live.current;
    if (!d) return;
    clearInterval(d.timer);
    live.current = null;
    setDrag(null);
    if (keep) move(d.from, d.to);
  };
  useEffect(() => () => { clearInterval(live.current?.timer); }, []);
  const handle = (idx) => ({
    onPointerDown: (e) => {
      if (e.button > 0 || live.current) return;
      e.preventDefault();
      e.currentTarget.focus({ preventScroll: true });
      try { e.currentTarget.setPointerCapture(e.pointerId); } catch { /* synthetic event */ }
      const boxes = list.map((i) => { const r = rows.current.get(i.id).getBoundingClientRect(); return { top: r.top, height: r.height }; });
      const d = { from: idx, to: idx, y: e.clientY, startY: e.clientY, scroll: window.scrollY, boxes, timer: null };
      // Near the edge of the screen the page moves along.
      d.timer = setInterval(() => { const step = d.y < 90 ? -9 : d.y > window.innerHeight - 110 ? 9 : 0; if (step) { window.scrollBy(0, step); place(); } }, 16);
      live.current = d;
      place();
    },
    onPointerMove: (e) => { if (live.current) { live.current.y = e.clientY; place(); } },
    onPointerUp: () => finish(true),
    onPointerCancel: () => finish(false),
    onKeyDown: (e) => {
      const dir = { ArrowUp: -1, ArrowDown: 1 }[e.key];
      if (e.key === 'Escape') finish(false);
      if (dir) { e.preventDefault(); move(idx, idx + dir); }
    },
  });
  const style = (idx) => {
    if (!drag) return undefined;
    if (idx === drag.from) return `transform:translateY(${drag.dy}px)`;
    if (idx > drag.from && idx <= drag.to) return `transform:translateY(${-drag.h}px)`;
    if (idx < drag.from && idx >= drag.to) return `transform:translateY(${drag.h}px)`;
    return undefined;
  };
  return { list, drag, saving, move, handle, style, row: (id) => (el) => { if (el) rows.current.set(id, el); else rows.current.delete(id); } };
}

export function Checklists({ query }) {
  const kind = query.kind === 'closing' ? 'closing' : 'opening';
  const { data, error, reload } = useApi('checklists/' + kind, { all: '1' });
  const [edit, setEdit] = useState(null);
  const inactive = data ? data.items.filter((i) => !i.is_active) : [];
  const order = useOrder(data ? data.items.filter((i) => i.is_active) : [], async (ids) => { await api(`checklists/${kind}/reorder`, { method: 'POST', body: { ids } }); await reload(); });
  const active = order.list;
  const sortable = !!data?.can_reorder && active.length > 1;
  const row = (i, idx) => {
    const moves = i.is_active && sortable;
    return html`<li key=${i.id} class=${'task-row' + (moves && order.drag?.from === idx ? ' dragging' : '')} style=${moves ? order.style(idx) : undefined} ref=${moves ? order.row(i.id) : undefined}>
    ${moves ? html`<button type="button" class="grip" aria-label=${`Geser ${i.title}, urutan ${idx + 1} dari ${active.length}. Pakai panah atas atau bawah.`} title="Tahan lalu geser" ...${order.handle(idx)}><${Icon} name="grip" /></button>` : null}
    <button class="list-item top grow" onClick=${() => setEdit(i)}>
      ${i.example_photo ? html`<${Photo} src=${i.example_photo} class="thumb sm" alt="" />` : html`<span class="thumb sm photo-missing"><${Icon} name=${i.photo_required ? 'camera' : 'check'} /></span>`}
      <div class="grow"><div class="title">${i.title}</div>
        <div class="row-wrap" style="gap:6px;margin-top:3px">
          <span class="subtle">${[i.category, i.schedule.label, i.positions.length ? i.positions.join(', ') : null, outlet().items.length > 1 ? i.outlet_name || 'Semua cabang' : null].filter(Boolean).join(' · ')}</span>
          ${i.kind === 'both' ? html`<${Badge} plain>Buka dan tutup<//>` : null}
          ${i.status_today && i.schedule.freq !== 'daily' ? html`<${Badge} kind=${TASK_STATUS[i.status_today][0]} plain>${TASK_STATUS[i.status_today][1]}${i.status_today === 'upcoming' && i.next_due ? ', ' + dateOnly(i.next_due) : ''}<//>` : null}
          ${i.is_active && i.schedule.freq !== 'daily' && i.status_today !== 'upcoming' && (i.next_after || (!i.status_today && i.next_due)) ? html`<span class="subtle">berikutnya ${dateOnly(i.status_today ? i.next_after : i.next_due)}</span>` : null}
          ${i.is_required ? null : html`<${Badge} plain>Boleh dilewati<//>`}
          ${i.photo_required ? html`<${Badge} kind="info" plain>${i.photo_min} foto<//>` : null}
        </div></div>
    </button>
    ${moves ? html`<${MoveButtons} name=${i.title} first=${idx === 0} last=${idx === active.length - 1} onMove=${(dir) => { order.move(idx, idx + dir); }} />` : null}
  </li>`;
  };
  return html`<div class="stack">
    <${PageHead} title="Daftar Tugas" subtitle="Yang harus dikerjakan karyawan" actions=${html`<${Button} kind="primary" icon="plus" onClick=${() => setEdit('new')}>Tugas baru<//>`} />
    <div class="between task-nav"><${SubNav} items=${[{ href: '#/daftar-tugas?kind=opening', label: 'Buka toko', on: kind === 'opening' }, { href: '#/daftar-tugas?kind=closing', label: 'Tutup toko', on: kind === 'closing' }]} />
      <a class="btn btn-sm" href=${'#/daftar-tugas/preview?kind=' + kind}><${Icon} name="eye" />Preview</a></div>
    ${error && !data ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} />` : html`
      ${active.length === 0 ? html`<${Empty} icon="clipboard" title="Belum ada tugas">Tambahkan tugas untuk ${REPORT_KINDS[kind].toLowerCase()}.<//>` : html`
        <p class="subtle order-note" role="status">${!data.can_reorder ? (allOutlets() ? 'Pilih satu cabang di bagian atas untuk mengatur urutan tugasnya.' : 'Urutan cabang ini tidak bisa diubah.')
          : active.length > 1 ? (order.saving ? html`<span class="spinner" /> Menyimpan urutan…` : `Tahan ikon titik di kiri lalu geser, atau tekan panah, untuk mengatur urutan. Berlaku untuk ${outlet().items.length > 1 ? outlet().current.name : 'semua karyawan'}.`) : null}</p>
        <ul class=${'list card task-list' + (order.drag ? ' is-dragging' : '')}>${active.map(row)}</ul>`}
      ${inactive.length ? html`<div class="section-title">Nonaktif</div><ul class="list card">${inactive.map((i) => row(i, -1))}</ul>` : null}
      <p class="subtle">Ketuk tugas untuk mengubahnya, termasuk hari atau tanggalnya. Karyawan hanya melihat tugas yang jadwalnya hari itu. Laporan yang sudah dikirim tidak ikut berubah.</p>`}
    ${edit ? html`<${ItemSheet} kind=${kind} item=${edit === 'new' ? null : edit} positions=${data?.positions || []} categories=${[...new Set((data?.items || []).map((i) => i.category).filter(Boolean))]} onClose=${() => setEdit(null)} onDone=${reload} />` : null}
  </div>`;
}
