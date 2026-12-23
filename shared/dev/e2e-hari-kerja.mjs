// Browser test of one real working day: location, selfie, report photos, cashier gate, deliveries, stock count, stock report, clock-out, payroll with proof, PDF payslip.
// Run:  bash shared/dev/up.sh && node POS/tests/e2e-seed.mjs && node shared/dev/seed.mjs && node shared/dev/e2e-hari-kerja.mjs
import { createRequire } from 'node:module'; import fs from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { fileURLToPath } from 'node:url';
import { call, today, PHONE_UA } from './seed.mjs';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'hari-kerja') + '/'; fs.mkdirSync(OUT, { recursive: true });
const HR = 'http://127.0.0.1:8094/#', ST = 'http://127.0.0.1:8095/#';
let ok = 0, no = 0; const check = (c, l, d = '') => { console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' — ' + d)); c ? ok++ : no++; };
const br = await chromium.launch({ channel: 'msedge', args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] });
const errs = [];
async function open(user, w = 360, geo) {
  const ctx = await br.newContext({ viewport: { width: w, height: w === 360 ? 740 : 850 }, hasTouch: w === 360, isMobile: w === 360, userAgent: w === 360 ? PHONE_UA : undefined, permissions: ['camera', 'geolocation'], geolocation: geo, acceptDownloads: true });
  await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); document.addEventListener('DOMContentLoaded', () => { const s = document.createElement('style'); s.textContent = '.dev-banner{display:none!important}'; document.head.append(s); }); }, user);
  const p = await ctx.newPage(); p.setDefaultTimeout(9000);
  p.on('pageerror', (e) => errs.push(user + ': ' + e.message)); p.on('console', (m) => m.type() === 'error' && !/Failed to load/.test(m.text()) && errs.push(user + ': ' + m.text()));
  return { ctx, p };
}
const btn = (p, n, o = {}) => p.getByRole('button', { name: n, ...o }).last();
const shot = (p, n) => p.screenshot({ path: OUT + n + '.png' });
async function snap(p, done, name) { await p.locator('.shutter:not([disabled])').waitFor(); await p.waitForTimeout(300); if (name) await shot(p, name + '-kamera'); await p.locator('.shutter').click(); await p.locator('.fs-bottom .btn-primary').waitFor(); if (name) await shot(p, name + '-hasil'); await p.locator('.fs-bottom .btn-primary').click(); await p.locator('.fs').waitFor({ state: 'detached' }); }
const shop = { latitude: -5.147665, longitude: 119.432732, accuracy: 12 };
const step = async (l, f) => { try { await f(); } catch (e) { let i = 0; for (const c of br.contexts()) for (const p of c.pages()) await p.screenshot({ path: OUT + 'GAGAL-' + l.replace(/\W+/g, '-') + '-' + i++ + '.png' }).catch(() => {}); check(false, l, e.message.split('\n').slice(0, 3).join(' ')); } };

