// Browser test of the 8 revisions of 22 Dec 2026: task order, photo upload queue, Buka/Tutup/Keduanya, photo by default,
// Preview, attendance from a phone or tablet only, badge column, organisation name.
// Run:  CABANG=2 bash shared/dev/up.sh && node POS/tests/e2e-seed.mjs && node shared/dev/seed.mjs && node shared/dev/e2e-tugas.mjs
import { createRequire } from 'node:module'; import fs from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { fileURLToPath } from 'node:url';
import { call, PHONE_UA } from './seed.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'tugas') + '/'; fs.mkdirSync(OUT, { recursive: true });
const HR = 'http://127.0.0.1:8094/#', PT = 'http://127.0.0.1:8190';
const LOGO = fs.readFileSync(path.join(ROOT, 'Karyawan/public/assets/logo.png'));
let ok = 0, no = 0;
const check = (c, l, d = '') => { console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' — ' + d)); c ? ok++ : no++; };
const step = async (l, f) => { try { await f(); } catch (e) { check(false, l, e.message.split('\n').slice(0, 4).join(' ')); } };
const br = await chromium.launch({ channel: 'msedge', args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] });
const errs = [];
const HIDE = () => { document.addEventListener('DOMContentLoaded', () => { const s = document.createElement('style'); s.textContent = '.dev-banner{display:none!important}'; document.head.append(s); }); };

async function open(user, opt = {}, at = '1') {
  const phone = opt.phone !== false;
  const ctx = await br.newContext({ ...(phone ? { viewport: { width: 360, height: 740 }, isMobile: true, hasTouch: true, userAgent: PHONE_UA, permissions: ['camera'] } : { viewport: { width: 1280, height: 850 } }), ...opt.ctx });
  if (user) await ctx.addInitScript((u) => localStorage.setItem('vdos-dev-user', u), user);
  await ctx.addInitScript(HIDE);
  if (at) await ctx.addCookies([{ name: 'vdos_outlet', value: at, domain: '127.0.0.1', path: '/' }]);
  const p = await ctx.newPage(); p.setDefaultTimeout(9000);
  p.on('pageerror', (e) => errs.push(user + ': ' + e.message));
  p.on('console', (m) => m.type() === 'error' && !/Failed to load|net::ERR/.test(m.text()) && errs.push(user + ': ' + m.text()));
  return p;
}
const btn = (p, name, o = {}) => p.getByRole('button', { name, ...o }).last();
const titles = (p) => p.locator('.task-list .title').allTextContents();
const saved = async (kind) => (await call('hr', 'owner', 'GET', 'checklists/' + kind)).items.filter((i) => i.is_active).map((i) => i.title);
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const until = async (f, ms = 8000) => { const t = Date.now(); while (Date.now() - t < ms) { if (await f()) return true; await new Promise((r) => setTimeout(r, 120)); } return false; };
const LONG = 'Bersihkan mesin kopi, penggiling, dan semua meja di area pelanggan sebelum toko dibuka';

