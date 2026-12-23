// Browser test of the revised flows + a layout audit of EVERY page (local dev servers, DEV_AUTH).
//   node tests/e2e-seed.mjs && node tests/e2e-ui.mjs [screenshotDir]
//
// Flows: Request Order → Input Pembelian → stock · Staff path · stok opname (actual count) ·
// payment methods added by the Owner appear at the cashier · order type · no customer/note fields ·
// Reset Data. Layout audit (phone 360 px and desktop 1366 px, every role): no horizontal page
// scroll, no element sticking out of the screen, no sideways-scrolling box, and every
// "number + unit" stays on one line.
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

const browser = await chromium.launch({ channel: process.env.E2E_BROWSER_CHANNEL || 'msedge', headless: true });
const errors = [];
async function open(base, user, viewport) {
  const ctx = await browser.newContext({ viewport, hasTouch: viewport.width < 900, locale: 'id-ID' });
  await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); localStorage.setItem('vdos-vkb', 'off'); }, user);
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(`${user}@${base}: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error' && !/status of (409|422)/.test(m.text())) errors.push(`${user}@${base}: ${m.text()}`); });
  return { ctx, page };
}
const phone = { width: 360, height: 740 };
const desk = { width: 1366, height: 768 };
const shot = (page, name) => page.screenshot({ path: path.join(SHOTS, name + '.png'), fullPage: true });

/** Everything that would force or hide sideways scrolling, and numbers split from their unit. */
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
    await s.page.waitForTimeout(150);
    await s.page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {}); // the receipt preview is an iframe that never reports idle
    await s.page.waitForTimeout(250);
    const probs = await layoutProblems(s.page);
    check(probs.length === 0, `Tata letak ${tag} ${viewport.width}px ${user} ${r}`, probs.join(' | '));
    if (viewport.width < 500) await shot(s.page, `audit-${tag}-${user}-${r.replace(/[#/?=&]+/g, '_')}`);
  }
  await s.ctx.close();
}

try {
  // =================================================================== 1. Request Order → Input Pembelian → stock (Owner, phone)
  const rotiBefore = await stockOf('Roti tawar');
  const own = await open(INV, 'owner', phone);
  await own.page.goto(INV + '#/ro/baru');
  await own.page.evaluate(() => localStorage.removeItem('vdos-ro-draft'));
  await own.page.reload();
  await own.page.getByText('Belum menambah stok').waitFor();
  await own.page.getByRole('button', { name: /Pilih supplier/ }).click();
  await own.page.getByRole('button', { name: /Toko Makmur/ }).click();
  await own.page.getByRole('button', { name: 'Tambah bahan' }).click();
  await own.page.getByRole('button', { name: /^Roti tawar/ }).click();
  let l1 = own.page.locator('.line-card').nth(0);
  await l1.locator('select').selectOption({ label: 'Pack isi 20' });
  await l1.getByLabel(/Jumlah Roti tawar/).fill('3');
  await l1.locator('input[inputmode=numeric]').fill('50000');
  await own.page.getByRole('button', { name: 'Tambah bahan' }).click();
  await own.page.getByRole('button', { name: /^Keju/ }).click();
  const l2 = own.page.locator('.line-card').nth(1);
  await l2.getByLabel(/Jumlah Keju/).fill('500');
  await l2.locator('input[inputmode=numeric]').fill('90');
  check(await own.page.locator('.sticky-foot').getByText('Rp195.000').isVisible(), 'Request Order: estimasi total dihitung otomatis (3×50.000 + 500×90)');
  await shot(own.page, '10-ro-form');
  await own.page.getByRole('button', { name: 'Simpan Request Order' }).click();
  await own.page.waitForURL(/#\/ro\/\d+$/);
  const roId = own.page.url().match(/ro\/(\d+)/)[1];
  await own.page.getByText('Menunggu konfirmasi').first().waitFor();
  check(Number((await stockOf('Roti tawar')).on_hand) === Number(rotiBefore.on_hand), 'Request Order tersimpan tanpa mengubah stok');
  await shot(own.page, '11-ro-detail');
  await own.page.getByRole('link', { name: 'Konfirmasi jadi pembelian' }).click();
  await own.page.waitForURL(/#\/beli\/baru\?ro=/);
  await own.page.getByText(/Dari Request Order RO-/).waitFor();
  l1 = own.page.locator('.line-card').nth(0);
  check(await l1.getByLabel(/Jumlah Roti tawar/).inputValue() === '3', 'Input Pembelian terisi otomatis dari Request Order');
  await l1.getByLabel(/Jumlah Roti tawar/).fill('2');
  await l1.locator('input[inputmode=numeric]').fill('48000');
  check(await l1.locator('.plan.diff').isVisible(), 'Perbedaan rencana vs aktual ditandai pada baris');
  await own.page.locator('.line-card').nth(1).getByRole('button', { name: /Hapus Keju/ }).click();
  check(await own.page.getByText(/Tidak dibeli \(ada di rencana\): Keju/).isVisible(), 'Bahan rencana yang tidak dibeli ditampilkan');
  await shot(own.page, '12-purchase-from-ro');
  await own.page.getByRole('button', { name: 'Simpan & masukkan ke stok' }).click();
  await own.page.waitForURL(/#\/beli\/\d+$/);
  await own.page.getByText('Diterima Lengkap').first().waitFor();
  const rotiAfter = await stockOf('Roti tawar');
  check(Number(rotiAfter.on_hand) === Number(rotiBefore.on_hand) + 40, 'Stok bertambah sesuai jumlah aktual (2 pack = 40 pcs)', `${rotiBefore.on_hand} → ${rotiAfter.on_hand}`);
  check(await own.page.getByText('Rencana vs aktual').isVisible(), 'Detail pembelian menampilkan perbandingan rencana vs aktual');
  await shot(own.page, '13-purchase-plan-compare');
  await own.page.goto(INV + '#/ro/' + roId);
  await own.page.locator('.badge', { hasText: 'Sudah diproses' }).waitFor();
  check(await own.page.locator('a.list-item', { hasText: /Pembelian PB-/ }).isVisible(), 'Request Order menjadi "Sudah diproses" dan tertaut ke pembelian');
  await own.ctx.close();

  // =================================================================== 2. Staff: plan → purchase sent to Admin
  const st = await open(INV, 'staff', phone);
  await st.page.goto(INV + '#/beli/baru');
  await st.page.evaluate(() => localStorage.removeItem('vdos-purchase-draft'));
  await st.page.reload();
  await st.page.getByRole('button', { name: 'Kirim ke Admin' }).waitFor();
  check(await st.page.getByRole('button', { name: 'Kirim ke Admin' }).isVisible() && !(await st.page.getByRole('button', { name: /masukkan ke stok/ }).count()), 'Staff: tombol "Kirim ke Admin" (tidak bisa langsung masuk stok)');
  check(!(await st.page.getByRole('link', { name: 'Stok Opname' }).count()), 'Staff: menu Stok Opname tidak tampil');
  await st.ctx.close();

  // =================================================================== 3. Stok opname: current → actual → difference (Admin, phone)
  const meses = await stockOf('Meses');
  const ad = await open(INV, 'admin', phone);
  await ad.page.goto(INV + '#/penyesuaian');
  await ad.page.getByLabel('Stok aktual Meses').fill('300');
  const row = ad.page.locator('.op-row', { hasText: 'Meses' });
  check(await row.locator('.df').innerText() === '−50g' || (await row.locator('.df').innerText()).replace(/\s/g, '') === '−50g', 'Stok opname: selisih tampil otomatis sebelum disimpan (350 → 300 = −50 g)', await row.locator('.df').innerText());
  await shot(ad.page, '14-opname');
  await ad.page.getByRole('button', { name: 'Simpan stok opname' }).click();
  await ad.page.getByRole('button', { name: 'Ya, simpan' }).click();
  await ad.page.getByText(/Stok opname disimpan/).waitFor();
  check(Number((await stockOf('Meses')).on_hand) === 300, 'Stok menjadi stok aktual (300 g)', String((await stockOf('Meses')).on_hand));
  await ad.page.locator('.mv', { hasText: 'Meses' }).first().waitFor();
  check(await ad.page.locator('.mv', { hasText: 'Meses' }).first().getByText(/350\s*→\s*300/).isVisible(), 'Riwayat: stok sebelum → sesudah, selisih, dan pengguna tercatat');
  await shot(ad.page, '15-opname-history');
  // single item from the stock page
  await ad.page.goto(INV + '#/stok/' + meses.id);
  await ad.page.getByRole('button', { name: 'Sesuaikan stok' }).click();
  check(!(await ad.page.getByRole('tab', { name: /Tambah|Kurangi|Hitung ulang/ }).count()), 'Sesuaikan stok: tidak ada lagi pilihan Hitung ulang / Tambah / Kurangi');
  await ad.page.getByLabel(/Stok aktual/).fill('320');
  check(await ad.page.locator('.sheet .stat', { hasText: 'Selisih' }).getByText(/\+20/).isVisible(), 'Sesuaikan stok: selisih +20 tampil sebelum disimpan');
  await shot(ad.page, '16-adjust-sheet');
  await ad.page.locator('.sheet-foot').getByRole('button', { name: 'Simpan' }).click();
  await ad.page.getByText(/Stok Meses disimpan/).waitFor();
  check(Number((await stockOf('Meses')).on_hand) === 320, 'Penyesuaian satu bahan tersimpan (320 g)');
  await ad.ctx.close();

  // =================================================================== 4. Payment methods (Owner) → cashier
  const bo = await open(POS, 'owner', phone);
  await bo.page.goto(POS + '#/bo/pembayaran');
  await bo.page.getByRole('button', { name: 'Metode' }).click();
  await bo.page.locator('.sheet').getByLabel('Nama').fill('Transfer Bank');
  await bo.page.locator('.sheet').getByRole('textbox').nth(1).fill('BCA 1234567 a.n. Van Damik');
  await bo.page.locator('.sheet-foot').getByRole('button', { name: 'Simpan' }).click();
  await bo.page.locator('.list-item', { hasText: 'Transfer Bank' }).waitFor();
  check(true, 'Owner menambah metode pembayaran "Transfer Bank"');
  await shot(bo.page, '17-payment-methods');
  await bo.page.goto(POS + '#/bo/pengaturan');
  check(!(await bo.page.getByText(/Nominal cepat tunai/i).count()) && !(await bo.page.getByText(/tahan stok QRIS/i).count()), 'Pengaturan: opsi teknis (nominal cepat tunai, batas waktu QRIS) tidak ditampilkan');
  await shot(bo.page, '18-pos-settings');
  await bo.ctx.close();

  const kasir = await open(POS, 'staff', desk);
  await kasir.page.goto(POS + '#/kasir');
  await kasir.page.evaluate(() => { localStorage.removeItem('vdos-pos-cart'); localStorage.removeItem('vdos-pos-order-type'); });
  await kasir.page.reload();
  await kasir.page.locator('.pcard').first().waitFor();
  await kasir.page.waitForTimeout(300);
  const openShift = kasir.page.locator('.full-overlay').getByRole('button', { name: 'Buka shift' });
  if (await openShift.count()) {
    await openShift.click();
    for (const k of ['5', '0', '000']) await kasir.page.locator('.keypad').getByRole('button', { name: k, exact: true }).click();
    await kasir.page.getByRole('button', { name: 'Simpan' }).click();
    await kasir.page.getByText(/Shift SHF-/).first().waitFor();
  }
  await kasir.page.locator('.kasir-tools .chip', { hasText: 'Semua' }).click();
  await kasir.page.locator('.pcard', { hasText: 'Susu Hangat' }).click();
  check(!(await kasir.page.getByText(/Nama pelanggan|Catatan pesanan/).count()), 'Kasir: kolom Pelanggan dan Catatan sudah tidak ada');
  const types = kasir.page.locator('.cart-panel .order-type button');
  check(await types.count() === 3 && (await types.allInnerTexts()).join('|') === 'Dine In|Take Away|Online Order', 'Kasir: tiga pilihan jenis pesanan', (await types.allInnerTexts()).join('|'));
  await kasir.page.locator('.cart-panel .order-type').getByRole('radio', { name: 'Take Away' }).click();
  await shot(kasir.page, '19-pos-cart-ordertype');
  await kasir.page.locator('.cart-panel').getByRole('button', { name: 'Bayar' }).click();
  await kasir.page.locator('.method-grid').waitFor();
  const methodButtons = kasir.page.locator('.method-grid .method');
  check((await methodButtons.allInnerTexts()).some((t) => t.includes('Transfer Bank')), 'Kasir: metode buatan Owner otomatis tampil saat bayar', (await methodButtons.allInnerTexts()).join('|'));
  await kasir.page.locator('.method-grid').getByRole('radio', { name: /Transfer Bank/ }).click();
  check(await kasir.page.getByText('BCA 1234567 a.n. Van Damik').isVisible(), 'Kasir: petunjuk metode (nomor rekening) tampil');
  await shot(kasir.page, '20-pos-pay-transfer');
  await kasir.page.getByRole('button', { name: /Sudah dibayar · Transfer Bank/ }).click();
  await kasir.page.getByText('Pembayaran berhasil').waitFor();
  check(await kasir.page.getByText(/Transfer Bank · Take Away/).isVisible(), 'Transaksi lunas dengan Transfer Bank, jenis Take Away');
  await shot(kasir.page, '21-pos-done');
  await kasir.page.getByRole('button', { name: 'Transaksi baru' }).click();
  check(await kasir.page.locator('.cart-panel .order-type .on').innerText() === 'Take Away', 'Jenis pesanan terakhir tetap terpilih untuk pelanggan berikutnya');
  // cash still works
  await kasir.page.locator('.pcard', { hasText: 'Susu Hangat' }).click();
  await kasir.page.locator('.cart-panel').getByRole('button', { name: 'Bayar' }).click();
  await kasir.page.locator('.method-grid').getByRole('radio', { name: /Tunai/ }).click();
  await kasir.page.getByRole('button', { name: 'Uang pas' }).click();
  await kasir.page.getByRole('button', { name: /Bayar Tunai/ }).click();
  await kasir.page.getByText('Pembayaran berhasil').waitFor();
  check(true, 'Pembayaran tunai tetap berjalan');
  await kasir.page.getByRole('button', { name: 'Transaksi baru' }).click();
  await kasir.ctx.close();
  const tx = await api(POS, 'owner', 'GET', 'transactions');
  check(tx.items.some((t) => t.payment_method_name === 'Transfer Bank' && t.order_type === 'take_away'), 'Transaksi tersimpan dengan metode & jenis pesanan yang benar');

  // =================================================================== 5. Layout audit of every page
  const ro = (await api(INV, 'owner', 'GET', 'request-orders?status=')).items[0];
  const pb = (await api(INV, 'owner', 'GET', 'purchases')).items[0];
  const gula = await stockOf('Gula Pasir Kristal Putih Premium Kemasan Besar Ukuran Lima Kilogram');
  const invRoutes = ['#/', '#/ro', '#/ro/baru', `#/ro/${ro.id}`, '#/beli', '#/beli/baru', `#/beli/${pb.id}`, '#/stok', `#/stok/${gula.id}`, `#/stok/${rotiAfter.id}`,
    '#/penyesuaian', '#/penyesuaian?tab=reset', '#/penyesuaian?tab=riwayat', '#/master/bahan', '#/master/supplier', '#/master/kategori', '#/laporan', '#/audit', '#/pengaturan'];
  const prod = (await api(POS, 'owner', 'GET', 'admin/products'))[0];
  const posRoutes = ['#/kasir', '#/bo', '#/bo/produk', `#/bo/produk/${prod.id}`, '#/bo/kategori', '#/bo/addon', '#/bo/bom', '#/bo/stok', '#/bo/transaksi', '#/bo/manual',
    '#/bo/shift', '#/bo/laporan', '#/bo/laporan?tab=kas', '#/bo/kas-kategori', '#/bo/pembayaran', '#/bo/pengaturan', '#/bo/reset', '#/bo/audit'];
  for (const vp of [phone, desk]) {
    await audit(INV, 'owner', vp, invRoutes, 'inv');
    await audit(POS, 'owner', vp, posRoutes, 'pos');
  }
  await audit(INV, 'staff', phone, ['#/', '#/ro', '#/beli', '#/beli/baru', '#/stok'], 'inv');
  await audit(POS, 'staff', phone, ['#/kasir', '#/bo/transaksi', '#/bo/shift', '#/bo/stok'], 'pos');
  // the busiest sheets
  const k2 = await open(POS, 'staff', phone);
  await k2.page.goto(POS + '#/kasir');
  await k2.page.locator('.pcard').first().waitFor();
  await k2.page.locator('.pcard', { hasText: 'Roti Bakar Cokelat' }).click();
  await k2.page.getByRole('button', { name: /^Medium/ }).click();
  await k2.page.getByRole('button', { name: /^Saus Cokelat/ }).click();
  let probs = await layoutProblems(k2.page);
  check(probs.length === 0, 'Tata letak 360px: pilihan produk (variasi & add-on)', probs.join(' | '));
  await shot(k2.page, '22-phone-product-sheet');
  await k2.page.getByRole('button', { name: /^Tambahkan/ }).click();
  await k2.page.locator('.cart-fab').click();
  probs = await layoutProblems(k2.page);
  check(probs.length === 0, 'Tata letak 360px: keranjang', probs.join(' | '));
  await shot(k2.page, '23-phone-cart');
  await k2.page.locator('.sheet').getByRole('button', { name: 'Bayar' }).click();
  probs = await layoutProblems(k2.page);
  check(probs.length === 0, 'Tata letak 360px: pembayaran', probs.join(' | '));
  await shot(k2.page, '24-phone-payment');
  await k2.ctx.close();

  // =================================================================== 6. Reset Data (Owner)
  const rs = await open(POS, 'owner', phone);
  await rs.page.goto(POS + '#/bo/reset');
  await rs.page.locator('.reset-opt', { has: rs.page.locator('b', { hasText: /^Transaksi penjualan/ }) }).locator('input').check();
  check(await rs.page.getByRole('button', { name: 'Hapus permanen' }).isDisabled(), 'Reset: tombol hapus terkunci sebelum mengetik HAPUS');
  await rs.page.getByPlaceholder('HAPUS').fill('HAPUS');
  await rs.page.getByRole('button', { name: 'Hapus permanen' }).click();
  await rs.page.getByText('Data dihapus.').waitFor();
  check((await api(POS, 'owner', 'GET', 'transactions')).total === 0, 'Reset POS: transaksi penjualan terhapus permanen');
  await rs.page.locator('.reset-opt', { has: rs.page.locator('b', { hasText: /^Pilih semua/ }) }).locator('input').check();
  check(await rs.page.getByText('Reset seluruh data POS.').isVisible(), 'Reset: peringatan khusus saat memilih semua data');
  await shot(rs.page, '25-pos-reset-all');
  await rs.ctx.close();
  const ri = await open(INV, 'owner', phone);
  await ri.page.goto(INV + '#/pengaturan');
  await ri.page.getByRole('button', { name: /Reset data/ }).click();
  await ri.page.getByRole('button', { name: 'Pilih data yang dihapus…' }).click();
  const opt = (label) => ri.page.locator('.reset-opt', { has: ri.page.locator('b', { hasText: new RegExp('^' + label) }) }).locator('input');
  await opt('Request Order').check();
  await opt('Riwayat stok').check();
  check(await ri.page.getByText('Tetap seperti sekarang').isVisible(), 'Reset riwayat stok: pilihan stok tetap / jadi 0');
  await shot(ri.page, '26-inv-reset');
  const stockBefore = (await api(INV, 'owner', 'GET', 'stock')).map((s) => s.on_hand).join(',');
  await ri.page.getByPlaceholder('HAPUS').fill('hapus');
  await ri.page.getByRole('button', { name: 'Hapus permanen', exact: true }).click();
  await ri.page.getByText('Data sudah dihapus').waitFor();
  check((await api(INV, 'owner', 'GET', 'request-orders?status=')).total === 0, 'Reset Inventory: Request Order terhapus');
  check((await api(INV, 'owner', 'GET', 'stock')).map((s) => s.on_hand).join(',') === stockBefore, 'Reset riwayat stok (stok tetap): angka stok tidak berubah');
  check((await api(INV, 'owner', 'GET', 'reports/consistency')).mismatches.length === 0, 'Setelah reset: stok tetap konsisten');
  check((await api(INV, 'owner', 'GET', 'purchases')).total > 0, 'Data yang tidak dipilih (pembelian) tetap ada');
  await ri.ctx.close();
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
