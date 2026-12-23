"use client";

import { useAuth, useClerk, useSignIn, useSignUp } from "@clerk/nextjs";
import { PartyPopper } from "lucide-react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";

import { Alert } from "@/components/ui/alert";
import { Button, buttonClasses } from "@/components/ui/button";
import { TextField } from "@/components/ui/field";
import { PasswordField } from "@/components/ui/password-input";
import { clerkErrorMessage } from "@/lib/clerk-errors";

import { usePasswordMinLength } from "./use-password-policy";
import { TASK_MESSAGE, useFinishNavigation } from "./use-finish-sign-in";

/**
 * Landing page of the invitation email (Clerk adds __clerk_ticket to the URL).
 * The invited person only chooses a password — name, role and app access were
 * already set by the admin who invited them.
 */
export function ActivateAccountForm() {
  const params = useSearchParams();
  const ticket = params.get("__clerk_ticket");
  const clerkStatus = params.get("__clerk_status");

  const { isLoaded, isSignedIn } = useAuth();
  const { signOut } = useClerk();
  const { signUp, fetchStatus } = useSignUp();
  const { signIn } = useSignIn();
  const minLength = usePasswordMinLength();
  const [stage, setStage] = useState<"password" | "name">("password");
  const [ticketError, setTicketError] = useState<string | null>(null);
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [firstName, setFirstName] = useState("");
  const [lastName, setLastName] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const ticketSignInStarted = useRef(false);

  const busy = submitting || fetchStatus === "fetching";
  const onTask = useCallback((task: string) => setError(TASK_MESSAGE[task] ?? "Akun Anda membutuhkan langkah tambahan. Hubungi Owner atau Admin."), []);
  const navigate = useFinishNavigation(onTask);

  const mode = !isLoaded
    ? "loading"
    : isSignedIn
      ? "signed-in"
      : !ticket || ticketError
        ? "invalid"
        : clerkStatus === "complete"
          ? "already-active"
          : clerkStatus === "sign_in"
            ? "loading"
            : stage;

  // The person already has a Clerk login: the ticket signs them straight in.
  useEffect(() => {
    if (!isLoaded || isSignedIn || !ticket || clerkStatus !== "sign_in" || ticketSignInStarted.current) return;
    ticketSignInStarted.current = true;
    void (async () => {
      const result = await signIn.ticket({ ticket });
      if (result.error) {
        setTicketError(clerkErrorMessage(result.error));
        return;
      }
      if (signIn.status === "complete") await signIn.finalize({ navigate });
    })();
  }, [isLoaded, isSignedIn, ticket, clerkStatus, signIn, navigate]);

  async function finishSignUp(): Promise<void> {
    if (signUp.status === "complete") {
      const finalized = await signUp.finalize({ navigate });
      if (finalized.error) setError(clerkErrorMessage(finalized.error));
      return;
    }
    if (signUp.status === "missing_requirements") {
      const missing = signUp.missingFields;
      if (missing.includes("first_name") || missing.includes("last_name")) {
        setStage("name");
        return;
      }
      setError(`Clerk masih meminta data: ${missing.join(", ")}. Minta Owner menonaktifkan isian tersebut di Clerk Dashboard.`);
      return;
    }
    setError("Aktivasi belum selesai. Silakan coba lagi atau minta Admin mengirim ulang undangan.");
  }

  async function submitPassword(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    if (password.length < minLength) return setError(`Password minimal ${minLength} karakter.`);
    if (password !== confirm) return setError("Konfirmasi password belum sama.");
    if (!ticket) return;

    setSubmitting(true);
    try {
      const created = await signUp.create({ strategy: "ticket", ticket, password });
      if (created.error) {
        setError(clerkErrorMessage(created.error, "Aktivasi gagal. Link mungkin sudah kedaluwarsa — minta Admin mengirim ulang undangan."));
        return;
      }
      await finishSignUp();
    } catch (unexpected) {
      setError(clerkErrorMessage(unexpected));
    } finally {
      setSubmitting(false);
    }
  }

  async function submitName(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      const updated = await signUp.update({ firstName: firstName.trim(), lastName: lastName.trim() });
      if (updated.error) {
        setError(clerkErrorMessage(updated.error));
        return;
      }
      await finishSignUp();
    } finally {
      setSubmitting(false);
    }
  }

  if (mode === "loading") {
    return <ActivationLoading />;
  }

  if (mode === "signed-in") {
    return (
      <div className="space-y-4">
        <Alert tone="warning" title="Anda sedang masuk dengan akun lain">
          Keluar terlebih dahulu, lalu buka kembali link undangan dari email.
        </Alert>
        <Button className="w-full" variant="secondary" onClick={() => signOut({ redirectUrl: window.location.href })}>
          Keluar lalu lanjutkan aktivasi
        </Button>
      </div>
    );
  }

  if (mode === "invalid" || mode === "already-active") {
    return (
      <div className="space-y-4">
        {mode === "invalid" ? (
          <Alert tone="error" title="Link aktivasi tidak valid">
            {ticketError ?? "Buka link dari email undangan Van Damik OS. Jika link sudah kedaluwarsa, minta Owner atau Admin mengirim ulang undangan."}
          </Alert>
        ) : (
          <Alert tone="success" title="Akun Anda sudah aktif">
            Silakan masuk dengan email dan password Anda.
          </Alert>
        )}
        <Link href="/masuk" className={buttonClasses({ className: "w-full" })}>
          Ke halaman masuk
        </Link>
      </div>
    );
  }

  if (mode === "name") {
    return (
      <form onSubmit={submitName} noValidate className="space-y-5">
        {error && <Alert tone="error">{error}</Alert>}
        <TextField id="first-name" label="Nama depan" value={firstName} onChange={(e) => setFirstName(e.target.value)} autoComplete="given-name" required />
        <TextField id="last-name" label="Nama belakang" value={lastName} onChange={(e) => setLastName(e.target.value)} autoComplete="family-name" optional />
        <Button type="submit" size="lg" className="w-full" loading={busy}>
          Selesaikan aktivasi
        </Button>
      </form>
    );
  }

  return (
    <form onSubmit={submitPassword} noValidate className="space-y-5">
      <div className="flex items-start gap-3">
        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
          <PartyPopper className="size-5" aria-hidden="true" />
        </span>
        <p className="text-sm text-ink-muted">Anda diundang ke Van Damik OS. Buat password untuk akun Anda — nama dan hak akses sudah diatur oleh Admin.</p>
      </div>
      {error && <Alert tone="error">{error}</Alert>}
      <PasswordField id="password" label="Buat password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} autoFocus required />
      <PasswordField id="confirm" label="Ulangi password" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} required />
      <p className="text-sm text-ink-subtle">Minimal {minLength} karakter. Gabungkan huruf, angka, dan simbol agar lebih aman.</p>
      <Button type="submit" size="lg" className="w-full" loading={busy}>
        {busy ? "Mengaktifkan…" : "Aktifkan akun"}
      </Button>
    </form>
  );
}

export function ActivationLoading() {
  return <p className="py-6 text-center text-sm text-ink-muted">Memeriksa link aktivasi…</p>;
}