// ================================================================ admin on a computer
const a = await open('owner', { phone: false });
await step('foto default dan lingkup', async () => {
  await a.goto(HR + '/daftar-tugas'); await btn(a, 'Tugas baru').click();
  const d = a.getByRole('dialog');
  check(await d.getByRole('switch', { name: /Wajib pakai foto/ }).or(d.locator('label', { hasText: 'Wajib pakai foto' }).locator('input')).first().isChecked() && await d.getByLabel('Berapa foto?').inputValue() === '1', '4. Tugas baru: Wajib pakai foto menyala, minimal 1 foto');
  check(await d.getByRole('tab').count() === 3, '3. Pilihan Buka Toko, Tutup Toko, Keduanya');
  await d.getByLabel('Nama tugas').fill(LONG); await d.getByRole('tab', { name: 'Keduanya' }).click(); await d.getByLabel('Berapa foto?').fill('2');
  await d.locator('input[type=file]').setInputFiles({ name: 'a.png', mimeType: 'image/png', buffer: LOGO }); await a.locator('.crop-stage img').waitFor(); await a.waitForTimeout(300);
  await btn(a, 'Pakai foto').click(); await a.locator('.crop-stage').waitFor({ state: 'detached' });
  await until(async () => (await btn(a, 'Simpan').count()) && await btn(a, 'Simpan').isEnabled()); await btn(a, 'Simpan').click(); await a.locator('.task-row', { hasText: LONG }).locator('img').waitFor();
  check((await saved('opening')).includes(LONG) && (await saved('closing')).includes(LONG), '3. Keduanya: satu tugas ada di kedua laporan');
  await a.locator('.task-row', { hasText: 'Cek wifi kasir' }).locator('.list-item').click(); await a.getByRole('dialog').waitFor();
  check(!(await a.locator('label', { hasText: 'Wajib pakai foto' }).locator('input').isChecked()), '4. Tugas lama tanpa foto tetap tanpa foto saat dibuka'); await btn(a, 'Tutup').click(); await a.waitForTimeout(250);
});
await step('urutan', async () => {
  await a.goto(HR + '/daftar-tugas'); await a.locator('.grip').nth(3).waitFor(); const was = await titles(a);
  const g = await a.locator('.grip').nth(3).boundingBox(), first = await a.locator('.task-row').nth(0).boundingBox();
  await a.mouse.move(g.x + 20, g.y + g.height / 2); await a.mouse.down(); await a.mouse.move(g.x + 20, g.y - 30, { steps: 4 }); await a.mouse.move(g.x + 20, first.y + 12, { steps: 6 }); await a.screenshot({ path: OUT + 'geser.png' }); await a.mouse.up();
  const want = [was[3], was[0], was[1], was[2]];
  check(same(await titles(a), want), '1. Tugas digeser dengan mouse: urutan langsung berubah', JSON.stringify(await titles(a)));
  check(await until(async () => same(await saved('opening'), want)), '1. Urutan tersimpan di database', JSON.stringify(await saved('opening')));
  await a.locator('.order-note .spinner').waitFor({ state: 'detached' }); await a.reload(); await a.locator('.grip').first().waitFor(); check(same(await titles(a), want), '1. Setelah halaman dimuat ulang urutannya tetap');
  await a.getByRole('button', { name: 'Turunkan ' + want[0], exact: true }).click(); await until(async () => (await saved('opening'))[1] === want[0]);
  await a.locator('.order-note .spinner').waitFor({ state: 'detached' }); await a.locator('.grip').nth(1).focus(); await a.keyboard.press('ArrowUp');
  check(await until(async () => same(await saved('opening'), want)), '1. Tombol turun dan panah keyboard juga menyimpan urutan');
  await a.route('**/reorder', (r) => r.abort()); await a.getByRole('button', { name: 'Turunkan ' + want[0], exact: true }).click(); await a.getByText(/Urutan belum tersimpan/).waitFor(); await a.waitForTimeout(300);
  check(same(await titles(a), want), '1. Gagal menyimpan: urutan kembali seperti semula'); await a.unroute('**/reorder');
});
await step('preview', async () => {
  const writes = []; a.on('request', (r) => { if (r.method() !== 'GET') writes.push(r.method() + ' ' + r.url()); });
  await a.goto(HR + '/daftar-tugas/preview?kind=opening'); const f = a.frameLocator('.device iframe'); await f.locator('.task').first().waitFor(); await a.waitForTimeout(600);
  const inFrame = await f.locator('.task-check b').allTextContents(); check(same(inFrame, await saved('opening')), '5. Preview memakai urutan yang sama', JSON.stringify(inFrame));
  const w = await f.locator('body').evaluate((b) => [b.ownerDocument.defaultView.innerWidth, b.scrollWidth, getComputedStyle(b.querySelector('.task')).borderRadius]);
  check(w[0] === 390 && w[1] <= 390 && w[2] !== '0px', '5. Di komputer Preview selebar HP dan bergaya sama', w.join());
  await f.locator('input[type=checkbox]').first().click(); await a.getByText(/Ini hanya Preview/).first().waitFor(); check(!(await f.locator('input[type=checkbox]').first().isChecked()), '5. Centang di Preview tidak mengubah apa pun');
  await f.getByRole('button', { name: 'Ambil foto' }).first().click(); await f.getByRole('button', { name: 'Kirim laporan' }).click(); await a.waitForTimeout(400);
  check(writes.length === 0 && await a.locator('.fs').count() === 0 && await f.locator('.fs').count() === 0, '5. Preview tidak mengirim apa pun dan tidak membuka kamera', writes.join());
  await f.locator('.example').first().click(); await f.locator('.photo-full').waitFor(); check(true, '5. Contoh foto bisa dibuka di Preview'); await a.screenshot({ path: OUT + 'preview.png' });
  await a.getByRole('tab', { name: 'Tablet' }).click(); await a.frameLocator('.device iframe').locator('.task').first().waitFor(); await a.screenshot({ path: OUT + 'preview-tablet.png' });
  a.removeAllListeners('request');
  const m = await open('owner'); await m.goto(HR + '/daftar-tugas/preview?kind=closing'); await m.locator('.task').first().waitFor();
  check(await m.locator('iframe').count() === 0 && same(await m.locator('.task-check b').allTextContents(), (await call('hr', 'owner', 'GET', 'checklists/closing')).items.map((i) => i.title)), '5. Di HP Preview tampil langsung'); await m.screenshot({ path: OUT + 'preview-hp.png' });
  await m.goto(HR + '/daftar-tugas'); await m.locator('.grip').first().waitFor(); const ow = await m.evaluate(() => document.documentElement.scrollWidth); check(ow <= 360, '1. Daftar tugas muat di layar 360 px', String(ow)); await m.screenshot({ path: OUT + 'daftar-hp.png' });
  // drag with a finger
  const before = await titles(m), box = await m.locator('.grip').nth(0).boundingBox(), to = await m.locator('.task-row').nth(1).boundingBox(); const cdp = await m.context().newCDPSession(m);
  const pt = (x, y) => [{ x, y }]; const x = box.x + 20, y0 = box.y + box.height / 2, y1 = to.y + to.height - 8;
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: pt(x, y0) });
  for (let i = 1; i <= 8; i++) { await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: pt(x, y0 + ((y1 - y0) * i) / 8) }); await m.waitForTimeout(25); }
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  check(await until(async () => same((await saved('opening')).slice(0, 2), [before[1], before[0]])), '1. Tugas digeser dengan jari di HP', JSON.stringify(await saved('opening')));
  await m.context().close();
});
await step('jajaran badge', async () => {
  for (const [w, h, name] of [[360, 740, 'HP'], [820, 1100, 'tablet'], [1280, 850, 'komputer']]) {
    const p = await open('owner', { ctx: { viewport: { width: w, height: h }, isMobile: w < 900, hasTouch: w < 900 } }); await p.goto(HR + '/admin'); await p.getByText('Laporan hari ini').waitFor(); await p.waitForTimeout(400);
    const r = await p.locator('.card', { hasText: 'Laporan hari ini' }).last().evaluate((c) => [...c.querySelectorAll('.list-item')].map((i) => { const b = i.querySelector('.badge').getBoundingClientRect(), row = i.getBoundingClientRect(); return [Math.round(b.right), Math.round(b.top + b.height / 2 - row.top - row.height / 2), !!i.querySelector('.chev')]; }));
    check(new Set(r.map((x) => x[0])).size === 1 && r.every((x) => Math.abs(x[1]) <= 1) && r.some((x) => x[2]) && r.some((x) => !x[2]), `7. Badge baris dengan dan tanpa panah segaris (${name})`, JSON.stringify(r)); await p.screenshot({ path: OUT + 'badge-' + w + '.png' }); await p.context().close();
  }
});

