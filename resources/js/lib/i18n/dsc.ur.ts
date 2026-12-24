import type { dscEn } from './dsc.en';

/** Kinds of discount, Settings > Discounts, and Money > Dues (Urdu). Merged into ur.ts. */
export const dscUr: Record<keyof typeof dscEn, string> = {
    'dsc.type': 'رعایت کی قسم', 'dsc.other': 'دیگر', 'dsc.upTo': 'زیادہ سے زیادہ {pct}%', 'dsc.free': 'مفت', 'dsc.note': 'نوٹ', 'dsc.overType': '{name}: زیادہ سے زیادہ {pct}%۔',
    'dsc.limitAmount': 'منظوری کے بغیر آپ کی حد: {pct}% اور {amount}', 'dsc.asks': 'آپ کی حد سے زیادہ: پہلے منظوری دینے والے کے پاس جائے گی۔',
    'dsc.give': 'رعایت دیں', 'dsc.giveDesc': 'ابھی واجب الادا: {amount}', 'dsc.given': 'رعایت دے دی گئی', 'dsc.sent': 'منظوری کے لیے بھیج دیا گیا',
    'cn.reason.discount_type_limit': 'یہ اس قسم کی رعایت کی حد سے زیادہ ہے۔', 'cn.reason.discount_type_unknown': 'یہ رعایت اب نہیں دی جاتی۔',
    'cn.reason.no_phone': 'اس مریض کا فون نمبر درج نہیں۔', 'cn.reason.nothing_due': 'اس مریض پر کچھ بقایا نہیں۔',
    'ad.settings.i.discounts': 'رعایتیں', 'ad.settings.d.discounts': 'رعایت کی قسمیں، مفت، اور کون کتنی دے سکتا ہے',
    'dsc.set.types': 'رعایت کی قسمیں', 'dsc.set.typesHelp': 'کاؤنٹر پر انہی میں سے چنا جاتا ہے۔ کسی قسم کی حد سے زیادہ کوئی نہیں دے سکتا۔',
    'dsc.set.name': 'نام', 'dsc.set.nameUr': 'اردو نام', 'dsc.set.usual': 'عام طور پر %', 'dsc.set.usualAmount': 'عام رقم', 'dsc.set.max': 'زیادہ سے زیادہ %', 'dsc.set.on': 'فعال',
    'dsc.set.add': 'نئی قسم', 'dsc.set.remove': '{name} ہٹائیں', 'dsc.set.limits': 'کون کتنی رعایت دے سکتا ہے', 'dsc.set.limitsHelp': 'اس حد سے زیادہ رعایت منظوری ملنے تک رکی رہتی ہے۔',
    'dsc.set.pct': 'زیادہ سے زیادہ %', 'dsc.set.amount': 'اور زیادہ سے زیادہ رقم', 'dsc.set.noAmount': 'کوئی حد نہیں', 'dsc.set.approver': 'خود منظوری دیتے ہیں: کوئی حد نہیں',
    'dsc.set.person': 'کسی ایک شخص کی الگ حد: صارفین میں اس شخص کو کھولیں، رعایت کی حد۔',
    'nav.i.dues': 'بقایا وصولی', 'nav.i.money_approvals': 'رعایت کی منظوری', 'due.title': 'بقایا وصولی', 'due.total': 'کل بقایا', 'due.overdue': 'تاریخ گزر گئی', 'due.promised': 'بعد کا وعدہ', 'due.broken': 'وعدہ پورا نہیں ہوا', 'due.patients': '{n} مریض',
    'due.view': 'دکھائیں', 'due.v.collect': 'وصول کرنا ہے', 'due.v.overdue': 'تاریخ گزر گئی', 'due.v.promised': 'وعدہ ہے', 'due.v.broken': 'وعدہ ٹوٹا',
    'due.search': 'مریض کا نام یا نمبر', 'due.phone': 'فون', 'due.invoices': 'انوائسز', 'due.since': 'ادائیگی کی تاریخ', 'due.promise': 'کب دیں گے', 'due.reminded': 'یاد دہانی', 'due.balance': 'بقایا',
    'due.empty': 'یہاں کسی پر کچھ بقایا نہیں', 'due.collect': 'رقم وصول کریں', 'due.collectTitle': '{name} سے وصولی', 'due.oldest': 'سب سے پرانا انوائس پہلے ادا ہوتا ہے؛ ہر انوائس کی الگ رسید بنتی ہے۔',
    'due.followUp': 'وعدہ یا نوٹ', 'due.remind': 'WhatsApp پر یاد دہانی', 'due.remindSent': 'یاد دہانی بھیج دی گئی', 'due.remindOpen': 'WhatsApp کھل رہا ہے، پیغام تیار ہے',
    'due.when': 'کب ادا کریں گے', 'due.history': 'اب تک کیا ہوا', 'due.k.promise': 'وعدہ', 'due.k.reminder': 'یاد دہانی', 'due.k.note': 'نوٹ', 'due.noHistory': 'ابھی کچھ نہیں', 'due.saved': 'محفوظ ہو گیا',
    'pl.title': 'مریض کا آن لائن لاگ اِن', 'pl.create': 'لاگ اِن بنائیں', 'pl.newPassword': 'نیا پاس ورڈ دیں', 'pl.none': 'اس مریض کا ابھی آن لائن لاگ اِن نہیں۔ پہلی رپورٹ کے ساتھ خود بن جاتا ہے، یا ابھی بنا لیں۔',
    'pl.hint': 'مریض پاس ورڈ بھول گیا؟ نیا دے دیں۔ پرانا بند ہو جائے گا اور مریض لاگ آؤٹ ہو جائے گا۔', 'pl.tell': 'یہ مریض کو بتا دیں یا لکھ دیں۔ دوبارہ یہاں نظر نہیں آئے گا۔',
    'pl.login': 'یوزر نیم', 'pl.password': 'پاس ورڈ', 'pl.locked': 'غلط کوششوں کے بعد بند', 'pl.unlock': 'کھولیں', 'pl.active': 'مریض لاگ اِن کر سکتا ہے',
};
