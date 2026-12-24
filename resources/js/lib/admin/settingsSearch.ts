import { en } from '@/lib/i18n/en';
import { ur } from '@/lib/i18n/ur';
import type { MessageKey } from '@/lib/i18n';

export interface HubGroup { key: string; items: Array<{ key: string; href: string }> }

/** One line of the settings hub: a page, or (search only) something people look for that lives inside a page. */
export interface SettingsEntry {
    id: string;
    href: string;
    /** Text keys; the first one that exists is used, the plain name when none does. */
    label: string[];
    help: string[];
    name: string;
    /** Where it lives, shown under a search hit. */
    parent: string[];
    /** What the search looks at: both languages plus the words people use. */
    text: string;
}

/** Words people type for a page that its own name does not contain. */
const KEYWORDS: Record<string, string> = {
    general: 'company lab name address phone ntn timezone currency language invoice due payment لیب نام پتہ فون زبان',
    results: 'approve verify signature sign release unpaid auto finalize منظوری دستخط',
    printing: 'paper a4 a5 thermal receipt printer barcode label margin copies پرنٹر رسید کاغذ لیبل',
    tests: 'catalog parameter unit reference range formula price ٹیسٹ حدود یونٹ',
    review: 'range check pathologist حدود جائزہ', packages: 'bundle panel health checkup پیکیج', price_lists: 'rate discount corporate prices قیمت ریٹ',
    range_import: 'csv excel ranges upload امپورٹ', signoff: 'clinical review pathologist block approval منظوری', narrative: 'x-ray ultrasound template histopathology ایکسرے الٹراساؤنڈ',
    workflow: 'department steps verify approve شعبہ مراحل', masters: 'referrer doctor centre corporate department unit container sample type ڈاکٹر سینٹر فہرست',
    instruments: 'analyzer machine lis astm hl7 connect مشین اینالائزر', appointments: 'booking hours holiday slots home visit route اوقات چھٹی بکنگ', insurance: 'panel insurer claim tpa انشورنس کلیم',
    branding: 'logo letterhead header footer colour font signature stamp report design لوگو لیٹر ہیڈ دستخط', report_extras: 'previous results history range bar trend chart smart report feedback گراف',
    feedback: 'rating stars patient opinion رائے', users: 'staff login account password reset employee عملہ لاگ ان پاس ورڈ', roles: 'permission access rights اجازت رسائی',
    branches: 'location collection city close برانچ شہر', plan: 'subscription limits modules license پلان', audit: 'history log who changed activity تاریخ تبدیلی',
    ai: 'assistant model key gemini claude openai مصنوعی ذہانت', backups: 'restore download copy passphrase بیک اپ', import: 'old system csv migrate patients opening balance پرانا سسٹم',
    features: 'switch on off modules coupons transfers imaging خصوصیات بند', integrations: 'whatsapp meta cloud api auto send webhook واٹس ایپ', sms: 'gateway message text opt out ایس ایم ایس پیغام',
    urdu_font: 'nastaliq naskh typeface نستعلیق فونٹ',
};

/** Things that live inside a page: found only when the page itself is on the person's hub. */
const PARTS: Array<[parent: string, label: MessageKey, href: string, words: string]> = [
    ['users', 'ad.acc.discountLimit', '/access/users', 'maximum concession رعایت'],
    ['users', 'ad.acc.cashRule', '/access/users', 'drawer counter نقد'],
    ['users', 'ad.acc.reset', '/access/users', 'forgot login بھول'],
    ['branches', 'ad.acc.prefix', '/access/branches', 'order number invoice number نمبر'],
    ['roles', 'ad.acc.landing', '/access/roles', 'first screen home پہلی سکرین'],
    ['integrations', 'ig.tab.auto', '/settings/integrations', 'report send release بھیجنا'],
    ['integrations', 'ig.tab.templates', '/settings/integrations', 'message wording پیغام'],
    ['integrations', 'ig.tab.messages', '/settings/integrations', 'delivery failed sent'],
    ['sms', 'sm.tab.texts', '/settings/integrations/sms', 'sms wording پیغام'],
    ['sms', 'sm.tab.optouts', '/settings/integrations/sms', 'stop block number'],
    ['features', 'ft.f.coupons', '/settings/features', ''],
    ['features', 'ft.f.transfers', '/settings/features', ''],
    ['features', 'ft.f.imaging', '/settings/features', ''],
    ['features', 'ft.f.referrers', '/settings/features', ''],
    ['report_extras', 'rx.prev', '/settings/report-extras', 'previous last result history graph trend پچھلا نتیجہ گراف'],
    ['report_extras', 'rx.trend', '/settings/report-extras', ''],
    ['report_extras', 'rx.bar', '/settings/report-extras', ''],
    ['report_extras', 'rx.feedback', '/settings/report-extras', ''],
];

