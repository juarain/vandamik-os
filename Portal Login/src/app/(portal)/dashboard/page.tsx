import { LayoutGrid, Settings2 } from "lucide-react";
import type { Metadata } from "next";
import Link from "next/link";
import { Suspense } from "react";

import { AccessProblem } from "@/components/portal/access-problem";
import { AppCard } from "@/components/portal/app-card";
import { LaunchNotice } from "@/components/portal/launch-notice";
import { EmptyState } from "@/components/ui/empty-state";
import { Skeleton } from "@/components/ui/skeleton";
import { getAccess } from "@/lib/access";
import { firstName, formatLongDate } from "@/lib/format";

export const metadata: Metadata = { title: "Aplikasi Anda" };

export default function DashboardPage() {
  return (
    <Suspense fallback={<DashboardSkeleton />}>
      <Dashboard />
    </Suspense>
  );
}

async function Dashboard() {
  const access = await getAccess();
  if (access.status !== "ok") return <AccessProblem access={access} />;

  const { user, modules, capabilities } = access.me;
  const today = formatLongDate(new Date());
  const notReady = modules.filter((module) => module.status !== "active").length;

  return (
    <>
      <LaunchNotice />
      <div className="mb-8">
        <p className="text-sm font-medium text-ink-subtle">{today}</p>
        <h1 className="mt-1 text-2xl font-bold tracking-tight text-ink sm:text-[28px]">Selamat datang, {firstName(user.full_name)}</h1>
        <p className="mt-1 text-ink-muted">
          {user.role.name}
          {user.job_title ? ` · ${user.job_title}` : ""}
        </p>
      </div>

      <section aria-labelledby="apps-title">
        <div className="mb-4 flex flex-wrap items-end justify-between gap-2">
          <h2 id="apps-title" className="text-lg font-semibold text-ink">
            Aplikasi Anda <span className="font-normal text-ink-subtle">({modules.length})</span>
          </h2>
          {capabilities.manage_modules && notReady > 0 && (
            <Link href="/modul" className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800">
              <Settings2 className="size-4" aria-hidden="true" />
              Atur link {notReady} aplikasi yang belum aktif
            </Link>
          )}
        </div>

        {modules.length === 0 ? (
          <EmptyState icon={<LayoutGrid className="size-6" aria-hidden="true" />} title="Belum ada aplikasi untuk Anda">
            Minta Owner atau Admin memberikan akses ke aplikasi yang Anda butuhkan. Setelah diberikan, aplikasi langsung muncul di sini.
          </EmptyState>
        ) : (
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            {modules.map((module) => (
              <AppCard key={module.key} module={module} />
            ))}
          </div>
        )}
      </section>
    </>
  );
}

function DashboardSkeleton() {
  return (
    <div role="status" aria-live="polite">
      <span className="sr-only">Memuat aplikasi Anda…</span>
      <Skeleton className="h-4 w-40" />
      <Skeleton className="mt-3 h-8 w-72 max-w-full" />
      <Skeleton className="mt-3 h-4 w-24" />
      <Skeleton className="mb-4 mt-10 h-6 w-44" />
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
        {[0, 1, 2].map((i) => (
          <Skeleton key={i} className="h-[232px] rounded-2xl" />
        ))}
      </div>
    </div>
  );
}
