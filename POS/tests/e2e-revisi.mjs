// Browser test of the 2026-11-08 revision (local dev servers, DEV_AUTH). Run after e2e-seed.mjs and e2e-flow.mjs:
//   node tests/e2e-revisi.mjs [screenshotDir]
//
// 1. Loading without flashing: the first load of the cashier, Backoffice and Inventory is recorded frame by
//    frame (MutationObserver) — no empty screen, no text that changes back and forth, no part that appears,
//    disappears and appears again; a slow menu shows a skeleton of the same layout.
// 2. Manual transaction with a TRANSACTION DATE (yesterday) → reports on that date, not today, no shift.
// 3. Cash categories: Admin manages them in Backoffice; the cashier cannot.
// 4. Cash report and shift detail (income/expense/deposit, category, note, who, when).
// 5. Reset Stok in Inventory: confirmation, before → after, history kept, POS availability updated at once.
// 6. Layout audit (360 px and 1366 px) of the new pages: no sideways scrolling.
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const here = path.dirname(fileURLToPath(import.meta.url));
const from = process.env.PLAYWRIGHT_FROM || path.resolve(here, '../../Portal Login');
const { chromium } = createRequire(path.join(from, 'package.json'))('playwright-core');
const INV = process.env.INV_URL || 'http://127.0.0.1:8091/';
const POS = process.env.POS_URL || 'http://127.0.0.1:8092/';
const SHOTS = process.argv[2] || path.join(here, 'e2e-shots');
mkdirSync(SHOTS, { recursive: true });

