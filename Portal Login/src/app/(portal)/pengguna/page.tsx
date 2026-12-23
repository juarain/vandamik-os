import { ChevronLeft, ChevronRight, UserPlus, Users } from "lucide-react";
import type { Metadata } from "next";
import Link from "next/link";
import { Suspense } from "react";

import { AccessProblem } from "@/components/portal/access-problem";
import { NoPermission } from "@/components/portal/no-permission";
import { UserFilters } from "@/components/users/user-filters";
import { Alert } from "@/components/ui/alert";
import { Avatar } from "@/components/ui/avatar";
import { Badge } from "@/components/ui/badge";
import { buttonClasses } from "@/components/ui/button";
import { PageHeader } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/empty-state";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { api, ApiError } from "@/lib/api";
import { cn } from "@/lib/cn";
import { formatDate, formatRelative } from "@/lib/format";
import { USER_STATUS } from "@/lib/labels";
import type { Paginated, UserListItem } from "@/lib/types";

export const metadata: Metadata = { title: "Manajemen Pengguna" };

export default function UsersPage({ searchParams }: PageProps<"/pengguna">) {
  return (
    <Suspense fallback={<UsersSkeleton />}>
      <UserDirectory searchParams={searchParams} />
    </Suspense>
  );
}

function one(value: string | string[] | undefined): string {
  return (Array.isArray(value) ? value[0] : value)?.trim() ?? "";
}

async function UserDirectory({ searchParams }: { searchParams: PageProps<"/pengguna">["searchParams"] }) {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;
  if (!access.me.capabilities.manage_users) return <NoPermission />;

  const params = await searchParams;
  const q = one(params.q).slice(0, 100);
  const role = one(params.role);
  const status = one(params.status);
  const page = Math.max(1, Number.parseInt(one(params.page) || "1", 10) || 1);

  const query = new URLSearchParams({ page: String(page), per_page: "20" });
  if (q) query.set("q", q);
  if (role) query.set("role", role);
  if (status) query.set("status", status);

  let result: Paginated<UserListItem>;
  try {
    result = await api<Paginated<UserListItem>>(`/v1/admin/users?${query}`);
  } catch (error) {
    return <Alert tone="error" title="Daftar pengguna belum bisa dimuat">{error instanceof ApiError ? error.message : "Coba muat ulang halaman."}</Alert>;
  }

  const now = new Date();
  const pageHref = (target: number) => {
    const next = new URLSearchParams(query);
    next.set("page", String(target));
    next.delete("per_page");
    return `/pengguna?${next}`;
  };
  const filtered = Boolean(q || role || status);

  return (
    <>
      <PageHeader
        title="Manajemen Pengguna"
        description={`${result.total} pengguna terdaftar${filtered ? " sesuai filter" : ""}.`}
        actions={
          <Link href="/pengguna/undang" className={buttonClasses()}>
            <UserPlus className="size-5" aria-hidden="true" />
            Undang Pengguna
          </Link>
        }
      />
      {one(params.dibatalkan) && <Alert tone="success" className="mb-4" title="Undangan dibatalkan" />}

      <UserFilters q={q} role={role} status={status} />

      {result.items.length === 0 ? (
        <EmptyState icon={<Users className="size-6" aria-hidden="true" />} title={filtered ? "Tidak ada pengguna yang cocok" : "Belum ada pengguna lain"}>
          {filtered ? "Coba kata kunci atau filter lain." : "Undang karyawan Anda agar mereka bisa membuka aplikasi yang dibutuhkan."}
        </EmptyState>
      ) : (
        <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-card">
          <ul className="divide-y divide-line">
            {result.items.map((user) => {
              const statusInfo = USER_STATUS[user.status];
              return (
                <li key={user.id}>
                  <Link href={`/pengguna/${user.id}`} className="flex items-center gap-3 px-4 py-3.5 transition-colors hover:bg-canvas sm:gap-4 sm:px-5">
                    <Avatar name={user.full_name} src={user.avatar_url} />
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-semibold text-ink">{user.full_name}</p>
                      <p className="truncate text-sm text-ink-muted">
                        {user.email}
                        {user.job_title ? ` · ${user.job_title}` : ""}
                      </p>
                      <div className="mt-1.5 flex flex-wrap items-center gap-1.5 md:hidden">
                        <Badge tone={user.role.key === "owner" ? "brand" : "neutral"}>{user.role.name}</Badge>
                        <Badge tone={statusInfo.tone} dot>
                          {statusInfo.label}
                        </Badge>
                      </div>
                    </div>
                    <div className="hidden w-28 md:block">
                      <Badge tone={user.role.key === "owner" ? "brand" : "neutral"}>{user.role.name}</Badge>
                    </div>
                    <div className="hidden w-40 md:block">
                      <Badge tone={statusInfo.tone} dot>
                        {statusInfo.label}
                      </Badge>
                    </div>
                    <div className="hidden w-32 text-sm text-ink-muted lg:block">{user.full_access ? "Semua aplikasi" : `${user.module_count} aplikasi`}</div>
                    <div className="hidden w-36 text-sm text-ink-muted xl:block" title={`Dibuat ${formatDate(user.created_at)}`}>
                      {user.status === "invited" ? `Diundang ${formatDate(user.created_at)}` : `Aktif ${formatRelative(user.last_seen_at, now)}`}
                    </div>
                    <ChevronRight className="size-5 shrink-0 text-ink-subtle" aria-hidden="true" />
                  </Link>
                </li>
              );
            })}
          </ul>
        </div>
      )}

      {result.total_pages > 1 && (
        <nav className="mt-4 flex items-center justify-between gap-3" aria-label="Halaman">
          <PageLink href={pageHref(page - 1)} disabled={page <= 1}>
            <ChevronLeft className="size-4" aria-hidden="true" /> Sebelumnya
          </PageLink>
          <span className="text-sm text-ink-muted">
            Halaman {result.page} dari {result.total_pages}
          </span>
          <PageLink href={pageHref(page + 1)} disabled={page >= result.total_pages}>
            Berikutnya <ChevronRight className="size-4" aria-hidden="true" />
          </PageLink>
        </nav>
      )}
    </>
  );
}

function PageLink({ href, disabled, children }: { href: string; disabled: boolean; children: React.ReactNode }) {
  if (disabled) {
    return <span className={cn(buttonClasses({ variant: "secondary", size: "sm" }), "pointer-events-none opacity-50")}>{children}</span>;
  }
  return (
    <Link href={href} className={buttonClasses({ variant: "secondary", size: "sm" })}>
      {children}
    </Link>
  );
}

function UsersSkeleton() {
  return (
    <div role="status" aria-live="polite">
      <span className="sr-only">Memuat daftar pengguna…</span>
      <Skeleton className="h-8 w-64" />
      <Skeleton className="mt-2 h-4 w-40" />
      <Skeleton className="mt-6 h-11 w-full" />
      <div className="mt-4 space-y-px overflow-hidden rounded-2xl border border-line bg-surface">
        {[0, 1, 2, 3, 4].map((i) => (
          <div key={i} className="flex items-center gap-4 px-5 py-4">
            <Skeleton className="size-10 rounded-full" />
            <div className="flex-1 space-y-2">
              <Skeleton className="h-4 w-48" />
              <Skeleton className="h-3 w-64 max-w-full" />
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}
