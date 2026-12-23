// Friendly Indonesian messages for Clerk error codes shown on the sign-in,
// password reset and activation screens.

const MESSAGES: Record<string, string> = {
  form_identifier_not_found:
    "Email ini belum terdaftar. Akun Van Damik OS dibuat oleh Owner atau Admin — hubungi mereka untuk mendapatkan akses.",
  form_password_incorrect: "Password salah. Periksa kembali, atau pilih “Lupa password?”.",
  form_param_format_invalid: "Format email tidak valid. Contoh: nama@usaha.com",
  form_param_nil: "Email dan password wajib diisi.",
  form_param_missing: "Email dan password wajib diisi.",
  user_locked: "Akun dikunci sementara karena terlalu banyak percobaan gagal. Tunggu beberapa menit lalu coba lagi.",
  user_banned: "Akun Anda sedang dinonaktifkan. Hubungi Owner atau Admin.",
  too_many_requests: "Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.",
  rate_limit_exceeded: "Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.",
  form_code_incorrect: "Kode verifikasi salah. Periksa kembali kode di email Anda.",
  verification_expired: "Kode sudah kedaluwarsa. Tekan “Kirim ulang kode”.",
  verification_failed: "Terlalu banyak percobaan kode. Tekan “Kirim ulang kode” untuk kode baru.",
  form_password_pwned:
    "Password ini pernah bocor di internet sehingga tidak aman. Gunakan password lain.",
  form_password_length_too_short: "Password terlalu pendek. Gunakan password yang lebih panjang (lihat petunjuk jumlah karakter di bawah kolom).",
  form_password_not_strong_enough: "Password kurang kuat. Gabungkan huruf besar, huruf kecil, angka, dan simbol.",
  form_password_validation_failed: "Password belum memenuhi aturan keamanan. Buat lebih panjang dan gabungkan huruf, angka, dan simbol.",
  form_password_size_in_bytes_exceeded: "Password terlalu panjang.",
  strategy_for_user_invalid: "Akun ini belum memakai password. Gunakan “Lupa password?” untuk membuatnya.",
  session_exists: "Anda sudah masuk.",
  identifier_already_signed_in: "Anda sudah masuk.",
  sign_up_restricted:
    "Pendaftaran umum ditutup. Akun hanya bisa dibuat melalui undangan dari Owner atau Admin.",
  not_allowed_access: "Email ini tidak diizinkan masuk. Hubungi Owner atau Admin.",
  invitation_account_not_exists: "Undangan tidak ditemukan. Minta Admin mengirim ulang undangan.",
  ticket_invalid: "Link aktivasi tidak valid atau sudah dipakai. Minta Admin mengirim ulang undangan.",
  ticket_expired: "Link aktivasi sudah kedaluwarsa. Minta Admin mengirim ulang undangan.",
  form_identifier_exists: "Akun dengan email ini sudah ada. Silakan masuk.",
  session_reverification_required: "Demi keamanan, konfirmasi ulang identitas Anda lalu coba lagi.",
  reverification_cancelled: "Konfirmasi identitas dibatalkan.",
  network_error: "Koneksi internet bermasalah. Periksa koneksi Anda lalu coba lagi.",
};

interface ClerkLikeError {
  code?: string;
  message?: string;
  longMessage?: string;
  errors?: Array<{ code?: string; message?: string; longMessage?: string }>;
}

export function clerkErrorCode(error: unknown): string | undefined {
  const e = error as ClerkLikeError | null | undefined;
  return e?.errors?.[0]?.code ?? e?.code;
}

export function clerkErrorMessage(error: unknown, fallback = "Terjadi kendala. Silakan coba lagi."): string {
  const code = clerkErrorCode(error);
  if (code && MESSAGES[code]) return MESSAGES[code];
  if (code?.includes("network") || (error instanceof TypeError && /fetch/i.test(error.message))) {
    return MESSAGES.network_error;
  }
  return fallback;
}
