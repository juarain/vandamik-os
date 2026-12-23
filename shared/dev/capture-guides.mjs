// Makes the built-in guides of Van Damik Panduan: walks through the real apps (local demo servers), takes
// the pictures and writes database/guides.json. Run it with shared/dev/make-guides.sh.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { URLS as U, SHOP, svg, open, closeAll, guide, say, btn, write, wanted, problems } from './guide-kit.mjs';
import { call, today } from './seed.mjs';

const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'vdos-guide-'));
/** A drawing as a PNG file, for "choose a picture" fields. */
const png = {};
{
  const p = await open(null, { w: 720, h: 1280 });
  for (const k of ['toast', 'cheese', 'milk', 'shelf', 'transfer', 'face', 'kasir', 'receipt']) {
    await p.setContent(`<style>body{margin:0}</style>${svg(k)}`);
    png[k] = path.join(TMP, k + '.png');
    await p.locator('svg').screenshot({ path: png[k] });
  }
  await p.context().close();
}
async function upload(app, url, file, field = 'file') {
  const base = U[app].replace('/#', '');
  const f = new FormData();
  f.append(field, new Blob([fs.readFileSync(file)], { type: 'image/png' }), 'a.png');
  const r = await fetch(base + '/api/' + url, { method: 'POST', headers: { 'X-Dev-User': 'owner' }, body: f });
  const j = await r.json();
  if (!j.ok) throw new Error(url + ' ' + JSON.stringify(j.error));
  return j.data;
}

// ---- demo data on top of seed.mjs
const products = await call('pos', 'owner', 'GET', 'admin/products');
for (const [name, pic] of [['Roti Bakar Cokelat', 'toast'], ['Roti Bakar Beng Beng', 'toast'], ['Susu Hangat', 'milk']]) await upload('pos', `admin/products/${products.find((x) => x.name === name).id}/photo`, png[pic]);
await upload('pos', `admin/products/${products.find((x) => x.name.startsWith('Roti Bakar Keju')).id}/photo`, png.cheese);
await call('hr', 'owner', 'PUT', 'settings', { location_enabled: true, location_lat: SHOP.latitude, location_lng: SHOP.longitude, location_radius_m: 100 });
const tasks = (await call('hr', 'owner', 'GET', 'checklists/opening')).items;
await upload('hr', `checklists/${tasks.find((t) => t.title === 'Foto etalase roti').id}/example`, png.shelf);

const dlg = (p) => p.getByRole('dialog').last();
const field = (p, label) => p.locator('.field', { hasText: label }).last().locator('input, select, textarea').first();
const G = async (meta, fn) => { if (wanted(meta.key)) await guide(meta, fn); };
/** Takes the picture with the camera screen. */
async function shoot(p) {
  await p.locator('.shutter:not([disabled])').waitFor();
  await p.waitForTimeout(400);
  await p.locator('.shutter').click();
  await p.locator('.fs-bottom .btn-primary').waitFor();
}
const use = async (p) => { await p.locator('.fs-bottom .btn-primary').click(); await p.locator('.fs').waitFor({ state: 'detached' }); };

// =====================================================================  MASUK & AKUN
await G({ key: 'masuk-login', topic: 'masuk', title: 'Cara masuk (login)', summary: 'Buka aplikasi Van Damik di HP' }, async () => {
  const p = await open(null);
  await p.goto(U.portal + '/masuk');
  const email = p.locator('input[type=email]');
  await email.waitFor();
  await say(p, 'Buka alamat Portal Van Damik di Chrome. Alamatnya diberikan oleh Owner.', { tip: 'Simpan alamat ini di HP supaya besok tinggal ketuk. Lihat panduan “Pasang ikon di layar HP”.' });
  await email.fill('rina@contoh.com');
  await say(p, 'Tulis email Anda.', { mark: email });
  const pass = p.locator('input[type=password]');
  await pass.fill('rahasia-saya');
  await say(p, 'Tulis password Anda.', { mark: pass, tip: 'Ketuk gambar mata untuk melihat password yang Anda tulis.' });
  await say(p, 'Tekan tombol Masuk.', { mark: btn(p, 'Masuk') });
  await email.fill('staff@contoh.test');
  await pass.fill('DevOwner123!');
  await btn(p, 'Masuk').click();
  await p.waitForURL(/dashboard/);
  const card = p.locator('.app-card.live', { hasText: 'Karyawan' });
  await say(p, 'Anda sudah masuk. Ketuk aplikasi yang mau dibuka.', { mark: card, tip: 'Hanya aplikasi yang boleh Anda pakai yang muncul di sini.' });
  await p.context().close();
});

await G({ key: 'masuk-lupa', topic: 'masuk', title: 'Lupa password', summary: 'Password tidak ingat' }, async () => {
  const p = await open(null);
  await p.goto(U.portal + '/masuk');
  const link = p.getByRole('link', { name: 'Lupa password?' });
  await say(p, 'Ketuk “Lupa password?”.', { mark: link });
  await link.click();
  await p.waitForTimeout(600);
  await say(p, 'Ikuti petunjuk di layar ini.', { tip: 'Cara paling cepat: minta Owner membuatkan “link reset password”. Link itu dikirim lewat WhatsApp.' });
  await say(null, 'Buka link yang dikirim Owner, lalu tulis password baru dua kali. Tekan “Simpan password baru”.', { tip: 'Paling sedikit 8 huruf. Pakai beberapa kata yang mudah Anda ingat.' });
  await p.context().close();
});

const portalIn = async (who) => {
  const p = await open(null);
  await p.goto(U.portal + '/masuk');
  await p.locator('input[type=email]').fill(who + '@contoh.test');
  await p.locator('input[type=password]').fill('DevOwner123!');
  await btn(p, 'Masuk').click();
  await p.waitForURL(/dashboard/);
  await p.locator('.app-grid').waitFor();
  return p;
};

await G({ key: 'masuk-password', topic: 'masuk', title: 'Ganti password', summary: 'Supaya akun Anda aman' }, async () => {
  const p = await portalIn('staff');
  const menu = p.locator('.user-menu-btn');
  await say(p, 'Di Portal, ketuk lingkaran nama Anda di kanan atas.', { mark: menu });
  await menu.click();
  const prof = p.getByRole('menuitem', { name: 'Profil Saya' });
  await say(p, 'Ketuk “Profil Saya”.', { mark: prof });
  await prof.click();
  const b = btn(p, 'Ganti password');
  await say(p, 'Ketuk “Ganti password”.', { mark: b });
  await b.click();
  await say(p, 'Isi password lama, lalu password baru dua kali. Tekan “Simpan password”.', { mark: btn(p, 'Simpan password'), tip: 'Jangan beri tahu password Anda kepada siapa pun.' });
  await p.keyboard.press('Escape');
  await p.context().close();
});

await G({ key: 'masuk-foto', topic: 'masuk', title: 'Pasang foto profil', summary: 'Foto Anda di aplikasi' }, async () => {
  const p = await portalIn('staff');
  await p.goto(U.portal + '/profil');
  const b = btn(p, 'Pilih foto');
  await say(p, 'Buka “Profil Saya”, lalu ketuk “Pilih foto”.', { mark: b });
  await p.locator('input[type=file]').first().setInputFiles(png.face);
  await p.locator('.crop-stage img').waitFor();
  await say(p, 'Geser foto dengan satu jari. Cubit dengan dua jari untuk memperbesar.', { tip: 'Sama seperti memasang foto profil WhatsApp.' });
  await say(p, 'Kalau sudah pas, tekan “Pakai foto”.', { mark: btn(p, 'Pakai foto') });
  await p.context().close();
});

