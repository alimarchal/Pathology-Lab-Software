/**
 * The pictures of the guide. `go` opens the screen (p = Playwright page, h = helpers of shoot.mjs) with the app in English; nothing is saved, see
 * shoot.mjs. `marks` are the numbered places: `t` finds the place (never by a translated word), `en` / `ur` explain it; {{key}} = label of the app.
 */
const by = (id) => `[data-testid="${id}"]`;

export const SHOTS = [
    { id: 'settings', user: 'owner', height: 900, path: '/settings', marks: [
        { t: `${by('settings-search')}, ${by('settings-hub')} input`, en: 'Search any setting, in English or Urdu', ur: 'کوئی بھی ترتیب تلاش کریں، اردو یا انگریزی میں' },
        { t: `main a[href="/settings/general"]`, en: 'Lab name, phone and address', ur: 'لیب کا نام، فون اور پتہ' },
        { t: `main a[href="/access/users"]`, en: 'People and their logins', ur: 'عملہ اور ان کے لاگ اِن' },
        { t: `main a[href="/catalog"]`, en: 'Tests and normal ranges', ur: 'ٹیسٹ اور نارمل رینج' },
    ] },
    { id: 'approval', user: 'owner', path: '/settings/approval', marks: [
        { t: 'main [role=switch] >> nth=0', en: 'Verify and approve in one step', ur: 'تصدیق اور منظوری ایک ساتھ' },
        { t: 'main [role=switch] >> nth=2', en: 'The person who typed may verify', ur: 'لکھنے والا خود تصدیق کر سکے' },
        { t: 'main [role=switch] >> nth=3', en: 'The person who typed may approve', ur: 'لکھنے والا خود منظور کر سکے' },
    ] },
    { id: 'dashboard', user: 'owner', path: '/dashboard', marks: [
        { t: by('branch-switcher'), en: 'Lab and branch: click to change the branch', ur: 'لیب اور برانچ: برانچ بدلنے کے لیے کلک کریں' },
        { t: by('global-search'), en: 'Find a patient or a page', ur: 'مریض یا صفحہ تلاش کریں' },
        { t: by('help-button'), en: 'This help', ur: 'یہ مدد' },
        { t: by('language-toggle'), en: 'English or Urdu', ur: 'اردو یا انگریزی' },
        { t: `${by('dash-tiles')} a >> nth=2`, en: 'Click a number to open its list', ur: 'رقم یا نمبر پر کلک کرنے سے اس کی فہرست کھلتی ہے' },
    ] },
    { id: 'patient', user: 'reception', go: (p, h) => h.patient('Bilal Ahmad'), marks: [
        { t: 'main a[href^="/orders/create"]', en: 'A new order for this patient', ur: 'اس مریض کا نیا آرڈر' },
        { t: 'main [role=tab] >> nth=2', en: 'The family on the same phone', ur: 'اسی فون پر خاندان' },
        { t: by('balance-due'), en: 'What the patient still owes', ur: 'مریض کے ذمے باقی رقم' },
        { t: by('timeline'), en: 'All visits, newest first', ur: 'سارے وزٹ، نئے سب سے اوپر' },
    ] },
    { id: 'order', user: 'reception', height: 1220, go: (p, h) => h.basket(['CBC', 'LFT']), marks: [
        { t: 'main input[role=combobox], main input[type=search]', en: 'Type a test and press Enter', ur: 'ٹیسٹ لکھیں اور Enter دبائیں' },
        { t: `${by('basket')} li`, en: 'The chosen tests; the cross removes one', ur: 'چنے ہوئے ٹیسٹ؛ کراس سے ہٹتا ہے' },
        { t: `${by('order-summary')} button[aria-expanded]:has(svg)`, en: 'Coupon or discount', ur: 'کوپن یا رعایت' },
        { t: by('pay-amount'), en: 'What the patient pays now', ur: 'مریض ابھی کتنا دے رہا ہے' },
        { t: by('pay-later'), en: 'Pay later: the amount stays due', ur: 'بعد میں: رقم بقایا رہے گی' },
        { t: by('confirm-order'), en: 'Finish the order', ur: 'آرڈر مکمل کریں' },
    ] },
    { id: 'discount', user: 'reception', height: 1420, go: async (p, h) => { await h.basket(['CBC', 'LFT']); await h.openDiscount(); }, marks: [
        { t: `${by('discount-fields')} [role=group]`, en: 'Kinds of discount; the usual size is filled in', ur: 'رعایت کی قسمیں؛ مقررہ رعایت خود لکھی آتی ہے' },
        { t: by('disc-value'), en: 'Percent or amount; you can lower it', ur: 'فیصد یا رقم؛ کم کی جا سکتی ہے' },
        { t: `${by('discount-fields')} > p`, en: 'Your own limit without approval', ur: 'منظوری کے بغیر آپ کی حد' },
        { t: by('grand-total'), en: 'The new total', ur: 'نئی کل رقم' },
    ] },
    { id: 'calendar', user: 'reception', path: '/appointments/calendar', marks: [
        { t: `${by('app-header')} button[aria-keyshortcuts*="Alt"], ${by('quick-book')}`, en: 'Book from any page', ur: 'کسی بھی صفحے سے بک کریں' },
        { t: by('cal-booking'), en: 'A booking: click to open it', ur: 'ایک بکنگ: کھولنے کے لیے کلک کریں' },
        { t: `${by('week-free')} >> nth=3`, en: 'Free time', ur: 'خالی وقت' },
    ] },
    { id: 'invoice', user: 'reception', go: (p, h) => h.dueInvoice(), marks: [
        { t: by('take-payment'), en: 'Take the rest', ur: 'باقی رقم لیں' },
        { t: by('payments'), en: 'What was paid, with its receipt', ur: 'جو ادا ہوا، رسید کے ساتھ' },
        { t: `main button[aria-haspopup="menu"], main ${by('row-actions')}`, en: 'Receipt, labels, discount, waiver', ur: 'رسید، لیبل، رعایت، معافی' },
    ] },
    { id: 'dues', user: 'reception', path: '/billing/dues', marks: [
        { t: by('due-overdue'), en: 'Late: click to see only these', ur: 'دیر والے: صرف یہی دیکھنے کے لیے کلک کریں' },
        { t: 'main input[type=search]', en: 'Search a patient', ur: 'مریض تلاش کریں' },
        { t: `${by('list-body')} tr:has(td), main tbody tr`, en: 'Click a line to take the payment', ur: 'رقم لینے کے لیے سطر پر کلک کریں' },
        { t: `main tbody tr ${by('row-actions')}, main tbody tr button[aria-haspopup]`, en: 'Promise, note or reminder', ur: 'وعدہ، نوٹ یا یاد دہانی' },
    ] },
    { id: 'shifts', user: 'owner', path: '/billing/shifts', marks: [
        { t: `${by('close-shift')}, ${by('open-shift')}`, en: 'Open in the morning, close in the evening', ur: 'صبح کھولیں، شام کو بند کریں' },
        { t: `${by('current-shift')} > div > *`, en: 'How much must be in the drawer', ur: 'دراز میں کتنی رقم ہونی چاہیے' },
        { t: 'main a[href="/billing/day-close"]', en: 'The whole day on one page', ur: 'پورے دن کا حساب ایک صفحے پر' },
    ] },
    { id: 'money', user: 'owner', path: '/finance/money', marks: [
        { t: by('cash-in-hand'), en: 'Cash at this branch', ur: 'اس برانچ میں نقد رقم' },
        { t: by('tile-expense'), en: 'Record an expense', ur: 'خرچ لکھیں' },
        { t: by('tile-supplier'), en: 'Pay a supplier', ur: 'سپلائر کو رقم دیں' },
    ] },
    { id: 'claims', user: 'owner', path: '/insurance/claims', marks: [
        { t: by('quick-filter'), en: 'Claims by stage', ur: 'کلیم مرحلے کے حساب سے' },
        { t: 'main tbody tr', en: 'Click a claim to send or decide it', ur: 'بھیجنے یا فیصلہ لکھنے کے لیے کلیم پر کلک کریں' },
    ] },
    { id: 'samples', user: 'technician', path: '/samples', marks: [
        { t: 'main form input, main input[placeholder]', en: 'Scan the barcode here', ur: 'بارکوڈ یہاں اسکین کریں' },
        { t: by('quick-filter'), en: 'What to see: to collect, to receive ...', ur: 'کیا دیکھنا ہے: لینے ہیں، وصول کرنے ہیں ...' },
        { t: 'main tbody tr button:not([aria-haspopup])', en: 'The next step for this tube', ur: 'اس ٹیوب کا اگلا کام' },
        { t: 'main tbody tr button[aria-haspopup]', en: 'Reject and more', ur: 'مسترد کرنا اور دوسرے کام' },
    ] },
    { id: 'transfers', user: 'owner', path: '/samples/transfers', marks: [
        { t: by('new-transfer'), en: 'Send tubes', ur: 'ٹیوبیں بھیجیں' },
        { t: 'main form input, main input[placeholder]', en: 'Scan the tubes that arrive', ur: 'آنے والی ٹیوبیں اسکین کریں' },
        { t: 'main tbody tr', en: 'Where a tube is now', ur: 'ٹیوب اس وقت کہاں ہے' },
    ] },
    { id: 'sheet', user: 'technician', go: (p, h) => h.sheet(), marks: [
        { t: 'input[data-grid]:visible', en: 'Type the value, press Enter', ur: 'نمبر لکھیں، Enter دبائیں' },
        { t: `${by('sheet-grid')} [role=tabpanel]:visible thead th:nth-child(4), ${by('sheet-grid')} thead th:nth-child(4)`, en: 'Normal range for this patient', ur: 'اس مریض کی نارمل رینج' },
        { t: `${by('sheet-grid')} [role=tabpanel]:visible thead th:nth-child(6), ${by('sheet-grid')} thead th:nth-child(6)`, en: 'Value of the last visit', ur: 'پچھلی بار کا نمبر' },
        { t: '#sheet-submit', en: 'Hand the results over', ur: 'نتائج جمع کرائیں' },
    ] },
    { id: 'approvals', user: 'pathologist', path: '/approvals/queue', marks: [
        { t: `${by('quick-filter')}, main [role=tablist]`, en: 'To verify or to approve', ur: 'تصدیق باقی یا منظوری باقی' },
        { t: 'main tbody tr', en: 'Click a line to read the results', ur: 'نتائج دیکھنے کے لیے سطر پر کلک کریں' },
    ] },
    { id: 'report', user: 'owner', go: (p, h) => h.report(), marks: [
        { t: by('send'), en: 'Send by WhatsApp, email or SMS', ur: 'واٹس ایپ، ای میل یا SMS سے بھیجیں' },
        { t: 'main .h-fit > *', en: 'Where it was sent, and if it was opened', ur: 'کہاں بھیجی گئی اور کھولی گئی یا نہیں' },
        { t: by('verify-url'), en: 'The address behind the QR code', ur: 'QR کوڈ کا پتہ' },
    ] },
    { id: 'templates', user: 'owner', path: '/branding', settle: 4000, marks: [
        { t: 'main [role=tablist]', en: 'Template, header, footer, colours, signatures, paper', ur: 'ٹیمپلیٹ، ہیڈر، فوٹر، رنگ، دستخط، کاغذ' },
        { t: by('report-designs'), en: 'Click a design', ur: 'ڈیزائن پر کلک کریں' },
        { t: by('branding-preview'), en: 'How your report will look', ur: 'آپ کی رپورٹ ایسی نظر آئے گی' },
    ] },
    { id: 'printing', user: 'owner', path: '/settings/printing', marks: [
        { t: 'main [role=radiogroup] >> nth=0', en: 'Paper for invoices and receipts', ur: 'انوائس اور رسید کا کاغذ' },
        { t: 'main [role=radiogroup] >> nth=2', en: 'Width of the thermal roll', ur: 'تھرمل رول کی چوڑائی' },
        { t: 'main [role=radiogroup] >> nth=3', en: 'Colour, or black and white', ur: 'رنگین یا بلیک اینڈ وائٹ' },
    ] },
    { id: 'trends', user: 'owner', go: (p, h) => h.trend(), marks: [
        { t: `${by('trend-select')}`, en: 'Choose the test', ur: 'ٹیسٹ چنیں' },
        { t: by('trend-chart'), en: 'Each dot is a visit; the band is the normal range', ur: 'ہر نقطہ ایک وزٹ ہے؛ پٹی نارمل رینج ہے' },
    ] },
    { id: 'ai', user: 'pathologist', height: 900, scroll: by('ai-actions'), go: (p, h) => h.analysis(), marks: [
        { t: `${by('ai-finding')} >> nth=-1`, en: 'A finding, with the value it is based on', ur: 'ایک بات، اس نمبر کے ساتھ جس سے یہ نکلی' },
        { t: by('ai-actions'), en: 'The doctor accepts, edits or rejects', ur: 'ڈاکٹر قبول کرے، بدلے یا مسترد کرے' },
    ] },
    { id: 'portal', phone: true, portal: true, path: '/portal', marks: [
        { t: 'a[href^="/portal/reports"]', en: 'Tap a report to read it', ur: 'رپورٹ پڑھنے کے لیے اس پر ٹچ کریں' },
        { t: by('portal-download'), en: 'Save it as a PDF', ur: 'PDF محفوظ کریں' },
    ] },
    { id: 'business', user: 'owner', path: '/mis', marks: [
        { t: 'main a[href="/mis/daily_collection"], main a[href^="/mis/"]', en: 'Click a report', ur: 'رپورٹ پر کلک کریں' },
    ] },
    { id: 'stock', user: 'store', path: '/inventory', marks: [
        { t: by('opening-new'), en: 'Enter what you have today, once', ur: 'جو آج موجود ہے، ایک بار لکھیں' },
        { t: by('quick-filter'), en: 'Low, or close to expiry', ur: 'کم، یا تاریخ ختم ہونے والی' },
        { t: 'main tbody tr', en: 'One line for each item', ur: 'ہر چیز کی ایک سطر' },
    ] },
    { id: 'qc', user: 'owner', path: '/qc', settle: 2500, marks: [
        { t: by('qc-record'), en: 'Record today\'s control', ur: 'آج کا کنٹرول لکھیں' },
        { t: 'main svg:not(.lucide)', en: 'Every dot is one run; the middle line is the mean', ur: 'ہر نقطہ ایک بار کا ہے؛ درمیان کی لکیر mean ہے' },
    ] },
    { id: 'tests', user: 'owner', path: '/catalog', marks: [
        { t: 'main input[type=search]', en: 'Search by name or code', ur: 'نام یا کوڈ سے تلاش کریں' },
        { t: by('test-new'), en: 'Add a test', ur: 'نیا ٹیسٹ شامل کریں' },
        { t: 'main tbody tr', en: 'Click a test to change it', ur: 'بدلنے کے لیے ٹیسٹ پر کلک کریں' },
    ] },
    { id: 'users', user: 'owner', path: '/access/users', marks: [
        { t: by('user-new'), en: 'Add a person', ur: 'نیا شخص شامل کریں' },
        { t: 'main tbody tr', en: 'Click a person: role, branches, limits', ur: 'شخص پر کلک کریں: رول، برانچ، حد' },
    ] },
    { id: 'roles', user: 'owner', go: (p, h) => h.role('Technician'), marks: [
        { t: 'main [data-testid^=role-group-]', en: 'One group of permissions', ur: 'اجازتوں کا ایک گروپ' },
        { t: 'main [data-testid^=role-group-] [role=switch] >> nth=1', en: 'Turn on what this role may do', ur: 'جس کام کی اجازت دینی ہو وہ آن کریں' },
    ] },
    { id: 'backups', user: 'owner', path: '/settings/backups', marks: [
        { t: by('bk-run'), en: 'Make a backup now', ur: 'ابھی بیک اپ بنائیں' },
        { t: 'main section, main dl', en: 'When the last good one was made', ur: 'آخری کامیاب بیک اپ کب بنا' },
    ] },
];
