"use client";

import { useClerk } from "@clerk/nextjs";
import { useEffect, useState } from "react";

/** Used until Clerk's real value is known, and if it cannot be read. Clerk itself always has the final say. */
export const DEFAULT_PASSWORD_MIN_LENGTH = 8;

const cache = new Map<string, Promise<number>>();

/**
 * Minimum password length configured in the Clerk Dashboard (Password settings).
 * Read from Clerk's public Frontend API "environment" — the same document Clerk's own
 * forms use — so the portal's hints and checks never disagree with the real policy.
 */
export function usePasswordMinLength(): number {
  const clerk = useClerk();
  const [minLength, setMinLength] = useState(DEFAULT_PASSWORD_MIN_LENGTH);

  useEffect(() => {
    if (!clerk.loaded) return;
    const base = clerk.proxyUrl || `https://${clerk.frontendApi}`;
    let promise = cache.get(base);
    if (!promise) {
      promise = fetch(`${base.replace(/\/+$/, "")}/v1/environment`, { credentials: "omit" })
        .then((response) => (response.ok ? response.json() : null))
        .then((environment: { user_settings?: { password_settings?: { min_length?: number } } } | null) => {
          const value = environment?.user_settings?.password_settings?.min_length;
          return typeof value === "number" && value >= DEFAULT_PASSWORD_MIN_LENGTH && value <= 128 ? value : DEFAULT_PASSWORD_MIN_LENGTH;
        })
        .catch(() => DEFAULT_PASSWORD_MIN_LENGTH);
      cache.set(base, promise);
    }
    let active = true;
    void promise.then((value) => {
      if (active) setMinLength(value);
    });
    return () => {
      active = false;
    };
  }, [clerk.loaded, clerk.proxyUrl, clerk.frontendApi]);

  return minLength;
}
