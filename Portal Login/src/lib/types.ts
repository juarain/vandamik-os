// Shapes returned by the Van Damik OS API (cpanel-api). Keep in sync with
// cpanel-api/src/Domain/Presenter.php and the controllers.

export type UserStatus = "invited" | "active" | "inactive";
export type ModuleStatus = "active" | "coming_soon" | "unavailable";

export interface RoleRef {
  key: string;
  name: string;
  level: number;
}

export interface ApiUser {
  id: number;
  email: string;
  full_name: string;
  job_title: string | null;
  status: UserStatus;
  avatar_url: string | null;
  role: RoleRef;
  full_access: boolean;
  created_at: string | null;
  activated_at: string | null;
  last_login_at: string | null;
  last_seen_at: string | null;
}

export interface Capabilities {
  full_access: boolean;
  manage_users: boolean;
  manage_modules: boolean;
  create_modules: boolean;
  manage_roles: boolean;
  view_audit_log: boolean;
}

export interface DashboardModule {
  key: string;
  name: string;
  description: string;
  icon: string;
  status: ModuleStatus;
  notice: string | null;
  open_in_new_tab: boolean;
}

export interface Me {
  user: ApiUser;
  capabilities: Capabilities;
  modules: DashboardModule[];
}

export interface Paginated<T> {
  items: T[];
  page: number;
  per_page: number;
  total: number;
  total_pages: number;
}

export interface UserListItem extends ApiUser {
  module_count: number;
  manageable: boolean;
}

export interface PermissionRow {
  key: string;
  name: string;
  icon: string;
  status: ModuleStatus;
  granted: boolean;
  editable: boolean;
}

export interface AuditEntry {
  id: number;
  action: string;
  actor: { id: number | null; label: string | null };
  target: { type: string | null; id: string | null; label: string | null };
  context: Record<string, unknown> | null;
  ip_address: string | null;
  created_at: string | null;
}

export interface AssignableRole {
  key: string;
  name: string;
  description: string | null;
}

export interface UserDetail {
  user: ApiUser & { invited_by: number | null };
  manageable: boolean;
  is_self: boolean;
  permissions: PermissionRow[];
  assignable_roles: AssignableRole[];
  activity: AuditEntry[];
  warning?: string | null;
  mode?: "invited" | "linked";
}

export interface AdminModule {
  key: string;
  name: string;
  description: string;
  icon: string;
  url: string | null;
  status: ModuleStatus;
  launchable: boolean;
  sort_order: number;
  is_system: boolean;
  settings: { open_in_new_tab: boolean; notice: string | null };
  user_count: number;
  grantable: boolean;
  updated_at: string | null;
}

export interface ModuleAdminData {
  items: AdminModule[];
  can_edit: boolean;
  can_create: boolean;
  icons: string[];
  statuses: ModuleStatus[];
  url_allowed_hosts: string[];
  admin_can_manage_modules: boolean;
}

export interface RoleItem {
  key: string;
  name: string;
  description: string | null;
  level: number;
  full_access: boolean;
  can_manage_users: boolean;
  can_manage_modules: boolean;
  can_manage_roles: boolean;
  is_system: boolean;
  user_count: number;
  editable: boolean;
  assignable: boolean;
}

export interface LaunchTarget {
  key: string;
  name: string;
  url: string;
  open_in_new_tab: boolean;
}

/** Result returned by every server action to its form. */
export interface ActionState {
  ok: boolean;
  message?: string;
  fields?: Record<string, string>;
  /** Increments on every submit so effects (toasts) fire even for identical messages. */
  nonce?: number;
}