await G({ key: 'masuk-ikon', topic: 'masuk', title: 'Pasang ikon di layar HP', summary: 'Supaya tinggal sekali ketuk' }, async () => {
  await say(null, 'Buka Portal Van Damik di Chrome (HP Android) atau Safari (iPhone).');
  await say(null, 'Android: ketuk titik tiga ⋮ di kanan atas. Lalu pilih “Tambahkan ke layar utama”.');
  await say(null, 'iPhone: ketuk tombol Bagikan (kotak dengan panah ke atas). Lalu pilih “Tambah ke Layar Utama”.');
  await say(null, 'Tekan “Tambah”. Sekarang ada ikon Van Damik di layar HP Anda.', { tip: 'Tulisan di HP Anda bisa sedikit berbeda.' });
});

await G({ key: 'masuk-izin', topic: 'masuk', title: 'Izin kamera dan lokasi', summary: 'HP bertanya “Izinkan?”' }, async () => {
  await say(null, 'Saat absen, HP bertanya apakah boleh memakai lokasi dan kamera. Pilih “Izinkan” atau “Saat menggunakan aplikasi”.');
  await say(null, 'Kalau dulu terlanjur menekan “Blokir”: di Chrome, ketuk gambar kecil di sebelah kiri alamat web, di bagian atas layar.');
  await say(null, 'Pilih “Izin”. Nyalakan “Lokasi” dan “Kamera”. Lalu muat ulang halaman.');
  await say(null, 'Pastikan juga Lokasi (GPS) di HP menyala. Tarik layar dari atas ke bawah, lalu ketuk gambar Lokasi.');
});

// =====================================================================  ABSEN & TUGAS
const s = await open('staff');
await G({ key: 'absen-masuk', topic: 'absen', title: 'Absen masuk', summary: 'Dilakukan setiap mulai kerja' }, async () => {
  await s.goto(U.hr + '/');
  await say(s, 'Datang ke toko dulu. Buka aplikasi Karyawan, lalu tekan “Absen Masuk”.', { mark: btn(s, 'Absen Masuk'), tip: 'Pakai HP atau tablet. Di komputer absen tidak bisa dibuka.' });
  await btn(s, 'Absen Masuk').click();
  await s.getByText('Lokasi sesuai').waitFor();
  await say(s, 'Tunggu sampai muncul “Lokasi sesuai”. Lalu tekan “Ambil foto wajah”.', { mark: btn(s, 'Ambil foto wajah') });
  await s.scene('face');
  await btn(s, 'Ambil foto wajah').click();
  await s.locator('.shutter:not([disabled])').waitFor();
  await say(s, 'Lihat ke kamera. Tekan tombol bulat putih.', { mark: s.locator('.shutter'), tip: 'Kalau gelap, nyalakan flash dengan tombol di kanan atas.' });
  await shoot(s);
  await say(s, 'Foto sudah jelas? Tekan “Absen Masuk sekarang”. Kalau buram, tekan “Ulangi”.', { mark: s.locator('.fs-bottom .btn-primary') });
  await use(s);
  await s.getByRole('link', { name: 'Buka Kasir' }).waitFor();
  await s.waitForTimeout(600);
  await say(s, 'Selesai. Jam masuk Anda tercatat. Langkah berikutnya muncul sendiri: “Buka Kasir”.', { top: true, tip: 'Urutannya selalu sama: absen masuk, buka kasir, lalu laporan buka toko.' });
});

await G({ key: 'absen-gagal', topic: 'absen', title: 'Kalau tidak bisa absen', summary: 'Di luar lokasi, atau belum waktunya' }, async () => {
  const p = await open('staff2', { geo: { latitude: -5.153, longitude: 119.438, accuracy: 10 } });
  await p.goto(U.hr + '/');
  await btn(p, 'Absen Masuk').click();
  await p.getByText('Anda di luar lokasi toko').waitFor();
  await say(p, 'Muncul “Anda di luar lokasi toko”? Artinya HP membaca Anda masih jauh dari toko.');
  await say(p, 'Masuk ke area toko. Tunggu sebentar, lalu tekan “Coba lagi”.', { mark: btn(p, 'Coba lagi'), tip: 'Di dalam ruangan GPS kadang salah. Coba berdiri dekat pintu atau jendela.' });
  await say(null, 'Muncul “belum waktunya”? Artinya jam kerja Anda belum mulai. Coba lagi paling cepat 1 jam sebelum jam kerja.');
  await say(null, 'Muncul “Absensi hanya dapat diakses melalui HP atau tablet”? Buka aplikasi Karyawan dari HP Anda.', { tip: 'Sudah pakai HP? Matikan pilihan “Situs desktop” di menu browser, lalu buka lagi.' });
  await say(null, 'Masih tidak bisa? Hubungi Owner atau Admin. Mereka bisa mencatat absen Anda.');
  await p.context().close();
});

// =====================================================================  KASIR
await G({ key: 'kasir-buka', topic: 'kasir', title: 'Buka shift kasir', summary: 'Hitung uang laci, lalu mulai jualan' }, async () => {
  await s.goto(U.pos + '/kasir');
  await say(s, 'Buka aplikasi POS. Tekan “Buka shift”.', { mark: btn(s, 'Buka shift'), tip: 'Tertulis “Kasir belum bisa dibuka”? Absen masuk dulu di aplikasi Karyawan.' });
  await btn(s, 'Buka shift').click();
  for (const k of ['1', '00', '000']) await btn(s, k, { exact: true }).click();
  await say(s, 'Hitung uang di laci. Tulis jumlahnya dengan tombol angka. Lalu tekan “Simpan”.', { mark: btn(s, 'Simpan') });
  await btn(s, 'Simpan').click();
  await s.locator('.pcard').first().waitFor();
  await s.waitForTimeout(600);
  await say(s, 'Kasir sudah buka. Sekarang isi laporan buka toko di aplikasi Karyawan.');
});

await G({ key: 'absen-laporan-buka', topic: 'absen', title: 'Laporan buka toko', summary: 'Isi setelah membuka kasir' }, async () => {
  await s.goto(U.hr + '/');
  const isi = s.locator('.job', { hasText: 'Laporan Buka Toko' }).getByRole('link');
  await say(s, 'Kasir sudah dibuka? Kembali ke aplikasi Karyawan, lalu tekan “Isi laporan”.', { mark: isi });
  await isi.click();
  const t1 = s.locator('.task', { hasText: 'Nyalakan lampu' });
  await t1.waitFor();
  await say(s, 'Kerjakan tugasnya. Kalau sudah, ketuk kotak centangnya.', { mark: t1.locator('input[type=checkbox]') });
  await t1.locator('input[type=checkbox]').click();
  await s.waitForTimeout(600);
  const t2 = s.locator('.task', { hasText: 'Foto etalase' });
  await say(s, 'Ada tugas yang wajib difoto. Lihat dulu contoh foto yang benar.', { mark: t2.locator('.example') });
  await say(s, 'Tekan “Ambil foto”.', { mark: t2.getByRole('button', { name: 'Ambil foto' }) });
  await s.scene('shelf');
  await t2.getByRole('button', { name: 'Ambil foto' }).click();
  await s.locator('.shutter:not([disabled])').waitFor();
  await say(s, 'Arahkan kamera supaya mirip contoh. Tekan tombol bulat putih, lalu “Pakai foto ini”.', { mark: s.locator('.shutter') });
  await shoot(s);
  await use(s);
  await t2.locator('.photo-row img').waitFor();
  await say(s, 'Foto terkirim sendiri. Anda bisa lanjut ke tugas berikutnya tanpa menunggu.', { mark: t2.locator('.photo-row'), tip: 'Tertulis “Gagal”? Periksa internet, lalu tekan “Coba lagi”. Jangan tutup halaman sebelum foto terkirim.' });
  await t2.locator('input[type=checkbox]').click();
  await s.waitForTimeout(700);
  await say(s, 'Semua sudah? Tekan “Kirim laporan”.', { mark: btn(s, 'Kirim laporan'), tip: 'Isian tersimpan sendiri. Kalau HP mati, Anda bisa lanjut lagi nanti.' });
  await btn(s, 'Kirim laporan').click();
  await s.getByText(/Dikirim oleh/).waitFor();
});

