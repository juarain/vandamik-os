"use client";

import { ShieldCheck } from "lucide-react";
import { useState } from "react";

import { ModuleIcon } from "@/components/portal/module-icon";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { useFormAction } from "@/components/ui/use-action-toast";
import { MODULE_STATUS } from "@/lib/labels";
import type { ActionState, PermissionRow } from "@/lib/types";

interface Props {
  permissions: PermissionRow[];
  fullAccess: boolean;
  canEdit: boolean;
  action: (state: ActionState, formData: FormData) => Promise<ActionState>;
}

/** "Atur Hak Akses": one switch per app. Saved together; takes effect on the next request. */
export function PermissionEditor({ permissions, fullAccess, canEdit, action }: Props) {
  const [, onSubmit, pending] = useFormAction(action);
  const [granted, setGranted] = useState<Record<string, boolean>>(() => Object.fromEntries(permissions.map((p) => [p.key, p.granted])));

  const changed = permissions.some((p) => granted[p.key] !== p.granted);

  if (fullAccess) {
    return (
      <Alert tone="info" title="Akses penuh">
        Owner selalu bisa membuka semua aplikasi. Akses Owner tidak dapat dikurangi lewat pengaturan per aplikasi.
      </Alert>
    );
  }

  return (
    <form onSubmit={onSubmit}>
      {Object.entries(granted)
        .filter(([, on]) => on)
        .map(([key]) => (
          <input key={key} type="hidden" name="modules" value={key} />
        ))}

      <div className="overflow-hidden rounded-xl border border-line">
        <table className="w-full text-left">
          <thead className="bg-canvas text-xs font-semibold uppercase tracking-wide text-ink-subtle">
            <tr>
              <th scope="col" className="px-4 py-3">
                Aplikasi
              </th>
              <th scope="col" className="w-36 px-4 py-3 text-right sm:w-44">
                Hak akses
              </th>
            </tr>
          </thead>
          <tbody className="divide-y divide-line">
            {permissions.map((permission) => {
              const on = granted[permission.key];
              const status = MODULE_STATUS[permission.status];
              return (
                <tr key={permission.key}>
                  <td className="px-4 py-3">
                    <div className="flex items-center gap-3">
                      <ModuleIcon icon={permission.icon} className="size-5 shrink-0 text-ink-subtle" />
                      <div className="min-w-0">
                        <p className="font-medium text-ink">{permission.name}</p>
                        {permission.status !== "active" && (
                          <Badge tone={status.tone} className="mt-1">
                            {status.label}
                          </Badge>
                        )}
                      </div>
                    </div>
                  </td>
                  <td className="px-4 py-3">
                    <div className="flex items-center justify-end gap-3">
                      <span className={on ? "text-sm font-semibold text-success" : "text-sm text-ink-subtle"}>{on ? "Bisa akses" : "Tidak"}</span>
                      <Switch
                        checked={on}
                        disabled={!canEdit || !permission.editable || pending}
                        onChange={(value) => setGranted((current) => ({ ...current, [permission.key]: value }))}
                        label={`Akses ${permission.name}`}
                      />
                    </div>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>

      {canEdit ? (
        <div className="mt-4 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
          <p className="flex items-center gap-2 text-sm text-ink-subtle">
            <ShieldCheck className="size-4" aria-hidden="true" />
            Perubahan berlaku pada permintaan berikutnya pengguna.
          </p>
          <div className="flex gap-2">
            {changed && (
              <Button variant="ghost" onClick={() => setGranted(Object.fromEntries(permissions.map((p) => [p.key, p.granted])))} disabled={pending}>
                Batal
              </Button>
            )}
            <Button type="submit" loading={pending} disabled={!changed}>
              Simpan Hak Akses
            </Button>
          </div>
        </div>
      ) : (
        <p className="mt-3 text-sm text-ink-subtle">Anda hanya dapat melihat hak akses pengguna ini.</p>
      )}
    </form>
  );
}
