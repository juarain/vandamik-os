"use client";

import { useClerk } from "@clerk/nextjs";
import { LogOut } from "lucide-react";
import { useState } from "react";

import { cn } from "@/lib/cn";
import { recordLogoutAction } from "@/lib/actions/profile";

import { Spinner } from "../ui/spinner";

/** Logs the sign-out in the audit trail, then ends the Clerk session. */
export function SignOutButton({ className, compact = false }: { className?: string; compact?: boolean }) {
  const { signOut } = useClerk();
  const [pending, setPending] = useState(false);

  async function handleClick() {
    setPending(true);
    try {
      await recordLogoutAction();
    } catch {
      // Logging must never block signing out.
    }
    await signOut({ redirectUrl: "/masuk" });
  }

  return (
    <button
      type="button"
      onClick={handleClick}
      disabled={pending}
      className={cn(
        "flex h-11 w-full items-center gap-3 rounded-xl px-3 text-[15px] font-medium text-ink-muted transition-colors hover:bg-danger-50 hover:text-danger disabled:opacity-60",
        className,
      )}
    >
      {pending ? <Spinner className="size-5" /> : <LogOut className="size-5" aria-hidden="true" />}
      {compact ? "Keluar" : pending ? "Sedang keluar…" : "Keluar"}
    </button>
  );
}
