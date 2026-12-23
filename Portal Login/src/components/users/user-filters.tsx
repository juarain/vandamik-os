"use client";

import { Search } from "lucide-react";
import { useRef } from "react";

import { buttonClasses } from "@/components/ui/button";
import { inputClasses, NativeSelect } from "@/components/ui/field";
import { cn } from "@/lib/cn";

/** Plain GET form: works without JavaScript; the selects submit on change. */
export function UserFilters({ q, role, status }: { q: string; role: string; status: string }) {
  const form = useRef<HTMLFormElement>(null);
  const submit = () => form.current?.requestSubmit();

  return (
    <form ref={form} method="get" action="/pengguna" role="search" className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-[1fr_11rem_12rem_auto]">
      <div className="relative col-span-2 md:col-span-1">
        <label htmlFor="q" className="sr-only">
          Cari pengguna
        </label>
        <Search className="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
        <input id="q" name="q" type="search" defaultValue={q} placeholder="Cari nama, email, atau jabatan" className={cn(inputClasses, "pl-11")} />
      </div>
      <NativeSelect name="role" aria-label="Filter role" defaultValue={role} onChange={submit}>
        <option value="">Semua role</option>
        <option value="owner">Owner</option>
        <option value="admin">Admin</option>
        <option value="staff">Staff</option>
      </NativeSelect>
      <NativeSelect name="status" aria-label="Filter status" defaultValue={status} onChange={submit}>
        <option value="">Semua status</option>
        <option value="active">Aktif</option>
        <option value="invited">Menunggu aktivasi</option>
        <option value="inactive">Nonaktif</option>
      </NativeSelect>
      <button type="submit" className={buttonClasses({ variant: "secondary", className: "col-span-2 md:col-span-1" })}>
        Cari
      </button>
    </form>
  );
}
