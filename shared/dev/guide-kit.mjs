// Helpers for capture-guides.mjs: browser sessions with friendly demo names, a drawn "camera", and
// screenshots with a ring around the thing to tap.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { PHONE_UA } from './seed.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
export const ROOT = path.resolve(here, '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');

export const URLS = { portal: 'http://127.0.0.1:8190', inv: 'http://127.0.0.1:8091/#', pos: 'http://127.0.0.1:8092/#', cf: 'http://127.0.0.1:8093/#', hr: 'http://127.0.0.1:8094/#', st: 'http://127.0.0.1:8095/#', kb: 'http://127.0.0.1:8096/#' };
export const SHOP = { latitude: -5.147665, longitude: 119.432732, accuracy: 12 };

// Test names → names that look like a real shop. Applied to every API answer.
const NAMES = [
  ['Staff Uji', 'Rina Sari'], ['Staff Kedua', 'Budi Arta'], ['Owner Uji', 'Pak Owner'], ['Admin Uji', 'Bu Admin'],
  ['staff2@contoh.test', 'budi@contoh.com'], ['staff@contoh.test', 'rina@contoh.com'], ['owner@contoh.test', 'owner@contoh.com'], ['admin@contoh.test', 'admin@contoh.com'],
  ['Roti Bakar Keju Spesial Dengan Nama Produk Yang Sangat Panjang Sekali', 'Roti Bakar Keju'],
  ['Gula Pasir Kristal Putih Premium Kemasan Besar Ukuran Lima Kilogram', 'Gula Pasir'],
  ['CV Sumber Rejeki Abadi Jaya Sentosa Distributor Bahan Kue', 'CV Sumber Rejeki'],
  ['http://127.0.0.1:8190/aktivasi', 'https://vandamik.lnyk.my.id/aktivasi'],
  ['123456.7890', '5000.0000'], ['123456.789', '5000'],
];
const rename = (s) => NAMES.reduce((t, [a, b]) => t.split(a).join(b), s);

