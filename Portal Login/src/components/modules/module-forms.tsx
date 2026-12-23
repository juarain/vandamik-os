"use client";

import { ChevronDown, Plus } from "lucide-react";
import { useState, useTransition } from "react";
import { toast } from "sonner";

import { MODULE_ICONS, ModuleIcon } from "@/components/portal/module-icon";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmButton } from "@/components/ui/confirm-button";
import { Label, SelectField, TextField } from "@/components/ui/field";
import { Switch } from "@/components/ui/switch";
import { useFormAction } from "@/components/ui/use-action-toast";
import { createModuleAction, deleteModuleAction, setAdminModuleAccessAction } from "@/lib/actions/modules";
import { MODULE_STATUS } from "@/lib/labels";
import type { ActionState, AdminModule, ModuleStatus } from "@/lib/types";

type FormAction = (state: ActionState, formData: FormData) => Promise<ActionState>;

const STATUS_HELP: Record<ModuleStatus, string> = {
  active: "Tombol “Buka Aplikasi” aktif (wajib ada URL).",
  coming_soon: "Kartu tampil dengan label Segera Hadir, tanpa tombol.",
  unavailable: "Kartu tampil dengan label Belum Tersedia, tanpa tombol.",
};

function IconSelect({ id, defaultValue, disabled }: { id: string; defaultValue: string; disabled?: boolean }) {
  return (
    <SelectField id={id} name="icon" label="Ikon" defaultValue={defaultValue} disabled={disabled}>
      {Object.entries(MODULE_ICONS).map(([key, { label }]) => (
        <option key={key} value={key}>
          {label}
        </option>
      ))}
    </SelectField>
  );
}

function StatusSelect({ id, defaultValue, disabled }: { id: string; defaultValue: ModuleStatus; disabled?: boolean }) {
  const [value, setValue] = useState<ModuleStatus>(defaultValue);
  return (
    <SelectField id={id} name="status" label="Status" disabled={disabled} value={value} onChange={(e) => setValue(e.target.value as ModuleStatus)} hint={STATUS_HELP[value]}>
      {(Object.keys(MODULE_STATUS) as ModuleStatus[]).map((status) => (
        <option key={status} value={status}>
          {MODULE_STATUS[status].label}
        </option>
      ))}
    </SelectField>
  );
}

export function ModuleEditor({ module, canEdit, canDelete, action, urlHint }: { module: AdminModule; canEdit: boolean; canDelete: boolean; action: FormAction; urlHint: string }) {
  const [state, onSubmit, pending] = useFormAction(action);
  const [deleting, startDelete] = useTransition();
  const status = MODULE_STATUS[module.status];
  const fields = state.fields ?? {};

  return (
    <details className="group rounded-2xl border border-line bg-surface shadow-card open:shadow-pop">
      <summary className="flex cursor-pointer list-none items-center gap-4 p-4 sm:p-5 [&::-webkit-details-marker]:hidden">
        <span className={module.launchable ? "flex size-11 items-center justify-center rounded-xl bg-brand-50 text-brand" : "flex size-11 items-center justify-center rounded-xl bg-canvas text-ink-subtle ring-1 ring-line"}>
          <ModuleIcon icon={module.icon} className="size-5" />
        </span>
        <span className="min-w-0 flex-1">
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-semibold text-ink">{module.name}</span>
            {module.is_system && <Badge>Bawaan</Badge>}
          </span>
          <span className="block truncate text-sm text-ink-muted">{module.url ?? (canEdit ? "Belum ada URL" : "URL hanya terlihat oleh pengelola modul")}</span>
        </span>
        <span className="hidden text-sm text-ink-subtle sm:block">{module.user_count} pengguna diberi akses</span>
        <Badge tone={status.tone} dot>
          {status.label}
        </Badge>
        <ChevronDown className="size-5 shrink-0 text-ink-subtle transition-transform group-open:rotate-180" aria-hidden="true" />
      </summary>

      <form onSubmit={onSubmit} className="grid gap-4 border-t border-line p-4 sm:grid-cols-2 sm:p-5" noValidate>
        <TextField id={`${module.key}-name`} name="name" label="Nama aplikasi" defaultValue={module.name} disabled={!canEdit} required error={fields.name} />
        <IconSelect id={`${module.key}-icon`} defaultValue={module.icon} disabled={!canEdit} />
        <TextField id={`${module.key}-description`} name="description" label="Deskripsi singkat" defaultValue={module.description} disabled={!canEdit} className="sm:col-span-2" error={fields.description} />
        <TextField
          id={`${module.key}-url`}
          name="url"
          label="URL aplikasi"
          type="url"
          inputMode="url"
          placeholder="https://pos.domainanda.com"
          defaultValue={module.url ?? ""}
          disabled={!canEdit}
          className="sm:col-span-2"
          error={fields.url}
          hint={urlHint}
        />
        <StatusSelect id={`${module.key}-status`} defaultValue={module.status} disabled={!canEdit} />
        <TextField id={`${module.key}-sort`} name="sort_order" label="Urutan tampil" type="number" min={0} max={9999} defaultValue={module.sort_order} disabled={!canEdit} error={fields.sort_order} />
        <TextField
          id={`${module.key}-notice`}
          name="notice"
          label="Catatan di kartu"
          optional
          placeholder="mis. Tersedia mulai Desember"
          defaultValue={module.settings.notice ?? ""}
          maxLength={160}
          disabled={!canEdit}
          className="sm:col-span-2"
          error={fields.notice}
        />
        <label className="flex items-center gap-3 text-sm text-ink sm:col-span-2">
          <input type="checkbox" name="open_in_new_tab" defaultChecked={module.settings.open_in_new_tab} disabled={!canEdit} className="size-5 rounded accent-brand-600" />
          Buka aplikasi di tab baru
        </label>
        {canEdit && (
          <div className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-4 sm:col-span-2">
            {canDelete && !module.is_system ? (
              <ConfirmButton
                title={`Hapus ${module.name}?`}
                description="Kartu aplikasi hilang dari dashboard semua pengguna dan hak aksesnya ikut terhapus."
                confirmLabel="Ya, hapus"
                pending={deleting}
                onConfirm={() =>
                  startDelete(async () => {
                    const result = await deleteModuleAction(module.key);
                    if (result.ok) toast.success(result.message);
                    else toast.error(result.message);
                  })
                }
              >
                Hapus Modul
              </ConfirmButton>
            ) : (
              <span />
            )}
            <Button type="submit" loading={pending}>
              Simpan Pengaturan
            </Button>
          </div>
        )}
      </form>
    </details>
  );
}

