import "server-only";

import { Ratelimit } from "@upstash/ratelimit";

import { redis } from "./redis";

// Per-user limits for the portal's own endpoints. The API on cPanel has its
// own limiter as a second layer, so a Redis outage never leaves it unprotected.
const limiters = redis
  ? {
      action: new Ratelimit({
        redis,
        limiter: Ratelimit.slidingWindow(30, "60 s"),
        prefix: "vdos:rl:action",
        analytics: false,
        timeout: 1000,
      }),
      launch: new Ratelimit({
        redis,
        limiter: Ratelimit.slidingWindow(60, "60 s"),
        prefix: "vdos:rl:launch",
        analytics: false,
        timeout: 1000,
      }),
    }
  : null;

export type RateLimitResult = { ok: true } | { ok: false; retryAfter: number };

export async function rateLimit(kind: "action" | "launch", identifier: string): Promise<RateLimitResult> {
  if (!limiters) return { ok: true };
  try {
    const result = await limiters[kind].limit(identifier);
    if (result.success) return { ok: true };
    return { ok: false, retryAfter: Math.max(1, Math.ceil((result.reset - Date.now()) / 1000)) };
  } catch {
    return { ok: true };
  }
}