/** Simple drawings used as "camera picture" and product photos (no real people or places). */
export const SCENES = {
  face: `<rect width="720" height="1280" fill="#cfe3ee"/><rect y="980" width="720" height="300" fill="#b9d2df"/><path d="M110 1280c0-260 130-350 250-350s250 90 250 350z" fill="#e0330a"/><rect x="300" y="800" width="120" height="170" rx="50" fill="#d69a72"/><ellipse cx="360" cy="640" rx="185" ry="230" fill="#e6b08a"/><path d="M165 640c-30-260 90-330 195-330s225 70 195 330c-20-110-70-170-110-190-90 50-190 50-230 20-20 40-40 90-50 170z" fill="#2b211d"/><circle cx="290" cy="650" r="17" fill="#2b211d"/><circle cx="430" cy="650" r="17" fill="#2b211d"/><path d="M290 750q70 60 140 0" fill="none" stroke="#9a4a35" stroke-width="13" stroke-linecap="round"/><path d="M262 606q28-18 56 0M402 606q28-18 56 0" stroke="#2b211d" stroke-width="10" fill="none" stroke-linecap="round"/>`,
  shelf: `<rect width="720" height="1280" fill="#f4ead9"/><rect x="50" y="170" width="620" height="960" rx="18" fill="#8a5a33"/><rect x="78" y="200" width="564" height="900" fill="#fff6e6"/>${[430, 700, 970].map((y) => `<rect x="78" y="${y}" width="564" height="22" fill="#8a5a33"/>${[120, 255, 390, 525].map((x) => `<path d="M${x} ${y}v-90q-14-60 42-62t50 62v90z" fill="#d9963f"/><path d="M${x + 14} ${y - 12}v-72q-6-40 30-42t34 42v72z" fill="#f3cf8f"/>`).join('')}`).join('')}<rect x="200" y="60" width="320" height="76" rx="14" fill="#e0330a"/><text x="360" y="112" font-family="Arial" font-weight="bold" font-size="44" fill="#fff" text-anchor="middle">ROTI</text>`,
  kasir: `<rect width="720" height="1280" fill="#e9eef1"/><rect y="820" width="720" height="460" fill="#a8744a"/><rect x="180" y="470" width="360" height="260" rx="20" fill="#30363d"/><rect x="204" y="494" width="312" height="200" rx="8" fill="#fff4ef"/><rect x="224" y="514" width="130" height="70" rx="8" fill="#e0330a"/><rect x="366" y="514" width="130" height="70" rx="8" fill="#ffc7b0"/><rect x="224" y="600" width="272" height="70" rx="8" fill="#ffe4d8"/><rect x="320" y="730" width="80" height="60" fill="#30363d"/><rect x="230" y="785" width="260" height="40" rx="12" fill="#30363d"/><rect x="560" y="700" width="110" height="130" rx="10" fill="#fff"/><path d="M575 730h80M575 755h80M575 780h50" stroke="#9aa3ab" stroke-width="8"/>`,
  goods: `<rect width="720" height="1280" fill="#e7e3dc"/><rect y="900" width="720" height="380" fill="#c9c2b6"/><rect x="90" y="560" width="330" height="380" fill="#c48a4f"/><path d="M90 560h330v60H90z" fill="#a8713b"/><rect x="225" y="560" width="60" height="380" fill="#e6c08d"/><rect x="400" y="680" width="250" height="280" fill="#d39c61"/><rect x="500" y="680" width="50" height="280" fill="#eccb9d"/><path d="M130 560v-120q0-70 60-72t60 72v120z" fill="#d9963f"/><path d="M270 560v-120q0-70 60-72t60 72v120z" fill="#d9963f"/><rect x="450" y="520" width="80" height="160" rx="10" fill="#fff"/><rect x="450" y="570" width="80" height="60" fill="#4a8fd1"/><rect x="545" y="520" width="80" height="160" rx="10" fill="#fff"/><rect x="545" y="570" width="80" height="60" fill="#4a8fd1"/>`,
  damaged: `<rect width="720" height="1280" fill="#e7e3dc"/><rect y="880" width="720" height="400" fill="#c9c2b6"/><path d="M180 930V590l70-60h240l70 60v340z" fill="#f4f0e8" stroke="#b9b0a0" stroke-width="8"/><rect x="230" y="660" width="260" height="120" rx="10" fill="#6b3e1d"/><text x="360" y="738" font-family="Arial" font-weight="bold" font-size="54" fill="#fff" text-anchor="middle">MESES</text><path d="M410 530l-50 80 55 20-60 100" fill="none" stroke="#c81e1e" stroke-width="14"/><path d="M380 930q60-70 170-30t120 40z" fill="#6b3e1d"/>`,
  door: `<rect width="720" height="1280" fill="#dfe5e8"/><rect y="1060" width="720" height="220" fill="#a9a296"/><rect x="190" y="240" width="340" height="830" rx="10" fill="#7a4d2b"/><rect x="225" y="290" width="270" height="300" rx="8" fill="#b7d4e4"/><rect x="225" y="640" width="270" height="380" rx="8" fill="#6a4124"/><rect x="450" y="600" width="50" height="70" rx="10" fill="#e6b53c"/><circle cx="475" cy="630" r="9" fill="#5a4410"/><rect x="250" y="390" width="220" height="80" rx="10" fill="#e0330a"/><text x="360" y="446" font-family="Arial" font-weight="bold" font-size="46" fill="#fff" text-anchor="middle">TUTUP</text>`,
  receipt: `<rect width="720" height="1280" fill="#7d6248"/><path d="M190 220h340v820l-34-30-34 30-34-30-34 30-34-30-34 30-34-30-34 30-34-30-34 30z" fill="#fff"/><text x="360" y="310" font-family="Arial" font-weight="bold" font-size="40" text-anchor="middle">TOKO MAKMUR</text>${[380, 440, 500, 560].map((y) => `<path d="M230 ${y}h160M440 ${y}h60" stroke="#666" stroke-width="12"/>`).join('')}<path d="M230 620h270" stroke="#222" stroke-width="5"/><text x="230" y="690" font-family="Arial" font-weight="bold" font-size="38">TOTAL</text><text x="500" y="690" font-family="Arial" font-weight="bold" font-size="38" text-anchor="end">80.000</text>`,
  transfer: `<rect width="720" height="1280" fill="#eef4ff"/><circle cx="360" cy="420" r="110" fill="#15803d"/><path d="M305 420l40 42 75-84" fill="none" stroke="#fff" stroke-width="24" stroke-linecap="round" stroke-linejoin="round"/><text x="360" y="630" font-family="Arial" font-weight="bold" font-size="46" text-anchor="middle">Transfer berhasil</text><text x="360" y="730" font-family="Arial" font-weight="bold" font-size="64" text-anchor="middle">Rp95.000</text><path d="M130 800h460M130 870h460M130 940h300" stroke="#b7c6e2" stroke-width="16"/>`,
  toast: `<rect width="720" height="720" fill="#ffe9d6"/><path d="M150 560V300q-60-120 80-140h260q140 20 80 140v260z" fill="#c9822f"/><path d="M185 525V300q-40-90 60-104h230q100 14 60 104v225z" fill="#f0c277"/><path d="M230 330q60-60 120 0t120 0v120q-60 60-120 0t-120 0z" fill="#6b3a18"/>`,
  cheese: `<rect width="720" height="720" fill="#fff2cf"/><path d="M150 560V300q-60-120 80-140h260q140 20 80 140v260z" fill="#c9822f"/><path d="M185 525V300q-40-90 60-104h230q100 14 60 104v225z" fill="#f0c277"/><path d="M220 300h280v170H220z" fill="#f8c524"/><circle cx="290" cy="350" r="20" fill="#e2a90d"/><circle cx="410" cy="420" r="26" fill="#e2a90d"/><circle cx="430" cy="335" r="13" fill="#e2a90d"/>`,
  milk: `<rect width="720" height="720" fill="#e3eefb"/><path d="M230 180h260l-30 400q-2 30-40 30H300q-38 0-40-30z" fill="#fff" stroke="#aac3e2" stroke-width="12"/><path d="M244 290h232l-22 285q-2 22-30 22H296q-28 0-30-22z" fill="#fbf3e2"/><path d="M300 130q-20-30 0-60M360 130q-20-30 0-60M420 130q-20-30 0-60" stroke="#aac3e2" stroke-width="12" fill="none" stroke-linecap="round"/>`,
};
export const svg = (k) => { const square = ['toast', 'cheese', 'milk'].includes(k); return `<svg xmlns="http://www.w3.org/2000/svg" width="720" height="${square ? 720 : 1280}" viewBox="0 0 720 ${square ? 720 : 1280}">${SCENES[k]}</svg>`; };

