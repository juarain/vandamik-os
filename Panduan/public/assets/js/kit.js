// Shared kit for every Van Damik app: form drafts, folding sections, photo crop, live camera, photo upload.
// MASTER COPY: shared/js/kit.js. Edit it there, then run: node shared/sync.mjs
// Only uses names that exist in both the module lib/ui and the Portal lib/ui.
import { html, useState, useEffect, useRef, useBackClose, session, toast } from './lib.js';
import { Icon, Button } from './ui.js';

// ------------------------------------------------------------------ drafts (kept on this device)

const DRAFT_PREFIX = 'vdos-draft:';
const DRAFT_MS = 3 * 86400000;
const draftKey = (key) => `${DRAFT_PREFIX}${session.me?.user?.id ?? 'x'}:${key}`;
const isPlain = (x) => x !== null && typeof x === 'object' && !Array.isArray(x);

function readDraft(full) {
  try {
    const raw = JSON.parse(localStorage.getItem(full) || 'null');
    if (!raw || Date.now() - raw.at > DRAFT_MS) { localStorage.removeItem(full); return null; }
    return raw;
  } catch { return null; }
}

/** Removes a draft by its key (e.g. after the form was sent from another page). */
export function clearDraft(key) {
  try { localStorage.removeItem(draftKey(key)); } catch { /* private mode */ }
}

/**
 * Like useState, but every change is kept on this device, so a closed tab, a phone call, an empty
 * battery or a lost connection never costs the user their input.
 *   const [form, setForm, draft] = useDraft('belanja-baru', { ... });
 *   draft.clear() after a successful save; <DraftNote draft={draft} /> tells the user it was restored.
 * Never use it for passwords.
 */
export function useDraft(key, initial) {
  const full = draftKey(key);
  const ref = useRef(null);
  if (!ref.current) {
    const base = typeof initial === 'function' ? initial() : initial;
    const saved = readDraft(full);
    const value = saved ? (isPlain(base) && isPlain(saved.v) ? { ...base, ...saved.v } : saved.v) : base;
    ref.current = { base, baseJson: JSON.stringify(base), value, at: saved ? saved.at : null };
  }
  const [value, setState] = useState(ref.current.value);
  const [restoredAt, setRestoredAt] = useState(ref.current.at);
  const setValue = (next) => {
    const v = typeof next === 'function' ? next(ref.current.value) : next;
    ref.current.value = v;
    setState(v);
    try {
      const json = JSON.stringify(v);
      if (json === ref.current.baseJson) localStorage.removeItem(full);
      else localStorage.setItem(full, JSON.stringify({ at: Date.now(), v }));
    } catch { /* storage full or private mode: the form still works */ }
  };
  const drop = () => { try { localStorage.removeItem(full); } catch { /* private mode */ } setRestoredAt(null); };
  const draft = {
    restoredAt,
    /** After a successful save: what is on screen now is the new starting point. */
    clear: () => { drop(); ref.current.base = ref.current.value; ref.current.baseJson = JSON.stringify(ref.current.value); },
    /** "Mulai dari awal". */
    reset: () => { drop(); ref.current.value = ref.current.base; setState(ref.current.base); },
  };
  return [value, setValue, draft];
}

export function DraftNote({ draft, onReset }) {
  if (!draft?.restoredAt) return null;
  const t = new Date(draft.restoredAt).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  return html`<div class="draft-note" role="status"><span><b>Isian yang belum disimpan sudah dikembalikan</b> (${t}).</span>
    <button type="button" class="link" onClick=${() => { draft.reset(); onReset?.(); }}>Kosongkan</button></div>`;
}

// ------------------------------------------------------------------ folding section

