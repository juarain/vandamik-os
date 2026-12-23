import type { Metadata } from "next";
import { Suspense } from "react";

import { AccessProblem } from "@/components/portal/access-problem";
import { SignOutButton } from "@/components/portal/sign-out-button";
import { NameForm, PasswordForm, PhotoForm } from "@/components/profile/profile-forms";
import { Badge } from "@/components/ui/badge";
import { PageHeader, Section } from "@/components/ui/card";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { formatDate } from "@/lib/format";
import { USER_STATUS } from "@/lib/labels";

export const metadata: Metadata = { title: "Profil Saya" };

export default function ProfilePage() {
  return (
    <>
      <PageHeader title="Profil Saya" description="Data akun dan keamanan login Anda." />
      <Suspense fallback={<ProfileSkeleton />}>
        <Profile />
      </Suspense>
    </>
  );
}

async function Profile() {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;
  const { user } = access.me;
  const status = USER_STATUS[user.status];

  return (
    <div className="space-y-5">
      <Section title="Foto & nama">
        <div className="space-y-6">
          <PhotoForm name={user.full_name} avatarUrl={user.avatar_url} />
          <NameForm fullName={user.full_name} />
        </div>
      </Section>

      <Section title="Informasi akun" description="Role dan hak akses diatur oleh Owner atau Admin.">
        <dl className="grid gap-x-8 gap-y-4 sm:grid-cols-2">
          <div>
            <dt className="text-sm text-ink-subtle">Email</dt>
            <dd className="break-all font-medium text-ink">{user.email}</dd>
          </div>
          <div>
            <dt className="text-sm text-ink-subtle">Role</dt>
            <dd className="mt-0.5">
              <Badge tone={user.role.key === "owner" ? "brand" : "neutral"}>{user.role.name}</Badge>
            </dd>
          </div>
          <div>
            <dt className="text-sm text-ink-subtle">Status akun</dt>
            <dd className="mt-0.5">
              <Badge tone={status.tone} dot>
                {status.label}
              </Badge>
            </dd>
          </div>
          <div>
            <dt className="text-sm text-ink-subtle">Jabatan</dt>
            <dd className="font-medium text-ink">{user.job_title ?? "—"}</dd>
          </div>
          <div>
            <dt className="text-sm text-ink-subtle">Terdaftar sejak</dt>
            <dd className="font-medium text-ink">{formatDate(user.created_at)}</dd>
          </div>
        </dl>
      </Section>

      <Section title="Password" description="Password dikelola dengan aman oleh Clerk — portal tidak pernah menyimpannya.">
        <PasswordForm />
      </Section>

      <Section title="Keluar">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <p className="text-sm text-ink-muted">Keluar dari Van Damik OS di perangkat ini.</p>
          <div className="sm:w-40">
            <SignOutButton className="justify-center border border-line" />
          </div>
        </div>
      </Section>
    </div>
  );
}

function ProfileSkeleton() {
  return (
    <div className="space-y-5" role="status" aria-live="polite">
      <span className="sr-only">Memuat profil…</span>
      <Skeleton className="h-56 rounded-2xl" />
      <Skeleton className="h-48 rounded-2xl" />
      <Skeleton className="h-72 rounded-2xl" />
    </div>
  );
}
