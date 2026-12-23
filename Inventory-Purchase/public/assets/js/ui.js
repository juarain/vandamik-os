// Shared UI components (touch-friendly, mobile-first).
import { html, cloneElement, useState, useEffect, useRef, useToasts, toastError, ApiError, portalHome, session, qty as fmtQty, signedQty, useNet, pingServer, blobUrl, useMedia, PHONE, useBackClose, outlet, allOutlets, chooseOutlet, localPhoto } from './lib.js';

// ------------------------------------------------------------------ icons (24×24, stroke)
const P = {
  home: 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z',
  plus: 'M12 5v14M5 12h14',
  minus: 'M5 12h14',
  x: 'M18 6 6 18M6 6l12 12',
  check: 'm5 12.5 4.5 4.5L19 7.5',
  chevR: 'm9 6 6 6-6 6',
  chevL: 'm15 6-6 6 6 6',
  chevD: 'm6 9 6 6 6-6',
  search: 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM20 20l-4-4',
  box: 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
  list: 'M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01',
  cart: 'M3 4h2l2.4 11.2a1 1 0 0 0 1 .8h8.9a1 1 0 0 0 1-.8L20 8H6.2M9 20.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1zM17 20.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1z',
  inbox: 'M3 13h5l2 3h4l2-3h5M5 5h14l2 8v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-6z',
  truck: 'M3 6h11v10H3zM14 10h4l3 3v3h-7M7 18.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM17.5 18.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z',
  store: 'M4 9.5V20h16V9.5M3 4h18l-1.5 5.5a2.5 2.5 0 0 1-4.5.8 2.5 2.5 0 0 1-4.5 0 2.5 2.5 0 0 1-4.5-.8zM9.5 20v-5h5v5',
  tag: 'M3 12V4h8l9 9-8 8zM7.5 8.5h.01',
  scale: 'M12 3v18M5 7h14M5 7l-3 7a3 3 0 0 0 6 0zM19 7l-3 7a3 3 0 0 0 6 0zM8 21h8',
  sliders: 'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0M14 4v4M8 10v4M16 16v4',
  settings: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
  chart: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
  file: 'M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8zM14 3v5h5M9 13h6M9 17h6',
  shield: 'M12 3 4 6v6c0 4.5 3.4 8.3 8 9 4.6-.7 8-4.5 8-9V6zM9 12l2 2 4-4',
  clock: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2',
  camera: 'M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1zM12 17a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z',
  trash: 'M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3',
  edit: 'M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4',
  refresh: 'M20 11a8 8 0 0 0-14.9-3.9L4 9M4 4v5h5M4 13a8 8 0 0 0 14.9 3.9L20 15M20 20v-5h-5',
  download: 'M12 4v11M7 10l5 5 5-5M5 20h14',
  logout: 'M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 16l-4-4 4-4M6 12h10',
  alert: 'M12 3 2 20h20zM12 10v4M12 17h.01',
  info: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 11v5M12 8h.01',
  undo: 'M9 14 4 9l5-5M4 9h11a5 5 0 0 1 0 10h-3',
  grid: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
  layers: 'm12 3 9 5-9 5-9-5zM3 13l9 5 9-5',
  user: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0',
  printer: 'M7 9V3h10v6M7 17H5a1 1 0 0 1-1-1v-6a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1h-2M7 14h10v7H7z',
  wallet: 'M3 7h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM3 7l12-3v3M16 14h.01',
  qr: 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h2v2h-2zM18 14h2M14 18h2M18 18h2v2M16 20h0',
  keyboard: 'M3 6h18v12H3zM7 10h.01M11 10h.01M15 10h.01M7 14h10',
  backspace: 'M21 5H9l-6 7 6 7h12zM18 9l-6 6M12 9l6 6',
  star: 'm12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z',
  cash: 'M3 7h18v10H3zM12 14.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM6 10v.01M18 14v.01',
  receipt: 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6M9 16h3',
  lock: 'M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3',
  eye: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
  more: 'M5 12h.01M12 12h.01M19 12h.01',
  book: 'M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3zM5 17a3 3 0 0 1 3-3h11M9 8h6',
  pin: 'M12 21s7-6.2 7-11.5A7 7 0 0 0 5 9.5C5 14.8 12 21 12 21zM12 12a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
  image: 'M4 5h16v14H4zM4 16l4.5-4.5 4 4 3-3L20 17M15.5 9.5h.01',
  question: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM9.5 9.5a2.5 2.5 0 1 1 3.6 2.2c-.8.4-1.1.9-1.1 1.8M12 16.5h.01',
  send: 'M21 3 10 14M21 3l-7 18-4-7-7-4z',
  bolt: 'M13 3 5 14h6l-1 7 8-11h-6z',
  clipboard: 'M9 4h6v3H9zM9 5H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1h-3M9 12h6M9 16h4',
  arrowR: 'M5 12h14M13 6l6 6-6 6',
  up: 'm6 15 6-6 6 6',
  phone: 'M8 2.500h8a1.500 1.500 0 0 1 1.500 1.500v16a1.500 1.500 0 0 1-1.500 1.500H8A1.500 1.500 0 0 1 6.500 20V4A1.500 1.500 0 0 1 8 2.500zM11 18.500h2',
  grip: 'M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01',
  down: 'm6 9 6 6 6-6',
  arrowIn: 'M17 7 7 17M7 9v8h8',
  arrowOut: 'M7 17 17 7M9 7h8v8',
  swap: 'M4 8h14l-3-3M20 16H6l3 3',
  bank: 'M3 10h18L12 4zM5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 20h18',
  trend: 'M3 17l6-6 4 4 8-8M15 7h6v6',
  link: 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1',
  calendar: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4',
  pin: 'M12 21s7-6.3 7-11.500a7 7 0 0 0-14 0C5 14.700 12 21 12 21zM12 12a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5z',
  users: 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21a7 7 0 0 1 14 0M16 3.5a4 4 0 0 1 0 7M18 14a6 6 0 0 1 4 7',
  login: 'M10 4H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h4M14 16l4-4-4-4M18 12H9',
  checkCircle: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM8 12.5l3 3 5-6',
  circle: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z',
  hourglass: 'M7 3h10M7 21h10M8 3c0 5 8 5 8 9s-8 4-8 9M16 3c0 5-8 5-8 9s8 4 8 9',
  ban: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM5.6 5.6l12.8 12.8',
};