/** A card that shows only its title until it is tapped. Keeps long pages short. */
export function Fold({ title, hint, icon, right, open: initiallyOpen = false, children, class: cls = '' }) {
  const [open, setOpen] = useState(initiallyOpen);
  const box = useRef(null);
  const touched = useRef(false);
  // what was just opened must be visible, also when the heading is at the bottom of the screen
  useEffect(() => { if (open && touched.current) box.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }, [open]);
  return html`<section ref=${box} class=${'card fold' + (open ? ' open' : '') + (cls ? ' ' + cls : '')}>
    <button type="button" class="fold-head" aria-expanded=${open} onClick=${() => { touched.current = true; setOpen(!open); }}>
      ${icon ? html`<${Icon} name=${icon} />` : null}
      <span class="grow"><span class="t" style="display:block">${title}</span>${hint ? html`<span class="h" style="display:block">${hint}</span>` : null}</span>
      ${right || null}<${Icon} name="chevD" class="chev" />
    </button>
    ${open ? html`<div class="fold-body">${children}</div>` : null}
  </section>`;
}

// ------------------------------------------------------------------ image helpers

const K = {
  x: 'M18 6 6 18M6 6l12 12',
  flash: 'M13 3 5 14h6l-1 7 8-11h-6z',
  noflash: 'M13 3 9.5 7.8M7.5 10.5 5 14h6l-1 7 4-5.5M16 12.700 18 10h-5M4 4l16 16',
  flip: 'M20 7v4h-4M4 17v-4h4M5.500 9a7 7 0 0 1 12-1.500L20 11M18.500 15a7 7 0 0 1-12 1.500L4 13',
  rotate: 'M20 5v5h-5M19.400 10A8 8 0 1 0 20 14',
};
const KIcon = ({ name }) => html`<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d=${K[name]} /></svg>`;

const toJpeg = (canvas, quality) => new Promise((resolve, reject) => {
  canvas.toBlob((b) => (b ? resolve(new File([b], 'foto.jpg', { type: 'image/jpeg' })) : reject(new Error('Foto tidak bisa diproses.'))), 'image/jpeg', quality);
});

/** A sharp photo that still travels fast: only a really heavy one is packed a little tighter. */
async function photoFile(canvas, quality = 0.84) {
  const file = await toJpeg(canvas, quality);
  if (file.size <= 600 * 1024) return file;
  const small = await toJpeg(canvas, 0.72);
  return small.size < file.size ? small : file;
}

/** Decodes an image file into a canvas (upright, at most maxSide px). */
async function fileToCanvas(file, maxSide) {
  let img;
  try {
    img = await createImageBitmap(file, { imageOrientation: 'from-image' });
  } catch {
    const url = URL.createObjectURL(file);
    try {
      img = await new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = url; });
    } catch {
      throw new Error('File ini bukan foto yang bisa dibuka. Pilih foto JPG atau PNG.');
    } finally { URL.revokeObjectURL(url); }
  }
  const w = img.naturalWidth || img.width;
  const h = img.naturalHeight || img.height;
  const k = Math.min(1, maxSide / Math.max(w, h));
  const c = document.createElement('canvas');
  c.width = Math.max(1, Math.round(w * k));
  c.height = Math.max(1, Math.round(h * k));
  const g = c.getContext('2d');
  g.fillStyle = '#fff';
  g.fillRect(0, 0, c.width, c.height);
  g.drawImage(img, 0, 0, c.width, c.height);
  img.close?.();
  return c;
}

/** Makes a phone photo small enough to upload quickly (JPEG, at most maxSide px). */
export async function shrinkPhoto(file, maxSide = 1600, quality = 0.84) {
  return photoFile(await fileToCanvas(file, maxSide), quality);
}

// ------------------------------------------------------------------ crop (drag, pinch, zoom, rotate)

/**
 * Full-screen crop like the profile photo of WhatsApp / Instagram: drag to move, pinch or use the
 * slider to zoom. aspect = width / height; round shows a circle (the result is still a square).
 * onDone(file) may return a promise: the button shows a spinner and the screen closes when it is done.
 */
