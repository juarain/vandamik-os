-- =====================================================================
-- VAN DAMIK KARYAWAN — tabel modul (awalan hr_)
-- Absensi, jadwal, laporan buka/tutup toko, laporan stok karyawan, penggajian.
--
-- Database SAMA dengan Portal Login, POS, dan Inventory & Purchase.
-- Identitas karyawan = akun Portal (app_users.id), TIDAK ada tabel pengguna/password di sini.
-- Stok TIDAK disimpan di sini: laporan stok yang disetujui menjadi penyesuaian
-- (inventory_adjustments + inventory_stock_movements) mengikuti KONTRAK-STOK.md.
--
-- Aman diimpor ulang: hanya CREATE TABLE IF NOT EXISTS dan INSERT IGNORE.
-- Semua waktu disimpan UTC (DATETIME). Tanggal kerja (work_date/business_date)
-- adalah tanggal operasional cabang (berganti pukul 02.00 waktu cabang, lihat tabel outlets).
-- outlet_id menunjuk tabel outlets milik Portal; cabang pertama = 1.
-- =====================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS hr_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_settings (
  setting_key   VARCHAR(64)  NOT NULL,
  setting_value TEXT         NOT NULL,
  updated_by    INT UNSIGNED NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aturan yang berbeda per cabang (mengalahkan hr_settings). Lokasi toko hanya disimpan di sini.
CREATE TABLE IF NOT EXISTS hr_outlet_settings (
  outlet_id     INT UNSIGNED NOT NULL,
  setting_key   VARCHAR(64)  NOT NULL,
  setting_value TEXT         NOT NULL,
  updated_by    INT UNSIGNED NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (outlet_id, setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_sequences (
  seq_key     VARCHAR(16)  NOT NULL,
  period      CHAR(6)      NOT NULL,
  last_value  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_key, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Semua foto (bukti laporan, contoh foto dari Admin, foto profil). File disimpan di
-- storage/uploads/hr (di luar folder publik) dan hanya bisa dibuka lewat API dengan izin.
CREATE TABLE IF NOT EXISTS hr_photos (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id INT UNSIGNED NOT NULL DEFAULT 1,
  owner_type       VARCHAR(24)  NOT NULL,
  owner_id         BIGINT UNSIGNED NOT NULL,
  file_name        VARCHAR(40)  NOT NULL,
  size_bytes       INT UNSIGNED NOT NULL DEFAULT 0,
  is_live          TINYINT(1)   NULL,
  upload_key       VARCHAR(40)  NULL,
  staged_for       VARCHAR(24)  NULL,
  uploaded_by      INT UNSIGNED NOT NULL,
  uploaded_by_name VARCHAR(120) NOT NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at       DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_photos_file (file_name),
  UNIQUE KEY uq_hr_photos_upload (uploaded_by, upload_key),
  KEY idx_hr_photos_owner (owner_type, owner_id, deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Data kepegawaian per akun Portal. Nama & email disalin dari Portal (diperbarui otomatis).
CREATE TABLE IF NOT EXISTS hr_employees (
  id                       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id                  INT UNSIGNED NOT NULL,
  outlet_id                INT UNSIGNED NOT NULL DEFAULT 1,
  full_name                VARCHAR(120) NOT NULL,
  email                    VARCHAR(191) NOT NULL DEFAULT '',
  phone                    VARCHAR(32)  NULL,
  position                 VARCHAR(80)  NULL,
  photo_id                 BIGINT UNSIGNED NULL,
  status                   ENUM('active','inactive') NOT NULL DEFAULT 'active',
  start_date               DATE         NULL,
  uses_cashier             TINYINT(1)   NOT NULL DEFAULT 1,
  attendance_required      TINYINT(1)   NOT NULL DEFAULT 1,
  late_tolerance_minutes   SMALLINT UNSIGNED NULL,
  pay_type                 ENUM('none','monthly','daily','hourly') NOT NULL DEFAULT 'none',
  pay_amount               DECIMAL(15,2) NOT NULL DEFAULT 0,
  pay_period               ENUM('monthly','weekly') NOT NULL DEFAULT 'monthly',
  period_start_day         TINYINT UNSIGNED NOT NULL DEFAULT 1,
  overtime_enabled         TINYINT(1)   NOT NULL DEFAULT 0,
  overtime_rate            DECIMAL(15,2) NOT NULL DEFAULT 0,
  overtime_after_minutes   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  late_deduction_mode      ENUM('none','per_minute','per_late') NOT NULL DEFAULT 'none',
  late_deduction_amount    DECIMAL(15,2) NOT NULL DEFAULT 0,
  absence_deduction_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  notes                    VARCHAR(500) NULL,
  created_by               INT UNSIGNED NULL,
  deleted_at               DATETIME     NULL,
  deleted_by_name          VARCHAR(120) NULL,
  created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_employees_user (user_id),
  KEY idx_hr_employees_outlet (outlet_id, deleted_at),
  KEY idx_hr_employees_status (status, full_name),
  CONSTRAINT chk_hr_employees_pay CHECK (pay_amount >= 0 AND overtime_rate >= 0 AND late_deduction_amount >= 0 AND absence_deduction_amount >= 0),
  CONSTRAINT chk_hr_employees_day CHECK (period_start_day BETWEEN 1 AND 28)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Komponen tetap per karyawan: tunjangan (+) atau potongan (−), per periode atau per hari hadir.
CREATE TABLE IF NOT EXISTS hr_pay_components (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id INT UNSIGNED NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  kind        ENUM('allowance','deduction') NOT NULL,
  basis       ENUM('per_period','per_present_day') NOT NULL DEFAULT 'per_period',
  amount      DECIMAL(15,2) NOT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_hr_pay_components_emp (employee_id, is_active),
  CONSTRAINT fk_hr_pay_components_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id) ON DELETE CASCADE,
  CONSTRAINT chk_hr_pay_components_amount CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jadwal mingguan: satu baris per hari kerja (1 = Senin … 7 = Minggu). Tidak ada baris = libur.
-- end_time <= start_time berarti pulang keesokan harinya (shift malam).
CREATE TABLE IF NOT EXISTS hr_schedules (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id   INT UNSIGNED NOT NULL,
  weekday       TINYINT UNSIGNED NOT NULL,
  start_time    TIME         NOT NULL,
  end_time      TIME         NOT NULL,
  opening_duty  TINYINT(1)   NOT NULL DEFAULT 1,
  closing_duty  TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_schedules_day (employee_id, weekday),
  CONSTRAINT fk_hr_schedules_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id) ON DELETE CASCADE,
  CONSTRAINT chk_hr_schedules_weekday CHECK (weekday BETWEEN 1 AND 7)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengecualian jadwal untuk satu tanggal (libur, tukar jam, tukar tugas).
CREATE TABLE IF NOT EXISTS hr_schedule_overrides (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id   INT UNSIGNED NOT NULL,
  work_date     DATE         NOT NULL,
  is_off        TINYINT(1)   NOT NULL DEFAULT 0,
  start_time    TIME         NULL,
  end_time      TIME         NULL,
  opening_duty  TINYINT(1)   NOT NULL DEFAULT 1,
  closing_duty  TINYINT(1)   NOT NULL DEFAULT 1,
  note          VARCHAR(255) NULL,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_schedule_overrides (employee_id, work_date),
  CONSTRAINT fk_hr_schedule_overrides_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ketidakhadiran yang dicatat Admin (izin, sakit, cuti) — dibayar atau tidak.
CREATE TABLE IF NOT EXISTS hr_absences (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id   INT UNSIGNED NOT NULL,
  work_date     DATE         NOT NULL,
  kind          ENUM('permit','sick','leave','other') NOT NULL,
  paid          TINYINT(1)   NOT NULL DEFAULT 0,
  note          VARCHAR(255) NULL,
  created_by    INT UNSIGNED NULL,
  created_by_name VARCHAR(120) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_absences (employee_id, work_date),
  CONSTRAINT fk_hr_absences_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Absensi: satu baris per karyawan per tanggal kerja. Jam selalu dari server (UTC).
CREATE TABLE IF NOT EXISTS hr_attendance (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id         INT UNSIGNED NOT NULL,
  user_id             INT UNSIGNED NOT NULL,
  outlet_id           INT UNSIGNED NOT NULL DEFAULT 1,
  work_date           DATE         NOT NULL,
  scheduled           TINYINT(1)   NOT NULL DEFAULT 0,
  sched_start         DATETIME     NULL,
  sched_end           DATETIME     NULL,
  opening_duty        TINYINT(1)   NOT NULL DEFAULT 1,
  closing_duty        TINYINT(1)   NOT NULL DEFAULT 1,
  clock_in_at         DATETIME     NOT NULL,
  clock_out_at        DATETIME     NULL,
  status              ENUM('open','closed') NOT NULL DEFAULT 'open',
  status_in           ENUM('on_time','late','unscheduled') NOT NULL,
  late_minutes        INT UNSIGNED NOT NULL DEFAULT 0,
  worked_minutes      INT UNSIGNED NULL,
  overtime_minutes    INT UNSIGNED NOT NULL DEFAULT 0,
  early_leave_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  note_in             VARCHAR(255) NULL,
  note_out            VARCHAR(255) NULL,
  clock_in_source     ENUM('self','admin') NOT NULL DEFAULT 'self',
  clock_out_source    ENUM('self','admin') NULL,
  clock_in_ip         VARCHAR(45)  NULL,
  clock_out_ip        VARCHAR(45)  NULL,
  in_lat              DECIMAL(9,6) NULL,
  in_lng              DECIMAL(9,6) NULL,
  in_accuracy_m       INT UNSIGNED NULL,
  in_distance_m       INT UNSIGNED NULL,
  in_photo_id         BIGINT UNSIGNED NULL,
  in_photo_live       TINYINT(1)   NULL,
  out_lat             DECIMAL(9,6) NULL,
  out_lng             DECIMAL(9,6) NULL,
  out_accuracy_m      INT UNSIGNED NULL,
  out_distance_m      INT UNSIGNED NULL,
  out_photo_id        BIGINT UNSIGNED NULL,
  out_photo_live      TINYINT(1)   NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_attendance_day (employee_id, work_date),
  KEY idx_hr_attendance_outlet (outlet_id, work_date),
  KEY idx_hr_attendance_date (work_date),
  KEY idx_hr_attendance_user (user_id, status),
  CONSTRAINT fk_hr_attendance_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Izin khusus dari Admin/Owner (darurat, sistem bermasalah, pergantian karyawan). Selalu dengan alasan.
CREATE TABLE IF NOT EXISTS hr_overrides (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id     INT UNSIGNED NOT NULL,
  work_date       DATE         NOT NULL,
  override_type   VARCHAR(40)  NOT NULL,
  reason          VARCHAR(500) NOT NULL,
  before_state    TEXT         NULL,
  after_state     TEXT         NULL,
  created_by      INT UNSIGNED NOT NULL,
  created_by_name VARCHAR(120) NOT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_hr_overrides_emp (employee_id, work_date, override_type),
  KEY idx_hr_overrides_created (created_at),
  CONSTRAINT fk_hr_overrides_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Daftar tugas laporan buka/tutup toko yang diatur Admin.
-- outlet_id NULL = semua cabang; positions = jabatan (JSON), NULL = semua karyawan; freq_days = hari 1–7,
-- tanggal 1–31, atau tanggal lengkap; freq_every + freq_start = "Setiap X hari" mulai tanggal itu;
-- freq_since = jadwal berlaku sejak (hari sebelumnya tidak dihitung terlambat).
CREATE TABLE IF NOT EXISTS hr_checklist_items (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind             ENUM('opening','closing','both') NOT NULL,
  outlet_id        INT UNSIGNED NULL,
  positions        VARCHAR(500) NULL,
  freq             ENUM('daily','weekly','monthly','dates','interval') NOT NULL DEFAULT 'daily',
  freq_days        VARCHAR(1000) NULL,
  freq_every       SMALLINT UNSIGNED NULL,
  freq_start       DATE         NULL,
  freq_since       DATE         NULL,
  category         VARCHAR(60)  NULL,
  title            VARCHAR(120) NOT NULL,
  description      VARCHAR(500) NULL,
  instructions     VARCHAR(1000) NULL,
  is_required      TINYINT(1)   NOT NULL DEFAULT 1,
  photo_required   TINYINT(1)   NOT NULL DEFAULT 1,
  photo_min        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  example_photo_id BIGINT UNSIGNED NULL,
  sort_order       SMALLINT     NOT NULL DEFAULT 0,
  is_active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_hr_checklist_kind (kind, is_active, sort_order),
  CONSTRAINT chk_hr_checklist_photo CHECK (photo_min <= 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Urutan tugas di laporan buka / tutup, per cabang. Tugas tanpa baris di sini tampil di bawah.
CREATE TABLE IF NOT EXISTS hr_checklist_order (
  outlet_id         INT UNSIGNED NOT NULL,
  kind              ENUM('opening','closing') NOT NULL,
  checklist_item_id INT UNSIGNED NOT NULL,
  position          SMALLINT UNSIGNED NOT NULL,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (outlet_id, kind, checklist_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Laporan buka / tutup toko: satu per cabang per jenis per tanggal usaha (laporan toko, bukan per orang).
CREATE TABLE IF NOT EXISTS hr_store_reports (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id          INT UNSIGNED NOT NULL DEFAULT 1,
  kind               ENUM('opening','closing') NOT NULL,
  business_date      DATE         NOT NULL,
  status             ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
  created_by         INT UNSIGNED NOT NULL,
  created_by_name    VARCHAR(120) NOT NULL,
  submitted_by       INT UNSIGNED NULL,
  submitted_by_name  VARCHAR(120) NULL,
  submitted_at       DATETIME     NULL,
  attendance_id      BIGINT UNSIGNED NULL,
  note               VARCHAR(1000) NULL,
  incomplete_override_id BIGINT UNSIGNED NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_store_reports_outlet_day (outlet_id, kind, business_date),
  KEY idx_hr_store_reports_date (business_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Isi laporan: salinan tugas saat laporan dibuat (perubahan daftar tugas tidak mengubah laporan lama).
CREATE TABLE IF NOT EXISTS hr_store_report_items (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  report_id         BIGINT UNSIGNED NOT NULL,
  checklist_item_id INT UNSIGNED NULL,
  positions         VARCHAR(500) NULL,
  due_date          DATE         NULL,
  category          VARCHAR(60)  NULL,
  title             VARCHAR(120) NOT NULL,
  description       VARCHAR(500) NULL,
  instructions      VARCHAR(1000) NULL,
  is_required       TINYINT(1)   NOT NULL DEFAULT 1,
  photo_required    TINYINT(1)   NOT NULL DEFAULT 0,
  photo_min         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  example_photo_id  BIGINT UNSIGNED NULL,
  sort_order        SMALLINT     NOT NULL DEFAULT 0,
  checked           TINYINT(1)   NOT NULL DEFAULT 0,
  note              VARCHAR(500) NULL,
  checked_by        INT UNSIGNED NULL,
  checked_by_name   VARCHAR(120) NULL,
  checked_at        DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_store_report_items (report_id, checklist_item_id),
  KEY idx_hr_store_report_items_task (checklist_item_id, checked),
  KEY idx_hr_store_report_items_report (report_id, sort_order),
  CONSTRAINT fk_hr_store_report_items_report FOREIGN KEY (report_id) REFERENCES hr_store_reports (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penggajian: periode → slip per karyawan → baris rincian → pembayaran.
CREATE TABLE IF NOT EXISTS hr_payroll_runs (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id          INT UNSIGNED NOT NULL DEFAULT 1,
  run_no             VARCHAR(24)  NOT NULL,
  period_start       DATE         NOT NULL,
  period_end         DATE         NOT NULL,
  status             ENUM('draft','final') NOT NULL DEFAULT 'draft',
  note               VARCHAR(500) NULL,
  created_by         INT UNSIGNED NOT NULL,
  created_by_name    VARCHAR(120) NOT NULL,
  finalized_by       INT UNSIGNED NULL,
  finalized_by_name  VARCHAR(120) NULL,
  finalized_at       DATETIME     NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_payroll_runs_no (run_no),
  KEY idx_hr_payroll_runs_period (period_start, period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_payslips (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  run_id           INT UNSIGNED NOT NULL,
  employee_id      INT UNSIGNED NOT NULL,
  employee_name    VARCHAR(120) NOT NULL,
  pay_type         VARCHAR(16)  NOT NULL,
  pay_amount       DECIMAL(15,2) NOT NULL DEFAULT 0,
  scheduled_days   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  days_present     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  open_days        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  absent_days      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  excused_days     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  worked_minutes   INT UNSIGNED NOT NULL DEFAULT 0,
  late_minutes     INT UNSIGNED NOT NULL DEFAULT 0,
  late_count       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  overtime_minutes INT UNSIGNED NOT NULL DEFAULT 0,
  gross            DECIMAL(15,2) NOT NULL DEFAULT 0,
  deductions       DECIMAL(15,2) NOT NULL DEFAULT 0,
  net              DECIMAL(15,2) NOT NULL DEFAULT 0,
  paid_amount      DECIMAL(15,2) NOT NULL DEFAULT 0,
  pay_status       ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  computed_at      DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_payslips (run_id, employee_id),
  KEY idx_hr_payslips_emp (employee_id),
  CONSTRAINT fk_hr_payslips_run FOREIGN KEY (run_id) REFERENCES hr_payroll_runs (id) ON DELETE CASCADE,
  CONSTRAINT fk_hr_payslips_emp FOREIGN KEY (employee_id) REFERENCES hr_employees (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_payslip_lines (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  payslip_id  INT UNSIGNED NOT NULL,
  kind        ENUM('earning','deduction') NOT NULL,
  code        VARCHAR(32)  NOT NULL,
  label       VARCHAR(120) NOT NULL,
  quantity    DECIMAL(12,2) NULL,
  rate        DECIMAL(15,2) NULL,
  amount      DECIMAL(15,2) NOT NULL,
  is_manual   TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_hr_payslip_lines_slip (payslip_id, sort_order),
  CONSTRAINT fk_hr_payslip_lines_slip FOREIGN KEY (payslip_id) REFERENCES hr_payslips (id) ON DELETE CASCADE,
  CONSTRAINT chk_hr_payslip_lines_amount CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pembayaran gaji. Tidak pernah dihapus: salah catat dibatalkan (reversed_at + alasan).
CREATE TABLE IF NOT EXISTS hr_payments (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  payslip_id       INT UNSIGNED NOT NULL,
  employee_id      INT UNSIGNED NOT NULL,
  amount           DECIMAL(15,2) NOT NULL,
  paid_on          DATE         NOT NULL,
  method           VARCHAR(60)  NOT NULL,
  note             VARCHAR(255) NULL,
  proof_photo_id   BIGINT UNSIGNED NULL,
  idempotency_key  VARCHAR(64)  NOT NULL,
  created_by       INT UNSIGNED NOT NULL,
  created_by_name  VARCHAR(120) NOT NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reversed_at      DATETIME     NULL,
  reversed_by_name VARCHAR(120) NULL,
  reverse_reason   VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hr_payments_idem (idempotency_key),
  KEY idx_hr_payments_slip (payslip_id),
  KEY idx_hr_payments_emp (employee_id, paid_on),
  CONSTRAINT fk_hr_payments_slip FOREIGN KEY (payslip_id) REFERENCES hr_payslips (id),
  CONSTRAINT chk_hr_payments_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hr_audit_logs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id     INT UNSIGNED NULL,
  action        VARCHAR(64)  NOT NULL,
  actor_id      INT UNSIGNED NULL,
  actor_name    VARCHAR(120) NULL,
  target_type   VARCHAR(32)  NULL,
  target_id     VARCHAR(64)  NULL,
  target_label  VARCHAR(191) NULL,
  context       TEXT         NULL,
  ip_address    VARCHAR(45)  NULL,
  user_agent    VARCHAR(255) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_hr_audit_outlet (outlet_id, id),
  KEY idx_hr_audit_created (created_at),
  KEY idx_hr_audit_actor (actor_id, created_at),
  KEY idx_hr_audit_target (target_type, target_id, created_at),
  KEY idx_hr_audit_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aturan bawaan. Semua bisa diubah Owner/Admin di Pengaturan. Toleransi terlambat 0 menit
-- sampai Admin mengisinya sendiri (tidak ada aturan yang dikarang sistem).
INSERT IGNORE INTO hr_settings (setting_key, setting_value) VALUES
  ('late_tolerance_minutes', '0'),
  ('photo_max_mb', '8'),
  ('clock_in_schedule_only', 'true'),
  ('clock_in_early_minutes', '60'),
  ('attendance_photo_required', 'true');

INSERT IGNORE INTO hr_migrations (version, description) VALUES
  ('hr_2026_12_11_001', 'Skema awal Van Damik Karyawan'),
  ('hr_2026_12_20_001', 'Absen dengan lokasi & foto wajah, bukti pembayaran gaji; laporan stok pindah ke Stock Input'),
  ('hr_2026_12_21_001', 'Beberapa cabang, jadwal laporan area, urutan buka/tutup toko, hapus karyawan dengan riwayat utuh'),
  ('hr_2026_12_22_001', 'Tugas untuk buka, tutup, atau keduanya; urutan tugas per cabang; foto diunggah di latar belakang'),
  ('hr_2026_12_22_002', 'Jadwal tugas "Setiap X hari" dengan tanggal mulai');
