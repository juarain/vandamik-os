"use client";

import { useTransition } from "react";
import { toast } from "sonner";

import { Button } from "@/components/ui/button";
import { ConfirmButton } from "@/components/ui/confirm-button";
import { SelectField, TextField } from "@/components/ui/field";
import { useFormAction } from "@/components/ui/use-action-toast";
import { cancelInvitationAction, changeStatusAction } from "@/lib/actions/users";
import type { ActionState, AssignableRole, UserStatus } from "@/lib/types";

type FormAction = (state: ActionState, formData: FormData) => Promise<ActionState>;

export function ProfileForm({ fullName, jobTitle, action }: { fullName: string; jobTitle: string | null; action: FormAction }) {
  const [state, onSubmit, pending] = useFormAction(action);

  return (
    <form onSubmit={onSubmit} className="grid gap-4 sm:grid-cols-2" noValidate>
      <TextField id="full_name" name="full_name" label="Nama lengkap" defaultValue={fullName} required error={state.fields?.full_name} />
      <TextField id="job_title" name="job_title" label="Jabatan" optional defaultValue={jobTitle ?? ""} error={state.fields?.job_title} />
      <div className="sm:col-span-2">
        <Button type="submit" variant="secondary" loading={pending}>
          Simpan Profil
        </Button>
      </div>
    </form>
  );
}

export function RoleForm({ current, roles, action }: { current: string; roles: AssignableRole[]; action: FormAction }) {
  const [state, onSubmit, pending] = useFormAction(action);

  return (
    <form onSubmit={onSubmit} className="flex flex-col gap-3 sm:flex-row sm:items-end">
      <SelectField id="role" name="role" label="Role" defaultValue={current} className="sm:w-64" error={state.fields?.role}>
        {roles.map((role) => (
          <option key={role.key} value={role.key}>
            {role.name}
          </option>
        ))}
      </SelectField>
      <Button type="submit" variant="secondary" loading={pending}>
        Ubah Role
      </Button>
    </form>
  );
}

export function StatusActions({ userId, status, name }: { userId: number; status: UserStatus; name: string }) {
  const [pending, startTransition] = useTransition();

  const run = (change: "deactivate" | "reactivate" | "resend-invitation") =>
    startTransition(async () => {
      const result = await changeStatusAction(userId, change);
      if (result.ok) toast.success(result.message);
      else toast.error(result.message);
    });

  const cancel = () =>
    startTransition(async () => {
      const result = await cancelInvitationAction(userId);
      if (result && !result.ok) toast.error(result.message);
    });

  if (status === "active") {
    return (
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p className="text-sm text-ink-muted">Pengguna aktif dapat masuk dan membuka aplikasi yang diizinkan.</p>
        <ConfirmButton
          title={`Nonaktifkan ${name}?`}
          description="Pengguna langsung keluar dari semua perangkat dan tidak bisa masuk lagi sampai diaktifkan kembali. Riwayatnya tetap tersimpan."
          confirmLabel="Ya, nonaktifkan"
          onConfirm={() => run("deactivate")}
          pending={pending}
        >
          Nonaktifkan Pengguna
        </ConfirmButton>
      </div>
    );
  }

  if (status === "inactive") {
    return (
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p className="text-sm text-ink-muted">Pengguna ini tidak dapat masuk ke Van Damik OS.</p>
        <Button onClick={() => run("reactivate")} loading={pending}>
          Aktifkan Kembali
        </Button>
      </div>
    );
  }

  return (
    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <p className="text-sm text-ink-muted">Undangan belum diterima. Link undangan berlaku terbatas; kirim ulang bila perlu.</p>
      <div className="flex flex-wrap gap-2">
        <Button variant="secondary" onClick={() => run("resend-invitation")} loading={pending}>
          Kirim Ulang Undangan
        </Button>
        <ConfirmButton
          title="Batalkan undangan?"
          description={`Link undangan untuk ${name} tidak akan berlaku lagi dan data undangan dihapus.`}
          confirmLabel="Ya, batalkan"
          onConfirm={cancel}
          pending={pending}
        >
          Batalkan
        </ConfirmButton>
      </div>
    </div>
  );
}