export function Icon({ name, size, class: cls = 'icon', title }) {
  const d = P[name] || P.info;
  return html`<svg class=${cls} width=${size || 24} height=${size || 24} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden=${title ? undefined : 'true'} role=${title ? 'img' : undefined}>
    ${title ? html`<title>${title}</title>` : null}<path d=${d} /></svg>`;
}

// ------------------------------------------------------------------ basic pieces

/**
 * Remembers that an async action is running. run(result) keeps `busy` true until the promise settles,
 * so every button that starts a request shows its spinner and ignores a second tap.
 */
export function useBusy() {
  const [busy, setBusy] = useState(false);
  const live = useRef(true);
  useEffect(() => { live.current = true; return () => { live.current = false; }; }, []);
  const run = (result) => {
    if (!result || typeof result.then !== 'function') return result;
    setBusy(true);
    const done = () => { if (live.current) setBusy(false); };
    // A failure the page did not handle itself is still shown: a tap never ends in silence.
    result.then(done, (e) => { done(); toastError(e); });
    return result;
  };
  return [busy, run];
}

/** A button. When onClick returns a promise it shows a spinner and stays disabled until it is done. */
export function Button({ kind = '', size = '', block, icon, loading, children, class: cls = '', disabled, onClick, ...rest }) {
  const [own, run] = useBusy();
  const busy = loading || own;
  const classes = ['btn', kind && 'btn-' + kind, size && 'btn-' + size, block && 'btn-block', cls].filter(Boolean).join(' ');
  return html`<button type="button" class=${classes} ...${rest} disabled=${busy || disabled} aria-busy=${busy ? 'true' : undefined}
    onClick=${onClick ? (e) => { if (!busy) run(onClick(e)); } : undefined}>
    ${busy ? html`<span class="spinner" />` : icon ? html`<${Icon} name=${icon} />` : null}${children}
  </button>`;
}

export function LinkButton({ kind = '', size = '', block, icon, children, href, class: cls = '', ...rest }) {
  const classes = ['btn', kind && 'btn-' + kind, size && 'btn-' + size, block && 'btn-block', cls].filter(Boolean).join(' ');
  return html`<a class=${classes} href=${href} ...${rest}>${icon ? html`<${Icon} name=${icon} />` : null}${children}</a>`;
}

let fieldSeq = 0;

export function Field({ label, hint, error, children, id }) {
  // Connects the label to its control, so tapping the label focuses it and screen readers read it.
  const auto = useRef(null);
  if (!auto.current) { fieldSeq += 1; auto.current = 'fld-' + fieldSeq; }
  const only = Array.isArray(children) ? (children.length === 1 ? children[0] : null) : children;
  // Text-entry controls only: a label on a picker button would replace the button's own text.
  const t = only && typeof only === 'object' ? only.type : null;
  const linkable = t === 'input' || t === 'select' || t === 'textarea' || t === Input || t === Textarea || t === DecimalInput || t === MoneyInput || t === Select;
  const forId = id || (linkable ? only.props.id || auto.current : undefined);
  const control = linkable && !only.props.id ? cloneElement(only, { id: forId }) : children;
  return html`<div class="field">
    ${label ? html`<label for=${forId}>${label}</label>` : null}
    ${control}
    ${error ? html`<div class="error" role="alert">${error}</div>` : hint ? html`<div class="hint">${hint}</div>` : null}
  </div>`;
}

