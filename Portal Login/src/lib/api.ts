import "server-only";

import { auth } from "@clerk/nextjs/server";
import { headers } from "next/headers";

/**
 * Server-to-server client for the Van Damik OS API on cPanel.
 *
 * The browser never talks to the API or the database directly: every call is
 * made from this server with the signed-in user's short-lived Clerk session
 * token, and the API verifies that token and the user's permissions itself.
 */

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly fields?: Record<string, string>,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

const TIMEOUT_MS = 12_000;

export function apiBaseUrl(): string | null {
  const value = process.env.API_BASE_URL?.trim().replace(/\/+$/, "");
  return value ? value : null;
}

interface RequestOptions {
  method?: "GET" | "POST" | "PUT" | "PATCH" | "DELETE";
  body?: unknown;
}

export async function api<T>(path: string, { method = "GET", body }: RequestOptions = {}): Promise<T> {
  const baseUrl = apiBaseUrl();
  if (!baseUrl) {
    throw new ApiError(503, "api_not_configured", "Alamat API belum diatur (API_BASE_URL).");
  }

  const { getToken } = await auth();
  const token = await getToken();
  if (!token) {
    throw new ApiError(401, "unauthenticated", "Sesi tidak ditemukan. Silakan masuk kembali.");
  }

  const incoming = await headers();
  const clientIp =
    incoming.get("x-real-ip") ?? incoming.get("x-forwarded-for")?.split(",")[0]?.trim() ?? "";

  let response: Response;
  try {
    response = await fetch(baseUrl + path, {
      method,
      cache: "no-store",
      signal: AbortSignal.timeout(TIMEOUT_MS),
      headers: {
        Accept: "application/json",
        Authorization: `Bearer ${token}`,
        "User-Agent": "VanDamikOS-Portal/1.0",
        "X-VDOS-Client-IP": clientIp,
        "X-VDOS-Client-UA": (incoming.get("user-agent") ?? "").slice(0, 255),
        ...(body === undefined ? {} : { "Content-Type": "application/json" }),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(503, "api_unreachable", "Server API tidak dapat dihubungi. Coba lagi beberapa saat.");
  }

  const payload = (await response.json().catch(() => null)) as
    | { ok: true; data: T }
    | { ok: false; error: { code: string; message: string; fields?: Record<string, string> } }
    | null;

  if (payload && payload.ok) {
    return payload.data;
  }
  if (payload && !payload.ok) {
    throw new ApiError(response.status, payload.error.code, payload.error.message, payload.error.fields);
  }
  throw new ApiError(
    response.status || 502,
    "api_bad_response",
    `Server API memberi jawaban yang tidak dikenali (HTTP ${response.status}). Periksa alamat API_BASE_URL.`,
  );
}
