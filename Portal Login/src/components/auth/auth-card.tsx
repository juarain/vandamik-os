import type { ReactNode } from "react";

import { Logo } from "@/components/brand/logo";

export function AuthCard({ title, description, children, footer }: { title: string; description?: ReactNode; children: ReactNode; footer?: ReactNode }) {
  return (
    <div className="w-full">
      <div className="mb-7 flex flex-col items-center text-center">
        <Logo size={76} priority className="mb-6" />
        <h1 className="text-[26px] font-bold leading-tight tracking-tight text-ink">{title}</h1>
        {description && <p className="mt-2 text-ink-muted">{description}</p>}
      </div>
      <div className="rounded-2xl border border-line bg-surface p-6 shadow-card sm:p-7">{children}</div>
      {footer && <div className="mt-6 text-center text-sm text-ink-muted">{footer}</div>}
    </div>
  );
}
