"use client";

import { useSignIn } from "@clerk/nextjs";
import { ArrowLeft, MailCheck } from "lucide-react";
import Link from "next/link";
import { useCallback, useState, type FormEvent } from "react";

import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { TextField } from "@/components/ui/field";
import { PasswordField } from "@/components/ui/password-input";
import { clerkErrorMessage } from "@/lib/clerk-errors";

import { TASK_MESSAGE, useFinishNavigation } from "./use-finish-sign-in";

type SecondFactor = "email_code" | "phone_code" | "totp" | "backup_code";

const FACTOR_COPY: Record<SecondFactor, { title: string; hint: string }> = {
  email_code: { title: "Cek email Anda", hint: "Kami mengirim kode 6 digit ke email Anda untuk memastikan ini memang Anda." },
  phone_code: { title: "Cek SMS Anda", hint: "Kami mengirim kode 6 digit ke nomor HP Anda." },
  totp: { title: "Masukkan kode authenticator", hint: "Buka aplikasi authenticator di HP Anda dan masukkan kode 6 digit." },
  backup_code: { title: "Masukkan kode cadangan", hint: "Gunakan salah satu kode cadangan yang Anda simpan." },
};

export function SignInForm() {
  const { signIn, fetchStatus } = useSignIn();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [code, setCode] = useState("");
  const [factor, setFactor] = useState<SecondFactor | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const busy = submitting || fetchStatus === "fetching";
  const onTask = useCallback((task: string) => setError(TASK_MESSAGE[task] ?? "Akun Anda membutuhkan langkah tambahan. Hubungi Owner atau Admin."), []);
  const navigate = useFinishNavigation(onTask);

  async function continueAfterStatus(): Promise<void> {
    switch (signIn.status) {
      case "complete": {
        const { error: finalizeError } = await signIn.finalize({ navigate });
        if (finalizeError) setError(clerkErrorMessage(finalizeError));
        return;
      }
      case "needs_second_factor":
      case "needs_client_trust": {
        // A new device or two-step verification: Clerk asks for a one-time code.
        const strategies = signIn.supportedSecondFactors.map((f) => f.strategy);
        if (strategies.includes("email_code")) {
          const { error: sendError } = await signIn.mfa.sendEmailCode();
          if (sendError) return setError(clerkErrorMessage(sendError));
          setFactor("email_code");
        } else if (strategies.includes("totp")) {
          setFactor("totp");
        } else if (strategies.includes("phone_code")) {
          const { error: sendError } = await signIn.mfa.sendPhoneCode();
          if (sendError) return setError(clerkErrorMessage(sendError));
          setFactor("phone_code");
        } else if (strategies.includes("backup_code")) {
          setFactor("backup_code");
        } else {
          setError("Akun ini membutuhkan metode verifikasi yang belum didukung portal. Hubungi Owner atau Admin.");
        }
        return;
      }
      case "needs_new_password":
        setError("Anda perlu membuat password baru. Pilih “Lupa password?” untuk melanjutkan.");
        return;
      default:
        setError("Proses masuk belum selesai. Silakan coba lagi.");
    }
  }

  async function submitCredentials(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    if (!email.trim() || !password) {
      setError("Email dan password wajib diisi.");
      return;
    }
    setSubmitting(true);
    try {
      const { error: signInError } = await signIn.password({ identifier: email.trim(), password });
      if (signInError) {
        setError(clerkErrorMessage(signInError, "Gagal masuk. Periksa email dan password Anda."));
        return;
      }
      await continueAfterStatus();
    } catch (unexpected) {
      setError(clerkErrorMessage(unexpected));
    } finally {
      setSubmitting(false);
    }
  }

  async function submitCode(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!factor) return;
    setError(null);
    setSubmitting(true);
    try {
      const value = code.trim();
      const { error: verifyError } =
        factor === "email_code"
          ? await signIn.mfa.verifyEmailCode({ code: value })
          : factor === "phone_code"
            ? await signIn.mfa.verifyPhoneCode({ code: value })
            : factor === "totp"
              ? await signIn.mfa.verifyTOTP({ code: value })
              : await signIn.mfa.verifyBackupCode({ code: value });
      if (verifyError) {
        setError(clerkErrorMessage(verifyError, "Kode tidak valid. Silakan coba lagi."));
        return;
      }
      await continueAfterStatus();
    } catch (unexpected) {
      setError(clerkErrorMessage(unexpected));
    } finally {
      setSubmitting(false);
    }
  }

  async function resendCode() {
    setError(null);
    const { error: sendError } = factor === "phone_code" ? await signIn.mfa.sendPhoneCode() : await signIn.mfa.sendEmailCode();
    setError(sendError ? clerkErrorMessage(sendError) : null);
  }

  async function backToCredentials() {
    await signIn.reset();
    setFactor(null);
    setCode("");
    setPassword("");
    setError(null);
  }

  if (factor) {
    const copy = FACTOR_COPY[factor];
    return (
      <form onSubmit={submitCode} noValidate className="space-y-5">
        <div className="flex items-start gap-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
            <MailCheck className="size-5" aria-hidden="true" />
          </span>
          <div>
            <h2 className="font-semibold text-ink">{copy.title}</h2>
            <p className="text-sm text-ink-muted">{copy.hint}</p>
          </div>
        </div>
        {error && <Alert tone="error">{error}</Alert>}
        <TextField
          id="code"
          label="Kode verifikasi"
          inputMode={factor === "backup_code" ? "text" : "numeric"}
          autoComplete="one-time-code"
          autoFocus
          value={code}
          onChange={(e) => setCode(e.target.value)}
          maxLength={factor === "backup_code" ? 32 : 8}
          required
        />
        <Button type="submit" size="lg" className="w-full" loading={busy}>
          {busy ? "Memverifikasi…" : "Verifikasi"}
        </Button>
        <div className="flex items-center justify-between text-sm">
          <button type="button" onClick={backToCredentials} className="inline-flex items-center gap-1 font-medium text-ink-muted hover:text-ink">
            <ArrowLeft className="size-4" aria-hidden="true" /> Kembali
          </button>
          {(factor === "email_code" || factor === "phone_code") && (
            <button type="button" onClick={resendCode} disabled={busy} className="font-semibold text-brand-700 hover:text-brand-800 disabled:opacity-50">
              Kirim ulang kode
            </button>
          )}
        </div>
      </form>
    );
  }

  return (
    <form onSubmit={submitCredentials} noValidate className="space-y-5">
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
      <PasswordField
        id="password"
        label="Password"
        autoComplete="current-password"
        placeholder="Masukkan password"
        value={password}
        onChange={(e) => setPassword(e.target.value)}
        required
        labelAction={
          <Link href="/lupa-password" className="text-sm font-semibold text-brand-700 hover:text-brand-800">
            Lupa password?
          </Link>
        }
      />
      <Button type="submit" size="lg" className="w-full" loading={busy}>
        {busy ? "Sedang masuk…" : "Masuk"}
      </Button>
    </form>
  );
}
