// Employee home ("Hari Ini"): clock, attendance (place + selfie), the day's tasks, schedule.
import { html, useState, useEffect, useRef, useApi, api, toast, outlet, outletTz, syncClock, serverNow, timeOnly, dateOnly, rupiah, todayLocal } from '../lib.js';
import { Icon, Button, Loading, ErrorBox, Empty, Alert, Sheet, Field, Textarea, Badge, Photo } from '../ui.js';
import { CameraScreen, Fold } from '../kit.js';
import { StepList, ArrivalBadge, minutes, longDate, scheduleText, DAYS_SHORT, weekday, photoStamp, stagePhoto } from '../hr.js';
import { uploaded, retryUpload, removeUpload, forgetUploads } from '../upload.js';

function Clock() {
  const [now, setNow] = useState(serverNow());
  useEffect(() => { const t = setInterval(() => setNow(serverNow()), 1000); return () => clearInterval(t); }, []);
  const tz = outletTz();
  return html`<div class="clock" aria-live="off">
    <span class="time">${now.toLocaleTimeString('id-ID', { timeZone: tz, hour: '2-digit', minute: '2-digit' }).replace(':', '.')}</span>
    <span class="date">${now.toLocaleDateString('id-ID', { timeZone: tz, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}</span>
  </div>`;
}

const GEO_ERROR = {
  1: ['Izin lokasi ditolak', 'Buka pengaturan browser untuk halaman ini → Izin → Lokasi → Izinkan. Lalu tekan "Coba lagi".'],
  2: ['Lokasi tidak terbaca', 'Nyalakan Lokasi (GPS) di HP. Coba pindah ke dekat pintu atau jendela, lalu tekan "Coba lagi".'],
  3: ['GPS terlalu lama menjawab', 'Coba pindah ke dekat pintu atau jendela, lalu tekan "Coba lagi".'],
};

/**
 * Reads the position of the phone. The first answers are often inaccurate, so it keeps listening for
 * a few seconds and returns the best one (early when it is good enough).
 */
