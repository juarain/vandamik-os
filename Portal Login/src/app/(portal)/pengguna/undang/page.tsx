import { ArrowLeft } from "lucide-react";
import type { Metadata } from "next";
import Link from "next/link";
import { Suspense } from "react";

import { AccessProblem } from "@/components/portal/access-problem";
import { NoPermission } from "@/components/portal/no-permission";
import { InviteForm } from "@/components/users/invite-form";
import { Alert } from "@/components/ui/alert";
import { Card } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { api, ApiError } from "@/lib/api";
import type { ModuleAdminData, RoleItem } from "@/lib/types";

export const metadata: Metadata = { title: "Undang Pengguna" };

export default function InvitePage() {
  return (
    <>
      <Link href="/pengguna" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-ink-muted hover:text-ink">
        <ArrowLeft className="size-4" aria-hidden="true" /> Manajemen Pengguna
      </Link>
      <h1 className="text-2xl font-bold tracking-tight text-ink sm:text-[28px]">Undang Pengguna</h1>
      <p className="mb-6 mt-1 text-ink-muted">Isi data singkat, pilih role dan aplikasi. Undangan langsung dikirim ke email.</p>
      <Card className="p-5 sm:p-7">
        <Suspense fallback={<FormSkeleton />}>
          <InviteFormLoader />
        </Suspense>
      </Card>
    </>
  );
}

async function InviteFormLoader() {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;
  if (!access.me.capabilities.manage_users) return <NoPermission />;

  let roles: RoleItem[];
  let modules: ModuleAdminData["items"];
  try {
    const [roleData, moduleData] = await Promise.all([
      api<{ items: RoleItem[] }>("/v1/admin/roles"),
      api<ModuleAdminData>("/v1/admin/modules"),
    ]);
    roles = roleData.items;
    modules = moduleData.items;
  } catch (error) {
    return <Alert tone="error" title="Form belum bisa dimuat">{error instanceof ApiError ? error.message : "Coba muat ulang halaman."}</Alert>;
  }

  return (
    <InviteForm
      roles={roles.filter((role) => role.assignable).map(({ key, name, description, full_access }) => ({ key, name, description, full_access }))}
      modules={modules.map(({ key, name, icon, grantable }) => ({ key, name, icon, grantable }))}
    />
  );
}

function FormSkeleton() {
  return (
    <div className="space-y-5" role="status" aria-live="polite">
      <span className="sr-only">Memuat form…</span>
      <div className="grid gap-5 sm:grid-cols-2">
        <Skeleton className="h-[70px]" />
        <Skeleton className="h-[70px]" />
      </div>
      <Skeleton className="h-24" />
      <Skeleton className="h-40" />
    </div>
  );
}
