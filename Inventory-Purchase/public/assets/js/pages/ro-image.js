// SQUARE REQUEST ORDER PICTURE — sent to the supplier (for example by WhatsApp).
// Drawn in the browser from the Request Order as it is stored: same data, same picture. It shows what to send
// and where to: number, branch, date, supplier, materials, quantity, unit and notes. Never a price, an estimate,
// stock or who typed it. A long list is split into several square pictures ("1/2", "2/2").
import { html, useState, useEffect, useRef, api, qty, toast } from '../lib.js';
import { Button, Alert, Loading } from '../ui.js';

export const SIZE = 1600;
const PAD = 96;
const FONT = '"Plus Jakarta Sans", "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif';
const INK = '#1f1a17', MUTED = '#6b625c', LINE = '#e6dfd9', BRAND = '#c2410c', SOFT = '#fbf6f2';

const longDate = (d) => {
  if (!d) return '-';
  const [y, m, day] = d.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, day, 12)).toLocaleDateString('id-ID', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
};

/** Split text into lines that fit the width; a word longer than the width is cut. */
function wrap(ctx, text, width) {
  const out = [];
  for (const para of String(text || '').split(/\r?\n/)) {
    let line = '';
    for (const word of para.split(/\s+/).filter(Boolean)) {
      let w = word;
      while (ctx.measureText(w).width > width) { // very long word: cut it
        let n = w.length - 1;
        while (n > 1 && ctx.measureText(w.slice(0, n)).width > width) n -= 1;
        if (line) { out.push(line); line = ''; }
        out.push(w.slice(0, n)); w = w.slice(n);
      }
      const next = line ? line + ' ' + w : w;
      if (ctx.measureText(next).width > width && line) { out.push(line); line = w; } else line = next;
    }
    out.push(line);
  }
  return out.length ? out : [''];
}

const font = (size, weight = 400) => `${weight} ${size}px ${FONT}`;

/**
 * What goes on the pictures, without any price. Pure: the same Request Order gives the same blocks.
 * @returns {{head: object, rows: Array, notes: string|null}}
 */
export function roSheet(r) {
  return {
    head: {
      number: r.number,
      date: longDate(r.order_date),
      supplier: r.supplier_name || r.seller || '-',
      branch: r.branch?.name || r.outlet_name || '-',
      location: r.branch?.location || null,
      locationKind: r.branch?.location_kind || null,
      phone: r.branch?.phone || null,
    },
    rows: (r.lines || []).map((l, i) => ({ no: i + 1, name: l.item_name, amount: qty(l.qty) + ' ' + l.unit_label, note: l.notes || null })),
    notes: r.notes ? String(r.notes) : null,
  };
}

/** Lay out the rows over square pages. Returns the pages with the measured rows, ready to draw. */
export function layout(ctx, sheet) {
  const nameW = SIZE - PAD * 2 - 90 - 380 - 40;
  const measure = (row) => {
    ctx.font = font(40, 650); const name = wrap(ctx, row.name, nameW);
    ctx.font = font(30); const note = row.note ? wrap(ctx, 'Catatan: ' + row.note, nameW) : [];
    ctx.font = font(40, 700); const amount = wrap(ctx, row.amount, 380);
    const h = Math.max(name.length * 52 + note.length * 40, amount.length * 52) + 44;
    return { ...row, nameLines: name, noteLines: note, amountLines: amount, h };
  };
  const top = (first) => (first ? headHeight(ctx, sheet.head) + noteHeight(ctx, sheet.notes) + 98 : 330); // the first page carries the full heading
  const bottom = SIZE - PAD - 70;
  const pages = [];
  let page = { rows: [], first: true }; let y = top(true);
  for (const row of sheet.rows.map(measure)) {
    if (y + row.h > bottom && page.rows.length) { pages.push(page); page = { rows: [], first: false }; y = top(false); }
    page.rows.push(row); y += row.h;
  }
  pages.push(page);
  return pages;
}

const COL = (SIZE - PAD * 2 - 40) / 2;
function fromLines(h) {
  const from = [[h.branch, 38, 700, INK]];
  if (h.location) from.push([(h.locationKind === 'maps_link' ? 'Lokasi: ' : '') + h.location, 28, 400, MUTED]);
  if (h.phone) from.push(['Telp. ' + h.phone, 28, 400, MUTED]);
  return from;
}
/** Draws (or only measures, when draw is false) a labelled block; returns where it ends. */
function block(ctx, x, y, label, lines, draw) {
  if (draw) { ctx.fillStyle = MUTED; ctx.font = font(28, 600); ctx.fillText(label, x, y); }
  let yy = y + 42;
  lines.forEach(([text, size, weight, color], i) => {
    ctx.font = font(size, weight); ctx.fillStyle = color;
    for (const l of wrap(ctx, text, COL).slice(0, i === 0 ? 2 : 3)) { if (draw) ctx.fillText(l, x, yy); yy += size + 12; }
  });
  return yy;
}
const noteLines = (ctx, text) => { ctx.font = font(32); return text ? wrap(ctx, text, SIZE - PAD * 2 - 20) : []; };
/** The general note of the order sits on the first page, under the addresses: the supplier reads it first. */
function noteHeight(ctx, text) { const n = noteLines(ctx, text).length; return n ? 64 + n * 44 + 30 : 0; }
/** Where the note (or else the table) starts on the first page. */
function headHeight(ctx, h) {
  const y = PAD + 190;
  return Math.max(block(ctx, PAD, y, '', [[h.supplier, 38, 700, INK]], false), block(ctx, PAD + COL + 40, y, '', fromLines(h), false)) + 30;
}

