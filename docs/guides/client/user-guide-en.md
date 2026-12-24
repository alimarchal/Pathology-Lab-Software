<!--
Source of the Help dialog and the printed manual (English). Urdu: user-guide-ur.md, same topics in the same order.
{{key}} is a label from resources/js/lib/i18n, so a button always has the name it has on screen. ![caption](picture) is a picture of scripts/guide/shots.mjs.
Rebuild after a change: node scripts/guide/build.mjs
-->

## Getting started {#start}

### First day set-up {#first-day}

Do these once, in this order. After step 8 the counter can take the first patient.

1. {{nav.group.settings}} > {{nav.s.general}}: write the lab name, phone and address. They print on every invoice and receipt.
2. {{nav.s.branches}}: check the name and code of your branch. Add the others, if you have any.
3. {{nav.s.tests}}: switch off the tests you do not offer. Open a test to change its name, its hours and its reference ranges.
4. {{nav.s.price_lists}}: set your prices. {{qa.mp.title}} lists every test that has none; a test without a price cannot be ordered.
5. {{nav.s.users}} > {{us.new}}: one login for each person. Never share a login: the system records who did what.
6. {{nav.s.results}}: decide who verifies and who approves. See [](#one-person) if one or two people do everything.
7. {{nav.s.branding}}: choose a template, add your logo and the signatures.
8. {{nav.s.printing}}: choose A4, A5 or thermal paper.
9. Try it: register yourself as a patient, order one test, enter the result and print the report.

![Settings: each card opens one page](settings)

> The reference ranges that come with the software are a starting point. A pathologist should check them before real patients: {{nav.i.settings}} > {{ad.settings.i.review}}.

### A lab with one or two people {#one-person}

Normally one person types a result, a second verifies it and a pathologist approves it. In a very small lab one person does all three.

1. Open {{nav.group.settings}} > {{nav.s.results}}.
2. Turn on {{st.app.one_step_approval}}. The separate Verify step disappears; Approve does both.
3. Turn on {{st.app.allow_self_verification}} and {{st.app.allow_self_approval}}. The person who typed a result may now finish it.
4. Your user needs a role that may enter and approve. The Owner role can do both.

![Approval rules](approval)

> With these on, nobody else checks a result before it leaves the lab. Read every value once more before you press Approve. Turn them off again when a second person joins.

### Signing in and your own settings {#sign-in}

1. Open the address of your lab, type your email and password and press {{lg.submit}}.
2. With a temporary password you are asked for your own at once: at least 10 characters, with capital and small letters and a number.
3. Forgot it? Press {{lg.forgot}} for a link by email, or ask the person who manages users.

Click your name at the bottom of the menu and open {{user.settings}} to change language, light or dark, Urdu font, password and notifications. You can also turn on {{ms.twoFactor}} there.

### The screen, search and shortcuts {#screen}

The menu on the left shows only what you may open. Click a group name to close or open it. The branch name on top changes the branch you work in, if you have more than one.

![The dashboard and the top bar](dashboard)

| Keys | What they do |
|---|---|
| `Ctrl K` or `/` | find a patient or a page |
| `Alt B` | book an appointment |
| `Ctrl B` | make the menu small or wide |
| `Ctrl S` | save a draft on the result sheet |
| `?` | this help, opened at the page you are on |

Every list works the same way: type in the search box, click a word above the list to narrow it, and use {{filters.button}} for the rest. The three dots in a row hold the actions for that row.

## Front desk {#front}

### Patients and families {#patients}

One phone number can belong to a whole family. Each person is registered once and keeps one MRN for life.

1. In {{nav.i.new_order}} or {{nav.i.patients}}, search by phone, name, MRN or CNIC before you register anybody.
2. Not found? Press {{cn.order.quickRegister}}. Name, sex and age are enough; a phone number is needed for WhatsApp.
3. Another person on the same phone? Use {{hh.find.addFamily}}. Phone and address are filled in for you.
4. If the system says the person may already be registered, look first. Press {{patient.quick.createAnyway}} only when it is really somebody else.

The patient page shows visits, balance, results over time and the family. Two files for one person? Open one and use {{cn.patient.merge}}. This cannot be undone.

![A patient's page](patient)

### New order {#new-order}

1. Open {{nav.i.new_order}} and find the patient. The Down arrow moves into the list, Enter picks.
2. Type a test name or code, for example `CBC`, and press Enter. Repeat for every test. Packages are in the same search.
3. A note such as "Done 3 days ago" means the patient had this test recently. Ask before you charge again. It never blocks you.
4. Choose the doctor under {{cn.order.referrer}} and the priority if it is urgent.
5. Discount or coupon? See [](#discounts).
6. Check the amount and the method. The full amount is filled in; type less, or tick {{cn.pay.later}}, and the rest stays due.
7. Press {{cn.order.confirm}}.

![Tests, total and payment on one screen](order)

The next screen has the receipt, the invoice, the tube labels and the time the report is promised for.

> {{qa.price.needed}} in red means the test has no price. Somebody with the right can type one for this order; otherwise ask a manager.

### Changing or cancelling an order {#order-change}

Open the order from {{nav.i.orders}}.

- {{cn.order.addTests}}: before a result exists and within the time set in {{nav.s.general}} (24 hours unless changed).
- Remove a test: the small cross beside it. The invoice is corrected by itself.
- {{cn.order.cancelDo}}: in the three-dots menu. A reason is asked and recorded. An order with submitted results cannot be cancelled.
- After that time only a manager can change the order. Make a new order for extra tests.

### Discounts and free tests {#discounts}

1. In {{nav.i.new_order}}, choose the tests, then open {{cn.disc.toggle}}.
2. Choose the kind of discount, for example senior citizen, staff or needy. Its usual size is filled in. Free of charge takes everything off.
3. Nothing fits? Choose {{dsc.other}}, type a percent or an amount, and give a reason.
4. Your own limit is written below the fields. Within it the discount counts at once. Above it a warning appears: the order is made at full price and the discount waits for approval.

![Choosing a kind of discount](discount)

For an invoice that already exists, open it and choose {{dsc.give}} in the three-dots menu.

**Who approves:** {{nav.i.billing}} > {{cn.tab.approvals}}. Nobody can approve their own request.

**Who sets the limits:** {{nav.i.settings}} > {{ad.settings.i.discounts}}. There you name the kinds of discount, give each a usual size and a highest size, and set how much a role may give without asking. A different limit for one person is set on that person's page in {{nav.s.users}}.

### Appointments and home visits {#appointments}

1. Press {{apt.quick.open}} on top of any page, or `Alt B`.
2. Type the phone number or name, choose the kind of visit, a day and a free time, and press {{apt.quick.save}}.
3. When the patient arrives, open the appointment and press {{apt.convert}}. The tests chosen at booking are already in the order.
4. Did not come? Mark {{apt.act.no_show}}. The three-dots menu also moves or cancels a booking.

![The calendar](calendar)

{{apt.tab.route}} lists the home visits of the day, ready to print for the person who goes. At the door that person opens {{nav.i.samples}} > {{lab.collect.title}} > {{lab.collect.tabHome}} and marks {{lab.visit.complete}} or {{lab.visit.fail}}.

Working hours, holidays and the online booking link are in {{nav.i.settings}} > {{ad.settings.i.appointments}}.

## Money {#money}

### Taking a payment and printing the receipt {#payment}

Most payments are taken while the order is made. Later:

1. Open the invoice from {{nav.i.billing}} or from the order and press {{cn.pay.take}}.
2. Check the amount and choose cash, card, bank transfer, wallet, cheque or online. For anything but cash write the slip number.
3. Part cash, part card? Press {{cn.pay.split}} in the new order.
4. Press {{cn.print.receipt}}. The paper can be changed in the preview.

![An invoice with its payments](invoice)

> Cash needs an open shift. If you have none, the system offers to open one. See [](#shifts).

### Dues: collecting what patients still owe {#dues}

{{nav.group.money}} > {{nav.i.dues}} shows one line for each patient who owes money, with the total of all their invoices.

1. Search the patient, or click {{due.v.overdue}} to see the late ones.
2. Click the patient. The full balance is filled in; type less for a part payment. The oldest invoice is paid first and every invoice gets its own receipt.
3. The patient will pay later? Choose {{due.followUp}} in the three-dots menu and write the date. Until that day the patient is listed under {{due.v.promised}}, not under {{due.v.collect}}.
4. {{due.remind}} sends the balance to the patient's phone. If WhatsApp is not connected it opens with the message written, and you press send.

![Dues](dues)

{{due.v.broken}} shows the people whose promised date has passed. Companies and insurers are not in this list; they have their own statements.

### Refunds and waivers {#refunds}

- **Money back:** open the invoice and press {{cn.refund.request}} beside the payment. Write the amount and the reason.
- **Let the patient off the rest:** on the invoice choose {{cn.waive.title}} in the three-dots menu, and a reason such as charity or staff.
- Both wait in {{nav.i.billing}} > {{cn.tab.approvals}} until a second person agrees. You see your own requests there too and can take them back with {{cn.appr.withdraw}}.
- A refund in cash needs an open shift.

### Shifts and closing the day {#shifts}

A shift belongs to one person and one drawer.

1. **Morning:** {{nav.i.shifts}} > {{cn.shift.open}}. Count the cash already in the drawer and type it.
2. **During the day** the page shows how much should be in the drawer. Card and bank payments are not in it.
3. **Evening:** press {{cn.shift.close}}, count the cash and type the real amount. A difference is shown and stays on record; write a note about it.
4. **Manager or accountant:** {{cn.tab.dayClose}} adds up the collections, discounts and shifts of the day and prints on one page.

![Shifts](shifts)

> Close every shift before you finish the day. The system reminds you when a shift has been open too long.

### Money in, money out and the books {#money-books}

**Daily entries.** Open {{nav.group.money}} > {{fin.title}}:

1. Choose what happened: {{fin.short.expense}}, {{fin.short.income}}, {{fin.short.supplier}}, {{fin.short.client}}, {{fin.short.drawer}} or {{fin.short.bank}}.
2. Type the amount, what it was for and where the money came from. You may add a photo of the bill.
3. Read "{{fin.preview.title}}" and press {{fin.save}}.

A large expense may wait for approval. A mistake is never deleted: use {{fin.undo}} in the three-dots menu and the books get an opposite entry.

![Money in and money out](money)

**The books.** Orders, payments, refunds and these entries are written to the books by themselves. In {{nav.i.books}} your accountant finds the journal, the ledger, the trial balance, profit and loss and the balance sheet. Close a month under {{acc.nav.periods}} when its figures are final.

### Coupons and doctors' commission {#coupons}

**Coupons.** In {{nav.i.coupons}} press {{cn.coupon.new}}: a code, a percent, an amount or a free test, the dates, and how often it may be used. At the counter the code is typed under {{cn.disc.toggle}}. The {{cn.tab.discounts}} tab lists every discount given, with the reason and the names.

**Commission.** The share of a referring doctor is set in {{nav.i.settings}} > {{ad.settings.i.masters}} > {{ad.m.referrers}}. {{nav.i.commissions}} then shows what has been earned. Press {{cn.comm.run}} to pay one doctor for a period.

### Insurance claims {#insurance}

This part shows only when it is switched on in {{nav.i.settings}} > {{ad.settings.i.insurance}}.

1. **Once:** in {{ins.nav.insurers}} add the insurer and its panel: dates, prices, and the share the patient pays.
2. **Patient:** add the insurance card on the {{ins.cov.tab}} tab of the patient's page.
3. **Order:** choose {{ins.order.title}} in the new order. The patient pays only their share; a claim for the rest is made by itself.
4. **Needs approval first?** Write the insurer's code in {{ins.nav.preauths}}.
5. **Send:** open the claim, press {{ins.act.ready}}, then make a batch in {{ins.sub.title}} and print the letter.
6. **Paid:** record the money in {{ins.nav.remittances}} and match it to the claims.

![Claims](claims)

## Laboratory {#lab}

### Samples and labels {#samples}

1. **Label.** Print the labels from the screen after a new order, or from the order. One label for each tube; the barcode belongs to that tube only.
2. **Collect.** {{nav.i.samples}} > {{lab.collect.title}}. Ask the patient's name, stick the label, then scan the tube or press {{lab.sample.collect}}.
3. **Receive.** In the lab, scan the tube on the first tab, {{xfer.tab.tubes}}, or press {{lab.sample.receive}}.
4. **Not good?** {{lab.sample.reject}} in the three-dots menu, with a reason such as clotted. A new tube to collect again is made when the reason asks for it.

![Tubes and their next step](samples)

A barcode scanner works like a keyboard: click the box, scan, done. How tubes are numbered is set in {{nav.i.settings}} > {{ad.settings.i.sample_numbering}}.

### Sending tubes to another branch {#transfers}

1. {{nav.i.samples}} > {{xfer.tab.transfers}} > {{xfer.new}}. Choose the branch and scan the tubes. Only collected tubes can go.
2. Write the courier and the temperature, and press {{xfer.form.submit}}. Print the manifest and send it with the box.
3. The other branch scans the tubes under {{xfer.receive.scan}}. A red number in the menu shows how many are on the way.
4. A tube that arrives broken or warm can be refused; the sending branch sees why.

![Transfers](transfers)

### Entering results {#results}

1. Open {{nav.i.results}} and click a line. The cursor waits in the first empty box.
2. Type the value and press Enter. The next box opens. At the end of a test, Enter goes to the next test.
3. Low, high and critical values are marked while you type. The value from the patient's last visit is shown at the end of the row, so you can see a sudden change.
4. Some lines, such as urine colour, already hold the normal answer. Check them and press {{lab.sheet.confirmSection}}.
5. One line not done for this patient? Point at its name and press the small crossed circle: it will not print.
6. Press {{lab.sheet.submit}}.

![The result sheet](sheet)

What you type is saved by itself while you work; {{lab.sheet.saveDraft}} or `Ctrl S` saves at once. `Alt` with the arrow keys moves between tests.

**Ultrasound, X-ray and other written reports** open an editor instead. Read each section, change what is not normal, write the impression and sign.

### Critical results and the phone call {#critical}

A value far outside the range is marked critical. The report waits until somebody has told the doctor or the patient.

1. The red line on top of the result sheet says how many calls are missing. Press {{lab.critical.call}}.
2. Phone the doctor or the ward. Say the patient's name, the test and the value.
3. Ask the person to read the value back to you.
4. Write who took the call and the number, tick {{lab.critical.readBack}} and press {{lab.critical.save}}.

Who may record the call depends on the role: pathologist, radiologist, branch manager and owner can. A technician who sees the red line should tell one of them at once.

### Verify, approve and issue the report {#approve}

1. Open {{nav.i.approvals}}. {{lab.stage.to_verify}} is the second look; {{lab.stage.to_approve}} is the final word of the pathologist.
2. Open a line, read the values and the ones of the last visit, and press {{lab.sheet.verify}} or {{lab.sheet.approve}}.
3. Lines where everything is normal can be done together with the button above the list.
4. When all is approved, press {{lab.issue.do}} on the same page. The final report is made, with number, signatures and QR code.
5. {{lab.issue.open}} then shows it, ready to print or send.

![Waiting for approval](approvals)

**A mistake after approval?** On the result sheet press the pencil beside the value, type the right one and the reason. Then issue again: the new report says it is amended and replaces the old one.

> "You entered this result, so someone else must approve it" is a rule, not a fault. See [](#one-person) to change it.

### Analyzers {#analyzers}

An analyzer can send its results straight to the result sheet.

1. A person who looks after the network adds it once in {{nav.i.settings}} > {{ad.settings.i.instruments}} > {{mc.add}} and matches the machine's codes to your tests. It starts in manual mode: nothing is taken over until you switch it on.
2. Values that fit go to the sheet, marked as coming from the machine. A person still submits and approves them.
3. Values that do not fit, for example an unknown barcode, wait in {{nav.i.analyzer}}. Choose the right test and press {{lab.analyzer.accept}}, or press {{lab.analyzer.reject}}.
4. If a typed value and a machine value differ, the sheet asks which one to keep.

## Reports {#reports}

### Finding, printing and sending a report {#report}

1. Open {{nav.i.reports}} and search by patient, order number or MRN.
2. {{ui.rep.download}} or print it. The printer menu also offers black and white.
3. {{lab.delivery.send}}: WhatsApp, email or SMS. The patient gets a private link; the results are never written in the message.
4. For more safety ask for the date of birth or a PIN in the same window.
5. A link sent to the wrong person? Press {{lab.delivery.revoke}}. It stops at once.

![A report and where it was sent](report)

{{lab.reports.held}} means the invoice is not paid and your lab holds unpaid reports. Take the payment and the report is free. A manager can release it earlier, with a reason.

Every order has one invoice, but each test has its own report, so a finished CBC does not wait for a slow test.

### Report design and templates {#design}

Open {{nav.group.settings}} > {{nav.s.branding}}. The right side shows your report while you change it.

1. {{ad.br.templates}}: click one of the eight designs. Your name, logo and colour stay as they are.
2. {{ad.br.header}} and {{ad.br.footer}}: lab name, line under it, logo, phone numbers and a closing message. Or upload a finished picture of your letterhead.
3. {{mc.br.colours}}: one main colour and the font.
4. {{mc.br.paper}}: choose pre-printed paper if your sheets already carry the letterhead, and set the space to leave free. The QR code and barcode are switched here too.
5. Press {{ad.save}}.

![Templates with the live preview](templates)

> A report that was already issued keeps its old design. {{lab.reports.regenerate}} on the report's page makes it again with the new one.

### Signatures {#signatures}

1. {{nav.s.branding}} > {{ad.br.tabSignatures}}: add each doctor's name, qualification and registration number.
2. The doctor signs in, opens the same tab and uploads a picture of the signature or draws it with the finger or mouse.
3. The same doctor turns on {{ad.ds.toggle}}. Nobody else can do that for them.
4. In {{nav.s.results}}, {{st.app.places}} decides who prints and in which order. Leave all off to print the people who approved the results.

A signature picture prints only on results that this doctor approved. Everybody else gets a line to sign by hand.

### Paper: A4, A5 and thermal {#printing}

The usual paper is set once in {{nav.group.settings}} > {{nav.s.printing}}.

| Paper | Good for |
|---|---|
| Thermal, 80 or 58 mm | receipts at the counter |
| A5 | an invoice on half a page |
| A4 | reports and full invoices |

1. Press {{cn.print.invoice}} or {{cn.print.receipt}}. A preview opens first.
2. Change paper, colour and direction there. Your last choice is remembered.
3. In the print window of the browser choose the same paper and a scale of 100%.

![Paper and printing](printing)

> A narrow roll prints with wide white edges? Choose the paper of the roll in the printer's own settings and set the margins to none.

### Earlier results and graphs {#earlier}

- **While entering:** the last value is at the end of each row. Click it to see the date and the change.
- **For one patient:** open the patient and the {{hh.fam.results}} tab. Choose a test, such as HbA1c or haemoglobin, to see its graph. The band is the normal range. Two released results are needed.
- **On paper:** {{nav.i.settings}} > {{ad.settings.i.report_extras}}. {{rx.prev}} prints the last one or two values beside today's, {{rx.graph}} adds a line, {{rx.bar}} shows the place inside the range and {{rx.trend}} adds a page of graphs.

![A result over time](trends)

Only released results are used, and only from the same patient file. This is one more reason to search before registering somebody again.

### AI analysis {#ai}

AI writes a second opinion for the doctor. It never changes a result, and nothing reaches the patient until a doctor accepts it.

1. On the result sheet, go to {{ai.panel.title}} below the results. Choose one test or all of them and press {{ai.analyse}}. It takes about half a minute; you can go on working.
2. Read the summary, the findings and "{{ai.couldBeWrong}}".
3. The doctor presses {{ai.accept}}, changes the words with {{ai.edit}}, or presses {{ai.reject}}.
4. {{ai.printOnReport}} decides if it prints, and in which language: English, Urdu or both. It comes last, after the signatures.

![An analysis waiting for the doctor](ai)

**What the patient sees:** only the accepted text, always with the advice that AI can be wrong, that it is not a diagnosis, and that the report should be shown to a doctor. {{ia.ps.title}} is a short, simple version; it too needs the doctor's approval.

**Who may use it:** a permission is needed for seeing, asking and accepting. The owner gives it in {{nav.s.roles}}. Names, phone numbers and addresses of patients are not sent to the AI.

**Set-up:** {{nav.i.settings}} > {{ad.settings.i.ai}}: on or off, language and monthly budget. The advice text is in {{ad.settings.i.report_extras}}.

### The patient's own page {#portal}

Patients can read and download their reports at home.

1. The login is made by itself. It prints on the invoice and the receipt: address, login and password.
2. The patient opens the address or scans the QR code and signs in. The first time, the date of birth or the last four digits of the phone number are asked.
3. Released reports are listed with the newest first. Each value is shown with the usual range and a plain word such as High.

![The patient's page on a phone](portal)

Lost the password? Open the patient, choose {{pl.title}} in the three-dots menu and press {{pl.newPassword}}. The username and the new password are shown once; the old password stops working. Only one device can be signed in at a time.

All switches are in {{nav.s.general}} > {{st.gen.portal}}.

### Business reports {#business}

{{nav.group.overview}} > {{nav.i.mis}} has ready reports for money, tests, referring doctors, turnaround and quality.

1. Click a report.
2. Choose the dates and the branch.
3. Print it or save it as a file for Excel.

Good ones to start with: the daily collection, the outstanding dues, the tests that ran late and the rejected samples.

![Business reports](business)

## Store and quality {#stock}

### Store: stock and purchase orders {#store}

1. **Items:** add reagents, tubes and other things in {{nav.i.inventory}} > {{ad.m.items}}, with the level at which you want to reorder.
2. **Opening stock:** count once what you have and enter it with {{ad.inv.opening}}.
3. **Buy:** {{nav.i.purchase_orders}} > new order, choose the supplier and the items, then {{ad.po.send}}.
4. **Receive:** open the order and press {{ad.po.receive}}. Write the batch number and expiry date of every line.
5. **Use, waste, correct:** {{ad.inv.batches}} > {{mc.inv.use}}, with a note.

![Stock](stock)

The list shows what is low, out of stock or about to expire. If reagents are linked to a test in {{nav.s.tests}}, stock goes down by itself with every result.

### Quality control {#qc}

1. In {{nav.i.qc}} > {{ad.qc.materials}} add the control with its lot number, and the mean and SD for each test.
2. Every morning, before patient samples: run the control and press {{ad.qc.record}}.
3. Look at the chart. A blue dot is fine. A yellow triangle is a warning. A red mark means the machine is out of control: do not report patients from it.
4. Repeat, calibrate or change the reagent, and write what you did under {{ad.qc.corrective}}.
5. The pathologist reviews the run and marks it as reviewed.

![The control chart](qc)

## Office {#office}

### Tests, prices and reference ranges {#tests}

1. {{nav.s.tests}} lists every test. Search by name or code and open one.
2. {{rng.tab.details}}: name, sample, tube, hours to finish, fasting.
3. {{rng.tab.params}}: what is measured, the unit, and the normal range by age and sex.
4. {{ad.test.prices}}: the usual price, and special prices for a company or doctor.

![A list of tests](tests)

Many prices at once? {{qa.mp.title}} > import from CSV. A yearly change of prices is easiest in a new list under {{nav.s.price_lists}}.

> A new or changed range counts as not reviewed until a pathologist signs it off. Until then the printed report says so.

### Users {#users}

1. {{nav.s.users}} > {{us.new}}: name, email, role and branch.
2. A temporary password is shown once. Give it to the person; they must choose their own at the first sign-in.
3. Open the person to change role, branches, the discount limit, or whether a cash shift is needed.
4. The {{us.tab.permissions}} tab allows or blocks one single thing for this person only, whatever the role says.
5. Somebody leaves? Press {{ad.acc.deactivate}} the same day. Their work stays on record.

![Users](users)

### Roles and permissions {#roles}

A role is a job: it holds everything that job may do.

| Role | Work |
|---|---|
| Owner | everything |
| Branch Manager | the whole branch, approvals of discounts and refunds |
| Receptionist | patients, orders, payments, appointments |
| Phlebotomist | collecting samples and home visits |
| Technician | receiving samples, entering results, quality control |
| Verifier | second check of results |
| Pathologist, Radiologist | approving and signing |
| Accountant | refunds, dues, books, claims |
| Store Keeper | stock and purchase orders |

1. {{nav.s.roles}}: open a role to see what it may do, in groups.
2. To change it, copy it first with {{ro.copy}} and give the copy to one person. Then change the real one.
3. Changes count at once for everybody who has the role. The person may need to open the page again.

![A role](roles)

### All settings {#settings}

{{nav.i.settings}} is one page with everything that is set once and rarely changed. Type in the search box, in English, Urdu or Roman Urdu: `discount limit`, `logo`, `password`.

- {{ad.settings.i.general}}: lab details, how long an order can be changed, the patient's login.
- {{ad.settings.i.features}}: switch off parts you do not use, such as coupons or imaging. Nothing is deleted.
- {{ad.settings.i.integrations}}: connect WhatsApp. Without it, WhatsApp opens on your own phone or computer with the message ready.
- {{ad.settings.i.masters}}: doctors, collection centres, companies, tubes, rejection reasons.
- {{ad.settings.i.import}}: bring patients, doctors and old reports from another system with a CSV file. Nothing is saved until you confirm.
- {{ad.settings.i.audit}}: who changed what, and when.

### Backups {#backups}

1. Open {{nav.i.settings}} > {{ad.settings.i.backups}}. {{bk.lastGood}} should not be older than yesterday.
2. Press {{bk.runNow}} before every big change. It appears in the list when it is done.
3. Press {{bk.download}} once a week and keep the file on another computer or disk.
4. Ask your IT person to test a backup now and then. {{bk.lastVerified}} shows the date.

![Backups](backups)

> The backup is locked with a passphrase. Keep it on paper in a safe place, away from this computer. Without it nobody can open the backup, not even we.

The nightly backup and the passphrase are set on the server by your IT person.

## Problems and answers {#problems}

### Common problems: everybody {#help-general}

**A menu or button is missing.** Your role does not allow it, or the part is switched off for the lab. Ask the person who manages users.

**A list is empty but I know there is something.** Look at the filters and at the branch name on top. Press "{{filters.clear}}" if a filter is on.

**I was signed out.** That happens after a long pause. Sign in again; saved work is still there.

**The page looks wrong or old.** Load it again with `Ctrl Shift R`.

**The text is too small.** Press `Ctrl` and `+` in the browser. `Ctrl 0` brings it back.

**The internet is gone.** If the software runs in your own building it goes on working. WhatsApp and email wait and go out later.

### Common problems: counter {#help-counter}

**"Open a cashier shift"** when I take cash. Open one in {{nav.i.shifts}}, then press the button again. What you typed is still there.

**The discount is not on the invoice.** It was above your limit and waits for approval. Look in {{nav.i.billing}} > {{cn.tab.approvals}}.

**A test cannot be ordered.** It has no price, or it is switched off. Ask a manager.

**I made the order for the wrong person.** Cancel it with the reason and make a new one. Do not rename the patient.

**The order cannot be changed any more.** The time for changes is over, or a result was already submitted. Ask a manager, or make a new order.

**The drawer does not match.** Check first if a card payment was entered as cash. Then close the shift with the real amount and a note.

### Common problems: laboratory {#help-lab}

**I cannot type a result.** The tube may not be collected or received yet, or the test is already verified. A verified value is changed only with the pencil, by somebody who may correct results.

**Approve does nothing.** Read the red line on top: a critical call is missing, a value is empty, or you typed the result yourself.

**No low or high mark.** The test has no range for this age and sex ({{rng.needed}}). Ask for it to be added in {{nav.s.tests}}.

**The report was issued with an old value.** The value was corrected afterwards. Press {{lab.issue.do}} again.

**The scanner does nothing.** Click the scan box first. Try it in a text file: it should type the number and press Enter.

**Letters and numbers are cut on the paper.** Set the scale to 100% and choose the right paper in the print window.