await G({ key: 'kasir-jual', topic: 'kasir', title: 'Jual dan terima uang tunai', summary: 'Dari pilih menu sampai kembalian' }, async () => {
  await s.goto(U.pos + '/kasir');
  const cards = s.locator('.pcard', { hasText: 'Roti Bakar Cokelat' });
  await say(s, 'Ketuk menu yang dipesan.', { mark: cards.first(), tip: 'Menu tidak terlihat? Ganti pilihan “Populer” ke kelompok lain, atau cari namanya.' });
  await cards.first().click();
  await s.getByRole('button', { name: /^Medium/ }).click();
  await s.getByRole('button', { name: /^Saus Cokelat/ }).click();
  await say(s, 'Pilih ukuran dan tambahan. Lalu tekan “Tambahkan”.', { mark: btn(s, /^Tambahkan/) });
  await btn(s, /^Tambahkan/).click();
  await s.waitForTimeout(400);
  const fab = s.locator('.cart-fab');
  await say(s, 'Sudah semua? Ketuk keranjang di bawah.', { mark: fab });
  await fab.click();
  await s.waitForTimeout(400);
  await say(s, 'Periksa pesanan. Pilih Dine In, Take Away, atau Online Order. Lalu tekan “Bayar”.', { mark: s.locator('.sheet').getByRole('button', { name: 'Bayar' }) });
  await s.locator('.sheet').getByRole('button', { name: 'Bayar' }).click();
  const uang = s.getByRole('button', { name: 'Rp20.000' });
  await uang.click();
  await say(s, 'Ketuk jumlah uang yang diberikan pembeli. Kembaliannya langsung terlihat.', { mark: [uang, s.locator('.change-box')] });
  const bayar = btn(s, /Bayar Tunai/);
  await say(s, 'Tekan “Bayar Tunai”.', { mark: bayar });
  await bayar.click();
  await s.getByText('Pembayaran berhasil').waitFor();
  await say(s, 'Selesai. Berikan kembalian. Struk bisa dicetak. Tekan “Transaksi baru” untuk pembeli berikutnya.', { mark: btn(s, 'Transaksi baru') });
  await btn(s, 'Transaksi baru').click();
});

await G({ key: 'kasir-kas', topic: 'kasir', title: 'Uang keluar dari laci', summary: 'Misalnya bayar kurir atau beli es' }, async () => {
  await s.goto(U.pos + '/kasir');
  await s.locator('.pcard').first().waitFor();
  const menu = btn(s, /Menu/);
  await say(s, 'Di kasir, ketuk tombol menu di kanan atas.', { mark: menu });
  await menu.click();
  const kas = btn(s, 'Kas masuk / keluar');
  await say(s, 'Ketuk “Kas masuk / keluar”.', { mark: kas });
  await kas.click();
  await s.getByRole('radio', { name: 'Biaya kurir' }).click();
  await say(s, 'Pilih “Pengeluaran”. Lalu pilih uangnya untuk apa.', { mark: s.getByRole('radio', { name: 'Biaya kurir' }) });
  for (const k of ['1', '5', '000']) await btn(s, k, { exact: true }).click();
  await say(s, 'Tulis jumlah uangnya. Lalu tekan “Lanjut”.', { mark: btn(s, 'Lanjut') });
  await btn(s, 'Lanjut').click();
  await say(s, 'Periksa lagi. Kalau benar, tekan “Simpan”.', { mark: dlg(s).getByRole('button').last(), tip: 'Semua uang yang keluar dari laci harus dicatat, supaya tutup shift tidak selisih.' });
  await dlg(s).getByRole('button').last().click();
  await s.waitForTimeout(500);
});

await G({ key: 'kasir-struk', topic: 'kasir', title: 'Cetak ulang struk', summary: 'Struk hilang atau kertas habis' }, async () => {
  await s.goto(U.pos + '/kasir');
  await s.locator('.pcard').first().waitFor();
  const r = btn(s, /Riwayat|Transaksi/);
  await say(s, 'Di kasir, ketuk gambar struk di atas.', { mark: r });
  await r.click();
  const c = s.getByRole('button', { name: 'Cetak' }).first();
  await say(s, 'Cari transaksinya. Tekan “Cetak”.', { mark: c });
  await s.keyboard.press('Escape');
});

await G({ key: 'kasir-tutup', topic: 'kasir', title: 'Tutup shift kasir', summary: 'Hitung uang laci sebelum pulang' }, async () => {
  await s.goto(U.pos + '/kasir');
  await s.locator('.pcard').first().waitFor();
  await btn(s, /Menu/).click();
  const t = btn(s, 'Tutup shift');
  await say(s, 'Ketuk tombol menu di kanan atas, lalu “Tutup shift”.', { mark: t, tip: 'Tertulis “Belum waktunya tutup kasir”? Tunggu sampai jam yang tertulis di situ.' });
  await t.click();
  const box = s.locator('.kv dd').last();
  await box.waitFor();
  const want = (await dlg(s).innerText()).match(/Saldo kas \(di laci\)\s*Rp([\d.]+)/)[1].replace(/\D/g, '');
  await say(s, 'Hitung semua uang di laci dengan teliti.', { tip: 'Pisahkan dulu berdasarkan lembarannya supaya mudah dihitung.' });
  for (const d of want) await btn(s, d, { exact: true }).click();
  await say(s, 'Tulis jumlahnya. Kalau selisih Rp0, berarti pas.', { mark: s.locator('.change-box') });
  const ok = dlg(s).getByRole('button', { name: 'Tutup shift' });
  await say(s, 'Tekan “Tutup shift”.', { mark: ok, tip: 'Kalau ada selisih, hitung lagi. Masih selisih? Tulis alasannya di catatan.' });
  await ok.click();
  await s.getByText(/ditutup/).first().waitFor();
  await say(s, 'Kasir sudah ditutup. Tekan “Lanjut tutup toko” untuk mengisi laporan tutup toko.', { mark: s.getByRole('link', { name: 'Lanjut tutup toko' }) });
  await btn(s, 'Selesai').click();
});

