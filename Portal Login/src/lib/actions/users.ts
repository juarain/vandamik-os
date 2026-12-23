"use server";

import { refresh } from "next/cache";
import { redirect } from "next/navigation";

import { api } from "../api";
import { invalidateAccessCache } from "../redis";
import type { ActionState, UserDetail } from "../types";
import { failure, guard, success, text, userIdPath } from "./shared";

// Every action here is re-authorized by the API (role level, own-account and
// Owner protections), so a tampered form or user id cannot grant anything.

export async function inviteUserAction(_previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;

  let destination: string;
  try {
    const result = await api<UserDetail>("/v1/admin/users", {
      method: "POST",
      body: {
        email: text(formData, "email"),
        full_name: text(formData, "full_name"),
        job_title: text(formData, "job_title") || null,
        role: text(formData, "role"),
        modules: formData.getAll("modules").map(String),
      },
    });
    await invalidateAccessCache();
    destination = `/pengguna/${result.user.id}?baru=${result.mode ?? "invited"}`;
  } catch (error) {
    return failure(error);
  }
  redirect(destination);
}

export async function updateProfileAction(userId: number, _previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<UserDetail>(userIdPath(userId), {
      method: "PATCH",
      body: { full_name: text(formData, "full_name"), job_title: text(formData, "job_title") || null },
    });
    await invalidateAccessCache();
    refresh();
    return success("Profil pengguna disimpan.");
  } catch (error) {
    return failure(error);
  }
}

export async function changeRoleAction(userId: number, _previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<UserDetail>(`${userIdPath(userId)}/role`, { method: "PUT", body: { role: text(formData, "role") } });
    await invalidateAccessCache();
    refresh();
    return success("Role diperbarui.");
  } catch (error) {
    return failure(error);
  }
}

export async function updatePermissionsAction(userId: number, _previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<UserDetail>(`${userIdPath(userId)}/permissions`, {
      method: "PUT",
      body: { modules: formData.getAll("modules").map(String) },
    });
    await invalidateAccessCache();
    refresh();
    return success("Hak akses disimpan dan langsung berlaku.");
  } catch (error) {
    return failure(error);
  }
}

type StatusChange = "deactivate" | "reactivate" | "resend-invitation";

const STATUS_MESSAGES: Record<StatusChange, string> = {
  deactivate: "Pengguna dinonaktifkan. Sesi login-nya sudah dicabut.",
  reactivate: "Pengguna diaktifkan kembali.",
  "resend-invitation": "Undangan baru sudah dikirim ke email pengguna.",
};

export async function changeStatusAction(userId: number, change: StatusChange): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  if (!(change in STATUS_MESSAGES)) return { ok: false, message: "Aksi tidak dikenal." };
  try {
    const result = await api<UserDetail>(`${userIdPath(userId)}/${change}`, { method: "POST" });
    await invalidateAccessCache();
    refresh();
    return result.warning ? { ok: false, message: result.warning, nonce: Date.now() } : success(STATUS_MESSAGES[change]);
  } catch (error) {
    return failure(error);
  }
}

export async function cancelInvitationAction(userId: number): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api(userIdPath(userId), { method: "DELETE" });
    await invalidateAccessCache();
  } catch (error) {
    return failure(error);
  }
  redirect("/pengguna?dibatalkan=1");
}
