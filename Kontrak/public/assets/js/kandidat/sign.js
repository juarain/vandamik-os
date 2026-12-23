// Drawing a signature with a finger, pen or mouse. Strokes are kept as points relative to the width of the
// box, so turning the phone does not lose or distort the signature.
import { html, useState, useEffect, useRef } from '../lib.js';
import { Button } from '../ui.js';

const INK = '#14213d';

function paint(ctx, strokes, width, ratio) {
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';
  ctx.strokeStyle = INK;
  ctx.fillStyle = INK;
  ctx.lineWidth = Math.max(2.4, width / 150) * ratio;
  const k = width * ratio;
  for (const s of strokes) {
    if (s.length === 1) { ctx.beginPath(); ctx.arc(s[0][0] * k, s[0][1] * k, ctx.lineWidth * 0.7, 0, 7); ctx.fill(); continue; }
    ctx.beginPath();
    ctx.moveTo(s[0][0] * k, s[0][1] * k);
    for (let i = 1; i < s.length - 1; i += 1) ctx.quadraticCurveTo(s[i][0] * k, s[i][1] * k, ((s[i][0] + s[i + 1][0]) / 2) * k, ((s[i][1] + s[i + 1][1]) / 2) * k);
    const last = s[s.length - 1];
    ctx.lineTo(last[0] * k, last[1] * k);
    ctx.stroke();
  }
}

const length = (strokes) => strokes.reduce((n, s) => n + s.reduce((m, p, i) => (i ? m + Math.hypot(p[0] - s[i - 1][0], p[1] - s[i - 1][1]) : 0), 0), 0);

/** onChange(dataUrl | null): a PNG with a transparent background, always 1200 px wide. */
export function SignaturePad({ onChange }) {
  const canvas = useRef(null);
  const strokes = useRef([]);
  const current = useRef(null);
  const [count, setCount] = useState(0);
  const height = useRef(0.5);

  const draw = () => {
    const c = canvas.current;
    if (!c) return;
    const ratio = Math.min(3, window.devicePixelRatio || 1);
    const w = c.clientWidth;
    height.current = c.clientHeight / w;
    if (c.width !== Math.round(w * ratio) || c.height !== Math.round(c.clientHeight * ratio)) { c.width = Math.round(w * ratio); c.height = Math.round(c.clientHeight * ratio); }
    const ctx = c.getContext('2d');
    ctx.clearRect(0, 0, c.width, c.height);
    paint(ctx, strokes.current, w, ratio);
  };
  useEffect(() => {
    draw();
    const watch = new ResizeObserver(draw);
    watch.observe(canvas.current);
    return () => watch.disconnect();
  }, []);

  const finish = () => {
    setCount(strokes.current.length);
    if (length(strokes.current) < 0.25) { onChange(null); return; } // a dot or a slip of the finger is not a signature
    const out = document.createElement('canvas');
    const deepest = Math.max(height.current, ...strokes.current.flat().map((p) => p[1] + 0.02));
    out.width = 1200;
    out.height = Math.min(1800, Math.round(1200 * deepest));
    paint(out.getContext('2d'), strokes.current, 1200, 1);
    onChange(out.toDataURL('image/png'));
  };
  const point = (e) => { const r = canvas.current.getBoundingClientRect(); return [(e.clientX - r.left) / r.width, (e.clientY - r.top) / r.width]; };
  const down = (e) => {
    if (current.current !== null || (e.pointerType === 'mouse' && e.button !== 0)) return;
    e.preventDefault();
    current.current = e.pointerId;
    canvas.current.setPointerCapture?.(e.pointerId);
    strokes.current.push([point(e)]);
    draw();
  };
  const move = (e) => {
    if (current.current !== e.pointerId) return;
    e.preventDefault();
    const s = strokes.current[strokes.current.length - 1];
    for (const x of e.getCoalescedEvents?.() || [e]) {
      const p = point(x);
      const q = s[s.length - 1];
      if (Math.hypot(p[0] - q[0], p[1] - q[1]) > 0.003) s.push(p);
    }
    draw();
  };
  const up = (e) => { if (current.current === e.pointerId) { current.current = null; finish(); } };
  const set = (list) => { strokes.current = list; draw(); finish(); };

  return html`<div class="pad"><canvas ref=${canvas} role="img" aria-label="Kotak tanda tangan" onPointerDown=${down} onPointerMove=${move} onPointerUp=${up} onPointerCancel=${up}></canvas>${count === 0 ? html`<span class="pad-hint">Tanda tangan di sini</span>` : null}<i></i></div>
    <div class="btn-row"><${Button} size="sm" icon="undo" disabled=${!count} onClick=${() => { set(strokes.current.slice(0, -1)); }}>Urungkan<//><${Button} size="sm" icon="trash" disabled=${!count} onClick=${() => { set([]); }}>Hapus dan ulangi<//></div>`;
}
