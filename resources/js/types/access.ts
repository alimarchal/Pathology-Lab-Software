export interface CatalogueGroup { group: string; label: string; module: string | null; module_enabled?: boolean; permissions: Array<{ name: string; action: string; enabled?: boolean }> }
export interface PlanUsage { users: { used: number; max: number | null }; branches: { used: number; max: number | null }; enabled_modules: string[] | null }
export interface BranchOption { id: string; code?: string; name: string }
export interface UserRow {
    id: string; name: string; email: string; phone: string | null; is_active: boolean; default_branch_id: string | null; discount_limit_percent: string | number | null;
    cash_shift_rule: 'none' | 'optional' | 'required' | null; must_change_password: boolean; two_factor_enabled: boolean; last_login_at: string | null; created_at: string | null;
    roles: string[]; branches: BranchOption[]; role_ids?: string[];
}
export interface Explain {
    permission: string; allowed: boolean; granted: boolean; via_roles: string[]; direct_grant: boolean; denied: boolean; deny_reason: string | null; module: string | null; module_enabled: boolean; summary: string;
}
export interface MatrixGroup { group: string; module: string | null; permissions: Explain[] }
export interface RoleRow { id: string; name: string; description: string | null; landing: string | null; locked: boolean; users_count: number; permissions: string[] }
export interface UserOverrides { grants: string[]; denies: Array<{ permission: string; reason: string | null }> }
