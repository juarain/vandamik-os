import { getAccess } from "@/lib/access";
import { navItemsFor } from "@/lib/navigation";

import { Skeleton } from "../ui/skeleton";
import { MobileNav } from "./mobile-nav";
import { NavLinks } from "./nav-links";
import { UserMenu } from "./user-menu";

// Pieces of the app shell that depend on who is signed in. Each one sits in
// its own <Suspense> boundary in the portal layout; getAccess() is shared, so
// the API is called at most once per request.

export async function SidebarNav() {
  const access = await getAccess();
  return <NavLinks items={navItemsFor(access.status === "ok" ? access.me.capabilities : null)} />;
}

export async function MobileMenu() {
  const access = await getAccess();
  return <MobileNav items={navItemsFor(access.status === "ok" ? access.me.capabilities : null)} />;
}

export async function HeaderUser() {
  const access = await getAccess();
  if (access.status !== "ok") return null;
  const { user } = access.me;
  return <UserMenu name={user.full_name} email={user.email} role={user.role.name} avatarUrl={user.avatar_url} />;
}

export function NavSkeleton() {
  return (
    <div className="space-y-2" aria-hidden="true">
      {[0, 1, 2].map((i) => (
        <Skeleton key={i} className="h-11 w-full rounded-xl" />
      ))}
    </div>
  );
}
