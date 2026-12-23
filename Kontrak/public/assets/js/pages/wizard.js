// New contract in three steps: outlet → job → check and issue. The draft is saved on the server at step 3.
import { html, api, useApi, useState, useEffect, useRef, can, errorFields, navigate, toast, toastError, rupiah, download } from '../lib.js';
import { Icon, Button, LinkButton, Field, Input, MoneyInput, Textarea, Select, Segmented, Loading, ErrorBox, Alert, PageHead, Empty, Sheet } from '../ui.js';
import { useDraft, DraftNote } from '../kit.js';
import { Preview, IssueSheet, WHERE } from './contracts.js';
import { SectionsEditor } from './templates.js';

const STEPS = ['Cabang', 'Pekerjaan', 'Periksa'];
const blank = () => ({ outlet_id: '', candidate_name: '', candidate_phone: '', position: '', salary: '', start_date: '', contract_type: '', duration_months: '', end_date: '', by: 'months', extra_terms: '', template_id: '', values: {} });
const fromContract = (c) => ({
  outlet_id: c.outlet_id, candidate_name: c.candidate_name, candidate_phone: c.candidate_phone || '', position: c.position, salary: String(c.salary), start_date: c.start_date, contract_type: c.contract_type,
  duration_months: c.duration_months || '', end_date: c.end_date || '', by: c.duration_months || !c.end_date ? 'months' : 'date', extra_terms: c.extra_terms || '', template_id: c.template_id, values: c.content.values || {},
});

export function Wizard({ params }) {
  const id = params?.id;
  const [c, setC] = useState(null);
  const [error, setError] = useState(null);
  const load = () => api('contracts/' + id).then(setC).catch(setError);
  useEffect(() => { if (id) load(); }, [id]);
  if (error) return html`<${PageHead} title="Edit draft" back /><${ErrorBox} error=${error} onRetry=${() => { setError(null); load(); }} />`;
  if (id && !c) return html`<${Loading} />`;
  if (c && c.status !== 'draft') return html`<${Empty} icon="lock" title="Kontrak ini bukan draft lagi"><a href=${'#/kontrak/' + c.id}>Buka detail kontrak</a><//>`;
  return html`<${Form} contract=${c} />`;
}

