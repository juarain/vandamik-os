import { ArrowLeft } from "lucide-react";
import type { Metadata } from "next";
import Link from "next/link";
import { Suspense } from "react";

import { AccessProblem } from "@/components/portal/access-problem";
import { NoPermission } from "@/components/portal/no-permission";
import { ActivityList } from "@/components/users/activity-list";
import { PermissionEditor } from "@/components/users/permission-editor";
import { ProfileForm, RoleForm, StatusActions } from "@/components/users/user-forms";
import { Alert } from "@/components/ui/alert";
import { Avatar } from "@/components/ui/avatar";
import { Badge } from "@/components/ui/badge";
import { Section } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { changeRoleAction, updatePermissionsAction, updateProfileAction } from "@/lib/actions/users";
import { api, ApiError } from "@/lib/api";
import { formatDate, formatDateTime } from "@/lib/format";
import { USER_STATUS } from "@/lib/labels";
import type { UserDetail } from "@/lib/types";

export const metadata: Metadata = { title: "Detail Pengguna" };

export default function UserDetailPage({ params, searchParams }: PageProps<"/pengguna/[id]">) {
  return (
    <>
      <Link href="/pengguna" className="mb-4 inline-flex items-center gap-1.5 text-sm font-semibold text-ink-muted hover:text-ink">
        <ArrowLeft className="size-4" aria-hidden="true" /> Manajemen Pengguna
      </Link>
      <Suspense fallback={<DetailSkeleton />}>
        <UserDetailView params={params} searchParams={searchParams} />
      </Suspense>
    </>
  );
}

async function UserDetailView({ params, searchParams }: Pick<PageProps<"/pengguna/[id]">, "params" | "searchParams">) {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;
  if (!access.me.capabilities.manage_users) return <NoPermission />;

  const { id } = await params;
  const userId = Number(id);
  if (!Number.isInteger(userId) || userId <= 0) return <NoPermission message="Pengguna tidak ditemukan." />;

  let detail: UserDetail;
  try {
    detail = await api<UserDetail>(`/v1/admin/users/${userId}`);
  } catch (error) {
    return <Alert tone="error" title="Pengguna tidak dapat dimuat">{error instanceof ApiError ? error.message : "Coba muat ulang halaman."}</Alert>;
  }

  const fresh = (await searchParams).baru;
  const { user, manageable, is_self: isSelf } = detail;
  const status = USER_STATUS[user.status];

  return (
    <div className="space-y-5">
      {fresh === "invited" && (
        <Alert tone="success" title="Undangan terkirim">
          {user.email} akan menerima email untuk membuat password. Statusnya berubah menjadi Aktif setelah ia masuk pertama kali.
        </Alert>
      )}
      {fresh === "linked" && (
        <Alert tone="success" title="Pengguna ditambahkan">
          {user.email} sudah memiliki akun login, jadi langsung aktif tanpa undangan.
        </Alert>
      )}

      <div className="flex flex-col gap-4 rounded-2xl border border-line bg-surface p-5 shadow-card sm:flex-row sm:items-center sm:p-6">
        <Avatar name={user.full_name} src={user.avatar_url} size="lg" />
        <div className="min-w-0 flex-1">
          <h1 className="truncate text-xl font-bold text-ink sm:text-2xl">{user.full_name}</h1>
          <p className="truncate text-ink-muted">{user.email}</p>
          <div className="mt-2 flex flex-wrap gap-1.5">
            <Badge tone={user.role.key === "owner" ? "brand" : "neutral"}>{user.role.name}</Badge>
            <Badge tone={status.tone} dot>
              {status.label}
            </Badge>
            {user.job_title && <Badge>{user.job_title}</Badge>}
          </div>
        </div>
        <dl className="grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:text-right">
          <dt className="text-ink-subtle">Dibuat</dt>
          <dd className="text-ink">{formatDate(user.created_at)}</dd>
          <dt className="text-ink-subtle">Login terakhir</dt>
          <dd className="text-ink">{user.last_login_at ? formatDateTime(user.last_login_at) : "Belum pernah"}</dd>
        </dl>
      </div>

      {isSelf && (
        <Alert tone="info" title="Ini akun Anda">
          Demi keamanan, role, status, dan hak akses akun sendiri tidak dapat diubah. Ubah nama dan foto di halaman{" "}
          <Link href="/profil" className="font-semibold text-brand-700 underline">
            Profil Saya
          </Link>
          .
        </Alert>
      )}
      {!isSelf && !manageable && (
        <Alert tone="info" title="Hanya dapat dilihat">
          Pengguna ini memiliki role setara atau lebih tinggi dari Anda, sehingga hanya Owner yang dapat mengubahnya.
        </Alert>
      )}

      <Section title="Hak Akses Aplikasi" description="Tentukan aplikasi yang boleh dibuka pengguna ini.">
        <PermissionEditor
          permissions={detail.permissions}
          fullAccess={user.full_access}
          canEdit={manageable}
          action={updatePermissionsAction.bind(null, user.id)}
        />
      </Section>

      {manageable && (
        <div className="grid gap-5 lg:grid-cols-2">
          <Section title="Profil" description="Nama dan jabatan yang tampil di portal.">
            <ProfileForm fullName={user.full_name} jobTitle={user.job_title} action={updateProfileAction.bind(null, user.id)} />
          </Section>
          <Section title="Role" description="Owner: akses penuh · Admin: kelola Staff · Staff: aplikasi yang diberikan.">
            <RoleForm current={user.role.key} roles={detail.assignable_roles} action={changeRoleAction.bind(null, user.id)} />
          </Section>
        </div>
      )}

      {manageable && (
        <Section title="Status Akun">
          <StatusActions userId={user.id} status={user.status} name={user.full_name} />
        </Section>
      )}

      <Section title="Aktivitas Terakhir" description="20 aktivitas penting terakhir yang melibatkan pengguna ini.">
        <ActivityList entries={detail.activity} />
      </Section>
    </div>
  );
}

function DetailSkeleton() {
  return (
    <div className="space-y-5" role="status" aria-live="polite">
      <span className="sr-only">Memuat data pengguna…</span>
      <Skeleton className="h-32 rounded-2xl" />
      <Skeleton className="h-80 rounded-2xl" />
      <div className="grid gap-5 lg:grid-cols-2">
        <Skeleton className="h-48 rounded-2xl" />
        <Skeleton className="h-48 rounded-2xl" />
      </div>
    </div>
  );
}
