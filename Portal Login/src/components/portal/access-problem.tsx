import { ShieldAlert, WifiOff } from "lucide-react";

import type { Access } from "@/lib/access";

import { SignOutButton } from "./sign-out-button";

const TITLES: Record<string, string> = {
  not_registered: "Akun belum terdaftar",
  account_inactive: "Akun sedang dinonaktifkan",
  email_unverified: "Email belum terverifikasi",
  account_conflict: "Akun perlu diperiksa Admin",
};

/** Shown instead of a page when the API refuses this account or cannot be reached. */
export function AccessProblem({ access }: { access: Exclude<Access, { status: "ok" }> }) {
  const denied = access.status === "denied";
  const Icon = denied ? ShieldAlert : WifiOff;

  return (
    <div className="mx-auto max-w-lg rounded-2xl border border-line bg-surface p-6 text-center shadow-card sm:p-8">
      <span className="mx-auto mb-4 flex size-12 items-center justify-center rounded-2xl bg-brand-50 text-brand-700">
        <Icon className="size-6" aria-hidden="true" />
      </span>
      <h1 className="text-xl font-bold text-ink">{denied ? (TITLES[access.code] ?? "Akses ditolak") : "Layanan belum dapat dihubungi"}</h1>
      <p className="mt-2 text-ink-muted">{access.message}</p>
      {!denied && <p className="mt-2 text-sm text-ink-subtle">Kode: {access.code}. Muat ulang halaman ini dalam beberapa saat.</p>}
      <div className="mx-auto mt-6 max-w-[12rem]">
        <SignOutButton className="justify-center border border-line" />
      </div>
    </div>
  );
}