function drawPage(ctx, sheet, page, n, total, logo) {
  const h = sheet.head;
  ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, SIZE, SIZE);
  ctx.fillStyle = BRAND; ctx.fillRect(0, 0, SIZE, 18);
  ctx.textBaseline = 'top'; ctx.textAlign = 'left';
  let y = PAD - 30;
  // company logo left (≈ 245 × 150), title right
  if (logo) { const w = 245, hh = Math.round((logo.naturalHeight / logo.naturalWidth) * w); ctx.drawImage(logo, PAD - 6, y, w, hh); }
  ctx.textAlign = 'right';
  ctx.fillStyle = MUTED; ctx.font = font(30, 600); ctx.fillText('REQUEST ORDER' + (total > 1 ? `  ·  ${n}/${total}` : ''), SIZE - PAD, y + 4);
  ctx.fillStyle = INK; ctx.font = font(60, 800); ctx.fillText(h.number, SIZE - PAD, y + 44);
  ctx.fillStyle = MUTED; ctx.font = font(30); ctx.fillText(h.date, SIZE - PAD, y + 118);
  ctx.textAlign = 'left';
  y = PAD + 190;
  if (page.first) {
    block(ctx, PAD, y, 'KEPADA', [[h.supplier, 38, 700, INK]], true);
    block(ctx, PAD + COL + 40, y, 'DARI / KIRIM KE', fromLines(h), true);
    y = headHeight(ctx, h);
    const notes = noteLines(ctx, sheet.notes);
    if (notes.length) {
      ctx.fillStyle = SOFT; ctx.fillRect(PAD - 20, y, SIZE - PAD * 2 + 40, 64 + notes.length * 44 + 4);
      ctx.fillStyle = MUTED; ctx.font = font(28, 700); ctx.fillText('CATATAN', PAD, y + 18);
      ctx.fillStyle = INK; ctx.font = font(32);
      let yy = y + 60; for (const l of notes) { ctx.fillText(l, PAD, yy); yy += 44; }
      y += noteHeight(ctx, sheet.notes);
    }
  } else {
    ctx.fillStyle = MUTED; ctx.font = font(30); ctx.fillText(wrap(ctx, `Kepada ${h.supplier}  ·  dari ${h.branch}`, SIZE - PAD * 2)[0], PAD, y - 20);
    y += 40;
  }
  // table head
  const xNo = PAD, xName = PAD + 90, xAmt = SIZE - PAD;
  ctx.fillStyle = SOFT; ctx.fillRect(PAD - 20, y, SIZE - PAD * 2 + 40, 76);
  ctx.fillStyle = MUTED; ctx.font = font(28, 700);
  ctx.fillText('NO', xNo, y + 24); ctx.fillText('BAHAN', xName, y + 24);
  ctx.textAlign = 'right'; ctx.fillText('JUMLAH', xAmt, y + 24); ctx.textAlign = 'left';
  y += 76 + 22;
  for (const row of page.rows) {
    ctx.fillStyle = MUTED; ctx.font = font(36, 600); ctx.fillText(String(row.no), xNo, y + 4);
    let yy = y;
    ctx.fillStyle = INK; ctx.font = font(40, 650);
    for (const l of row.nameLines) { ctx.fillText(l, xName, yy); yy += 52; }
    ctx.fillStyle = MUTED; ctx.font = font(30);
    for (const l of row.noteLines) { ctx.fillText(l, xName, yy); yy += 40; }
    ctx.textAlign = 'right'; ctx.fillStyle = INK; ctx.font = font(40, 700);
    let ya = y; for (const l of row.amountLines) { ctx.fillText(l, xAmt, ya); ya += 52; }
    ctx.textAlign = 'left';
    y += row.h;
    ctx.fillStyle = LINE; ctx.fillRect(PAD - 20, y - 22, SIZE - PAD * 2 + 40, 2);
  }
  // footer
  ctx.fillStyle = LINE; ctx.fillRect(PAD, SIZE - PAD - 40, SIZE - PAD * 2, 2);
  ctx.fillStyle = MUTED; ctx.font = font(26);
  ctx.fillText(`${h.number} · ${sheet.rows.length} bahan`, PAD, SIZE - PAD - 16);
  ctx.textAlign = 'right'; ctx.fillText(total > 1 ? `Halaman ${n} dari ${total}` : '', SIZE - PAD, SIZE - PAD - 16); ctx.textAlign = 'left';
}

