// The library: topics → guides → one step at a time, with a big picture.
import { html, useState, useEffect, useRef, api, session, can, useApi, toastError } from '../lib.js';
import { Icon, Button, LinkButton, Badge, Empty, ErrorBox, Loading, PageHead, SearchBox, Photo, PhotoViewer, Sheet } from '../ui.js';

export function StepPhoto({ src, alt, class: cls = 'step-photo', onClick }) {
  if (!src) return null;
  return src.file ? html`<img class=${cls} src=${src.file} alt=${alt || ''} onClick=${onClick} />` : html`<${Photo} src=${src.api} alt=${alt || ''} class=${cls} onClick=${onClick} />`;
}

const unread = (list) => list.filter((g) => !g.read).length;

function GuideRow({ g, topic }) {
  return html`<li><a class="list-item" href=${'#/baca/' + g.id}>
    <span class=${'mark' + (g.read ? ' ok' : '')}><${Icon} name=${g.read ? 'checkCircle' : 'book'} /></span>
    <span class="grow"><span class="title" style="display:block">${g.title}</span>
      <span class="meta">${[topic, g.step_count + ' langkah', g.read ? 'sudah paham' : null].filter(Boolean).join(' · ')}</span>
      ${g.status === 'hidden' ? html`<${Badge} plain>Disembunyikan<//>` : null}</span>
    <${Icon} name="chevR" class="chev" />
  </a></li>`;
}

export function Library() {
  const { data, error, reload } = useApi('guides');
  const [q, setQ] = useState('');
  if (!data) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="6" />`;
  const guides = data.guides.filter((g) => g.status === 'published');
  const words = q.toLowerCase().split(/\s+/).filter(Boolean);
  const hit = words.length ? guides.map((g) => {
    const head = (g.title + ' ' + (g.summary || '')).toLowerCase();
    const all = head + ' ' + g.words;
    return { g, n: words.every((w) => all.includes(w)) ? (words.every((w) => head.includes(w)) ? 2 : 1) : 0 };
  }).filter((x) => x.n).sort((a, b) => b.n - a.n).map((x) => x.g) : null;
  const label = Object.fromEntries(data.topics.map((t) => [t.key, t.label]));
  const name = (session.me.user.name || '').split(' ')[0];
  return html`<div class="stack">
    <${PageHead} title=${'Halo, ' + name} subtitle="Mau belajar apa hari ini?" />
    <${SearchBox} value=${q} onInput=${setQ} placeholder="Cari, misalnya: absen" />
    ${hit ? (hit.length ? html`<ul class="list card">${hit.map((g) => html`<${GuideRow} key=${g.id} g=${g} topic=${label[g.topic]} />`)}</ul>`
      : html`<${Empty} icon="search" title="Tidak ditemukan">Coba kata lain, misalnya "absen", "bayar", atau "foto".<//>`) : html`
      <div class="topics">${data.topics.map((t) => {
        const list = guides.filter((g) => g.topic === t.key);
        if (!list.length) return null;
        const left = unread(list);
        return html`<a class="card topic" href=${'#/topik/' + t.key} key=${t.key}>
          <span class="ic"><${Icon} name=${t.icon} /></span>
          <span class="grow"><b>${t.label}</b><small>${t.hint}</small></span>
          ${left && can('guides.manage') ? html`<${Icon} name="chevR" class="chev" />` : left ? html`<span class="left">${left}<em>belum dibaca</em></span>` : html`<${Icon} name="checkCircle" class="icon done" title="Semua sudah dipahami" />`}
        </a>`;
      })}</div>
      ${guides.length ? null : html`<${Empty} icon="book" title="Belum ada panduan" />`}`}
  </div>`;
}

