import { en } from '@/lib/i18n/en';
import { ur } from '@/lib/i18n/ur';
import type { MessageKey } from '@/lib/i18n';

export interface HubGroup { key: string; items: Array<{ key: string; href: string }> }

/** One line of the settings hub: a page, or a single setting inside a page. */
export interface SettingsEntry {
    id: string;
    href: string;
    label: MessageKey;
    help: MessageKey | null;
    /** The page it belongs to, or the section for a page. Shown under a search hit. */
    parent: MessageKey;
    /** Page whose icon it carries. */
    page: string;
    /** A part big enough to be linked on the hub under its page. */
    link: boolean;
    /** What the search looks at: both languages plus the words people use. */
    text: string;
}

/** Words people type for a page that its own name does not contain (English, Urdu, Roman Urdu). */
const KEYWORDS: Record<string, string> = {
    general: 'company setup preferences لیب ترتیب tarteebat umoomi',
    results: 'approve verify signature sign release auto finalize منظوری دستخط manzoori dastakhat',
    discounts: 'discount free waiver limit staff needy concession رعایت مفت ڈسکاؤنٹ حد riayat muft hadd',
    printing: 'paper receipt printer label پرنٹر رسید کاغذ لیبل kaghaz raseed',
    tests: 'catalog parameter unit reference range formula price ٹیسٹ حدود یونٹ',
    review: 'range check pathologist حدود جائزہ', packages: 'bundle panel health checkup پیکیج', price_lists: 'rate discount corporate prices قیمت ریٹ qeemat',
    range_import: 'csv excel ranges upload امپورٹ', signoff: 'clinical review pathologist block approval منظوری', narrative: 'x-ray ultrasound template histopathology ایکسرے الٹراساؤنڈ',
    workflow: 'department steps verify approve critical call شعبہ مراحل shoba', masters: 'dropdown select options doctor corporate ڈاکٹر سینٹر فہرست fehrist',
    instruments: 'analyzer machine lis astm hl7 connect مشین اینالائزر mashin', appointments: 'booking hours holiday slots home visit اوقات چھٹی بکنگ auqat chutti', insurance: 'panel insurer claim tpa انشورنس کلیم',
    branding: 'logo letterhead stamp report design لوگو لیٹر ہیڈ dastakhat', report_extras: 'previous results history smart report پچھلا',
    feedback: 'rating stars patient opinion رائے raye', users: 'staff login account password employee عملہ لاگ ان پاس ورڈ amla mulazim', roles: 'permission access rights اجازت رسائی ijazat ikhtiyar',
    branches: 'location collection city close برانچ شہر shakh shehar', plan: 'subscription limits modules license پلان', audit: 'history log who changed activity تاریخ تبدیلی tabdeeli',
    ai: 'assistant model key gemini claude openai مصنوعی ذہانت', backups: 'restore download copy passphrase بیک اپ', import: 'old system csv migrate patients opening balance پرانا سسٹم purana',
    features: 'switch on off modules خصوصیات بند', integrations: 'whatsapp meta cloud api webhook واٹس ایپ', sms: 'gateway message text ایس ایم ایس پیغام paigham',
    urdu_font: 'nastaliq naskh typeface نستعلیق فونٹ',
};

type Part = [label: MessageKey, at: string, words?: string, options?: { link?: true; perm?: string }];
const LINK = { link: true } as const;