export function Input({ value, onInput, invalid, class: cls = '', ...rest }) {
  return html`<input class=${'input ' + (invalid ? 'invalid ' : '') + cls} value=${value ?? ''} onInput=${(e) => onInput?.(e.currentTarget.value)} ...${rest} />`;
}

/**
 * Time on a 24-hour clock, always HH:mm whatever the phone's language (a browser time field may show AM/PM).
 * Typing "8", "830", "0830" or "8.30" becomes 08:00 / 08:30 when the field is left. onInput gets "HH:mm" or the
 * text as typed while it is not a time yet.
 */
export function normalizeTime(raw) {
  const t = String(raw || '').trim().replace(/[.,;h]/gi, ':');
  let m = t.match(/^(\d{1,2}):(\d{1,2})$/) || t.match(/^(\d{1,2})$/) || null;
  if (!m && /^\d{3,4}$/.test(t)) m = [t, t.slice(0, t.length - 2), t.slice(-2)];
  if (!m) return null;
  const h = Number(m[1]); const min = Number(m[2] ?? 0);
  if (h > 23 || min > 59) return null;
  return String(h).padStart(2, '0') + ':' + String(min).padStart(2, '0');
}
export function TimeInput({ value, onInput, invalid, class: cls = '', ...rest }) {
  return html`<input class=${'input num time24 ' + (invalid ? 'invalid ' : '') + cls} inputmode="numeric" autocomplete="off" maxlength="5" placeholder="HH:MM"
    value=${value ?? ''} onInput=${(e) => onInput?.(e.currentTarget.value.replace(/[^0-9:.]/g, ''))}
    onBlur=${(e) => { const t = normalizeTime(e.currentTarget.value); if (t && t !== e.currentTarget.value) onInput?.(t); }} ...${rest} />`;
}

/** Weekday chips Senin … Minggu. value = "1234567"-style string (1 = Senin). */
export const WEEKDAYS = { 1: ['Sen', 'Senin'], 2: ['Sel', 'Selasa'], 3: ['Rab', 'Rabu'], 4: ['Kam', 'Kamis'], 5: ['Jum', 'Jumat'], 6: ['Sab', 'Sabtu'], 7: ['Min', 'Minggu'] };
export function WeekdayPicker({ value, onChange, invalid, label = 'Hari' }) {
  const on = new Set(String(value || '').split(''));
  return html`<div class=${'days' + (invalid ? ' invalid' : '')} role="group" aria-label=${label}>${[1, 2, 3, 4, 5, 6, 7].map((d) => html`<button type="button" aria-pressed=${on.has(String(d))} aria-label=${WEEKDAYS[d][1]} class=${on.has(String(d)) ? 'on' : ''}
    onClick=${() => { const n = new Set(on); if (n.has(String(d))) n.delete(String(d)); else n.add(String(d)); onChange([...n].sort().join('')); }}>${WEEKDAYS[d][0]}</button>`)}</div>`;
}

/** Decimal input: shows the numeric keypad on phones, accepts 0,25 or 0.25. */
export function DecimalInput({ value, onInput, invalid, ...rest }) {
  return html`<input class=${'input num ' + (invalid ? 'invalid' : '')} inputmode="decimal" autocomplete="off" value=${value ?? ''}
    onInput=${(e) => onInput?.(e.currentTarget.value.replace(/[^0-9.,]/g, ''))} ...${rest} />`;
}

/** Money input: digits only, shown with thousands separators. */
export function MoneyInput({ value, onInput, invalid, ...rest }) {
  const shown = value === '' || value === null || value === undefined ? '' : Number(String(value).split('.')[0]).toLocaleString('id-ID');
  return html`<div class="input-group">
    <span class="addon left">Rp</span>
    <input class=${'input num ' + (invalid ? 'invalid' : '')} inputmode="numeric" autocomplete="off" value=${shown}
      onInput=${(e) => { const d = e.currentTarget.value.replace(/\D/g, '').replace(/^0+(?=\d)/, ''); onInput?.(d); }} ...${rest} />
  </div>`;
}

export function Select({ value, onChange, options, placeholder, invalid, ...rest }) {
  return html`<select class=${'select ' + (invalid ? 'invalid' : '')} value=${value ?? ''} onChange=${(e) => onChange?.(e.currentTarget.value)} ...${rest}>
    ${placeholder !== undefined ? html`<option value="">${placeholder}</option>` : null}
    ${options.map((o) => html`<option value=${o.value} selected=${String(o.value) === String(value ?? '')}>${o.label}</option>`)}
  </select>`;
}

export function Textarea({ value, onInput, invalid, ...rest }) {
  return html`<textarea class=${'textarea ' + (invalid ? 'invalid' : '')} value=${value ?? ''} onInput=${(e) => onInput?.(e.currentTarget.value)} ...${rest} />`;
}

