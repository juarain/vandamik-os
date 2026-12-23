import type { ReactNode } from "react";

import { cn } from "@/lib/cn";

export type Tone = "success" | "warning" | "neutral" | "brand" | "danger";

const tones: Record<Tone, string> = {
  success: "bg-success-50 text-success ring-success/20",
  warning: "bg-warning-50 text-warning ring-warning/20",
  neutral: "bg-canvas text-ink-muted ring-line-strong",
  brand: "bg-brand-50 text-brand-700 ring-brand/20",
  danger: "bg-danger-50 text-danger ring-danger/20",
};

const dots: Record<Tone, string> = {
  success: "bg-success",
  warning: "bg-warning",
  neutral: "bg-ink-subtle",
  brand: "bg-brand",
  danger: "bg-danger",
};

export function Badge({ tone = "neutral", dot = false, children, className }: { tone?: Tone; dot?: boolean; children: ReactNode; className?: string }) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset",
        tones[tone],
        className,
      )}
    >
      {dot && <span className={cn("size-1.5 rounded-full", dots[tone])} aria-hidden="true" />}
      {children}
    </span>
  );
}
