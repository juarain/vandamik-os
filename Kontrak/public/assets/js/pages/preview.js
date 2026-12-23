// "LIHAT PREVIEW" — a contract template or draft shown in its own tab as the finished document would look.
// Read only: nothing is saved, no link or invitation is made and no status changes. "Simulasi sudah
// ditandatangani" only draws example marks in the browser, clearly labelled; it never uses the real company
// signature and cannot be downloaded as a signed contract.
import { html, api, useState, useEffect, toastError, uid } from '../lib.js';
import { Button, Select, Loading, ErrorBox, Alert, Chips, Toasts, Photo } from '../ui.js';
import { DocView } from '../parts.js';

const KEY = 'ct-preview:';

/** Opens the preview of text that may not be saved yet: the text goes to the new tab through localStorage. */
export function openPreview({ content, templateId, contractId, type }) {
  const q = new URLSearchParams();
  if (content) {
    const k = uid();
    try { localStorage.setItem(KEY + k, JSON.stringify({ content, type, at: Date.now() })); q.set('k', k); } catch { /* storage full: fall back to the saved text */ }
  }
  if (templateId) q.set('template', templateId);
  if (contractId) q.set('kontrak', contractId);
  if (type) q.set('jenis', type);
  const w = window.open('#/pratinjau?' + q.toString(), '_blank');
  if (!w) location.hash = '#/pratinjau?' + q.toString(); // pop-ups blocked: open here instead
}

// Example marks for the simulation: plainly drawn lines, never a real signature.
const Scribble = ({ who }) => html`<span class="sim-sign"><svg viewBox="0 0 160 56" width="150" height="52" aria-hidden="true">
    <path d=${who === 'company' ? 'M8 40 C 22 8, 34 8, 40 34 S 58 52, 70 22 S 92 6, 104 34 S 130 46, 152 18' : 'M10 30 C 26 50, 40 6, 56 30 S 84 48, 96 20 S 124 10, 150 38'} fill="none" stroke="#1e3a8a" stroke-width="2.6" stroke-linecap="round" />
  </svg><small>Contoh tanda tangan (simulasi)</small></span>`;

export function PreviewPage({ query }) {
  const [stored] = useState(() => {
    if (!query.k) return null;
    try { const raw = localStorage.getItem(KEY + query.k); return raw ? JSON.parse(raw) : null; } catch { return null; }
  });
  const [outletId, setOutletId] = useState('');
  const [draftId, setDraftId] = useState(query.kontrak || '');
  const [mode, setMode] = useState('before');
  const [data, setData] = useState(null);
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const lost = query.k && !stored && !query.template;

  const body = () => ({
    content: stored?.content,
    template_id: !stored && query.template ? Number(query.template) : undefined,
    contract_type: stored?.type || query.jenis || undefined,
    contract_id: draftId ? Number(draftId) : undefined,
    outlet_id: outletId ? Number(outletId) : undefined,
  });
  useEffect(() => {
    if (lost) return;
    let live = true;
    setErr(null);
    api('preview', { method: 'POST', body: body() }).then((d) => { if (live) { setData(d); if (!outletId) setOutletId(String(d.outlet.id)); } }).catch((e) => live && setErr(e));
    return () => { live = false; };
  }, [outletId, draftId]);
  // The copy in localStorage is only needed to open this tab.
  useEffect(() => { if (query.k) setTimeout(() => { try { localStorage.removeItem(KEY + query.k); } catch { /* ignore */ } }, 1500); }, []);
  useEffect(() => { document.title = 'Preview kontrak · Van Damik'; }, []);

  const pdf = async () => {
    setBusy(true);
    try {
      const res = await api('preview/pdf', { method: 'POST', body: body(), raw: true });
      const url = URL.createObjectURL(await res.blob());
      const a = document.createElement('a'); a.href = url; a.download = 'Preview-kontrak.pdf'; document.body.append(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 2000);
    } catch (e) { toastError(e); }
    setBusy(false);
  };

  if (lost) return html`<div class="preview-page"><${Alert} kind="warning">Isi template untuk preview ini sudah tidak tersedia. Tutup tab ini lalu tekan <b>Lihat Preview</b> lagi.<//></div>`;
  const sim = mode === 'signed';
  return html`<div class="preview-page">
    <div class="preview-bar no-print">
      <div class="preview-title"><b>Preview kontrak</b><span class="subtle">${data ? data.type_label : ''}${data?.draft ? ' · data dari draft ' + data.draft.name : ''}</span></div>
      <div class="preview-tools">
        <${Select} aria-label="Cabang" value=${outletId} onChange=${setOutletId} options=${(data?.outlets || []).map((o) => ({ value: String(o.id), label: o.name }))} />
        ${!query.kontrak ? html`<${Select} aria-label="Data karyawan" value=${draftId} onChange=${setDraftId} options=${[{ value: '', label: 'Tanpa karyawan (contoh kosong)' }, ...(data?.drafts || []).map((d) => ({ value: String(d.id), label: 'Draft: ' + d.label }))]} />` : null}
        <${Chips} value=${mode} onChange=${setMode} options=${[{ value: 'before', label: 'Sebelum tanda tangan' }, { value: 'signed', label: 'Simulasi sudah ditandatangani' }]} />
      </div>
      <div class="btn-row">
        <${Button} size="sm" icon="printer" onClick=${() => window.print()}>Cetak<//>
        <${Button} size="sm" icon="download" loading=${busy} disabled=${!data || sim} title=${sim ? 'Simulasi tanda tangan tidak bisa diunduh' : ''} onClick=${pdf}>Unduh PDF<//>
        <${Button} size="sm" onClick=${() => window.close()}>Tutup tab<//>
      </div>
    </div>
    <div class="preview-note"><${Alert} kind=${sim ? 'warning' : 'info'}>${sim
      ? html`<b>SIMULASI.</b> Tanda tangan di bawah hanya contoh tampilan, bukan tanda tangan asli, dan dokumen ini tidak sah sebagai kontrak.`
      : html`<b>Preview saja.</b> Tidak ada yang disimpan, tidak ada undangan yang dikirim, dan status kontrak tidak berubah. Bagian berwarna diisi nanti.`}<//></div>
    ${data?.missing?.length ? html`<div class="no-print"><${Alert} kind="warning"><b>Data belum lengkap:</b> ${data.missing.map((m) => m.label).join(', ')}. Kontrak belum bisa diterbitkan sebelum data ini diisi${data.missing.some((m) => m.where === 'outlet') ? ' (lengkapi di menu Cabang)' : ''}.<//></div>` : null}
    ${err ? html`<${ErrorBox} error=${err} />` : !data ? html`<${Loading} />` : html`<section class=${'card preview-doc' + (sim ? ' sim' : '')} data-watermark=${sim ? 'SIMULASI' : 'PREVIEW'}>
      <${DocView} doc=${data.document}
        logo=${data.document.logo_file_id === null ? html`<img class="logo-img" src="assets/vandamik.png" alt="Logo perusahaan" />` : html`<${Photo} src="settings/logo" alt="Logo perusahaan" class="logo-img" />`}
        signNote=${sim ? { company: html`<${Scribble} who="company" />`, employee: html`<${Scribble} who="employee" />` } : { company: '(belum ditandatangani)', employee: '(belum ditandatangani)' }} />
    </section>`}
  </div>
  <${Toasts} />`;
}