export function CropScreen({ file, aspect = 1, round = false, size = 1000, title = 'Atur foto', doneLabel = 'Pakai foto', onDone, onClose }) {
  const stage = useRef(null);
  const img = useRef(null);
  const src = useRef(null);
  const view = useRef({ x: 0, y: 0, s: 1, min: 1, fw: 300, fh: 300, w: 1, h: 1 });
  const ptr = useRef(new Map());
  const [url, setUrl] = useState(null);
  const [zoom, setZoom] = useState(1);
  const [frame, setFrame] = useState({ w: 300, h: 300 });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  useBackClose(() => { if (busy) return false; onClose(); return true; });

  const paint = () => {
    const v = view.current;
    v.s = Math.min(Math.max(v.s, v.min), v.min * 5);
    const mx = Math.max(0, (v.w * v.s - v.fw) / 2);
    const my = Math.max(0, (v.h * v.s - v.fh) / 2);
    v.x = Math.min(mx, Math.max(-mx, v.x));
    v.y = Math.min(my, Math.max(-my, v.y));
    if (img.current) img.current.style.transform = `translate(-50%, -50%) translate(${v.x}px, ${v.y}px) scale(${v.s})`;
    setZoom(v.s / v.min);
  };
  const layout = (keep) => {
    const box = stage.current?.getBoundingClientRect();
    if (!box || !src.current) return;
    const v = view.current;
    const fw = Math.min(box.width - 32, (box.height - 32) * aspect, 560);
    const ratio = v.s / v.min;
    v.fw = fw;
    v.fh = fw / aspect;
    v.w = src.current.width;
    v.h = src.current.height;
    v.min = Math.max(v.fw / v.w, v.fh / v.h);
    v.s = keep ? v.min * ratio : v.min;
    if (!keep) { v.x = 0; v.y = 0; }
    setFrame({ w: v.fw, h: v.fh });
    paint();
  };
  const use = async (canvas) => {
    src.current = canvas;
    setUrl(URL.createObjectURL(await toJpeg(canvas, 0.9)));
  };
  useEffect(() => {
    let gone = false;
    fileToCanvas(file, 2400).then((c) => (gone ? null : use(c))).catch((e) => { if (!gone) setError(e.message); });
    const on = () => layout(true);
    window.addEventListener('resize', on);
    return () => { gone = true; window.removeEventListener('resize', on); };
  }, []);
  useEffect(() => () => { if (url) URL.revokeObjectURL(url); }, [url]);

  const at = (e) => {
    const b = stage.current.getBoundingClientRect();
    return { x: e.clientX - b.left - b.width / 2, y: e.clientY - b.top - b.height / 2 };
  };
  const zoomTo = (s, p = { x: 0, y: 0 }) => {
    const v = view.current;
    const next = Math.min(Math.max(s, v.min), v.min * 5);
    v.x = p.x - (p.x - v.x) * (next / v.s);
    v.y = p.y - (p.y - v.y) * (next / v.s);
    v.s = next;
    paint();
  };
  const down = (e) => { if (busy) return; try { stage.current.setPointerCapture(e.pointerId); } catch { /* synthetic event */ } ptr.current.set(e.pointerId, at(e)); };
  const move = (e) => {
    const m = ptr.current;
    if (!m.has(e.pointerId)) return;
    const v = view.current;
    const now = at(e);
    const before = m.get(e.pointerId);
    m.set(e.pointerId, now);
    if (m.size === 1) {
      v.x += now.x - before.x;
      v.y += now.y - before.y;
      paint();
      return;
    }
    const other = [...m.entries()].find(([id]) => id !== e.pointerId)[1];
    const d0 = Math.hypot(before.x - other.x, before.y - other.y) || 1;
    const d1 = Math.hypot(now.x - other.x, now.y - other.y) || 1;
    const c0 = { x: (before.x + other.x) / 2, y: (before.y + other.y) / 2 };
    const c1 = { x: (now.x + other.x) / 2, y: (now.y + other.y) / 2 };
    v.x += c1.x - c0.x;
    v.y += c1.y - c0.y;
    zoomTo(v.s * (d1 / d0), c1);
  };
  const up = (e) => ptr.current.delete(e.pointerId);
  const rotate = () => {
    const a = src.current;
    if (!a) return undefined;
    const c = document.createElement('canvas');
    c.width = a.height;
    c.height = a.width;
    const g = c.getContext('2d');
    g.translate(c.width / 2, c.height / 2);
    g.rotate(Math.PI / 2);
    g.drawImage(a, -a.width / 2, -a.height / 2);
    return use(c);
  };
  const done = async () => {
    setBusy(true);
    try {
      const v = view.current;
      const outW = Math.round(aspect >= 1 ? size : size * aspect);
      const outH = Math.round(outW / aspect);
      const c = document.createElement('canvas');
      c.width = outW;
      c.height = outH;
      const sw = v.fw / v.s;
      const sh = v.fh / v.s;
      c.getContext('2d').drawImage(src.current, v.w / 2 - v.x / v.s - sw / 2, v.h / 2 - v.y / v.s - sh / 2, sw, sh, 0, 0, outW, outH);
      await onDone(await photoFile(c, 0.88));
      onClose();
    } catch (e) {
      toast(e?.message || 'Foto belum tersimpan. Coba lagi.', 'error');
      setBusy(false);
    }
  };

  return html`<div class="fs" role="dialog" aria-modal="true" aria-label=${title}>
    <div class="fs-top" style="position:relative;padding-bottom:10px;background:none">
      <button type="button" class="fs-btn" aria-label="Batal" disabled=${busy} onClick=${() => onClose()}><${KIcon} name="x" /></button>
      <div class="t">${title}<small>Geser dan cubit foto untuk mengatur</small></div>
      <button type="button" class="fs-btn" aria-label="Putar foto" disabled=${busy || !url} onClick=${rotate}><${KIcon} name="rotate" /></button>
    </div>
    <div class="crop-stage" ref=${stage} onPointerDown=${down} onPointerMove=${move} onPointerUp=${up} onPointerCancel=${up}
      onWheel=${(e) => { e.preventDefault(); zoomTo(view.current.s * (e.deltaY < 0 ? 1.08 : 0.92), at(e)); }}>
      ${url ? html`<img ref=${img} src=${url} alt="" draggable=${false} onLoad=${() => layout(false)} />` : null}
      <div class=${'crop-frame' + (round ? ' round' : '')} style=${`width:${frame.w}px;height:${frame.h}px`} />
      ${!url ? html`<div class="fs-msg">${error ? html`<p>${error}</p><button type="button" class="btn" onClick=${() => onClose()}>Tutup</button>` : html`<span class="spinner" /><p>Membuka foto…</p>`}</div>` : null}
    </div>
    <div class="crop-tools"><span aria-hidden="true">−</span>
      <input type="range" min="1" max="5" step="0.01" value=${zoom} aria-label="Perbesar foto" disabled=${busy || !url} onInput=${(e) => zoomTo(view.current.min * Number(e.currentTarget.value))} />
      <span aria-hidden="true">+</span></div>
    <div class="crop-foot">
      <button type="button" class="btn btn-plain" disabled=${busy} onClick=${() => onClose()}>Batal</button>
      <button type="button" class="btn btn-primary" disabled=${busy || !url} onClick=${done}>${busy ? html`<span class="spinner" /> Menyimpan…` : doneLabel}</button>
    </div>
  </div>`;
}

