// Browser test of the December 2026 revisions in POS, Inventory, Cashflow, Portal and Panduan.
// Run:  bash shared/dev/up.sh && node POS/tests/e2e-seed.mjs && node shared/dev/e2e-revisi.mjs   (without seed.mjs: no attendance rules yet)
import { createRequire } from 'node:module'; import fs from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { fileURLToPath } from 'node:url';
import { call, PHONE_UA } from './seed.mjs';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'revisi') + '/'; fs.mkdirSync(OUT, { recursive: true });
const POS = 'http://127.0.0.1:8092/#', INV = 'http://127.0.0.1:8091/#', CF = 'http://127.0.0.1:8093/#', PT = 'http://127.0.0.1:8190';
const LOGO = path.join(ROOT, 'Karyawan/public/assets/logo.png');
let ok = 0, no = 0; const check = (c, l, d = '') => { console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' — ' + d)); c ? ok++ : no++; };
const br = await chromium.launch({ channel: 'msedge' }); const errs = [];
async function open(user, w = 360) {
  const ctx = await br.newContext({ viewport: { width: w, height: 740 }, hasTouch: true, isMobile: true, userAgent: PHONE_UA });
  if (user) await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); document.addEventListener('DOMContentLoaded', () => { const s = document.createElement('style'); s.textContent = '.dev-banner{display:none!important}'; document.head.append(s); }); }, user);
  const p = await ctx.newPage(); p.setDefaultTimeout(9000);
  p.on('pageerror', (e) => errs.push(user + ': ' + e.message)); p.on('console', (m) => m.type() === 'error' && !/Failed to load/.test(m.text()) && errs.push(user + ': ' + m.text()));
  return { ctx, p };
}
const btn = (p, n, o = {}) => p.getByRole('button', { name: n, ...o }).last(); const shot = (p, n) => p.screenshot({ path: OUT + n + '.png' });
const step = async (l, f) => { try { await f(); } catch (e) { await o.screenshot({ path: OUT + 'zz-' + l + '.png' }); await s.screenshot({ path: OUT + 'zz-staf-' + l + '.png' }); check(false, l, e.message.split('\n').slice(0, 3).join(' ')); } };
const { p: o } = await open('owner'); const { p: s } = await open('staff');

