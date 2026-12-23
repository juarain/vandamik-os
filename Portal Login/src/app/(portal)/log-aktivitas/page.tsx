import { ChevronLeft, ChevronRight, History } from "lucide-react";
import type { Metadata } from "next";
import Link from "next/link";
import { Suspense } from "react";

import { AccessProblem } from "@/components/portal/access-problem";
import { NoPermission } from "@/components/portal/no-permission";
import { Alert } from "@/components/ui/alert";
import { buttonClasses } from "@/components/ui/button";
import { PageHeader } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/empty-state";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { api, ApiError } from "@/lib/api";
import { cn } from "@/lib/cn";
import { formatDateTime } from "@/lib/format";
import { AUDIT_CATEGORIES, describeAudit } from "@/lib/labels";
import type { AuditEntry, Paginated } from "@/lib/types";

export const metadata: Metadata = { title: "Log Aktivitas" };

export default function AuditLogPage({ searchParams }: PageProps<"/log-aktivitas">) {
  return (
    <>
      <PageHeader title="Log Aktivitas" description="Catatan login, perubahan pengguna, hak akses, role, dan modul." />
      <Suspense fallback={<LogSkeleton />}>
        <AuditLog searchParams={searchParams} />
      </Suspense>
    </>
  );
}

async function AuditLog({ searchParams }: { searchParams: PageProps<"/log-aktivitas">["searchParams"] }) {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;
  if (!access.me.capabilities.view_audit_log) return <NoPermission />;

  const params = await searchParams;
  const category = typeof params.kategori === "string" && params.kategori in AUDIT_CATEGORIES ? params.kategori : "";
  const page = Math.max(1, Number.parseInt(typeof params.page === "string" ? params.page : "1", 10) || 1);

  const query = new URLSearchParams({ page: String(page), per_page: "30" });
  if (category) query.set("category", category);

  let result: Paginated<AuditEntry>;
  try {
    result = await api<Paginated<AuditEntry>>(`/v1/admin/audit-logs?${query}`);
  } catch (error) {
    return <Alert tone="error" title="Log belum bisa dimuat">{error instanceof ApiError ? error.message : "Coba muat ulang halaman."}</Alert>;
  }

  const href = (next: { kategori?: string; page?: number }) => {
    const search = new URLSearchParams();
    const nextCategory = next.kategori ?? category;
    if (nextCategory) search.set("kategori", nextCategory);
    if (next.page && next.page > 1) search.set("page", String(next.page));
    const value = search.toString();
    return `/log-aktivitas${value ? `?${value}` : ""}`;
  };

  return (
    <>
      <nav className="-mx-1 mb-4 flex gap-2 overflow-x-auto px-1 pb-1" aria-label="Kategori log">
        {[["", "Semua"], ...Object.entries(AUDIT_CATEGORIES)].map(([key, label]) => (
          <Link
            key={key || "all"}
            href={key ? href({ kategori: key }) : "/log-aktivitas"}
            aria-current={category === key ? "page" : undefined}
            className={cn(
              "shrink-0 rounded-full px-3.5 py-1.5 text-sm font-semibold ring-1 ring-inset transition-colors",
              category === key ? "bg-brand-600 text-white ring-brand-600" : "bg-surface text-ink-muted ring-line-strong hover:text-ink",
            )}
          >
            {label}
          </Link>
        ))}
      </nav>

      {result.items.length === 0 ? (
        <EmptyState icon={<History className="size-6" aria-hidden="true" />} title="Belum ada aktivitas">
          Aktivitas penting akan tercatat otomatis di sini.
        </EmptyState>
      ) : (
        <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-card">
          <ul className="divide-y divide-line">
            {result.items.map((entry) => (
              <li key={entry.id} className="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-5">
                <p className="min-w-0 flex-1 text-sm text-ink">{describeAudit(entry)}</p>
                <p className="shrink-0 text-xs text-ink-subtle sm:w-56 sm:text-right">
                  {formatDateTime(entry.created_at)}
                  {entry.ip_address ? <span className="block">IP {entry.ip_address}</span> : null}
                </p>
              </li>
            ))}
          </ul>
        </div>
      )}

      {result.total_pages > 1 && (
        <nav className="mt-4 flex items-center justify-between gap-3" aria-label="Halaman">
          {page > 1 ? (
            <Link href={href({ page: page - 1 })} className={buttonClasses({ variant: "secondary", size: "sm" })}>
              <ChevronLeft className="size-4" aria-hidden="true" /> Lebih baru
            </Link>
          ) : (
            <span />
          )}
          <span className="text-sm text-ink-muted">
            Halaman {result.page} dari {result.total_pages}
          </span>
          {page < result.total_pages ? (
            <Link href={href({ page: page + 1 })} className={buttonClasses({ variant: "secondary", size: "sm" })}>
              Lebih lama <ChevronRight className="size-4" aria-hidden="true" />
            </Link>
          ) : (
            <span />
          )}
        </nav>
      )}
    </>
  );
}

function LogSkeleton() {
  return (
    <div role="status" aria-live="polite" className="space-y-3">
      <span className="sr-only">Memuat log aktivitas…</span>
      <Skeleton className="h-9 w-full" />
      <Skeleton className="h-96 rounded-2xl" />
    </div>
  );
}
