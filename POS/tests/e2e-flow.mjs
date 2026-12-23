// End-to-end browser test across Inventory & Purchase and POS (local dev servers, DEV_AUTH).
//
//   Inventory: php -S 127.0.0.1:8091 -t public tests/dev-router.php   (INV_ENV_FILE=<dev .env>)
//   POS:       php -S 127.0.0.1:8092 -t public tests/dev-router.php   (POS_ENV_FILE=<dev .env>)
//   node tests/e2e-flow.mjs [screenshotDir]
//
// Needs playwright-core (+ Microsoft Edge). Set PLAYWRIGHT_FROM to a folder whose
// node_modules contains playwright-core (default: ../Portal Login, which already has it).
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
function check(ok, label, detail = '') {
  results.push(`${ok ? 'PASS' : 'FAIL'}  ${label}${detail ? '  — ' + detail : ''}`);
  ok ? pass++ : fail++;
}

async function apiGet(base, user, p) {
  const r = await fetch(base + 'api/' + p, { headers: { 'X-Dev-User': user } });
  return (await r.json()).data;
}
const stockOf = async (name) => (await apiGet(INV, 'owner', 'stock')).find((s) => s.name === name);

const browser = await chromium.launch({ channel: process.env.E2E_BROWSER_CHANNEL || 'msedge', headless: true });
const errors = [];
async function session(base, user, viewport) {
  const ctx = await browser.newContext({ viewport, hasTouch: viewport.width < 900, locale: 'id-ID' });
  await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); }, user);
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(`${user}@${base}: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource: the server responded with a status of (409|422)/.test(m.text())) errors.push(`${user}@${base}: ${m.text()}`); });
  return { ctx, page };
}
const phone = { width: 390, height: 844 };
const kiosk = { width: 1366, height: 768 };

try {
  // ------------------------------------------------------------------ Inventory: Staff inputs a purchase on a phone
  const rotiBefore = await stockOf('Roti tawar');
  const kejuBefore = await stockOf('Keju');
  const staff = await session(INV, 'staff', phone);
  await staff.page.goto(INV + '#/beli/baru');
  await staff.page.evaluate(() => localStorage.removeItem('vdos-purchase-draft'));
  await staff.page.reload();
  await staff.page.getByRole('button', { name: /Pilih supplier/ }).click();
  await staff.page.getByRole('button', { name: /Toko Makmur/ }).click();
  await staff.page.getByRole('button', { name: 'Tambah bahan' }).click();
  await staff.page.getByRole('button', { name: /^Roti tawar/ }).click();
  const line1 = staff.page.locator('.line-card').nth(0);
  await line1.locator('select').selectOption({ label: 'Pack isi 20' });
  await line1.getByLabel(/Jumlah Roti tawar/).fill('2');
  await line1.locator('input[inputmode=numeric]').fill('50000');
  await staff.page.getByRole('button', { name: 'Tambah bahan' }).click();
  await staff.page.getByRole('button', { name: /^Keju/ }).click();
  const line2 = staff.page.locator('.line-card').nth(1);
  await line2.locator('select').selectOption({ label: 'kg' });
  await line2.getByLabel(/Jumlah Keju/).fill('1');
  await line2.locator('input[inputmode=numeric]').fill('100000');
  check(await line1.getByText(/=\s*40\s*pcs/).isVisible(), 'Staff: konversi otomatis 2 pack → 40 pcs ditampilkan');
  check(await staff.page.getByText('Rp200.000').first().isVisible(), 'Staff: total pembelian dihitung (Rp200.000)');
  await staff.page.screenshot({ path: path.join(SHOTS, '01-inv-staff-form.png') });
  await staff.page.getByRole('button', { name: 'Kirim ke Admin' }).click();
  await staff.page.waitForURL(/#\/beli\/\d+$/);
  await staff.page.getByText('Menunggu dicek').first().waitFor();
  const purchaseId = staff.page.url().match(/beli\/(\d+)/)[1];
  check(true, 'Staff: pembelian terkirim, status Menunggu dicek', '#' + purchaseId);
  check(!(await staff.page.getByRole('button', { name: 'Setujui' }).count()), 'Staff: tombol Setujui tidak tampil untuk Staff');
  check(Number((await stockOf('Roti tawar')).on_hand) === Number(rotiBefore.on_hand), 'Stok belum bertambah sebelum Admin menerima barang');
  await staff.page.screenshot({ path: path.join(SHOTS, '02-inv-staff-submitted.png') });
  await staff.ctx.close();

  // ------------------------------------------------------------------ Inventory: Admin approves and receives
  const admin = await session(INV, 'admin', phone);
  await admin.page.goto(INV + '#/beli/' + purchaseId);
  await admin.page.getByRole('button', { name: 'Lainnya' }).click();
  await admin.page.getByRole('menuitem', { name: /Setujui/ }).click();
  await admin.page.getByText('Disetujui').first().waitFor();
  await admin.page.getByRole('button', { name: 'Terima barang' }).click();
  await admin.page.screenshot({ path: path.join(SHOTS, '03-inv-admin-receive.png') });
  await admin.page.getByRole('button', { name: 'Konfirmasi diterima' }).click();
  await admin.page.getByText('Diterima Lengkap').first().waitFor();
  check(true, 'Admin: setujui + terima barang → Diterima Lengkap');
  const rotiAfterReceive = await stockOf('Roti tawar');
  const kejuAfterReceive = await stockOf('Keju');
  check(Number(rotiAfterReceive.on_hand) === Number(rotiBefore.on_hand) + 40, 'Stok roti +40 pcs setelah penerimaan', `${rotiBefore.on_hand} → ${rotiAfterReceive.on_hand}`);
  check(Number(kejuAfterReceive.on_hand) === Number(kejuBefore.on_hand) + 1000, 'Stok keju +1000 g (1 kg dikonversi)', `${kejuBefore.on_hand} → ${kejuAfterReceive.on_hand}`);
  await admin.ctx.close();

  // ------------------------------------------------------------------ POS: cashier on a touchscreen
  const kasir = await session(POS, 'staff', kiosk);
  await kasir.page.goto(POS + '#/kasir');
  await kasir.page.evaluate(() => localStorage.removeItem('vdos-pos-cart'));
  await kasir.page.reload();
  await kasir.page.locator('.pcard').first().waitFor();
  await kasir.page.waitForTimeout(300);
  const openBtn = kasir.page.locator('.full-overlay').getByRole('button', { name: 'Buka shift' });
  if (await openBtn.count()) {
    await openBtn.click();
    for (const k of ['1', '0', '0', '000']) await kasir.page.locator('.keypad').getByRole('button', { name: k, exact: true }).click();
    await kasir.page.getByRole('button', { name: 'Simpan' }).click();
    await kasir.page.getByText(/Shift buka/).first().waitFor({ timeout: 8000 }).catch(() => {});
    check(await kasir.page.getByText(/Shift buka/).first().isVisible(), 'Kasir: buka shift dengan keypad layar (modal Rp100.000)');
  }
  await kasir.page.locator('.pcard', { hasText: 'Roti Bakar Cokelat' }).click();
  await kasir.page.getByRole('button', { name: /^Medium/ }).click();
  await kasir.page.getByRole('button', { name: /^Saus Cokelat/ }).click();
  await kasir.page.getByRole('button', { name: /^Keju Ekstra/ }).click();
  await kasir.page.screenshot({ path: path.join(SHOTS, '04-pos-product-options.png') });
  await kasir.page.getByRole('button', { name: /Tambahkan · Rp16\.000/ }).click();
  check(await kasir.page.locator('.cart-panel').getByText('Medium').isVisible(), 'Kasir: keranjang menampilkan variasi Medium');
  check(await kasir.page.locator('.cart-panel').getByText(/Saus Cokelat, Keju Ekstra|Keju Ekstra, Saus Cokelat/).isVisible(), 'Kasir: keranjang menampilkan add-on');
  check(await kasir.page.locator('.cart-panel .grand').getByText('Rp16.000').isVisible(), 'Kasir: total Rp16.000 (13.000 + 3.000)');
  await kasir.page.screenshot({ path: path.join(SHOTS, '05-pos-cart.png') });
  await kasir.page.locator('.cart-panel').getByRole('button', { name: 'Bayar' }).click();
  await kasir.page.getByRole('button', { name: 'Uang pas' }).click();
  await kasir.page.screenshot({ path: path.join(SHOTS, '06-pos-pay-cash.png') });
  await kasir.page.getByRole('button', { name: /Bayar Tunai/ }).click();
  await kasir.page.getByText('Pembayaran berhasil').waitFor();
  check(true, 'Kasir: pembayaran tunai berhasil');
  await kasir.page.screenshot({ path: path.join(SHOTS, '07-pos-done.png') });
  await kasir.page.getByRole('button', { name: 'Transaksi baru' }).click();
  check(await kasir.page.locator('.cart-panel').getByText('Keranjang kosong').isVisible(), 'Kasir: keranjang kosong untuk pelanggan berikutnya');

  const kejuAfterSale = await stockOf('Keju');
  const rotiAfterSale = await stockOf('Roti tawar');
  check(Number(kejuAfterSale.on_hand) === Number(kejuAfterReceive.on_hand) - 15, 'Stok bersama: keju −15 g (BOM add-on Keju Ekstra)', `${kejuAfterReceive.on_hand} → ${kejuAfterSale.on_hand}`);
  check(Math.abs(Number(rotiAfterSale.on_hand) - (Number(rotiAfterReceive.on_hand) - 0.75)) < 1e-9, 'Stok bersama: roti −0,75 pcs (BOM variasi Medium)', `${rotiAfterReceive.on_hand} → ${rotiAfterSale.on_hand}`);

  // on-screen keyboard search
  await kasir.page.getByRole('button', { name: /Cari produk/ }).click();
  for (const k of ['K', 'o', 'p', 'i']) await kasir.page.locator('.vkb').getByRole('button', { name: k, exact: true }).click();
  await kasir.page.screenshot({ path: path.join(SHOTS, '08-pos-onscreen-keyboard.png') });
  await kasir.page.locator('.vkb').getByRole('button', { name: 'Selesai' }).click();
  check(await kasir.page.getByText('Produk tidak ditemukan').isVisible(), 'Kasir: pencarian dengan keyboard layar ("Kopi" → tidak ditemukan)');
  await kasir.page.getByRole('button', { name: 'Hapus pencarian' }).click();

  // insufficient stock is stopped BEFORE the cart, naming the ingredient (cart unchanged)
  const portions = Math.floor(Number(rotiAfterSale.on_hand) / 0.75) + 1;
  await kasir.page.locator('.pcard', { hasText: 'Roti Bakar Cokelat' }).click();
  await kasir.page.getByRole('button', { name: /^Medium/ }).click();
  await kasir.page.getByRole('button', { name: /^Saus Cokelat/ }).click();
  await kasir.page.locator('.sheet-foot .stepper .val').click();
  for (const k of String(portions).split('')) await kasir.page.locator('.sheet .keypad').last().getByRole('button', { name: k, exact: true }).click();
  await kasir.page.getByRole('button', { name: 'Simpan', exact: true }).click();
  await kasir.page.locator('.sheet .shortage').waitFor();
  check(await kasir.page.locator('.sheet .shortage').getByText(/Roti tawar: stok tersedia [\d,]+ pcs, kebutuhan [\d,]+ pcs\./).isVisible(), 'Kasir: jumlah melebihi stok → "Roti tawar: stok tersedia X pcs, kebutuhan Y pcs." sebelum masuk keranjang');
  check(await kasir.page.getByRole('button', { name: /^Tambahkan/ }).isDisabled(), 'Kasir: tombol Tambahkan terkunci selama bahan tidak cukup');
  await kasir.page.screenshot({ path: path.join(SHOTS, '09a-pos-shortage-in-sheet.png') });
  await kasir.page.keyboard.press('Escape');
  check(await kasir.page.locator('.cart-panel .cart-line').count() === 0, 'Kasir: item yang stoknya kurang tidak masuk keranjang');

  // a product that is out because of ONE ingredient: tap → which ingredient, status of each
  await kasir.page.locator('.kasir-tools .chip', { hasText: 'Semua' }).click();
  const bbCard = kasir.page.locator('.pcard', { hasText: 'Roti Bakar Beng Beng' });
  check(await bbCard.getByText('Kurang: Beng Beng').isVisible(), 'Kasir: kartu produk Habis menyebut bahan penyebabnya');
  await bbCard.click();
  const why = kasir.page.locator('.sheet', { hasText: 'Stok bahan tidak mencukupi' });
  await why.waitFor();
  check(await why.getByText('Beng Beng: stok tersedia 0 pcs, kebutuhan 1 pcs.').isVisible(), 'Kasir: "Beng Beng: stok tersedia 0 pcs, kebutuhan 1 pcs."');
  check(await why.locator('.short-row', { hasText: 'Roti tawar' }).getByText('Tersedia').isVisible() && await why.locator('.short-row', { hasText: 'Beng Beng' }).getByText('Habis').isVisible(), 'Kasir: status tiap bahan (Roti tawar Tersedia, Beng Beng Habis)');
  await kasir.page.screenshot({ path: path.join(SHOTS, '09b-pos-why-sold-out.png') });
  await why.getByRole('button', { name: 'Mengerti' }).click();

  // the "+" of a cart line checks the shared stock of the whole cart
  const susu = await stockOf('Susu');
  const maxSusu = Math.floor(Number(susu.on_hand) / 200);
  await kasir.page.locator('.pcard', { hasText: 'Susu Hangat' }).click();
  await kasir.page.locator('.cart-panel .cart-line .val').click();
  for (const k of String(maxSusu).split('')) await kasir.page.locator('.sheet .keypad').getByRole('button', { name: k, exact: true }).click();
  await kasir.page.locator('.sheet .keypad').getByRole('button', { name: 'Simpan' }).click();
  check(await kasir.page.locator('.cart-panel .cart-line .val').innerText() === String(maxSusu), `Kasir: jumlah ${maxSusu} (pas dengan stok susu) diterima`);
  await kasir.page.locator('.cart-panel .cart-line').getByRole('button', { name: 'Tambah' }).click();
  const why2 = kasir.page.locator('.sheet', { hasText: 'Stok bahan tidak mencukupi' });
  await why2.waitFor();
  check(await why2.getByText(new RegExp(`Susu: stok tersedia ${String(susu.on_hand).replace('.', ',')} ml, kebutuhan ${(maxSusu + 1) * 200} ml\\.`)).isVisible(), 'Kasir: tombol + melebihi stok → pesan bahan & jumlah', await why2.innerText());
  await why2.getByRole('button', { name: 'Mengerti' }).click();
  check(await kasir.page.locator('.cart-panel .cart-line .val').innerText() === String(maxSusu), 'Kasir: jumlah di keranjang tidak berubah');

  // stock changed after the item was added (e.g. used in the kitchen): the server still refuses, cart stays
  await fetch(INV + 'api/adjustments', { method: 'POST', headers: { 'X-Dev-User': 'owner', 'Content-Type': 'application/json' }, body: JSON.stringify({ item_id: susu.id, qty: '100', idempotency_key: crypto.randomUUID() }) });
  await kasir.page.locator('.cart-panel').getByRole('button', { name: 'Bayar' }).click();
  await kasir.page.getByRole('button', { name: 'Uang pas' }).click();
  await kasir.page.getByRole('button', { name: /Bayar Tunai/ }).click();
  await kasir.page.locator('.shortage').waitFor();
  check(await kasir.page.locator('.shortage').getByText(new RegExp(`Susu: stok tersedia 100 ml, kebutuhan ${maxSusu * 200} ml\\.`)).isVisible(), 'Kasir: stok berubah sebelum bayar → server menolak dengan nama bahan & jumlah');
  check(await kasir.page.locator('.cart-panel .cart-line').count() === 1, 'Kasir: keranjang TIDAK direset setelah stok kurang');
  await kasir.page.screenshot({ path: path.join(SHOTS, '09-pos-shortage.png') });
  const rotiAfterFail = await stockOf('Roti tawar');
  check(rotiAfterFail.on_hand === rotiAfterSale.on_hand && (await stockOf('Susu')).on_hand === '100', 'Transaksi gagal tidak mengubah stok');
  await fetch(INV + 'api/adjustments', { method: 'POST', headers: { 'X-Dev-User': 'owner', 'Content-Type': 'application/json' }, body: JSON.stringify({ item_id: susu.id, qty: susu.on_hand, idempotency_key: crypto.randomUUID() }) });
  await kasir.page.locator('.cart-panel').getByRole('button', { name: 'Kosongkan' }).click();
  await kasir.page.getByRole('button', { name: 'Kosongkan', exact: true }).last().click();

  // cash in/out during the shift with a category chosen from the Owner/Admin list
  await kasir.page.getByRole('button', { name: 'Menu' }).click();
  const before = await apiGet(POS, 'staff', 'shifts/current');
  await kasir.page.getByRole('button', { name: 'Kas masuk / keluar' }).click();
  await kasir.page.locator('.cat-grid').getByRole('radio', { name: 'Biaya kurir' }).click();
  for (const k of ['1', '5', '000']) await kasir.page.locator('.sheet .keypad').getByRole('button', { name: k, exact: true }).click();
  await kasir.page.screenshot({ path: path.join(SHOTS, '10-pos-cash-entry.png') });
  await kasir.page.getByRole('button', { name: 'Lanjut' }).click();
  await kasir.page.getByRole('button', { name: 'Ya, simpan' }).click();
  await kasir.page.getByText('Pengeluaran Rp15.000 tercatat.').waitFor();
  const after = await apiGet(POS, 'staff', 'shifts/current');
  check(Number(after.shift.expected_cash) === Number(before.shift.expected_cash) - 15000 && after.shift.entries.at(-1).category === 'Biaya kurir', 'Kasir: pengeluaran Biaya kurir Rp15.000 → saldo kas berkurang', `${before.shift.expected_cash} → ${after.shift.expected_cash}`);
  check(await kasir.page.locator('.sheet').getByText('Pengeluaran tunai').isVisible() && await kasir.page.locator('.sheet').getByText('Saldo kas (di laci)').isVisible(), 'Kasir: ringkasan shift menampilkan pemasukan/pengeluaran & saldo kas');
  await kasir.page.screenshot({ path: path.join(SHOTS, '11-pos-shift-summary.png') });
  await kasir.page.keyboard.press('Escape');
  await kasir.ctx.close();

  // ------------------------------------------------------------------ consistency
  const consistency = await apiGet(INV, 'owner', 'reports/consistency');
  check(consistency.mismatches.length === 0, 'Ledger konsisten: saldo = jumlah pergerakan', `${consistency.checked} bahan`);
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