// =====================================================================  STOK
await G({ key: 'stok-datang', topic: 'stok', title: 'Cek barang datang', summary: 'Cocokkan barang dengan pesanan' }, async () => {
  await s.goto(U.st + '/');
  const a = s.locator('a.tile', { hasText: 'Barang Datang' }).first();
  await say(s, 'Buka aplikasi Stock Input. Ketuk “Barang Datang”.', { mark: a });
  await s.goto(U.st + '/barang');
  const o = s.locator('.list-item', { hasText: 'CV Sumber' }).first();
  await say(s, 'Pilih pesanan dari toko yang mengirim barang.', { mark: o });
  await o.click();
  const line = (n) => s.locator('.line', { hasText: n });
  await line('Roti tawar').waitFor();
  const yes = line('Roti tawar').getByRole('button', { name: 'Sesuai' });
  await say(s, 'Hitung barangnya satu per satu. Jumlahnya sama dengan pesanan? Tekan “Sesuai”.', { mark: yes });
  await yes.click();
  const bad = line('Susu').getByRole('button', { name: 'Ada masalah' });
  await say(s, 'Jumlahnya kurang, lebih, atau rusak? Tekan “Ada masalah”.', { mark: bad });
  await bad.click();
  await s.getByRole('radio', { name: /Kurang/ }).click();
  await dlg(s).locator('input[inputmode=decimal]').fill('3,5');
  await say(s, 'Pilih masalahnya. Tulis jumlah yang benar-benar datang. Lalu tekan “Simpan”.', { mark: btn(s, 'Simpan'), tip: 'Kalau ada barang rusak, barangnya wajib difoto.' });
  await btn(s, 'Simpan').click();
  await line('Kemasan').getByRole('button', { name: 'Sesuai' }).click();
  await s.waitForTimeout(400);
  await line('Keju').getByRole('button', { name: 'Sesuai' }).click();
  await s.waitForTimeout(500);
  const f = s.locator('#foto-barang').getByRole('button', { name: 'Ambil foto' });
  await say(s, 'Foto semua barang yang datang, atau notanya.', { mark: f });
  await s.scene('goods');
  await f.click();
  await shoot(s);
  await use(s);
  await s.locator('#foto-barang img').waitFor();
  await say(s, 'Tekan “Kirim hasil cek”. Admin akan memeriksa.', { mark: btn(s, 'Kirim hasil cek') });
  await btn(s, 'Kirim hasil cek').click();
  await s.waitForTimeout(1200);
});

await G({ key: 'stok-hitung', topic: 'stok', title: 'Hitung stok', summary: 'Tulis jumlah barang yang ada sekarang' }, async () => {
  await s.goto(U.st + '/hitung');
  const line = (n) => s.locator('.line', { hasText: n });
  await line('Roti tawar').waitFor();
  await say(s, 'Buka Stock Input, ketuk “Hitung”. Ini daftar barang yang harus dihitung hari ini.');
  await s.getByLabel('Jumlah Roti tawar').fill('55');
  await line('Roti tawar').getByText('Tersimpan', { exact: true }).waitFor();
  await s.waitForTimeout(600);
  await say(s, 'Hitung barangnya. Tulis angkanya. Angka langsung tersimpan sendiri.', { mark: s.getByLabel('Jumlah Roti tawar'), tip: 'Perhatikan satuannya: pcs = buah, g = gram, ml = mililiter.' });
  const h = line('Keju').getByRole('button', { name: 'Habis' });
  await say(s, 'Barangnya tidak ada sama sekali? Tekan “Habis”.', { mark: h });
  await h.click();
  await s.getByLabel('Jumlah Susu').fill('1500');
  await line('Susu').getByText('Tersimpan', { exact: true }).waitFor();
  await s.waitForTimeout(500);
  await say(s, 'Semua sudah dihitung? Tekan “Kirim hitungan”.', { mark: btn(s, 'Kirim hitungan'), tip: 'Tulis jumlah yang sebenarnya. Jangan menebak.' });
  await btn(s, 'Kirim hitungan').click();
  await s.getByText('Sudah dikirim').first().waitFor();
});

await G({ key: 'stok-lapor', topic: 'stok', title: 'Lapor barang habis atau rusak', summary: 'Beri tahu Admin dengan foto' }, async () => {
  await s.goto(U.st + '/lapor');
  const b = btn(s, 'Buat laporan');
  await say(s, 'Buka Stock Input, ketuk “Lapor”. Lalu tekan “Buat laporan”.', { mark: b });
  await b.click();
  const r = s.getByRole('radio', { name: /Rusak/ });
  await r.click();
  await say(s, 'Pilih masalahnya: habis, hampir habis, rusak, atau lainnya.', { mark: r });
  const pilih = btn(s, 'Pilih barang');
  await pilih.click();
  await dlg(s).getByText('Meses').click();
  await s.waitForTimeout(300);
  const qty = s.getByLabel('Berapa yang rusak?').last();
  await qty.fill('250');
  await say(s, 'Pilih barangnya. Kalau rusak, tulis berapa yang rusak.', { mark: qty, tip: 'Perhatikan satuannya. 250 g = 250 gram.' });
  await say(s, 'Tekan “Ambil foto” dan foto barangnya.', { mark: btn(s, 'Ambil foto') });
  await s.scene('damaged');
  await btn(s, 'Ambil foto').click();
  await shoot(s);
  await use(s);
  await say(s, 'Tekan “Kirim laporan”. Admin langsung melihatnya.', { mark: btn(s, 'Kirim laporan'), tip: 'Salah tulis? Ketuk titik tiga di laporan Anda, lalu pilih “Koreksi” atau “Batalkan”. Hanya bisa di hari yang sama.' });
  await btn(s, 'Kirim laporan').click();
  await s.getByText('Meses').last().waitFor();
});

// =====================================================================  BELANJA
await G({ key: 'beli-catat', topic: 'beli', title: 'Catat belanja bahan', summary: 'Setelah belanja di pasar atau toko' }, async () => {
  await s.goto(U.inv + '/');
  const plus = s.locator('.bottom-nav a.fab');
  await say(s, 'Buka aplikasi Purchase. Ketuk tombol bulat “Beli”.', { mark: plus });
  await s.goto(U.inv + '/beli/baru');
  const sup = s.locator('.field', { hasText: 'Supplier' }).locator('button').first();
  await say(s, 'Ketuk “Supplier”, lalu pilih toko tempat Anda belanja.', { mark: sup, tip: 'Toko tidak ada di daftar? Centang “Toko belum terdaftar”, lalu tulis namanya.' });
  await sup.click();
  await dlg(s).getByText('Toko Makmur').click();
  const add = btn(s, 'Tambah bahan');
  await say(s, 'Tekan “Tambah bahan”. Pilih bahan yang dibeli.', { mark: add });
  await add.click();
  await dlg(s).getByText('Margarin').click();
  await s.getByLabel('Jumlah Margarin').fill('1000');
  await s.locator('.field', { hasText: 'Harga /' }).locator('input').fill('40');
  await say(s, 'Tulis jumlah dan harganya. Lihat satuannya baik-baik.', { mark: s.locator('.line-card').first(), tip: 'Contoh: 1 kilogram = 1.000 gram. Satuan bisa diganti.' });
  const fold = s.getByRole('button', { name: /Nota, ongkir/ });
  await fold.click();
  const foto = btn(s, /Foto nota|Kamera|Ambil foto/);
  await say(s, 'Buka “Nota, ongkir, diskon, foto”. Lalu foto notanya.', { mark: foto });
  await s.scene('receipt');
  await foto.click();
  await shoot(s);
  await use(s);
  await s.waitForTimeout(400);
  const k = btn(s, 'Kirim ke Admin');
  await say(s, 'Tekan “Kirim ke Admin”. Selesai.', { mark: k, tip: 'Simpan nota aslinya untuk diberikan ke Admin.' });
  await k.click();
  await s.waitForTimeout(900);
});

