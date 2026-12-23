"use client";

import { ChevronDown, UserCircle2 } from "lucide-react";
import Link from "next/link";
import { useEffect, useRef, useState } from "react";

import { Avatar } from "@/components/ui/avatar";

import { SignOutButton } from "./sign-out-button";

export function UserMenu({ name, email, role, avatarUrl }: { name: string; email: string; role: string; avatarUrl: string | null }) {
  const [open, setOpen] = useState(false);
  const container = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const close = (event: MouseEvent | KeyboardEvent) => {
      if (event instanceof KeyboardEvent ? event.key === "Escape" : !container.current?.contains(event.target as Node)) {
        setOpen(false);
      }
    };
    document.addEventListener("mousedown", close);
    document.addEventListener("keydown", close);
    return () => {
      document.removeEventListener("mousedown", close);
      document.removeEventListener("keydown", close);
    };
  }, [open]);

  return (
    <div ref={container} className="relative">
      <button
        type="button"
        onClick={() => setOpen((value) => !value)}
        aria-expanded={open}
        aria-haspopup="menu"
        className="flex items-center gap-2.5 rounded-full p-1 pr-2 transition-colors hover:bg-canvas sm:pr-3"
      >
        <Avatar name={name} src={avatarUrl} size="sm" />
        <span className="hidden min-w-0 text-left sm:block">
          <span className="block max-w-[11rem] truncate text-sm font-semibold leading-tight text-ink">{name}</span>
          <span className="block text-xs leading-tight text-ink-subtle">{role}</span>
        </span>
        <ChevronDown className="size-4 text-ink-subtle" aria-hidden="true" />
        <span className="sr-only">Menu akun</span>
      </button>

      {open && (
        <div role="menu" className="absolute right-0 z-40 mt-2 w-64 rounded-2xl border border-line bg-surface p-2 shadow-pop">
          <div className="px-3 py-2">
            <p className="truncate text-sm font-semibold text-ink">{name}</p>
            <p className="truncate text-xs text-ink-subtle">{email}</p>
          </div>
          <div className="my-1 border-t border-line" />
          <Link
            href="/profil"
            role="menuitem"
            onClick={() => setOpen(false)}
            className="flex h-11 items-center gap-3 rounded-xl px-3 text-[15px] font-medium text-ink-muted hover:bg-canvas hover:text-ink"
          >
            <UserCircle2 className="size-5" aria-hidden="true" />
            Profil Saya
          </Link>
          <SignOutButton />
        </div>
      )}
    </div>
  );
}
