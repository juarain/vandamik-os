import { connection, NextResponse } from "next/server";

import { apiBaseUrl } from "@/lib/api";
import { redisHealth } from "@/lib/redis";

/**
 * GET /api/health — setup check for the portal. Reports only whether each
 * part is configured and reachable; no values, keys or hosts are revealed.
 */
export async function GET() {
  await connection();

  const baseUrl = apiBaseUrl();
  let api: "ok" | "degraded" | "unreachable" | "not_configured" = "not_configured";
  if (baseUrl) {
    try {
      const response = await fetch(`${baseUrl}/v1/health`, { cache: "no-store", signal: AbortSignal.timeout(5000) });
      const body = (await response.json()) as { data?: { status?: string } };
      api = body.data?.status === "ok" ? "ok" : "degraded";
    } catch {
      api = "unreachable";
    }
  }

  return NextResponse.json(
    {
      ok: true,
      service: "van-damik-os-portal",
      clerk: Boolean(process.env.NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY && process.env.CLERK_SECRET_KEY) ? "configured" : "missing",
      app_url: process.env.NEXT_PUBLIC_APP_URL ? "configured" : "missing",
      api,
      redis: await redisHealth(),
    },
    { headers: { "Cache-Control": "no-store" } },
  );
}