// ------------------------------------------------------------------ live camera

const CAMERA_ERROR = {
  NotAllowedError: 'denied', SecurityError: 'denied', PermissionDeniedError: 'denied',
  NotFoundError: 'none', DevicesNotFoundError: 'none', OverconstrainedError: 'none',
};

/**
 * Full-screen live camera with flash. The photo is taken now, not chosen from the gallery.
 *   facing: 'environment' (back) | 'user' (selfie); square: 1:1 result; stamp: text printed on the photo.
 * Flash: the phone lamp when the browser allows it, and a bright white screen for the front camera.
 * onDone(file, { live, status }) may return a promise (upload): the button shows a spinner and, if it fails,
 * the photo stays on screen so it can be sent again; status(text) changes the text next to the spinner.
 * When it returns 'again' the camera stays open for the next photo.
 * onShot(file, { live }) is called as soon as the photo is taken, so sending can start while the user still
 * looks at it; onDrop() when that photo is not used ("Ulangi", or the camera is closed). live is false when the phone's own camera app
 * was used because the browser cannot show the camera.
 */
export function CameraScreen({ title = 'Ambil foto', hint, facing = 'environment', square = false, stamp, doneLabel = 'Pakai foto ini', maxSide = 1600, onShot, onDrop, onDone, onClose }) {
  const video = useRef(null);
  const stage = useRef(null);
  const stream = useRef(null);
  const input = useRef(null);
  const alive = useRef(true);
  const [side, setSide] = useState(facing);
  const [phase, setPhase] = useState('starting'); // starting | live | shot | denied | none | failed
  const [torch, setTorch] = useState(false); // does this camera have a lamp the browser can switch on?
  const [flash, setFlash] = useState(() => { try { return localStorage.getItem('vdos-flash') === '1'; } catch { return false; } });
  const [white, setWhite] = useState(false);
  const [shot, setShot] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [status, setStatus] = useState('Mengirim…');
  const close = () => { if (shot) onDrop?.(); onClose(); };
  useBackClose(() => { if (busy) return false; close(); return true; });

  const stop = () => { stream.current?.getTracks().forEach((t) => t.stop()); stream.current = null; };
  const lamp = async (on) => { try { await stream.current?.getVideoTracks()[0]?.applyConstraints({ advanced: [{ torch: on }] }); } catch { /* no lamp */ } };
  const start = async (want) => {
    stop();
    setPhase('starting');
    setTorch(false);
    if (!navigator.mediaDevices?.getUserMedia) { setPhase('none'); return; }
    try {
      const s = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: want }, width: { ideal: 1920 }, height: { ideal: 1080 } } });
      if (!alive.current) { s.getTracks().forEach((t) => t.stop()); return; }
      stream.current = s;
      const v = video.current;
      v.muted = true;
      v.srcObject = s;
      await v.play().catch(() => {});
      if (!alive.current) return;
      const track = s.getVideoTracks()[0];
      const real = track.getSettings?.().facingMode;
      if (real === 'user' || real === 'environment') setSide(real);
      const has = !!track.getCapabilities?.().torch;
      setTorch(has);
      if (has && flash) lamp(true);
      setPhase('live');
    } catch (e) {
      if (alive.current) setPhase(CAMERA_ERROR[e?.name] || 'failed');
    }
  };
  const sideRef = useRef(side);
  sideRef.current = side;
  useEffect(() => {
    alive.current = true;
    start(facing);
    // The phone stops the camera when the screen is locked or another app opens: start it again.
    const back = () => { if (document.visibilityState === 'visible' && stream.current?.getVideoTracks()[0]?.readyState === 'ended') start(sideRef.current); };
    document.addEventListener('visibilitychange', back);
    return () => { alive.current = false; document.removeEventListener('visibilitychange', back); stop(); };
  }, []);
  useEffect(() => () => { if (shot) URL.revokeObjectURL(shot.url); }, [shot]);

  const canFlash = side === 'user' || torch;
  const toggleFlash = () => {
    const on = !flash;
    setFlash(on);
    try { localStorage.setItem('vdos-flash', on ? '1' : '0'); } catch { /* private mode */ }
    if (torch) lamp(on);
  };
  const flip = () => { const next = side === 'user' ? 'environment' : 'user'; setSide(next); return start(next); };

  const finishShot = async (canvas, live) => {
    const text = typeof stamp === 'function' ? stamp() : stamp;
    if (text) {
      const g = canvas.getContext('2d');
      const lines = [].concat(text).filter(Boolean);
      const fs = Math.max(14, Math.round(canvas.width * 0.034));
      const pad = Math.round(fs * 0.7);
      const h = lines.length * fs * 1.3 + pad * 2;
      const grad = g.createLinearGradient(0, canvas.height - h, 0, canvas.height);
      grad.addColorStop(0, 'rgba(0,0,0,0)');
      grad.addColorStop(0.45, 'rgba(0,0,0,.55)');
      g.fillStyle = grad;
      g.fillRect(0, canvas.height - h, canvas.width, h);
      g.fillStyle = '#fff';
      g.font = `700 ${fs}px sans-serif`;
      g.textBaseline = 'bottom';
      lines.forEach((l, i) => g.fillText(l, pad, canvas.height - pad - (lines.length - 1 - i) * fs * 1.3, canvas.width - pad * 2));
    }
    const file = await photoFile(canvas, 0.84);
    stop();
    onShot?.(file, { live });
    setShot({ file, url: URL.createObjectURL(file), live });
    setPhase('shot');
  };
  const take = async () => {
    const v = video.current;
    if (!v?.videoWidth) return;
    if (flash && side === 'user') { setWhite(true); await new Promise((r) => setTimeout(r, 380)); }
    try {
      // Save what the user saw: the part of the video that filled the screen (or the square).
      const box = stage.current.getBoundingClientRect();
      const view = square ? 1 : box.width / box.height;
      const ratio = v.videoWidth / v.videoHeight;
      const sw = ratio > view ? v.videoHeight * view : v.videoWidth;
      const sh = ratio > view ? v.videoHeight : v.videoWidth / view;
      const k = Math.min(1, maxSide / Math.max(sw, sh));
      const c = document.createElement('canvas');
      c.width = Math.round(sw * k);
      c.height = Math.round(sh * k);
      c.getContext('2d').drawImage(v, (v.videoWidth - sw) / 2, (v.videoHeight - sh) / 2, sw, sh, 0, 0, c.width, c.height);
      await finishShot(c, true);
    } catch (e) { toast(e?.message || 'Foto gagal diambil. Coba lagi.', 'error'); }
    setWhite(false);
  };
  const fromPhoneCamera = async (file) => {
    if (!file) return;
    try {
      let c = await fileToCanvas(file, maxSide);
      if (square) {
        const n = Math.min(c.width, c.height);
        const q = document.createElement('canvas');
        q.width = n;
        q.height = n;
        q.getContext('2d').drawImage(c, (c.width - n) / 2, (c.height - n) / 2, n, n, 0, 0, n, n);
        c = q;
      }
      await finishShot(c, false);
    } catch (e) { toast(e.message, 'error'); }
  };
  const send = async () => {
    setBusy(true);
    setError(null);
    setStatus('Mengirim…');
    try {
      const next = await onDone(shot.file, { live: shot.live, status: (t) => { if (alive.current) setStatus(t); } });
      if (next === 'again') { setBusy(false); setShot(null); start(side); } else onClose();
    } catch (e) {
      if (!alive.current) return;
      setError(e?.message || 'Foto gagal dikirim.');
      setBusy(false);
    }
  };
  const again = () => { onDrop?.(); setShot(null); setError(null); start(side); };

  const problem = {
    denied: html`<p><b>Kamera belum diizinkan.</b></p><ol><li>Ketuk ikon gembok atau pengaturan di sebelah alamat web (bagian atas layar).</li><li>Pilih Izin, lalu Kamera.</li><li>Pilih Izinkan, lalu tekan Coba lagi.</li></ol>`,
    none: html`<p><b>Kamera tidak bisa ditampilkan di browser ini.</b></p><p>Pakai kamera bawaan HP lewat tombol di bawah.</p>`,
    failed: html`<p><b>Kamera belum bisa dibuka.</b></p><p>Tutup aplikasi lain yang memakai kamera, lalu tekan Coba lagi.</p>`,
  }[phase];

  return html`<div class="fs" role="dialog" aria-modal="true" aria-label=${title}>
    <div class="fs-top">
      <button type="button" class="fs-btn" aria-label="Tutup kamera" disabled=${busy} onClick=${close}><${KIcon} name="x" /></button>
      <div class="t">${title}${hint ? html`<small>${hint}</small>` : null}</div>
      ${phase === 'shot' ? html`<span style="width:46px" />` : html`<button type="button" class=${'fs-btn' + (flash && canFlash ? ' on' : '')} aria-pressed=${flash && canFlash} aria-label=${flash ? 'Matikan flash' : 'Nyalakan flash'}
        disabled=${phase !== 'live'} onClick=${() => (canFlash ? toggleFlash() : toast('Flash kamera ini tidak bisa dinyalakan dari browser. Cari tempat yang lebih terang.', 'info'))}><${KIcon} name=${flash && canFlash ? 'flash' : 'noflash'} /></button>`}
    </div>
    <div class="fs-stage" ref=${stage}>
      <video ref=${video} class=${side === 'user' ? 'mirror' : ''} playsinline autoplay muted style=${phase === 'live' || phase === 'starting' ? '' : 'display:none'} />
      ${square && phase === 'live' ? html`<div class="fs-square" />` : null}
      ${phase === 'shot' ? html`<img class="shot" src=${shot.url} alt="Foto yang baru diambil" />` : null}
      ${phase === 'starting' ? html`<div class="fs-msg"><span class="spinner" /><p>Membuka kamera…</p></div>` : null}
      ${problem ? html`<div class="fs-msg">${problem}
        <button type="button" class="btn btn-primary" onClick=${() => start(side)}>Coba lagi</button>
        ${phase !== 'denied' ? html`<button type="button" class="btn" onClick=${() => input.current?.click()}>Pakai kamera bawaan HP</button>` : null}</div>` : null}
      <input ref=${input} type="file" accept="image/*" capture=${facing} hidden onChange=${(e) => { const f = e.currentTarget.files?.[0]; e.currentTarget.value = ''; fromPhoneCamera(f); }} />
      ${white ? html`<div class="fs-flash" />` : null}
    </div>
    ${phase === 'shot' ? html`<div class="fs-bottom" style="flex-wrap:wrap">
        ${error ? html`<p role="alert" style="flex:1 1 100%;text-align:center;font-weight:700;color:#ffd0d0">${error}</p>` : null}
        <button type="button" class="btn btn-plain grow" disabled=${busy} onClick=${again}>Ulangi</button>
        <button type="button" class="btn btn-primary grow" disabled=${busy} onClick=${send}>${busy ? html`<span class="spinner" /> ${status}` : error ? 'Kirim lagi' : doneLabel}</button>
      </div>`
      : html`<div class="fs-bottom">
        <span style="width:46px" />
        <button type="button" class="shutter" aria-label="Ambil foto" disabled=${phase !== 'live' || white} onClick=${take}><i /></button>
        <button type="button" class="fs-btn" aria-label="Ganti kamera depan atau belakang" disabled=${phase !== 'live'} onClick=${flip}><${KIcon} name="flip" /></button>
      </div>`}
  </div>`;
}

