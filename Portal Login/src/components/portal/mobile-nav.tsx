"use client";

import { Menu, X } from "lucide-react";
import { useRef } from "react";

import { Logo } from "@/components/brand/logo";
import type { NavItem } from "@/lib/navigation";

import { NavLinks } from "./nav-links";
import { SignOutButton } from "./sign-out-button";

/** Slide-in menu for phones and tablets (native <dialog>: focus trap and Esc for free). */
export function MobileNav({ items }: { items: NavItem[] }) {
  const dialog = useRef<HTMLDialogElement>(null);
  const close = () => dialog.current?.close();

  return (
    <>
      <button
        type="button"
        onClick={() => dialog.current?.showModal()}
        className="flex size-10 items-center justify-center rounded-xl text-ink-muted hover:bg-canvas hover:text-ink lg:hidden"
        aria-label="Buka menu"
      >
        <Menu className="size-6" aria-hidden="true" />
      </button>
      <dialog
        ref={dialog}
        onClick={(event) => event.target === dialog.current && close()}
        className="m-0 h-dvh max-h-none w-[min(20rem,85vw)] max-w-none border-r border-line bg-surface p-0 text-ink shadow-pop"
        aria-label="Menu navigasi"
      >
        <div className="flex h-full flex-col">
          <div className="flex h-16 items-center justify-between border-b border-line px-4">
            <div className="flex items-center gap-2.5">
              <Logo size={32} />
              <span className="font-bold tracking-tight">Van Damik OS</span>
            </div>
            <button type="button" onClick={close} className="flex size-10 items-center justify-center rounded-xl text-ink-muted hover:bg-canvas" aria-label="Tutup menu">
              <X className="size-5" aria-hidden="true" />
            </button>
          </div>
          <nav className="flex-1 overflow-y-auto p-3" aria-label="Navigasi utama">
            <NavLinks items={items} onNavigate={close} />
          </nav>
          <div className="border-t border-line p-3">
            <SignOutButton />
          </div>
        </div>
      </dialog>
    </>
  );
}
