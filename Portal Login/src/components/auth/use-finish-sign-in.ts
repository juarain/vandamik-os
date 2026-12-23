"use client";

import type { SetActiveNavigate } from "@clerk/nextjs/types";
import { useRouter } from "next/navigation";
import { useCallback } from "react";

/** Only same-site paths are allowed after login (no open redirects). */
export function safeRedirectPath(): string {
  if (typeof window === "undefined") return "/dashboard";
  const raw = new URLSearchParams(window.location.search).get("redirect_url");
  if (!raw) return "/dashboard";
  try {
    const target = new URL(raw, window.location.origin);
    if (target.origin !== window.location.origin) return "/dashboard";
    if (/^\/(masuk|lupa-password|aktivasi-akun)/.test(target.pathname)) return "/dashboard";
    return target.pathname + target.search;
  } catch {
    return "/dashboard";
  }
}

/**
 * Navigation callback for signIn.finalize() / signUp.finalize(). If Clerk
 * still requires a "session task" (only when enabled in the Clerk Dashboard),
 * onTask is called instead of entering the portal.
 */
export function useFinishNavigation(onTask: (task: string) => void): SetActiveNavigate {
  const router = useRouter();

  return useCallback<SetActiveNavigate>(
    async ({ session, decorateUrl }) => {
      if (session?.currentTask) {
        onTask(session.currentTask.key);
        return;
      }
      const url = decorateUrl(safeRedirectPath());
      if (url.startsWith("http")) {
        window.location.href = url;
      } else {
        router.push(url);
      }
    },
    [router, onTask],
  );
}

export const TASK_MESSAGE: Record<string, string> = {
  "reset-password": "Clerk meminta Anda membuat password baru. Gunakan “Lupa password?” untuk membuatnya.",
  "setup-mfa": "Akun Anda wajib memasang verifikasi dua langkah. Hubungi Owner atau Admin.",
  "choose-organization": "Akun Anda membutuhkan pengaturan organisasi di Clerk. Hubungi Owner atau Admin.",
};
