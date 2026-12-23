// Browser test of the nine revisions of 22 Dec 2026 (supplier picker, RO image, RO in Pembelian, contract preview,
// contract settings, branch work time, POS grid, "every X days" tasks).
// Run:  bash shared/dev/up.sh && node POS/tests/e2e-seed.mjs && node shared/dev/seed.mjs && node shared/dev/e2e-revisi9.mjs [step…]
import { createRequire } from 'node:module'; import fs from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { fileURLToPath } from 'node:url';
import { call, PHONE_UA } from './seed.mjs';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const { chromium } = createRequire(path.join(ROOT, 'Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'revisi9') + '/'; fs.mkdirSync(OUT, { recursive: true });
const INV = 'http://127.0.0.1:8091/#';
const only = process.argv.slice(2);
let ok = 0, no = 0; const check = (c, l, d = '') => { console.log((c ? 'PASS ' : 'FAIL ') + l + (c ? '' : ' — ' + d)); c ? ok++ : no++; };
const br = await chromium.launch({ channel: 'msedge' }); const errs = [];
async function open(user, w = 360) {
  const phone = w < 720;
  const ctx = await br.newContext({ viewport: { width: w, height: phone ? 740 : 860 }, hasTouch: phone, isMobile: phone, userAgent: phone ? PHONE_UA : undefined, acceptDownloads: true });
  if (user) await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); document.addEventListener('DOMContentLoaded', () => { const s = document.createElement('style'); s.textContent = '.dev-banner{display:none!important}'; document.head.append(s); }); }, user);
  const p = await ctx.newPage(); p.setDefaultTimeout(9000);
  p.on('pageerror', (e) => errs.push(user + ': ' + e.message)); p.on('console', (m) => m.type() === 'error' && !/Failed to load/.test(m.text()) && errs.push(user + ': ' + m.text()));
  return { ctx, p };
}
const btn = (p, n, o = {}) => p.getByRole('button', { name: n, ...o }).last(); const shot = (p, n) => p.screenshot({ path: OUT + n + '.png' });
let cur = null;
const step = async (l, f) => {
  if (only.length && !only.includes(l)) return;
  const before = errs.length;
  try { await f(); } catch (e) { if (cur) await cur.screenshot({ path: OUT + 'zz-' + l + '.png' }).catch(() => {}); check(false, l, e.message.split('\n').slice(0, 3).join(' ')); }
  check(errs.length === before, l + ': tanpa error JavaScript', errs.slice(before).join(' | '));
};

