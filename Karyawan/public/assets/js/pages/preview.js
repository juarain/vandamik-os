// Admin: the store report exactly as the employee sees it. It uses the employee's own component (ReportView);
// nothing is sent or saved from here. On a computer it is shown inside a frame as wide as a phone or tablet.
import { html, render, useState, useEffect, useRef, useApi, toast, allOutlets, useMedia } from '../lib.js';
import { Loading, ErrorBox, Empty, PageHead, SubNav, Segmented, Select, ChooseOutlet } from '../ui.js';
import { REPORT_KINDS } from '../hr.js';
import { ReportView } from './report.js';

const SIZES = { phone: [390, 760, 'HP'], tablet: [768, 900, 'Tablet'] };
let told = 0;
const nothingSaved = () => { if (Date.now() - told > 2500) { told = Date.now(); toast('Ini hanya Preview. Tidak ada yang disimpan atau dikirim.', 'info'); } };

/** A document of its own, so the page is laid out for the width of the frame and not for the computer screen. */
function DeviceFrame({ size, children }) {
  const frame = useRef(null);
  const [root, setRoot] = useState(null);
  const [w, h, name] = SIZES[size];
  const setup = () => {
    const doc = frame.current?.contentDocument;
    if (!doc?.body || doc.getElementById('app')) return;
    doc.documentElement.lang = 'id';
    for (const l of document.querySelectorAll('link[rel="stylesheet"]')) { const c = doc.createElement('link'); c.rel = 'stylesheet'; c.href = l.href; doc.head.append(c); }
    const el = doc.createElement('div');
    el.id = 'app';
    doc.body.append(el);
    // A link inside the preview must not open a page in the little frame.
    doc.addEventListener('click', (e) => { if (e.target.closest?.('a[href]')) { e.preventDefault(); nothingSaved(); } }, true);
    setRoot(el);
  };
  useEffect(() => { setup(); }, []);
  useEffect(() => { if (root) render(html`<main class="content preview-content">${children}</main>`, root); });
  useEffect(() => () => { if (root) render(null, root); }, [root]);
  return html`<div class="device" style=${`width:min(100%, ${w + 24}px)`}><iframe ref=${frame} title=${'Preview di ' + name} style=${`height:${h}px`} onLoad=${setup} /></div>`;
}

export function TaskPreview({ query }) {
  const kind = query.kind === 'closing' ? 'closing' : 'opening';
  const [scope, setScope] = useState('all');
  const [position, setPosition] = useState('');
  const [size, setSize] = useState('phone');
  const small = useMedia('(max-width: 899px)');
  const none = allOutlets();
  const list = useApi(none ? null : 'checklists/' + kind);
  const { data, error, loading, reload } = useApi(none ? null : `checklists/${kind}/preview`, { all: scope === 'all' ? '1' : '', position });
  if (none) return html`<div class="stack"><${PageHead} back="#/daftar-tugas" title="Preview" /><${ChooseOutlet} /></div>`;
  const link = (k) => '#/daftar-tugas/preview?kind=' + k;
  const positions = list.data?.positions || [];
  const page = !data ? null : html`<${ReportView} key=${kind + scope + position} kind=${kind} data=${data} reload=${async () => {}} preview=${nothingSaved} />`;
  return html`<div class="stack">
    <${PageHead} back=${'#/daftar-tugas?kind=' + kind} title="Preview" subtitle="Tampilan yang dilihat karyawan" />
    <${SubNav} items=${[{ href: link('opening'), label: 'Buka toko', on: kind === 'opening' }, { href: link('closing'), label: 'Tutup toko', on: kind === 'closing' }]} />
    <div class="filters">
      <${Select} aria-label="Tugas yang ditampilkan" value=${scope} onChange=${setScope} options=${[{ value: 'all', label: 'Semua tugas' }, { value: 'today', label: 'Hanya jadwal hari ini' }]} />
      ${positions.length ? html`<${Select} aria-label="Jabatan" value=${position} onChange=${setPosition} placeholder="Semua jabatan" options=${positions.map((p) => ({ value: p, label: p }))} />` : null}
      ${small ? null : html`<${Segmented} label="Ukuran layar" value=${size} onChange=${setSize} options=${Object.entries(SIZES).map(([value, x]) => ({ value, label: x[2] }))} />`}
    </div>
    <div class="preview-tag" role="note"><b>Preview</b><span>Tombol di bawah ini tidak menyimpan atau mengirim apa pun.</span></div>
    ${error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : !data ? html`<${Loading} rows=${5} />`
      : data.items.length === 0 ? html`<${Empty} icon="clipboard" title=${scope === 'all' ? 'Belum ada tugas' : 'Tidak ada tugas untuk hari ini'}>${REPORT_KINDS[kind]} tidak berisi tugas dengan pilihan ini.<//>`
      : small ? html`<div class=${loading ? 'is-reloading' : ''}>${page}</div>` : html`<${DeviceFrame} key=${size} size=${size}>${page}<//>`}
  </div>`;
}
