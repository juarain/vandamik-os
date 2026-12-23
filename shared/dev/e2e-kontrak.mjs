// Browser test of Van Damik Kontrak: the owner works on a desktop, the candidates on phones, sign-in through the real Portal.
// Run:  CABANG=2 bash shared/dev/up.sh && node shared/dev/e2e-kontrak.mjs
import { createRequire } from 'node:module'; import fs from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { execFileSync } from 'node:child_process'; import { fileURLToPath } from 'node:url';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'kontrak') + '/'; fs.rmSync(OUT, { recursive: true, force: true }); fs.mkdirSync(OUT, { recursive: true });
const CT = 'http://127.0.0.1:8097', PT = 'http://127.0.0.1:8190';
let ok = 0, no = 0; const check = (c, l, d = '') => { console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' — ' + d)); c ? ok++ : no++; };
const br = await chromium.launch({ channel: 'msedge' }); const errs = [], pages = {}, wide = [];
async function open(name, phone, x = {}) {
  const ctx = await br.newContext({ ...(phone ? { viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true, deviceScaleFactor: 2 } : { viewport: { width: 1366, height: 800 } }), acceptDownloads: true, permissions: ['clipboard-read', 'clipboard-write'], ...x });
  const p = await ctx.newPage(); p.setDefaultTimeout(9000); pages[name] = p;
  p.on('pageerror', (e) => errs.push(name + ': ' + e.message)); p.on('console', (m) => m.type() === 'error' && !/Failed to load/.test(m.text()) && errs.push(name + ': ' + m.text()));
  return p;
}
const btn = (p, n, x = {}) => p.getByRole('button', { name: n, ...x }).last();
const shot = async (p, n, full = true) => { const w = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth); if (w > 0) wide.push(n + ' +' + w); await p.screenshot({ path: OUT + n + '.png', fullPage: full }); };
const step = async (l, f) => { try { await f(); } catch (e) { for (const [k, p] of Object.entries(pages)) await p.screenshot({ path: OUT + 'zz-' + l.replace(/\W+/g, '_') + '-' + k + '.png' }).catch(() => {}); check(false, l, e.message.split('\n').slice(0, 5).join(' ')); } };
async function login(p, who) {
  await p.goto(CT + '/').catch(() => {}); await p.waitForURL(/8190/); await p.locator('input[type=email], input[name=email]').fill(who + '@contoh.test'); await p.locator('input[type=password]').fill('DevOwner123!');
  await p.locator('button[type=submit]').click(); await p.waitForTimeout(900); await p.goto(CT + '/').catch(() => {}); await p.waitForURL(/8097/); await p.waitForLoadState();
}
const go = async (p, hash) => { await p.goto(CT + '/#' + hash); await p.waitForTimeout(250); };
// test pictures are drawn by the browser itself
const art = await open('art');
const picture = async (h, w, ht, omit) => { await art.setViewportSize({ width: w, height: ht }); await art.setContent(h); return art.screenshot({ omitBackground: omit, type: 'png' }); };
const SIG = { name: 'ttd.png', mimeType: 'image/png', buffer: await picture('<body style="margin:0;background:transparent"><svg width=600 height=240><path d="M30 170C120 10 150 40 130 180S260 60 300 130 380 190 420 90 520 60 570 150" fill=none stroke="#112" stroke-width=9 /></svg>', 600, 240, true) };
const KTP = { name: 'ktp.png', mimeType: 'image/png', buffer: await picture('<body style="margin:0;background:#9cc4e4;font:28px Arial;padding:40px"><b>CONTOH UJI (BUKAN KTP ASLI)</b><p>NIK 5103012304990001<p>Nama BUDI SANTOSO</body>', 1000, 630, false) };
const o = await open('owner'), b = await open('budi', true), a = await open('admin', true);