/** The bare on/off switch for list rows. Shows a spinner and ignores taps while onChange(on) is saving. */
export function Toggle({ checked, onChange, disabled, label }) {
  const [busy, run] = useBusy();
  return html`<span class="row" style="gap:8px;flex:none">${busy ? html`<span class="spinner" style="color:var(--ink-subtle)" />` : null}
    <span class="switch"><input type="checkbox" aria-label=${label} checked=${checked} disabled=${busy || disabled} onChange=${(e) => run(onChange(e.currentTarget.checked))} /><span /></span></span>`;
}

export function Switch({ checked, onChange, label, hint, disabled }) {
  return html`<label class="between switch-row" style="min-height:48px;cursor:pointer">
    <span class="stack-sm" style="gap:2px"><b style="font-weight:650">${label}</b>${hint ? html`<span class="subtle">${hint}</span>` : null}</span>
    <${Toggle} checked=${checked} onChange=${onChange} disabled=${disabled} />
  </label>`;
}

/** Up/down arrows of a sortable list row; both are disabled while the new order is saved. */
export function MoveButtons({ name, first, last, onMove }) {
  const [busy, run] = useBusy();
  return html`<div class="stack-sm" style="gap:0;flex:none">
    <button type="button" class="btn btn-sm btn-ghost btn-icon" aria-label=${'Naikkan ' + name} disabled=${busy || first} onClick=${() => run(onMove(-1))}><${Icon} name="up" size="18" class="" /></button>
    <button type="button" class="btn btn-sm btn-ghost btn-icon" aria-label=${'Turunkan ' + name} disabled=${busy || last} onClick=${() => run(onMove(1))}><${Icon} name="down" size="18" class="" /></button></div>`;
}

const textLen = (o) => String(o.label ?? '').length;

/** A choice that does not fit next to each other on a phone becomes a dropdown (never a sideways scroll). */
function PickSelect({ value, onChange, options, label }) {
  return html`<select class="select pick-select" aria-label=${label || 'Pilih'} value=${String(value ?? '')} onChange=${(e) => { const o = options.find((x) => String(x.value) === e.currentTarget.value); if (o) onChange(o.value); }}>
    ${options.map((o) => html`<option value=${String(o.value)} selected=${String(o.value) === String(value ?? '')}>${o.label}${o.count !== undefined ? ` (${o.count})` : ''}</option>`)}
  </select>`;
}

export function Segmented({ value, onChange, options, label }) {
  const phone = useMedia(PHONE);
  if (phone && (options.length > 3 || options.reduce((n, o) => n + textLen(o), 0) > 34)) {
    return html`<${PickSelect} value=${value} onChange=${onChange} options=${options} label=${label} />`;
  }
  return html`<div class="segmented" role="tablist" aria-label=${label}>
    ${options.map((o) => html`<button type="button" role="tab" aria-selected=${value === o.value} class=${value === o.value ? 'active' : ''} onClick=${() => onChange(o.value)}>${o.label}</button>`)}
  </div>`;
}

export function Chips({ value, onChange, options, label }) {
  const phone = useMedia(PHONE);
  if (phone && (options.length > 3 || options.reduce((n, o) => n + textLen(o) + 4, 0) > 36)) {
    return html`<${PickSelect} value=${value} onChange=${onChange} options=${options} label=${label} />`;
  }
  return html`<div class="chips" role="group" aria-label=${label}>
    ${options.map((o) => html`<button type="button" class=${'chip ' + (String(value) === String(o.value) ? 'active' : '')} aria-pressed=${String(value) === String(o.value)} onClick=${() => onChange(o.value)}>
      ${o.label}${o.count !== undefined ? html`<span class="count">${o.count}</span>` : null}
    </button>`)}
  </div>`;
}

export function SearchBox({ value, onInput, placeholder = 'Cari…', autofocus }) {
  const [v, setV] = useState(value || '');
  const t = useRef(null);
  useEffect(() => setV(value || ''), [value]);
  return html`<div class="search">
    <${Icon} name="search" />
    <input class="input" type="search" placeholder=${placeholder} value=${v} autofocus=${autofocus} enterkeyhint="search"
      onInput=${(e) => { const x = e.currentTarget.value; setV(x); clearTimeout(t.current); t.current = setTimeout(() => onInput(x), 250); }} />
  </div>`;
}

export function Badge({ kind = '', children, plain }) {
  return html`<span class=${'badge ' + (kind ? 'badge-' + kind : '') + (plain ? ' plain' : '')}>${children}</span>`;
}

const STOCK = { safe: ['safe', 'Aman'], low: ['low', 'Menipis'], out: ['out', 'Habis'] };
export function StockBadge({ status }) {
  const [k, l] = STOCK[status] || STOCK.safe;
  return html`<${Badge} kind=${k}>${l}<//>`;
}

