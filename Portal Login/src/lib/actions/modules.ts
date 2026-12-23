"use server";

import { refresh } from "next/cache";

import { api } from "../api";
import { invalidateAccessCache } from "../redis";
import type { ActionState, ModuleAdminData } from "../types";
import { failure, guard, moduleKeyPath, success, text } from "./shared";

export async function updateModuleAction(moduleKey: string, _previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    const body: Record<string, unknown> = {
      name: text(formData, "name"),
      description: text(formData, "description"),
      status: text(formData, "status"),
      url: text(formData, "url") || null,
      notice: text(formData, "notice") || null,
      open_in_new_tab: formData.get("open_in_new_tab") === "on",
    };
    if (formData.has("icon")) body.icon = text(formData, "icon");
    const sortOrder = Number.parseInt(text(formData, "sort_order"), 10);
    if (Number.isFinite(sortOrder)) body.sort_order = sortOrder;

    await api<ModuleAdminData>(moduleKeyPath(moduleKey), { method: "PATCH", body });
    await invalidateAccessCache();
    refresh();
    return success("Pengaturan modul disimpan.");
  } catch (error) {
    return failure(error);
  }
}

export async function createModuleAction(_previous: ActionState, formData: FormData): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<ModuleAdminData>("/v1/admin/modules", {
      method: "POST",
      body: {
        key: text(formData, "key"),
        name: text(formData, "name"),
        description: text(formData, "description"),
        icon: text(formData, "icon"),
        url: text(formData, "url") || null,
        status: text(formData, "status"),
      },
    });
    await invalidateAccessCache();
    refresh();
    return success("Modul baru ditambahkan.");
  } catch (error) {
    return failure(error);
  }
}

export async function deleteModuleAction(moduleKey: string): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api<ModuleAdminData>(moduleKeyPath(moduleKey), { method: "DELETE" });
    await invalidateAccessCache();
    refresh();
    return success("Modul dihapus.");
  } catch (error) {
    return failure(error);
  }
}

/** Owner only: lets Admins edit module settings (the API enforces this). */
export async function setAdminModuleAccessAction(enabled: boolean): Promise<ActionState> {
  const blocked = await guard();
  if (blocked) return blocked;
  try {
    await api("/v1/admin/roles/admin", { method: "PUT", body: { can_manage_modules: enabled } });
    await invalidateAccessCache();
    refresh();
    return success(enabled ? "Admin sekarang boleh mengubah pengaturan modul." : "Pengaturan modul kembali khusus Owner.");
  } catch (error) {
    return failure(error);
  }
}
