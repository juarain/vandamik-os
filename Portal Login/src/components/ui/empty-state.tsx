import type { ReactNode } from "react";

import { cn } from "@/lib/cn";

export function EmptyState({ icon, title, children, action, className }: { icon: ReactNode; title: string; children?: ReactNode; action?: ReactNode; className?: string }) {
  return (
    <div className={cn("flex flex-col items-center rounded-2xl border border-dashed border-line-strong bg-surface px-6 py-12 text-center", className)}>
      <span className="mb-4 flex size-12 items-center justify-center rounded-2xl bg-canvas text-ink-muted ring-1 ring-line">{icon}</span>
      <h2 className="text-base font-semibold text-ink">{title}</h2>
      {children && <div className="mt-1 max-w-md text-sm text-ink-muted">{children}</div>}
      {action && <div className="mt-5">{action}</div>}
    </div>
  );
}
