import {
    Bell, Building2, CalendarCheck, CircleUser, ClipboardCheck, Cpu, DatabaseBackup, FileInput, FilePlus2, FileText, FlaskConical, GitBranch, History, IdCard, KeyRound, ListTree, MessageCircle, MessageSquareText,
    Package, Paintbrush, Percent, Printer, Settings, ShieldCheck, ShieldPlus, Sparkles, Stamp, Star, Tags, TestTubes, ToggleRight, Type, Upload, Users, type LucideIcon,
} from 'lucide-react';

/** One icon per settings page: the same one on the hub, in search and in the section list. */
const ICONS: Record<string, LucideIcon> = {
    general: Settings, branches: Building2, plan: IdCard, masters: ListTree, instruments: Cpu, features: ToggleRight,
    users: Users, roles: ShieldCheck,
    tests: FlaskConical, packages: Package, price_lists: Tags, narrative: FileText, workflow: GitBranch, review: ClipboardCheck, range_import: FileInput, signoff: Stamp,
    results: Stamp, branding: Paintbrush, report_extras: FilePlus2, printing: Printer, urdu_font: Type, ai: Sparkles,
    discounts: Percent, sample_numbering: TestTubes, appointments: CalendarCheck, insurance: ShieldPlus,
    integrations: MessageCircle, sms: MessageSquareText, feedback: Star,
    import: Upload, backups: DatabaseBackup, audit: History,
    mine: CircleUser, 'mine.password': KeyRound, 'mine.notify': Bell,
};

export const settingsIcon = (key: string): LucideIcon => ICONS[key] ?? Settings;