await step('foto produk', async () => {
  await o.goto(POS + '/bo/produk'); await o.getByText('Roti Bakar Cokelat').first().click(); await btn(o, 'Tambah foto').waitFor();
  let slow = 0; await o.route('**/api/**photo**', async (r) => { slow++; await new Promise((x) => setTimeout(x, 1500)); await r.continue(); });
  await o.locator('input[type=file]').first().setInputFiles(LOGO); await o.locator('.crop-stage img').waitFor(); await shot(o, '01-crop'); await btn(o, 'Pakai foto').click(); await o.waitForTimeout(500); await shot(o, '02-foto-loading');
  const dis = await o.locator('.photo-pick button, .crop .btn, .fs .btn').evaluateAll((b) => b.map((x) => x.disabled)); check(dis.length > 0 && dis.every(Boolean), 'Saat foto diunggah tombol terkunci + ada tanda loading', JSON.stringify(dis));
  await btn(o, /Ganti/).waitFor(); check(slow === 1, 'Foto produk terpasang (sekali kirim)', 'req ' + slow);
});
await step('populer', async () => {
  const t = await o.locator('body').innerText(); check(!/urutan tampil/i.test(t), 'Tidak ada "Urutan tampil"');
  const ps = await call('pos', 'owner', 'GET', 'admin/products'); const susu = ps.find((x) => x.name === 'Susu Hangat');
  await o.goto(POS + '/bo/produk/' + susu.id); await o.getByLabel('Nama produk').waitFor(); await o.locator('.switch-row', { hasText: 'Populer' }).click(); await btn(o, 'Simpan perubahan').click(); await o.getByText(/disimpan/).waitFor(); check(true, 'Susu Hangat dijadikan populer');
});
await step('draft', async () => {
  await o.goto(POS + '/bo/pengaturan'); await o.getByLabel('Alamat').fill('Jl. Contoh 12'); await o.waitForTimeout(700); await o.reload(); await o.getByLabel('Alamat').waitFor();
  check(await o.getByLabel('Alamat').inputValue() === 'Jl. Contoh 12', 'Isian belum disimpan kembali setelah halaman tertutup'); await shot(o, '03-draft');
  const f = o.frameLocator('iframe[title="Contoh struk"]'); await f.getByText('Jl. Contoh 12').waitFor(); check(true, 'Pratinjau struk ikut berubah');
  await o.locator('.receipt-preview').scrollIntoViewIfNeeded(); await o.waitForTimeout(400); await shot(o, '04-struk');
  await o.locator('.switch-row', { hasText: 'Kasir boleh memberi diskon' }).scrollIntoViewIfNeeded(); const sw = o.locator('.switch-row', { hasText: 'Kasir boleh memberi diskon' }); if (await sw.locator('input').isChecked()) await sw.click(); await btn(o, 'Simpan pengaturan').click(); await o.getByText('Pengaturan disimpan.').waitFor();
});
await step('kasir', async () => {
  // Since 21 Dec a cashier clocks in first (Karyawan). This test is about the cashier screen, so the test staff skips that.
  await call('hr', 'owner', 'PUT', 'employees/1', { attendance_required: false });
  await s.goto(POS + '/kasir'); await btn(s, 'Buka shift').waitFor(); check(!(await s.getByText(/Backoffice|Dashboard/i).count()), 'Staf: tidak ada tombol ke Dashboard/Backoffice'); await btn(s, 'Buka shift').click(); await s.waitForTimeout(500); await shot(s, '05-buka-shift');
  for (const k of ['1', '00', '000']) await btn(s, k, { exact: true }).click(); await btn(s, 'Simpan').click(); await s.locator('.pcard').first().waitFor(); const first = await s.locator('.pcard').allInnerTexts(); await shot(s, '06-kasir'); check(first.length === 2, 'Tab Populer berisi 2 produk populer', JSON.stringify(first));
  await s.locator('.pcard', { hasText: 'Susu Hangat' }).click(); await s.waitForTimeout(400); if (await btn(s, /^Tambahkan/).count()) await btn(s, /^Tambahkan/).click(); await s.locator('.cart-fab').click(); await s.waitForTimeout(400); await shot(s, '07-keranjang-tanpa-diskon'); check(!(await s.getByText(/diskon/i).count()), 'Diskon mati: tidak ada pilihan diskon di kasir');
  await s.reload(); await s.locator('.cart-fab').waitFor(); check(true, 'Keranjang tidak hilang saat halaman dimuat ulang');
  await btn(s, /Menu/).click().catch(() => {}); await s.waitForTimeout(500); await shot(s, '08-menu-kasir');
  await call('pos', 'owner', 'PUT', 'admin/settings', { cashier_can_discount: true }); await s.reload(); await s.locator('.cart-fab').click(); await btn(s, 'Tambah diskon').waitFor(); await shot(s, '09-keranjang-diskon'); check(true, 'Diskon dinyalakan: pilihan diskon muncul');
  await s.locator('.sheet').getByRole('button', { name: 'Bayar' }).click(); await s.waitForTimeout(500); await shot(s, '10-bayar');
  await call('hr', 'owner', 'PUT', 'employees/1', { attendance_required: true });
});
await step('inventory kategori', async () => {
  await o.goto(INV + '/master/kategori'); await btn(o, 'Kategori').click(); await o.getByRole('dialog').locator('input').first().fill('Minuman'); await btn(o, 'Simpan').click(); const li = o.locator('li', { hasText: 'Minuman' }); await o.getByText('Isi kategori Minuman').waitFor(); await shot(o, '11-isi-kategori'); await o.getByRole('dialog').getByText('Susu').first().click(); await btn(o, /Simpan|Pindahkan/).click(); await li.getByText('1 bahan').waitFor(); check(true, 'Kategori baru dibuat dan diisi bahan');
  await li.getByRole('button').last().click(); await o.getByRole('dialog').locator('input').first().fill('Minuman & susu'); await btn(o, 'Simpan').click(); await o.getByText('Minuman & susu').waitFor(); check(true, 'Nama kategori bisa diubah');
});
await step('cashflow', async () => {
  await o.goto(CF + '/pengaturan'); await o.locator('.field', { hasText: 'Saldo awal' }).locator('input').fill('1000000'); await btn(o, 'Simpan').click(); await o.getByText(/disimpan/i).first().waitFor(); await o.goto(CF + '/'); await o.getByText('Rp1.000.000').first().waitFor(); check(true, 'Satu saldo: saldo awal tersimpan'); await o.waitForTimeout(400); await shot(o, '12-cashflow');
  await btn(o, 'Catat').click(); await o.waitForTimeout(500); await shot(o, '13-catat'); const t = await o.getByRole('dialog').last().innerText().catch(() => ''); check(!/rekening|akun|e-wallet/i.test(t), 'Form catat tanpa pilihan rekening', t.slice(0, 200));
});
await step('portal', async () => {
  for (const [u, who] of [['owner@contoh.test', 'owner'], ['staff@contoh.test', 'staff']]) {
    const { p } = await open(null); await p.goto(PT + '/masuk'); await p.locator('input[type=email], input[name=email]').fill(u); await shot(p, '14-masuk'); await p.locator('input[type=password]').fill('DevOwner123!'); await p.locator('button[type=submit]').click(); await p.waitForURL(/dashboard/); await p.waitForTimeout(1200); await shot(p, '15-portal-' + who);
    await p.goto(PT + '/profil'); await btn(p, 'Ganti password').waitFor(); check(!(await p.locator('input[type=password]').count()), who + ': kolom password tersembunyi sebelum diklik'); await shot(p, '16-profil-' + who); await btn(p, 'Ganti password').click(); await p.locator('input[type=password]').first().waitFor(); await p.waitForTimeout(300); await shot(p, '17-ganti-' + who);
    if (who === 'owner') for (const x of ['pengguna', 'modul', 'log-aktivitas']) { await p.goto(PT + '/' + x); await p.waitForTimeout(1200); await shot(p, '18-' + x); const ov = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth); check(ov <= 1, 'Portal ' + x + ' tanpa geser samping', ov + 'px'); }
  }
});
await step('panduan', async () => {
  const KB = 'http://127.0.0.1:8096/#';
  await s.goto(KB + '/'); await s.locator('input[type=search]').fill('tutup shift'); await s.locator('.list-item', { hasText: 'Tutup shift kasir' }).click(); await s.getByText('Langkah 1 dari 5').waitFor();
  const fits = await s.locator('.pic.shot').evaluate((e) => { const b = e.getBoundingClientRect(), f = document.querySelector('.sticky-foot').getBoundingClientRect(); return b.height >= 260 && b.bottom <= f.top + 2; });
  check(fits, 'Panduan: gambar muat di layar HP, tidak tertutup tombol'); await shot(s, '20-panduan');
  for (let i = 0; i < 4; i++) await btn(s, 'Lanjut').click(); await btn(s, 'Selesai').click(); await btn(s, 'Saya sudah paham').click(); await s.getByText('Bagus, sudah paham!').waitFor(); check(true, 'Panduan: langkah demi langkah sampai "Saya sudah paham"');
  check(!(await s.getByRole('link', { name: 'Kelola' }).count()), 'Panduan: karyawan tidak melihat menu Kelola');
  await o.goto(KB + '/tulis'); await o.getByLabel('Judul').fill('Resep saus cokelat'); await o.getByLabel('Apa yang dilakukan').fill('Lelehkan cokelat dengan api kecil.'); await o.waitForTimeout(700); await o.reload(); await o.getByLabel('Judul').waitFor(); check(await o.getByLabel('Judul').inputValue() === 'Resep saus cokelat', 'Panduan: draft tulisan tidak hilang');
  await o.locator('input[type=file]').first().setInputFiles(LOGO); await o.locator('.crop-stage img').waitFor({ timeout: 2500 }).then(() => btn(o, 'Pakai foto').click()).catch(() => {}); await o.locator('.step-pic img').waitFor(); await btn(o, 'Simpan panduan').click(); await o.getByText('Langkah 1 dari 1').or(o.locator('.list-item', { hasText: 'Resep saus cokelat' })).first().waitFor(); await shot(o, '21-panduan-baru'); check(true, 'Panduan: Owner menulis panduan dengan gambar');
});
check(!errs.length, 'Tanpa error JavaScript', errs.slice(0, 5).join(' | ')); await br.close(); console.log(`${ok} PASS, ${no} FAIL`);