export function AddModuleForm({ urlHint }: { urlHint: string }) {
  const [state, onSubmit, pending] = useFormAction(createModuleAction);
  const [open, setOpen] = useState(false);
  const fields = state.fields ?? {};

  if (!open) {
    return (
      <Button variant="secondary" onClick={() => setOpen(true)}>
        <Plus className="size-4" aria-hidden="true" /> Tambah Modul
      </Button>
    );
  }

  return (
    <form onSubmit={onSubmit} className="grid gap-4 rounded-2xl border border-line bg-surface p-5 shadow-card sm:grid-cols-2" noValidate>
      <h2 className="text-base font-semibold text-ink sm:col-span-2">Modul baru</h2>
      <TextField id="new-key" name="key" label="Kode modul" placeholder="mis. delivery" pattern="[a-z][a-z0-9_]{1,31}" required error={fields.key} hint="Huruf kecil, angka, atau garis bawah. Tidak bisa diubah nanti." />
      <TextField id="new-name" name="name" label="Nama aplikasi" placeholder="Van Damik Delivery" required error={fields.name} />
      <TextField id="new-description" name="description" label="Deskripsi singkat" className="sm:col-span-2" error={fields.description} />
      <IconSelect id="new-icon" defaultValue="app" />
      <StatusSelect id="new-status" defaultValue="coming_soon" />
      <TextField id="new-url" name="url" label="URL aplikasi" type="url" optional placeholder="https://…" className="sm:col-span-2" error={fields.url} hint={urlHint} />
      <div className="flex justify-end gap-2 sm:col-span-2">
        <Button variant="ghost" onClick={() => setOpen(false)} disabled={pending}>
          Batal
        </Button>
        <Button type="submit" loading={pending}>
          Tambah Modul
        </Button>
      </div>
    </form>
  );
}

export function AdminModuleToggle({ enabled }: { enabled: boolean }) {
  const [pending, startTransition] = useTransition();

  return (
    <div className="flex items-start justify-between gap-4 rounded-2xl border border-line bg-surface p-5 shadow-card">
      <div>
        <Label htmlFor="admin-modules">Izinkan Admin mengubah pengaturan modul</Label>
        <p className="text-sm text-ink-muted">Jika aktif, Admin dapat mengubah nama, URL, dan status aplikasi. Menambah atau menghapus modul tetap khusus Owner.</p>
      </div>
      <Switch
        id="admin-modules"
        checked={enabled}
        disabled={pending}
        label="Izinkan Admin mengubah pengaturan modul"
        onChange={(value) =>
          startTransition(async () => {
            const result = await setAdminModuleAccessAction(value);
            if (result.ok) toast.success(result.message);
            else toast.error(result.message);
          })
        }
      />
    </div>
  );
}