const { p: o } = await open('owner', 360, shop);
await step('lokasi', async () => {
  await o.goto(HR + '/pengaturan'); await btn(o, 'Pakai lokasi saya sekarang').click(); await o.getByText('Titik toko sudah diatur').waitFor(); await shot(o, '01-lokasi');
  await btn(o, 'Simpan aturan').click(); await o.getByText('Aturan tersimpan.').waitFor(); check(true, 'Owner mengatur titik toko dari GPS');
  await btn(o, 'Isi dari Google Maps').click(); await o.locator('.card-body input').first().fill('https://www.google.com/maps/place/X/@-5.10,119.40,17z/data=!3d-5.147700!4d119.432800'); await btn(o, 'Pakai titik ini').click();
  await o.getByText('-5.147700, 119.432800').waitFor(); await btn(o, 'Batal').click(); check(true, 'Link Google Maps terbaca, Batal mengembalikan');
});
await step('contoh foto', async () => {
  await o.goto(HR + '/daftar-tugas'); await btn(o, 'Tugas baru').click(); await o.getByLabel('Nama tugas').fill('Foto area kasir');
  await o.getByRole('dialog').locator('input[type=file]').setInputFiles({ name: 'a.png', mimeType: 'image/png', buffer: fs.readFileSync(path.join(ROOT, 'Karyawan/public/assets/logo.png')) });
  await o.locator('.crop-stage img').waitFor(); await o.waitForTimeout(400); await shot(o, '02-crop'); await btn(o, 'Pakai foto').click(); await o.locator('.crop-stage').waitFor({ state: 'detached' });
  await shot(o, '03-tugas-baru'); await btn(o, 'Simpan').click(); await o.locator('li', { hasText: 'Foto area kasir' }).locator('img').waitFor(); check(true, 'Tugas baru dengan contoh foto 1:1 sekaligus');
});
const far = await open('staff', 360, { latitude: -5.16, longitude: 119.45, accuracy: 10 }); const s = far.p;
await step('absen jauh', async () => {
  await s.goto(HR + '/'); await btn(s, 'Absen Masuk').click(); await s.getByText('Anda di luar lokasi toko').waitFor(); await shot(s, '04-luar-lokasi');
  check(await btn(s, 'Ambil foto wajah').isDisabled(), 'Di luar lokasi: tombol foto terkunci');
  await far.ctx.setGeolocation(shop); await btn(s, 'Coba lagi').click(); await s.getByText('Lokasi sesuai').waitFor(); await shot(s, '05-lokasi-ok');
  await btn(s, 'Ambil foto wajah').click(); await snap(s, '', '06-selfie'); await s.getByText(/Absen Masuk tercatat/).waitFor(); await s.waitForTimeout(700); await shot(s, '07-hari-ini'); check(true, 'Absen masuk dengan lokasi + selfie');
});
await step('laporan buka', async () => {
  await call('pos', 'staff', 'POST', 'shifts', { opening_cash: '100000' }); // the cashier is step 2, before the report
  await s.goto(HR + '/laporan/opening'); await s.getByText('Nyalakan lampu dan AC').click(); await s.waitForTimeout(600);
  for (const t of ['Foto etalase roti', 'Foto area kasir']) { const c = s.locator('.task', { hasText: t }); await c.getByRole('button', { name: 'Ambil foto' }).click(); await snap(s); await c.locator('.photo-row img').waitFor(); }
  await shot(s, '08-laporan'); for (const t of ['Foto etalase roti', 'Foto area kasir']) { await s.locator('.task', { hasText: t }).locator('input[type=checkbox]').click(); await s.waitForTimeout(700); }
  await btn(s, 'Kirim laporan').click(); await s.getByText(/Dikirim oleh/).waitFor(); check(true, 'Laporan buka toko terkirim');
});
await step('barang datang', async () => {
  await s.goto(ST + '/barang'); await s.getByText('CV Sumber').click(); await s.getByText('Dipesan').first().waitFor(); await s.waitForTimeout(400); await shot(s, '09-cek-barang');
  await s.locator('.line', { hasText: 'Roti tawar' }).getByRole('button', { name: 'Sesuai' }).click(); await s.locator('.line.good').waitFor();
  await s.locator('.line', { hasText: 'Susu' }).getByRole('button', { name: 'Ada masalah' }).click(); await s.getByRole('radio', { name: /Kurang/ }).click(); await s.getByRole('dialog').locator('input[inputmode=decimal]').fill('3,5'); await shot(s, '10-masalah'); await btn(s, 'Simpan').click(); await s.getByText('Datang 3,5 l, kurang 1,5 l').waitFor(); check(true, 'Kurang: 3,5 dari 5 liter');
  await s.locator('.line', { hasText: 'Kemasan' }).getByRole('button', { name: 'Ada masalah' }).click(); await s.getByRole('radio', { name: /rusak/ }).click(); const q = s.getByRole('dialog').locator('input[inputmode=decimal]'); await q.nth(0).fill('90'); await q.nth(1).fill('10'); await btn(s, 'Simpan').click(); await s.getByText('Foto dulu barang yang rusak.').waitFor(); await btn(s, /Foto barang yang rusak/).click(); await snap(s); await s.getByRole('dialog').locator('.photo-row img').waitFor(); await btn(s, 'Simpan').click(); await s.getByText('90 pcs bagus, 10 pcs rusak').waitFor(); check(true, 'Rusak wajib foto');
  await btn(s, 'Kirim hasil cek').click(); await s.locator('.line.missing').waitFor(); check(true, 'Belum lengkap ditandai'); await s.locator('.line', { hasText: 'Keju' }).getByRole('button', { name: 'Sesuai' }).click(); await s.waitForTimeout(700);
  await s.locator('#foto-barang').getByRole('button', { name: 'Ambil foto' }).click(); await snap(s); await s.locator('#foto-barang img').waitFor(); await shot(s, '11-siap-kirim'); await btn(s, 'Kirim hasil cek').click(); await s.getByText('Hasil cek terkirim').waitFor(); check(true, 'Hasil cek terkirim');
});
await step('hitung', async () => {
  await s.goto(ST + '/hitung'); await s.getByLabel('Jumlah Roti tawar').fill('55'); await s.locator('.line', { hasText: 'Roti tawar' }).getByText('Tersimpan').waitFor();
  await s.getByLabel('Jumlah Susu').fill('1500'); await s.reload(); await s.locator('.line', { hasText: 'Susu' }).getByText('Tersimpan', { exact: true }).waitFor(); check(await s.getByLabel('Jumlah Susu').inputValue() === '1500', 'Angka tidak hilang walau halaman ditutup mendadak');
  await s.locator('.line', { hasText: 'Keju' }).getByRole('button', { name: 'Habis' }).click(); await s.locator('.line', { hasText: 'Keju' }).getByText('Tersimpan', { exact: true }).waitFor(); await s.waitForTimeout(500); await shot(s, '12-hitung'); await btn(s, 'Kirim hitungan').click(); await s.getByText('Sudah dikirim').waitFor(); check(true, 'Hitungan stok terkirim');
});
await step('lapor', async () => {
  await s.goto(ST + '/lapor'); await btn(s, 'Buat laporan').click(); await s.getByRole('radio', { name: /Rusak/ }).click(); await btn(s, 'Pilih barang').click(); await s.getByRole('dialog').last().getByText('Meses').click(); await s.getByLabel('Berapa yang rusak?').last().fill('250'); await btn(s, 'Ambil foto').click(); await snap(s); await shot(s, '13-lapor'); await btn(s, 'Kirim laporan').click(); await s.getByText('Laporan terkirim').waitFor(); await s.locator('.line', { hasText: 'Meses' }).locator('img').waitFor(); check(true, 'Lapor stok rusak + foto');
});
await step('periksa', async () => {
  await o.goto(ST + '/'); await o.waitForTimeout(700); await shot(o, '14-beranda-owner'); await o.goto(ST + '/periksa'); await o.getByText('CV Sumber').waitFor(); await o.waitForTimeout(500); await shot(o, '15-periksa'); await o.getByText('CV Sumber').click(); await btn(o, 'Setujui').click(); await o.getByRole('dialog').getByRole('button', { name: 'Setujui' }).click(); await o.getByText(/sudah masuk stok/).first().waitFor(); check(true, 'Owner setujui barang datang');
  const m = (await call('inv', 'owner', 'GET', 'items')).find((i) => i.name === 'Roti tawar'); check(Number(m.on_hand ?? m.stock?.on_hand) === 100, 'Stok roti 60 → 100', JSON.stringify(m).slice(0, 200));
  await o.goto(ST + '/periksa'); await o.locator('section', { hasText: 'Hitung stok' }).locator('a').click(); await o.getByText('Dihitung').first().waitFor(); await o.waitForTimeout(400); await shot(o, '16-periksa-hitung'); await btn(o, 'Setujui').click(); await o.getByRole('dialog').getByRole('button', { name: 'Setujui' }).click(); await o.locator('.alert-success').waitFor(); check(true, 'Owner setujui hitungan');
  await o.goto(ST + '/periksa'); await btn(o, 'Isi harga').click(); await o.getByRole('dialog').locator('input').first().fill('40000'); await o.getByRole('dialog').locator('select').selectOption('kg'); await o.getByText('Rp10.000').waitFor(); await btn(o, 'Simpan harga').click(); await o.getByText(/Harga tersimpan/).waitFor(); await o.getByRole('dialog').waitFor({ state: 'detached' }); await o.waitForTimeout(700); await btn(o, 'Sudah ditangani').click(); await btn(o, 'Ya, sudah').click(); await o.getByText('Semua sudah diperiksa').waitFor(); check(true, 'Laporan ditandai selesai, antrean kosong');
});
await step('tutup & pulang', async () => {
  const sh = (await call('pos', 'staff', 'GET', 'shifts/current')).shift; await call('pos', 'staff', 'POST', `shifts/${sh.id}/close`, { counted_cash: '100000' });
  await s.goto(HR + '/laporan/closing'); await s.getByText('Bersihkan meja').click(); await s.waitForTimeout(700); const c = s.locator('.task', { hasText: 'Kunci pintu' }); await c.getByRole('button', { name: 'Ambil foto' }).click(); await snap(s); await c.locator('.photo-row img').waitFor(); await c.locator('input[type=checkbox]').click(); await s.waitForTimeout(700); await btn(s, 'Kirim laporan').click(); await s.getByText(/Dikirim oleh/).waitFor();
  await s.goto(HR + '/'); await btn(s, 'Absen Pulang').click(); await btn(s, 'Ambil foto wajah').click(); await snap(s); await s.getByText(/Sesi kerja selesai/).waitFor(); await s.waitForTimeout(400); await shot(s, '17-selesai'); check(true, 'Absen pulang');
});
await step('gaji', async () => {
  await o.goto(HR + '/admin'); await o.locator('button.list-item', { hasText: 'Staff Uji' }).first().click(); await o.getByRole('dialog').locator('.evidence img').first().waitFor(); await o.waitForTimeout(500); await shot(o, '18-detail'); await o.keyboard.press('Escape'); await o.waitForTimeout(150);
  await o.goto(HR + '/penggajian'); await btn(o, 'Hitung gaji').click(); const d = o.getByRole('dialog').locator('input[type=date]'); await d.nth(0).fill(today); await d.nth(1).fill(today); await btn(o, 'Hitung', { exact: true }).click(); await btn(o, 'Sahkan gaji').click(); await btn(o, 'Sahkan', { exact: true }).click(); await o.getByText('Gaji disahkan').waitFor();
  await o.locator('.list-item', { hasText: 'Staff Uji' }).click(); await btn(o, 'Catat bayar').click(); await o.getByRole('dialog').last().locator('input[type=file]').setInputFiles(path.join(ROOT, 'Karyawan/public/assets/logo.png')); await o.locator('.photo-pick img').waitFor(); await shot(o, '19-bayar'); await btn(o, 'Simpan').click(); await o.getByText('Pembayaran tercatat').waitFor(); await o.locator('.pay-line img').waitFor(); await shot(o, '20-slip-admin'); check(true, 'Gaji dibayar dengan bukti');
  await s.goto(HR + '/gaji'); await s.getByRole('button', { name: /Lunas/ }).click(); await s.locator('.pay-line img').waitFor(); await shot(s, '21-slip-staf'); const [dl] = await Promise.all([s.waitForEvent('download'), btn(s, /Unduh slip/).click()]); await dl.saveAs(OUT + 'slip.pdf'); check(fs.readFileSync(OUT + 'slip.pdf').subarray(0, 5).toString() === '%PDF-', 'Karyawan mengunduh slip PDF');
});
check(!errs.length, 'Tanpa error JavaScript', errs.slice(0, 5).join(' | '));
await br.close(); console.log(`${ok} PASS, ${no} FAIL`);
