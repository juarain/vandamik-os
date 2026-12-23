// On-screen keyboards for the all-in-one touchscreen (no mouse, no physical keyboard).
import { html, useState, useEffect, useRef } from './lib.js';
import { Icon, Sheet, Button } from './ui.js';

const VKB_KEY = 'vdos-vkb';

/** Whether the cashier uses the on-screen text keyboard (default: on). Stored per device. */
export function vkbEnabled() {
  try { return localStorage.getItem(VKB_KEY) !== 'off'; } catch { return true; }
}
export function setVkbEnabled(on) {
  try { localStorage.setItem(VKB_KEY, on ? 'on' : 'off'); } catch {}
}

// ------------------------------------------------------------------ numeric keypad

/**
 * Digits keypad. value is a digit string ("15000"). decimal=true adds a "," key.
 * Keys: 0–9, 00/000, backspace, clear, and an Enter/OK key.
 */
export function Keypad({ value, onChange, onEnter, decimal = false, enterLabel = 'OK', max = 12 }) {
  // The latest digits live in a ref: two fast presses can arrive before the screen is drawn again.
  const cur = useRef(value);
  cur.current = value;
  const press = (k) => {
    let v = String(cur.current || '');
    if (k === 'back') v = v.slice(0, -1);
    else if (k === 'clear') v = '';
    else if (k === ',') { if (!v.includes('.')) v = (v || '0') + '.'; }
    else {
      if (v.replace('.', '').length >= max) return;
      v = v === '0' ? k : v + k;
    }
    cur.current = v.replace(/^0+(?=\d)/, '');
    onChange(cur.current);
  };
  const keys = ['7', '8', '9', '4', '5', '6', '1', '2', '3'];
  return html`<div class="keypad" role="group" aria-label="Papan angka">
    ${keys.map((k) => html`<button type="button" onClick=${() => press(k)}>${k}</button>`)}
    ${decimal ? html`<button type="button" class="fn" onClick=${() => press(',')}>,</button>` : html`<button type="button" class="fn" onClick=${() => press('000')}>000</button>`}
    <button type="button" onClick=${() => press('0')}>0</button>
    <button type="button" class="fn" aria-label="Hapus satu angka" onClick=${() => press('back')}><${Icon} name="backspace" /></button>
    <button type="button" class="fn" onClick=${() => press('clear')}>Hapus</button>
    <button type="button" class="fn" onClick=${() => press('00')}>00</button>
    <button type="button" class="ok" onClick=${() => onEnter?.()}>${enterLabel}</button>
  </div>`;
}

/** A sheet with a big display and the keypad — for quantities, opening cash, counted cash, discounts. */
export function KeypadSheet({ title, initial = '', prefix = '', suffix = '', decimal = false, hint, onDone, onClose, validate }) {
  const [v, setV] = useState(String(initial ?? ''));
  // The first key press replaces the current value (like a POS quantity field), later presses append.
  const [fresh, setFresh] = useState(true);
  const [err, setErr] = useState(null);
  const shown = v === '' ? '0' : decimal ? v.replace('.', ',') : Number(v).toLocaleString('id-ID');
  const done = () => {
    const msg = validate?.(v);
    if (msg) { setErr(msg); return; }
    onDone(v);
  };
  return html`<${Sheet} title=${title} onClose=${onClose}>
    <div class="stack">
      <div class="keypad-display">${prefix ? html`<small>${prefix}</small>` : null}${shown}${suffix ? html`<small style="margin:0 0 0 6px">${suffix}</small>` : null}</div>
      ${hint ? html`<p class="subtle">${hint}</p>` : null}
      ${err ? html`<p class="error" role="alert" style="color:var(--danger);font-weight:700">${err}</p>` : null}
      <${Keypad} value=${fresh ? '' : v} onChange=${(x) => { setV(x); setFresh(false); setErr(null); }} onEnter=${done} decimal=${decimal} enterLabel="Simpan" />
    </div>
  <//>`;
}

// ------------------------------------------------------------------ on-screen text keyboard

let openFn = null;
/** openTextKeyboard({ label, value, onInput, onDone, maxLength }) */
export function openTextKeyboard(opts) {
  openFn?.(opts);
}

const ROWS = [
  ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'],
  ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'],
  ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l'],
  ['z', 'x', 'c', 'v', 'b', 'n', 'm', ',', '.', '-'],
];

/** Mount once at the root of the cashier screen. */
export function TextKeyboardHost() {
  const [opts, setOpts] = useState(null);
  const [text, setText] = useState('');
  const [shift, setShift] = useState(true);
  useEffect(() => {
    openFn = (o) => { setOpts(o); setText(o.value || ''); setShift(!(o.value || '')); };
    return () => { openFn = null; };
  }, []);
  if (!opts) return null;
  const max = opts.maxLength || 120;
  const update = (t) => { const v = t.slice(0, max); setText(v); opts.onInput?.(v); };
  const key = (k) => { update(text + (shift ? k.toUpperCase() : k)); if (shift) setShift(false); };
  const close = () => { opts.onDone?.(text); setOpts(null); };
  return html`<div class="vkb-wrap" onClick=${(e) => { if (e.target === e.currentTarget) close(); }}>
    <div class="vkb" role="group" aria-label="Keyboard layar">
      <div class="vkb-preview"><span class="lbl">${opts.label}</span><span class="txt">${text}<span class="caret" /></span></div>
      ${ROWS.map((row) => html`<div class="row-k">${row.map((k) => html`<button type="button" onClick=${() => key(k)}>${shift ? k.toUpperCase() : k}</button>`)}</div>`)}
      <div class="row-k">
        <button type="button" class=${'wide' + (shift ? ' done' : '')} onClick=${() => setShift(!shift)} aria-pressed=${shift}>⇧ Huruf besar</button>
        <button type="button" class="space" onClick=${() => update(text + ' ')}>spasi</button>
        <button type="button" class="wide" aria-label="Hapus satu huruf" onClick=${() => update(text.slice(0, -1))}>⌫</button>
        <button type="button" class="wide" onClick=${() => update('')}>Hapus</button>
        <button type="button" class="wide done" onClick=${close}>Selesai</button>
      </div>
    </div>
  </div>`;
}

/**
 * A text field that opens the on-screen keyboard on touch (when enabled),
 * or behaves as a normal input otherwise.
 */
export function TouchText({ label, value, onInput, placeholder, maxLength = 120, multiline = false }) {
  if (!vkbEnabled()) {
    return multiline
      ? html`<textarea class="textarea" value=${value} placeholder=${placeholder} maxlength=${maxLength} onInput=${(e) => onInput(e.currentTarget.value)} aria-label=${label} />`
      : html`<input class="input" value=${value} placeholder=${placeholder} maxlength=${maxLength} onInput=${(e) => onInput(e.currentTarget.value)} aria-label=${label} />`;
  }
  return html`<button type="button" class=${'fake-input' + (value ? ' has' : '')} onClick=${() => openTextKeyboard({ label, value, onInput, maxLength })} aria-label=${label}>
    <${Icon} name="keyboard" /><span class="ellipsis">${value || placeholder}</span>
  </button>`;
}

export { Button };
