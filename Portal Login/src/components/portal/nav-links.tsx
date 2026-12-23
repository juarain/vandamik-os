"use client";

import { Activity, LayoutGrid, SlidersHorizontal, UserCircle2, Users, type LucideIcon } from "lucide-react";
import Link from "next/link";
import { usePathname } from "next/navigation";

import { cn } from "@/lib/cn";
import type { NavIcon, NavItem } from "@/lib/navigation";

const ICONS: Record<NavIcon, LucideIcon> = {
  apps: LayoutGrid,
  users: Users,
  modules: SlidersHorizontal,
  activity: Activity,
  profile: UserCircle2,
};

export function NavLinks({ items, onNavigate }: { items: NavItem[]; onNavigate?: () => void }) {
  const pathname = usePathname();

  return (
    <ul className="space-y-1">
      {items.map((item) => {
        const Icon = ICONS[item.icon];
        const active = pathname === item.href || pathname.startsWith(item.href + "/");
        return (
          <li key={item.href}>
            <Link
              href={item.href}
              onClick={onNavigate}
              aria-current={active ? "page" : undefined}
              className={cn(
                "flex h-11 items-center gap-3 rounded-xl px-3 text-[15px] font-medium transition-colors",
                active ? "bg-brand-50 text-brand-800" : "text-ink-muted hover:bg-canvas hover:text-ink",
              )}
            >
              <Icon className={cn("size-5", active ? "text-brand" : "text-ink-subtle")} aria-hidden="true" />
              {item.label}
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
