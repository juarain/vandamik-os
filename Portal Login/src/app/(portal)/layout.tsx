import Link from "next/link";
import { Suspense, type ReactNode } from "react";

import { Logo } from "@/components/brand/logo";
import { HeaderUser, MobileMenu, NavSkeleton, SidebarNav } from "@/components/portal/shell-parts";
import { Skeleton } from "@/components/ui/skeleton";

// The frame below (logo, sidebar, header) is static and served instantly;
// everything that depends on the signed-in user streams into its own
// <Suspense> boundary.
export default function PortalLayout({ children }: { children: ReactNode }) {
  return (
    <div className="min-h-dvh lg:pl-64">
      <a href="#konten" className="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-50 focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2 focus:shadow-pop">
        Lewati ke konten
      </a>

      <aside className="fixed inset-y-0 left-0 z-30 hidden w-64 flex-col border-r border-line bg-surface lg:flex">
        <Link href="/dashboard" className="flex h-16 items-center gap-3 px-5">
          <Logo size={36} />
          <span className="text-[17px] font-bold tracking-tight text-ink">Van Damik OS</span>
        </Link>
        <nav className="flex-1 overflow-y-auto px-3 py-4" aria-label="Navigasi utama">
          <Suspense fallback={<NavSkeleton />}>
            <SidebarNav />
          </Suspense>
        </nav>
        <p className="px-5 pb-4 text-xs text-ink-subtle">Van Damik OS</p>
      </aside>

      <header className="sticky top-0 z-20 flex h-16 items-center gap-2 border-b border-line bg-surface/95 px-3 backdrop-blur sm:px-6 lg:px-8">
        <Suspense fallback={<Skeleton className="size-10 rounded-xl lg:hidden" />}>
          <MobileMenu />
        </Suspense>
        <Link href="/dashboard" className="flex items-center gap-2.5 lg:hidden">
          <Logo size={32} />
          <span className="font-bold tracking-tight text-ink">Van Damik OS</span>
        </Link>
        <div className="ml-auto">
          <Suspense fallback={<Skeleton className="h-10 w-10 rounded-full sm:w-44" />}>
            <HeaderUser />
          </Suspense>
        </div>
      </header>

      <main id="konten" className="mx-auto w-full max-w-6xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
        {children}
      </main>
    </div>
  );
}
