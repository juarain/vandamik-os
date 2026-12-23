import { AlertTriangle, CheckCircle2, Info, XCircle } from "lucide-react";
import type { ReactNode } from "react";

import { cn } from "@/lib/cn";

type Tone = "info" | "success" | "warning" | "error";

const styles: Record<Tone, { box: string; icon: ReactNode }> = {
  info: { box: "border-line bg-canvas text-ink", icon: <Info className="size-5 text-ink-muted" aria-hidden="true" /> },
  success: { box: "border-success/25 bg-success-50 text-ink", icon: <CheckCircle2 className="size-5 text-success" aria-hidden="true" /> },
  warning: { box: "border-warning/25 bg-warning-50 text-ink", icon: <AlertTriangle className="size-5 text-warning" aria-hidden="true" /> },
  error: { box: "border-danger/25 bg-danger-50 text-ink", icon: <XCircle className="size-5 text-danger" aria-hidden="true" /> },
};

export function Alert({ tone = "info", title, children, className }: { tone?: Tone; title?: string; children?: ReactNode; className?: string }) {
  const style = styles[tone];
  return (
    <div role={tone === "error" ? "alert" : "status"} className={cn("flex gap-3 rounded-xl border px-4 py-3 text-sm", style.box, className)}>
      <span className="mt-px shrink-0">{style.icon}</span>
      <div className="min-w-0">
        {title && <p className="font-semibold">{title}</p>}
        {children && <div className={cn(title && "mt-0.5", "text-ink-muted")}>{children}</div>}
      </div>
    </div>
  );
}
