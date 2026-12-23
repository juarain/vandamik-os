import "server-only";

import { Redis } from "@upstash/redis";

/**
 * Optional Redis (Upstash). Used only for short-lived cache and rate limits —
 * never as the source of truth. Without Redis every request simply goes to
 * the API, and every Redis error falls back to that same safe path.
 */

const url = process.env.UPSTASH_REDIS_REST_URL || process.env.KV_REST_API_URL;
const token = process.env.UPSTASH_REDIS_REST_TOKEN || process.env.KV_REST_API_TOKEN;

export const redis =
  url && token
    ? new Redis({ url, token, enableTelemetry: false, retry: { retries: 1, backoff: () => 50 } })
    : null;

const TIMEOUT_MS = 800;
const EPOCH_KEY = "vdos:epoch";

function withTimeout<T>(promise: Promise<T>): Promise<T> {
  return Promise.race([
    promise,
    new Promise<never>((_, reject) => setTimeout(() => reject(new Error("redis timeout")), TIMEOUT_MS)),
  ]);
}

interface Entry<T> {
  e: number;
  d: T;
}

/**
 * Reads a cached value together with the current "epoch". Any change to users,
 * permissions, roles or modules bumps the epoch, which instantly invalidates
 * every cached access snapshot at once (one round trip, no key scanning).
 */
export async function cacheGet<T>(key: string): Promise<{ hit: T | null; epoch: number }> {
  if (!redis) return { hit: null, epoch: -1 };
  try {
    const [epoch, entry] = await withTimeout(redis.mget<[number | null, Entry<T> | null]>(EPOCH_KEY, `vdos:${key}`));
    const current = Number(epoch ?? 0);
    return { hit: entry && entry.e === current ? entry.d : null, epoch: current };
  } catch {
    return { hit: null, epoch: -1 };
  }
}

export async function cachePut<T>(key: string, epoch: number, data: T, ttlSeconds: number): Promise<void> {
  if (!redis || epoch < 0) return;
  try {
    await withTimeout(redis.set(`vdos:${key}`, { e: epoch, d: data } satisfies Entry<T>, { ex: ttlSeconds }));
  } catch {
    // Cache is best effort.
  }
}

/** Call after any change that affects who can see or open what. */
export async function invalidateAccessCache(): Promise<void> {
  if (!redis) return;
  try {
    await withTimeout(redis.incr(EPOCH_KEY));
  } catch {
    // If Redis is down nothing is being served from it either.
  }
}

export async function redisHealth(): Promise<"ok" | "error" | "disabled"> {
  if (!redis) return "disabled";
  try {
    await withTimeout(redis.ping());
    return "ok";
  } catch {
    return "error";
  }
}
