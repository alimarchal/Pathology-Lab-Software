import type { stgEn } from './stg.en';

/** The settings area (Urdu). Merged late into ur.ts so these names win. */
export const stgUr: Record<keyof typeof stgEn, string> = {
    'ad.settings.g.lab': 'لیب', 'ad.settings.g.people': 'لوگ اور رسائی', 'ad.settings.g.catalog': 'ٹیسٹ اور قیمتیں', 'ad.settings.g.reports': 'نتائج اور رپورٹیں',
    'ad.settings.g.counter': 'کاؤنٹر اور سیمپل', 'ad.settings.g.messages': 'پیغامات', 'ad.settings.g.data': 'ڈیٹا اور ریکارڈ', 'ad.settings.g.mine': 'صرف آپ کے لیے',
    'ad.settings.i.masters': 'فہرستیں', 'ad.settings.d.masters': 'ریفر کرنے والے، شعبے، یونٹ اور دوسری فہرستیں',
    'ad.settings.i.workflow': 'شعبوں کے اصول', 'ad.cat.workflow': 'شعبوں کے اصول', 'ad.settings.d.signoff': 'پیتھالوجسٹ رینج اور ٹیمپلیٹ کی توثیق کرتا ہے',
    'ad.settings.d.appointments': 'مریض کب اور کہاں بکنگ کر سکتے ہیں',
    'ad.settings.d.branches': 'برانچ کھولیں یا بند کریں، نمبر اور قیمتیں', 'ad.settings.d.plan': 'پلان کی حد اور شامل حصے',
    'ad.settings.d.branding': 'لوگو، رنگ اور دستخط، ساتھ نمونہ', 'ad.settings.d.report_extras': 'پچھلے نتائج، گراف، مریض کی رائے',
    'ad.settings.d.insurance': 'انشورنس کی بلنگ اور کلیم', 'ad.settings.d.integrations': 'واٹس ایپ پر رپورٹ اور پیغام بھیجیں', 'ad.settings.d.sms': 'بھیجنے والے کا نام اور پیغام کا متن',
    'ad.settings.d.features': 'پروگرام کے حصے چالو یا بند کریں', 'ad.settings.d.ai': 'چالو یا بند، زبان اور بجٹ', 'ad.settings.d.import': 'مریض، ڈاکٹر، بقایا اور پرانی رپورٹیں',
    'ad.settings.d.backups': 'آخری بیک اپ، نیا بنائیں، ڈاؤن لوڈ کریں', 'ad.settings.d.audit': 'کس نے کیا بدلا اور کب',
    'ad.settings.i.mine': 'میری سیٹنگز', 'ad.settings.d.mine': 'آپ کا پاس ورڈ، زبان اور اطلاعات',
    'st.pages': 'سیٹنگز کے صفحے', 'st.more': '{n} مزید',
    'st.leave': 'محفوظ کیے بغیر جائیں؟', 'st.leaveHint': 'اس صفحے کی تبدیلیاں ختم ہو جائیں گی۔', 'st.leaveGo': 'چھوڑ دیں', 'st.leaveStay': 'یہیں رہیں',
};