function readPosition(radius) {
  return new Promise((resolve, reject) => {
    if (!navigator.geolocation) { reject({ code: 2 }); return; }
    let best = null;
    let timer = null;
    let watch = null;
    const stop = (fn, v) => { clearTimeout(timer); navigator.geolocation.clearWatch(watch); fn(v); };
    const good = Math.max(20, Math.min(50, radius / 2));
    watch = navigator.geolocation.watchPosition((p) => {
      const c = { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: Math.round(p.coords.accuracy) };
      if (!best || c.accuracy < best.accuracy) best = c;
      if (best.accuracy <= good) stop(resolve, best);
    }, (e) => { if (!best || e.code === 1) stop(reject, e); }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
    timer = setTimeout(() => (best ? stop(resolve, best) : stop(reject, { code: 3 })), 15000);
  });
}

/** Clock-in / clock-out: place → selfie → done. The time is always the server's. */
function AttendanceSheet({ mode, rules, onClose, onDone }) {
  const label = mode === 'in' ? 'Absen Masuk' : 'Absen Pulang';
  const [place, setPlace] = useState(rules.location ? { state: 'reading' } : { state: 'off' });
  const [note, setNote] = useState('');
  const [noteOpen, setNoteOpen] = useState(false);
  const [camera, setCamera] = useState(false);
  const [err, setErr] = useState(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  const locate = async () => {
    setPlace({ state: 'reading' });
    setErr(null);
    let geo;
    try {
      geo = await readPosition(rules.radius_m);
    } catch (e) {
      const [title, text] = GEO_ERROR[e?.code] || GEO_ERROR[2];
      if (alive.current) setPlace({ state: 'error', title, text });
      return;
    }
    try {
      const r = await api('attendance/check-location', { method: 'POST', body: geo });
      if (alive.current) setPlace({ state: r.ok ? 'ok' : 'far', geo, title: r.ok ? 'Lokasi sesuai' : r.code === 'outside_location' ? 'Anda di luar lokasi toko' : 'Lokasi belum pasti', text: r.message, distance: r.distance_m });
    } catch (e) {
      if (alive.current) setPlace({ state: 'error', title: 'Lokasi belum bisa diperiksa', text: e.message });
    }
  };
  useEffect(() => { if (rules.location) locate(); }, []);

  // The selfie travels while the employee still looks at it, so "Absen sekarang" only has to send its number.
  const selfie = useRef(null);
  const lost = useRef(false); // the last try got no answer
  const drop = () => { if (selfie.current) removeUpload(selfie.current); selfie.current = null; };
  useEffect(() => drop, []);
  const shot = (file, info) => { drop(); selfie.current = stagePhoto('attendance', file, info); };
  const send = async (file, info) => {
    const geo = place.geo || {};
    let photoId;
    const j = selfie.current;
    if (file && j) {
      if (j.state === 'failed') retryUpload(j);
      const say = () => info.status(j.state !== 'sending' ? 'Mengunggah foto…' : j.progress >= 100 ? 'Menyimpan foto…' : `Mengunggah foto ${j.progress}%`);
      say();
      const t = setInterval(say, 200);
      try { photoId = (await uploaded(j)).id; } finally { clearInterval(t); }
      info.status('Mencatat absen…');
    }
    let a;
    try {
      a = await api(mode === 'in' ? 'attendance/clock-in' : 'attendance/clock-out', { method: 'POST', body: { lat: geo.lat, lng: geo.lng, accuracy: geo.accuracy, note: note.trim() || null, photo_id: photoId } });
    } catch (e) {
      // The first try did arrive, only its answer was lost.
      const noted = mode === 'in' ? e.code === 'already_clocked_in' : e.code === 'already_clocked_out' || (lost.current && e.code === 'not_clocked_in');
      lost.current = !e.status || e.status >= 500;
      if (noted || e.code === 'already_clocked_out') { toast(noted ? label + ' Anda sudah tercatat.' : e.message, noted ? 'success' : 'error'); onDone(); onClose(); return; }
      throw e;
    }
    forgetUploads((x) => x === j);
    selfie.current = null;
    toast(`${label} tercatat pukul ${timeOnly(mode === 'in' ? a.clock_in_at : a.clock_out_at)}.`, 'success');
    setCamera(false);
    onDone();
    onClose();
  };
  const direct = async () => { setErr(null); try { await send(null, null); } catch (e) { setErr(e); } };
  const ready = place.state === 'ok' || place.state === 'off';

  return html`<${Sheet} title=${label} onClose=${onClose} guard=${false} footer=${html`
      ${rules.photo ? html`<${Button} kind="primary" size="lg" block icon="camera" disabled=${!ready} onClick=${() => { setCamera(true); }}>Ambil foto wajah<//>`
        : html`<${Button} kind="primary" size="lg" block icon="check" disabled=${!ready} onClick=${direct}>${label} sekarang<//>`}`}>
    <div class="stack">
      ${place.state === 'off' ? null : html`<div class=${'geo ' + place.state} role="status">
        <span class="dot">${place.state === 'reading' ? html`<span class="spinner" />` : html`<${Icon} name=${place.state === 'ok' ? 'checkCircle' : 'alert'} />`}</span>
        <span class="grow"><b>${place.state === 'reading' ? 'Memeriksa lokasi Anda…' : place.title}</b>
          <small>${place.state === 'reading' ? 'Tunggu sebentar. Kalau HP bertanya, tekan "Izinkan".' : place.state === 'ok' ? `Jarak ${place.distance ?? 0} meter dari toko.` + (place.text ? ' ' + place.text : '') : place.text}</small></span>
      </div>`}
      ${place.state === 'far' || place.state === 'error' ? html`<${Button} block icon="refresh" onClick=${locate}>Coba lagi<//>` : null}
      ${noteOpen ? html`<${Field} label="Catatan"><${Textarea} value=${note} onInput=${setNote} rows="2" maxlength="255" placeholder=${mode === 'in' ? 'Misalnya: ban bocor di jalan' : 'Misalnya: pulang lebih awal, sudah izin Admin'} /><//>`
        : html`<button type="button" class="link-btn" onClick=${() => setNoteOpen(true)}><${Icon} name="edit" size="16" class="" /> Tambah catatan</button>`}
      ${err ? html`<${Alert} kind="danger">${err.message}${err.details?.blockers?.length ? html`<ul class="plain-list">${err.details.blockers.map((b) => html`<li>${b.message}</li>`)}</ul>` : null}<//>` : null}
    </div>
    ${camera ? html`<${CameraScreen} title=${label} hint="Pastikan wajah terlihat jelas" facing="user" stamp=${photoStamp(label, place.distance != null ? place.distance + ' m dari toko' : null)}
      doneLabel=${label + ' sekarang'} maxSide=${1080} onShot=${shot} onDrop=${drop} onDone=${send} onClose=${() => setCamera(false)} />` : null}
  <//>`;
}

function WeekStrip({ week }) {
  return html`<div class="week">
    ${week.map((d) => html`<div class=${'wk' + (d.date === todayLocal() ? ' today' : '') + (d.scheduled ? '' : ' off')}>
      <span class="d">${DAYS_SHORT[weekday(d.date)]}</span>
      <span class="n">${Number(d.date.slice(8))}</span>
      <span class="h">${d.scheduled ? d.start_local : 'Libur'}</span>
    </div>`)}
  </div>`;
}

export function Today() {
  const { data, error, loading, reload } = useApi('today');
  const [sheet, setSheet] = useState(null);
  useEffect(() => { if (data?.server_time) syncClock(data.server_time); }, [data]);
  // Keep the page fresh when the employee comes back to it (e.g. after the POS tab).
  useEffect(() => {
    const on = () => { if (document.visibilityState === 'visible') reload(); };
    document.addEventListener('visibilitychange', on);
    return () => document.removeEventListener('visibilitychange', on);
  }, [reload]);
  // The page opens the next step by itself when its time comes (clock-in hour, closing hour).
  const flow = data?.flow;
  const opensAt = flow?.clock_in_window?.code === 'too_early' ? flow.clock_in_window.opens_at : flow?.attendance?.status === 'open' && !flow.closing.allowed ? flow.closing.opens_at : null;
  useEffect(() => {
    if (!opensAt) return undefined;
    const ms = Date.parse(opensAt.replace(' ', 'T') + 'Z') - serverNow().getTime();
    if (ms < 0 || ms > 20 * 3600e3) return undefined;
    const t = setTimeout(reload, ms + 1500);
    return () => clearTimeout(t);
  }, [opensAt]);

  if (loading && !data) return html`<${Loading} rows=${5} />`;
  if (error && !data) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  if (data.not_employee) {
    return html`<${Empty} icon="user" title="Akun Anda belum terdaftar sebagai karyawan">
      Minta Owner atau Admin mendaftarkan Anda di menu <b>Karyawan</b>. Setelah itu halaman ini berisi absensi dan tugas harian Anda.<//>`;
  }
  const f = data.flow;
  const a = f.attendance;
  const est = data.estimate;

  return html`<div class="stack-lg">
    <section class="card hero">
      <div class="between hero-top">
        <div><h1>Halo, ${data.employee.full_name.split(' ')[0]}</h1>
          ${outlet().items.length > 1 ? html`<span class="subtle"><${Icon} name="store" size="14" class="" /> ${f.outlet.name}</span><br />` : null}
          <span class="subtle">Jadwal ${f.work_date === data.today ? 'hari ini' : longDate(f.work_date)}: <b>${scheduleText(f.schedule)}</b></span></div>
        <${Clock} />
      </div>
      ${a ? html`<div class="att-line">
        <span><${Icon} name="login" size="16" class="" /> Masuk <b>${timeOnly(a.clock_in_at)}</b></span>
        ${a.clock_out_at ? html`<span><${Icon} name="logout" size="16" class="" /> Pulang <b>${timeOnly(a.clock_out_at)}</b></span>` : null}
        <${ArrivalBadge} a=${a} />
      </div>` : null}
      ${f.phase === 'finished' ? html`<p class=${'hero-note' + (f.complete ? ' ok' : '')}><${Icon} name=${f.complete ? 'checkCircle' : 'alert'} size="16" class="" /> ${f.complete ? `Sesi kerja selesai. Kerja ${minutes(a.worked_minutes)}. Terima kasih!` : 'Sesi kerja sudah ditutup, tetapi ada langkah yang belum lengkap.'}</p>` : null}
      ${a && a.status === 'open' && f.work_date !== data.today ? html`<${Alert} kind="warning">Anda masih di sesi kerja ${longDate(f.work_date)}. Selesaikan tutup toko dulu; tidak perlu absen masuk lagi.<//>` : null}
    </section>

    ${f.phase === 'running' ? html`
      <section class="card closing-wait"><span class="dot"><${Icon} name="clock" /></span>
        <div class="grow"><h2>Tutup toko</h2><p>${f.closing.message}</p></div></section>
      <${Fold} icon="checkCircle" title="Buka toko selesai" hint=${f.opening.length + ' dari ' + f.opening.length + ' langkah'}><${StepList} bare phase="opening" steps=${f.opening} flow=${f} /><//>`
    : f.phase === 'opening' ? html`<section class="card"><${StepList} phase="opening" steps=${f.opening} flow=${f} onClock=${setSheet} /></section>
      ${f.can.clock_out && f.closing.steps ? html`<section class="card"><${StepList} phase="closing" steps=${f.closing.steps} flow=${f} onClock=${setSheet} /></section>` : null}`
    : html`<section class="card"><${StepList} phase="closing" steps=${f.closing.steps} flow=${f} onClock=${f.phase === 'closing' ? setSheet : null} /></section>
      <${Fold} icon="checkCircle" title="Buka toko" hint=${f.opening.filter((s) => s.done).length + ' dari ' + f.opening.length + ' langkah selesai'}><${StepList} bare phase="opening" steps=${f.opening} flow=${f} /><//>`}

    <${Fold} icon="calendar" title="Jadwal 7 hari" hint=${'Hari ini ' + scheduleText(data.week[0])}><${WeekStrip} week=${data.week} /><//>
    ${est?.configured ? html`<a class="card list-item" href="#/gaji"><${Icon} name="wallet" class="icon muted" />
      <span class="grow"><span class="title" style="display:block">Perkiraan gaji ${rupiah(est.net)}</span><span class="meta">${dateOnly(est.period_start)} – ${dateOnly(est.period_end)} · belum final</span></span><${Icon} name="chevR" class="chev" /></a>` : null}
    ${sheet ? html`<${AttendanceSheet} mode=${sheet} rules=${data.rules} onClose=${() => setSheet(null)} onDone=${reload} />` : null}
  </div>`;
}

/** Photo and place of one clock-in or clock-out (shown to the Admin and the employee). */
export function Evidence({ label, at, e, source, note, onView }) {
  if (!at) return null;
  return html`<div class="evidence">
    ${e?.photo ? html`<${Photo} src=${e.photo} alt=${'Foto ' + label} onClick=${() => onView?.(e.photo, label)} />` : html`<span class="thumb photo-missing"><${Icon} name="user" /></span>`}
    <div class="grow">
      <b>${label} ${timeOnly(at)}</b>
      <div class="row-wrap" style="gap:6px">
        ${source === 'admin' ? html`<${Badge} kind="info" plain>Dicatat Admin<//>` : null}
        ${e?.photo && e.photo_live === false ? html`<${Badge} kind="warning" plain>Bukan kamera langsung<//>` : null}
        ${e?.distance_m != null ? html`<${Badge} plain>${e.distance_m} m dari toko<//>` : null}
      </div>
      ${e?.lat ? html`<a class="subtle" href=${`https://www.google.com/maps?q=${e.lat},${e.lng}`} target="_blank" rel="noopener noreferrer">Lihat di peta</a>` : null}
      ${note ? html`<div class="subtle">Catatan: ${note}</div>` : null}
    </div>
  </div>`;
}
