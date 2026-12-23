// Photo upload queue of the Van Damik modules (not the Portal).
// MASTER COPY: shared/js/upload.js. Edit it there, then run: node shared/sync.mjs
//
// A photo starts uploading the moment it is taken; the user goes on working. The queue lives outside the
// pages, so changing page does not stop it. Every photo has its own key: when it is sent again after a lost
// connection the server recognises the key and never stores the photo twice.
import { html, useState, useEffect, uid, localPhoto } from './lib.js';
import { Icon } from './ui.js';

const jobs = [];
const listeners = new Set();
const RETRY_MS = [1500, 4000, 10000];
const MAX_PARALLEL = 4;
let good = 0;
let limit = startLimit();

function startLimit() {
  const type = typeof navigator === 'undefined' ? '' : navigator.connection?.effectiveType || '';
  return /2g/.test(type) ? 1 : type === '3g' ? 2 : 3;
}
const changed = () => listeners.forEach((f) => f());
const online = () => navigator.onLine !== false;
/** No answer, or the server had a hiccup: sending again can help. Anything else is a real refusal. */
const passing = (e) => !e?.status || e.status >= 500 || e.status === 429;

function pump() {
  if (!online()) {
    for (const j of jobs) if (j.state === 'waiting' && !j.hold && !j.timer) { j.state = 'failed'; j.error = new Error('Internet terputus. Sambungkan internet, lalu kirim lagi.'); j.settle(); changed(); }
    return;
  }
  let running = jobs.filter((j) => j.state === 'sending').length;
  for (const j of jobs) {
    if (running >= limit) return;
    if (j.state === 'waiting' && !j.timer) { running += 1; run(j); }
  }
}

async function run(j) {
  j.state = 'sending';
  j.progress = 0;
  j.error = null;
  j.abort = new AbortController();
  changed();
  try {
    j.result = await j.send(j, { signal: j.abort.signal, onProgress: (p) => { const n = Math.round(p * 100); if (n !== j.progress) { j.progress = n; changed(); } } });
    j.state = 'done';
    j.progress = 100;
    good += 1;
    if (good >= 3 && limit < MAX_PARALLEL) { limit += 1; good = 0; }
    if (j.removed) {
      Promise.resolve(j.discard?.(j.result, j)).catch(() => {});
    } else {
      const src = j.photo?.(j.result);
      if (src) localPhoto(src, j.url);
      j.onDone?.(j.result, j);
    }
  } catch (e) {
    if (j.removed) return;
    good = 0;
    if (passing(e)) limit = Math.max(1, limit - 1);
    j.error = e;
    if (!online() && j.hold) j.state = 'waiting'; // goes on by itself when the internet is back
    else if (passing(e) && j.tries < RETRY_MS.length) {
      j.state = 'waiting';
      j.timer = setTimeout(() => { j.timer = null; pump(); }, RETRY_MS[j.tries]);
      j.tries += 1;
    } else j.state = 'failed';
  } finally {
    j.settle();
    changed();
    pump();
  }
}

/**
 * Puts a photo in the queue and starts sending it.
 *   group   which form or page it belongs to; meta: anything the page needs to place it
 *   send    (job, { signal, onProgress }) => promise with the server's answer; must send job.key
 *   discard (result, job) => removes it from the server when the user removed it while it was on its way
 *   hold    false = somebody is waiting for this photo: without internet it fails at once instead of waiting
 *   photo   (result) => address of the stored photo, so it is not downloaded again on this device
 */
export function addUpload({ group, meta = {}, file, send, discard, photo, onDone, hold = true }) {
  const j = { key: uid(), group, meta, file, send, discard, photo, onDone, hold, url: URL.createObjectURL(file), state: 'waiting', progress: 0, tries: 0, error: null, result: null, waiters: [] };
  j.settle = () => {
    if (j.state !== 'done' && j.state !== 'failed') return;
    j.waiters.splice(0).forEach(([ok, no]) => (j.state === 'done' ? ok(j.result) : no(j.error)));
  };
  jobs.push(j);
  changed();
  pump();
  return j;
}

/** Resolves with the server's answer once the photo is stored; rejects when it could not be sent. */
export function uploaded(j) {
  if (j.state === 'done') return Promise.resolve(j.result);
  if (j.state === 'failed') return Promise.reject(j.error);
  return new Promise((ok, no) => { j.waiters.push([ok, no]); });
}

export function retryUpload(j) {
  if (j.state !== 'failed' && !j.timer) return;
  clearTimeout(j.timer);
  j.timer = null;
  j.tries = 0;
  j.state = 'waiting';
  changed();
  pump();
}

/** Takes a photo out of the queue. One that is still on its way is stopped, or removed as soon as it arrived. */
export function removeUpload(j) {
  if (j.removed) return;
  j.removed = true;
  clearTimeout(j.timer);
  const at = jobs.indexOf(j);
  if (at >= 0) jobs.splice(at, 1);
  if (j.state === 'sending' && j.progress < 100) j.abort.abort();
  else if (j.state === 'done') Promise.resolve(j.discard?.(j.result, j)).catch(() => {});
  if (j.state !== 'done') URL.revokeObjectURL(j.url);
  j.waiters.splice(0).forEach(([, no]) => no(new Error('Foto ini sudah dibuang.')));
  changed();
  pump();
}