/**
 * Button that opens the live camera and hands the photo to upload(file, { live }).
 * Use it for every photo report (attendance, stock, area).
 */
export function CameraButton({ label = 'Ambil foto', upload, onDone, title, hint, facing, square, stamp, size = '', kind = '', block, disabled, icon = 'camera' }) {
  const [open, setOpen] = useState(false);
  return html`<${Button} size=${size} kind=${kind} block=${block} icon=${icon} disabled=${disabled} onClick=${() => { setOpen(true); }}>${label}<//>
    ${open ? html`<${CameraScreen} title=${title || label} hint=${hint} facing=${facing} square=${square} stamp=${stamp}
      onDone=${async (file, info) => { const r = await upload(file, info); onDone?.(r); }} onClose=${() => setOpen(false)} />` : null}`;
}

// ------------------------------------------------------------------ choose a picture (gallery or camera) + crop

/**
 * Picture field for settings (profile, product, example photo, logo, proof): shows the current picture, lets the
 * user choose one from the gallery or take one, then opens the crop screen (not with crop=${false}).
 * The new picture is shown at once and sent in the background: upload(file, { onProgress }) and remove() return
 * promises. When sending fails the picture stays with a "Coba lagi" button. onState('sending' | 'done' | 'failed' |
 * null) tells the form, so it can wait with its own "Simpan".
 */