let pass = 0;
let fail = 0;
const results = [];
const check = (ok, label, detail = '') => { results.push(`${ok ? 'PASS' : 'FAIL'}  ${label}${detail && !ok ? '  — ' + detail : ''}`); ok ? pass++ : fail++; };
async function api(base, user, method, p, body) {
  const r = await fetch(base + 'api/' + p, { method, headers: { 'X-Dev-User': user, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
  return (await r.json()).data;
}
const stockOf = async (name) => (await api(INV, 'owner', 'GET', 'stock')).find((s) => s.name === name);
const tz = 'Asia/Makassar';
const localDay = (offset = 0) => new Date(Date.now() + offset * 86400000).toLocaleDateString('en-CA', { timeZone: tz });

const browser = await chromium.launch({ channel: process.env.E2E_BROWSER_CHANNEL || 'msedge', headless: true });
const errors = [];
async function open(base, user, viewport, record = false) {
  const ctx = await browser.newContext({ viewport, hasTouch: viewport.width < 900, locale: 'id-ID' });
  await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); localStorage.setItem('vdos-vkb', 'off'); }, user);
  if (record) {
    // Records what the user sees in #app after every DOM change (deduplicated).
    await ctx.addInitScript(() => {
      window.__frames = [];
      const sig = () => {
        const app = document.getElementById('app');
        if (!app) return null;
        const first = app.firstElementChild;
        const text = (app.innerText || '').replace(/\s+/g, ' ').trim();
        return [
          app.childElementCount === 0 ? 'EMPTY' : first ? first.className.split(' ')[0] || first.tagName : '?',
          document.querySelector('.kasir-top') ? 'header' : '',
          document.querySelector('.pcard.sk, .loading-fade') ? 'skeleton' : '',
          document.querySelector('.pcard:not(.sk)') ? 'cards' : '',
          /Memeriksa akses/.test(text) ? 'TEXT-memeriksa' : '',
          /Belum ada produk/.test(text) ? 'TEXT-belum-ada-produk' : '',
        ].join('|');
      };
      const push = () => { const s = sig(); if (s && window.__frames[window.__frames.length - 1] !== s) window.__frames.push(s); };
      new MutationObserver(push).observe(document, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['class'] });
      document.addEventListener('DOMContentLoaded', push);
    });
  }
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(`${user}@${base}: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of (409|422)/.test(m.text())) errors.push(`${user}@${base}: ${m.text()}`); });
  return { ctx, page };
}
const phone = { width: 360, height: 740 };
const desk = { width: 1366, height: 768 };
const shot = (page, name) => page.screenshot({ path: path.join(SHOTS, name + '.png'), fullPage: true });

async function layoutProblems(page) {
  return page.evaluate(() => {
    const vw = document.documentElement.clientWidth;
    const out = [];
    const name = (el) => el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '') + ' "' + (el.textContent || '').trim().slice(0, 30) + '"';
    if (document.documentElement.scrollWidth > vw + 1) out.push('halaman lebih lebar dari layar: ' + document.documentElement.scrollWidth + ' > ' + vw);
    for (const el of document.querySelectorAll('body *')) {
      const cs = getComputedStyle(el);
      if (cs.display === 'none' || cs.visibility === 'hidden' || el.closest('.print-frame, .sr-only, .dev-banner')) continue;
      const r = el.getBoundingClientRect();
      if (r.width < 1 || r.height < 1) continue;
      if (r.right > vw + 1.5 || r.left < -1.5) out.push('keluar layar: ' + name(el) + ` (${Math.round(r.left)}–${Math.round(r.right)})`);
      if ((cs.overflowX === 'auto' || cs.overflowX === 'scroll') && el.scrollWidth > el.clientWidth + 1) out.push('scroll samping: ' + name(el));
    }
    for (const el of document.querySelectorAll('.qty-u, .mv .q, .mv .b, .amount, .badge')) {
      const lines = new Set([...el.getClientRects()].map((r) => Math.round(r.top)));
      if (lines.size > 1) out.push('terpotong 2 baris: ' + name(el));
    }
    return [...new Set(out)].slice(0, 8);
  });
}
async function audit(base, user, viewport, routes, tag) {
  const s = await open(base, user, viewport);
  for (const r of routes) {
    await s.page.goto(base + r);
    await s.page.waitForLoadState('networkidle');
    await s.page.waitForTimeout(400);
    const probs = await layoutProblems(s.page);
    check(probs.length === 0, `Tata letak ${tag} ${viewport.width}px ${user} ${r}`, probs.join(' | '));
    if (viewport.width < 500) await shot(s.page, `revisi-audit-${tag}-${user}-${r.replace(/[#/?=&]+/g, '_')}`);
  }
  await s.ctx.close();
}
/** No empty frame after content appeared; no state that appears, disappears and appears again. */
function flashProblems(frames) {
  const out = [];
  const seen = new Set();
  let prev = null;
  for (const f of frames) {
    const kind = f.split('|')[0];
    if (kind === 'EMPTY' && seen.size) out.push('layar kosong sesaat');
    if (f.includes('TEXT-memeriksa')) out.push('teks loading berganti ("Memeriksa akses")');
    if (f.includes('TEXT-belum-ada-produk')) out.push('sekilas "Belum ada produk"');
    if (seen.has(kind) && prev !== kind) out.push('muncul lagi setelah hilang: ' + kind);
    if (kind !== 'EMPTY') seen.add(kind);
    prev = kind;
  }
  return [...new Set(out)];
}

try {
  // =================================================================== 1. loading without flashing
  {
    const k = await open(POS, 'staff', desk, true);
    await k.page.route('**/api/menu', async (route) => { await new Promise((r) => setTimeout(r, 900)); await route.continue(); });
    await k.page.goto(POS + '#/kasir', { waitUntil: 'commit' });
    await k.page.locator('.pcard.sk').first().waitFor();
    check(await k.page.locator('.kasir-top').isVisible() && await k.page.locator('.pcard.sk').count() >= 6, 'Kasir: menu lambat → kerangka (skeleton) dengan tata letak yang sama + header asli');
    await shot(k.page, 'revisi-01-kasir-skeleton');
    await k.page.locator('.pcard:not(.sk)').first().waitFor();
    await k.page.waitForTimeout(500);
    const frames = await k.page.evaluate(() => window.__frames);
    const probs = flashProblems(frames);
    check(probs.length === 0, 'Kasir: dari layar muat → kerangka → menu tanpa kedip/layar kosong/elemen muncul-hilang', probs.join(', ') + ' :: ' + frames.join(' > '));
    check(frames.filter((f) => f.includes('header')).length >= 1 && !frames.some((f, i) => i > 0 && frames[i - 1].includes('header') && !f.includes('header') && f.split('|')[0] === 'kasir'), 'Kasir: header tidak hilang-muncul selama memuat');
    await k.ctx.close();

    const r = await open(POS, 'staff', desk, true);
    await r.page.goto(POS);
    await r.page.locator('.pcard:not(.sk)').first().waitFor();
    await r.page.waitForTimeout(400);
    const f2 = await r.page.evaluate(() => window.__frames);
    check(flashProblems(f2).length === 0 && r.page.url().endsWith('#/kasir'), 'Alamat utama (tanpa #) langsung ke kasir tanpa layar kosong', flashProblems(f2).join(', ') + ' :: ' + f2.join(' > '));
    await r.ctx.close();

    const b = await open(POS, 'owner', phone, true);
    await b.page.goto(POS + '#/bo');
    await b.page.locator('.card.stat', { hasText: 'Penjualan' }).first().waitFor();
    await b.page.waitForTimeout(400);
    const f3 = await b.page.evaluate(() => window.__frames);
    check(flashProblems(f3).length === 0, 'Backoffice: memuat dashboard tanpa kedip', flashProblems(f3).join(', ') + ' :: ' + f3.join(' > '));
    await b.ctx.close();

    const i = await open(INV, 'owner', phone, true);
    await i.page.goto(INV + '#/');
    await i.page.locator('.content').waitFor();
    await i.page.waitForTimeout(600);
    const f4 = await i.page.evaluate(() => window.__frames);
    check(flashProblems(f4).length === 0, 'Inventory: memuat ringkasan tanpa kedip', flashProblems(f4).join(', ') + ' :: ' + f4.join(' > '));
    await i.ctx.close();
  }

  // =================================================================== 2. manual transaction with a transaction date
  const yesterday = localDay(-1);
  const today = localDay(0);
  const shiftBefore = await api(POS, 'owner', 'GET', 'shifts/current');
  const m = await open(POS, 'owner', phone);
  await m.page.goto(POS + '#/bo/manual');
  const dateInput = m.page.getByLabel('Tanggal (wajib)');
  await dateInput.waitFor();
  check(await dateInput.inputValue() === today, 'Transaksi manual: tanggal terisi hari ini secara default', await dateInput.inputValue());
  await m.page.locator('.list-item', { hasText: 'Susu Hangat' }).click();
  await dateInput.fill(localDay(1));
  check(await m.page.getByRole('button', { name: 'Bayar & simpan' }).isDisabled(), 'Tanggal di masa depan → tidak bisa disimpan');
  await dateInput.fill(yesterday);
  await m.page.getByLabel('Jam (opsional)').fill('16:30');
  check(await m.page.getByText(/bukan penjualan hari ini/).isVisible(), 'Tanggal kemarin → keterangan "tercatat pada tanggal itu, bukan hari ini"');
  await shot(m.page, 'revisi-02-manual-date');
  await m.page.getByRole('button', { name: 'Bayar & simpan' }).click();
  await m.page.locator('.method-grid').getByRole('radio', { name: /Tunai/ }).click().catch(() => {});
  await m.page.getByRole('button', { name: /Bayar Tunai/ }).click();
  await m.page.getByText('Transaksi tersimpan').waitFor();
  check(await m.page.getByText(/Tanggal transaksi:/).isVisible(), 'Transaksi manual tersimpan; tanggal transaksi ditampilkan');
  await shot(m.page, 'revisi-03-manual-done');
  await m.ctx.close();
  const listY = await api(POS, 'owner', 'GET', `transactions?from=${yesterday}&to=${yesterday}&channel=manual`);
  const listT = await api(POS, 'owner', 'GET', `transactions?from=${today}&to=${today}&channel=manual`);
  const manualTx = listY.items[0];
  const expUtc = new Date(new Date(`${yesterday}T16:30:00+08:00`).getTime()).toISOString().replace('T', ' ').slice(0, 19);
  check(manualTx && manualTx.created_at === expUtc && !listT.items.some((t) => t.id === manualTx.id), 'Transaksi manual masuk ke tanggal kemarin 16:30, tidak ke hari ini', JSON.stringify(manualTx && manualTx.created_at) + ' vs ' + expUtc);
  const repY = await api(POS, 'owner', 'GET', `admin/reports/sales?from=${yesterday}&to=${yesterday}`);
  check(repY.transactions >= 1 && Number(repY.net) >= Number(manualTx.total), 'Laporan penjualan tanggal kemarin memuat transaksi manual');
  const shiftAfter = await api(POS, 'owner', 'GET', 'shifts/current');
  check(JSON.stringify(shiftBefore.shift?.expected_cash ?? null) === JSON.stringify(shiftAfter.shift?.expected_cash ?? null), 'Transaksi manual tidak mengubah kas shift yang terbuka');

  // =================================================================== 3. cash categories (Admin) — cashier cannot
  const catName = 'Beli es batu ' + String(Date.now()).slice(-5);
  for (const c of await api(POS, 'owner', 'GET', 'admin/cash-categories')) if (!c.is_active) await api(POS, 'owner', 'PUT', 'admin/cash-categories/' + c.id, { is_active: true });
  const ad = await open(POS, 'admin', phone);
  await ad.page.goto(POS + '#/bo/kas-kategori');
  await ad.page.getByRole('heading', { name: 'Kategori Kas' }).waitFor();
  const expenseCard = ad.page.locator('section.card', { has: ad.page.getByRole('heading', { name: 'Pengeluaran' }) });
  await expenseCard.getByRole('button', { name: 'Tambah' }).click();
  await ad.page.locator('.sheet').getByLabel('Nama kategori').fill(catName);
  await ad.page.locator('.sheet-foot').getByRole('button', { name: 'Simpan' }).click();
  await expenseCard.locator('.list-item', { hasText: catName }).waitFor();
  check(true, 'Admin menambah kategori pengeluaran "Beli es batu"');
  await expenseCard.locator('.list-item', { hasText: 'Pengeluaran lainnya' }).locator('input[type=checkbox]').click();
  await ad.page.getByText(/Pengeluaran lainnya dinonaktifkan/).waitFor();
  const staffCats = await api(POS, 'staff', 'GET', 'cash-categories');
  check(staffCats.some((c) => c.name === catName) && !staffCats.some((c) => c.name === 'Pengeluaran lainnya'), 'Kasir hanya melihat kategori aktif (baru muncul, nonaktif hilang)');
  await shot(ad.page, 'revisi-04-cash-categories');
  await expenseCard.locator('.list-item', { hasText: 'Biaya kurir' }).getByRole('button', { name: /Ubah Biaya kurir/ }).click();
  check(!(await ad.page.locator('.sheet').getByRole('button', { name: /Hapus kategori/ }).count()), 'Kategori yang sudah dipakai tidak menampilkan tombol hapus');
  await ad.page.keyboard.press('Escape');
  // switch it on again (a toast or the bottom bar may cover the row on a small phone: press it directly)
  await expenseCard.locator('.list-item', { hasText: 'Pengeluaran lainnya' }).locator('input[type=checkbox]').dispatchEvent('click');
  await ad.page.getByText(/Pengeluaran lainnya aktif/).waitFor();

  // =================================================================== 4. cash report + shift detail
  await ad.page.goto(POS + '#/bo/laporan?tab=kas');
  await ad.page.locator('.stat', { hasText: 'Pengeluaran tunai' }).waitFor();
  check(await ad.page.locator('.list-item', { hasText: 'Pengeluaran · Biaya kurir' }).first().isVisible(), 'Laporan kas: rincian pengeluaran Biaya kurir (dari kasir) tampil');
  await shot(ad.page, 'revisi-05-cash-report');
  await ad.page.goto(POS + '#/bo/shift');
  await ad.page.locator('.list-item').first().click();
  await ad.page.locator('.sheet').getByText('Saldo kas akhir', { exact: true }).waitFor();
  check(await ad.page.locator('.sheet').getByText('Pengeluaran · Biaya kurir').first().isVisible() && await ad.page.locator('.sheet').getByText(/QRIS dan metode non-tunai tidak masuk laci/).isVisible(), 'Detail shift: saldo kas akhir, rumus, dan riwayat kas per kategori');
  await shot(ad.page, 'revisi-06-shift-detail');
  await ad.ctx.close();
  const st = await open(POS, 'staff', phone);
  await st.page.goto(POS + '#/bo/kas-kategori');
  await st.page.getByPlaceholder('Cari produk…').waitFor();
  check(new URL(st.page.url()).hash === '#/kasir' && !(await st.page.getByRole('link', { name: /Backoffice|Dashboard/ }).count()), 'Kasir tidak dapat membuka backoffice: kembali ke layar kasir, tanpa tombol Dashboard');
  await st.ctx.close();

  // =================================================================== 5. Reset Stok (Inventory)
  const bengBefore = await stockOf('Beng Beng');
  const mvBefore = (await api(INV, 'owner', 'GET', `stock/${bengBefore.id}/movements`)).total;
  const purchasesBefore = (await api(INV, 'owner', 'GET', 'purchases')).total;
  const rs = await open(INV, 'admin', phone);
  await rs.page.goto(INV + '#/penyesuaian?tab=reset');
  const row = rs.page.locator('.rs-row', { hasText: 'Beng Beng' });
  await row.locator('input[type=checkbox]').click();
  const target = String(Number(bengBefore.on_hand) + 12);
  await row.getByLabel('Stok baru Beng Beng').fill(target);
  await shot(rs.page, 'revisi-07-reset-stock');
  await rs.page.getByRole('button', { name: /Reset stok…/ }).click();
  const sheet = rs.page.locator('.sheet', { hasText: 'Konfirmasi reset stok' });
  check(await sheet.locator('.mv', { hasText: 'Beng Beng' }).getByText(new RegExp(String(bengBefore.on_hand).replace('.', ',') + '\\s*→\\s*' + target)).isVisible(), 'Reset stok: konfirmasi menampilkan stok sebelum → sesudah');
  check(await sheet.getByRole('button', { name: 'Ya, reset stok' }).isDisabled(), 'Reset stok: tombol terkunci sebelum mengetik RESET');
  await sheet.getByPlaceholder('RESET').fill('RESET');
  await shot(rs.page, 'revisi-08-reset-confirm');
  await sheet.getByRole('button', { name: 'Ya, reset stok' }).click();
  await rs.page.getByText(/Reset stok selesai/).waitFor();
  check(String((await stockOf('Beng Beng')).on_hand) === target, 'Stok Beng Beng menjadi stok fisik yang diisi (' + target + ')');
  await rs.page.locator('.mv', { hasText: 'Beng Beng · Reset stok' }).first().waitFor();
  check(await rs.page.locator('.mv', { hasText: 'Beng Beng · Reset stok' }).first().getByText(/Admin/).isVisible(), 'Riwayat: "Reset stok" dengan sebelum → sesudah, waktu, dan pengguna');
  await shot(rs.page, 'revisi-09-reset-history');
  await rs.page.goto(INV + '#/stok/' + bengBefore.id);
  await rs.page.locator('.mv', { hasText: 'Reset stok (+)' }).first().waitFor();
  check(true, 'Kartu stok bahan menandai baris "Reset stok (+)"');
  await rs.ctx.close();
  const mvAfter = (await api(INV, 'owner', 'GET', `stock/${bengBefore.id}/movements`)).total;
  check(mvAfter === mvBefore + 1 && (await api(INV, 'owner', 'GET', 'purchases')).total === purchasesBefore, 'Reset stok tidak menghapus riwayat (pergerakan +1, pembelian tetap)');
  check((await api(INV, 'owner', 'GET', 'reports/consistency')).mismatches.length === 0, 'Setelah reset stok: ledger tetap konsisten');
  const menu = await api(POS, 'staff', 'GET', 'menu');
  check(menu.products.find((p) => p.name === 'Roti Bakar Beng Beng').available === true, 'POS langsung menganggap "Roti Bakar Beng Beng" tersedia setelah reset stok');
  const sr = await open(INV, 'staff', phone);
  await sr.page.goto(INV + '#/penyesuaian?tab=reset');
  await sr.page.getByText('Halaman ini tidak tersedia untuk Anda').waitFor();
  check(true, 'Staff tidak dapat membuka Stok Opname / Reset stok');
  await sr.ctx.close();

  // =================================================================== 6. layout audit of the new pages
  for (const vp of [phone, desk]) {
    await audit(POS, 'owner', vp, ['#/bo/kas-kategori', '#/bo/laporan?tab=kas', '#/bo/manual', '#/bo/shift'], 'pos');
    await audit(INV, 'owner', vp, ['#/penyesuaian?tab=reset', '#/penyesuaian?tab=riwayat'], 'inv');
  }
  const k = await open(POS, 'staff', phone);
  await k.page.goto(POS + '#/kasir');
  await k.page.locator('.pcard:not(.sk)').first().waitFor();
  // The DEV banner (local test mode only) covers the header on a phone: press the button directly.
  await k.page.getByRole('button', { name: 'Menu' }).dispatchEvent('click');
  let probs = await layoutProblems(k.page);
  check(probs.length === 0, 'Tata letak 360px: menu kasir + ringkasan kas shift', probs.join(' | '));
  await shot(k.page, 'revisi-10-phone-shift-menu');
  await k.page.getByRole('button', { name: 'Kas masuk / keluar' }).click();
  await k.page.locator('.cat-grid .cat').first().waitFor();
  probs = await layoutProblems(k.page);
  check(probs.length === 0, 'Tata letak 360px: form kas masuk/keluar', probs.join(' | '));
  await shot(k.page, 'revisi-11-phone-cash-entry');
  await k.page.keyboard.press('Escape');
  await k.page.locator('.pcard', { hasText: 'Roti Bakar Cokelat' }).click();
  await k.page.getByRole('button', { name: /^Large/ }).click();
  await k.page.getByRole('button', { name: /^Saus Cokelat/ }).click();
  await k.page.locator('.sheet-foot .stepper .val').click();
  for (const d of '999'.split('')) await k.page.locator('.sheet .keypad').last().getByRole('button', { name: d, exact: true }).click();
  await k.page.getByRole('button', { name: 'Simpan', exact: true }).click();
  await k.page.locator('.sheet .shortage').waitFor();
  probs = await layoutProblems(k.page);
  check(probs.length === 0, 'Tata letak 360px: pesan stok bahan tidak mencukupi', probs.join(' | '));
  await shot(k.page, 'revisi-12-phone-shortage');
  await k.ctx.close();
} catch (e) {
  check(false, 'Langkah E2E gagal', e.message.split('\n').slice(0, 4).join(' '));
  for (const c of browser.contexts()) for (const p of c.pages()) await p.screenshot({ path: path.join(SHOTS, 'zz-failure-' + Date.now() + '.png') }).catch(() => {});
} finally {
  await browser.close();
}
check(errors.length === 0, 'Tidak ada error JavaScript di browser', errors.slice(0, 3).join(' | '));
console.log(results.join('\n'));
console.log(`\n${pass} PASS, ${fail} FAIL`);
process.exit(fail ? 1 : 0);
