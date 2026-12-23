import "server-only";

import { auth } from "@clerk/nextjs/server";
import { redirect } from "next/navigation";
import { cache } from "react";

import { api, ApiError } from "./api";
import { cacheGet, cachePut } from "./redis";
import type { Me } from "./types";

export type Access =
  | { status: "ok"; me: Me }
  | { status: "denied"; code: string; message: string }
  | { status: "error"; code: string; message: string };

/** Seconds a dashboard snapshot may be reused. Opening an app is always re-checked live. */
const SNAPSHOT_TTL = 30;

/**
 * The signed-in user's profile, role, capabilities and apps — read once per
 * request (React cache) and, when Redis is configured, reused for up to 30
 * seconds. Any change made in the portal invalidates it immediately.
 */
export const getAccess = cache(async (): Promise<Access> => {
  const { userId, sessionId } = await auth();
  if (!userId) {
    redirect("/masuk");
  }

  // Keyed per session so a new sign-in always reaches the API (and gets logged).
  const key = `me:${userId}:${sessionId ?? "none"}`;
  const cached = await cacheGet<Me>(key);
  if (cached.hit) {
    return { status: "ok", me: cached.hit };
  }

  try {
    const me = await api<Me>("/v1/me");
    await cachePut(key, cached.epoch, me, SNAPSHOT_TTL);
    return { status: "ok", me };
  } catch (error) {
    if (error instanceof ApiError && error.status === 403) {
      return { status: "denied", code: error.code, message: error.message };
    }
    if (error instanceof ApiError) {
      return { status: "error", code: error.code, message: error.message };
    }
    return { status: "error", code: "unknown", message: "Terjadi kesalahan saat memuat data akun." };
  }
});
