import {
  AppWindow,
  BarChart3,
  Boxes,
  ChefHat,
  ShoppingCart,
  Store,
  Truck,
  UserCheck,
  Users,
  Wallet,
  type LucideIcon,
} from "lucide-react";

// Icon keys stored in the modules table (see ModuleRepository::ICONS in the API).
export const MODULE_ICONS: Record<string, { icon: LucideIcon; label: string }> = {
  pos: { icon: Store, label: "Kasir / POS" },
  cashflow: { icon: Wallet, label: "Keuangan" },
  purchase: { icon: ShoppingCart, label: "Pembelian" },
  stock: { icon: Boxes, label: "Stok" },
  absence: { icon: UserCheck, label: "Kehadiran" },
  report: { icon: BarChart3, label: "Laporan" },
  delivery: { icon: Truck, label: "Pengantaran" },
  kitchen: { icon: ChefHat, label: "Dapur" },
  users: { icon: Users, label: "Karyawan" },
  app: { icon: AppWindow, label: "Aplikasi umum" },
};

export function ModuleIcon({ icon, className }: { icon: string; className?: string }) {
  const Icon = (MODULE_ICONS[icon] ?? MODULE_ICONS.app).icon;
  return <Icon className={className} aria-hidden="true" />;
}
