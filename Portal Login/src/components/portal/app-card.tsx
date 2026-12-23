import { ArrowUpRight, Clock3 } from "lucide-react";

import { Badge } from "@/components/ui/badge";
import { buttonClasses } from "@/components/ui/button";
import { cn } from "@/lib/cn";
import { MODULE_STATUS } from "@/lib/labels";
import type { DashboardModule } from "@/lib/types";

import { ModuleIcon } from "./module-icon";

/**
 * One app on the dashboard. Only live apps get a real link — and that link
 * goes through /buka/<app>, which re-checks permission on the server before
 * redirecting. Apps that are not ready never get a clickable button.
 */
export function AppCard({ module }: { module: DashboardModule }) {
  const live = module.status === "active";
  const status = MODULE_STATUS[module.status];

  return (
    <article
      className={cn(
        "group flex flex-col rounded-2xl border bg-surface p-5 shadow-card transition-[border-color,box-shadow]",
        live ? "border-line hover:border-brand-200 hover:shadow-pop" : "border-line",
      )}
    >
      <div className="flex items-start justify-between gap-3">
        <span
          className={cn(
            "flex size-12 items-center justify-center rounded-xl",
            live ? "bg-brand-50 text-brand" : "bg-canvas text-ink-subtle ring-1 ring-line",
          )}
        >
          <ModuleIcon icon={module.icon} className="size-6" />
        </span>
        <Badge tone={status.tone} dot>
          {status.label}
        </Badge>
      </div>

      <h3 className="mt-4 text-[17px] font-semibold leading-snug text-ink">{module.name}</h3>
      <p className="mt-1 flex-1 text-sm text-ink-muted">{module.description}</p>
      {module.notice && <p className="mt-3 rounded-lg bg-canvas px-3 py-2 text-xs text-ink-muted ring-1 ring-line">{module.notice}</p>}

      <div className="mt-5">
        {live ? (
          <a
            href={`/buka/${module.key}`}
            {...(module.open_in_new_tab ? { target: "_blank", rel: "noopener noreferrer" } : {})}
            className={buttonClasses({ className: "w-full" })}
          >
            Buka Aplikasi
            <ArrowUpRight className="size-4" aria-hidden="true" />
            {module.open_in_new_tab && <span className="sr-only">(membuka tab baru)</span>}
          </a>
        ) : (
          <span
            aria-disabled="true"
            className="flex h-11 w-full cursor-not-allowed items-center justify-center gap-2 rounded-[10px] border border-dashed border-line-strong text-[15px] font-semibold text-ink-subtle"
          >
            <Clock3 className="size-4" aria-hidden="true" />
            {status.label}
          </span>
        )}
      </div>
    </article>
  );
}
