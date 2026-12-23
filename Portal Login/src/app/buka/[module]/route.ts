import { auth } from "@clerk/nextjs/server";
import { NextResponse, type NextRequest } from "next/server";

import { api, ApiError } from "@/lib/api";
import { rateLimit } from "@/lib/rate-limit";
import type { LaunchTarget } from "@/lib/types";

/**
 * GET /buka/<app> — "Buka Aplikasi". Asks the API (fresh, never cached) whether
 * this user may open the app right now, then redirects to the app's address.
 * A revoked permission therefore blocks the very next click.
 */
export async function GET(request: NextRequest, context: RouteContext<"/buka/[module]">) {
  const { module } = await context.params;
  const back = (reason: string) => {
    const url = new URL("/dashboard", request.url);
    url.searchParams.set("pesan", reason);
    return NextResponse.redirect(url, 303);
  };

  const { userId } = await auth();
  if (!userId) {
    return NextResponse.redirect(new URL("/masuk", request.url), 303);
  }
  if (!/^[a-z][a-z0-9_]{1,31}$/.test(module)) {
    return back("tidak-ditemukan");
  }

  const limit = await rateLimit("launch", userId);
  if (!limit.ok) {
    return back("terlalu-cepat");
  }

  try {
    const target = await api<LaunchTarget>(`/v1/me/modules/${module}/launch`);
    const response = NextResponse.redirect(target.url, 303);
    response.headers.set("Cache-Control", "no-store");
    return response;
  } catch (error) {
    if (error instanceof ApiError) {
      if (error.code === "module_forbidden") return back("akses-ditolak");
      if (error.code === "module_unavailable") return back("belum-tersedia");
      if (error.code === "module_not_found") return back("tidak-ditemukan");
      if (error.code === "account_inactive") return back("akun-nonaktif");
    }
    return back("gagal");
  }
}