// ================================================================ attendance: which device
await step('perangkat', async () => {
  const MSG = 'Absensi hanya dapat diakses melalui HP atau tablet. Silakan buka halaman ini dari perangkat mobile.';
  const mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
  const list = [
    ['laptop', { viewport: { width: 1280, height: 800 } }, false], ['laptop, jendela sempit', { viewport: { width: 380, height: 740 } }, false], ['Mac', { viewport: { width: 1280, height: 800 }, userAgent: mac }, false],
    ['iPad mendatar', { viewport: { width: 1366, height: 1024 }, userAgent: mac, hasTouch: true }, true],
    ['iPad lama tegak', { viewport: { width: 768, height: 1024 }, userAgent: 'Mozilla/5.0 (iPad; CPU OS 12_5 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1', hasTouch: true }, true],
    ['tablet Android besar mendatar', { viewport: { width: 1480, height: 924 }, userAgent: 'Mozilla/5.0 (Linux; Android 14; SM-X910) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36', hasTouch: true }, true],
    ['HP mendatar', { viewport: { width: 860, height: 390 }, userAgent: PHONE_UA, hasTouch: true, isMobile: true }, true],
  ];
  for (const [name, ctx, allowed] of list) {
    const p = await open('staff', { phone: false, ctx });
    if (ctx.userAgent === mac && ctx.hasTouch) await p.addInitScript(() => Object.defineProperty(navigator, 'maxTouchPoints', { get: () => 5 }));
    await p.goto(HR + '/absensi'); await p.getByRole('heading', { name: 'Absensi Saya' }).waitFor(); await p.waitForTimeout(300);
    const direct = await p.getByText(MSG).count() > 0; await p.reload(); await p.getByRole('heading', { name: 'Absensi Saya' }).waitFor(); await p.waitForTimeout(300); const again = await p.getByText(MSG).count() > 0;
    await p.goto(HR + '/'); await p.getByText('Halo, Staff').waitFor(); const home = await p.getByText(MSG).count() > 0, button = await p.getByRole('button', { name: 'Absen Masuk' }).count() > 0;
    check(allowed ? !direct && !again && !home && button : direct && again && home && !button, `6. Absensi di ${name} ${allowed ? 'terbuka' : 'ditutup, juga lewat alamat langsung dan muat ulang'}`, [direct, again, home, button].join());
    if (name === 'laptop') { await p.goto(HR + '/gaji'); await p.getByText(/gaji/i).nth(1).waitFor(); check(await p.getByText(MSG).count() === 0, '6. Fitur karyawan lain tetap terbuka di laptop'); }
    await p.context().close();
  }
  await a.goto(HR + '/absensi'); await a.getByRole('heading', { name: 'Absensi' }).waitFor(); check(await a.getByText(MSG).count() === 0, '6. Rekap absensi Admin tetap terbuka di komputer');
});

