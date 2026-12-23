"use server";

import { auth } from "@clerk/nextjs/server";
import { refresh } from "next/cache";

import { api } from "../api";
import { invalidateAccessCache } from "../redis";
import type { ActionState, Me } from "../types";
import { failure, guard, success, text } from "./shared";

/** The only profile field users may change themselves. Role and access are never sent. */
export async function updateMyNameAction(_previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<Me>("/v1/me", { method: "PATCH", body: { full_name: text(formData, "full_name") } });
    await invalidateAccessCache();
    refresh();
    return success("Nama Anda disimpan.");
  } catch (error) {
    return failure(error);
  }
}

/** After a new profile photo is uploaded to Clerk, copy its URL for user lists. */
export async function syncAvatarAction(): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<Me>("/v1/me/sync", { method: "POST" });
    await invalidateAccessCache();
    refresh();
    return success("Foto profil diperbarui.");
  } catch (error) {
    return failure(error);
  }
}

/** Writes "logout" to the audit log. Never throws: signing out must always work. */
export async function recordLogoutAction(): Promise<void> {
  try {
    const { userId } = await auth();
    if (userId) await api("/v1/me/logout", { method: "POST" });
  } catch {
    // ignore
  }
}
