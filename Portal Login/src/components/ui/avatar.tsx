import Image from "next/image";

import { cn } from "@/lib/cn";
import { initials } from "@/lib/format";

const sizes = { sm: 32, md: 40, lg: 64, xl: 88 } as const;

/** Profile photo with the person's initials underneath, so something always shows while it loads or if it fails. */
export function Avatar({ name, src, size = "md", className }: { name: string; src?: string | null; size?: keyof typeof sizes; className?: string }) {
  const px = sizes[size];
  return (
    <span
      className={cn("relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-brand-50 font-semibold text-brand-700 ring-1 ring-line", className)}
      style={{ width: px, height: px, fontSize: Math.round(px * 0.38) }}
    >
      <span aria-hidden="true">{initials(name)}</span>
      {src && <Image src={src} alt="" width={px} height={px} unoptimized loading="eager" className="absolute inset-0 size-full object-cover" />}
    </span>
  );
}
