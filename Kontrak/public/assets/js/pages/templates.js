// Contract templates: list, editor with versions, and the section editor that single contracts use too.
import { html, api, useApi, useState, useEffect, useRef, session, can, errorFields, navigate, toast, toastError, dateTime } from '../lib.js';
import { Icon, Button, LinkButton, Field, Input, Textarea, Select, Switch, Loading, ErrorBox, Alert, PageHead, Badge, MoveButtons, PickerSheet, Sheet, ConfirmSheet } from '../ui.js';
import { Fold } from '../kit.js';
import { TYPE_SHORT } from '../parts.js';
import { openPreview } from './preview.js';

export function Templates() {
  const { data, error, reload } = useApi('templates');
  const edit = can('settings.manage');
  if (error) return html`<${ErrorBox} error=${error} onRetry=${reload} />`;
  return html`<${PageHead} title="Template kontrak" subtitle="Isi kontrak yang dipakai berulang" actions=${edit ? html`<${LinkButton} kind="primary" icon="plus" href="#/template/baru">Template baru<//>` : null} />
    <div class="stack-lg"><${Alert} kind="info">Baca dan sesuaikan isinya sebelum dipakai. Mengubah template tidak mengubah kontrak yang sudah dibuat.<//>
    ${data ? html`<ul class="list card">${data.map((t) => html`<li><a class="list-item" href=${'#/template/' + t.id}><${Icon} name="file" /><div class="grow"><div class="title">${t.name}</div><div class="meta">${TYPE_SHORT[t.contract_type]} · ${t.sections} pasal · versi ${t.version}</div><div class="meta">Diubah ${t.updated_by}, ${dateTime(t.updated_at)}</div></div>
      ${t.is_active ? html`<${Badge} kind="success">Aktif<//>` : html`<${Badge}>Nonaktif<//>`}<${Icon} name="chevR" class="chev" /></a></li>`)}</ul>` : html`<${Loading} />`}</div>`;
}

const EMPTY = { title: 'Perjanjian Kerja', intro: '', closing: '', sections: [{ heading: '', body: '', optional: false }], fields: [] };

export function TemplateEditor({ params, query }) {
  const id = params.id;
  const [t, setT] = useState(id ? null : { name: '', contract_type: 'pkwt', version: null, is_active: true, content: EMPTY, versions: [] });
  const [err, setErr] = useState(null);
  const [failed, setFailed] = useState(null);
  const [dirty, setDirty] = useState(false);
  const [sheet, setSheet] = useState(null);
  const load = () => api('templates/' + (id || query.dari)).then((x) => setT(id ? x : { ...x, id: undefined, name: x.name + ' (salinan)', version: null, versions: [] })).catch(setFailed);
  useEffect(() => { if (id || query.dari) load(); }, [id]);
  useEffect(() => {
    const f = (e) => { if (dirty) e.preventDefault(); };
    window.addEventListener('beforeunload', f);
    return () => window.removeEventListener('beforeunload', f);
  }, [dirty]);
  if (failed) return html`<${PageHead} title="Template" back="#/template" /><${ErrorBox} error=${failed} />`;
  if (!t) return html`<${Loading} />`;
  const edit = can('settings.manage');
  const errs = errorFields(err) || {};
  const set = (patch) => { setT({ ...t, ...patch }); setDirty(true); };
  const save = async () => {
    setErr(null);
    try {
      const r = await api(id ? 'templates/' + id : 'templates', { method: id ? 'PUT' : 'POST', body: { name: t.name, contract_type: t.contract_type, version: t.version, content: t.content } });
      setDirty(false);
      toast(`Template tersimpan sebagai versi ${r.version}.`, 'success');
      if (id) setT(r); else navigate('/template/' + r.id);
    } catch (e) { setErr(e); setTimeout(() => document.querySelector('.field .error')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 50); }
  };
  return html`<${PageHead} title=${id ? t.name : 'Template baru'} subtitle=${t.version ? 'Versi ' + t.version : null} back="#/template"
      actions=${html`<${Button} size="sm" icon="eye" onClick=${() => openPreview({ content: t.content, templateId: id, type: t.contract_type })}>Lihat Preview<//>`} />
    <div class="stack-lg">
      ${edit ? null : html`<${Alert} kind="info">Hanya Owner yang dapat mengubah template.<//>`}
      <fieldset disabled=${!edit} class="plain stack-lg">
        <section class="card card-pad stack"><${Field} label="Nama template" error=${errs.name}><${Input} value=${t.name} onInput=${(v) => set({ name: v })} invalid=${!!errs.name} maxlength="120" /><//>
          <${Field} label="Jenis kontrak"><${Select} value=${t.contract_type} onChange=${(v) => set({ contract_type: v })} options=${Object.entries(session.me.types).map(([value, label]) => ({ value, label }))} /><//></section>
        <${SectionsEditor} content=${t.content} onChange=${(content) => set({ content })} errors=${errs} withFields />
      </fieldset>
      ${t.versions.length > 1 ? html`<${Fold} title="Versi sebelumnya" hint=${t.versions.length + ' versi tersimpan'}><ul class="list">${t.versions.map((v) => html`<li><button type="button" class="list-item" onClick=${async () => { try { setSheet({ kind: 'version', v: await api(`templates/${id}/versions/${v.version}`) }); } catch (e) { toastError(e); } }}><div class="grow"><div class="title">Versi ${v.version}</div><div class="meta">${v.by}, ${dateTime(v.at)}</div></div><${Icon} name="chevR" class="chev" /></button></li>`)}</ul><//>` : null}
      ${id && edit ? html`<div class="btn-row"><${LinkButton} icon="layers" href=${'#/template/baru?dari=' + id}>Salin jadi template baru<//><${Button} icon=${t.is_active ? 'ban' : 'check'} onClick=${async () => { try { const r = await api(`templates/${id}/active`, { method: 'PUT', body: { active: !t.is_active } }); setT({ ...t, is_active: r.is_active }); toast(r.is_active ? 'Template aktif lagi.' : 'Template dinonaktifkan. Kontrak lama tidak berubah.', 'success'); } catch (e) { toastError(e); } }}>${t.is_active ? 'Nonaktifkan' : 'Aktifkan'}<//></div>` : null}
      <${ErrorBox} error=${err} />
      ${edit ? html`<div class="sticky-foot"><${Button} kind="primary" block disabled=${!!id && !dirty} onClick=${save}>Simpan template<//></div>` : null}
    </div>
    ${sheet?.kind === 'version' ? html`<${Sheet} title=${'Versi ' + sheet.v.version} wide onClose=${() => setSheet(null)} footer=${edit ? html`<${Button} onClick=${() => setSheet(null)}>Tutup<//><${Button} kind="primary" onClick=${() => { set({ content: sheet.v.content }); setSheet(null); toast('Isi versi ini sudah dimasukkan. Tekan Simpan template untuk memakainya.'); }}>Pakai isi ini<//>` : null}>
      <div class="doc">${sheet.v.content.sections.map((s, i) => html`<section class="doc-sec"><h4>Pasal ${i + 1}<br />${s.heading}</h4><p style="white-space:pre-line">${s.body}</p></section>`)}</div><//>` : null}`;
}

// ------------------------------------------------------------------ sections

const GROUP = { company: 'Perusahaan', outlet: 'Cabang', job: 'Pekerjaan', candidate: 'Calon karyawan', field: 'Diisi admin' };

/** A text field with a button that puts {{data}} where the cursor is. */
function TextWithData({ label, value, onInput, error, hint, rows = 5, fields, single }) {
  const box = useRef(null);
  const [pick, setPick] = useState(false);
  const items = [...fields.filter((f) => f.key).map((f) => ({ key: f.key, label: f.label, group: 'field' })), ...session.me.variables].map((v) => ({ ...v, meta: GROUP[v.group], search: GROUP[v.group] }));
  const insert = (key) => {
    const el = box.current.querySelector('textarea, input');
    const [a, b] = [el.selectionStart ?? value.length, el.selectionEnd ?? value.length];
    onInput(value.slice(0, a) + `{{${key}}}` + value.slice(b));
    setPick(false);
  };
  return html`<div ref=${box} class="with-data"><${Field} label=${label} error=${error} hint=${hint}>${single ? html`<${Input} value=${value} onInput=${onInput} invalid=${!!error} maxlength="160" />` : html`<${Textarea} value=${value} onInput=${onInput} invalid=${!!error} rows=${rows} />`}<//>
    <button type="button" class="link-btn" onClick=${() => setPick(true)}><${Icon} name="plus" size="16" class="" />Sisipkan data</button>
    ${pick ? html`<${PickerSheet} title="Sisipkan data otomatis" items=${items} onPick=${(i) => insert(i.key)} onClose=${() => setPick(false)} placeholder="Cari, misalnya gaji" />` : null}</div>`;
}

const preview = (body) => body.replace(/\{\{\s*([^{}]*?)\s*\}\}/g, (_, k) => `[${session.me.variables.find((v) => v.key === k)?.label || k}]`).replace(/\n/g, ' ');

export function SectionsEditor({ content, onChange, errors = {}, withFields = false }) {
  const [open, setOpen] = useState(content.sections.length === 1 ? 0 : null);
  const [remove, setRemove] = useState(null);
  const set = (patch) => onChange({ ...content, ...patch });
  const setSection = (i, patch) => set({ sections: content.sections.map((s, n) => (n === i ? { ...s, ...patch } : s)) });
  const move = (i, d) => { const s = [...content.sections]; [s[i], s[i + d]] = [s[i + d], s[i]]; set({ sections: s }); if (open === i) setOpen(i + d); else if (open === i + d) setOpen(i); };
  const setField = (i, patch) => set({ fields: content.fields.map((f, n) => (n === i ? { ...f, ...patch } : f)) });
  const bad = (i) => errors[`sections.${i}.heading`] || errors[`sections.${i}.body`];
  return html`<div class="stack-lg">
    <section class="card card-pad stack"><${TextWithData} label="Judul kontrak" single value=${content.title} onInput=${(v) => set({ title: v })} error=${errors.title} fields=${content.fields} />
      <${TextWithData} label="Pembuka" rows=${3} value=${content.intro} onInput=${(v) => set({ intro: v })} error=${errors.intro} fields=${content.fields} /></section>
    ${withFields ? html`<section class="card"><div class="card-head"><h2>Bagian yang diisi admin</h2></div><div class="card-body stack">
      <p class="subtle">Pertanyaan ini muncul saat membuat kontrak. Jawabannya masuk ke pasal lewat tombol Sisipkan data.</p>
      ${content.fields.map((f, i) => html`<div class="line-card stack-sm"><${Field} label="Nama isian" error=${errors['fields.' + i]}><${Input} value=${f.label} onInput=${(v) => setField(i, { label: v })} maxlength="80" placeholder="Contoh: Gaji dibayar setiap tanggal" /><//>
        <${Field} label="Contoh atau petunjuk (opsional)"><${Input} value=${f.hint || ''} onInput=${(v) => setField(i, { hint: v })} maxlength="160" /><//>
        <${Switch} label="Wajib diisi" checked=${f.required !== false} onChange=${(v) => setField(i, { required: v })} />
        <div><${Button} size="sm" icon="trash" onClick=${() => set({ fields: content.fields.filter((_, n) => n !== i) })}>Hapus isian<//></div></div>`)}
      <div><${Button} icon="plus" onClick=${() => set({ fields: [...content.fields, { label: '', hint: '', required: true, key: newKey(content.fields) }] })}>Tambah isian<//></div></div></section>` : null}
    <section class="card"><div class="card-head"><h2>Pasal</h2><span class="subtle">${content.sections.length} pasal</span></div>
      ${errors.sections ? html`<div class="card-body"><div class="field"><div class="error">${errors.sections}</div></div></div>` : null}
      <ol class="sections">${content.sections.map((s, i) => html`<li class=${bad(i) ? 'bad' : ''}>
        <div class="sec-head"><button type="button" class="grow" aria-expanded=${open === i} onClick=${() => setOpen(open === i ? null : i)}><b>${i + 1}. ${s.heading || 'Pasal baru'}</b>${open === i ? null : html`<span class="subtle">${s.optional ? 'Opsional. ' : ''}${preview(s.body).slice(0, 90)}</span>`}${bad(i) && open !== i ? html`<span class="err">Perlu diperbaiki</span>` : null}</button>
          <${MoveButtons} name=${s.heading || 'pasal ' + (i + 1)} first=${i === 0} last=${i === content.sections.length - 1} onMove=${(d) => move(i, d)} /></div>
        ${open === i ? html`<div class="stack sec-body"><${Field} label="Judul pasal" error=${errors[`sections.${i}.heading`]}><${Input} value=${s.heading} onInput=${(v) => setSection(i, { heading: v })} maxlength="160" /><//>
          <${TextWithData} label="Isi pasal" rows=${8} value=${s.body} onInput=${(v) => setSection(i, { body: v })} error=${errors[`sections.${i}.body`]} hint="Awali baris dengan 1. atau - untuk membuat daftar." fields=${content.fields} />
          <${Switch} label="Lewati bila datanya kosong" hint="Pasal ini tidak ikut dicetak kalau data di dalamnya belum diisi." checked=${s.optional} onChange=${(v) => setSection(i, { optional: v })} />
          <div><${Button} size="sm" icon="trash" onClick=${() => { setRemove(i); }}>Hapus pasal<//></div></div>` : null}</li>`)}</ol>
      <div class="card-foot"><${Button} icon="plus" onClick=${() => { set({ sections: [...content.sections, { heading: '', body: '', optional: false }] }); setOpen(content.sections.length); }}>Tambah pasal<//></div></section>
    <section class="card card-pad"><${TextWithData} label="Penutup" rows=${3} value=${content.closing} onInput=${(v) => set({ closing: v })} error=${errors.closing} fields=${content.fields} /></section>
    ${remove !== null ? html`<${ConfirmSheet} title="Hapus pasal ini?" kind="danger" message=${`Pasal "${content.sections[remove].heading || 'Pasal baru'}" dihapus dari isi ini.`} confirmLabel="Hapus" onClose=${() => setRemove(null)} onConfirm=${async () => { set({ sections: content.sections.filter((_, n) => n !== remove) }); setOpen(null); }} />` : null}
  </div>`;
}

/** A stable name for a new field, so it can be put into a section before the template is saved. */
function newKey(fields) {
  let n = fields.length + 1;
  while (fields.some((f) => f.key === 'isian_' + n)) n += 1;
  return 'isian_' + n;
}