/** What is inside each page. `at` is added to the page's address (`#row`, `?tab=x`); a full address stands alone. */
const PARTS: Record<string, Part[]> = {
    general: [
        ['st.gen.profile', '#profile', 'company', LINK], ['st.gen.counter', '#counter', '', LINK], ['st.gen.portal', '#portal', 'patient login مریض', LINK],
        ['st.gen.name', '#name', 'naam'], ['st.gen.legal_name', '#legal_name'], ['st.gen.phone', '#phone', 'number contact فون'], ['st.gen.email', '#email'], ['st.gen.address', '#address', 'pata پتہ'],
        ['st.gen.city', '#city', 'shehar'], ['st.gen.ntn', '#ntn', 'tax fbr'], ['st.gen.region', '#region', 'pkr currency timezone rupees'],
        ['st.gen.edit_hours', '#edit_hours', 'change order time'], ['st.gen.max_open_hours', '#max_open_hours', 'cashier drawer'], ['st.gen.home_collection_charge', '#home_collection_charge', 'home visit fee ghar'],
        ['st.gen.require_sample_collected', '#require_sample_collected', 'phlebotomist'], ['st.gen.portal_auto_issue', '#portal_auto_issue', 'password account'],
        ['st.gen.invoice_portal_credentials', '#invoice_portal_credentials', 'password receipt'], ['st.gen.print_portal_credentials', '#print_portal_credentials', 'password'], ['st.gen.force_password_change', '#force_password_change'],
    ],
    branches: [['ad.acc.prefix', '', 'order number invoice number نمبر']],
    masters: [
        ['ad.m.referrers', '/masters/referrers', 'doctor referring ڈاکٹر', { link: true, perm: 'referrers.view' }], ['ad.m.departments', '/masters/departments', 'section شعبہ', LINK], ['ad.m.sampleTypes', '/masters/sample-types', 'blood urine tube خون', LINK],
        ['ad.m.centres', '/masters/collection-centres', '', { link: true, perm: 'collection_centres.view' }], ['ad.m.corporate', '/masters/corporate-clients', 'company panel', { link: true, perm: 'corporate_clients.view' }], ['ad.m.rejection', '/masters/rejection-reasons', 'reject', LINK],
        ['ad.m.units', '/masters/units', 'mg dl', LINK], ['ad.m.containers', '/masters/containers', 'tube vial edta', LINK], ['ad.m.methods', '/masters/methods', '', LINK], ['ad.m.categories', '/masters/categories', '', { link: true, perm: 'tests.view' }],
    ],
    features: [['ft.f.coupons', '#coupons'], ['ft.f.transfers', '#transfers'], ['ft.f.imaging', '#imaging', 'x-ray'], ['ft.f.referrers', '#referrers', 'doctor'], ['ft.f.ranges_import', '#ranges_import']],
    users: [['ad.acc.discountLimit', '', 'maximum concession رعایت'], ['ad.acc.cashRule', '', 'drawer counter نقد'], ['ad.acc.reset', '', 'forgot login بھول']],
    roles: [['ad.acc.landing', '', 'first screen home پہلی سکرین']],
    results: [
        ['st.app.rules', '#rules', 'approve', LINK], ['st.app.places', '#places', 'dastakhat how many', LINK],
        ['st.app.one_step_approval', '#one_step_approval'], ['st.app.verifier_can_approve', '#verifier_can_approve'], ['st.app.allow_self_verification', '#allow_self_verification', 'one person lab'],
        ['st.app.allow_self_approval', '#allow_self_approval', 'one person lab'], ['st.app.digital', '#digital', 'dastakhat'],
    ],
    branding: [
        ['ad.br.templates', '?tab=templates', 'layout design', { link: true, perm: 'branding.view' }], ['ad.br.header', '?tab=header', 'logo letterhead لوگو', { link: true, perm: 'branding.view' }], ['ad.br.footer', '?tab=footer', '', { link: true, perm: 'branding.view' }],
        ['mc.br.colours', '?tab=colours', 'color rang رنگ', { perm: 'branding.view' }], ['ad.br.tabSignatures', '?tab=signatures', 'stamp دستخط', LINK], ['mc.br.paper', '?tab=paper', 'margin a4 a5', { perm: 'branding.view' }],
    ],
    report_extras: [
        ['rx.prev', '#previous_results', 'previous last history پچھلا'], ['rx.graph', '#previous_graph', 'trend chart گراف'], ['rx.chart', '#result_chart', 'graph sugar hba1c شوگر گراف'], ['rx.bar', '#range_bar'], ['rx.trend', '#trend_chart', 'chart graph گراف'],
        ['rx.smart', '#smart_page', 'explain simple'], ['rx.feedback', '#feedback', 'rating stars رائے'],
        ['rx.ai', '#print_ai', 'مصنوعی', { perm: 'ai.configure' }], ['rx.aiLang', '#ai_language', 'urdu english زبان', { perm: 'ai.configure' }], ['rx.aiWarn', '#ai_warning', 'doctor disclaimer', { perm: 'ai.configure' }],
    ],
    printing: [
        ['st.pr.format', '#format', 'a4 a5 thermal paper size کاغذ'], ['st.pr.orientation', '#orientation', 'portrait landscape'], ['st.pr.thermal_width', '#thermal_width', '58mm 80mm roll'], ['st.pr.colour', '#colour', 'black white mono color'],
        ['st.pr.samples', '#samples', 'barcode tube'], ['st.pr.unreviewed', '#unreviewed'], ['st.pr.source', '#source', 'footnote'],
    ],
    urdu_font: [['uf.enabled', '#enabled'], ['uf.company', '#font'], ['uf.printFont', '#print_font', 'report pdf'], ['uf.printSpacing', '#print_spacing', 'line height']],
    ai: [['ai.settings.on', '#enabled', 'switch'], ['ai.settings.language', '#language', 'urdu english زبان'], ['ai.settings.budget', '#budget', 'cost limit dollar'], ['ai.settings.models', '#models', 'gemini claude openai']],
    discounts: [['dsc.set.types', '#types', 'staff needy free'], ['dsc.set.limits', '#limits', 'maximum percent role hadd']],
    sample_numbering: [['sno.mode', '#mode', 'barcode scan automatic'], ['sno.format', '#format', 'prefix barcode'], ['sno.typePrefix', '#type_prefix'], ['sno.reset', '#reset', 'yearly daily'], ['sno.next', '#next']],
    appointments: [['apt.set.hours', '?tab=hours', 'open close time اوقات', LINK], ['apt.set.resources', '?tab=resources', 'home visit route scanner', LINK], ['apt.set.closed', '?tab=closed', 'holiday off chutti چھٹی', LINK], ['apt.set.online', '?tab=online', 'website public link reminder', LINK]],
    insurance: [['ins.settings.defaults', '#defaults', 'claim days'], ['ins.settings.alertDays', '#alert_days'], ['ins.settings.preDays', '#preauth_validity_days'], ['ins.settings.winDays', '#submission_window_days']],
    integrations: [['ig.tab.auto', '?tab=auto', 'report send release بھیجنا bhejna', LINK], ['ig.tab.templates', '?tab=templates', 'message wording پیغام', LINK], ['ig.tab.messages', '?tab=messages', 'delivery failed sent', LINK]],
    sms: [['sm.tab.texts', '?tab=texts', 'sms wording پیغام', LINK], ['sm.tab.optouts', '?tab=optouts', 'stop block number', LINK], ['sm.tab.log', '?tab=log', 'sent failed', LINK]],
};