const PAGE_SETUP = (scenes) => {
  if (navigator.mediaDevices) {
    window.__scene = 'shelf';
    const imgs = {};
    navigator.mediaDevices.getUserMedia = async () => {
      const c = document.createElement('canvas');
      c.width = 720; c.height = 1280;
      const g = c.getContext('2d');
      const draw = () => {
        const k = window.__scene;
        imgs[k] ??= Object.assign(new Image(), { src: 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(scenes[k]) });
        if (imgs[k].complete && imgs[k].naturalWidth) g.drawImage(imgs[k], 0, 0, 720, 1280);
      };
      draw();
      setInterval(draw, 60);
      return c.captureStream(20);
    };
  }
  document.addEventListener('DOMContentLoaded', () => {
    const s = document.createElement('style');
    s.textContent = '.dev-banner,.toasts{display:none!important} *,*::before,*::after{animation-duration:0s!important;transition-duration:0s!important;caret-color:transparent!important}';
    document.head.append(s);
  });
};

let browser;
export async function open(user, { w = 360, h = 720, geo = SHOP } = {}) {
  browser ??= await chromium.launch({ channel: 'msedge' });
  const ctx = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 2, hasTouch: w < 700, isMobile: w < 700, userAgent: w < 700 ? PHONE_UA : undefined, locale: 'id-ID', timezoneId: 'Asia/Makassar', permissions: ['geolocation'], geolocation: geo, acceptDownloads: true });
  await ctx.addInitScript(PAGE_SETUP, Object.fromEntries(Object.keys(SCENES).map((k) => [k, svg(k)])));
  if (user) await ctx.addInitScript((u) => localStorage.setItem('vdos-dev-user', u), user);
  await ctx.route(/\/(api|v1)\//, async (route) => {
    const r = await route.fetch().catch(() => null);
    if (!r) return route.abort();
    if (!/json/.test(r.headers()['content-type'] || '')) return route.fulfill({ response: r });
    return route.fulfill({ response: r, body: rename(await r.text()) });
  });
  const p = await ctx.newPage();
  p.setDefaultTimeout(8000);
  // A tap just before may still be navigating ("ERR_ABORTED"): try once more.
  const go = p.goto.bind(p);
  p.goto = (u) => go(u).catch(async () => { await p.waitForTimeout(800); return go(u); });
  p.scene = (k) => p.evaluate((x) => { window.__scene = x; }, k);
  return p;
}
export const closeAll = () => browser?.close();

