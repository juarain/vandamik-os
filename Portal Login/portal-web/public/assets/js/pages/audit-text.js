import { nameFromLabel } from '../lib.js';

export const AUDIT_CATEGORIES = {
  auth: 'Login & logout', user: 'Pengguna', permission: 'Hak akses', role: 'Role', module: 'Modul', access: 'Akses ditolak', profile: 'Profil', owner: 'Owner', outlet: 'Cabang',
};
const MODULE_NAMES = { pos: 'POS', cashflow: 'Cashflow', purchase: 'Purchase', stock_input: 'Stock Input', absence: 'Karyawan', knowledge: 'Panduan' };
const moduleName = (k) => (typeof k === 'string' ? MODULE_NAMES[k] ?? k : 'aplikasi');
const roleName = (k) => (typeof k === 'string' ? k.charAt(0).toUpperCase() + k.slice(1) : '-');

/** Turns an audit entry into one plain Indonesian sentence (same wording as the Next.js portal). */
export function describeAudit(entry) {
  const actor = nameFromLabel(entry.actor?.label);
  const target = nameFromLabel(entry.target?.label);
  const ctx = entry.context ?? {};
  switch (entry.action) {
    case 'auth.login': return ctx.via === 'activation' ? `${actor} masuk pertama kali setelah aktivasi` : ctx.via === 'password_reset' ? `${actor} masuk dengan password baru` : `${actor} masuk ke portal`;
    case 'auth.login_failed': return `Percobaan masuk ke akun ${target} gagal (password salah)`;
    case 'auth.password_changed': return `${actor} mengganti password`;
    case 'auth.password_reset': return `${target} membuat password baru lewat link reset`;
    case 'auth.password_reset_requested': return `${target} meminta link reset password lewat email`;
    case 'auth.password_reset_link_created': return `${actor} membuat link reset password untuk ${target}`;
    case 'auth.sessions_revoked': return `${actor} mengeluarkan ${target} dari semua perangkat`;
    case 'auth.logout': return `${target} keluar dari portal`;
    case 'auth.session_revoked': return `Sesi login ${target} dicabut`;
    case 'auth.account_locked': return `Akun ${target} dikunci sementara karena terlalu banyak salah password`;
    case 'owner.bootstrapped': return `${target} menjadi Owner pertama`;
    case 'owner.setup': return `${target} membuat akun Owner pertama`;
    case 'user.invited': return `${actor} mengundang ${target} sebagai ${roleName(ctx.role)}`;
    case 'user.created': return `${actor} menambahkan ${target} sebagai ${roleName(ctx.role)}`;
    case 'user.activated': return `${target} mengaktifkan akun`;
    case 'profile.photo_updated': return `${actor} mengganti foto profil`;
    case 'user.profile_updated': return `${actor} mengubah profil ${target}`;
    case 'profile.updated': return `${actor} mengubah nama profil`;
    case 'user.role_changed': return `${actor} mengubah role ${target} dari ${roleName(ctx.from)} menjadi ${roleName(ctx.to)}`;
    case 'permission.granted': return `${actor} memberi akses ${moduleName(ctx.module)} kepada ${target}`;
    case 'permission.revoked': return `${actor} mencabut akses ${moduleName(ctx.module)} dari ${target}`;
    case 'user.deactivated': return `${actor} menonaktifkan ${target}`;
    case 'user.reactivated': return `${actor} mengaktifkan kembali ${target}`;
    case 'user.invitation_resent': return `${actor} membuat link aktivasi baru untuk ${target}`;
    case 'user.invitation_cancelled': return `${actor} membatalkan undangan ${target}`;
    case 'user.deleted': return `${actor} menghapus ${target}`;
    case 'user.outlets_changed': return `${actor} mengubah cabang ${target}`;
    case 'outlet.created': return `${actor} menambah cabang ${target}`;
    case 'outlet.updated': return `${actor} mengubah cabang ${target}`;
    case 'module.created': return `${actor} menambah modul ${target}`;
    case 'module.updated': return `${actor} mengubah pengaturan ${target}`;
    case 'module.deleted': return `${actor} menghapus modul ${target}`;
    case 'role.updated': return `${actor} mengubah izin role ${target}`;
    case 'access.denied': return `${actor} ditolak saat membuka ${target}`;
    default: return `${actor}: ${entry.action}`;
  }
}