await G({ key: 'beli-ro', topic: 'beli', title: 'Buat Request Order', summary: 'Rencana pesan bahan ke supplier' }, async () => {
  await s.goto(U.inv + '/ro/baru');
  const sup = btn(s, /Pilih supplier/);
  await say(s, 'Buka aplikasi Purchase, tekan “Request Order”. Pilih dulu supplier atau pabriknya.', { mark: sup });
  await sup.click();
  await dlg(s).getByText('CV Sumber').click();
  const add = btn(s, 'Tambah bahan');
  await say(s, 'Tekan “Tambah bahan”. Yang muncul hanya bahan dari supplier itu.', { mark: add });
  await add.click();
  await dlg(s).getByText('Roti tawar').first().click();
  await s.getByLabel('Jumlah Roti tawar').fill('100');
  await say(s, 'Tulis jumlahnya. Harganya terisi sendiri.', { mark: s.getByLabel('Jumlah Roti tawar') });
  await say(s, 'Tekan “Simpan Request Order”.', { mark: btn(s, 'Simpan Request Order'), tip: 'Ini baru rencana. Stok bertambah setelah barangnya dibeli dan diperiksa.' });
  await btn(s, 'Simpan Request Order').click();
  await s.waitForURL(/ro\/\d+/);
  const pics = s.locator('.ro-pics');
  await pics.locator('.ro-pic img').first().waitFor();
  await say(s, 'Gambar kotak untuk supplier langsung jadi. Tekan gambarnya atau “Unduh”, lalu kirim lewat WhatsApp.', { mark: pics, tip: 'Gambar hanya berisi bahan, jumlah, dan catatan. Harga tidak ikut. Daftar panjang dibagi jadi beberapa gambar (1/2, 2/2).' });
  await say(s, 'Request Order ini juga muncul di menu “Pembelian” dengan tanda “Menunggu konfirmasi”. Setelah supplier setuju, tekan “Konfirmasi jadi pembelian”.', { mark: s.getByText(/Belum menjadi pembelian/), tip: 'Stok baru bertambah setelah barangnya diterima dan diperiksa.' });
});

// =====================================================================  TUTUP TOKO
await G({ key: 'absen-tutup', topic: 'absen', title: 'Tutup toko dan absen pulang', summary: 'Urutan sebelum pulang' }, async () => {
  await s.goto(U.hr + '/');
  await say(s, 'Urutannya: tutup kasir, laporan tutup toko, lalu absen pulang. Langkah yang harus dikerjakan berwarna merah muda.', { top: true, tip: 'Tertulis “Belum waktunya tutup toko”? Tunggu sampai jam yang tertulis di situ.' });
  const isi = s.locator('.job', { hasText: 'Laporan Tutup Toko' }).getByRole('link');
  await say(s, 'Setelah kasir ditutup, tekan “Isi laporan”. Kerjakan semua tugasnya.', { mark: isi });
  await s.goto(U.hr + '/laporan/closing');
  await s.locator('.task', { hasText: 'Bersihkan meja' }).locator('input[type=checkbox]').click();
  await s.waitForTimeout(600);
  const c = s.locator('.task', { hasText: 'Kunci pintu' });
  await s.scene('door');
  await c.getByRole('button', { name: 'Ambil foto' }).click();
  await shoot(s);
  await use(s);
  await c.locator('.photo-row img').waitFor();
  await c.locator('input[type=checkbox]').click();
  await s.waitForTimeout(700);
  await say(s, 'Semua sudah dicentang dan difoto? Tekan “Kirim laporan”.', { mark: btn(s, 'Kirim laporan') });
  await btn(s, 'Kirim laporan').click();
  await s.getByText(/Dikirim oleh/).waitFor();
  await s.goto(U.hr + '/');
  const pulang = btn(s, 'Absen Pulang');
  await say(s, 'Sekarang tekan “Absen Pulang”. Lakukan di toko.', { mark: pulang, tip: 'Belum muncul? Masih ada stok yang harus dihitung. Tekan “Hitung stok” dulu.' });
  await pulang.click();
  await s.scene('face');
  await btn(s, 'Ambil foto wajah').click();
  await shoot(s);
  await use(s);
  await s.getByText(/Sesi kerja selesai/).waitFor();
  await say(s, 'Selesai. Hati-hati di jalan!', { top: true });
});

// =====================================================================  ADMIN
const o = await open('owner');
const A = { audience: 'admin' };
await G({ ...A, key: 'kelola-karyawan', topic: 'kelola', title: 'Tambah karyawan baru', summary: 'Buat akun, beri akses, lalu daftarkan' }, async () => {
  const p = await portalIn('owner');
  await p.goto(U.portal + '/pengguna');
  const inv = p.getByRole('link', { name: 'Undang Pengguna' });
  await say(p, 'Di Portal, buka menu “Pengguna”. Tekan “Undang Pengguna”.', { mark: inv });
  await inv.click();
  await p.locator('input[type=email]').fill('sinta@contoh.com');
  await field(p, 'Nama lengkap').fill('Sinta Dewi');
  await field(p, 'Jabatan').fill('Kasir');
  await say(p, 'Tulis email, nama, dan jabatannya.', { mark: p.locator('fieldset').first(), tip: 'Satu orang satu akun. Jangan memakai akun bersama-sama.' });
  const acc = p.getByRole('group', { name: 'Akses aplikasi' });
  for (const m of ['POS', 'Stock Input', 'Karyawan', 'Panduan']) await acc.locator('label', { hasText: m }).first().click();
  await say(p, 'Centang aplikasi yang boleh dibuka. Minimal: Karyawan, Stock Input, dan Panduan. Kasir tambah POS.', { mark: acc });
  await btn(p, 'Buat Undangan').click();
  const salin = btn(p, /Salin/);
  await say(p, 'Tekan “Salin Link”. Kirim link itu ke karyawan lewat WhatsApp.', { mark: salin, tip: 'Link hanya tampil sekali. Karyawan membukanya untuk membuat password sendiri.' });
  await p.context().close();
  await o.goto(U.hr + '/karyawan');
  const add = btn(o, 'Tambah');
  await say(o, 'Buka aplikasi Karyawan, menu “Karyawan”. Tekan “Tambah”, lalu pilih namanya.', { mark: add });
  await say(null, 'Terakhir, atur jadwal kerja dan gajinya. Tanpa jadwal, karyawan belum bisa absen.');
});

await G({ ...A, key: 'kelola-jadwal', topic: 'kelola', title: 'Atur jadwal kerja', summary: 'Jam masuk, jam pulang, dan hari libur' }, async () => {
  await o.goto(U.hr + '/karyawan');
  const row = o.locator('.list-item', { hasText: 'Rina' }).first();
  await say(o, 'Buka aplikasi Karyawan, menu “Karyawan”. Ketuk nama orangnya.', { mark: row });
  await row.click();
  await o.waitForTimeout(500);
  await o.goto(o.url().split('?')[0] + '?tab=jadwal');
  const day = o.locator('.sched-row').first();
  await say(o, 'Pilih “Jadwal”. Centang hari kerjanya, lalu isi jam masuk dan jam pulang.', { mark: day, tip: 'Hari yang tidak dicentang berarti libur.' });
  const save = btn(o, 'Simpan jadwal');
  await say(o, 'Tekan “Simpan jadwal”.', { mark: save });
  const one = btn(o, 'Ubah satu hari');
  await say(o, 'Tukar hari atau lembur sekali saja? Pakai “Ubah satu hari”. Sakit atau izin? Pakai “Catat izin / sakit”.', { mark: one });
});

