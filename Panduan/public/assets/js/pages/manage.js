// For Owner/Admin: write, change, hide guides, and see who understood them.
import { html, useState, useRef, api, navigate, useApi, toast, toastError, dateTime, relative, uid } from '../lib.js';
import { Icon, Button, LinkButton, Badge, Empty, ErrorBox, Loading, PageHead, SearchBox, Sheet, ConfirmSheet, MoreMenu, Field, Input, Textarea, Select, Segmented, Switch, Alert, Pager } from '../ui.js';
import { useDraft, DraftNote, CameraButton, shrinkPhoto } from '../kit.js';
import { StepPhoto } from './library.js';

function Readers({ guide, onClose }) {
  const { data, error, reload } = useApi('guides/' + guide.id + '/readers');
  return html`<${Sheet} title="Siapa yang sudah paham" onClose=${onClose}>
    ${!data ? (error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="3" />`) : html`<div class="stack">
      <p class="muted">${guide.title}</p>
      ${data.not_yet.length ? html`<div><div class="section-title">Belum (${data.not_yet.length})</div><ul class="list card">${data.not_yet.map((n) => html`<li class="list-item static"><span class="grow">${n}</span></li>`)}</ul></div>` : null}
      <div><div class="section-title">Sudah paham (${data.read.length})</div>
        ${data.read.length ? html`<ul class="list card">${data.read.map((r) => html`<li class="list-item static"><${Icon} name="checkCircle" class="icon done" /><span class="grow">${r.name}</span><span class="subtle">${relative(r.read_at)}</span></li>`)}</ul>` : html`<p class="subtle">Belum ada.</p>`}</div>
    </div>`}
  <//>`;
}