export function Empty({ icon = 'inbox', title, children }) {
  return html`<div class="empty"><${Icon} name=${icon} /><b>${title}</b>${children ? html`<div>${children}</div>` : null}</div>`;
}

/**
 * Skeleton placeholder while data loads. It stays invisible for the first moment, so a normal answer
 * goes straight to the content (no grey flash); only a slow one shows a calm, steady skeleton.
 */
export function Loading({ rows = 4 }) {
  return html`<div class="stack loading-fade" aria-busy="true" aria-label="Memuat">
    ${Array.from({ length: rows }, () => html`<div class="skeleton" style="height:52px" />`)}
  </div>`;
}

/** A quantity with its unit on ONE line: "12,5 kg". signed → "+3 pcs" / "−5 pcs" (coloured). */
export function Qty({ value, unit, signed, colored, class: cls = '' }) {
  const neg = String(value ?? '').startsWith('-');
  const tone = colored || signed ? (neg ? ' minus' : Number(value) > 0 ? ' plus' : '') : '';
  return html`<span class=${'qty-u' + tone + (cls ? ' ' + cls : '')}>${signed ? signedQty(value) : fmtQty(value)}${unit ? html` <span class="u">${unit}</span>` : null}</span>`;
}

/**
 * One stock movement / adjustment row: what happened on the first line, then the change and the
 * resulting stock on their own line, LEFT-aligned (easy to scan down a list on a phone).
 */
export function MoveRow({ title, meta = [], change, unit, before, after, href }) {
  const neg = String(change).startsWith('-');
  const lines = (Array.isArray(meta) ? meta : [meta]).filter(Boolean);
  const body = html`
    <div class="t">${title}</div>
    <div class="n">
      <span class=${'q ' + (neg ? 'minus' : 'plus')}>${signedQty(change)}${unit ? html` <span class="u">${unit}</span>` : null}</span>
      ${after !== undefined && after !== null ? html`<span class="b">${before !== undefined && before !== null ? fmtQty(before) + ' → ' : 'sisa '}${fmtQty(after)}${unit ? html` <span class="u">${unit}</span>` : null}</span>` : null}
    </div>
    ${lines.length ? html`<div class="m">${lines.map((l, i) => html`${i ? html`<br />` : null}${l}`)}</div>` : null}`;
  return href ? html`<a class="mv" href=${href} style="color:inherit;text-decoration:none">${body}</a>` : html`<div class="mv">${body}</div>`;
}

/** Tabs at the top of grouped pages. On a phone with more than three tabs: one dropdown. */
export function SubNav({ items, label = 'Bagian halaman' }) {
  const phone = useMedia(PHONE);
  const shown = items.filter((i) => !i.hidden);
  if (shown.length < 2) return null;
  if (phone && (shown.length > 3 || shown.reduce((n, i) => n + textLen(i) + 4, 0) > 36)) {
    const on = shown.find((i) => i.on);
    return html`<div class="subnav-select"><${PickSelect} label=${label} value=${on?.href} options=${shown.map((i) => ({ value: i.href, label: i.label }))} onChange=${(href) => { location.href = href; }} /></div>`;
  }
  return html`<nav class="subnav" aria-label=${label}>
    ${shown.map((i) => html`<a href=${i.href} class=${i.on ? 'on' : ''} aria-current=${i.on ? 'page' : undefined}>${i.label}</a>`)}
  </nav>`;
}

/** Secondary actions behind one "Lainnya" button. items: [{ label, icon, onClick, danger, hidden }] */
export function MoreMenu({ items, label = 'Lainnya', down = false, size = '', iconOnly = false }) {
  const ref = useRef(null);
  const shown = items.filter((i) => i && !i.hidden);
  useEffect(() => {
    const close = (e) => { if (ref.current && !ref.current.contains(e.target)) ref.current.open = false; };
    document.addEventListener('click', close);
    return () => document.removeEventListener('click', close);
  }, []);
  if (!shown.length) return null;
  return html`<details class="more" ref=${ref}>
    <summary class=${'btn' + (size ? ' btn-' + size : '') + (iconOnly ? ' btn-icon' : '')} role="button" aria-label=${iconOnly ? label : undefined} title=${iconOnly ? label : undefined}><${Icon} name="more" />${iconOnly ? null : label}</summary>
    <div class=${'more-menu' + (down ? ' down' : '')} role="menu">
      ${shown.map((i) => html`<button type="button" role="menuitem" class=${i.danger ? 'danger' : ''} onClick=${() => { ref.current.open = false; i.onClick(); }}>
        ${i.icon ? html`<${Icon} name=${i.icon} />` : null}${i.label}</button>`)}
    </div>
  </details>`;
}

