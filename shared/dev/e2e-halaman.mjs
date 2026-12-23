// Opens every page of every app per role at 360 and 1366 px: JS errors, sideways scroll, error boxes, small touch targets.
// Run after up.sh + seeds:  node shared/dev/e2e-halaman.mjs [hr st inv pos cf kb portal]
// With CABANG=2 the owner is checked twice: in the first outlet and looking at all outlets together.
import { PHONE_UA } from './seed.mjs';
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs'; import os from 'node:os'; import path from 'node:path'; import { fileURLToPath } from 'node:url';
const { chromium } = createRequire(path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../Portal Login/package.json'))('playwright-core');
const OUT = path.join(os.tmpdir(), 'vdos-shots', 'halaman').replaceAll("\\", "/"); mkdirSync(OUT, { recursive: true });
const P = {
  hr: [8094, { staff: ['/', '/absensi', '/laporan', '/gaji', '/laporan/opening', '/laporan/closing'], staff2: ['/', '/laporan'], owner: ['/admin', '/absensi', '/laporan', '/karyawan', '/karyawan/1', '/karyawan/1?tab=jadwal', '/karyawan/1?tab=gaji', '/penggajian', '/daftar-tugas', '/daftar-tugas?kind=closing', '/daftar-tugas/preview', '/pengaturan', '/aktivitas', '/izin-admin'] }],
  st: [8095, { staff: ['/', '/barang', '/hitung', '/lapor'], staff2: ['/'], owner: ['/', '/periksa', '/barang', '/barang?lihat=riwayat', '/hitung', '/hitung/riwayat', '/lapor', '/daftar-hitung', '/pengaturan', '/aktivitas'] }],
  inv: [8091, { staff: ['/', '/ro', '/ro/baru', '/beli', '/beli/baru'], owner: ['/', '/stok', '/stok/1', '/beli/baru', '/beli', '/beli?status=ro', '/penerimaan', '/penyesuaian', '/ro', '/ro/baru', '/master/bahan', '/master/kategori', '/master/satuan', '/master/supplier', '/master/supplier/1', '/laporan', '/pengaturan'] }],
  pos: [8092, { staff: ['/kasir', '/bo'], owner: ['/kasir', '/bo', '/bo/produk', '/bo/produk/1', '/bo/kategori', '/bo/variasi', '/bo/addon', '/bo/bom', '/bo/stok', '/bo/transaksi', '/bo/manual', '/bo/shift', '/bo/laporan', '/bo/kas-kategori', '/bo/pembayaran', '/bo/pengaturan', '/bo/audit'] }],
  cf: [8093, { owner: ['/', '/riwayat', '/pembelian', '/pembelian/1', '/kategori', '/log', '/pengaturan', '/pengaturan/reset'] }],
  kb: [8096, { staff: ['/', '/topik/kasir', '/baca/8'], owner: ['/', '/topik/kelola', '/kelola', '/tulis', '/tulis/1', '/aktivitas'] }],
};
const multi = (await (await fetch('http://127.0.0.1:8094/api/me', { headers: { 'X-Dev-User': 'owner' } })).json()).data.outlet.items.length > 1;
const only = process.argv.slice(2);
const br = await chromium.launch({ channel: 'msedge' });
let bad = 0;
const queue = [];
for (const [app, [port, roles]] of Object.entries(P)) {
  if (only.length && !only.includes(app)) continue;
  for (const [role, paths] of Object.entries(roles)) for (const at of role === 'owner' && multi ? ['1', 'all'] : ['']) for (const w of [360, 1366]) queue.push(async () => {
    const ctx = await br.newContext({ viewport: { width: w, height: w === 360 ? 740 : 820 }, hasTouch: w === 360, isMobile: w === 360, userAgent: w === 360 ? PHONE_UA : undefined });
    await ctx.addInitScript((u) => { localStorage.setItem('vdos-dev-user', u); document.addEventListener('DOMContentLoaded', () => { const s = document.createElement('style'); s.textContent = '.dev-banner{display:none!important}'; document.head.append(s); }); }, role);
    if (at) await ctx.addCookies([{ name: 'vdos_outlet', value: at, domain: '127.0.0.1', path: '/' }]);
    const page = await ctx.newPage(); let errs = [];
    page.on('console', (m) => m.type() === 'error' && errs.push(m.text())); page.on('pageerror', (e) => errs.push('EXC ' + e.message));
    page.on('response', (r) => r.status() >= 400 && errs.push(r.status() + ' ' + r.url()));
    await page.goto(`http://127.0.0.1:${port}/#/`); await page.waitForTimeout(2500);
    const links = new Set(paths);
    for (const n of await page.$$eval('a[href^="#/"]', (a) => a.map((x) => x.getAttribute('href').slice(1)))) links.add(n);
    for (const p of links) {
      errs = [];
      await page.goto(`http://127.0.0.1:${port}/#${p}`); await page.waitForTimeout(650);
      const r = await page.evaluate(() => {
        const W = document.documentElement.clientWidth;
        const over = document.documentElement.scrollWidth - W;
        const wide = over > 0 ? [...document.querySelectorAll('body *')].filter((e) => e.getBoundingClientRect().right > W + 1).slice(0, 3).map((e) => e.className || e.tagName) : [];
        const inner = [...document.querySelectorAll('.content *')].filter((e) => e.scrollWidth > e.clientWidth + 4 && /auto|scroll/.test(getComputedStyle(e).overflowX)).slice(0, 3).map((e) => e.className);
        return { over, wide, inner, err: !!document.querySelector('.alert-danger') && !location.hash.endsWith('/reset'), missing: /tidak ditemukan|tidak tersedia/.test(document.querySelector('.content')?.textContent.slice(0, 300) || ''), boot: !!document.querySelector('.boot') };
      });
      const f = [r.over > 0 && `GESER ${r.over} ${r.wide}`, w === 360 && r.inner.length && `scroll dalam: ${r.inner}`, r.err && 'kotak error', r.missing && 'tidak ada/ditolak', r.boot && 'masih boot', errs.length && errs.slice(0, 3).join(' | ')].filter(Boolean);
      if (f.length) { bad++; console.log(`${app} ${role}${at} ${w} ${p}: ${f.join('; ')}`); }
      await page.screenshot({ path: `${OUT}/${app}-${role}${at}-${w}-${p.replace(/[^a-z0-9]+/gi, '_')}.png`, fullPage: true });
    }
    await ctx.close();
  });
}
await Promise.all([0, 1, 2, 3].map(async () => { while (queue.length) await queue.shift()(); })); // four windows at a time
await br.close(); console.log(bad ? bad + ' temuan' : 'bersih');