export function PhotoPick({ src, alt = 'Foto', round = false, aspect = 1, size = 1000, crop = true, upload, remove, label = 'Pilih foto', camera = false, hint, empty = 'image', disabled, onState }) {
  const input = useRef(null);
  const [file, setFile] = useState(null);
  const [cam, setCam] = useState(false);
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(null); // { file, url, state: 'sending' | 'done' | 'failed', progress, error }
  const alive = useRef(true);
  const turn = useRef(0);
  useEffect(() => { alive.current = true; return () => { alive.current = false; }; }, []);
  useEffect(() => () => { if (sent?.url) URL.revokeObjectURL(sent.url); }, [sent?.url]);
  useEffect(() => { onState?.(sent?.state || null); }, [sent?.state]);
  // The page shows the stored picture itself now.
  const id = typeof src === 'object' ? src?.props?.src ?? null : src;
  const seen = useRef(id);
  useEffect(() => { if (seen.current !== id) { seen.current = id; setSent((x) => (x?.state === 'done' ? null : x)); } }, [id]);
  const send = async (f, url = URL.createObjectURL(f)) => {
    const n = ++turn.current;
    const put = (patch) => { if (alive.current && n === turn.current) setSent((x) => ({ ...x, ...patch })); };
    setSent({ file: f, url, state: 'sending', progress: 0, error: null });
    try {
      await upload(f, { onProgress: (p) => put({ progress: Math.round(p * 100) }) });
      put({ state: 'done' });
    } catch (e) {
      put({ state: 'failed', error: e?.message || 'Foto belum terkirim.' });
      if (!alive.current) toast('Foto belum tersimpan. ' + (e?.message || ''), 'error');
    }
  };
  const pick = async (f) => {
    if (!f) return;
    if (!/^image\//.test(f.type)) { toast('Pilih file foto (JPG atau PNG).', 'error'); return; }
    if (f.size > 30 * 1024 * 1024) { toast('Ukuran foto terlalu besar (paling besar 30 MB).', 'error'); return; }
    if (crop) { setFile(f); return; }
    setBusy(true);
    try { send(await shrinkPhoto(f)); } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };
  const drop = async () => {
    turn.current += 1; // an answer that still comes in is ignored
    const only = sent && sent.state === 'failed';
    setBusy(true);
    try { if (!only || !src) await remove?.(); setSent(null); } catch (e) { toast(e.message, 'error'); }
    setBusy(false);
  };
  const sending = sent?.state === 'sending';
  const shown = sent ? sent.url : src;
  return html`<div class="photo-pick">
    <span class=${'prev' + (round ? ' round' : '')}>${busy ? html`<span class="spinner" style="color:var(--brand-600)" />` : shown ? (typeof shown === 'string' ? html`<img src=${shown} alt=${alt} />` : shown) : html`<${Icon} name=${empty} size="34" />`}
      ${sending ? html`<span class="up-bar"><i style=${`width:${Math.max(6, sent.progress)}%`} /></span>` : null}</span>
    <div class="grow stack-sm">
      <div class="row-wrap">
        <${Button} icon="image" disabled=${disabled || busy || sending} onClick=${() => { input.current?.click(); }}>${shown ? 'Ganti foto' : label}<//>
        ${camera ? html`<${Button} icon="camera" disabled=${disabled || busy || sending} onClick=${() => { setCam(true); }}>Kamera<//>` : null}
        ${shown && remove ? html`<${Button} kind="ghost" disabled=${disabled || busy || sending} onClick=${drop}>Hapus foto<//>` : null}
      </div>
      ${sending ? html`<span class="subtle" role="status">${sent.progress >= 100 ? 'Menyimpan foto…' : `Mengunggah foto ${sent.progress}%`}</span>`
        : sent?.state === 'failed' ? html`<div class="up-note bad" role="alert"><span class="grow">${sent.error}</span><button type="button" class="btn btn-sm" onClick=${() => send(sent.file, sent.url)}>Coba lagi</button></div>`
        : hint ? html`<span class="subtle">${hint}</span>` : null}
    </div>
    <input ref=${input} type="file" accept="image/*" hidden onChange=${(e) => { const f = e.currentTarget.files?.[0]; e.currentTarget.value = ''; pick(f); }} />
    ${file ? html`<${CropScreen} file=${file} aspect=${aspect} round=${round} size=${size} onClose=${() => setFile(null)} onDone=${async (f) => { send(f); }} />` : null}
    ${cam ? html`<${CameraScreen} title=${label} onClose=${() => setCam(false)} onDone=${async (f) => { setTimeout(() => (crop ? setFile(f) : send(f)), 0); }} />` : null}
  </div>`;
}