await step('login', async () => {
  await login(o, 'owner'); await o.getByText('Total kontrak dibuat').waitFor(); await shot(o, '01-ringkasan-kosong');
  check(await o.getByText('Siapkan dulu sebelum menerbitkan kontrak').isVisible(), 'Login lewat Portal, ringkasan kosong menunjukkan yang harus disiapkan');
});
await step('pengaturan', async () => {
  await go(o, '/pengaturan');
  for (const [l, v] of [['Nama perusahaan atau badan usaha', 'Warung Van Damik'], ['Nama pemilik atau wakil perusahaan', 'Pemilik Uji'], ['Jabatan penandatangan', 'Pemilik']]) await o.getByLabel(l).fill(v);
  check(await o.getByLabel('Alamat perusahaan').count() === 0 && await o.getByLabel('Kota pembuatan kontrak').count() === 0 && await o.getByText('diambil dari data cabang').isVisible(), 'Pengaturan perusahaan tanpa "Alamat perusahaan" dan "Kota pembuatan kontrak" (diambil dari cabang)');
  await btn(o, 'Simpan data perusahaan').click(); await o.getByText('Data perusahaan tersimpan.').waitFor();
  const file = o.locator('input[type=file][accept="image/png"]');
  await file.setInputFiles({ name: 'x.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('x') }); await o.getByText('Pilih file PNG').waitFor(); check(true, 'Tanda tangan perusahaan selain PNG ditolak');
  await file.setInputFiles(SIG); await o.getByRole('dialog').waitFor(); await shot(o, '02-pratinjau-ttd', false); await btn(o, 'Pakai', { exact: true }).click(); await o.getByText('Versi 1 atas nama').waitFor();
  check(true, 'Tanda tangan perusahaan terunggah dan aktif'); await o.waitForTimeout(400); await shot(o, '03-pengaturan');
});
await step('cabang', async () => {
  await go(o, '/cabang'); await btn(o, 'Tambah cabang').click(); await o.getByLabel('Nama cabang').fill('Cabang Buduk'); await btn(o, 'Tambah', { exact: true }).click(); await o.getByText('Data cabang untuk kontrak').waitFor();
  await btn(o, 'Simpan data cabang').click(); await o.locator('.field .error').first().waitFor(); check((await o.locator('.field .error').count()) >= 5, 'Data cabang wajib: kesalahan tampil di tiap isian');
  await o.getByLabel('Alamat lengkap').fill('Jl. Raya Buduk No. 9, Buduk'); await o.getByLabel('Provinsi').selectOption({ label: 'Bali' }); await o.getByLabel('Kabupaten/kota').selectOption({ label: 'Kabupaten Badung' }); await o.getByLabel(/Kecamatan/).selectOption({ label: 'Mengwi' });
  check(await o.getByLabel('Aturan istirahat').count() === 0, 'Form cabang tanpa "Aturan istirahat"');
  await o.getByLabel('Nama penanggung jawab cabang').fill('Penanggung Uji');
  for (const d of ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu']) await o.getByRole('button', { name: d, exact: true }).click();
  check(await o.locator('.days button.on').count() === 6, 'Hari kerja dipilih dengan chip Senin–Minggu');
  for (const [l, v] of [['Jam buka', '8'], ['Jam tutup', '2200'], ['Jam masuk', '17.00'], ['Jam selesai', '01:00']]) { await o.getByLabel(l, { exact: true }).fill(v); await o.getByLabel(l, { exact: true }).blur(); }
  check(await o.getByLabel('Jam buka', { exact: true }).inputValue() === '08:00' && await o.getByLabel('Jam tutup', { exact: true }).inputValue() === '22:00' && await o.getByLabel('Jam masuk', { exact: true }).inputValue() === '17:00', 'Jam diketik bebas menjadi format 24 jam (08:00, 22:00, 17:00)');
  check(await o.getByText(/Selesai keesokan harinya.*8 jam/).isVisible(), 'Jam kerja lewat tengah malam diterima dan dijelaskan (keesokan harinya, 8 jam)');
  await o.getByLabel('Jam masuk', { exact: true }).fill('08:00'); await o.getByLabel('Jam selesai', { exact: true }).fill('16:00');
  await btn(o, 'Simpan data cabang').click(); await o.getByText('Data cabang tersimpan').waitFor(); await shot(o, '04-cabang'); await go(o, '/cabang');
  await o.locator('main li', { hasText: 'Cabang Buduk' }).getByText('Lengkap', { exact: true }).waitFor(); check(true, 'Cabang baru dibuat dan lengkap tanpa mengubah kode'); await shot(o, '05-daftar-cabang');
  await o.goto(PT + '/cabang'); await o.getByText('Cabang Buduk').first().waitFor(); check(true, 'Cabang baru juga ada di Portal');
});

await step('preview template', async () => {
  const count = async () => (await o.evaluate(async () => { const lib = await import('/assets/js/lib.js'); return (await lib.api('contracts')).total; }));
  await go(o, '/template'); const before = await count(); await o.locator('main a.list-item').first().click(); await btn(o, 'Lihat Preview').waitFor();
  const [tab] = await Promise.all([o.context().waitForEvent('page'), btn(o, 'Lihat Preview').click()]);
  pages.preview = tab; tab.on('pageerror', (e) => errs.push('preview: ' + e.message));
  await tab.locator('.doc').waitFor(); await tab.waitForTimeout(400);
  check(await tab.getByLabel('Cabang').inputValue() !== '' && /Cabang Buduk/.test(await tab.getByLabel('Cabang').locator('option:checked').innerText()), 'Preview memilih cabang yang datanya lengkap');
  const t = await tab.locator('.doc').innerText();
  check(/diisi calon karyawan/.test(t) && /diisi saat membuat kontrak/.test(t) && !/belum diisi/.test(t) && /Cabang Buduk|Jl\. Raya Buduk/.test(t) && !/\{\{/.test(t), 'Preview template terbuka di tab baru: placeholder aman + data cabang');
  check(/Pasal\s+\d+/.test(t) && /Pihak Pertama/.test(t) && /Pihak Kedua/.test(t) && /Badung, /.test(t), 'Preview memuat pasal, para pihak, tempat-tanggal, dan area tanda tangan');
  check(!/stirahat/.test(t), 'Preview tanpa aturan istirahat');
  check(await tab.getByText('Preview saja.').isVisible() && await tab.getByRole('button', { name: /Simpan|Generate|Kirim/ }).count() === 0, 'Preview hanya-baca: tidak ada tombol simpan/kirim');
  await shot(tab, '05a-preview-template');
  await tab.getByRole('button', { name: 'Simulasi sudah ditandatangani' }).click(); await tab.locator('.sim-sign').first().waitFor();
  check(await tab.locator('.sim-sign').count() === 2 && await tab.getByText('SIMULASI.').isVisible() && await tab.getByRole('button', { name: 'Unduh PDF' }).isDisabled(), 'Simulasi tanda tangan diberi tanda SIMULASI dan tidak bisa diunduh');
  await shot(tab, '05b-preview-simulasi');
  await tab.getByRole('button', { name: 'Sebelum tanda tangan' }).click();
  const [dl] = await Promise.all([tab.waitForEvent('download'), tab.getByRole('button', { name: 'Unduh PDF' }).click()]); await dl.path();
  check(dl.suggestedFilename().endsWith('.pdf'), 'Preview bisa diunduh sebagai PDF draf');
  await tab.emulateMedia({ media: 'print' }); await tab.waitForTimeout(200);
  check(await tab.locator('.preview-bar').isHidden(), 'Saat dicetak, tombol-tombol preview disembunyikan'); await tab.screenshot({ path: OUT + '05c-preview-cetak.png', fullPage: true }); await tab.emulateMedia({ media: 'screen' });
  check(await count() === before, 'Membuka preview tidak membuat kontrak baru');
  await tab.close(); delete pages.preview;
});

let url = '', id = '';
async function make(name, pics) {
  await go(o, '/kontrak'); await go(o, '/kontrak/baru'); await o.getByRole('radio', { name: /Cabang Buduk/ }).click(); if (pics) await shot(o, '06-pilih-cabang'); await btn(o, 'Lanjut').click();
  for (const [l, v] of [['Nama calon karyawan', name], [/WhatsApp/, '0812 3456 7890'], ['Jabatan', 'Barista'], ['Gaji per bulan', '2750000'], ['Tanggal mulai bekerja', '2027-01-04']]) await o.getByLabel(l).fill(v);
  await o.getByRole('radio', { name: /^PKWT\s?Kontrak/ }).click(); await o.getByLabel('Lama kontrak (bulan)').fill('6'); await o.waitForTimeout(500);
  for (const f of await o.locator('section.card', { hasText: 'Isian kontrak' }).locator('input').all()) await f.fill('1');
  if (pics) await shot(o, '07-pekerjaan');
  await btn(o, 'Simpan dan periksa').click(); await o.locator('.doc').waitFor(); await o.waitForTimeout(400);
}
async function issue() { await btn(o, 'Generate Link Kontrak').click(); await o.getByRole('dialog').getByRole('button', { name: 'Generate Link Kontrak' }).click(); await o.getByText('Link calon karyawan').waitFor(); await o.waitForTimeout(400); }
await step('buat kontrak', async () => {
  await make('Budi Santoso', true); await shot(o, '08-periksa'); const t = await o.locator('.doc').innerText();
  check(/Barista/.test(t) && /2\.750\.000/.test(t) && /Buduk/.test(t) && !/\{\{/.test(t), 'Preview berisi data pekerjaan dan cabang, tanpa kode isian tersisa');
  await btn(o, 'Edit isi kontrak').click(); const h = o.getByRole('dialog'); await h.locator('.sec-head button').first().click(); await h.getByLabel('Judul pasal').fill('Posisi Kerja Uji'); await shot(o, '09-edit-isi', false); await btn(h, 'Simpan').click();
  await o.locator('.doc').getByText('Posisi Kerja Uji').waitFor(); check(true, 'Isi kontrak bisa diubah hanya untuk kontrak ini');
  await btn(o, 'Generate Link Kontrak').click(); await o.waitForTimeout(250); await shot(o, '10-terbitkan', false); await btn(o, 'Batal').click(); await issue();
  await btn(o, 'Salin link').click(); await o.getByText('Link disalin').waitFor(); url = await o.evaluate(() => navigator.clipboard.readText()); id = o.url().split('/').pop();
  check(/\/kontrak\/warung-van-damik\/budi-santoso#[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}$/.test(url), 'Link rapi memakai nama perusahaan dan nama karyawan', url.replace(/#.*/, '')); await shot(o, '11-detail-menunggu');
  const wa = await o.getByRole('link', { name: 'Kirim WhatsApp' }).getAttribute('href'); check(wa.startsWith('https://wa.me/6281234567890?text='), 'Tombol WhatsApp memakai nomor calon karyawan');
});

const nextStep = (p) => btn(p, 'Lanjut').click();
async function draw(p) {
  const c = p.locator('.pad canvas'); await c.scrollIntoViewIfNeeded(); const r = await c.boundingBox(); const at = (x, y) => [r.x + r.width * x, r.y + r.height * y];
  await p.mouse.move(...at(0.12, 0.7)); await p.mouse.down(); for (const [x, y] of [[0.2, 0.2], [0.3, 0.75], [0.4, 0.3], [0.5, 0.7], [0.62, 0.35], [0.72, 0.65], [0.86, 0.4]]) await p.mouse.move(...at(x, y), { steps: 6 });
  await p.mouse.up(); await p.waitForTimeout(150);
}
const born = async (p, prov, d, m, y) => { await p.getByLabel('Provinsi tempat lahir').selectOption({ label: prov }); await p.getByLabel('Tanggal', { exact: true }).selectOption(d); await p.getByLabel('Bulan').selectOption(m); await p.getByLabel('Tahun').selectOption(y); };
await step('calon karyawan', async () => {
  await b.goto(url.replace(/#.*/, '')); await b.getByText('Masukkan kode akses').waitFor(); await shot(b, '20-tanpa-kode'); await b.getByLabel('Kode akses').fill('AAAA-BBBB-CCCC'); await btn(b, 'Buka kontrak').click(); await b.getByText('tidak cocok').first().waitFor(); check(true, 'Alamat tanpa kode dan kode salah tidak membuka apa pun');
  await b.goto('about:blank'); await b.goto(url); await b.getByText('Kontrak kerja untuk').waitFor(); check(!b.url().includes('#'), 'Kode akses hilang dari kolom alamat setelah dibuka'); await shot(b, '21-data-diri');
  await nextStep(b); await b.locator('.field .error').first().waitFor(); check((await b.locator('.field .error').count()) === 4, 'Langkah 1 kosong: empat isian ditandai', String(await b.locator('.field .error').count()));
  await b.getByLabel('Nama lengkap').fill('  budi   SANTOSO '); await b.getByLabel('Nama panggilan').fill('budi'); await born(b, 'Bali', '23', '04', '1999');
  await b.reload(); await b.getByLabel('Nama lengkap').waitFor(); check((await b.getByLabel('Nama lengkap').inputValue()).includes('SANTOSO') && (await b.getByLabel('Tahun').inputValue()) === '1999', 'Muat ulang halaman: isian tidak hilang'); await nextStep(b);
  await b.getByRole('heading', { name: 'Alamat dan nomor WhatsApp' }).waitFor(); check(await b.getByLabel('Kabupaten/kota').isDisabled(), 'Kabupaten terkunci sampai provinsi dipilih');
  await b.getByLabel('Provinsi').selectOption({ label: 'Bali' }); await b.getByLabel('Kabupaten/kota').selectOption({ label: 'Kabupaten Badung' }); await b.getByLabel('Kecamatan').selectOption({ label: 'Mengwi' });
  await b.getByLabel('Alamat', { exact: true }).fill('jln raya buduk no 7 rt 2 rw 1'); await b.getByLabel('Nomor WhatsApp').fill('123'); await nextStep(b); await b.getByText('Nomor WhatsApp tidak valid').waitFor(); check(true, 'Nomor WhatsApp salah ditolak');
  await b.getByLabel('Nomor WhatsApp').fill('0812-3456-7890'); await shot(b, '22-alamat'); await nextStep(b); await b.getByRole('heading', { name: 'Dokumen identitas' }).waitFor(); await shot(b, '23-identitas-kosong');
  await b.getByRole('radio', { name: /^KTP/ }).click(); await b.getByLabel('NIK').fill('51030123049900'); await btn(b, 'Periksa data').click(); await b.getByText('NIK harus 16 angka').waitFor(); check(await b.getByText('Foto KTP belum diambil.').isVisible(), 'NIK kurang angka dan foto kosong ditandai');
  const file = b.locator('input[type=file]').last();
  await file.setInputFiles({ name: 'virus.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('<?php echo 1;') }); await b.getByText('tidak bisa dibaca').waitFor(); check(true, 'File yang bukan foto ditolak');
  await file.setInputFiles(KTP); await b.locator('.id-photo').waitFor(); await b.getByLabel('NIK').fill('5103012304990001'); await b.waitForTimeout(300); await shot(b, '24-identitas'); await btn(b, 'Periksa data').click();
  await b.getByRole('heading', { name: 'Periksa data Anda' }).waitFor(); await b.waitForTimeout(200); await shot(b, '25-periksa'); check(await btn(b, 'Data sudah benar').isDisabled(), 'Saran penulisan harus dijawab dulu');
  for (let i = 0; i < 6 && await b.getByRole('button', { name: 'Pakai yang baru' }).count(); i++) { await b.getByRole('button', { name: 'Pakai yang baru' }).first().click(); await b.waitForTimeout(500); }
  const t = await b.locator('main').innerText(); check(/Budi Santoso/.test(t) && /Bali, 23 April 1999/.test(t) && /\+62 812-3456-7890/.test(t) && /Jl\. Raya Buduk/i.test(t), 'Penulisan dirapikan dan ditampilkan untuk dikonfirmasi', t.slice(0, 600)); await shot(b, '26-periksa-rapi'); await btn(b, 'Data sudah benar').click();
  await b.locator('.doc').waitFor(); const d = await b.locator('.doc').innerText(); check(/Budi Santoso/.test(d) && /Bali, 23 April 1999/.test(d) && /Posisi Kerja Uji/.test(d) && !/diisi calon|belum diisi/.test(d), 'Kontrak yang dibaca sudah lengkap berisi data karyawan'); await b.waitForTimeout(300); await shot(b, '27-baca');
  await o.reload(); await o.getByText('Menunggu Tanda Tangan').first().waitFor(); check(await o.getByText('Isian asli sebelum dirapikan').isVisible(), 'Admin melihat status baru dan isian asli'); await o.waitForTimeout(400); await shot(o, '12-detail-tanda-tangan');
  await btn(o, 'Lihat', { exact: true }).click(); await o.getByText('5103012304990001').waitFor(); await btn(o, 'Lihat foto KTP').click(); await o.waitForTimeout(700); check((await o.locator('img.photo-full').evaluate((i) => i.naturalWidth)) > 400, 'Admin bisa membuka NIK dan foto KTP'); await o.keyboard.press('Escape');
});
await step('tanda tangan', async () => {
  await b.reload(); await b.getByRole('heading', { name: 'Baca kontrak Anda' }).waitFor(); check(true, 'Muat ulang setelah kirim data: lanjut dari membaca kontrak'); await btn(b, 'Lanjut ke tanda tangan').click();
  await btn(b, 'Kirim tanda tangan').click(); await b.getByText('Centang kedua pernyataan').waitFor(); await b.getByText('Tulis tanda tangan Anda').waitFor(); check(true, 'Tidak bisa mengirim tanpa persetujuan dan tanda tangan'); await shot(b, '28-ttd-kosong');
  await draw(b); await btn(b, 'Hapus dan ulangi').click(); check(await b.getByText('Tanda tangan di sini').isVisible(), 'Tanda tangan bisa dihapus dan diulangi'); await draw(b); for (const c of await b.locator('.consent').all()) await c.click(); await shot(b, '29-ttd');
  await btn(b, 'Kirim tanda tangan').click(); await b.getByText('Tanda tangani kontrak ini?').waitFor(); await b.waitForTimeout(300); await shot(b, '30-konfirmasi', false);
  await btn(b, 'Ya, tanda tangani').click(); await b.getByRole('heading', { name: 'Kontrak sudah ditandatangani' }).waitFor(); await b.waitForTimeout(300); await shot(b, '31-selesai');
  const [dl] = await Promise.all([b.waitForEvent('download'), btn(b, 'Download salinan PDF').click()]); await dl.saveAs(OUT + 'kontrak-budi.pdf'); const f = fs.readFileSync(OUT + 'kontrak-budi.pdf'); check(f.subarray(0, 5).toString() === '%PDF-' && f.length > 20000, 'Karyawan mengunduh PDF final');
  await b.reload(); await b.getByRole('heading', { name: 'Kontrak sudah ditandatangani' }).waitFor(); check(true, 'Link yang sudah selesai hanya menampilkan salinan');
  await o.reload(); await o.getByText('Bukti tanda tangan').waitFor(); await o.waitForTimeout(400); await shot(o, '13-detail-selesai'); const [d2] = await Promise.all([o.waitForEvent('download'), btn(o, 'Download PDF').click()]); await d2.saveAs(OUT + 'admin.pdf'); check(fs.readFileSync(OUT + 'admin.pdf').equals(f), 'PDF admin sama persis dengan PDF karyawan');
});
await step('kartu pelajar dan link', async () => {
  await make('Siti Aminah'); await issue(); const link = () => o.locator('.link-card .link-box').innerText(); const first = await link(); const c = await open('siti', true);
  await c.goto(first); await c.getByLabel('Nama lengkap').fill('Siti Aminah'); await c.getByLabel('Nama panggilan').fill('Siti'); await born(c, 'Jawa Timur', '01', '02', '2009'); await nextStep(c);
  await c.getByRole('heading', { name: 'Alamat dan nomor WhatsApp' }).waitFor(); await c.getByLabel('Provinsi').selectOption({ label: 'Bali' }); await c.getByLabel('Kabupaten/kota').selectOption({ label: 'Kota Denpasar' }); await c.getByLabel('Kecamatan').selectOption({ index: 1 }); await c.getByLabel('Alamat', { exact: true }).fill('Jl. Melati No. 3'); await c.getByLabel('Nomor WhatsApp').fill('+62 813 1111 2222'); await nextStep(c);
  await c.getByRole('radio', { name: /Kartu pelajar/ }).click(); check(!(await c.getByLabel('NIK').count()), 'Kartu pelajar: NIK tidak diminta'); await c.locator('input[type=file]').last().setInputFiles(KTP); await c.locator('.id-photo').waitFor(); await btn(c, 'Periksa data').click(); await btn(c, 'Data sudah benar').click();
  await c.locator('.doc').waitFor(); check(/Kartu pelajar/.test(await c.locator('.doc').innerText()), 'Kontrak dengan kartu pelajar siap ditandatangani');
  await btn(o, 'Buat ulang link').click(); await btn(o, 'Buat link baru').click(); await o.getByText('Link baru sudah dibuat').waitFor(); await o.waitForTimeout(300); const second = await link(); check(first !== second, 'Link baru berbeda');
  await c.goto('about:blank'); await c.goto(first); await c.getByText('Link sudah tidak aktif').waitFor(); await shot(c, '32-link-mati'); check(true, 'Link lama langsung mati');
  await c.goto('about:blank'); await c.goto(second); await c.getByRole('heading', { name: 'Baca kontrak Anda' }).waitFor(); check(true, 'Link baru melanjutkan dari langkah terakhir');
  await btn(o, 'Nonaktifkan').click(); await o.getByRole('dialog').getByRole('button', { name: 'Nonaktifkan' }).click(); await o.getByText('Link sudah dinonaktifkan').waitFor(); await c.reload(); await c.getByText('Link sudah tidak aktif').waitFor(); check(true, 'Link dinonaktifkan: halaman calon karyawan tertutup');
  await o.locator('details.more summary').first().click(); await o.getByRole('menuitem', { name: 'Batalkan kontrak' }).click(); await o.getByRole('dialog').locator('textarea, input').first().fill('Batal bergabung'); await o.getByRole('dialog').getByRole('button', { name: 'Batalkan kontrak' }).click(); await o.getByText('Alasan: Batal bergabung').waitFor(); check(true, 'Kontrak dibatalkan dengan alasan');
});
await step('daftar dan filter', async () => {
  await make('Draf Uji'); await go(o, '/'); await o.getByText('Total kontrak dibuat').waitFor(); await o.waitForTimeout(400); await shot(o, '14-ringkasan'); const n = (await o.locator('.counters .value').allInnerTexts()).join(); check(n === '3,0,0,1,0,1', 'Angka ringkasan benar', n);
  await o.locator('.counters a', { hasText: 'Selesai' }).click(); await o.locator('table tbody tr').first().waitFor(); await o.waitForTimeout(400); check((await o.locator('table tbody tr').count()) === 1, 'Klik kartu membuka daftar yang sudah disaring');
  await o.getByLabel('Status').selectOption(''); await o.waitForTimeout(500); await shot(o, '15-daftar'); check((await o.locator('table tbody tr').count()) === 3, 'Semua status tampil');
  await o.getByPlaceholder(/Cari nama/).fill('siti'); await o.waitForTimeout(800); check((await o.locator('table tbody tr').count()) === 1, 'Cari nama'); await o.locator('table details summary').click(); await o.waitForTimeout(150); await shot(o, '16-menu-aksi', false); await o.getByRole('menuitem', { name: 'Riwayat aktivitas' }).click(); await o.getByText(/dibatalkan/i).first().waitFor(); check(true, 'Riwayat kontrak dari menu aksi');
  await go(o, '/riwayat'); await o.locator('.timeline li').first().waitFor(); await shot(o, '17-riwayat', false); await go(o, '/template'); await o.locator('main .list-item').first().waitFor(); await shot(o, '18-template'); await o.locator('main .list-item').first().click(); await o.locator('.sec-head').first().waitFor();
  await o.locator('.sec-head button').first().click(); await btn(o.locator('.sec-body'), 'Sisipkan data').click(); await o.getByRole('dialog').getByPlaceholder(/Cari/).fill('gaji'); await o.waitForTimeout(200); await shot(o, '19-sisipkan', false); await o.getByRole('dialog').locator('.list-item').first().click(); check(/\{\{/.test(await o.locator('.sec-body textarea').inputValue()), 'Sisipkan data ke template'); await shot(o, '19b-template');
  await btn(o, 'Simpan template').click(); await o.getByText('tersimpan sebagai versi 2').waitFor(); check(true, 'Template tersimpan sebagai versi baru');
});
await step('hp admin', async () => {
  await login(a, 'admin'); await a.getByText('Total kontrak dibuat').waitFor(); await a.waitForTimeout(300); check((await a.locator('.counters .value').first().innerText()) === '0', 'Admin tidak melihat kontrak cabang yang bukan tugasnya');
  execFileSync('php', ['-r', `$p = new PDO('mysql:host=127.0.0.1;port=${process.env.DEV_DB_PORT || 3317};dbname=vdos_dev', 'root', '${process.env.DEV_DB_PASSWORD || 'devroot'}'); $p->exec("INSERT IGNORE INTO user_outlets (user_id, outlet_id) SELECT 2, MAX(id) FROM outlets");`]); await a.reload(); await a.getByText('Total kontrak dibuat').waitFor(); await a.waitForTimeout(300); await shot(a, '40-hp-ringkasan'); await go(a, '/kontrak'); await a.locator('main .list-item').first().waitFor(); await shot(a, '41-hp-daftar'); await go(a, '/kontrak/' + id); await a.getByText('Bukti tanda tangan').waitFor(); await a.waitForTimeout(400); await shot(a, '42-hp-detail');
  await go(a, '/pengaturan'); await a.getByText('Hanya Owner yang dapat mengubah').waitFor(); await shot(a, '43-hp-pengaturan'); check(await btn(a, 'Ganti tanda tangan').count() === 0, 'Admin tidak bisa mengganti tanda tangan perusahaan');
  await go(a, '/kontrak'); await a.locator('main .list-item', { hasText: 'Draf Uji' }).click(); await a.getByText('Owner yang menerbitkannya').waitFor(); check((await a.getByRole('button', { name: 'Generate Link Kontrak' }).count()) === 0, 'Admin tidak bisa menerbitkan bila tidak diizinkan');
  await a.getByRole('link', { name: 'Edit draft' }).click(); await a.getByLabel('Jabatan').waitFor(); await shot(a, '44-hp-edit'); await go(a, '/template'); await a.locator('main .list-item').first().click(); await a.locator('.sec-head').first().waitFor(); await shot(a, '45-hp-template'); await go(a, '/cabang'); await a.locator('main .list-item').first().click(); await a.getByLabel('Alamat lengkap').waitFor(); await shot(a, '46-hp-cabang');
  const s = await open('staf', true); await login(s, 'staff'); await s.locator('.state-card').waitFor(); check(/Akses ditolak|Khusus Owner/.test(await s.locator('.state-card').innerText()), 'Staff tidak bisa membuka aplikasi'); await shot(s, '47-staf');
  const t = await open('tablet', false, { viewport: { width: 820, height: 1180 }, hasTouch: true }); await login(t, 'owner'); await t.getByText('Total kontrak dibuat').waitFor(); await shot(t, '48-tablet'); await go(t, '/kontrak/' + id); await t.getByText('Bukti tanda tangan').waitFor(); await shot(t, '49-tablet-detail'); await go(t, '/kontrak/baru'); await t.getByRole('radio').first().waitFor(); await shot(t, '50-tablet-buat');
});
check(!wide.length, 'Tidak ada halaman yang bergeser ke samping', wide.join(', ')); check(!errs.length, 'Tidak ada error JavaScript', errs.slice(0, 5).join(' | '));
console.log(`\n${ok} PASS, ${no} FAIL. Gambar: ${OUT}`); await br.close(); process.exit(no ? 1 : 0);