export function ErrorBox({ error, onRetry }) {
  if (!error) return null;
  return html`<div class="alert alert-danger" role="alert">
    <${Icon} name="alert" />
    <div class="grow stack-sm">
      <span>${error.message}</span>
      ${onRetry ? html`<div><${Button} size="sm" icon="refresh" onClick=${onRetry}>Coba lagi<//></div>` : null}
    </div>
  </div>`;
}

export function Alert({ kind = 'info', icon, children }) {
  return html`<div class=${'alert alert-' + kind}><${Icon} name=${icon || (kind === 'info' ? 'info' : kind === 'success' ? 'check' : 'alert')} /><div class="grow">${children}</div></div>`;
}

export function PageHead({ title, subtitle, back, actions }) {
  return html`<div>
    ${back ? html`<button class="back" onClick=${() => (typeof back === 'string' ? (location.hash = back) : history.back())}><${Icon} name="chevL" size="18" class="" />Kembali</button>` : null}
    <div class="page-head">
      <div class="grow"><h1>${title}</h1>${subtitle ? html`<p>${subtitle}</p>` : null}</div>
      ${actions ? html`<div class="row no-print">${actions}</div>` : null}
    </div>
  </div>`;
}

export function Pager({ page, perPage, total, onPage }) {
  const pages = Math.max(1, Math.ceil(total / perPage));
  if (pages <= 1) return null;
  return html`<div class="between" style="margin-top:12px">
    <${Button} size="sm" icon="chevL" disabled=${page <= 1} onClick=${() => onPage(page - 1)}>Sebelumnya<//>
    <span class="subtle">Hal. ${page} dari ${pages}</span>
    <${Button} size="sm" disabled=${page >= pages} onClick=${() => onPage(page + 1)}>Berikutnya<//>
  </div>`;
}

// ------------------------------------------------------------------ sheet (bottom sheet on phones, dialog on desktop)

let openSheets = 0;
// A double tap on a sheet button closes the sheet with the first tap; the second would land on whatever lies
// below (often the bottom menu) and leave the page. The second tap of a double tap (detail 2+) right after a
// sheet closed is ignored; a separate, deliberate tap still works at once.
let sheetClosedAt = 0;
if (typeof document !== 'undefined') {
  document.addEventListener('click', (e) => {
    if (e.detail < 2 || Date.now() - sheetClosedAt > 600 || e.target?.closest?.('.sheet')) return;
    e.preventDefault();
    e.stopPropagation();
  }, true);
}
/**
 * Bottom sheet on phones, dialog on desktop. If something was typed and the user taps outside, presses
 * Back, Escape or the X, it first asks whether to close, so input is never lost by one wrong tap.
 */
export function Sheet({ title, onClose, children, footer, wide, guard = true }) {
  const ref = useRef(null);
  const dirty = useRef(false);
  const [ask, setAsk] = useState(false);
  const tryClose = () => {
    if (!onClose) return false; // busy: stay open
    if (guard && dirty.current) { setAsk(true); return false; }
    onClose();
    return true;
  };
  const tc = useRef(tryClose);
  tc.current = tryClose;
  useBackClose(() => tc.current());
  useEffect(() => {
    const prev = document.activeElement;
    const onKey = (e) => { if (e.key === 'Escape' && !e.defaultPrevented) tc.current(); };
    document.addEventListener('keydown', onKey);
    openSheets += 1;
    document.body.style.overflow = 'hidden';
    const first = ref.current?.querySelector('input, select, textarea, button:not(.sheet-close)');
    if (first && window.matchMedia('(min-width: 720px)').matches) first.focus();
    return () => { document.removeEventListener('keydown', onKey); openSheets -= 1; sheetClosedAt = Date.now(); if (!openSheets) document.body.style.overflow = ''; prev?.focus?.(); };
  }, []);
  const touched = (e) => { if (e.target?.matches?.('input:not([type=search]):not([type=file]), textarea, select')) dirty.current = true; };
  return html`<div class="overlay" onClick=${(e) => { if (e.target === e.currentTarget) tryClose(); }}>
    <div class=${'sheet' + (wide ? ' wide' : '')} role="dialog" aria-modal="true" aria-label=${title} ref=${ref} onInput=${touched}>
      <div class="sheet-head"><h2>${title}</h2><${Button} kind="ghost" class="btn-icon sheet-close" icon="x" aria-label="Tutup" onClick=${() => { tryClose(); }} /></div>
      <div class="sheet-body">${children}</div>
      ${ask ? html`<div class="sheet-ask" role="alertdialog" aria-label="Isian belum disimpan">
        <b>Isian belum disimpan. Tutup?</b>
        <div class="row"><button type="button" class="btn btn-sm grow" onClick=${() => setAsk(false)}>Lanjut mengisi</button>
        <button type="button" class="btn btn-sm btn-danger grow" onClick=${() => onClose?.()}>Ya, tutup</button></div></div>` : null}
      ${footer ? html`<div class="sheet-foot">${footer}</div>` : null}
    </div>
  </div>`;
}

/** Asks for confirmation (and optionally a reason). onConfirm(reason) may be async. */
export function ConfirmSheet({ title, message, confirmLabel = 'Ya, lanjutkan', kind = 'primary', reason, reasonLabel = 'Alasan', reasonRequired, onConfirm, onClose }) {
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const go = async () => {
    if (reason && reasonRequired && !text.trim()) { setErr({ message: reasonLabel + ' wajib diisi.' }); return; }
    setBusy(true);
    setErr(null);
    try { await onConfirm(text.trim()); onClose(); } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${title} onClose=${onClose} guard=${false} footer=${html`
      <${Button} onClick=${() => onClose()} disabled=${busy}>Batal<//>
      <${Button} kind=${kind} loading=${busy} onClick=${go}>${confirmLabel}<//>`}>
    <div class="stack">
      ${message ? html`<p>${message}</p>` : null}
      ${reason ? html`<${Field} label=${reasonLabel + (reasonRequired ? '' : ' (opsional)')}><${Textarea} value=${text} onInput=${setText} maxlength="1000" /><//>` : null}
      <${ErrorBox} error=${err} />
    </div>
  <//>`;
}

