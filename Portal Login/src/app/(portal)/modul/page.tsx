import type { Metadata } from "next";
import { Suspense } from "react";

import { AddModuleForm, AdminModuleToggle, ModuleEditor } from "@/components/modules/module-forms";
import { AccessProblem } from "@/components/portal/access-problem";
import { NoPermission } from "@/components/portal/no-permission";
import { Alert } from "@/components/ui/alert";
import { PageHeader } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { updateModuleAction } from "@/lib/actions/modules";
import { api, ApiError } from "@/lib/api";
import type { ModuleAdminData } from "@/lib/types";

export const metadata: Metadata = { title: "Pengaturan Modul" };

export default function ModulesPage() {
  return (
    <>
      <PageHeader title="Pengaturan Modul" description="Atur link, status, dan tampilan setiap aplikasi di dashboard." />
      <Suspense fallback={<ModulesSkeleton />}>
        <ModuleSettings />
      </Suspense>
    </>
  );
}

async function ModuleSettings() {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;
  const { capabilities } = access.me;
  if (!capabilities.manage_users && !capabilities.manage_modules) return <NoPermission />;

  let data: ModuleAdminData;
  try {
    data = await api<ModuleAdminData>("/v1/admin/modules");
  } catch (error) {
    return <Alert tone="error" title="Pengaturan modul belum bisa dimuat">{error instanceof ApiError ? error.message : "Coba muat ulang halaman."}</Alert>;
  }

  const urlHint = data.url_allowed_hosts.length
    ? `Wajib https:// dan memakai domain: ${data.url_allowed_hosts.join(", ")}.`
    : "Wajib diawali https:// — contoh: https://pos.domainanda.com";

  return (
    <div className="space-y-4">
      {!data.can_edit && (
        <Alert tone="info" title="Mode lihat saja">
          Owner belum mengizinkan Admin mengubah pengaturan modul.
        </Alert>
      )}
      {capabilities.manage_roles && <AdminModuleToggle enabled={data.admin_can_manage_modules} />}

      <div className="space-y-3">
        {data.items.map((module) => (
          <ModuleEditor
            key={module.key}
            module={module}
            canEdit={data.can_edit}
            canDelete={data.can_create}
            action={updateModuleAction.bind(null, module.key)}
            urlHint={urlHint}
          />
        ))}
      </div>

      {data.can_create && (
        <div className="pt-2">
          {/* Remounts (closed and empty) once a new module has been added. */}
          <AddModuleForm key={data.items.length} urlHint={urlHint} />
        </div>
      )}

      <Alert tone="info" title="Pemeriksaan akses tetap berlaku di aplikasi tujuan">
        Portal hanya mengarahkan pengguna yang berhak. Setiap aplikasi (POS, Cashflow, dan lainnya) juga wajib memeriksa akses ke API
        <code className="mx-1 rounded bg-canvas px-1 ring-1 ring-line">/v1/access/check</code>
        sebelum menampilkan datanya. Panduan ada di docs/INTEGRASI-MODUL.md.
      </Alert>
    </div>
  );
}

function ModulesSkeleton() {
  return (
    <div className="space-y-3" role="status" aria-live="polite">
      <span className="sr-only">Memuat pengaturan modul…</span>
      {[0, 1, 2, 3, 4].map((i) => (
        <Skeleton key={i} className="h-[84px] rounded-2xl" />
      ))}
    </div>
  );
}