await G({ ...A, key: 'kelola-lokasi', topic: 'kelola', title: 'Atur lokasi dan jam absen', summary: 'Supaya absen hanya bisa di toko' }, async () => {
  await o.goto(U.hr + '/pengaturan');
  const b = btn(o, 'Pakai lokasi saya sekarang');
  await say(o, 'Berdirilah di toko. Buka aplikasi Karyawan, menu “Aturan & Lokasi”. Tekan “Pakai lokasi saya sekarang”.', { mark: b, tip: 'Sedang tidak di toko? Pakai “Isi dari Google Maps”.' });
  const r = o.getByLabel('Jarak paling jauh dari toko (meter)');
  await r.fill('80');
  await say(o, 'Tulis jarak paling jauh dari toko. Saran: 100 meter.', { mark: r });
  const jam = o.getByRole('button', { name: /Jam absen/ });
  await jam.click();
  await say(o, 'Buka “Jam absen”. Di sini Anda mengatur berapa menit sebelum jam kerja karyawan boleh absen.', { mark: jam });
  await say(o, 'Tekan “Simpan aturan”.', { mark: btn(o, 'Simpan aturan') });
});

await G({ ...A, key: 'kelola-tugas', topic: 'kelola', title: 'Buat tugas toko dengan contoh foto', summary: 'Untuk laporan buka dan tutup toko' }, async () => {
  await o.goto(U.hr + '/daftar-tugas');
  const b = btn(o, 'Tugas baru');
  await say(o, 'Buka aplikasi Karyawan, menu “Daftar Tugas”. Tekan “Tugas baru”.', { mark: b });
  await b.click();
  await o.getByLabel('Nama tugas').fill('Foto area kasir');
  await say(o, 'Tulis nama tugas yang jelas.', { mark: o.getByLabel('Nama tugas') });
  const both = dlg(o).getByRole('tab', { name: 'Keduanya' });
  await say(o, 'Pilih muncul di laporan mana: Buka Toko, Tutup Toko, atau Keduanya.', { mark: both, tip: 'Bisa dipindah kapan saja. Contoh foto dan riwayatnya tidak hilang.' });
  const kapan = o.getByLabel('Kapan dikerjakan');
  await kapan.selectOption('interval');
  await o.getByLabel('Jarak hari').fill('3');
  await say(o, 'Pilih kapan dikerjakan: setiap hari, hari tertentu, tanggal tertentu tiap bulan, setiap beberapa hari, atau tanggal pilihan. Contoh: “Setiap 3 hari” mulai hari ini.', { mark: dlg(o).locator('[data-testid=interval-summary]'), tip: 'Karyawan hanya melihat tugas yang jadwalnya hari itu, lengkap dengan tanggal berikutnya.' });
  await kapan.selectOption('daily');
  const pick = dlg(o).getByRole('button', { name: 'Pilih foto' });
  await say(o, 'Tekan “Pilih foto” untuk memasang contoh foto yang benar.', { mark: pick });
  await dlg(o).locator('input[type=file]').setInputFiles(png.kasir);
  await o.locator('.crop-stage img').waitFor();
  await say(o, 'Geser dan cubit foto supaya pas di dalam kotak. Lalu tekan “Pakai foto”.', { mark: btn(o, 'Pakai foto') });
  await btn(o, 'Pakai foto').click();
  await o.locator('.crop-stage').waitFor({ state: 'detached' });
  const w = o.locator('.switch-row', { hasText: 'Wajib pakai foto' });
  await say(o, '“Wajib pakai foto” sudah menyala. Matikan kalau tugasnya cukup dicentang.', { mark: w });
  await say(o, 'Tekan “Simpan”. Karyawan langsung melihat tugas dan contohnya.', { mark: btn(o, 'Simpan') });
  await btn(o, 'Simpan').click();
  await o.waitForTimeout(700);
  await say(o, 'Atur urutannya: tahan tanda titik-titik di kiri lalu geser. Boleh juga tekan panah naik atau turun.', { mark: o.locator('.grip').first(), tip: 'Urutan ini sama dengan yang dilihat karyawan.' });
  await say(o, 'Tekan “Preview” untuk melihat tampilannya di HP karyawan. Tidak ada yang terkirim.', { mark: o.getByRole('link', { name: 'Preview' }).or(o.getByRole('button', { name: 'Preview' })).first() });
});

await G({ ...A, key: 'kelola-stok', topic: 'kelola', title: 'Setujui barang datang dan hitungan stok', summary: 'Stok berubah setelah Anda setujui' }, async () => {
  await o.goto(U.st + '/');
  const a = o.locator('a.tile', { hasText: 'Periksa' }).first();
  await say(o, 'Buka Stock Input. Angka merah di “Periksa” artinya ada yang menunggu Anda.', { mark: a });
  await o.goto(U.st + '/periksa');
  const d = o.locator('.list-item', { hasText: 'CV Sumber' }).first();
  await say(o, 'Ketuk yang mau diperiksa.', { mark: d });
  await d.click();
  const ok = btn(o, 'Setujui');
  await say(o, 'Lihat jumlah dan fotonya. Kalau benar, tekan “Setujui”. Barang langsung masuk stok.', { mark: ok, tip: 'Ada yang salah? Pilih cek ulang, lalu tulis alasannya.' });
  await ok.click();
  await dlg(o).getByRole('button', { name: 'Setujui' }).click();
  await o.waitForTimeout(900);
  await o.goto(U.st + '/periksa');
  await o.locator('section', { hasText: 'Hitung stok' }).locator('a').first().click();
  await o.getByText('Dihitung').first().waitFor();
  await say(o, 'Untuk hitung stok, Anda melihat selisihnya. Pilih “Ikuti hitungan” atau “Biarkan”. Lalu tekan “Setujui”.', { mark: btn(o, 'Setujui') });
});

await G({ ...A, key: 'kelola-gaji', topic: 'kelola', title: 'Bayar gaji dan kirim slip', summary: 'Hitung, sahkan, lalu catat bukti bayar' }, async () => {
  await o.goto(U.hr + '/penggajian');
  const b = btn(o, 'Hitung gaji');
  await say(o, 'Buka aplikasi Karyawan, menu “Gaji”. Tekan “Hitung gaji”.', { mark: b, tip: 'Pastikan aturan gaji tiap karyawan sudah diisi di menu “Karyawan”.' });
  await b.click();
  const d = dlg(o).locator('input[type=date]');
  await d.nth(0).fill(today);
  await d.nth(1).fill(today);
  await say(o, 'Pilih tanggal awal dan akhir. Lalu tekan “Hitung”.', { mark: btn(o, 'Hitung', { exact: true }) });
  await btn(o, 'Hitung', { exact: true }).click();
  const sah = btn(o, 'Sahkan gaji');
  await say(o, 'Periksa gaji setiap orang. Ketuk namanya untuk menambah bonus atau potongan. Kalau benar, tekan “Sahkan gaji”.', { mark: sah });
  await sah.click();
  await btn(o, 'Sahkan', { exact: true }).click();
  await o.getByText('Final').first().waitFor();
  const row = o.locator('.list-item', { hasText: 'Rina' }).first();
  await row.click();
  const bayar = btn(o, 'Catat bayar');
  await say(o, 'Sudah transfer? Ketuk nama karyawan, lalu tekan “Catat bayar”.', { mark: bayar });
  await bayar.click();
  await dlg(o).locator('input[type=file]').setInputFiles(png.transfer);
  await o.locator('.photo-pick img').waitFor();
  await say(o, 'Pasang foto bukti transfer. Lalu tekan “Simpan”.', { mark: btn(o, 'Simpan') });
  await btn(o, 'Simpan').click();
  await o.locator('.pay-line img').waitFor();
  await say(o, 'Selesai. Karyawan bisa melihat bukti dan mengunduh slip gajinya sendiri.');
  await o.keyboard.press('Escape');
});