function Form({ contract }) {
  const { data: outlets, error: e1, reload: r1 } = useApi('outlets');
  const { data: templates, error: e2, reload: r2 } = useApi('templates');
  const [saved, setSaved] = useState(contract);
  const [f, setF, draft] = useDraft('kontrak-' + (contract ? contract.id + '-' + contract.updated_at : 'baru'), contract ? fromContract(contract) : blank);
  const [step, setStep] = useState(contract ? 2 : 1);
  const [errs, setErrs] = useState({});
  const [err, setErr] = useState(null);
  const [stamp, setStamp] = useState(0);
  const [sheet, setSheet] = useState(null);
  const top = useRef(null);
  const set = (patch) => { setF({ ...f, ...patch }); setErrs((x) => Object.fromEntries(Object.entries(x).filter(([k]) => !(k in patch)))); };
  const go = (n) => { setStep(n); setErr(null); top.current?.scrollIntoView({ block: 'start' }); };

  const usable = (outlets || []).filter((o) => o.active);
  const outlet = usable.find((o) => o.id === Number(f.outlet_id));
  const choices = (templates || []).filter((t) => t.contract_type === f.contract_type && (t.is_active || t.id === saved?.template_id));
  const templateId = choices.some((t) => t.id === Number(f.template_id)) ? Number(f.template_id) : choices[0]?.id || null;
  const sameTemplate = saved && saved.template_id === templateId;
  const { data: template } = useApi(templateId && !sameTemplate ? 'templates/' + templateId : null);
  const fields = sameTemplate ? saved.content.fields : template?.id === templateId ? template.content.fields : [];

  if (e1 || e2) return html`<${ErrorBox} error=${e1 || e2} onRetry=${() => { r1(); r2(); }} />`;
  if (!outlets || !templates) return html`<${Loading} />`;

  const save = async (extra = {}) => {
    setErr(null);
    const body = { ...f, outlet_id: Number(f.outlet_id) || null, salary: f.salary ? Number(f.salary) : null, template_id: templateId,
      duration_months: f.contract_type === 'pkwt' && f.by === 'months' && f.duration_months ? Number(f.duration_months) : null, end_date: f.contract_type === 'pkwt' && f.by === 'date' ? f.end_date : null, ...extra };
    try {
      const c = await api(saved ? 'contracts/' + saved.id : 'contracts', { method: saved ? 'PUT' : 'POST', body });
      draft.clear();
      setSaved(c);
      setStamp((s) => s + 1);
      return c;
    } catch (e) {
      const x = errorFields(e);
      setErrs(x || {});
      if (extra.content) throw e;
      setErr(e);
      const first = Object.keys(x || {})[0];
      if (first === 'outlet_id') go(1); else setTimeout(() => document.querySelector('.field .error')?.closest('.field')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 50);
      return null;
    }
  };
  const toCheck = async () => {
    const need = {};
    if (!f.candidate_name.trim()) need.candidate_name = 'Nama calon karyawan wajib diisi.';
    if (!f.position.trim()) need.position = 'Jabatan wajib diisi.';
    if (!f.salary) need.salary = 'Gaji per bulan wajib diisi.';
    if (!f.start_date) need.start_date = 'Tanggal mulai bekerja wajib diisi.';
    if (!f.contract_type) need.contract_type = 'Pilih jenis kontrak.';
    if (f.contract_type === 'pkwt' && !(f.by === 'months' ? f.duration_months : f.end_date)) need[f.by === 'months' ? 'duration_months' : 'end_date'] = 'Isi lama kontraknya.';
    fields.forEach((x) => { if (x.required && !(f.values[x.key] || '').trim()) need['values.' + x.key] = x.label + ' wajib diisi.'; });
    setErrs(need);
    if (Object.keys(need).length) { setTimeout(() => document.querySelector('.field .error')?.closest('.field')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 50); return; }
    const wasNew = !saved;
    const c = await save();
    if (!c) return;
    if (wasNew) history.replaceState(null, '', `#/kontrak/${c.id}/ubah`);
    go(3);
  };

  return html`<div ref=${top}><${PageHead} title=${contract ? 'Edit draft kontrak' : 'Buat kontrak'} back=${saved ? '#/kontrak/' + saved.id : '#/kontrak'} />
    <ol class="steps three">${STEPS.map((l, i) => html`<li class=${i + 1 < step ? 'done' : i + 1 === step ? 'now' : ''} aria-current=${i + 1 === step ? 'step' : undefined}><span>${i + 1 < step ? html`<${Icon} name="check" size="14" class="" />` : i + 1}</span>${l}</li>`)}</ol></div>
    <${DraftNote} draft=${draft} onReset=${() => go(contract ? 2 : 1)} />
    <${ErrorBox} error=${err} />

    ${step === 1 ? html`<div class="stack-lg"><h2>Karyawan ini bekerja di cabang mana?</h2>
      ${usable.length === 0 ? html`<${Empty} icon="store" title="Belum ada cabang aktif"><a href="#/cabang">Buka data cabang</a><//>` : html`<div class="outlet-cards" role="radiogroup" aria-label="Cabang">${usable.map((o) => html`
        <button type="button" role="radio" aria-checked=${outlet?.id === o.id} class=${'card pick' + (outlet?.id === o.id ? ' on' : '')} onClick=${() => set({ outlet_id: o.id })}>
          <div class="between"><b>${o.name}</b>${outlet?.id === o.id ? html`<${Icon} name="checkCircle" />` : null}</div>
          <span>${o.profile.address ? `${o.profile.address}, ${o.region}` : 'Alamat belum diisi'}</span>
          ${o.profile.shift_start ? html`<span>Jam kerja ${o.profile.shift_start.replace(':', '.')} sampai ${o.profile.shift_end.replace(':', '.')} · ${o.work.work_days || "hari kerja belum diatur"}</span>` : null}
          ${o.missing.length ? html`<span class="warn">${o.missing.length} data cabang belum diisi</span>` : null}</button>`)}</div>`}
      ${outlet?.missing.length ? html`<${Alert} kind="warning">Lengkapi dulu data ${outlet.name}: ${outlet.missing.map((m) => m.label.replace(' cabang', '').toLowerCase()).join(', ')}. <a href=${'#/cabang/' + outlet.id}>Isi sekarang</a>. Anda juga bisa melanjutkan draft dan mengisinya nanti.<//>` : null}
      <div class="sticky-foot"><${Button} kind="primary" block disabled=${!outlet} onClick=${() => { go(2); }}>Lanjut<//></div></div>` : null}

    ${step === 2 ? html`<div class="stack-lg">
      <section class="card card-pad stack"><h2>Calon karyawan</h2>
        <${Field} label="Nama calon karyawan" error=${errs.candidate_name} hint="Dipakai di alamat link. Nama resmi diisi sendiri oleh calon karyawan."><${Input} value=${f.candidate_name} onInput=${(v) => set({ candidate_name: v })} invalid=${!!errs.candidate_name} maxlength="120" autocomplete="off" /><//>
        <${Field} label="Nomor WhatsApp (opsional)" error=${errs.candidate_phone} hint="Untuk tombol Kirim WhatsApp."><${Input} type="tel" value=${f.candidate_phone} onInput=${(v) => set({ candidate_phone: v })} invalid=${!!errs.candidate_phone} maxlength="24" autocomplete="off" placeholder="0812 3456 7890" /><//></section>
      <section class="card card-pad stack"><h2>Pekerjaan</h2>
        <${Field} label="Jabatan" error=${errs.position}><${Input} value=${f.position} onInput=${(v) => set({ position: v })} invalid=${!!errs.position} maxlength="120" placeholder="Contoh: Barista" autocomplete="off" /><//>
        <${Field} label="Gaji per bulan" error=${errs.salary} hint=${f.salary ? 'Akan tertulis ' + rupiah(f.salary) : null}><${MoneyInput} value=${f.salary} onInput=${(v) => set({ salary: v.slice(0, 10) })} invalid=${!!errs.salary} /><//>
        <${Field} label="Tanggal mulai bekerja" error=${errs.start_date}><${Input} type="date" value=${f.start_date} onInput=${(v) => set({ start_date: v })} invalid=${!!errs.start_date} min="2020-01-01" max="2100-12-31" /><//></section>
      <section class="card card-pad stack"><h2>Jenis kontrak</h2>
        <div class="outlet-cards two" role="radiogroup" aria-label="Jenis kontrak">${[['pkwt', 'PKWT', 'Kontrak dengan tanggal selesai'], ['pkwtt', 'PKWTT', 'Karyawan tetap, tanpa tanggal selesai']].map(([k, t, d]) => html`<button type="button" role="radio" aria-checked=${f.contract_type === k} class=${'card pick' + (f.contract_type === k ? ' on' : '')} onClick=${() => set({ contract_type: k, template_id: '' })}><b>${t}</b><span>${d}</span></button>`)}</div>
        ${errs.contract_type ? html`<div class="field"><div class="error">${errs.contract_type}</div></div>` : null}
        ${f.contract_type === 'pkwt' ? html`<${Segmented} label="Cara mengisi lama kontrak" value=${f.by} onChange=${(v) => set({ by: v })} options=${[{ value: 'months', label: 'Lama (bulan)' }, { value: 'date', label: 'Tanggal selesai' }]} />
          ${f.by === 'months' ? html`<${Field} label="Lama kontrak (bulan)" error=${errs.duration_months}><${Input} inputmode="numeric" value=${f.duration_months} onInput=${(v) => set({ duration_months: v.replace(/\D/g, '').slice(0, 3) })} invalid=${!!errs.duration_months} placeholder="Contoh: 6" /><//>`
            : html`<${Field} label="Tanggal selesai" error=${errs.end_date}><${Input} type="date" value=${f.end_date} min=${f.start_date} onInput=${(v) => set({ end_date: v })} invalid=${!!errs.end_date} /><//>`}` : null}
        ${f.contract_type && !choices.length ? html`<${Alert} kind="warning">Belum ada template aktif untuk jenis ini. <a href="#/template">Buka template</a><//>` : null}
        ${choices.length > 1 ? html`<${Field} label="Template" error=${errs.template_id} hint=${saved && !sameTemplate ? 'Mengganti template mengganti seluruh isi kontrak ini.' : null}><${Select} value=${templateId} onChange=${(v) => set({ template_id: v })} options=${choices.map((t) => ({ value: t.id, label: t.name }))} /><//>` : null}</section>
      ${fields.length ? html`<section class="card card-pad stack"><h2>Isian kontrak</h2>${fields.map((x) => html`<${Field} label=${x.label + (x.required ? '' : ' (opsional)')} hint=${x.hint} error=${errs['values.' + x.key]}><${Input} value=${f.values[x.key] || ''} onInput=${(v) => { set({ values: { ...f.values, [x.key]: v } }); setErrs((y) => ({ ...y, ['values.' + x.key]: undefined })); }} invalid=${!!errs['values.' + x.key]} maxlength="1000" /><//>`)}</section>` : null}
      <section class="card card-pad"><${Field} label="Ketentuan tambahan (opsional)" error=${errs.extra_terms} hint="Ditulis sebagai pasal sendiri. Satu ketentuan per baris."><${Textarea} value=${f.extra_terms} onInput=${(v) => set({ extra_terms: v })} rows="4" maxlength="4000" /><//></section>
      <div class="sticky-foot two"><${Button} icon="chevL" onClick=${() => { go(1); }}>Cabang<//><${Button} kind="primary" onClick=${toCheck} disabled=${!templateId}>Simpan dan periksa<//></div></div>` : null}

    ${step === 3 && saved ? html`<div class="stack-lg">
      ${saved.missing.length ? html`<${Alert} kind="warning"><b>Kontrak belum bisa diterbitkan.</b> Masih kosong:<ul class="gap-list">${saved.missing.map((m) => html`<li>${m.label}${WHERE[m.where] ? html` · <a href=${m.where === 'outlet' ? '#/cabang/' + saved.outlet_id : WHERE[m.where][1]}>${WHERE[m.where][0]}</a>` : null}</li>`)}</ul>
        <button class="link" onClick=${async () => { try { setSaved(await api('contracts/' + saved.id)); setStamp(stamp + 1); } catch (e) { toastError(e); } }}>Periksa lagi</button><//>`
        : html`<${Alert} kind="success">Semua data sudah lengkap. Baca isinya sebelum diterbitkan.<//>`}
      <div class="btn-row"><${Button} icon="edit" onClick=${() => { setSheet('text'); }}>Edit isi kontrak<//><${Button} icon="download" onClick=${() => download(`contracts/${saved.id}/pdf`, null, 'kontrak-draf.pdf')}>PDF draf<//></div>
      <section class="card"><${Preview} id=${saved.id} stamp=${stamp} /></section>
      <div class="sticky-foot two"><${Button} icon="chevL" onClick=${() => { go(2); }}>Ubah data<//>
        ${can('contracts.issue') ? html`<${Button} kind="primary" icon="link" disabled=${saved.missing.length > 0} onClick=${() => { setSheet('issue'); }}>Generate Link Kontrak<//>`
          : html`<${LinkButton} kind="primary" href=${'#/kontrak/' + saved.id}>Selesai<//>`}</div>
      ${can('contracts.issue') ? null : html`<p class="subtle" style="text-align:center">Draft tersimpan. Owner yang menerbitkannya dengan tanda tangan perusahaan.</p>`}</div>` : null}

    ${sheet === 'issue' ? html`<${IssueSheet} c=${saved} onClose=${() => setSheet(null)} onDone=${(r) => navigate('/kontrak/' + r.id)} />` : null}
    ${sheet === 'text' ? html`<${TextSheet} content=${saved.content} onClose=${() => setSheet(null)} onSave=${async (content) => { await save({ content }); toast('Isi kontrak tersimpan. Template tidak berubah.', 'success'); setSheet(null); }} />` : null}`;
}

/** Edits the text of this one contract. */
function TextSheet({ content, onClose, onSave }) {
  const [v, setV] = useState(content);
  const [err, setErr] = useState(null);
  return html`<${Sheet} title="Edit isi kontrak ini" wide onClose=${onClose} footer=${html`<${Button} onClick=${() => onClose()}>Batal<//><${Button} kind="primary" onClick=${async () => { setErr(null); try { await onSave(v); } catch (e) { setErr(e); setTimeout(() => document.querySelector('.sheet .error')?.scrollIntoView({ block: 'center' }), 50); } }}>Simpan<//>`}>
    <div class="stack"><${Alert} kind="info">Perubahan di sini hanya untuk kontrak ini. Template tetap sama.<//><${ErrorBox} error=${err} /><${SectionsEditor} content=${v} onChange=${setV} errors=${errorFields(err) || {}} /></div><//>`;
}
