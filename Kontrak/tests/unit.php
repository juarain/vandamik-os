<?php

// Fast checks without database or server:  php tests/unit.php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use VanDamik\Kontrak\Domain\Normalizer as N;
use VanDamik\Kontrak\Domain\Regions;
use VanDamik\Kontrak\Domain\Text as T;

$pass = 0;
$fail = 0;
$same = static function (string $name, mixed $got, mixed $want) use (&$pass, &$fail): void {
    if ($got === $want) {
        $pass++;

        return;
    }
    $fail++;
    echo "GAGAL $name\n   dapat : " . json_encode($got, JSON_UNESCAPED_UNICODE) . "\n   harap : " . json_encode($want, JSON_UNESCAPED_UNICODE) . "\n";
};
$adr = static fn (string $s): string => N::address($s, '51', '51.03', 'Mengwi')['value'];

$same('BAli', N::place('BAli'), 'Bali');
$same('jakarta selatan', N::place('jakarta   selatan'), 'Jakarta Selatan');
$same('mengwi', N::place(' mengwi '), 'Mengwi');
$same('alamat rapi', $adr('jln raya   buduk no 12 , br. tengah'), 'Jl. Raya Buduk No. 12, Br. Tengah');
$same('wilayah yang sudah dipilih tidak diulang', $adr('jl raya buduk no.12,desa buduk, mengwi, kab. BAdung, BAli'), 'Jl. Raya Buduk No. 12, Desa Buduk');
$same('rt rw dan blok', $adr('gg. melati ii rt 03/rw05 blok a/12'), 'Gg. Melati II RT 03/RW 05 Blok A/12');
$same('singkatan tetap', $adr('BTN dalung permai blok ff no. 7b'), 'BTN Dalung Permai Blok Ff No. 7B');
$same('salah ketik jadi saran', N::address('Desa Mengwii', '51', '51.03', null)['suggestions'], [['from' => 'Mengwii', 'to' => 'Mengwi']]);
$same('tulisan benar tanpa saran', N::address('Jl. Raya Kuta No. 1, Legian', '51', '51.03', 'Kuta')['suggestions'], []);
$same('nama tidak diubah', N::name('I  Gusti Ngurah')['value'], 'I Gusti Ngurah');
$same('nama rapi tanpa saran', N::name('I Gusti Ngurah')['suggestion'], null);
$same('nama kecil hanya saran', N::name('i made budi'), ['value' => 'i made budi', 'suggestion' => 'I Made Budi']);
$same('nama kapital hanya saran', N::name('NI LUH AYU')['suggestion'], 'Ni Luh Ayu');
$same('nama campur aneh', N::name('budI santoso')['suggestion'], 'Budi Santoso');
$same('McDonald dibiarkan', N::name('Ronald McDonald')['value'], 'Ronald McDonald');
$same('wa 08', N::whatsapp('0812-3456-7890'), '+6281234567890');
$same('wa +62', N::whatsapp('+62 812 3456 789'), '+628123456789');
$same('wa +62 0', N::whatsapp('+62 0812 3456 789'), '+628123456789');
$same('telepon rumah ditolak', N::whatsapp('0361123456'), null);
$same('wa terlalu pendek', N::whatsapp('08123'), null);
$same('38 provinsi', count(array_filter(array_map([Regions::class, 'province'], array_map('strval', range(11, 99))))), 38);
$same('kecamatan resmi', Regions::district('51.03', 'mengwi'), 'Mengwi');
$same('kab milik provinsi', [Regions::belongs('51.03', '51'), Regions::belongs('51.03', '52'), Regions::belongs('51.99', '51')], [true, false, false]);
$same('terbilang', [T::words(2750000), T::words(1100011), T::words(100000), T::words(1000)], ['dua juta tujuh ratus lima puluh ribu', 'satu juta seratus ribu sebelas', 'seratus ribu', 'seribu']);
$same('rupiah', T::rupiah(2750000), 'Rp2.750.000');
$same('akhir kontrak', [T::endDate('2027-01-01', 6), T::endDate('2027-01-31', 1), T::endDate('2026-12-15', 12), T::endDate('2027-02-01', 12)], ['2027-06-30', '2027-02-28', '2027-12-14', '2028-01-31']);
$same('tanggal', T::date('2027-01-01', true), 'Jumat, 1 Januari 2027');
$same('slug', T::slug("I Gusti Ngurah O'Brien"), 'i-gusti-ngurah-obrien');
$same('umur', [T::age('2008-12-23', '2026-12-22'), T::age('2008-12-22', '2026-12-22')], [17, 18]);