await G({ ...A, key: 'kelola-cabang', topic: 'kelola', title: 'Atur lokasi dan jam toko', summary: 'Alamat, jam buka, dan jam mulai tutup toko' }, async () => {
  const p = await portalIn('owner');
  await p.goto(U.portal + '/cabang');
  const u = btn(p, 'Ubah');
  await say(p, 'Di Portal, buka menu “Cabang”. Tekan “Ubah”.', { mark: u });
  await u.click();
  const nm = p.getByLabel('Nama Cabang');
  await say(p, 'Isi “Nama Cabang” saja, misalnya “Outlet - Buduk”. Nama usaha “Warung Van Damik” sudah terpisah.', { mark: nm });
  const loc = p.getByLabel('Lokasi');
  await loc.fill('https://maps.app.goo.gl/ContohToko');
  await say(p, 'Isi “Lokasi”. Boleh tempel link dari Google Maps, boleh tulis alamatnya.', { mark: loc, tip: 'Di Google Maps: cari tokonya, tekan “Bagikan”, lalu “Salin link”.' });
  await p.getByLabel('Jam buka').fill('08:00');
  await p.getByLabel('Jam tutup').fill('22:00');
  const c = p.getByLabel('Tutup toko boleh dimulai pukul');
  await c.fill('21:30');
  await say(p, 'Isi jam buka dan jam tutup. Lalu isi “Tutup toko boleh dimulai pukul”.', { mark: c, tip: 'Sebelum jam itu karyawan belum bisa menutup kasir, mengisi laporan tutup toko, atau absen pulang.' });
  await say(p, 'Tekan “Simpan”.', { mark: btn(p, 'Simpan') });
  await p.evaluate(() => Object.keys(localStorage).filter((k) => /cabang/.test(k)).forEach((k) => localStorage.removeItem(k)));
  await say(null, 'Punya cabang baru? Tekan “Tambah Cabang”. Lalu di menu “Pengguna”, pilih karyawan yang bekerja di cabang itu.', { tip: 'Stok, kasir, absen, dan keuangan setiap cabang terpisah.' });
  await p.context().close();
});

await G({ ...A, key: 'kelola-supplier', topic: 'kelola', title: 'Atur bahan dan harga supplier', summary: 'Supaya Request Order terisi sendiri' }, async () => {
  await o.goto(U.inv + '/master/supplier');
  const row = o.locator('.list-item', { hasText: 'CV Sumber' }).first();
  await say(o, 'Buka Purchase, menu “Data Master”, pilih “Supplier”. Ketuk nama supplier atau pabriknya.', { mark: row });
  await row.click();
  const add = btn(o, 'Tambah atau lepas bahan');
  await say(o, 'Tekan “Tambah atau lepas bahan”. Centang semua bahan yang dijual di situ.', { mark: add });
  const it = o.locator('.sup-item', { hasText: 'Roti tawar' });
  await it.locator('input').first().fill('1600');
  await say(o, 'Tulis harganya dan pilih satuannya.', { mark: it, tip: 'Harga ini muncul sendiri di Request Order. Request Order yang lama tidak berubah.' });
  await say(o, 'Tekan “Simpan daftar bahan”.', { mark: btn(o, 'Simpan daftar bahan') });
  await btn(o, 'Batal').click();
  await o.waitForTimeout(300);
});

await G({ ...A, key: 'kelola-rusak', topic: 'kelola', title: 'Bahan rusak dan Food Waste', summary: 'Kerugian bahan rusak masuk Cashflow sendiri' }, async () => {
  await o.goto(U.st + '/periksa');
  const isi = btn(o, 'Isi harga');
  await say(o, 'Laporan barang rusak dihitung nilainya secara otomatis. Kalau harganya belum diketahui, tekan “Isi harga”.', { mark: isi });
  await isi.click();
  await dlg(o).locator('input').first().fill('40000');
  await dlg(o).locator('select').selectOption('kg');
  await say(o, 'Tulis harga dan satuannya. Lalu tekan “Simpan harga”.', { mark: btn(o, 'Simpan harga') });
  await btn(o, 'Simpan harga').click();
  await o.getByText(/Diisi Admin/).first().waitFor();
  await o.goto(U.cf + '/');
  const k = o.locator('a.kpi', { hasText: 'Food Waste' });
  await k.waitFor();
  await o.waitForTimeout(5000);
  await say(o, 'Di Cashflow, nilainya muncul di “Food Waste”. Ketuk untuk melihat rinciannya.', { mark: k, tip: 'Saldo kas tidak berkurang lagi, karena uangnya sudah keluar saat bahan dibeli.' });
  await say(null, 'Laporannya salah? Buka laporannya di Stock Input, ketuk titik tiga, lalu pilih “Koreksi” atau “Batalkan”. Cashflow ikut berubah.');
});

await G({ ...A, key: 'kelola-hapus', topic: 'kelola', title: 'Karyawan berhenti bekerja', summary: 'Nonaktifkan atau hapus' }, async () => {
  await o.goto(U.hr + '/karyawan');
  const row = o.locator('.list-item', { hasText: 'Rina' }).first();
  await say(o, 'Buka aplikasi Karyawan, menu “Karyawan”. Ketuk nama orangnya.', { mark: row });
  await row.click();
  const off = btn(o, 'Nonaktifkan');
  await off.scrollIntoViewIfNeeded();
  await say(o, 'Berhenti sementara? Tekan “Nonaktifkan”. Bisa diaktifkan lagi kapan saja.', { mark: off });
  const del = btn(o, 'Hapus');
  await say(o, 'Berhenti seterusnya? Tekan “Hapus”.', { mark: del });
  await del.click();
  await dlg(o).locator('input').first().waitFor();
  await say(o, 'Ketik namanya, lalu tekan “Hapus karyawan”.', { mark: dlg(o).locator('input').first(), tip: 'Akunnya hilang, tetapi riwayat absen, kasir, dan slip gajinya tetap tersimpan.' });
  await o.keyboard.press('Escape');
});

await G({ key: 'absen-gaji', topic: 'absen', title: 'Lihat gaji dan unduh slip', summary: 'Slip PDF siap cetak' }, async () => {
  await s.goto(U.hr + '/gaji');
  const row = s.getByRole('button', { name: /Lunas/ }).first();
  await say(s, 'Buka aplikasi Karyawan, ketuk “Gaji”. Pilih slip yang mau dilihat.', { mark: row });
  await row.click();
  await s.locator('.pay-line img').waitFor();
  const b = btn(s, /Unduh slip/);
  await say(s, 'Rincian gaji dan bukti pembayaran ada di sini. Tekan “Unduh slip (PDF)” untuk menyimpannya.', { mark: b, tip: 'Hanya Anda dan Owner yang bisa melihat gaji Anda. Slip ukurannya A4, siap dicetak.' });
  await s.keyboard.press('Escape');
});

