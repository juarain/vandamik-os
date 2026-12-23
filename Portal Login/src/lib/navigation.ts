import type { Capabilities } from "./types";

export type NavIcon = "apps" | "users" | "modules" | "activity" | "profile";

export interface NavItem {
  href: string;
  label: string;
  icon: NavIcon;
}

/** Menu items for the signed-in user. Hidden items are also blocked by the API. */
export function navItemsFor(capabilities: Capabilities | null): NavItem[] {
  const items: NavItem[] = [{ href: "/dashboard", label: "Aplikasi", icon: "apps" }];
  if (capabilities?.manage_users) items.push({ href: "/pengguna", label: "Manajemen Pengguna", icon: "users" });
  if (capabilities?.manage_users || capabilities?.manage_modules) items.push({ href: "/modul", label: "Pengaturan Modul", icon: "modules" });
  if (capabilities?.view_audit_log) items.push({ href: "/log-aktivitas", label: "Log Aktivitas", icon: "activity" });
  items.push({ href: "/profil", label: "Profil Saya", icon: "profile" });
  return items;
}
