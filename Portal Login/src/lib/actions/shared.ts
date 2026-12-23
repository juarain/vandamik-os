import "server-only";

import { auth } from "@clerk/nextjs/server";

import { ApiError } from "../api";
import { rateLimit } from "../rate-limit";
import type { ActionState } from "../types";

/** Session + rate-limit check every server action runs first. Returns an error state, or null to continue. */
export async function guard(): Promise<ActionState | null> {
  const { userId } = await auth();
  if (!userId) {
    return { ok: false, message: "Sesi Anda sudah berakhir. Silakan masuk kembali.", nonce: Date.now() };
  }
  const limit = await rateLimit("action", userId);
  if (!limit.ok) {
    return { ok: false, message: `Terlalu banyak perubahan dalam waktu singkat. Coba lagi dalam ${limit.retryAfter} detik.`, nonce: Date.now() };
  }
  return null;
}

export function failure(error: unknown): ActionState {
  if (error instanceof ApiError) {
    return { ok: false, message: error.message, fields: error.fields, nonce: Date.now() };
  }
  console.error("Van Damik OS action failed", error);
  return { ok: false, message: "Terjadi kesalahan. Silakan coba lagi.", nonce: Date.now() };
}

export function success(message: string): ActionState {
  return { ok: true, message, nonce: Date.now() };
}

export function text(formData: FormData, name: string): string {
  const value = formData.get(name);
  return typeof value === "string" ? value.trim() : "";
}

export function userIdPath(id: number): string {
  if (!Number.isInteger(id) || id <= 0) throw new ApiError(400, "bad_id", "Pengguna tidak valid.");
  return `/v1/admin/users/${id}`;
}

export function moduleKeyPath(key: string): string {
  if (!/^[a-z][a-z0-9_]{1,31}$/.test(key)) throw new ApiError(400, "bad_key", "Modul tidak valid.");
  return `/v1/admin/modules/${key}`;
}