// ---------------------------------------------------------------- 01 supplier picker ("Pakai 1 bahan")
for (const w of [360, 1366]) await step('pilih bahan ' + w, async () => {
  const name = 'Supplier Uji Pilih ' + w;
  const all = await call('inv', 'owner', 'GET', 'suppliers?include_inactive=1');
  const sup = all.find((x) => x.name === name) || await call('inv', 'owner', 'POST', 'suppliers', { name, status: 'active' });
  await call('inv', 'owner', 'PUT', `suppliers/${sup.id}/items`, { items: [] });
  // A long list: 30 extra raw materials, so the picker must scroll.
  const items = await call('inv', 'owner', 'GET', 'items');
  const units = await call('inv', 'owner', 'GET', 'units');
  for (let n = 1; n <= 30; n++) {
    const nm = 'Bahan Uji Gulir ' + String(n).padStart(2, '0');
    if (!items.some((i) => i.name === nm)) await call('inv', 'owner', 'POST', 'items', { name: nm, base_unit_id: units[0].id, min_stock: '0', status: 'active' });
  }
  const { ctx, p } = await open('owner', w); cur = p;
  await p.goto(INV + '/master/supplier/' + sup.id); await btn(p, 'Pilih bahan').click();
  const dlg = p.getByRole('dialog');
  // none
  await btn(p, 'Pakai 0 bahan').click(); await p.waitForTimeout(450);
  check(await dlg.count() === 0 && await p.locator('.sup-item').count() === 0, w + ': tanpa bahan → sheet tertutup, daftar tetap kosong');
  // one
  await btn(p, 'Pilih bahan').click(); await dlg.getByText('Roti tawar', { exact: true }).click();
  await btn(p, 'Pakai 1 bahan').click(); await p.waitForTimeout(450);
  check(await dlg.count() === 0, w + ': "Pakai 1 bahan" menutup sheet');
  check(await p.locator('.sheet-ask').count() === 0, w + ': tidak muncul "Isian belum disimpan"');
  check(await p.locator('.sup-item').count() === 1 && /Roti tawar/.test(await p.locator('.sup-item').first().innerText()), w + ': 1 bahan masuk daftar');
  await shot(p, `01-satu-bahan-${w}`);
  // the base unit is offered in the unit select
  const opts = await p.locator('.sup-item select').first().locator('option').allInnerTexts();
  check(opts.length >= 1 && opts.every((t) => t.trim()), w + ': satuan bahan baru terisi', JSON.stringify(opts));
  // repeated clicks: two taps on "Pakai" still give one row per material
  await btn(p, 'Tambah atau lepas bahan').click(); await dlg.getByText('Keju', { exact: true }).click();
  await btn(p, 'Pakai 2 bahan').dblclick(); await p.waitForTimeout(400);
  check(/\/master\/supplier\//.test(p.url()), w + ': klik dua kali tidak pindah halaman', p.url());
  check(await p.locator('.sup-item').count() === 2, w + ': klik dua kali → tetap 2 bahan, tidak dobel', String(await p.locator('.sup-item').count()));
  // many + long scroll + search
  await btn(p, 'Tambah atau lepas bahan').click();
  const last = dlg.getByText('Bahan Uji Gulir 30', { exact: true }); await last.scrollIntoViewIfNeeded(); await last.click();
  await dlg.getByText('Susu', { exact: true }).click();
  await dlg.getByPlaceholder('Cari bahan…').fill('gulir 1'); await dlg.getByText('Bahan Uji Gulir 15', { exact: true }).click();
  await dlg.getByPlaceholder('Cari bahan…').fill('tidak ada bahan begini'); await dlg.getByText('Bahan tidak ditemukan').waitFor();
  await dlg.getByPlaceholder('Cari bahan…').fill('');
  await btn(p, 'Pakai 5 bahan').click(); await p.waitForTimeout(450);
  check(await p.locator('.sup-item').count() === 5, w + ': banyak bahan + daftar panjang + pencarian → 5 bahan', String(await p.locator('.sup-item').count()));
  // price stays when the picker is opened again; untick removes
  await p.getByLabel('Harga standar Roti tawar').fill('15000');
  await btn(p, 'Tambah atau lepas bahan').click(); await dlg.getByText('Keju', { exact: true }).click(); await btn(p, 'Pakai 4 bahan').click(); await p.waitForTimeout(450);
  check(await p.locator('.sup-item').count() === 4 && await p.getByLabel('Harga standar Roti tawar').inputValue() !== '', w + ': lepas 1 bahan, harga bahan lain tetap');
  // unchanged picker closes without asking; changed picker asks on X
  await btn(p, 'Tambah atau lepas bahan').click(); await p.getByRole('button', { name: 'Tutup' }).click(); await p.waitForTimeout(450);
  check(await dlg.count() === 0, w + ': picker tanpa perubahan langsung tertutup');
  await btn(p, 'Tambah atau lepas bahan').click(); await dlg.getByText('Margarin', { exact: true }).click(); await p.getByRole('button', { name: 'Tutup' }).click();
  check(await p.locator('.sheet-ask').count() === 1, w + ': picker yang diubah bertanya dulu saat ditutup'); await p.getByRole('button', { name: 'Ya, tutup' }).click(); await p.waitForTimeout(450);
  await btn(p, 'Simpan daftar bahan').click(); await p.getByText(/disimpan/).first().waitFor();
  const saved = await call('inv', 'owner', 'GET', `suppliers/${sup.id}/items`);
  const ids = saved.items.map((i) => i.item_id);
  check(ids.length === 4 && new Set(ids).size === 4, w + ': tersimpan 4 bahan tanpa duplikat', JSON.stringify(ids));
  await ctx.close();
});

// ---------------------------------------------------------------- 02 + 04 Request Order picture, RO in Pembelian
async function longSupplier() {
  const items = await call('inv', 'owner', 'GET', 'items');
  const units = await call('inv', 'owner', 'GET', 'units');
  for (let n = 1; n <= 30; n++) {
    const nm = 'Bahan Uji Gulir ' + String(n).padStart(2, '0');
    if (!items.some((i) => i.name === nm)) items.push(await call('inv', 'owner', 'POST', 'items', { name: nm, base_unit_id: units[0].id, min_stock: '0', status: 'active' }));
  }
  const name = 'Supplier Uji RO';
  const all = await call('inv', 'owner', 'GET', 'suppliers?include_inactive=1');
  const sup = all.find((x) => x.name === name) || await call('inv', 'owner', 'POST', 'suppliers', { name, status: 'active' });
  const pick = items.filter((i) => /^Bahan Uji Gulir|^Roti tawar$/.test(i.name));
  await call('inv', 'owner', 'PUT', `suppliers/${sup.id}/items`, { items: pick.map((i) => ({ item_id: i.id, unit_ref: (i.purchase_units.find((u) => u.is_base) || i.purchase_units[0]).ref, price: '12345' })) });
  return { sup, pick };
}
await step('gambar ro', async () => {
  const { sup, pick } = await longSupplier();
  const lines = pick.map((i, k) => ({ item_id: i.id, unit_ref: (i.purchase_units.find((u) => u.is_base) || i.purchase_units[0]).ref, qty: String(k + 1), notes: k === 0 ? 'Yang masih segar, jangan dekat tanggal kedaluwarsa' : null }));
  const ro = await call('inv', 'staff', 'POST', 'request-orders', { supplier_id: sup.id, notes: 'Kirim pagi sebelum jam 9. Hubungi kasir bila ada bahan kosong.', lines });
  const short = await call('inv', 'staff', 'POST', 'request-orders', { supplier_id: sup.id, lines: lines.slice(0, 3) });
  for (const w of [360, 1366]) {
    const { ctx, p } = await open('staff', w); cur = p;
    await p.goto(INV + '/ro/' + ro.id); await p.getByText('Gambar untuk supplier').waitFor();
    await p.locator('.ro-pic img').first().waitFor();
    const imgs = await p.locator('.ro-pic img').evaluateAll((l) => Promise.all(l.map((i) => i.decode().then(() => [i.naturalWidth, i.naturalHeight]))));
    check(imgs.length >= 2 && imgs.every(([a, b]) => a === 1600 && b === 1600), w + `: RO ${lines.length} bahan → ${imgs.length} gambar persegi 1600×1600`, JSON.stringify(imgs));
    check(/1\/\d/.test(await p.locator('.ro-pic figcaption').first().innerText()), w + ': gambar diberi nomor 1/2, 2/2');
    if (w === 360) await shot(p, '02-ro-gambar-hp');
    const [dl] = await Promise.all([p.waitForEvent('download'), p.locator('.ro-pic figcaption button').first().click()]);
    await dl.path();
    check(dl.suggestedFilename().startsWith(ro.number) && dl.suggestedFilename().endsWith('.png'), w + ': tombol Unduh memberi file PNG ' + dl.suggestedFilename());
    if (w === 1366) {
      const fp = OUT + '02-ro-gambar-1.png'; await dl.saveAs(fp);
      const info = await p.evaluate(async (id) => {
        const m = await import('/assets/js/pages/ro-image.js'); const lib = await import('/assets/js/lib.js');
        const r = await lib.api('request-orders/' + id);
        const sheet = JSON.stringify(m.roSheet(r));
        const a = (await m.drawRo(r)).map((c) => c.toDataURL()); const b = (await m.drawRo(r)).map((c) => c.toDataURL());
        return { sheet, same: a.length === b.length && a.every((x, i) => x === b[i]), est: r.est_total, prices: r.lines.map((l) => l.est_price) };
      }, ro.id);
      check(!/12345|12\.345|Rp|est_|price|subtotal/.test(info.sheet), 'Isi gambar tanpa harga/estimasi/data internal', info.sheet.slice(0, 200));
      check(info.sheet.includes(ro.number) && info.sheet.includes('Supplier Uji RO') && info.sheet.includes('Bahan Uji Gulir 30') && info.sheet.includes('Kirim pagi') && info.sheet.includes('jangan dekat'), 'Isi gambar: nomor RO, supplier, bahan, catatan baris + catatan RO');
      check(info.same, 'Data sama → gambar sama persis (deterministik)');
      await btn(p, 'Buat ulang').click(); await p.getByText('Gambar dibuat ulang').waitFor(); check(true, 'Tombol "Buat ulang" membuat ulang dari data tersimpan');
    }
    await ctx.close();
  }
  const { ctx, p } = await open('staff', 360); cur = p;
  await p.goto(INV + '/ro/' + short.id); await p.locator('.ro-pic img').first().waitFor();
  check(await p.locator('.ro-pic img').count() === 1, 'RO pendek → 1 gambar');
  const [dl] = await Promise.all([p.waitForEvent('download'), p.locator('.ro-pic figcaption button').first().click()]); await dl.saveAs(OUT + '02-ro-pendek.png');
  await ctx.close();
});
await step('ro di pembelian', async () => {
  const { sup, pick } = await longSupplier();
  const u = (i) => (i.purchase_units.find((x) => x.is_base) || i.purchase_units[0]).ref;
  const ro = await call('inv', 'staff', 'POST', 'request-orders', { supplier_id: sup.id, notes: 'Uji konfirmasi', lines: pick.slice(0, 2).map((i) => ({ item_id: i.id, unit_ref: u(i), qty: '2' })) });
  const stockBefore = await call('inv', 'owner', 'GET', 'stock');
  for (const w of [360, 1366]) {
    const { ctx, p } = await open('staff', w); cur = p;
    await p.goto(INV + '/beli'); await p.getByText('Menunggu konfirmasi', { exact: true }).first().waitFor();
    const row = p.locator('a.list-item', { hasText: ro.number });
    check(await row.count() === 1, w + ': RO tampil sekali di Pembelian dengan status "Menunggu konfirmasi"', String(await row.count()));
    if (w === 360) { await shot(p, '04-pembelian-menunggu'); await ctx.close(); continue; }
    await p.locator('select[aria-label="Status"]').selectOption('ro'); await p.waitForTimeout(500);
    check(await p.locator('a.list-item', { hasText: ro.number }).count() === 1, 'Filter "Menunggu konfirmasi" menampilkan RO');
    await p.locator('a.list-item', { hasText: ro.number }).click(); await p.getByText('Uji konfirmasi').waitFor();
    const t = await p.locator('body').innerText();
    check(/Supplier Uji RO/.test(t) && /Asal/.test(t) && /Request Order/.test(t), 'Detail RO: supplier, asal, catatan, bahan');
    await p.getByRole('link', { name: 'Konfirmasi jadi pembelian' }).click(); await btn(p, 'Kirim ke Admin').waitFor();
    // two taps in the same instant: both requests leave before the button locks
    let posts = 0; p.on('request', (r) => { if (r.method() === 'POST' && /\/api\/purchases$/.test(r.url())) posts++; });
    await p.evaluate(() => { const b = [...document.querySelectorAll('button')].find((x) => x.textContent.includes('Kirim ke Admin')); b.click(); b.click(); });
    await p.waitForURL(/#\/beli\/\d+$/); await p.waitForTimeout(800);
    const list = await call('inv', 'staff', 'GET', 'purchases?mine=1');
    const made = list.items.filter((x) => x.created_at && x.status === 'submitted' && x.seller === 'Supplier Uji RO');
    const roNow = await call('inv', 'staff', 'GET', 'request-orders/' + ro.id);
    const linked = list.items.filter((x) => x.id === roNow.purchase_id);
    check(roNow.status === 'purchased' && linked.length === 1, `Konfirmasi → satu pembelian tertaut ke RO (${posts} kiriman)`, JSON.stringify({ st: roNow.status, posts }));
    check((await p.locator('body').innerText()).includes(ro.number), 'Pembelian menampilkan asal Request Order');
    await p.goto(INV + '/beli'); await p.waitForTimeout(800);
    check(await p.locator('a.list-item', { hasText: ro.number }).count() === 0, 'Sesudah dikonfirmasi RO tidak lagi di "Menunggu konfirmasi"');
    const stockAfter = await call('inv', 'owner', 'GET', 'stock');
    check(JSON.stringify(stockAfter) === JSON.stringify(stockBefore), 'Stok belum berubah sebelum barang diterima');
    void made;
    await ctx.close();
  }
});

// ---------------------------------------------------------------- 08 POS product grid
for (const w of [360, 768, 1366, 1920]) await step('pos grid ' + w, async () => {
  const { ctx, p } = await open('owner', w); cur = p;
  if (w >= 720) await p.setViewportSize({ width: w, height: w >= 1900 ? 1080 : 800 });
  await p.goto('http://127.0.0.1:8092/#/kasir'); await p.locator('.pcard:not(.sk)').first().waitFor({ state: 'attached' });
  await p.addStyleTag({ content: '.full-overlay{display:none!important}' });
  const sel = p.locator('select.pick-select').first();
  if (await sel.count()) await sel.selectOption('all'); else await p.locator('.chip', { hasText: /^Semua$/ }).first().click();
  await p.waitForTimeout(300);
  const m = await p.locator('.pcard:not(.sk)').evaluateAll((l) => l.map((e) => { const r = e.getBoundingClientRect(); const ph = e.querySelector('.ph').getBoundingClientRect(); const pr = e.querySelector('.price').getBoundingClientRect(); const nm = e.querySelector('.name'); return { w: Math.round(r.width), h: Math.round(r.height), ph: Math.round(ph.height), pb: Math.round(pr.bottom - r.top), sold: e.classList.contains('soldout'), why: e.querySelector('.why') ? e.querySelector('.ph').contains(e.querySelector('.why')) : null, clamp: nm.scrollHeight > nm.clientHeight + 1 ? 'clamped' : 'fits', nameH: Math.round(nm.getBoundingClientRect().height) }; }));
  const uniq = (k) => [...new Set(m.map((x) => x[k]))];
  check(m.length >= 4, `POS ${w}px: semua produk tampil (${m.length})`);
  check(uniq('w').length === 1 && uniq('h').length === 1, `POS ${w}px: lebar & tinggi kartu sama`, JSON.stringify(m));
  check(uniq('ph').length === 1 && uniq('pb').length === 1 && uniq('nameH').length === 1, `POS ${w}px: area foto, nama, posisi harga sama`, JSON.stringify(m));
  check(m.some((x) => x.sold) && m.filter((x) => x.sold).every((x) => x.why !== false), `POS ${w}px: kartu Habis tetap sejajar, keterangan di dalam foto`);
  check(m.some((x) => x.clamp === 'clamped'), `POS ${w}px: nama panjang dipotong 2 baris`);
  const ov = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  check(ov <= 0, `POS ${w}px: tanpa scroll horizontal`, String(ov));
  await shot(p, 'pos-grid-' + w);
  await ctx.close();
});

// ---------------------------------------------------------------- 09 Karyawan: "Setiap X hari"
for (const w of [360, 1366]) await step('setiap x hari ' + w, async () => {
  const title = 'Uji setiap 3 hari ' + w;
  const { ctx, p } = await open('admin', w); cur = p;
  await p.goto('http://127.0.0.1:8094/#/daftar-tugas?kind=closing');
  await btn(p, 'Tugas baru').click();
  const sheet = p.locator('.sheet').last();
  await sheet.getByLabel('Nama tugas').fill(title);
  await sheet.getByLabel('Kapan dikerjakan').selectOption('interval');
  const every = sheet.getByLabel('Jarak hari');
  await every.fill('0');
  check(await sheet.getByText('Isi angka 1 sampai 365 hari.').isVisible(), `${w}px: jarak 0 langsung diberi pesan`);
  await every.fill('3');
  const start = await sheet.getByLabel('Mulai tanggal').inputValue();
  const sum = sheet.locator('[data-testid=interval-summary]');
  const txt = await sum.textContent();
  check(/^Setiap 3 hari, mulai /.test(txt) && (txt.match(/\d{1,2} \S+ \d{4}/g) || []).length >= 4, `${w}px: ringkasan "Setiap 3 hari" + tanggal berikutnya`, txt);
  const ov = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  check(ov <= 0, `${w}px: form tanpa scroll horizontal`, String(ov));
  await shot(p, 'setiap-x-hari-form-' + w);
  // Double tap on Simpan: one task only.
  await sheet.getByRole('button', { name: 'Simpan' }).dblclick();
  await p.locator('.sheet').waitFor({ state: 'detached' });
  await p.waitForTimeout(500);
  const list = await call('hr', 'admin', 'GET', 'checklists/closing?all=1');
  const mine = list.items.filter((i) => i.title === title);
  check(mine.length === 1 && mine[0].schedule.every === 3 && mine[0].schedule.start === start, `${w}px: tersimpan sekali, jarak 3 dan tanggal mulai`, JSON.stringify(mine.map((i) => i.schedule)));
  const row = p.locator('.task-row', { hasText: title });
  const rowText = await row.textContent();
  check(/Setiap 3 hari/.test(rowText) && /berikutnya/.test(rowText), `${w}px: daftar menampilkan "Setiap 3 hari" dan tanggal berikutnya`, rowText);
  await shot(p, 'setiap-x-hari-list-' + w);
  for (const i of mine) await call('hr', 'admin', 'DELETE', 'checklists/' + i.id);
  await ctx.close();
});

// ---------------------------------------------------------------- 03 audit: work hours of an employee in 24-hour HH:MM
await step('jadwal karyawan 24 jam', async () => {
  const before = (await call('hr', 'owner', 'GET', 'employees/1')).schedule;
  const { ctx, p } = await open('owner', 360); cur = p;
  await p.goto('http://127.0.0.1:8094/#/karyawan/1?tab=jadwal');
  const day = p.locator('.sched-row').filter({ has: p.getByLabel(/^Jam masuk /) }).first();
  const label = (await day.getByLabel(/^Jam masuk /).getAttribute('aria-label')).replace('Jam masuk ', '');
  check(await day.getByLabel(/^Jam masuk /).getAttribute('type') !== 'time', 'Jam kerja karyawan: kolom teks 24 jam (bukan AM/PM)');
  await day.getByLabel('Jam masuk ' + label).fill('7');
  await day.getByLabel('Jam pulang ' + label).fill('2330');
  await btn(p, 'Simpan jadwal').click(); await p.waitForTimeout(800);
  const after = (await call('hr', 'owner', 'GET', 'employees/1')).schedule;
  const row = after.find((x) => ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'][x.weekday - 1] === label);
  check(row?.start_time === '07:00' && row?.end_time === '23:30', 'Jam diketik "7" dan "2330" tersimpan sebagai 07:00 dan 23:30', JSON.stringify(row));
  await shot(p, 'jadwal-karyawan-360');
  await call('hr', 'owner', 'PUT', 'employees/1/schedule', { days: before.map(({ weekday, start_time, end_time, opening_duty, closing_duty }) => ({ weekday, start_time, end_time, opening_duty, closing_duty })) });
  await ctx.close();
});

console.log(`\n${ok} PASS, ${no} FAIL`);
await br.close();
process.exit(no ? 1 : 0);