/** The page shows the stored photo itself now. */
export function forgetUploads(done) {
  let n = 0;
  for (let i = jobs.length - 1; i >= 0; i -= 1) if (jobs[i].state === 'done' && done(jobs[i])) { jobs.splice(i, 1); n += 1; }
  if (n) changed();
}

/** The photos of one group. */
export function useUploads(group) {
  const [, redraw] = useState(0);
  useEffect(() => { const f = () => redraw((n) => n + 1); listeners.add(f); return () => listeners.delete(f); }, []);
  return jobs.filter((j) => j.group === group);
}

/**
 * The photos of a page that are not in its data yet. Once photos have arrived the page asks for its data again (once,
 * after the last of a series); after that the stored photo takes the place of the one in the queue.
 *   stored  numbers of the photos the page shows from the server; the server answers an upload with { photo: { id } }
 */
export function usePagePhotos(group, stored, reload) {
  const known = new Set(stored);
  const list = useUploads(group).filter((j) => !(j.state === 'done' && known.has(j.result.photo.id)));
  const arrived = list.filter((j) => j.state === 'done').map((j) => j.key).join();
  useEffect(() => {
    if (!arrived) return undefined;
    const t = setTimeout(reload, 350);
    const again = setInterval(reload, 6000); // the page could not be refreshed: the internet dropped just then
    return () => { clearTimeout(t); clearInterval(again); };
  }, [arrived]);
  const ids = stored.join();
  useEffect(() => { forgetUploads((j) => j.group === group && known.has(j.result.photo.id)); }, [group, ids]);
  return list;
}

/** Why "Kirim" has to wait: { wait: true, label } while photos are on their way or failed. */
export function uploadGate(list) {
  const { busy, failed } = uploadCount(list);
  return { wait: list.length > 0, label: busy ? `Menunggu ${busy} foto…` : null, failed };
}

/** { busy, failed } of a list of photos: a form may only be sent when both are 0. */
export const uploadCount = (list) => ({ busy: list.filter((j) => j.state === 'waiting' || j.state === 'sending').length, failed: list.filter((j) => j.state === 'failed').length });

if (typeof window !== 'undefined') {
  window.addEventListener('online', () => {
    limit = startLimit();
    for (const j of jobs) {
      clearTimeout(j.timer);
      j.timer = null;
      if (j.state === 'failed' && passing(j.error)) { j.state = 'waiting'; j.tries = 0; }
    }
    changed();
    pump();
  });
  window.addEventListener('beforeunload', (e) => {
    if (jobs.some((j) => j.state !== 'done')) { e.preventDefault(); e.returnValue = ''; }
  });
}

const WORD = { waiting: 'Menunggu', sending: 'Mengunggah', done: 'Selesai', failed: 'Gagal' };

/** One photo of the queue: picture, status, progress, and what the user can do about it. */
export function UploadTile({ job: j, onView, onRemove }) {
  const word = j.state === 'sending' ? (j.progress >= 100 ? 'Menyimpan' : j.progress + '%') : j.state === 'waiting' && j.tries ? 'Mencoba lagi' : WORD[j.state];
  return html`<div class=${'ph up ' + j.state} data-upload=${j.state}>
    <img class="thumb" src=${j.url} alt="Foto yang sedang dikirim" onClick=${onView ? () => onView(j.url) : undefined} />
    <span class="up-state" role="status" aria-label=${WORD[j.state] + (j.state === 'sending' ? ' ' + j.progress + ' persen' : '')}>
      ${j.state === 'done' ? html`<${Icon} name="check" size="13" class="" />` : j.state === 'failed' ? html`<${Icon} name="alert" size="13" class="" />` : null}${word}</span>
    ${j.state === 'sending' || j.state === 'waiting' ? html`<span class="up-bar"><i style=${`width:${j.state === 'sending' ? Math.max(6, j.progress) : 0}%`} /></span>` : null}
    ${j.state === 'failed' ? html`<button type="button" class="up-retry" onClick=${() => retryUpload(j)}><${Icon} name="refresh" size="16" class="" />Coba lagi</button>` : null}
    <button type="button" class="ph-x" aria-label="Hapus foto" onClick=${() => { removeUpload(j); onRemove?.(j); }}><${Icon} name="x" size="14" /></button>
  </div>`;
}

/** Why the form cannot be sent yet, in one line; null when nothing is in the way. */
export function UploadNote({ jobs: list }) {
  const { busy, failed } = uploadCount(list);
  if (failed) {
    const why = list.find((j) => j.state === 'failed').error;
    return html`<div class="up-note bad" role="alert"><span class="grow"><b>${failed} foto gagal diunggah.</b> ${why?.status && why.status < 500 ? why.message : 'Periksa internet, lalu coba lagi.'}</span>
      <button type="button" class="btn btn-sm" onClick=${() => list.filter((j) => j.state === 'failed').forEach(retryUpload)}>Coba lagi</button></div>`;
  }
  return busy ? html`<div class="up-note" role="status"><span class="spinner" /><span class="grow">${online() ? `Mengunggah ${busy} foto. Anda bisa lanjut mengisi.` : `${busy} foto menunggu internet.`}</span></div>` : null;
}