// ================================================================ the employee's phone
const s = await open('staff');
const shutter = async () => { await s.locator('.shutter:not([disabled])').waitFor(); await s.waitForTimeout(250); await s.locator('.shutter').click(); await s.locator('.fs-bottom .btn-primary').waitFor(); };
const use = () => s.locator('.fs-bottom .btn-primary').click();
await step('absen dengan foto', async () => {
  const seen = []; s.on('request', (r) => { if (/uploads|clock-in/.test(r.url())) seen.push([r.method(), r.url().split('/api/')[1], r.headers()['content-type'] || '']); });
  await s.goto(HR + '/'); await btn(s, 'Absen Masuk').click(); await btn(s, 'Ambil foto wajah').click(); await shutter();
  check(await until(async () => seen.some((x) => x[0] === 'POST' && x[1] === 'uploads')), '2. Foto absen mulai diunggah sebelum tombol ditekan');
  await s.waitForTimeout(700); await use(); await s.getByText(/Absen Masuk tercatat/).waitFor(); const c = seen.find((x) => x[1] === 'attendance/clock-in');
  check(seen.filter((x) => x[1] === 'uploads').length === 1 && /json/.test(c[2]), '2. Absen hanya mengirim data dan nomor foto, fotonya tidak dikirim dua kali', JSON.stringify(seen)); s.removeAllListeners('request');
});
await step('foto laporan', async () => {
  await call('pos', 'staff', 'POST', 'shifts', { opening_cash: '100000' });
  // The photos go slowly, so the states in between can be seen.
  let open2 = 0, most = 0, posts = 0; const PH = '**/reports/opening/items/*/photos';
  const slow = async (r) => { posts++; open2++; most = Math.max(most, open2); await new Promise((x) => setTimeout(x, 1500)); open2--; await r.continue().catch(() => {}); };
  await s.route(PH, slow); await s.goto(HR + '/laporan/opening'); await s.locator('.task').first().waitFor();
  check(same(await s.locator('.task-check b').allTextContents(), await saved('opening')), '1. Karyawan melihat urutan dari Admin');
  const t = (x) => s.locator('.task', { hasText: x }); const both = t(LONG), et = t('Foto etalase roti');
  await both.getByRole('button', { name: 'Ambil foto' }).click(); await s.getByText('Foto 1 dari 2').waitFor(); await shutter(); await use(); await s.getByText('Foto 2 dari 2').waitFor(); await shutter(); await use(); await s.locator('.fs').waitFor({ state: 'detached' });
  check(await both.locator('[data-upload]').count() >= 1 && await s.getByRole('button', { name: /Menunggu \d foto/ }).isDisabled(), '2. Kamera langsung menutup, status foto terlihat, Kirim terkunci selama mengunggah'); await s.screenshot({ path: OUT + 'mengunggah.png' });
  // Another page while photos are on their way.
  await s.goto(HR + '/laporan'); await s.waitForTimeout(400); await s.goto(HR + '/laporan/opening');
  await until(async () => await both.locator('[data-upload]').count() === 0 && await both.locator('.photo-row .ph').count() === 2, 12000); check(await both.locator('.photo-row .ph').count() === 2 && posts === 2, '2. Pindah halaman: unggahan jalan terus, tidak ada foto dobel', String(posts)); check(most >= 2, '2. Beberapa foto dikirim bersamaan', String(most));
  // The connection drops in the middle, then the answer gets lost, then it works.
  await s.unroute(PH); let n = 0; const keys = [];
  await s.route(PH, async (r) => { n++; keys.push((r.request().postData() || '').match(/upload_key"\r\n\r\n([\w-]+)/)?.[1]); if (n === 1) return r.abort(); if (n === 2) { await r.fetch().catch(() => {}); return r.abort(); } return r.continue(); });
  await et.getByRole('button', { name: 'Ambil foto' }).click(); await shutter(); await use(); await s.locator('.fs').waitFor({ state: 'detached' });
  await until(async () => await et.locator('[data-upload]').count() === 0 && await et.locator('.photo-row .ph').count() === 1, 15000);
  check(n === 3 && new Set(keys.filter(Boolean)).size <= 1 && await et.locator('.photo-row .ph').count() === 1, '2. Koneksi putus dan jawaban hilang: dicoba lagi sendiri, tersimpan sekali', n + ' ' + keys.join() + ' ' + await et.locator('.photo-row .ph').count()); await s.unroute(PH);
  // It keeps failing: the user sees it, and nothing can be sent until it is solved.
  await s.route(PH, (r) => r.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ ok: false, error: { code: 'x', message: 'Foto rusak.' } }) }));
  await et.getByRole('button', { name: 'Tambah foto' }).click(); await shutter(); await use(); await et.locator('[data-upload=failed]').waitFor(); await s.screenshot({ path: OUT + 'gagal.png' });
  check(await btn(s, 'Kirim laporan').isDisabled() && await s.locator('.up-note.bad').count() === 1, '2. Foto gagal: ada pesan dan Coba lagi, laporan tidak bisa dikirim');
  await s.unroute(PH); await et.getByRole('button', { name: 'Coba lagi' }).click(); await until(async () => await et.locator('.photo-row .ph').count() === 2 && await et.locator('[data-upload]').count() === 0); check(await et.locator('.photo-row .ph').count() === 2, '2. Coba lagi berhasil');
  await et.getByRole('button', { name: 'Hapus foto' }).last().click(); check(await until(async () => await et.locator('.photo-row .ph').count() === 1), '2. Foto bisa dihapus');
  // Offline
  await s.context().setOffline(true); await et.getByRole('button', { name: 'Tambah foto' }).click(); await shutter(); await use(); await s.getByText(/menunggu internet/).waitFor(); await s.waitForTimeout(300); await s.context().setOffline(false);
  check(await until(async () => await et.locator('.photo-row .ph').count() === 2 && await et.locator('[data-upload]').count() === 0, 12000), '2. Tanpa internet foto menunggu, lalu terkirim sendiri');
  // Send: only data, and twice does not matter.
  for (const x of await s.locator('.task').all()) { const c = x.locator('input[type=checkbox]'); if (!(await c.isChecked())) { await c.click(); await s.waitForTimeout(500); } }
  let sends = 0, bytes = 0; s.on('request', (r) => { if (r.url().endsWith('/submit')) { sends++; bytes = (r.postData() || '').length; } });
  await btn(s, 'Kirim laporan').dblclick(); await s.getByText(/Dikirim oleh/).waitFor(); const rep = await call('hr', 'staff', 'GET', 'reports/opening/current');
  check(sends === 1 && bytes < 500 && rep.status === 'submitted' && rep.items.reduce((k, i) => k + i.photos.length, 0) === 4, '2. Kirim: satu permintaan kecil tanpa foto, semua foto ikut', [sends, bytes, rep.status].join());
});
// Stock Input and Inventory use the same queue.
await step('foto stok', async () => {
  const ST = 'http://127.0.0.1:8095/#', INV = 'http://127.0.0.1:8091/#'; const seen = [];
  s.on('request', (r) => { if (/8095.*\/api\//.test(r.url()) && r.method() === 'POST') seen.push([r.url().split('/api/')[1], r.headers()['content-type'] || '']); });
  await s.goto(ST + '/lapor'); await btn(s, 'Buat laporan').click(); await s.getByRole('radio', { name: /Rusak/ }).click(); let n = 0;
  await s.route('**/api/uploads', async (r) => { n++; if (n === 1) return r.abort(); await new Promise((x) => setTimeout(x, 1200)); return r.continue(); });
  await btn(s, 'Ambil foto').click(); await shutter(); await use(); await s.locator('.fs').waitFor({ state: 'detached' });
  check(await s.getByRole('button', { name: /Menunggu 1 foto/ }).isDisabled(), '2. Lapor stok: foto dikirim sambil mengisi, tombol menunggu');
  await btn(s, 'Pilih barang').click(); await s.getByRole('dialog').last().getByText('Meses').click(); await s.getByLabel('Berapa yang rusak?').last().fill('250');
  await s.locator('[data-upload=done]').waitFor(); await s.screenshot({ path: OUT + 'lapor.png' }); await btn(s, 'Kirim laporan').click(); await s.getByText('Laporan terkirim').waitFor(); await s.locator('.line', { hasText: 'Meses' }).locator('img').waitFor();
  const rep = seen.filter((x) => x[0] === 'reports'); check(n === 2 && rep.length === 1 && /json/.test(rep[0][1]), '2. Lapor stok: gagal sekali, dicoba lagi sendiri; laporan hanya membawa nomor foto', n + ' ' + JSON.stringify(seen)); await s.unroute('**/api/uploads');
  await s.goto(ST + '/barang'); await s.getByText('CV Sumber').click(); await s.getByText('Dipesan').first().waitFor(); const PH = '**/deliveries/*/photos'; await s.route(PH, async (r) => { await new Promise((x) => setTimeout(x, 1500)); await r.continue().catch(() => {}); });
  const box = s.locator('#foto-barang'); await box.getByRole('button', { name: 'Ambil foto' }).click(); await shutter(); await use(); await box.locator('[data-upload]').waitFor(); await s.screenshot({ path: OUT + 'barang.png' });
  check(await s.getByRole('button', { name: /Menunggu 1 foto/ }).isDisabled(), '2. Barang datang: Kirim menunggu foto'); await until(async () => await box.locator('[data-upload]').count() === 0 && await box.locator('.ph img').count() === 1);
  check(await box.locator('.ph img').count() === 1 && await btn(s, 'Kirim hasil cek').isEnabled(), '2. Barang datang: foto tersimpan satu kali'); await s.unroute(PH);
  const pid = (await call('inv', 'owner', 'GET', 'purchases')).items[0]?.id; const i = await open('owner'); await i.goto(INV + '/beli/baru'); await i.getByText('Bahan yang dibeli').waitFor();
  check(!!pid, 'Data pembelian ada');
  await i.getByRole('button', { name: /Pilih supplier/ }).click(); await i.getByRole('dialog').getByText('CV Sumber').click(); await btn(i, 'Tambah bahan').click(); await i.getByRole('dialog').getByText('Susu').click();
  await i.getByLabel('Jumlah Susu').fill('2'); await i.locator('.line-card input').last().fill('15000'); await i.getByText('Nota, ongkir, diskon, foto').click();
  await i.locator('input[type=file]').setInputFiles({ name: 'nota.png', mimeType: 'image/png', buffer: LOGO }); await i.locator('img[alt="Foto nota"]').waitFor(); let m = 0;
  await i.route('**/receipt', async (r) => { if (r.request().method() !== 'POST') return r.continue(); m++; if (m === 1) return r.abort(); await new Promise((x) => setTimeout(x, 1200)); return r.continue(); });
  await btn(i, 'Simpan & masukkan ke stok').click(); await i.locator('[data-upload]').waitFor(); await i.screenshot({ path: OUT + 'nota.png' }); check(true, '2. Foto nota: pembelian langsung tersimpan, foto menyusul di latar belakang');
  await btn(i, 'Lihat foto nota').waitFor(); check(m === 2 && await i.locator('[data-upload]').count() === 0, '2. Foto nota tersimpan setelah dicoba lagi', String(m)); await i.context().close();
});
await step('pindah lingkup', async () => {
  await a.goto(HR + '/daftar-tugas'); await a.locator('.task-row', { hasText: LONG }).locator('.list-item').click(); await a.getByRole('tab', { name: 'Tutup Toko' }).click(); await btn(a, 'Simpan').click(); await a.getByRole('dialog').waitFor({ state: 'detached' });
  await until(async () => !(await saved('opening')).includes(LONG)); const c = (await call('hr', 'owner', 'GET', 'checklists/closing')).items.filter((i) => i.title === LONG);
  const rep = await call('hr', 'staff', 'GET', 'reports/opening/current'); check(c.length === 1 && c[0].example_photo && c[0].photo_min === 2 && rep.items.some((i) => i.title === LONG && i.photos.length === 2), '3. Pindah ke Tutup Toko: tidak dobel, contoh foto ikut, laporan lama tetap');
});

// ================================================================ organisation and branch
await step('nama cabang', async () => {
  const p = await open(null, { phone: false }, null); await p.goto(PT + '/masuk'); await p.locator('input[type=email], input[name=email]').first().fill('owner@contoh.test'); await p.locator('input[type=password]').first().fill('DevOwner123!'); await p.locator('button[type=submit]').click(); await p.waitForURL(/dashboard/);
  await p.goto(PT + '/pengaturan/cabang').catch(() => {}); const body = await p.locator('body').textContent();
  if (!/Outlet - Utama/.test(body)) await p.getByRole('link', { name: /Cabang/ }).first().click();
  await p.getByText('Outlet - Utama').first().waitFor(); check(await p.getByText('Warung Van Damik').count() > 0, '8. Daftar cabang: nama organisasi terpisah dari nama cabang'); await p.screenshot({ path: OUT + 'cabang.png' });
});

check(errs.length === 0, 'Tidak ada error di browser', [...new Set(errs)].slice(0, 4).join(' | '));
await br.close();
console.log(`\n${ok} PASS, ${no} FAIL · gambar di ${OUT}`);
process.exit(no ? 1 : 0);
