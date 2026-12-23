// Browser test of the multi-outlet revision (21 Dec 2026): the 17 scenarios of the request, as far as a browser can show them.
// Run:  CABANG=2 bash shared/dev/up.sh && node POS/tests/e2e-seed.mjs && node shared/dev/seed.mjs && node shared/dev/e2e-cabang.mjs
import { createRequire } from 'node:module'; import fs from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { execFileSync } from 'node:child_process'; import { fileURLToPath } from 'node:url';
import { call, today, PHONE_UA } from './seed.mjs';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'cabang') + '/'; fs.rmSync(OUT, { recursive: true, force: true }); fs.mkdirSync(OUT, { recursive: true });
const U = { hr: 'http://127.0.0.1:8094/#', st: 'http://127.0.0.1:8095/#', pos: 'http://127.0.0.1:8092/#', inv: 'http://127.0.0.1:8091/#', cf: 'http://127.0.0.1:8093/#', pt: 'http://127.0.0.1:8190' };
const jam = (...a) => execFileSync('php', [path.join(ROOT, 'shared/dev/jam.php'), ...a]);
let ok = 0, no = 0; const check = (c, l, d = '') => { console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' — ' + d)); c ? ok++ : no++; };
const br = await chromium.launch({ channel: 'msedge', args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] });
const errs = [];
async function open(user, at) {
  const ctx = await br.newContext({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true, userAgent: PHONE_UA, permissions: ['camera'] });
  if (user) await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); document.addEventListener('DOMContentLoaded', () => { const s = document.createElement('style'); s.textContent = '.dev-banner{display:none!important}'; document.head.append(s); }); }, user);
  if (at) await ctx.addCookies([{ name: 'vdos_outlet', value: at, domain: '127.0.0.1', path: '/' }]);
  const p = await ctx.newPage(); p.setDefaultTimeout(9000);
  p.on('pageerror', (e) => errs.push(user + ': ' + e.message)); p.on('console', (m) => m.type() === 'error' && !/Failed to load/.test(m.text()) && errs.push(user + ': ' + m.text()));
  return p;
}
const btn = (p, n, x = {}) => p.getByRole('button', { name: n, ...x }).last();
const shot = (p, n) => p.screenshot({ path: OUT + n + '.png' });
const go = async (p, url) => { await p.goto(url); await p.reload(); };
async function snap(p) { await p.locator('.shutter:not([disabled])').waitFor(); await p.waitForTimeout(300); await p.locator('.shutter').click(); await p.locator('.fs-bottom .btn-primary').click(); await p.locator('.fs').waitFor({ state: 'detached' }); }
const step = async (l, f) => { try { await f(); } catch (e) { for (const [k, p] of Object.entries(pages)) await shot(p, 'zz-' + l.replace(/\W+/g, '_') + '-' + k).catch(() => {}); check(false, l, e.message.split('\n').slice(0, 4).join(' ')); } };
const raw = async (app, port, user, method, p, body, at) => { const r = await fetch(`http://127.0.0.1:${port}/api/${p}`, { method, headers: { 'X-Dev-User': user, 'X-Outlet': at, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json() }; };

const o = await open('owner', '1'), s = await open('staff'), t = await open('staff2'), pt = await open(null);
const pages = { owner: o, staf: s, staf2: t, portal: pt };

await step('2 lokasi cabang di Portal', async () => {
  await pt.goto(U.pt + '/masuk'); await pt.locator('input[type=email], input[name=email]').fill('owner@contoh.test'); await pt.locator('input[type=password]').fill('DevOwner123!'); await pt.locator('button[type=submit]').click(); await pt.waitForURL(/dashboard/);
  await pt.goto(U.pt + '/cabang'); const card = pt.locator('section.card', { hasText: 'Van Damik' }).first(); await card.waitFor(); await shot(pt, '01-cabang'); await card.getByRole('button', { name: 'Ubah' }).click();
  const loc = pt.getByLabel('Lokasi'); await loc.fill('Jl. Panakkukang No. 12, Makassar'); await shot(pt, '02-ubah-cabang'); await btn(pt, 'Simpan').click(); await card.getByText('Jl. Panakkukang No. 12').waitFor(); check((await card.locator('a[href*="google.com/maps"]').count()) === 1, '2. Lokasi sebagai teks alamat tersimpan, tombol Maps muncul');
  await card.getByRole('button', { name: 'Ubah' }).click(); await loc.fill('https://maps.app.goo.gl/AbCdEf123'); await btn(pt, 'Simpan').click(); await card.getByText('Link Google Maps tersimpan').waitFor(); check((await card.locator('a[href="https://maps.app.goo.gl/AbCdEf123"]').count()) === 1, '2. Lokasi sebagai link Google Maps tersimpan');
  await card.getByRole('button', { name: 'Ubah' }).click(); await loc.fill('https://contoh-jahat.test/maps'); await btn(pt, 'Simpan').click(); await pt.locator('.field .error').first().waitFor(); check(true, '2. Link yang bukan Google Maps ditolak'); await shot(pt, '03-link-ditolak');
});
await step('3-4 metode bayar', async () => {
  await go(o, U.pos + '/bo/pembayaran'); const tunai = o.locator('li', { hasText: 'Tunai' }); await tunai.locator('.badge').waitFor(); await shot(o, '04-metode');
  check(!(await tunai.locator('[aria-label*="Ubah"], [aria-label*="Hapus"], input[type=checkbox]').count()), '3. Tunai tanpa tombol ubah, hapus, atau matikan');
  const list = await call('pos', 'owner', 'GET', 'admin/payment-methods'); const cash = list.find((m) => m.code === 'cash'), qris = list.find((m) => m.code === 'qris');
  const a = await raw('pos', 8092, 'owner', 'PUT', 'admin/payment-methods/' + cash.code, { name: 'Cash', is_active: false }, '1'), b = await raw('pos', 8092, 'owner', 'DELETE', 'admin/payment-methods/' + cash.code, null, '1'); check(a.s >= 400 && b.s >= 400, '3. API juga menolak ubah dan hapus Tunai', a.s + ' ' + b.s);
  await o.locator('li', { hasText: 'QRIS' }).click(); await o.waitForTimeout(500); await shot(o, '05-qris'); check(!(await o.locator('input[type=file]').count()), '4. QRIS tanpa upload gambar'); check(qris && !qris.is_active, '4. QRIS nonaktif selama belum terhubung');
});
let roId;
await step('5-6 request order', async () => {
  await go(s, U.inv + '/ro/baru'); await s.getByText('Pilih supplier dulu…').click(); await s.getByRole('dialog').getByText('CV Sumber').click(); await btn(s, 'Tambah bahan').click(); await s.waitForTimeout(400); const list = await s.getByRole('dialog').locator('.list-item, li').allInnerTexts(); await shot(s, '06-bahan-supplier');
  check(list.some((x) => /Roti tawar/.test(x)) && list.some((x) => /Keju/.test(x)) && !list.some((x) => /Kemasan|Meses|Cokelat/.test(x)), '5. Hanya bahan milik supplier yang muncul', JSON.stringify(list));
  await s.getByRole('dialog').getByText('Keju').first().click(); await s.getByText('Rp90.000').first().waitFor(); check(!(await s.locator('.line-card input[inputmode=numeric]').count()), '6. Harga terisi sendiri dan terkunci untuk karyawan');
  await s.getByLabel('Jumlah Keju').fill('2'); await shot(s, '07-ro'); await btn(s, 'Simpan Request Order').click(); await s.getByText('Rp180.000').first().waitFor(); await s.waitForURL(/ro\/\d+/); roId = s.url().split('/').pop();
  await go(o, U.inv + '/master/supplier'); await o.getByText('CV Sumber').click(); const k = o.locator('.sup-item', { hasText: 'Keju' }); await k.locator('input').first().fill('95000'); await shot(o, '08-harga-supplier'); await btn(o, /Simpan/).click(); await o.getByText(/tersimpan|disimpan/i).first().waitFor();
  await s.reload(); await s.getByText('Rp180.000').first().waitFor(); const r = await call('inv', 'staff', 'GET', 'request-orders/' + roId); check(Number(r.est_total) === 180000, '6. Harga master naik, request lama tetap', JSON.stringify(r.est_total));
  await go(s, U.inv + '/ro/baru'); const wrong = await raw('inv', 8091, 'staff', 'POST', 'request-orders', { order_date: today, supplier_id: r.supplier_id, lines: [{ item_id: 5, unit_ref: 'u:1', qty: '1', est_price: '1' }] }, '1'); check(wrong.s === 422, '5. API menolak bahan yang bukan milik supplier', String(wrong.s));
});
await step('9 buka toko berurutan', async () => {
  jam('1', '-60', '+240', '+30');
  await go(s, U.hr + '/'); await btn(s, 'Absen Masuk').waitFor(); await shot(s, '09-buka-1'); check(!(await s.locator('a[href*="laporan/opening"]').count()), '9. Sebelum absen: laporan buka toko belum bisa ditekan');
  await go(s, U.pos + '/kasir'); await s.getByText('Kasir belum bisa dibuka').waitFor(); await shot(s, '10-kasir-terkunci'); check((await raw('pos', 8092, 'staff', 'POST', 'shifts', { opening_cash: '100000' }, '1')).s >= 400, '9. Sebelum absen: buka kasir ditolak');
  await go(s, U.hr + '/'); await btn(s, 'Absen Masuk').click(); await btn(s, 'Ambil foto wajah').click(); await snap(s); await s.getByText(/Absen Masuk tercatat/).waitFor(); await s.waitForTimeout(600); await shot(s, '11-buka-2');
  const items = (await call('hr', 'staff', 'GET', 'reports/opening/current')).items || []; const w = await raw('hr', 8094, 'staff', 'POST', 'reports/opening/items/' + (items[0]?.item_id || 1), { checked: true }, '1'); check(w.s >= 400, '9. Sebelum buka kasir: laporan buka toko ditolak', String(w.s) + JSON.stringify(w.j).slice(0, 160));
  await go(s, U.hr + '/laporan/opening'); await s.waitForTimeout(600); await shot(s, '12-laporan-terkunci');
  await go(s, U.pos + '/kasir'); await btn(s, 'Buka shift').click(); await s.waitForTimeout(400); for (const k of ['1', '00', '000']) await btn(s, k, { exact: true }).click(); await btn(s, 'Simpan').click(); await s.locator('.pcard').first().waitFor(); await shot(s, '13-kasir-buka');
  await go(s, U.hr + '/laporan/opening'); await s.getByText('Nyalakan lampu dan AC').click(); await s.waitForTimeout(700); const c = s.locator('.task', { hasText: 'Foto etalase roti' }); await c.getByRole('button', { name: 'Ambil foto' }).click(); await snap(s); await c.locator('.photo-row img').waitFor(); if (!(await c.locator('input[type=checkbox]').isChecked())) await c.locator('input[type=checkbox]').click(); await s.waitForTimeout(700);
  await btn(s, 'Kirim laporan').click(); await s.getByText(/Dikirim oleh/).waitFor(); check(true, '9. Absen masuk, buka kasir, laporan buka toko selesai berurutan');
});
await step('11 sebelum jam tutup', async () => {
  await go(s, U.hr + '/'); await s.getByText('Tutup toko').first().waitFor(); await s.waitForTimeout(500); await shot(s, '14-menunggu-tutup');
  check(!(await btn(s, 'Absen Pulang').count()) && !(await s.locator('a[href*="laporan/closing"]').count()), '11. Hari Ini: hanya pemberitahuan, tanpa tombol tutup toko');
  await go(s, U.hr + '/laporan/closing'); await s.waitForTimeout(900); await shot(s, '15-laporan-tutup-terkunci'); check(!(await s.locator('.task').count()) && !(await btn(s, 'Kirim laporan').count()), '11. Laporan tutup toko: tidak ada form atau daftar tugas');
  const r = await raw('hr', 8094, 'staff', 'GET', 'reports/closing/current', null, '1'); check(!(r.j.data?.items || []).length, '11. API tidak mengirim isi laporan sebelum waktunya', JSON.stringify(r.j).slice(0, 200));
  await go(s, U.pos + '/kasir'); await s.locator('.pcard').first().waitFor(); await btn(s, /Menu/).click(); await s.getByText('Tutup shift').last().click(); await btn(s, 'Mengerti').waitFor(); await shot(s, '16-tutup-shift-belum'); check(!(await s.getByRole('dialog').last().locator('input, .keypad, .numpad').count()), '11. Kasir: tutup shift hanya menampilkan pemberitahuan'); await btn(s, 'Mengerti').click();
  const shift = (await call('pos', 'staff', 'GET', 'shifts/current')).shift; check((await raw('pos', 8092, 'staff', 'POST', `shifts/${shift.id}/close`, { counted_cash: '100000' }, '1')).s >= 400, '11. API menolak tutup kasir sebelum waktunya');
});
await step('10 tutup toko berurutan', async () => {
  jam('1', '-60', '+120', '-5'); await go(s, U.hr + '/'); await s.getByText('Tutup toko').first().waitFor(); await s.waitForTimeout(500); await shot(s, '17-tutup-1');
  const out = await raw('hr', 8094, 'staff', 'POST', 'attendance/clock-out', {}, '1'); check(out.s >= 400, '10. Absen pulang ditolak sebelum kasir ditutup', String(out.s) + JSON.stringify(out.j).slice(0, 200));
  const rep = await raw('hr', 8094, 'staff', 'POST', 'reports/closing/submit', {}, '1'); check(rep.s >= 400, '10. Laporan tutup ditolak sebelum kasir ditutup', String(rep.s));
  await go(s, U.pos + '/kasir'); await s.locator('.pcard').first().waitFor(); await btn(s, /Menu/).click(); await s.getByText('Tutup shift').last().click(); await s.waitForTimeout(900); await shot(s, '18-tutup-shift'); for (const k of ['1', '00', '000']) await btn(s, k, { exact: true }).click(); await shot(s, '19-hitung-laci'); await btn(s, /Tutup shift/).click(); await s.waitForTimeout(900); await shot(s, '20-setelah-tutup');
  check((await raw('hr', 8094, 'staff', 'POST', 'attendance/clock-out', {}, '1')).s >= 400, '10. Absen pulang ditolak sebelum laporan tutup toko');
});
await step('12 gaji menunggu tutup toko', async () => {
  const d = await raw('hr', 8094, 'owner', 'POST', 'payroll/runs', { period_start: today, period_end: today }, '1'); const id = d.j.data?.id; const f = await raw('hr', 8094, 'owner', 'POST', `payroll/runs/${id}/finalize`, {}, '1'); check(f.s >= 400 && f.s < 500, '12. Gaji tidak bisa disahkan selama sesi belum selesai', f.s + JSON.stringify(f.j).slice(0, 200) + JSON.stringify(d.j).slice(0, 120));
  await go(o, U.hr + '/penggajian'); await o.waitForTimeout(700); await shot(o, '21-penggajian');
});
await step('10 lanjut laporan dan pulang', async () => {
  await go(s, U.hr + '/laporan/closing'); await s.getByText('Bersihkan meja').click(); check(!(await s.getByText('Cuci kulkas bahan').count()), '7. Tugas mingguan tidak muncul di luar harinya'); await s.waitForTimeout(700); const c = s.locator('.task', { hasText: 'Kunci pintu' }); await c.getByRole('button', { name: 'Ambil foto' }).click(); await snap(s); await c.locator('.photo-row img').waitFor(); if (!(await c.locator('input[type=checkbox]').isChecked())) await c.locator('input[type=checkbox]').click(); await s.waitForTimeout(700); await shot(s, '22-laporan-tutup'); await btn(s, 'Kirim laporan').click(); await s.getByText(/Dikirim oleh/).waitFor();
  await go(s, U.hr + '/'); await s.getByText('Hitung stok').last().waitFor(); await s.waitForTimeout(400); await shot(s, '22b-hitung-stok'); await go(s, U.st + '/hitung'); for (const [n, q] of [['Roti tawar', '60'], ['Susu', '1500'], ['Keju', '2000']]) { await s.getByLabel('Jumlah ' + n).fill(q); await s.locator('.line', { hasText: n }).getByText('Tersimpan', { exact: true }).waitFor(); } await s.waitForTimeout(500); await btn(s, 'Kirim hitungan').click(); await s.getByText('Sudah dikirim').waitFor();
  await go(s, U.hr + '/'); await btn(s, 'Absen Pulang').click(); await btn(s, 'Ambil foto wajah').click(); await snap(s); await s.getByText(/Sesi kerja selesai/).waitFor(); await s.waitForTimeout(500); await shot(s, '23-selesai'); check(true, '10. Tutup kasir, laporan tutup toko, absen pulang selesai berurutan');
});
await step('7 jadwal tugas', async () => {
  await go(o, U.hr + '/daftar-tugas'); await o.getByRole('link', { name: 'Tutup toko' }).click(); await btn(o, 'Tugas baru').click(); await o.getByLabel('Nama tugas').fill('Cek tabung gas'); await o.getByLabel('Kapan dikerjakan').selectOption('monthly'); await o.waitForTimeout(300); await shot(o, '24-tugas-bulanan'); await o.getByRole('dialog').getByRole('button', { name: 'Tanggal 15', exact: true }).click(); await btn(o, 'Simpan').click(); await o.locator('li', { hasText: 'Cek tabung gas' }).waitFor(); await shot(o, '25-daftar-tugas'); check(/15/.test(await o.locator('li', { hasText: 'Cek tabung gas' }).innerText()), '7. Tugas bulanan tersimpan dengan tanggalnya');
});
await step('8 food waste', async () => {
  await go(s, U.st + '/lapor'); await btn(s, 'Buat laporan').click(); await s.getByRole('radio', { name: /Rusak/ }).click(); await btn(s, 'Pilih barang').click(); await s.getByRole('dialog').last().getByText('Keju').click(); await btn(s, 'Ambil foto').click(); await snap(s); await btn(s, 'Kirim laporan').click(); await s.getByText('Isi jumlah yang rusak.').waitFor(); check(true, '8. Jumlah rusak wajib diisi'); await s.getByLabel('Berapa yang rusak?').last().fill('200'); await shot(s, '26-lapor-rusak'); await btn(s, 'Kirim laporan').click(); await s.getByText('Laporan terkirim').waitFor(); await s.waitForTimeout(600); await shot(s, '27-laporan-saya');
  check(!(await s.getByText(/Food Waste|Rp/).count()), '8. Karyawan tidak melihat nilai rupiah');
  for (let i = 0; i < 3; i++) await call('cf', 'owner', 'GET', `dashboard?from=${today}&to=${today}`); const e = await call('cf', 'owner', 'GET', `entries?from=${today}&to=${today}&source=stock`); check(e.items.length === 1 && e.items[0].noncash && e.total_out === 0, '8. Tepat satu catatan Food Waste, bukan uang keluar', JSON.stringify(e.items.map((x) => x.amount))); console.log('     nilai', e.items[0]?.amount);
  await go(o, U.cf + '/'); await o.getByText('Food Waste').first().waitFor(); await o.waitForTimeout(600); await shot(o, '28-cashflow'); await o.locator('a.kpi', { hasText: 'Food Waste' }).click(); await o.locator('.l-row').first().click(); await o.getByText('Asal: Laporan barang rusak').waitFor(); await o.waitForTimeout(400); await shot(o, '29-detail-waste'); const link = await o.locator('a', { hasText: 'Buka' }).last().getAttribute('href'); await go(o, link); await o.locator('.line').waitFor(); await shot(o, '30-laporan'); check(true, '8. Dari Cashflow bisa membuka laporan asalnya');
  await o.locator('.line .btn-icon, .line button[aria-label]').last().click(); await o.getByText('Koreksi barang atau jumlah').click(); const q = o.getByLabel('Jumlah yang rusak').last(); await q.fill('100'); await o.getByLabel('Kenapa dikoreksi?').fill('Salah ketik'); await shot(o, '31-koreksi'); await btn(o, 'Simpan koreksi').click(); await o.getByText('Laporan dikoreksi.').waitFor(); const d = await call('cf', 'owner', 'GET', `dashboard?from=${today}&to=${today}`); check(d.food_waste.total === e.items[0].amount / 2 && d.summary.expense === 0, '8. Koreksi jumlah mengubah Food Waste, bukan menambah', JSON.stringify(d.food_waste));
  await o.waitForTimeout(500); await o.locator('.line .btn-icon, .line button[aria-label]').last().click(); await o.getByText('Batalkan laporan').last().click(); await o.getByRole('dialog').locator('textarea, input').last().fill('Ternyata masih bagus'); await btn(o, 'Batalkan laporan').click(); await o.getByText('Laporan dibatalkan.').waitFor(); await o.waitForTimeout(400); await shot(o, '32-dibatalkan'); check((await call('cf', 'owner', 'GET', `dashboard?from=${today}&to=${today}`)).food_waste.total === 0, '8. Laporan batal: Food Waste kembali nol');
  // Goods without any known price
  await go(s, U.st + '/lapor'); await btn(s, 'Buat laporan').click(); await s.getByRole('radio', { name: /Rusak/ }).click(); await btn(s, 'Barangnya tidak ada di daftar').click(); await s.getByRole('dialog').locator('input:not([type=file])').first().fill('Gelas plastik besar'); await s.getByRole('dialog').locator('input[inputmode=decimal]').fill('12'); await s.getByRole('dialog').getByLabel('Satuan').selectOption('pcs'); await btn(s, 'Ambil foto').click(); await snap(s); await shot(s, '33-barang-lain'); await btn(s, 'Kirim laporan').click(); await s.getByText('Laporan terkirim').waitFor();
  await go(o, U.cf + '/'); await o.getByText('Bahan rusak belum ada harga').waitFor(); await o.waitForTimeout(400); await shot(o, '34-belum-harga'); await go(o, U.st + '/periksa'); await btn(o, 'Isi harga').click(); await o.getByRole('dialog').locator('input').first().fill('1500'); await o.getByText('Rp18.000').waitFor(); await shot(o, '35-isi-harga'); await btn(o, 'Simpan harga').click(); await o.getByText(/Harga tersimpan/).waitFor(); check((await call('cf', 'owner', 'GET', `dashboard?from=${today}&to=${today}`)).food_waste.total === 18000, '8. Barang tanpa harga masuk setelah Admin mengisi harga');
});
await step('15 pemisahan cabang', async () => {
  const r = []; for (const [a, p, q] of [['hr', 8094, 'today'], ['pos', 8092, 'me'], ['inv', 8091, 'items'], ['st', 8095, 'home']]) r.push((await raw(a, p, 'staff', 'GET', q, null, '2')).s); check(r.every((x) => x === 403), '15. Karyawan cabang 1 meminta data cabang 2: ditolak', r.join(' '));
  const a = await raw('cf', 8093, 'staff', 'GET', 'dashboard', null, '1'); check(a.s === 403, '15. Karyawan tidak bisa membuka Cashflow');
  await go(t, U.hr + '/'); await btn(t, 'Absen Masuk').waitFor(); await shot(t, '36-staf-cabang2'); await go(t, U.st + '/barang'); await t.getByText('CV Sumber').waitFor(); await t.waitForTimeout(400); check(!(await t.getByText('Pasar Terong').count()), '15. Karyawan cabang 2 hanya melihat barang cabangnya'); await shot(t, '37-barang-cabang2');
  await go(o, U.inv + '/stok'); await o.locator('.outlet-pick select').selectOption('2'); await o.waitForTimeout(1800); await shot(o, '38-stok-cabang2'); check(/Cabang Sudirman/.test(await o.locator('.outlet-pick').innerText()), '15. Owner pindah cabang lewat pilihan di atas'); await o.locator('.outlet-pick select').selectOption('all'); await o.waitForTimeout(1800); await shot(o, '39-stok-semua');
  await go(o, U.pos + '/kasir'); await o.waitForTimeout(1200); await shot(o, '40-kasir-semua'); check((await raw('pos', 8092, 'owner', 'POST', 'shifts', { opening_cash: '0' }, 'all')).j.error?.code === 'outlet_required', '15. Semua cabang: hanya bisa melihat, mencatat harus pilih cabang');
  await o.context().addCookies([{ name: 'vdos_outlet', value: '1', domain: '127.0.0.1', path: '/' }]);
});
await step('1 nonaktif dan hapus', async () => {
  const emp = (await call('hr', 'owner', 'GET', 'employees', null, '2')).items?.find((x) => /Kedua/.test(x.full_name)) || (await call('hr', 'owner', 'GET', 'employees', null, '2')).find?.((x) => /Kedua/.test(x.full_name));
  await o.context().addCookies([{ name: 'vdos_outlet', value: '2', domain: '127.0.0.1', path: '/' }]); await go(o, U.hr + '/karyawan/' + emp.id); await btn(o, 'Nonaktifkan').click(); await btn(o, /Aktifkan/).waitFor(); check(true, '1. Karyawan dinonaktifkan'); await shot(o, '42-nonaktif');
  await btn(o, 'Hapus').click(); await o.getByText('Ketik nama').waitFor(); check(await o.getByRole('dialog').getByRole('button', { name: /Hapus/ }).last().isDisabled(), '1. Hapus terkunci sebelum nama diketik'); await o.getByRole('dialog').locator('input').first().fill('Staff Kedua'); await shot(o, '43-hapus'); await o.getByRole('dialog').getByRole('button', { name: /Hapus/ }).last().click(); await o.getByText(/sudah dihapus/).waitFor(); await o.waitForTimeout(500); await shot(o, '44-setelah-hapus'); check(!(await o.getByRole('link', { name: /Staff Kedua/ }).count()), '1. Karyawan terhapus dari daftar'); check((await raw('hr', 8094, 'staff2', 'GET', 'today', null, '2')).s >= 400, '1. Akun yang dihapus tidak bisa masuk');
});
check(!errs.length, 'Tanpa error JavaScript', errs.slice(0, 5).join(' | '));
jam('1'); await br.close(); console.log(`${ok} PASS, ${no} FAIL`);