const loadLogo = () => new Promise((ok) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => ok(null); i.src = new URL('../../vandamik.png', import.meta.url).href; });

/** Draws every page. @returns {Promise<HTMLCanvasElement[]>} */
export async function drawRo(r) {
  if (document.fonts?.ready) await document.fonts.ready;
  const logo = await loadLogo();
  const sheet = roSheet(r);
  const probe = document.createElement('canvas').getContext('2d');
  const pages = layout(probe, sheet);
  return pages.map((page, i) => {
    const c = document.createElement('canvas'); c.width = SIZE; c.height = SIZE;
    drawPage(c.getContext('2d'), sheet, page, i + 1, pages.length, logo);
    return c;
  });
}

const toBlob = (c) => new Promise((ok, no) => c.toBlob((b) => (b ? ok(b) : no(new Error('Gambar gagal dibuat.'))), 'image/png'));
const fileName = (r, i, n) => `${r.number}${n > 1 ? `-${i + 1}of${n}` : ''}.png`;

/** In the Request Order detail: the pictures, with download, share and "make again". */
export function RoImages({ ro }) {
  const [data, setData] = useState(ro);
  const [pics, setPics] = useState(null); // [{url, blob, name}]
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const urls = useRef([]);
  const make = async (r) => {
    setBusy(true); setErr(null);
    try {
      const canvases = await drawRo(r);
      const blobs = await Promise.all(canvases.map(toBlob));
      urls.current.forEach((u) => URL.revokeObjectURL(u));
      const list = blobs.map((b, i) => ({ blob: b, url: URL.createObjectURL(b), name: fileName(r, i, blobs.length) }));
      urls.current = list.map((x) => x.url);
      setPics(list);
    } catch (e) { setErr(e); }
    setBusy(false);
  };
  useEffect(() => { make(ro); return () => urls.current.forEach((u) => URL.revokeObjectURL(u)); }, []);
  const again = async () => {
    try { const fresh = await api('request-orders/' + ro.id); setData(fresh); await make(fresh); toast('Gambar dibuat ulang dari data terbaru.', 'success'); } catch (e) { setErr(e); }
  };
  const download = (p) => { const a = document.createElement('a'); a.href = p.url; a.download = p.name; document.body.append(a); a.click(); a.remove(); };
  const files = pics ? pics.map((p) => new File([p.blob], p.name, { type: 'image/png' })) : [];
  const canShare = !!(files.length && navigator.canShare && navigator.canShare({ files }));
  const share = async () => {
    try { await navigator.share({ files, title: data.number }); } catch (e) { if (e?.name !== 'AbortError') setErr(new Error('Gambar tidak bisa dibagikan dari perangkat ini. Pakai tombol Unduh.')); }
  };

  return html`<section class="card card-pad stack ro-pics">
    <div class="between"><div><h3>Gambar untuk supplier</h3><p class="subtle">Kotak 1:1 dari data Request Order ini, tanpa harga. ${pics && pics.length > 1 ? `Daftar panjang dibagi ${pics.length} gambar.` : ''}</p></div></div>
    ${err ? html`<${Alert} kind="danger">${err.message || 'Gambar gagal dibuat.'}<//>` : null}
    ${!pics ? (busy ? html`<${Loading} rows="2" />` : null) : html`<div class="ro-pic-grid">${pics.map((p, i) => html`<figure class="ro-pic" key=${p.url}>
      <a href=${p.url} target="_blank" rel="noopener" aria-label=${'Lihat gambar ' + (i + 1)}><img src=${p.url} alt=${'Request Order ' + data.number + (pics.length > 1 ? ` gambar ${i + 1} dari ${pics.length}` : '')} width="1600" height="1600" /></a>
      <figcaption><span class="subtle">${pics.length > 1 ? `${i + 1}/${pics.length}` : '1600 × 1600'}</span><${Button} size="sm" icon="download" onClick=${() => download(p)}>Unduh<//></figcaption>
    </figure>`)}</div>`}
    <div class="btn-row wrap">
      ${pics && pics.length > 1 ? html`<${Button} icon="download" onClick=${() => pics.forEach(download)}>Unduh semua (${pics.length})<//>` : null}
      ${canShare ? html`<${Button} kind="primary" icon="send" onClick=${share}>Bagikan<//>` : null}
      <${Button} icon="refresh" loading=${busy} onClick=${again}>Buat ulang<//>
    </div>
  </section>`;
}