/** The signed-in person's own settings: no permission needed. */
const PERSONAL: Array<[label: MessageKey, words: string]> = [
    ['ms.password', 'my login change'], ['ms.twoFactor', '2fa authenticator security'], ['ms.sessions', 'devices signed in logout'], ['ms.theme', 'dark light mode colour'],
    ['ms.language', 'urdu english اردو'], ['ms.g.notify', 'alert bell email'], ['ms.defaultBranch', 'my branch'], ['ms.shortcuts', 'keyboard hotkey'],
];

const both = (keys: string[]): string => keys.map((k) => (k in en ? `${en[k as MessageKey]} ${ur[k as MessageKey]}` : '')).join(' ');

/** Lower case, without accents and vowel marks; Arabic/Urdu look-alike letters are made equal. */
export const normalizeSearch = (s: string): string =>
    s.toLocaleLowerCase().normalize('NFKD').replace(/\p{M}/gu, '').replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[ہة]/g, 'ه').replace(/\s+/g, ' ').trim();

const labelKeys = (key: string): string[] => [`ad.settings.i.${key}`, `nav.s.${key}`];

export function pageEntry(item: { key: string; href: string }, group: string): SettingsEntry {
    const label = labelKeys(item.key);
    const help = [`ad.settings.d.${item.key}`];
    const parent = [`ad.settings.g.${group}`];
    return { id: item.key, href: item.href, label, help, name: item.key, parent, text: normalizeSearch(`${both([...label, ...help, ...parent])} ${item.key.replace(/_/g, ' ')} ${KEYWORDS[item.key] ?? ''}`) };
}

/** Everything the search can find, built from the groups the server allowed. */
export function searchIndex(groups: ReadonlyArray<HubGroup>): SettingsEntry[] {
    const pages = groups.flatMap((g) => g.items.map((i) => pageEntry(i, g.key)));
    const allowed = new Set(pages.map((p) => p.id));
    const parts = PARTS.filter(([parent]) => allowed.has(parent)).map(([parent, label, href, words]): SettingsEntry => ({ id: `${parent}:${label}`, href, label: [label], help: [], name: label, parent: labelKeys(parent), text: normalizeSearch(`${both([label])} ${words}`) }));
    const personal = PERSONAL.map(([label, words]): SettingsEntry => ({ id: label, href: '/account/settings', label: [label], help: [], name: label, parent: ['st.mine'], text: normalizeSearch(`${both([label])} ${words}`) }));
    return [...pages, ...parts, ...personal];
}

/** Every word must occur; hits in the name come first. */
export function searchSettings(entries: ReadonlyArray<SettingsEntry>, query: string): SettingsEntry[] {
    const terms = normalizeSearch(query).split(' ').filter(Boolean);
    if (terms.length === 0) return [];
    const rank = (e: SettingsEntry) => { const name = normalizeSearch(both(e.label)); return terms.every((w) => name.includes(w)) ? 0 : 1; };
    return entries.filter((e) => terms.every((w) => e.text.includes(w))).sort((a, b) => rank(a) - rank(b));
}