export function Topic({ params }) {
  const { data, error, reload } = useApi('guides');
  if (!data) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="5" />`;
  const t = data.topics.find((x) => x.key === params.key);
  const list = data.guides.filter((g) => g.topic === params.key && g.status === 'published');
  return html`<div>
    <${PageHead} back="#/" title=${t ? t.label : 'Topik'} subtitle=${t?.hint} />
    ${list.length ? html`<ul class="list card">${list.map((g) => html`<${GuideRow} key=${g.id} g=${g} />`)}</ul>` : html`<${Empty} icon="book" title="Belum ada panduan di sini" />`}
  </div>`;
}

/** Reads a step aloud with the phone's own Indonesian voice (nothing is sent to other services). */
function Speaker({ text }) {
  const [on, setOn] = useState(false);
  const synth = typeof window !== 'undefined' ? window.speechSynthesis : null;
  useEffect(() => { setOn(false); return () => { synth?.cancel(); }; }, [text]);
  if (!synth || typeof SpeechSynthesisUtterance === 'undefined') return null;
  const toggle = () => {
    synth.cancel();
    if (on) { setOn(false); return; }
    const u = new SpeechSynthesisUtterance(text);
    u.lang = 'id-ID';
    u.rate = 0.9;
    const v = synth.getVoices().find((x) => /^id/i.test(x.lang));
    if (v) u.voice = v;
    u.onend = () => setOn(false);
    u.onerror = () => setOn(false);
    setOn(true);
    synth.speak(u);
  };
  return html`<button type="button" class=${'speak' + (on ? ' on' : '')} aria-pressed=${on} onClick=${toggle}>
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d=${on ? 'M7 6h3v12H7zM14 6h3v12h-3z' : 'M4 9v6h4l5 4V5L8 9zM16.5 8.500a5 5 0 0 1 0 7M19 6a8.500 8.500 0 0 1 0 12'} /></svg>
    ${on ? 'Berhenti' : 'Dengarkan'}</button>`;
}

export function Reader({ params }) {
  const { data: g, error, reload } = useApi('guides/' + params.id);
  const lib = useApi('guides');
  const [i, setI] = useState(0);
  const [big, setBig] = useState(false);
  const [all, setAll] = useState(false);
  const [read, setRead] = useState(false);
  const drag = useRef(null);
  const n = g ? g.steps.length : 0;
  useEffect(() => { window.scrollTo(0, 0); }, [i, all]);
  // the next picture is already there when "Lanjut" is tapped
  useEffect(() => { const s = g?.steps[i + 1]?.src; if (s?.file) { const im = new Image(); im.src = s.file; } }, [g, i]);
  const go = (d) => setI((x) => Math.max(0, Math.min(n, x + d)));
  useEffect(() => {
    const key = (e) => { if (big || all || e.target.closest('input, textarea')) return; if (e.key === 'ArrowRight') go(1); if (e.key === 'ArrowLeft') go(-1); };
    addEventListener('keydown', key);
    return () => removeEventListener('keydown', key);
  });
  if (!g) return error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`<${Loading} rows="5" />`;
  const done = g.read || read;
  const understood = async () => {
    try { await api('guides/' + g.id + '/read', { method: 'POST' }); setRead(true); await lib.reload(); } catch (e) { toastError(e); }
  };
  const back = '#/topik/' + g.topic;
  if (all) {
    return html`<div class="stack">
      <div class="between"><button type="button" class="back" onClick=${() => setAll(false)}><${Icon} name="chevL" size="18" />Kembali</button></div>
      <h1>${g.title}</h1>
      ${g.steps.map((s, k) => html`<section class="card card-pad step-all" key=${k}>
        <span class="no">${k + 1}</span><div class="stack-sm"><p class="step-text small">${s.text}</p>${s.tip ? html`<p class="tip">${s.tip}</p>` : null}<${StepPhoto} src=${s.src} alt=${'Gambar langkah ' + (k + 1)} /></div>
      </section>`)}
    </div>`;
  }
  const s = g.steps[i];
  const end = i >= n;
  const next = end && lib.data ? lib.data.guides.filter((x) => x.topic === g.topic && x.status === 'published' && x.id !== g.id && !x.read).slice(0, 2) : [];
  const swipe = {
    onTouchStart: (e) => { drag.current = e.touches.length === 1 ? [e.touches[0].clientX, e.touches[0].clientY] : null; },
    onTouchEnd: (e) => {
      if (!drag.current) return;
      const dx = e.changedTouches[0].clientX - drag.current[0];
      const dy = e.changedTouches[0].clientY - drag.current[1];
      drag.current = null;
      if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.6) go(dx < 0 ? 1 : -1);
    },
  };
  return html`<div class=${'reader' + (end ? '' : ' fit')}>
    <div class="between"><a class="back" href=${back}><${Icon} name="chevL" size="18" />Kembali</a>
      <span class="row" style="gap:16px">${can('guides.manage') ? html`<a class="link-btn" href=${'#/tulis/' + g.id}>Ubah</a>` : null}<button type="button" class="link-btn" onClick=${() => setAll(true)}>Semua langkah</button></span></div>
    <h1>${g.title}</h1>
    <div class="dots" role="progressbar" aria-valuemin="0" aria-valuemax=${n} aria-valuenow=${Math.min(i + 1, n)} aria-label="Langkah">${g.steps.map((_, k) => html`<i class=${k < i ? 'past' : k === i ? 'now' : ''} />`)}</div>
    ${end ? html`<section class="card card-pad finish">
        <${Icon} name="checkCircle" size="56" class="" />
        <h2>${done ? 'Bagus, sudah paham!' : 'Selesai'}</h2>
        <p class="muted">${done ? 'Panduan ini bisa dibuka lagi kapan saja.' : 'Apakah Anda sudah paham caranya?'}</p>
        ${done ? null : html`<${Button} kind="primary" class="btn-xl" block icon="check" onClick=${understood}>Saya sudah paham<//>`}
        <${Button} block icon="undo" onClick=${() => { setI(0); }}>Ulangi dari awal<//>
      </section>
      ${next.length ? html`<div><div class="section-title">Lanjut belajar</div><ul class="list card">${next.map((x) => html`<${GuideRow} key=${x.id} g=${x} />`)}</ul></div>` : null}`
      : html`<div class="step" ...${swipe}>
        <div class="say"><div class="between"><b class="count">Langkah ${i + 1} dari ${n}</b><${Speaker} text=${s.text + (s.tip ? '. ' + s.tip : '')} /></div>
          <p class="step-text">${s.text}</p>${s.tip ? html`<p class="tip">${s.tip}</p>` : null}</div>
        ${s.src ? html`<button type="button" class=${'pic' + (s.src.file ? ' shot' : '')} style=${s.src.file ? `--focus:${s.src.focus}%` : ''} onClick=${() => setBig(true)} aria-label="Perbesar gambar"><${StepPhoto} src=${s.src} alt=${'Gambar langkah ' + (i + 1)} /><span class=${'zoom' + (s.src.focus > 50 ? ' up' : '')}><${Icon} name="search" size="16" class="" /> Perbesar</span></button>` : null}
      </div>`}
    <div class="sticky-foot two"><${Button} disabled=${i === 0} icon="chevL" onClick=${() => { go(-1); }}>Sebelumnya<//>
      ${end ? html`<${LinkButton} kind="primary" href=${back}>Tutup<//>` : html`<${Button} kind="primary" onClick=${() => { go(1); }}>${i === n - 1 ? 'Selesai' : 'Lanjut'}<${Icon} name="chevR" /><//>`}</div>
    ${big ? (s.src.file ? html`<${Sheet} title=${'Langkah ' + (i + 1)} onClose=${() => setBig(false)} wide><img class="photo-full" src=${s.src.file} alt="" /><//>` : html`<${PhotoViewer} src=${s.src.api} title=${'Langkah ' + (i + 1)} onClose=${() => setBig(false)} />`) : null}
  </div>`;
}