// Branch days and hours (22 Dec 2026)
use VanDamik\Kontrak\Domain\Outlets as O;
use VanDamik\Kontrak\Domain\Templates as Tp;
$same('hari berurutan', O::daysText('123456'), 'Senin sampai Sabtu');
$same('setiap hari', O::daysText('7654321'), 'Setiap hari (Senin sampai Minggu)');
$same('hari terpisah', O::daysText('135'), 'Senin, Rabu, dan Jumat');
$same('dua hari', O::daysText('67'), 'Sabtu dan Minggu');
$same('satu hari', O::daysText('3'), 'Rabu');
$same('tanpa hari', O::daysText(''), null);
$same('jam biasa', O::span('08:00', '16:00'), '08.00 sampai 16.00');
$same('jam lewat tengah malam', O::span('16:00', '01:00'), '16.00 sampai 01.00 keesokan harinya');
$same('kota dari kabupaten', O::city('51.03'), 'Badung');
$same('kota dari kota', O::city('51.71'), 'Denpasar');
$same('tanpa kabupaten tidak ditebak', O::city(null), null);
$old = ['title' => 'T', 'intro' => '', 'closing' => '', 'fields' => [], 'sections' => [
    ['heading' => 'Waktu Kerja', 'body' => "1. Hari kerja: {{hari_kerja}}.\n2. Jam kerja: pukul {{jam_masuk}} sampai {{jam_selesai}}.\n3. Istirahat: {{aturan_istirahat}}.\n4. Jam operasional cabang: {{jam_operasional}}.", 'optional' => false],
    ['heading' => 'Hak Karyawan', 'body' => "1. Menerima gaji sesuai perjanjian ini.\n2. Mendapat waktu istirahat sesuai pasal Waktu Kerja.\n3. Mendapat penjelasan tentang tugas dan aturan kerja.", 'optional' => false],
    ['heading' => 'Istirahat', 'body' => 'Istirahat: {{aturan_istirahat}}', 'optional' => false],
    ['heading' => 'Lain', 'body' => 'Tidak berubah.', 'optional' => false],
]];
$new = Tp::withoutBreakRule($old);
$same('istirahat dilepas, nomor dirapikan', $new['sections'][0]['body'], "1. Hari kerja: {{hari_kerja}}.\n2. Jam kerja: pukul {{jam_masuk}} sampai {{jam_selesai}}.\n3. Jam operasional cabang: {{jam_operasional}}.");
$same('rujukan ke istirahat ikut dilepas', $new['sections'][1]['body'], "1. Menerima gaji sesuai perjanjian ini.\n2. Mendapat penjelasan tentang tugas dan aturan kerja.");
$same('pasal yang hanya berisi istirahat hilang', array_column($new['sections'], 'heading'), ['Waktu Kerja', 'Hak Karyawan', 'Lain']);
$same('template tanpa istirahat tidak berubah', Tp::withoutBreakRule($new), $new);

// Company address on a contract = branch address; the region is not printed twice.
$O = VanDamik\Kontrak\Domain\Outlets::class;
$same('alamat lama yang sudah memuat wilayah tidak dobel', $O::fullAddress('Jl. Kopral I Nym Suwena Jl. Menuju Canggu No. 52, Buduk, Kec. Mengwi, Kabupaten Badung, Bali 80351', 'Mengwi', '51.03', '51'),
    'Jl. Kopral I Nym Suwena Jl. Menuju Canggu No. 52, Buduk, Kec. Mengwi, Kabupaten Badung, Bali 80351');
$same('alamat jalan saja diberi wilayah', $O::fullAddress('Jl. Raya Buduk No. 88', 'Mengwi', '51.03', '51'), 'Jl. Raya Buduk No. 88, Kecamatan Mengwi, Kabupaten Badung, Bali');
$same('nama jalan seperti provinsi tetap diberi provinsi', $O::fullAddress('Jl. Bali No. 5, Denpasar Barat', null, '51.71', '51'), 'Jl. Bali No. 5, Denpasar Barat, Kota Denpasar, Bali');
$same('sebagian wilayah sudah ada', $O::fullAddress('Jl. Gatot Subroto 5, Badung', 'Mengwi', '51.03', '51'), 'Jl. Gatot Subroto 5, Badung, Kecamatan Mengwi, Bali');
$same('tanpa alamat', $O::fullAddress(null, 'Mengwi', '51.03', '51'), null);

echo "Lulus: $pass, gagal: $fail\n";
exit($fail > 0 ? 1 : 0);