export function Manage() {
  const { data, error, reload } = useApi('guides');
  const [q, setQ] = useState('');
  const [topic, setTopic] = useState('');
  const [who, setWho] = useState(null);
  const [del, setDel] = useState(null);
  const [back, setBack] = useState(null);
  if (!data) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="6" />`;
  const label = Object.fromEntries(data.topics.map((t) => [t.key, t.label]));
  const list = data.guides.filter((g) => (!topic || g.topic === topic) && (!q || g.title.toLowerCase().includes(q.toLowerCase())));
  const status = async (g, s) => {
    try { await api(`guides/${g.id}/status`, { method: 'PUT', body: { status: s } }); await reload(); toast(s === 'hidden' ? 'Panduan disembunyikan dari karyawan.' : 'Panduan ditampilkan lagi.', 'success'); } catch (e) { toastError(e); }
  };
  return html`<div class="stack">
    <${PageHead} title="Kelola Panduan" subtitle="Tulis cara kerja toko Anda sendiri" actions=${html`<${LinkButton} kind="primary" size="sm" icon="plus" href="#/tulis">Panduan<//>`} />
    <div class="filters"><${SearchBox} value=${q} onInput=${setQ} placeholder="Cari judul…" />
      <${Select} aria-label="Topik" value=${topic} onChange=${setTopic} options=${[{ value: '', label: 'Semua topik' }, ...data.topics.map((t) => ({ value: t.key, label: t.label }))]} /></div>
    ${list.length ? html`<ul class="list card">${list.map((g) => html`<li class="list-item static" key=${g.id}>
      <a class="grow plain" href=${'#/baca/' + g.id}><span class="title" style="display:block">${g.title}</span>
        <span class="meta">${label[g.topic]} · ${g.step_count} langkah${g.audience === 'all' ? ` · ${g.readers} orang paham` : ''}</span>
        <span class="row-wrap" style="gap:4px">${g.status === 'hidden' ? html`<${Badge} kind="warning">Disembunyikan<//>` : null}${g.audience === 'admin' ? html`<${Badge} plain>Khusus Admin<//>` : null}${g.edited ? html`<${Badge} kind="info">Sudah diubah<//>` : null}</span></a>
      <${MoreMenu} iconOnly down label=${'Pilihan ' + g.title} items=${[
        { label: 'Ubah', icon: 'edit', onClick: () => navigate('/tulis/' + g.id) },
        g.audience === 'all' ? { label: 'Siapa yang sudah paham', icon: 'users', onClick: () => setWho(g) } : null,
        g.status === 'hidden' ? { label: 'Tampilkan', icon: 'eye', onClick: () => status(g, 'published') } : { label: 'Sembunyikan', icon: 'ban', onClick: () => status(g, 'hidden') },
        g.edited ? { label: 'Kembalikan ke bawaan', icon: 'undo', onClick: () => setBack(g) } : null,
        g.builtin ? null : { label: 'Hapus', icon: 'trash', danger: true, onClick: () => setDel(g) },
      ].filter(Boolean)} />
    </li>`)}</ul>` : html`<${Empty} icon="book" title="Tidak ada panduan" />`}
    ${who ? html`<${Readers} guide=${who} onClose=${() => setWho(null)} />` : null}
    ${del ? html`<${ConfirmSheet} title="Hapus panduan?" message=${`"${del.title}" dihapus dan tidak bisa dikembalikan.`} kind="danger" confirmLabel="Hapus" onClose=${() => setDel(null)}
      onConfirm=${async () => { await api('guides/' + del.id, { method: 'DELETE' }); await reload(); toast('Panduan dihapus.', 'success'); }} />` : null}
    ${back ? html`<${ConfirmSheet} title="Kembalikan ke bawaan?" message="Semua perubahan Anda pada panduan ini hilang." confirmLabel="Kembalikan" onClose=${() => setBack(null)}
      onConfirm=${async () => { await api(`guides/${back.id}/restore`, { method: 'POST' }); await reload(); toast('Panduan kembali seperti semula.', 'success'); }} />` : null}
  </div>`;
}

const blank = () => ({ k: uid(), text: '', tip: '', photo: null, src: null });

function StepPicture({ step, n, onChange }) {
  const input = useRef(null);
  const [busy, setBusy] = useState(false);
  const send = async (file) => {
    setBusy(true);
    try {
      const form = new FormData();
      form.append('file', await shrinkPhoto(file), 'gambar.jpg');
      const r = await api('photos', { method: 'POST', form });
      onChange({ photo: r.ref, src: { api: r.url } });
    } catch (e) { toastError(e); throw e; } finally { setBusy(false); }
  };
  return html`<div class="step-pic">
    ${step.src ? html`<${StepPhoto} src=${step.src} alt=${'Gambar langkah ' + n} class="mini" />` : null}
    <div class="row-wrap">
      <${Button} size="sm" icon="image" loading=${busy} onClick=${() => { input.current?.click(); }}>${step.src ? 'Ganti gambar' : 'Pilih gambar'}<//>
      <${CameraButton} size="sm" label="Kamera" title="Foto langkah ini" disabled=${busy} upload=${send} />
      ${step.src ? html`<${Button} size="sm" kind="ghost" disabled=${busy} onClick=${() => { onChange({ photo: null, src: null }); }}>Hapus gambar<//>` : null}
    </div>
    <input ref=${input} type="file" accept="image/*" hidden onChange=${(e) => { const f = e.currentTarget.files?.[0]; e.currentTarget.value = ''; if (f) send(f).catch(() => {}); }} />
  </div>`;
}

export function Editor({ params }) {
  const id = params.id;
  const topics = useApi('guides');
  const old = useApi(id ? 'guides/' + id : null);
  if (!topics.data || (id && !old.data)) {
    const err = topics.error || old.error;
    return err ? html`<${ErrorBox} error=${err} onRetry=${() => { topics.reload(); old.reload(); }} />` : html`<${Loading} rows="5" />`;
  }
  return html`<${Form} id=${id} old=${old.data} topics=${topics.data.topics} />`;
}

function Form({ id, old, topics }) {
  const [f, setF, draft] = useDraft('panduan-' + (id || 'baru'), () => (old ? {
    title: old.title, summary: old.summary || '', topic: old.topic, audience: old.audience, steps: old.steps.map((s) => ({ k: uid(), text: s.text, tip: s.tip || '', photo: s.photo, src: s.src })),
  } : { title: '', summary: '', topic: 'lain', audience: 'all', steps: [blank()] }));
  const [again, setAgain] = useState(false);
  const [err, setErr] = useState(null);
  const fields = err?.fields || {};
  const set = (x) => setF((y) => ({ ...y, ...x }));
  const step = (k, x) => setF((y) => ({ ...y, steps: y.steps.map((s) => (s.k === k ? { ...s, ...x } : s)) }));
  const move = (n, d) => setF((y) => { const s = [...y.steps]; const [one] = s.splice(n, 1); s.splice(n + d, 0, one); return { ...y, steps: s }; });
  const save = async () => {
    setErr(null);
    try {
      const body = { title: f.title, summary: f.summary, topic: f.topic, audience: f.audience, read_again: again, steps: f.steps.map(({ text, tip, photo }) => ({ text, tip, photo })) };
      const r = await api(id ? 'guides/' + id : 'guides', { method: id ? 'PUT' : 'POST', body });
      draft.clear();
      toast('Panduan disimpan.', 'success');
      navigate('/baca/' + r.id);
    } catch (e) {
      setErr(e);
      setTimeout(() => document.querySelector('.field-error, .step-edit.bad, .alert-danger')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 50);
    }
  };
  return html`<div class="stack">
    <${PageHead} back="#/kelola" title=${id ? 'Ubah Panduan' : 'Panduan Baru'} subtitle="Pakai kalimat pendek. Satu langkah, satu gambar." />
    <${DraftNote} draft=${draft} />
    <section class="card card-pad stack">
      <${Field} label="Judul" error=${fields.title}><${Input} value=${f.title} onInput=${(v) => set({ title: v })} maxlength="120" placeholder="Misalnya: Cara membersihkan mesin kopi" invalid=${!!fields.title} /><//>
      <${Field} label="Topik" error=${fields.topic}><${Select} value=${f.topic} onChange=${(v) => set({ topic: v })} options=${topics.map((t) => ({ value: t.key, label: t.label }))} /><//>
      <${Field} label="Untuk siapa"><${Segmented} value=${f.audience} onChange=${(v) => set({ audience: v })} options=${[{ value: 'all', label: 'Semua karyawan' }, { value: 'admin', label: 'Admin saja' }]} /><//>
    </section>
    ${f.steps.map((s, n) => html`<section class=${'card card-pad stack step-edit' + (fields['steps.' + n] ? ' bad' : '')} key=${s.k}>
      <div class="between"><b>Langkah ${n + 1}</b>
        <${MoreMenu} iconOnly down label=${'Pilihan langkah ' + (n + 1)} items=${[
          n > 0 ? { label: 'Naikkan', icon: 'up', onClick: () => move(n, -1) } : null,
          n < f.steps.length - 1 ? { label: 'Turunkan', icon: 'down', onClick: () => move(n, 1) } : null,
          { label: 'Sisipkan langkah di bawah', icon: 'plus', onClick: () => setF((y) => ({ ...y, steps: [...y.steps.slice(0, n + 1), blank(), ...y.steps.slice(n + 1)] })) },
          f.steps.length > 1 ? { label: 'Hapus langkah', icon: 'trash', danger: true, onClick: () => setF((y) => ({ ...y, steps: y.steps.filter((x) => x.k !== s.k) })) } : null,
        ].filter(Boolean)} /></div>
      <${Field} label="Apa yang dilakukan" error=${fields['steps.' + n]}><${Textarea} value=${s.text} onInput=${(v) => step(s.k, { text: v })} maxlength="500" rows="2" placeholder="Misalnya: Tekan tombol merah." invalid=${!!fields['steps.' + n]} /><//>
      <${StepPicture} step=${s} n=${n + 1} onChange=${(x) => step(s.k, x)} />
      <${Field} label="Catatan (boleh kosong)"><${Input} value=${s.tip} onInput=${(v) => step(s.k, { tip: v })} maxlength="300" placeholder="Misalnya: Jangan sentuh bagian yang panas." /><//>
    </section>`)}
    ${fields.steps ? html`<${Alert} kind="danger">${fields.steps}<//>` : null}
    <${Button} block icon="plus" disabled=${f.steps.length >= 30} onClick=${() => { setF((y) => ({ ...y, steps: [...y.steps, blank()] })); }}>Tambah langkah<//>
    ${id && f.audience === 'all' ? html`<section class="card card-pad"><${Switch} label="Minta semua karyawan baca lagi" hint="Tanda “sudah paham” dikosongkan." checked=${again} onChange=${setAgain} /></section>` : null}
    ${err && !Object.keys(fields).length ? html`<${ErrorBox} error=${err} />` : null}
    <div class="sticky-foot"><${Button} kind="primary" block onClick=${save}>Simpan panduan<//></div>
  </div>`;
}

export function ActivityPage() {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useApi('activity', { page }, [page]);
  return html`<div>
    <${PageHead} title="Riwayat" subtitle="Siapa menulis atau mengubah panduan" />
    ${!data ? (error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="5" />`) : data.items.length === 0 ? html`<${Empty} icon="clipboard" title="Belum ada aktivitas" />` : html`
      <ul class="list card">${data.items.map((a) => html`<li class="list-item static" key=${a.id}><div class="grow"><div class="title">${a.label}${a.target_label ? ': ' + a.target_label : ''}</div><div class="meta">${dateTime(a.created_at)} · ${a.actor_name}</div></div></li>`)}</ul>
      <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${setPage} />`}
  </div>`;
}
