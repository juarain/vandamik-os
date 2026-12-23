"use client";

import { Send } from "lucide-react";
import { useState } from "react";

import { ModuleIcon } from "@/components/portal/module-icon";
import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { FieldError, TextField } from "@/components/ui/field";
import { useFormAction } from "@/components/ui/use-action-toast";
import { inviteUserAction } from "@/lib/actions/users";
import { cn } from "@/lib/cn";
import { ROLE_HINT } from "@/lib/labels";

export interface InviteRole {
  key: string;
  name: string;
  description: string | null;
  full_access: boolean;
}

export interface InviteModule {
  key: string;
  name: string;
  icon: string;
  grantable: boolean;
}

export function InviteForm({ roles, modules }: { roles: InviteRole[]; modules: InviteModule[] }) {
  const [state, onSubmit, pending] = useFormAction(inviteUserAction);
  const [roleKey, setRoleKey] = useState(roles.find((role) => role.key === "staff")?.key ?? roles[roles.length - 1]?.key ?? "");

  const selectedRole = roles.find((role) => role.key === roleKey);
  const fields = state.fields ?? {};

  return (
    <form onSubmit={onSubmit} className="space-y-8" noValidate>
      {!state.ok && state.message && <Alert tone="error">{state.message}</Alert>}

      <fieldset className="grid gap-5 sm:grid-cols-2">
        <legend className="mb-4 text-base font-semibold text-ink">Data pengguna</legend>
        <TextField id="email" name="email" label="Email" type="email" inputMode="email" autoComplete="off" placeholder="nama@usaha.com" required error={fields.email} hint="Undangan dikirim ke email ini." />
        <TextField id="full_name" name="full_name" label="Nama lengkap" autoComplete="off" required error={fields.full_name} />
        <TextField id="job_title" name="job_title" label="Jabatan" optional placeholder="mis. Kasir, Supervisor" error={fields.job_title} className="sm:col-span-2" />
      </fieldset>

      <fieldset>
        <legend className="mb-1 text-base font-semibold text-ink">Role</legend>
        <p className="mb-4 text-sm text-ink-muted">Anda hanya dapat memberikan role yang berada di bawah kewenangan Anda.</p>
        <div className="grid gap-3 sm:grid-cols-3">
          {roles.map((role) => (
            <label
              key={role.key}
              className={cn(
                "flex cursor-pointer flex-col rounded-xl border p-4 transition-colors",
                roleKey === role.key ? "border-brand bg-brand-50 ring-2 ring-brand/15" : "border-line-strong hover:bg-canvas",
              )}
            >
              <span className="flex items-center gap-2 font-semibold text-ink">
                <input type="radio" name="role" value={role.key} checked={roleKey === role.key} onChange={() => setRoleKey(role.key)} className="size-4 accent-brand-600" />
                {role.name}
              </span>
              <span className="mt-1 text-sm text-ink-muted">{ROLE_HINT[role.key] ?? role.description}</span>
            </label>
          ))}
        </div>
        <FieldError id="role-error" message={fields.role} />
      </fieldset>

      <fieldset>
        <legend className="mb-1 text-base font-semibold text-ink">Akses aplikasi</legend>
        {selectedRole?.full_access ? (
          <Alert tone="info" className="mt-3">Owner otomatis mendapat akses penuh ke semua aplikasi.</Alert>
        ) : (
          <>
            <p className="mb-4 text-sm text-ink-muted">Centang aplikasi yang boleh dibuka. Bisa diubah kapan saja.</p>
            <div className="grid gap-2 sm:grid-cols-2">
              {modules.map((module) => (
                <label
                  key={module.key}
                  className={cn(
                    "flex items-center gap-3 rounded-xl border border-line-strong px-4 py-3",
                    module.grantable ? "cursor-pointer hover:bg-canvas" : "cursor-not-allowed opacity-60",
                  )}
                  title={module.grantable ? undefined : "Anda hanya dapat memberikan aplikasi yang juga Anda miliki."}
                >
                  <input type="checkbox" name="modules" value={module.key} disabled={!module.grantable} className="size-5 rounded accent-brand-600" />
                  <ModuleIcon icon={module.icon} className="size-5 text-ink-subtle" />
                  <span className="font-medium text-ink">{module.name}</span>
                </label>
              ))}
            </div>
            <FieldError id="modules-error" message={fields.modules} />
          </>
        )}
      </fieldset>

      <div className="flex flex-col-reverse gap-3 border-t border-line pt-6 sm:flex-row sm:items-center sm:justify-between">
        <p className="text-sm text-ink-subtle">Pengguna menerima email dari Clerk, lalu membuat password sendiri.</p>
        <Button type="submit" size="lg" loading={pending}>
          {!pending && <Send className="size-4" aria-hidden="true" />}
          {pending ? "Mengirim undangan…" : "Kirim Undangan"}
        </Button>
      </div>
    </form>
  );
}
