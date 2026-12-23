// The candidate's page: fill in → check → read → sign → download. No account, one contract, one link.
import { html, render, api, download, useState, useEffect, useRef, ApiError, errorFields, dateTime, session } from '../lib.js';
import { Icon, Button, Field, Input, Textarea, Select, ErrorBox, Alert, Loading, Toasts, NetBanner, Sheet } from '../ui.js';
import { shrinkPhoto } from '../kit.js';
import { ProvinceField, RegionFields, DocView, phone } from '../parts.js';
import { SignaturePad } from './sign.js';

const slug = decodeURIComponent(location.pathname.split('/').filter(Boolean)[2] || '');
const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const STEPS = ['Data diri', 'Alamat', 'Identitas', 'Periksa', 'Baca kontrak', 'Tanda tangan'];
const FIELDS = [['full_name', 'nick_name', 'birth_province', 'birth_date'], ['address_province', 'address_regency', 'address_district', 'address_street', 'whatsapp'], ['id_type', 'nik', 'photo']];
const BLANK = { full_name: '', nick_name: '', birth_province: '', birth_date: '', address_province: '', address_regency: '', address_district: '', address_street: '', whatsapp: '', id_type: '', nik: '' };

// What was typed survives a reload in this tab (phones often drop the page while the camera is open).
// Never the NIK, and nothing stays on the device after the tab is closed.
const KEY = 'kontrak:' + slug;
const remember = (v) => { try { if (v) sessionStorage.setItem(KEY, JSON.stringify({ ...v, nik: '' })); else sessionStorage.removeItem(KEY); } catch { /* private mode */ } };
const remembered = () => { try { return JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch { return null; } };

// ------------------------------------------------------------------ opening the link

function Root() {
  const [s, setS] = useState(null);
  const [error, setError] = useState(null);
  const open = async (key) => {
    const r = await api('public/open', { method: 'POST', body: { slug, key } });
    history.replaceState(null, '', location.pathname); // the key must not stay in the address bar or the history
    show(r);
    setError(null);
  };
  const show = (r) => { session.config = { timezone: r.timezone }; document.title = 'Kontrak Kerja ' + r.company; setS(r); };
  useEffect(() => {
    const key = decodeURIComponent(location.hash.replace(/^#/, ''));
    (async () => {
      try {
        if (key) { await open(key); return; }
        const r = await api('public/state');
        if (r.slug !== slug) throw new ApiError(401, 'link_session', '');
        show(r);
      } catch (e) { setError(e); }
    })();
    // the same address opened again with a new key only changes the part after "#"
    const again = () => { if (location.hash.length > 1) location.reload(); };
    window.addEventListener('hashchange', again);
    return () => window.removeEventListener('hashchange', again);
  }, []);
  if (error) return html`<${Closed} error=${error} onKey=${open} /><${Toasts} />`;
  if (!s) return html`<div class="boot"><span class="spinner big"></span><p>Membuka kontrak…</p></div>`;
  return html`<${NetBanner} /><${Flow} s=${s} setS=${setS} fail=${(e) => { if (['link_session', 'link_revoked', 'link_expired', 'link_cancelled', 'link_invalid'].includes(e.code)) { setError(e); return true; } return false; }} /><${Toasts} />`;
}

const CLOSED = {
  link_session: ['lock', 'Masukkan kode akses', 'Buka lagi link lengkap yang dikirim kepada Anda, atau ketik kode aksesnya di bawah ini. Kodenya ada di akhir link, setelah tanda #.'],
  link_invalid: ['lock', 'Link tidak cocok', 'Buka lagi link asli yang dikirim kepada Anda, atau periksa kode aksesnya.'],
  link_revoked: ['ban', 'Link sudah tidak aktif', 'Minta link yang baru kepada pihak yang mengirimnya.'],
  link_expired: ['clock', 'Masa berlaku link sudah habis', 'Minta link yang baru kepada pihak yang mengirimnya.'],
  link_cancelled: ['ban', 'Kontrak ini dibatalkan', 'Hubungi pihak yang mengirim link ini bila Anda punya pertanyaan.'],
  network: ['alert', 'Tidak ada koneksi', 'Periksa internet Anda, lalu coba lagi.'],
};
function Closed({ error, onKey }) {
  const [icon, title, text] = CLOSED[error.code] || ['alert', 'Halaman belum bisa dibuka', error.message];
  const [key, setKey] = useState('');
  const [err, setErr] = useState(null);
  const ask = ['link_session', 'link_invalid'].includes(error.code) && slug;
  return html`<div class="state-page"><div class="state-card"><img class="closed-logo" src="assets/vandamik.png" alt="Van Damik" /><${Icon} name=${icon} size="34" class="closed-icon" /><h1>${title}</h1><p>${text}</p>
    ${ask ? html`<form class="stack" onSubmit=${(e) => e.preventDefault()}><${Field} label="Kode akses" error=${err?.message}><${Input} value=${key} onInput=${(v) => setKey(v.toUpperCase().slice(0, 16))} placeholder="XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" class="code" /><//>
      <${Button} type="submit" kind="primary" block disabled=${key.replace(/[^A-Z0-9]/g, '').length !== 12} onClick=${async () => { setErr(null); try { await onKey(key); } catch (e) { setErr(e); } }}>Buka kontrak<//></form>`
      : html`<${Button} block icon="refresh" onClick=${() => location.reload()}>Coba lagi<//>`}</div></div>`;
}

// ------------------------------------------------------------------ the steps

function Flow({ s, setS, fail }) {
  const [step, setStep] = useState(() => (s.step === 'data' ? 0 : 4));
  const [v, setV] = useState(() => ({ ...BLANK, ...pick(s.data), ...(s.step === 'data' ? remembered() : null) }));
  const [errs, setErrs] = useState({});
  const [error, setError] = useState(null);
  const [check, setCheck] = useState(null);
  const top = useRef(null);
  const set = (patch) => { const n = { ...v, ...patch }; setV(n); remember(n); setErrs((x) => Object.fromEntries(Object.entries(x).filter(([k]) => !(k in patch)))); };
  const go = (n) => { setStep(n); setError(null); window.scrollTo(0, 0); };
  const caught = (e) => { if (!fail(e)) setError(e); };
  // focus moves along, so a screen reader hears the new step
  useEffect(() => { top.current?.focus({ preventScroll: true }); }, [step]);

  if (s.step === 'done') return html`<${Frame} s=${s}><${Done} s=${s} fail=${fail} /><//>`;
  if (s.step === 'review') return html`<${Frame} s=${s}><section class="card card-pad stack center"><${Icon} name="hourglass" size="40" class="closed-icon" /><h1>Data Anda sedang diperiksa</h1><p>${s.company} memeriksa data Anda sebelum kontrak ditandatangani. Buka lagi link ini nanti.</p>
    <${Button} icon="refresh" onClick=${async () => { try { setS(await api('public/state')); } catch (e) { fail(e) || setError(e); } }}>Periksa lagi<//><button class="link" onClick=${() => reopen()}>Ada data yang salah? Ubah data</button><${ErrorBox} error=${error} /></section><//>`;

  /** Lets the server look at everything; only mistakes of the steps shown so far count. */
  const next = async () => {
    setError(null);
    let e = {};
    try { const r = await api('public/check', { method: 'POST', body: v }); if (step === 2 || step === 3) setCheck(r); } catch (x) { e = errorFields(x); if (!e) { caught(x); return false; } }
    if (!s.has_photo) e = { ...e, photo: v.id_type === 'student_card' ? 'Foto kartu pelajar belum diambil.' : 'Foto KTP belum diambil.' };
    const upTo = FIELDS.slice(0, step + 1).flat();
    const mine = Object.fromEntries(Object.entries(e).filter(([k]) => upTo.includes(k)));
    setErrs(mine);
    const bad = Object.keys(mine);
    if (bad.length) {
      const at = FIELDS.findIndex((f) => f.some((k) => bad.includes(k)));
      if (at !== step) go(at);
      setTimeout(() => document.querySelector('.field .error')?.closest('.field')?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 60);
      return false;
    }
    go(step + 1);
    return true;
  };
  const reopen = async () => { try { const r = await api('public/reopen', { method: 'POST' }); setV({ ...BLANK, ...pick(r.data) }); setS(r); setCheck(null); go(0); } catch (e) { caught(e); } };
  const submit = async () => {
    try { const r = await api('public/data', { method: 'PUT', body: { ...v, ...check.values, nik: v.nik } }); remember(null); setS(r); setV({ ...v, nik: '' }); go(4); } catch (e) {
      const f = errorFields(e);
      if (f && Object.keys(f).length) { setErrs(f); const at = FIELDS.findIndex((x) => x.some((k) => k in f)); if (at >= 0) go(at); }
      caught(e);
    }
  };
  /** Takes a suggestion over and lets the server look again. */
  const accept = async (g) => {
    const n = { ...v, ...check.values, nik: v.nik };
    n[g.field] = g.field === 'address_street' ? n.address_street.replace(g.from, g.to) : g.to;
    try { setCheck(await api('public/check', { method: 'POST', body: n })); setV(n); remember(n); } catch (e) { caught(e); }
  };

  const nav = (label = 'Lanjut') => html`<div class="foot">${step > 0 ? html`<${Button} size="lg" aria-label="Kembali" class="back-btn" icon="chevL" onClick=${() => { go(step - 1); }} />` : null}<${Button} size="lg" type="submit" kind="primary" class="grow" onClick=${next}>${label}<//></div>`;
  const text = (k, label, props = {}, hint) => html`<${Field} label=${label} hint=${hint} error=${errs[k]}><${Input} value=${v[k]} onInput=${(x) => set({ [k]: x })} invalid=${!!errs[k]} ...${props} /><//>`;

  return html`<${Frame} s=${s} step=${step} intro=${step === 0}>
    <h1 tabindex="-1" ref=${top}>${['Data diri Anda', 'Alamat dan nomor WhatsApp', 'Dokumen identitas', 'Periksa data Anda', 'Baca kontrak Anda', 'Tanda tangani kontrak'][step]}</h1>
    ${s.note && step < 4 ? html`<${Alert} kind="warning"><b>Ada yang perlu diperbaiki:</b> ${s.note}<//>` : null}

    ${step === 0 ? html`<form class="stack-lg" onSubmit=${(e) => { e.preventDefault(); }}><section class="card card-pad stack-lg">
      ${text('full_name', 'Nama lengkap', { maxlength: 120, autocomplete: 'name', autocapitalize: 'words' }, 'Sama seperti di KTP atau kartu pelajar.')}
      ${text('nick_name', 'Nama panggilan', { maxlength: 60, autocomplete: 'nickname', autocapitalize: 'words' })}
      <${ProvinceField} label="Provinsi tempat lahir" value=${v.birth_province} error=${errs.birth_province} onChange=${(x) => set({ birth_province: x })} />
      <${BirthDate} value=${v.birth_date} error=${errs.birth_date} onChange=${(x) => set({ birth_date: x })} /></section>${nav()}</form>` : null}

    ${step === 1 ? html`<form class="stack-lg" onSubmit=${(e) => { e.preventDefault(); }}><section class="card card-pad stack-lg">
      <${RegionFields} value=${{ province: v.address_province, regency: v.address_regency, district: v.address_district }} errors=${{ province: errs.address_province, regency: errs.address_regency, district: errs.address_district }}
        set=${(p) => set(Object.fromEntries(Object.entries(p).map(([k, x]) => ['address_' + k, x])))} />
      <${Field} label="Alamat" error=${errs.address_street} hint="Jalan, nomor, RT/RW, banjar atau desa."><${Textarea} rows="2" maxlength="300" value=${v.address_street} invalid=${!!errs.address_street} onInput=${(x) => set({ address_street: x })} autocomplete="street-address" /><//></section>
      <section class="card card-pad">${text('whatsapp', 'Nomor WhatsApp', { type: 'tel', inputmode: 'tel', maxlength: 24, autocomplete: 'tel', placeholder: '0812 3456 7890' })}</section>${nav()}</form>` : null}

    ${step === 2 ? html`<form class="stack-lg" onSubmit=${(e) => { e.preventDefault(); }}><section class="card card-pad stack-lg">
      <div class="field"><span class="label" id="idt">Anda memakai apa?</span><div class="choice" role="radiogroup" aria-labelledby="idt">
        ${[['ktp', 'KTP'], ['student_card', 'Kartu pelajar']].map(([k, l]) => html`<button type="button" role="radio" aria-checked=${v.id_type === k} class=${'card pick' + (v.id_type === k ? ' on' : '')} onClick=${() => set({ id_type: k })}><b>${l}</b><span>${k === 'ktp' ? 'Bila sudah punya' : 'Bila belum punya KTP'}</span></button>`)}</div>
        ${errs.id_type ? html`<div class="error" role="alert">Pilih salah satu.</div>` : null}</div>
      ${v.id_type === 'ktp' ? html`<${Field} label="NIK" error=${errs.nik} hint=${s.data?.nik_masked ? `Sudah tersimpan: ${s.data.nik_masked}. Kosongkan bila tidak berubah.` : `16 angka di KTP. Sudah diketik ${v.nik.length}.`}><${Input} inputmode="numeric" autocomplete="off" value=${v.nik.replace(/(\d{4})(?=\d)/g, '$1 ')} invalid=${!!errs.nik} onInput=${(x) => set({ nik: x.replace(/\D/g, '').slice(0, 16) })} placeholder="0000 0000 0000 0000" /><//>` : null}
      ${v.id_type ? html`<${IdPhoto} what=${v.id_type === 'ktp' ? 'KTP' : 'kartu pelajar'} s=${s} setS=${setS} error=${errs.photo} caught=${caught} clear=${() => setErrs({ ...errs, photo: undefined })} />` : null}</section>
      <p class="subtle row top"><${Icon} name="lock" size="18" />Foto dan nomor identitas disimpan terenkripsi. Hanya ${s.company} yang bisa membukanya.</p>${nav('Periksa data')}</form>` : null}

    ${step === 3 && check ? html`<${Review} v=${v} check=${check} s=${s} go=${go} accept=${accept} submit=${submit} />` : null}
    ${step === 4 ? html`<${Read} s=${s} setS=${setS} caught=${caught} reopen=${reopen} onNext=${() => go(5)} />` : null}
    ${step === 5 ? html`<${Sign} s=${s} setS=${setS} caught=${caught} back=${() => go(4)} />` : null}
    <${ErrorBox} error=${error} />
  <//>`;
}

const pick = (d) => (d ? Object.fromEntries(Object.keys(BLANK).filter((k) => k !== 'nik' && d[k]).map((k) => [k, d[k]])) : {});

function Frame({ s, step, intro, children }) {
  return html`<div class="cand"><header><img src="api/public/logo" alt=${s.company} /></header>
    ${step === undefined ? null : html`<div class="prog" role="progressbar" aria-valuemin="1" aria-valuemax=${STEPS.length} aria-valuenow=${step + 1} aria-valuetext=${`Langkah ${step + 1} dari ${STEPS.length}: ${STEPS[step]}`}><div>${STEPS.map((_, i) => html`<i class=${i <= step ? 'on' : ''}></i>`)}</div><span>Langkah ${step + 1} dari ${STEPS.length}</span></div>`}
    <main>${intro ? html`<section class="offer"><p>Kontrak kerja untuk</p><b>${s.invited_name}</b><p>${s.position} di ${s.outlet}, ${s.company}</p></section>` : null}${children}</main>
    <footer>${s.company}${s.outlet_region ? ` · ${s.outlet_region}` : ''}</footer></div>`;
}

function BirthDate({ value, onChange, error }) {
  const [p, setP] = useState(() => { const [y = '', m = '', d = ''] = (value || '').split('-'); return { y, m, d }; });
  const year = new Date().getFullYear();
  const set = (k) => (x) => {
    const n = { ...p, [k]: x };
    if (n.y && n.m && n.d && Number(n.d) > new Date(Number(n.y), Number(n.m), 0).getDate()) n.d = '';
    setP(n);
    onChange(n.y && n.m && n.d ? `${n.y}-${n.m}-${n.d}` : '');
  };
  const days = p.m ? new Date(Number(p.y) || 2000, Number(p.m), 0).getDate() : 31;
  const two = (n) => String(n).padStart(2, '0');
  return html`<div class="field"><span class="label">Tanggal lahir</span><div class="dob">
    <${Select} aria-label="Tanggal" value=${p.d} invalid=${!!error} onChange=${set('d')} placeholder="Tgl" options=${Array.from({ length: days }, (_, i) => ({ value: two(i + 1), label: i + 1 }))} />
    <${Select} aria-label="Bulan" value=${p.m} invalid=${!!error} onChange=${set('m')} placeholder="Bulan" options=${MONTHS.map((l, i) => ({ value: two(i + 1), label: l }))} />
    <${Select} aria-label="Tahun" value=${p.y} invalid=${!!error} onChange=${set('y')} placeholder="Tahun" options=${Array.from({ length: 81 }, (_, i) => ({ value: String(year - 10 - i), label: year - 10 - i }))} /></div>
    ${error ? html`<div class="error" role="alert">${error}</div>` : null}</div>`;
}

function IdPhoto({ what, s, setS, error, caught, clear }) {
  const cam = useRef(null);
  const gallery = useRef(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const [n, setN] = useState(0);
  const [local, setLocal] = useState(null);
  useEffect(() => () => { if (local) URL.revokeObjectURL(local); }, [local]);
  const take = async (e) => {
    const file = e.currentTarget.files?.[0];
    e.currentTarget.value = '';
    if (!file) return;
    setErr(null);
    setBusy(true);
    try {
      const small = await shrinkPhoto(file, 2000, 0.86);
      const form = new FormData();
      form.append('file', small, 'identitas.jpg');
      await api('public/photo', { method: 'POST', form });
      setLocal(URL.createObjectURL(small));
      setN(n + 1);
      clear();
      setS({ ...s, has_photo: true });
    } catch (x) { if (x instanceof ApiError) { const f = errorFields(x)?.file; if (f || x.code === 'network') setErr(f || x.message); else caught(x); } else setErr('Foto ini tidak bisa dibaca. Ambil foto baru dengan kamera.'); }
    setBusy(false);
  };
  return html`<div class="field"><span class="label">Foto ${what}</span>
    ${busy ? html`<div class="id-frame"><span class="spinner big"></span><span>Mengunggah foto…</span></div>`
      : s.has_photo ? html`<img class="id-photo" src=${local || 'api/public/photo?v=' + n} alt=${'Foto ' + what} /><p class="subtle">Pastikan seluruh kartu terlihat dan tulisannya terbaca.</p>`
        : html`<button type="button" class="id-frame" onClick=${() => cam.current.click()}><${Icon} name="camera" size="32" /><span>Ambil foto ${what}, seluruh kartu terlihat</span></button>`}
    <div class="btn-row"><${Button} icon="camera" disabled=${busy} onClick=${() => { cam.current.click(); }}>${s.has_photo ? 'Foto ulang' : 'Kamera'}<//><${Button} icon="image" disabled=${busy} onClick=${() => { gallery.current.click(); }}>${s.has_photo ? 'Galeri' : 'Galeri'}<//></div>
    <input ref=${cam} type="file" accept="image/*" capture="environment" hidden onChange=${take} /><input ref=${gallery} type="file" accept="image/*" hidden onChange=${take} />
    ${err || error ? html`<div class="error" role="alert">${err || error}</div>` : null}</div>`;
}

function Review({ v, check, s, go, accept, submit }) {
  const c = check.values;
  const [kept, setKept] = useState([]);
  const id = (g) => g.field + '|' + (g.to || '');
  const open = check.suggestions.filter((g) => !kept.includes(id(g)));
  const block = (title, at, rows) => html`<section class="card"><div class="card-head"><h2>${title}</h2><button type="button" class="link" onClick=${() => go(at)}>Ubah</button></div><dl class="kv card-body">${rows.map(([k, x]) => html`<dt>${k}</dt><dd>${x}</dd>`)}</dl></section>`;
  return html`<div class="stack-lg"><p>Data ini dicetak di kontrak Anda.</p>
    ${open.map((g) => html`<div class="suggest" role="group" aria-label=${'Saran untuk ' + g.label}>${g.to ? html`<p><b>${g.label}:</b> ${g.why}.</p><p class="cmp"><span>${g.from}</span><${Icon} name="arrowR" size="18" class="" /><b>${g.to}</b></p>
      <div class="btn-row"><${Button} size="sm" onClick=${() => { setKept([...kept, id(g)]); }}>Biarkan<//><${Button} size="sm" kind="primary" onClick=${() => accept(g)}>Pakai yang baru<//></div>`
      : html`<p>${g.why}</p><div class="btn-row"><${Button} size="sm" onClick=${() => { go(0); }}>Ubah tanggal lahir<//><${Button} size="sm" onClick=${() => { go(2); }}>Ubah NIK<//><${Button} size="sm" onClick=${() => { setKept([...kept, id(g)]); }}>Sudah benar<//></div>`}</div>`)}
    ${check.changes.length ? html`<${Alert} kind="info">Kami merapikan penulisan: ${check.changes.map((x, i) => html`${i ? ', ' : ''}${x.field === 'whatsapp' ? 'nomor WhatsApp' : x.label.toLowerCase()} menjadi <b>${x.field === 'whatsapp' ? phone(x.to) : x.to}</b>`)}.<//>` : null}
    ${block('Data diri', 0, [['Nama lengkap', c.full_name], ['Nama panggilan', c.nick_name], ['Tempat, tanggal lahir', check.readable.birth]])}
    ${block('Alamat dan kontak', 1, [['Alamat', check.readable.address], ['WhatsApp', phone(c.whatsapp)]])}
    ${block('Identitas', 2, [['Dokumen', v.id_type === 'ktp' ? 'KTP' : 'Kartu pelajar'], ...(v.id_type === 'ktp' ? [['NIK', v.nik ? v.nik.replace(/(\d{4})(?=\d)/g, '$1 ') : s.data?.nik_masked]] : []), ['Foto', 'Sudah diunggah']])}
    <div class="foot col">${open.length ? html`<p class="subtle center">Pilih dulu jawaban untuk ${open.length > 1 ? open.length + ' saran' : 'saran'} di atas.</p>` : null}<${Button} size="lg" kind="primary" block disabled=${open.length > 0} onClick=${submit}>Data sudah benar<//></div></div>`;
}

let doc = null; // the text that is about to be signed, shared by the steps read and sign

function Read({ s, setS, caught, reopen, onNext }) {
  const [d, setD] = useState(null);
  const [failed, setFailed] = useState(false);
  const load = async () => { setFailed(false); try { doc = await api('public/document', { method: 'POST' }); setD(doc); if (s.step === 'read') setS({ ...s, step: 'sign' }); } catch (e) { setFailed(true); caught(e); } };
  useEffect(() => { load(); }, []);
  if (failed) return html`<${Button} icon="refresh" onClick=${load}>Coba lagi<//>`;
  if (!d) return html`<${Loading} />`;
  return html`<div class="stack-lg"><p>Baca sampai selesai. Setelah itu tekan Lanjut ke tanda tangan di bagian bawah.</p><section class="card"><${DocView} doc=${d.document} logo=${html`<img class="logo-img" src="api/public/logo" alt="" />`} signNote=${{ company: 'Tanda tangan perusahaan dibubuhkan otomatis', employee: 'Tanda tangan Anda di langkah berikutnya' }} /></section>
    <div class="foot col static"><${Button} size="lg" kind="primary" block onClick=${() => { onNext(); }}>Lanjut ke tanda tangan<//><button type="button" class="link center" onClick=${reopen}>Data saya salah, ubah data</button></div></div>`;
}

function Sign({ s, setS, caught, back }) {
  const [agree, setAgree] = useState({ data: false, read: false });
  const [image, setImage] = useState(null);
  const [errs, setErrs] = useState({});
  const [sure, setSure] = useState(false);
  useEffect(() => { if (!doc) back(); }, []);
  if (!doc) return null;
  const name = doc.document.sign.employee.name;
  const ask = () => {
    const e = {};
    if (!agree.data) e.agree_data = 1;
    if (!agree.read) e.agree_read = 1;
    if (!image) e.signature = 'Tulis tanda tangan Anda di kotak.';
    setErrs(e);
    if (!Object.keys(e).length) setSure(true);
  };
  const send = async () => {
    try { setS(await api('public/sign', { method: 'POST', body: { agree_data: true, agree_read: true, signature: image, sha256: doc.sha256 } })); remember(null); window.scrollTo(0, 0); } catch (e) {
      setSure(false);
      const f = errorFields(e);
      if (f?.signature) setErrs(f);
      if (e.code === 'document_changed') { doc = null; back(); }
      caught(e);
    }
  };
  return html`<div class="stack-lg"><section class="card card-pad stack-lg">
      ${[['read', s.consent.read], ['data', s.consent.data]].map(([k, t]) => html`<label class=${'consent' + (errs['agree_' + k] ? ' bad' : '')}><input type="checkbox" checked=${agree[k]} onChange=${(e) => { setAgree({ ...agree, [k]: e.currentTarget.checked }); setErrs({ ...errs, ['agree_' + k]: undefined }); }} /><span>${t}</span></label>`)}
      ${errs.agree_data || errs.agree_read ? html`<div class="field"><div class="error" role="alert">Centang kedua pernyataan di atas.</div></div>` : null}</section>
    <section class="card card-pad stack"><div><b>${name}</b><p class="subtle">Tulis tanda tangan dengan jari atau mouse.</p></div><${SignaturePad} onChange=${(x) => { setImage(x); if (x) setErrs({ ...errs, signature: undefined }); }} />
      ${errs.signature ? html`<div class="field"><div class="error" role="alert">${errs.signature}</div></div>` : null}</section>
    <div class="foot"><${Button} size="lg" class="back-btn" icon="chevL" aria-label="Baca kontrak lagi" onClick=${() => { back(); }} /><${Button} size="lg" kind="primary" class="grow" onClick=${() => { ask(); }}>Kirim tanda tangan<//></div>
    ${sure ? html`<${Sheet} title="Tanda tangani kontrak ini?" guard=${false} onClose=${() => setSure(false)} footer=${html`<${Button} onClick=${() => { setSure(false); }}>Batal<//><${Button} kind="primary" onClick=${send}>Ya, tanda tangani<//>`}><div class="stack"><p>Setelah ini kontrak selesai dan tidak bisa diubah lagi.</p><div class="sig-box"><img class="sig-img" src=${image} alt="Tanda tangan Anda" /></div></div><//>` : null}</div>`;
}

function Done({ s, fail }) {
  const [error, setError] = useState(null);
  return html`<section class="card card-pad stack center done"><span class="ok"><${Icon} name="check" size="34" /></span><h1>Kontrak sudah ditandatangani</h1><p>Terima kasih, ${s.data?.nick_name || s.invited_name}. Selamat bergabung di ${s.company}.</p>
    <dl class="kv"><dt>Nomor</dt><dd>${s.number}</dd><dt>Posisi</dt><dd>${s.position}</dd><dt>Cabang</dt><dd>${s.outlet}</dd><dt>Ditandatangani</dt><dd>${dateTime(s.completed_at)}</dd></dl>
    <${Button} size="lg" kind="primary" block icon="download" onClick=${async () => { setError(null); try { await download('public/pdf', null, 'Kontrak.pdf'); } catch (e) { fail(e) || setError(e); } }}>Download salinan PDF<//>
    <p class="subtle">Simpan salinannya sekarang. Link ini hanya bisa dipakai sampai ${dateTime(s.expires_at)}.</p><${ErrorBox} error=${error} /></section>`;
}

render(html`<${Root} />`, document.getElementById('app'));