const RAW = path.join(process.env.GUIDE_TMP || path.join(here, 'tmp'), 'raw');
fs.rmSync(RAW, { recursive: true, force: true });
fs.mkdirSync(RAW, { recursive: true });
export const guides = [];
let cur = null;
let failed = 0;
const only = process.env.ONLY ? process.env.ONLY.split(',') : null;
export const problems = () => failed;

/** Runs one guide; a guide that fails is reported and left out of the file. */
export async function guide(meta, run) {
  cur = { audience: 'all', ...meta, steps: [] };
  try {
    await run();
    guides.push(cur);
    console.log('ok   ', meta.key, cur.steps.length);
  } catch (e) {
    failed += 1;
    console.log('GAGAL', meta.key, 'setelah langkah', cur.steps.length, '—', e.message.split('\n').slice(0, 3).join(' '));
    if (lastPage) await lastPage.screenshot({ path: path.join(RAW, `zz-${meta.key}.png`) }).catch(() => {});
  }
}
let lastPage = null;
/** One step: text, and (with a page) a screenshot with a ring around `mark`. */
export async function say(page, text, { mark, tip, top = false } = {}) {
  const n = cur.steps.length + 1;
  let photo = null;
  let focus = 0;
  if (page) {
    lastPage = page;
    await page.waitForTimeout(350);
    const marks = (Array.isArray(mark) ? mark : [mark]).filter(Boolean);
    if (marks.length) { await marks[0].waitFor(); await marks[0].evaluate((e) => e.scrollIntoView({ block: 'center' })); }
    if (top) await page.evaluate(() => scrollTo(0, 0));
    await page.waitForLoadState('load').catch(() => {});
    await page.waitForTimeout(150);
    const boxes = [];
    for (const m of marks) { const b = await m.boundingBox(); if (b) boxes.push(b); }
    // Where the interesting part is (percent from the top); without a ring: the open panel, or the top.
    const high = page.viewportSize().height;
    focus = boxes.length ? Math.round(Math.max(0, Math.min(1, boxes.reduce((a, b) => a + b.y + b.height / 2, 0) / boxes.length / high)) * 100) : await page.getByRole('dialog').count() ? 70 : 0;
    await page.evaluate((list) => {
      for (const b of list) {
        const d = document.createElement('div');
        d.className = '__ring';
        const pad = 5;
        d.style.cssText = `position:fixed;z-index:99999;pointer-events:none;left:${Math.max(3, b.x - pad)}px;top:${Math.max(3, b.y - pad)}px;width:${Math.min(innerWidth - 6, b.width + pad * 2)}px;height:${b.height + pad * 2}px;border:4px solid #0b63ff;border-radius:14px;box-shadow:0 0 0 2px #fff, inset 0 0 0 1px #fff, 0 0 16px rgb(11 99 255 / .55)`;
        document.body.append(d);
        const hand = document.createElement('div');
        hand.className = '__ring';
        const hx = Math.min(innerWidth - 40, b.x + Math.min(b.width * 0.72, b.width - 12));
        const hy = Math.min(innerHeight - 42, b.y + b.height - 6);
        hand.style.cssText = `position:fixed;z-index:99999;pointer-events:none;left:${hx}px;top:${hy}px;font:34px/1 "Segoe UI Emoji"`;
        hand.textContent = '👆';
        document.body.append(hand);
      }
    }, boxes);
    const name = `${cur.key}-${n}`;
    await page.screenshot({ path: path.join(RAW, name + '.png') });
    await page.evaluate(() => document.querySelectorAll('.__ring').forEach((x) => x.remove()));
    photo = 'b:' + name;
  }
  cur.steps.push({ text, tip: tip || null, photo, ...(photo ? { focus } : {}) });
}
export const wanted = (key) => !only || only.some((x) => key.startsWith(x));
export const btn = (p, name, o = {}) => p.getByRole('button', { name, ...o }).last();

/** Writes database/guides.json in the given order (webp pictures are made by guides-images.py). */
export function write(order) {
  const rank = (g) => { const i = order.indexOf(g.key); return i < 0 ? 999 : i; };
  guides.sort((a, b) => rank(a) - rank(b));
  const missing = order.filter((k) => !guides.some((g) => g.key === k));
  if (missing.length) console.log('BELUM ADA:', missing.join(', '));
  fs.writeFileSync(path.join(path.dirname(RAW), 'guides.json'), JSON.stringify({ guides }, null, 1) + '\n');
  console.log(guides.length, 'panduan,', guides.reduce((a, g) => a + g.steps.length, 0), 'langkah,', failed, 'gagal');
}
