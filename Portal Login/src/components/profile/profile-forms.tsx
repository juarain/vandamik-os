"use client";

import { useReverification, useUser } from "@clerk/nextjs";
import { Camera } from "lucide-react";
import { useRef, useState, useTransition, type FormEvent } from "react";
import { toast } from "sonner";

import { Avatar } from "@/components/ui/avatar";
import { Button } from "@/components/ui/button";
import { TextField } from "@/components/ui/field";
import { PasswordField } from "@/components/ui/password-input";
import { useFormAction } from "@/components/ui/use-action-toast";
import { syncAvatarAction, updateMyNameAction } from "@/lib/actions/profile";
import { usePasswordMinLength } from "@/components/auth/use-password-policy";
import { clerkErrorCode, clerkErrorMessage } from "@/lib/clerk-errors";

export function NameForm({ fullName }: { fullName: string }) {
  const [state, onSubmit, pending] = useFormAction(updateMyNameAction);

  return (
    <form onSubmit={onSubmit} className="flex flex-col gap-3 sm:flex-row sm:items-end" noValidate>
      <TextField id="my-name" name="full_name" label="Nama lengkap" defaultValue={fullName} required className="flex-1" error={state.fields?.full_name} autoComplete="name" />
      <Button type="submit" variant="secondary" loading={pending}>
        Simpan Nama
      </Button>
    </form>
  );
}

const MAX_PHOTO_BYTES = 5 * 1024 * 1024;

/** Uploads straight to Clerk (the portal never stores the file), then refreshes the cached URL. */
export function PhotoForm({ name, avatarUrl }: { name: string; avatarUrl: string | null }) {
  const { user } = useUser();
  const input = useRef<HTMLInputElement>(null);
  const [pending, startTransition] = useTransition();

  function onFile(file: File | undefined) {
    if (!file || !user) return;
    if (!file.type.startsWith("image/")) return void toast.error("Pilih file gambar (JPG, PNG, atau WebP).");
    if (file.size > MAX_PHOTO_BYTES) return void toast.error("Ukuran foto maksimal 5 MB.");

    startTransition(async () => {
      try {
        await user.setProfileImage({ file });
        const result = await syncAvatarAction();
        if (result.ok) toast.success("Foto profil diperbarui.");
        else toast.error(result.message);
      } catch (error) {
        toast.error(clerkErrorMessage(error, "Foto belum bisa diunggah."));
      } finally {
        if (input.current) input.current.value = "";
      }
    });
  }

  return (
    <div className="flex items-center gap-4">
      <Avatar name={name} src={user?.imageUrl && user.hasImage ? user.imageUrl : avatarUrl} size="xl" />
      <div>
        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" id="photo" onChange={(e) => onFile(e.target.files?.[0])} />
        <Button variant="secondary" loading={pending} onClick={() => input.current?.click()} disabled={!user}>
          {!pending && <Camera className="size-4" aria-hidden="true" />}
          {pending ? "Mengunggah…" : "Ganti Foto"}
        </Button>
        <p className="mt-1.5 text-xs text-ink-subtle">JPG, PNG, atau WebP. Maksimal 5 MB.</p>
      </div>
    </div>
  );
}

/** Password change handled entirely by Clerk; Clerk may ask the user to confirm their identity first. */
export function PasswordForm() {
  const { user } = useUser();
  const minLength = usePasswordMinLength();
  const [current, setCurrent] = useState("");
  const [next, setNext] = useState("");
  const [confirm, setConfirm] = useState("");
  const [pending, setPending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const updatePassword = useReverification((params: { currentPassword: string; newPassword: string }) =>
    user?.updatePassword({ ...params, signOutOfOtherSessions: true }),
  );

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    if (next.length < minLength) return setError(`Password baru minimal ${minLength} karakter.`);
    if (next !== confirm) return setError("Konfirmasi password baru belum sama.");
    setPending(true);
    try {
      await updatePassword({ currentPassword: current, newPassword: next });
      setCurrent("");
      setNext("");
      setConfirm("");
      toast.success("Password diganti. Perangkat lain otomatis keluar.");
    } catch (err) {
      setError(clerkErrorCode(err) === "form_password_incorrect" ? "Password saat ini salah." : clerkErrorMessage(err, "Password belum bisa diganti."));
    } finally {
      setPending(false);
    }
  }

  if (user && !user.passwordEnabled) {
    return <p className="text-sm text-ink-muted">Akun Anda belum memakai password. Gunakan “Lupa password?” di halaman masuk untuk membuatnya.</p>;
  }

  return (
    <form onSubmit={submit} className="grid gap-4 sm:max-w-md" noValidate>
      {error && (
        <p role="alert" className="rounded-xl border border-danger/25 bg-danger-50 px-4 py-3 text-sm text-ink">
          {error}
        </p>
      )}
      <PasswordField id="current-password" label="Password saat ini" autoComplete="current-password" value={current} onChange={(e) => setCurrent(e.target.value)} required />
      <PasswordField id="new-password" label="Password baru" autoComplete="new-password" value={next} onChange={(e) => setNext(e.target.value)} required />
      <PasswordField id="confirm-new-password" label="Ulangi password baru" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} required />
      <p className="text-sm text-ink-subtle">Minimal {minLength} karakter. Gabungkan huruf, angka, dan simbol agar lebih aman.</p>
      <div>
        <Button type="submit" loading={pending} disabled={!user}>
          Ganti Password
        </Button>
      </div>
    </form>
  );
}