/** Searchable list in a sheet — used to pick a raw material, a supplier, etc. */
export function PickerSheet({ title, items, onPick, onClose, render: renderItem, placeholder = 'Cari…', emptyText = 'Tidak ditemukan.' }) {
  const [q, setQ] = useState('');
  const norm = (s) => String(s || '').toLowerCase();
  const list = items.filter((i) => !q || norm(i.label).includes(norm(q)) || norm(i.search).includes(norm(q)));
  return html`<${Sheet} title=${title} onClose=${onClose}>
    <div class="stack">
      <div class="search"><${Icon} name="search" /><input class="input" type="search" placeholder=${placeholder} value=${q} onInput=${(e) => setQ(e.currentTarget.value)} autofocus /></div>
      ${list.length === 0 ? html`<${Empty} icon="search" title=${emptyText} />` : html`
      <ul class="list card">
        ${list.slice(0, 200).map((i) => html`<li><button class="list-item" onClick=${() => onPick(i)} disabled=${i.disabled}>
          <div class="grow">${renderItem ? renderItem(i) : html`<div class="title">${i.label}</div>${i.meta ? html`<div class="meta">${i.meta}</div>` : null}`}</div>
          <${Icon} name="chevR" class="chev" />
        </button></li>`)}
      </ul>`}
    </div>
  <//>`;
}

export function Toasts() {
  const list = useToasts();
  return html`<div class="toasts" aria-live="polite">
    ${list.map((t) => html`<div class=${'toast ' + t.kind}><${Icon} name=${t.kind === 'error' ? 'alert' : t.kind === 'success' ? 'check' : 'info'} /><span>${t.message}</span></div>`)}
  </div>`;
}

const APP_ICON = { pos: 'store', cashflow: 'wallet', purchase: 'cart', stock: 'box', absence: 'user', report: 'chart', delivery: 'truck', kitchen: 'receipt', users: 'user', guide: 'book', app: 'grid' };

/**
 * Links at the bottom of a menu. Owner/Admin: back to the Portal. Staff never see a "dashboard": only the
 * other apps they were given (none = nothing to show), and how to sign out.
 */
export function PortalLinks({ sidebar = false }) {
  const u = session.me?.user;
  const base = session.config?.portal_url || '';
  const staff = u?.role?.key === 'staff';
  const links = staff
    ? (u.apps || []).map((a) => ({ href: `${base}/buka/${a.key}`, label: a.name.replace(/^Van Damik\s+/, ''), icon: APP_ICON[a.icon] || 'grid' }))
    : [{ href: portalHome(), label: 'Kembali ke Portal', icon: 'grid' }];
  if (!session.config?.dev_auth) links.push({ href: base ? base + '/keluar' : '/', label: 'Keluar', icon: 'logout', danger: true });
  if (!links.length) return null;
  if (sidebar) return links.map((l) => html`<a href=${l.href}><${Icon} name=${l.icon} />${l.label}</a>`);
  const apps = links.filter((l) => !l.danger);
  return html`<div class="stack-sm">
    ${staff && apps.length ? html`<div class="section-title" style="margin:6px 0 0">Pindah aplikasi</div>` : null}
    ${links.map((l) => html`<a class=${'btn btn-block' + (l.danger ? ' btn-danger' : '')} href=${l.href}><${Icon} name=${l.icon} />${l.label}</a>`)}
  </div>`;
}