/** The signed-in person's own settings: no permission needed. */
const MINE = '/account/settings';
const PERSONAL: Part[] = [
    ['ms.language', '#language', 'urdu english اردو zaban', LINK], ['ms.password', '#password', 'my login change badlen', LINK], ['ms.g.notify', '#notifications', 'alert bell email', LINK], ['ms.theme', '#theme', 'dark light mode colour', LINK],
    ['ms.twoFactor', '#two_factor', '2fa authenticator security'], ['ms.sessions', '#sessions', 'devices signed in logout'], ['ms.defaultBranch', '#default_branch', 'my branch'], ['ms.shortcuts', '#shortcuts', 'keyboard hotkey'],
];

const both = (...keys: Array<MessageKey | null>): string => keys.map((k) => (k && k in en ? `${en[k]} ${ur[k]}` : '')).join(' ');
const has = (key: string): key is MessageKey => key in en;

/** Lower case, without accents and vowel marks; Arabic/Urdu look-alike letters are made equal. */
export const normalizeSearch = (s: string): string =>
    s.toLocaleLowerCase().normalize('NFKD').replace(/\p{M}/gu, '').replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[ہة]/g, 'ه').replace(/\s+/g, ' ').trim();

function pageEntry(key: string, href: string, group: string, words: string): SettingsEntry {
    const label = `ad.settings.i.${key}` as MessageKey;
    const help = `ad.settings.d.${key}`;
    const parent = `ad.settings.g.${group}` as MessageKey;
    return { id: key, href, label, help: has(help) ? help : null, parent, page: key, link: false, text: normalizeSearch(`${both(label, has(help) ? help : null, parent)} ${key.replace(/_/g, ' ')} ${words}`) };
}

const partEntry = (page: string, href: string, parent: MessageKey, [label, at, words = '', options]: Part): SettingsEntry =>
    ({ id: `${page}:${label}`, href: at.startsWith('/') ? at : `${href}${at}`, label, help: null, parent, page, link: options?.link === true, text: normalizeSearch(`${both(label, parent)} ${words}`) });

export interface SettingsSection { key: string; pages: Array<{ entry: SettingsEntry; parts: SettingsEntry[] }> }

/** Sections with their pages and what is inside them, built from the groups the server allowed, plus the person's own settings. */
export function settingsSections(groups: ReadonlyArray<HubGroup>, can: (perm: string) => boolean): SettingsSection[] {
    const page = (key: string, href: string, group: string, words: string, parts: Part[]) => {
        const entry = pageEntry(key, href, group, words);
        return { entry, parts: parts.filter((p) => !p[3]?.perm || can(p[3].perm)).map((p) => partEntry(key, href, entry.label, p)) };
    };
    return [
        ...groups.map((g) => ({ key: g.key, pages: g.items.map((i) => page(i.key, i.href, g.key, KEYWORDS[i.key] ?? '', PARTS[i.key] ?? [])) })),
        { key: 'mine', pages: [page('mine', MINE, 'mine', 'my account profile میرا اکاؤنٹ', PERSONAL)] },
    ];
}

/** The words of a search; "discounts" also finds "discount". */
const searchTerms = (query: string): string[] => normalizeSearch(query).split(' ').filter(Boolean).map((w) => (w.length > 3 ? w.replace(/s$/, '') : w));

/** Every word must occur. First names that begin with the search, then names that contain it, then the rest; a page comes before its parts. */
export function searchSettings(sections: ReadonlyArray<SettingsSection>, query: string): SettingsEntry[] {
    const terms = searchTerms(query);
    const first = terms[0];
    if (first === undefined) return [];
    const starts = (key: MessageKey) => [en[key], ur[key]].some((n) => normalizeSearch(n).startsWith(first));
    const rank = (e: SettingsEntry) => {
        const name = normalizeSearch(both(e.label));
        return (terms.every((w) => name.includes(w)) ? (starts(e.label) ? 0 : 2) : 4) + (e.id === e.page ? 0 : 1);
    };
    return sections.flatMap((s) => s.pages.flatMap((p) => [p.entry, ...p.parts])).filter((e) => terms.every((w) => e.text.includes(w))).sort((a, b) => rank(a) - rank(b));
}
