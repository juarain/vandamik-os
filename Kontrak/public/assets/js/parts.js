// Pieces used by both the admin pages and the candidate page: status, region lists, the contract on screen.
import { html, useState, useEffect, ApiError } from './lib.js';
import { Badge, Field, Select } from './ui.js';

export const STATUS = {
  draft: ['', 'Draft'], waiting_data: ['warning', 'Menunggu Pengisian'], data_complete: ['info', 'Data Lengkap'], waiting_signature: ['brand', 'Menunggu Tanda Tangan'],
  completed: ['success', 'Selesai'], expired: ['danger', 'Kedaluwarsa'], cancelled: ['danger', 'Dibatalkan'],
};
export const StatusBadge = ({ status }) => html`<${Badge} kind=${STATUS[status][0]}>${STATUS[status][1]}<//>`;
export const TYPE_SHORT = { pkwt: 'PKWT', pkwtt: 'PKWTT' };

/** "+6281234567890" → "+62 812-3456-7890" */
export function phone(v) {
  const m = String(v || '').match(/^\+62(\d{3})(\d{3,4})(\d+)$/);
  return m ? `+62 ${m[1]}-${m[2]}-${m[3]}` : v || '';
}

// ------------------------------------------------------------------ regions (static files, official list)

const cache = {};
function load(name) {
  cache[name] ??= fetch(`assets/wilayah/${name}.json`).then((r) => { if (!r.ok) throw new Error(); return r.json(); })
    .catch(() => { delete cache[name]; throw new ApiError(0, 'network', 'Daftar wilayah belum bisa dimuat. Periksa internet Anda.'); });
  return cache[name];
}

/** The list, or null while it loads. */
export function useRegions(name) {
  const [state, setState] = useState({ name: null, list: null, error: null });
  const [again, setAgain] = useState(0);
  useEffect(() => {
    let live = true;
    if (!name) { setState({ name, list: null, error: null }); return undefined; }
    load(name).then((list) => live && setState({ name, list, error: null })).catch((error) => live && setState({ name, list: null, error }));
    return () => { live = false; };
  }, [name, again]);
  return { list: state.name === name ? state.list : null, error: state.name === name ? state.error : null, retry: () => setAgain(again + 1) };
}

export function ProvinceField({ label, value, onChange, error, hint }) {
  const { list, error: failed, retry } = useRegions('provinsi');
  return html`<${Field} label=${label} error=${error} hint=${failed ? html`${failed.message} <button type="button" class="link" onClick=${retry}>Coba lagi</button>` : hint}>
    <${Select} value=${value} onChange=${onChange} invalid=${!!error} placeholder=${list ? 'Pilih provinsi' : 'Memuat…'} options=${(list || []).map((p) => ({ value: p.v, label: p.l }))} /><//>`;
}

/** Province → regency → district. value: { province, regency, district }; set(patch). */
export function RegionFields({ value, set, errors = {}, districtOptional }) {
  const { list } = useRegions(value.province || null);
  const regency = list?.find((r) => r.v === value.regency);
  return html`<div class="stack">
    <${ProvinceField} label="Provinsi" value=${value.province} error=${errors.province} onChange=${(v) => set({ province: v, regency: '', district: '' })} />
    <${Field} label="Kabupaten/kota" error=${errors.regency}>
      <${Select} value=${value.regency} invalid=${!!errors.regency} disabled=${!value.province} placeholder=${value.province ? (list ? 'Pilih kabupaten/kota' : 'Memuat…') : 'Pilih provinsi dulu'}
        options=${(list || []).map((r) => ({ value: r.v, label: r.l }))} onChange=${(v) => set({ regency: v, district: '' })} /><//>
    <${Field} label=${'Kecamatan' + (districtOptional ? ' (opsional)' : '')} error=${errors.district}>
      <${Select} value=${value.district} invalid=${!!errors.district} disabled=${!regency} placeholder=${regency ? 'Pilih kecamatan' : 'Pilih kabupaten/kota dulu'}
        options=${(regency?.c || []).map((c) => ({ value: c, label: c }))} onChange=${(v) => set({ district: v })} /><//>
  </div>`;
}

// ------------------------------------------------------------------ the contract as text

const mark = (text) => String(text).split(/(\[(?:diisi calon karyawan|dibuat saat terbit|belum diisi|diisi saat membuat kontrak)\])/).map((p, i) => (i % 2 ? html`<mark class=${p === '[belum diisi]' ? 'gap' : ''}>${p.slice(1, -1)}</mark>` : p));
const Blocks = ({ items }) => items.map((b) => (b.m ? html`<div class="doc-li"><span>${b.m}</span><p>${mark(b.x)}</p></div>` : html`<p>${mark(b.x)}</p>`));
const Rows = ({ label, rows }) => html`<section><h3>${label}</h3><dl>${rows.map(([k, v]) => html`<div><dt>${k}</dt><dd>${mark(v)}</dd></div>`)}</dl></section>`;

/** Shows the same structure the PDF prints. */
export function DocView({ doc, logo, signNote = {} }) {
  return html`<article class="doc">
    <header>${logo ? html`<div class="doc-logo">${logo}</div>` : null}<h2>${doc.title}</h2><p class="doc-no">Nomor: ${mark(doc.number)}</p></header>
    ${doc.parties.map((p) => html`<${Rows} label=${p.label} rows=${p.rows} />`)}
    <${Rows} label="Ringkasan pekerjaan" rows=${doc.summary} />
    <${Blocks} items=${doc.intro} />
    ${doc.sections.map((s) => html`<section class="doc-sec"><h4>Pasal ${s.no}<br />${mark(s.heading)}</h4><${Blocks} items=${s.blocks} /></section>`)}
    <${Blocks} items=${doc.closing} />
    <footer><p>${mark(doc.place_date)}</p>
      <div class="doc-sign">${['company', 'employee'].map((w) => html`<div><b>${w === 'company' ? 'Pihak Pertama' : 'Pihak Kedua'}</b><span>${mark(doc.sign[w].org)}</span><i>${signNote[w] || ''}</i><b>${mark(doc.sign[w].name)}</b><span>${mark(doc.sign[w].role)}</span></div>`)}</div></footer>
  </article>`;
}
