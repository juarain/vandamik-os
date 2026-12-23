import { nameFromLabel } from "./format";
import type { AuditEntry, ModuleStatus, UserStatus } from "./types";

export const USER_STATUS: Record<UserStatus, { label: string; tone: "success" | "warning" | "neutral" }> = {
  active: { label: "Aktif", tone: "success" },
  invited: { label: "Menunggu aktivasi", tone: "warning" },
  inactive: { label: "Nonaktif", tone: "neutral" },
};

export const MODULE_STATUS: Record<ModuleStatus, { label: string; tone: "success" | "warning" | "neutral" }> = {
  active: { label: "Aktif", tone: "success" },
  coming_soon: { label: "Segera Hadir", tone: "warning" },
  unavailable: { label: "Belum Tersedia", tone: "neutral" },
};

export const ROLE_HINT: Record<string, string> = {
  owner: "Akses penuh ke semua aplikasi dan pengaturan.",
  admin: "Mengelola Staff dan hak akses aplikasi.",
  staff: "Hanya membuka aplikasi yang diberikan.",
};

export const AUDIT_CATEGORIES: Record<string, string> = {
  auth: "Login & logout",
  user: "Pengguna",
  permission: "Hak akses",
  role: "Role",
  module: "Modul",
  access: "Akses ditolak",
  profile: "Profil",
  owner: "Owner",
};

const MODULE_NAMES: Record<string, string> = {
  pos: "POS",
  cashflow: "Cashflow",
  purchase: "Purchase",
  stock_input: "Stock Input",
  absence: "Absence",
};

function moduleName(key: unknown): string {
  return typeof key === "string" ? (MODULE_NAMES[key] ?? key) : "aplikasi";
}

function roleName(key: unknown): string {
  if (typeof key !== "string") return "-";
  return key.charAt(0).toUpperCase() + key.slice(1);
}

/** Turns an audit entry into one plain Indonesian sentence. */
export function describeAudit(entry: AuditEntry): string {
  const actor = nameFromLabel(entry.actor.label);
  const target = nameFromLabel(entry.target.label);
  const ctx = entry.context ?? {};

  switch (entry.action) {
    case "auth.login":
      return `${actor} masuk ke portal`;
    case "auth.logout":
      return `${target} keluar dari portal`;
    case "auth.session_revoked":
      return `Sesi login ${target} dicabut`;
    case "auth.account_locked":
      return `Akun ${target} dikunci sementara karena terlalu banyak salah password`;
    case "owner.bootstrapped":
      return `${target} menjadi Owner pertama`;
    case "user.invited":
      return `${actor} mengundang ${target} sebagai ${roleName(ctx.role)}`;
    case "user.created":
      return `${actor} menambahkan ${target} sebagai ${roleName(ctx.role)}`;
    case "user.activated":
      return `${target} mengaktifkan akun (login pertama)`;
    case "user.profile_updated":
      return `${actor} mengubah profil ${target}`;
    case "profile.updated":
      return `${actor} mengubah nama profil`;
    case "user.role_changed":
      return `${actor} mengubah role ${target} dari ${roleName(ctx.from)} menjadi ${roleName(ctx.to)}`;
    case "permission.granted":
      return `${actor} memberi akses ${moduleName(ctx.module)} kepada ${target}`;
    case "permission.revoked":
      return `${actor} mencabut akses ${moduleName(ctx.module)} dari ${target}`;
    case "user.deactivated":
      return `${actor} menonaktifkan ${target}`;
    case "user.reactivated":
      return `${actor} mengaktifkan kembali ${target}`;
    case "user.invitation_resent":
      return `${actor} mengirim ulang undangan ke ${target}`;
    case "user.invitation_cancelled":
      return `${actor} membatalkan undangan ${target}`;
    case "user.clerk_account_deleted":
      return `Akun login ${target} dihapus dari Clerk`;
    case "module.created":
      return `${actor} menambah modul ${target}`;
    case "module.updated":
      return `${actor} mengubah pengaturan ${target}`;
    case "module.deleted":
      return `${actor} menghapus modul ${target}`;
    case "role.updated":
      return `${actor} mengubah izin role ${target}`;
    case "access.denied":
      return `${actor} ditolak saat membuka ${target}`;
    default:
      return `${actor}: ${entry.action}`;
  }
}