await G({ ...A, key: 'kelola-produk', topic: 'kelola', title: 'Tambah atau ubah menu jualan', summary: 'Foto, harga, dan menu populer' }, async () => {
  await o.goto(U.pos + '/bo/produk');
  const b = btn(o, 'Produk');
  await say(o, 'Buka POS, masuk ke “Produk”. Tekan “+ Produk” untuk menu baru, atau ketuk menu yang mau diubah.', { mark: b });
  await o.getByText('Roti Bakar Cokelat').first().click();
  const foto = btn(o, /Ganti foto|Tambah foto/);
  await say(o, 'Ketuk “Ganti foto” untuk memasang foto menu. Fotonya bisa digeser dan diperbesar.', { mark: foto });
  const pop = o.locator('.switch-row', { hasText: 'Populer' });
  await say(o, 'Nyalakan “Populer” supaya menu ini selalu paling atas di layar kasir.', { mark: pop });
  await say(o, 'Tekan “Simpan perubahan”.', { mark: btn(o, 'Simpan perubahan') });
});

await G({ ...A, key: 'kelola-struk', topic: 'kelola', title: 'Atur struk dan diskon kasir', summary: 'Lihat contoh struk sebelum disimpan' }, async () => {
  await o.goto(U.pos + '/bo/pengaturan');
  const al = o.getByLabel('Alamat');
  await al.fill('Jl. Contoh No. 12');
  await say(o, 'Buka POS, masuk ke “Pengaturan”. Isi nama usaha, alamat, dan telepon.', { mark: al });
  const pv = o.locator('.receipt-preview');
  await say(o, 'Contoh struknya langsung berubah di bawah.', { mark: pv });
  const dis = o.locator('.switch-row', { hasText: 'Kasir boleh memberi diskon' });
  await say(o, '“Kasir boleh memberi diskon” dimatikan? Maka tombol diskon tidak muncul di layar kasir.', { mark: dis });
  await say(o, 'Tekan “Simpan pengaturan”.', { mark: btn(o, 'Simpan pengaturan') });
});

await G({ ...A, key: 'kelola-kategori', topic: 'kelola', title: 'Atur kategori bahan', summary: 'Supaya daftar bahan rapi' }, async () => {
  await o.goto(U.inv + '/master/kategori');
  const b = btn(o, 'Kategori');
  await say(o, 'Buka Purchase, menu “Data Master”, pilih “Kategori”. Tekan “+ Kategori” untuk membuat yang baru.', { mark: b });
  const isi = o.getByRole('button', { name: 'Isi bahan' }).first();
  await say(o, 'Tekan “Isi bahan” untuk memilih bahan apa saja yang masuk kategori itu.', { mark: isi });
  await isi.click();
  await say(o, 'Centang bahannya, lalu tekan “Simpan”.', { mark: btn(o, /Simpan/) });
  await o.keyboard.press('Escape');
});

await G({ ...A, key: 'kas-saldo', topic: 'kas', title: 'Atur saldo awal Cashflow', summary: 'Cukup sekali di awal' }, async () => {
  await o.waitForTimeout(1200);
  await o.goto(U.cf + '/pengaturan');
  const f = o.locator('.field', { hasText: 'Saldo awal' }).locator('input');
  await f.fill('1000000');
  await say(o, 'Buka Cashflow, menu “Pengaturan”. Tulis semua uang usaha Anda sekarang: laci + bank + e-wallet.', { mark: f, tip: 'Cashflow hanya punya satu saldo. Tidak perlu memisahkan rekening.' });
  await say(o, 'Tekan “Simpan”.', { mark: btn(o, 'Simpan') });
  await btn(o, 'Simpan').click();
  await o.waitForTimeout(700);
  await o.goto(U.cf + '/');
  await o.locator('.kpi, .stat, h1').first().waitFor();
  await o.waitForTimeout(5000);
  await say(o, 'Saldo muncul di halaman depan. Penjualan kasir masuk sendiri, tidak perlu dicatat lagi.', { top: true });
});

await G({ ...A, key: 'kas-catat', topic: 'kas', title: 'Catat uang masuk atau keluar', summary: 'Listrik, gaji, sewa, dan lain-lain' }, async () => {
  await o.goto(U.cf + '/');
  const b = btn(o, 'Catat');
  await say(o, 'Buka Cashflow. Tekan “Catat”.', { mark: b });
  await b.click();
  await o.waitForTimeout(400);
  const k = o.getByRole('dialog').last();
  await k.getByText('Uang keluar').first().click();
  await field(o, 'Nominal').fill('350000');
  await k.locator('select').first().selectOption({ label: 'Listrik dan air' });
  await say(o, 'Pilih uang masuk atau keluar. Tulis jumlahnya, lalu pilih kategorinya.', { mark: field(o, 'Nominal') });
  await say(o, 'Tekan “Simpan”. Saldo langsung berubah.', { mark: btn(o, 'Simpan'), tip: 'Belanja bahan dibayar lewat menu “Pembelian”, jangan dicatat dua kali.' });
  await btn(o, 'Simpan').click();
  await o.waitForTimeout(600);
});

await G({ ...A, key: 'kelola-panduan', topic: 'kelola', title: 'Tulis panduan sendiri', summary: 'Resep, aturan toko, cara pakai mesin' }, async () => {
  await o.goto(U.kb + '/kelola');
  const b = o.getByRole('link', { name: 'Panduan' }).last();
  const add = o.locator('.page-head a.btn');
  await say(o, 'Buka aplikasi Panduan, menu “Kelola”. Tekan “+ Panduan”.', { mark: add });
  void b;
  await add.click();
  await o.getByLabel('Judul').fill('Cara membersihkan mesin kopi');
  await say(o, 'Tulis judul dan pilih topiknya.', { mark: o.getByLabel('Judul') });
  await o.getByLabel('Apa yang dilakukan').first().fill('Matikan mesin. Tunggu sampai dingin.');
  const step = o.locator('.step-edit').first();
  await say(o, 'Satu langkah, satu kalimat pendek, satu gambar.', { mark: step });
  await say(o, 'Tekan “Tambah langkah” untuk langkah berikutnya. Kalau selesai, tekan “Simpan panduan”.', { mark: btn(o, 'Tambah langkah') });
  await o.evaluate(() => Object.keys(localStorage).filter((k) => /panduan/.test(k)).forEach((k) => localStorage.removeItem(k)));
});

await closeAll();
fs.rmSync(TMP, { recursive: true, force: true });
write(['masuk-login', 'masuk-izin', 'masuk-ikon', 'masuk-password', 'masuk-lupa', 'masuk-foto',
  'absen-masuk', 'absen-gagal', 'absen-laporan-buka', 'absen-tutup', 'absen-gaji',
  'kasir-buka', 'kasir-jual', 'kasir-kas', 'kasir-struk', 'kasir-tutup',
  'stok-datang', 'stok-hitung', 'stok-lapor', 'beli-ro', 'beli-catat',
  'kas-saldo', 'kas-catat',
  'kelola-cabang', 'kelola-karyawan', 'kelola-hapus', 'kelola-jadwal', 'kelola-lokasi', 'kelola-tugas', 'kelola-stok', 'kelola-rusak', 'kelola-supplier', 'kelola-gaji', 'kelola-produk', 'kelola-struk', 'kelola-kategori', 'kelola-panduan'].filter(wanted));
process.exit(problems() ? 1 : 0);
