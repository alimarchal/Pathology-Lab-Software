import {
    Boxes, CreditCard, FileText, FlaskConical, LayoutDashboard, ListChecks, Microscope, Settings, TestTubes, Users,
    type LucideIcon,
} from 'lucide-react';

export interface NavItem {
    key: string;
    label: string;
    href: string;
    icon: LucideIcon;
}

export const NAV: ReadonlyArray<NavItem> = [
    { key: 'dashboard', label: 'Dashboard', href: '/dashboard', icon: LayoutDashboard },
    { key: 'patients', label: 'Patients', href: '/patients', icon: Users },
    { key: 'orders', label: 'Orders', href: '/orders', icon: ListChecks },
    { key: 'samples', label: 'Samples', href: '/samples', icon: TestTubes },
    { key: 'results', label: 'Results', href: '/results', icon: Microscope },
    { key: 'reports', label: 'Reports', href: '/reports', icon: FileText },
    { key: 'billing', label: 'Billing', href: '/billing', icon: CreditCard },
    { key: 'inventory', label: 'Inventory', href: '/inventory', icon: Boxes },
    { key: 'catalog', label: 'Catalog', href: '/catalog', icon: FlaskConical },
    { key: 'settings', label: 'Settings', href: '/settings', icon: Settings },
];
