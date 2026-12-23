"use client";

import { useSignIn } from "@clerk/nextjs";
import { ArrowLeft, KeyRound } from "lucide-react";
import Link from "next/link";
import { useCallback, useState, type FormEvent } from "react";

import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { TextField } from "@/components/ui/field";
import { PasswordField } from "@/components/ui/password-input";
import { clerkErrorMessage } from "@/lib/clerk-errors";

import { usePasswordMinLength } from "./use-password-policy";
import { TASK_MESSAGE, useFinishNavigation } from "./use-finish-sign-in";

/**
 * Clerk's official reset flow: Clerk emails a code, the user enters it with a
 * new password, and is signed in. The portal never sees or stores the password.
 */
export function ForgotPasswordForm() {
  const { signIn, fetchStatus } = useSignIn();
  const minLength = usePasswordMinLength();
  const [step, setStep] = useState<"email" | "reset">("email");
  const [email, setEmail] = useState("");
  const [code, setCode] = useState("");
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const busy = submitting || fetchStatus === "fetching";
  const onTask = useCallback((task: string) => setError(TASK_MESSAGE[task] ?? "Akun Anda membutuhkan langkah tambahan. Hubungi Owner atau Admin."), []);
  const navigate = useFinishNavigation(onTask);

  async function sendCode(event?: FormEvent<HTMLFormElement>) {
    event?.preventDefault();
    setError(null);
    setNotice(null);
    if (!email.trim()) {
      setError("Masukkan email akun Anda.");
      return;
    }
    setSubmitting(true);
    try {
      const created = await signIn.create({ identifier: email.trim() });
      if (created.error) {
        setError(clerkErrorMessage(created.error));
        return;
      }
      const sent = await signIn.resetPasswordEmailCode.sendCode();
      if (sent.error) {
        setError(clerkErrorMessage(sent.error));
        return;
      }
      setStep("reset");
      setNotice(`Kode reset dikirim ke ${email.trim()}. Cek juga folder Spam/Promosi.`);
    } catch (unexpected) {
      setError(clerkErrorMessage(unexpected));
    } finally {
      setSubmitting(false);
    }
  }

  async function resetPassword(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    if (password.length < minLength) {
      setError(`Password baru minimal ${minLength} karakter.`);
      return;
    }
    if (password !== confirm) {
      setError("Konfirmasi password belum sama.");
      return;
    }
    setSubmitting(true);
    try {
      const verified = await signIn.resetPasswordEmailCode.verifyCode({ code: code.trim() });
      if (verified.error) {
        setError(clerkErrorMessage(verified.error, "Kode tidak valid."));
        return;
      }
      const submitted = await signIn.resetPasswordEmailCode.submitPassword({ password, signOutOfOtherSessions: true });
      if (submitted.error) {
        setError(clerkErrorMessage(submitted.error, "Password belum bisa disimpan."));
        return;
      }
      if (signIn.status === "complete") {
        const finalized = await signIn.finalize({ navigate });
        if (finalized.error) setError(clerkErrorMessage(finalized.error));
        return;
      }
      // Password changed but Clerk wants an extra verification: finish on the sign-in page.
      setNotice("Password berhasil diganti. Silakan masuk dengan password baru Anda.");
      setStep("email");
    } catch (unexpected) {
      setError(clerkErrorMessage(unexpected));
    } finally {
      setSubmitting(false);
    }
  }

  if (step === "reset") {
    return (
      <form onSubmit={resetPassword} noValidate className="space-y-5">
        {notice && <Alert tone="success">{notice}</Alert>}
        {error && <Alert tone="error">{error}</Alert>}
        <TextField
          id="code"
          label="Kode dari email"
          inputMode="numeric"
          autoComplete="one-time-code"
          value={code}
          onChange={(e) => setCode(e.target.value)}
          maxLength={8}
          autoFocus
          required
        />
        <PasswordField id="new-password" label="Password baru" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} required />
        <PasswordField id="confirm-password" label="Ulangi password baru" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} required />
        <p className="text-sm text-ink-subtle">Minimal {minLength} karakter. Gabungkan huruf, angka, dan simbol agar lebih aman.</p>
        <Button type="submit" size="lg" className="w-full" loading={busy}>
          {busy ? "Menyimpan…" : "Simpan password baru"}
        </Button>
        <div className="flex items-center justify-between text-sm">
          <button
            type="button"
            onClick={() => {
              setStep("email");
              setError(null);
            }}
            className="inline-flex items-center gap-1 font-medium text-ink-muted hover:text-ink"
          >
            <ArrowLeft className="size-4" aria-hidden="true" /> Ganti email
          </button>
          <button type="button" onClick={() => sendCode()} disabled={busy} className="font-semibold text-brand-700 hover:text-brand-800 disabled:opacity-50">
            Kirim ulang kode
          </button>
        </div>
      </form>
    );
  }

  return (
    <form onSubmit={sendCode} noValidate className="space-y-5">
      <div className="flex items-start gap-3">
        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
          <KeyRound className="size-5" aria-hidden="true" />
        </span>
        <p className="text-sm text-ink-muted">Masukkan email akun Anda. Kami akan mengirim kode untuk membuat password baru.</p>
      </div>
      {notice && <Alert tone="success">{notice}</Alert>}
      {error && <Alert tone="error">{error}</Alert>}
      <TextField
        id="email"
        label="Email"
        type="email"
        inputMode="email"
        autoComplete="username"
        placeholder="nama@usaha.com"
        value={email}
        onChange={(e) => setEmail(e.target.value)}
        autoFocus
        required
      />
      <Button type="submit" size="lg" className="w-full" loading={busy}>
        {busy ? "Mengirim kode…" : "Kirim kode reset"}
      </Button>
      <p className="text-center text-sm">
        <Link href="/masuk" className="font-semibold text-brand-700 hover:text-brand-800">
          Kembali ke halaman masuk
        </Link>
      </p>
    </form>
  );
}