/** Full-page message for no-access / setup problems — never shows module data. */
export function StatePage({ logo, title, message, error }) {
  const code = error instanceof ApiError ? error.code : null;
  return html`<div class="state-page"><div class="state-card">
    <img class="logo-lg" src=${logo} alt="" width="72" height="72" />
    <h1>${title}</h1>
    <p>${message}</p>
    <div class="stack">
      <a class="btn btn-primary btn-block" href=${portalHome()}>Kembali ke Portal</a>
      <button class="btn btn-block" onClick=${() => location.reload()}>Muat ulang</button>
    </div>
    ${code ? html`<p class="subtle" style="margin:14px 0 0">Kode: ${code}</p>` : null}
  </div></div>`;
}

/** Which outlet is on the screen. Nothing is shown while there is only one outlet. */
export function OutletPicker() {
  const o = outlet();
  if (!o || o.items.length < 2) return null;
  const mayAll = ['owner', 'admin'].includes(session.me.user.role.key);
  const now = o.all ? 'all' : String(o.current.id);
  return html`<label class="outlet-pick"><${Icon} name="store" size="18" class="" /><span class="sr-only">Cabang</span>
    <select aria-label="Cabang" value=${now} onChange=${(e) => chooseOutlet(e.currentTarget.value)}>
      ${mayAll ? html`<option value="all" selected=${now === 'all'}>Semua cabang</option>` : null}
      ${o.items.map((i) => html`<option value=${String(i.id)} selected=${now === String(i.id)}>${i.name}${i.active ? '' : ' (nonaktif)'}</option>`)}
    </select></label>`;
}

/** The name of the outlet in a list row, only while several outlets are shown together. */
export function outletLabel(name) {
  return allOutlets() && name ? name : null;
}

/** Shown on forms that save something: first choose one outlet. */
export function ChooseOutlet({ what = 'mengisi halaman ini' }) {
  return html`<${Empty} icon="store" title="Pilih satu cabang dulu">Anda sedang melihat semua cabang. Pilih cabang di bagian atas untuk ${what}.<//>`;
}

export function DevBanner() {
  if (!session.config?.dev_auth) return null;
  const users = { owner: 'Owner', admin: 'Admin', staff: 'Karyawan (Staff Uji)', staff2: 'Karyawan (Staff Kedua)' };
  return html`<div class="dev-banner no-print">DEV lokal (tanpa Portal) · <label>Masuk sebagai
      <select value=${session.devUser} onChange=${(e) => { localStorage.setItem('vdos-dev-user', e.currentTarget.value); location.reload(); }}>
        ${Object.entries(users).map(([k, v]) => html`<option value=${k} selected=${session.devUser === k}>${v}</option>`)}
      </select>
    </label>
  </div>`;
}

// ------------------------------------------------------------------ connection banner

/** Shown on every page when the internet or the server is gone; nothing typed is lost. */
export function NetBanner() {
  const n = useNet();
  const [busy, setBusy] = useState(false);
  if (n.online && n.server === 'ok') return null;
  const msg = !n.online || n.server === 'offline'
    ? ['Internet terputus', 'Isian Anda tetap di layar. Kirim lagi setelah internet kembali.']
    : n.server === 'down'
      ? ['Server sedang bermasalah', 'Data tidak hilang. Coba lagi beberapa saat.']
      : ['Server tidak dapat dihubungi', 'Periksa internet Anda, lalu coba lagi.'];
  return html`<div class="net-banner no-print" role="status">
    <${Icon} name="alert" />
    <div class="grow"><b>${msg[0]}</b><span>${msg[1]}</span></div>
    <button type="button" class="btn btn-sm" disabled=${busy} onClick=${async () => { setBusy(true); await pingServer(); setBusy(false); }}>${busy ? html`<span class="spinner" />` : 'Coba lagi'}</button>
  </div>`;
}

// ------------------------------------------------------------------ photos

/** An image from the API. Uses the session cookie; in local dev mode (header auth) it loads a blob. */
export function Photo({ src, alt = '', class: cls = 'thumb', onClick }) {
  const dev = !!session.config?.dev_auth;
  const local = src ? localPhoto(src) : null;
  const [url, setUrl] = useState(local || (dev ? null : 'api/' + src));
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    setFailed(false);
    if (!src) return undefined;
    if (local) { setUrl(local); return undefined; }
    if (!dev) { setUrl('api/' + src); return undefined; }
    let u = null;
    blobUrl(src).then((x) => { u = x; setUrl(x); }).catch(() => setFailed(true));
    return () => { if (u) URL.revokeObjectURL(u); };
  }, [src]);
  if (failed) return html`<div class=${cls + ' photo-missing'}><${Icon} name="alert" /></div>`;
  if (!url) return html`<div class=${cls + ' skeleton'} />`;
  return html`<img class=${cls} src=${url} alt=${alt} loading="lazy" onError=${() => setFailed(true)} onClick=${onClick} />`;
}

/** Full-screen photo viewer. */
export function PhotoViewer({ src, title, onClose }) {
  return html`<${Sheet} title=${title || 'Foto'} onClose=${onClose} wide>
    <${Photo} src=${src} class="photo-full" />
  <//>`;
}
