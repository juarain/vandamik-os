# Struktur Database

> **Dokumen lama — tidak berlaku lagi sejak 5 November 2026.** Login kini dikelola Portal sendiri (tanpa Clerk), dan frontend berjalan di cPanel (`portal-web/`). Lihat `MIGRASI-CPANEL.md` dan `LOGIN-DAN-SESI.md`.

Database cukup satu (MySQL atau MariaDB di cPanel). Semua tabel dibuat sekaligus dengan file [`cpanel-api/database/install.sql`](../cpanel-api/database/install.sql). File itu **aman dijalankan ulang**: tabel yang sudah ada tidak ditimpa dan data awal tidak dobel.

> Tidak ada tabel password. Login, password, dan sesi sepenuhnya diurus oleh Clerk.
> Semua waktu disimpan dalam UTC; portal menampilkannya dalam zona waktu usaha (bawaan WITA).

## Ringkasan tabel

| Tabel | Isi (bahasa sederhana) |
|---|---|
| `roles` | Daftar jabatan sistem: Owner, Admin, Staff, beserta kemampuannya. |
| `app_users` | Data karyawan di portal: nama, email, jabatan, role, status, dan **ID Clerk** sebagai penghubung ke akun login. |
| `modules` | Daftar aplikasi di dashboard: POS, Cashflow, Purchase, Stock Input, Absence (dan aplikasi baru nanti). |
| `user_module_permissions` | Siapa boleh membuka aplikasi apa. Ada baris = boleh; tidak ada = tidak boleh. |
| `module_settings` | Pengaturan tambahan per aplikasi (buka di tab baru, catatan di kartu). |
| `audit_logs` | Catatan aktivitas penting (login, undangan, perubahan izin, dll). |
| `schema_migrations` | Catatan versi struktur database, untuk pembaruan di masa depan. |

## Detail per tabel

### `roles`
| Kolom | Arti |
|---|---|
| `role_key` | Kode role: `owner`, `admin`, `staff` (unik) |
| `name`, `description` | Nama & penjelasan yang tampil |
| `hierarchy_level` | Tingkat kewenangan: Owner 100, Admin 50, Staff 10. Pengguna hanya bisa mengelola tingkat di bawahnya. |
| `full_access` | 1 = otomatis boleh membuka semua aplikasi (Owner) |
| `can_manage_users` | Boleh mengelola pengguna |
| `can_manage_modules` | Boleh mengubah pengaturan modul (untuk Admin diatur Owner) |
| `can_manage_roles` | Boleh mengatur role (Owner) |
| `is_system` | Role bawaan |

### `app_users`
| Kolom | Arti |
|---|---|
| `id` | Nomor urut pengguna |
| `clerk_user_id` | ID akun di Clerk (unik). Kosong selama undangan belum diterima. |
| `email` | Email (unik) |
| `full_name`, `job_title` | Nama & jabatan (mis. Kasir) |
| `role_id` | Role pengguna → tabel `roles` |
| `status` | `invited` (menunggu aktivasi) · `active` · `inactive` (dinonaktifkan) |
| `avatar_url` | Alamat foto profil dari Clerk |
| `clerk_invitation_id` | ID undangan Clerk yang masih berlaku |
| `invited_by` | Siapa yang mengundang → `app_users` |
| `activated_at`, `deactivated_at`, `last_login_at`, `last_seen_at` | Riwayat waktu penting |
| `created_at`, `updated_at` | Kapan dibuat & terakhir diubah |

### `modules`
| Kolom | Arti |
|---|---|
| `module_key` | Kode aplikasi, mis. `pos`, `stock_input` (unik) |
| `name`, `description`, `icon` | Tampilan kartu |
| `url` | Alamat aplikasi. Kosong = belum tersedia. |
| `status` | `active` (tombol Buka Aplikasi aktif, wajib ada URL) · `coming_soon` (Segera Hadir) · `unavailable` (Belum Tersedia) |
| `sort_order` | Urutan tampil |
| `is_system` | 1 = modul bawaan (tidak bisa dihapus) |

### `user_module_permissions`
| Kolom | Arti |
|---|---|
| `user_id` + `module_id` | Pasangan pengguna–aplikasi (kunci utama gabungan, tidak bisa dobel) |
| `granted_by` | Siapa yang memberi akses |
| `created_at` | Kapan diberikan |

### `module_settings`
| Kolom | Arti |
|---|---|
| `module_id` + `setting_key` | Pengaturan per modul (unik): `open_in_new_tab`, `notice` |
| `setting_value` | Nilai (format JSON) |
| `updated_by` | Siapa yang terakhir mengubah |

### `audit_logs`
| Kolom | Arti |
|---|---|
| `action` | Jenis kejadian, mis. `auth.login`, `user.invited`, `permission.revoked`, `user.deactivated`, `module.updated` |
| `actor_user_id`, `actor_label` | Siapa pelakunya (nama disalin saat kejadian agar log tetap terbaca) |
| `target_type`, `target_id`, `target_label` | Apa/siapa yang diubah |
| `context` | Detail aman, mis. role lama → baru (password/token otomatis dibuang) |
| `ip_address`, `user_agent` | Perangkat pelaku |
| `event_id` | Penanda unik agar kejadian yang sama tidak tercatat dua kali |
| `created_at` | Waktu kejadian |

## Relasi

```
roles ──< app_users >── user_module_permissions ──< modules ──< module_settings
              │
              └──< audit_logs (actor_user_id)
```

- Menghapus pengguna (hanya undangan yang belum diterima) otomatis menghapus hak aksesnya.
- Menghapus modul tambahan otomatis menghapus hak akses & pengaturannya.
- Log aktivitas tidak ikut terhapus; nama pelaku tetap tersimpan di `actor_label`.

## Indeks (agar cepat)

Pencarian per status, role, nama, email, ID Clerk, serta log per waktu/pelaku/target sudah diberi indeks.

## Data awal

- 3 role: Owner, Admin, Staff.
- 5 modul: Van Damik POS, Cashflow, Purchase, Stock Input, Absence — semuanya berstatus **Segera Hadir** sampai URL-nya diisi di menu Pengaturan Modul.
- Belum ada pengguna. Owner pertama dibuat otomatis saat login pertama memakai email di `BOOTSTRAP_OWNER_EMAIL` (lihat panduan setup).

## Kompatibilitas

Diuji otomatis pada **MariaDB 10.11** (versi yang umum di cPanel). Sintaks yang dipakai juga kompatibel dengan MySQL 5.7/8.x (menghindari kata khusus seperti `rank` dan `key`), tetapi MySQL 8 belum diuji langsung.
