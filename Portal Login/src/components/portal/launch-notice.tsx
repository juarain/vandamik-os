"use client";

import { useRouter, useSearchParams } from "next/navigation";
import { useEffect } from "react";
import { toast } from "sonner";

const MESSAGES: Record<string, string> = {
  "akses-ditolak": "Anda tidak memiliki akses ke aplikasi tersebut. Hubungi Owner atau Admin bila memerlukannya.",
  "belum-tersedia": "Aplikasi tersebut belum tersedia.",
  "tidak-ditemukan": "Aplikasi tidak ditemukan.",
  "akun-nonaktif": "Akun Anda sedang dinonaktifkan.",
  "terlalu-cepat": "Terlalu banyak percobaan membuka aplikasi. Tunggu sebentar.",
  gagal: "Aplikasi belum bisa dibuka. Coba lagi beberapa saat.",
};

/** Shows the result of a refused /buka/<app> redirect once, then cleans the URL. */
export function LaunchNotice() {
  const params = useSearchParams();
  const router = useRouter();
  const message = params.get("pesan");

  useEffect(() => {
    if (!message) return;
    toast.error(MESSAGES[message] ?? MESSAGES.gagal);
    router.replace("/dashboard", { scroll: false });
  }, [message, router]);

  return null;
}
