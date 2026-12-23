import { Lock } from "lucide-react";
import Link from "next/link";

import { buttonClasses } from "@/components/ui/button";

export function NoPermission({ message = "Halaman ini khusus Owner dan Admin." }: { message?: string }) {
  return (
    <div className="mx-auto max-w-lg rounded-2xl border border-line bg-surface p-8 text-center shadow-card">
      <span className="mx-auto mb-4 flex size-12 items-center justify-center rounded-2xl bg-canvas text-ink-muted ring-1 ring-line">
        <Lock className="size-6" aria-hidden="true" />
      </span>
      <h1 className="text-xl font-bold text-ink">Anda tidak memiliki akses</h1>
      <p className="mt-2 text-ink-muted">{message}</p>
      <Link href="/dashboard" className={buttonClasses({ variant: "secondary", className: "mt-6" })}>
        Kembali ke Aplikasi
      </Link>
    </div>
  );
}
