# Drlogy Plus (pathology lab product): visible feature list, ordered by what we should replicate

Source: public marketing pages on `www.drlogy.com` (Pathology Lab Software home, billing, QR-code report, smart report, patient portal, reference doctor portal, phlebo collection, report-format and features guide pages), fetched 2026-12-17. `plus.drlogy.com` is only a login shell and its robots.txt disallows crawling, so no product screens were seen. Everything below is what the **marketing site claims**; the site itself repeatedly says "confirm in demo / depends on plan", so treat items as claimed, not verified. Drlogy is an India-focused SaaS (INR, ABHA, TPA, Form F, GST-style billing); drop India-only items for Pakistan.

Positioning claims (site): cloud SaaS, no desktop install, Windows/Mac/Android plus browser; "20,000+ labs" in the features guide; header counters 10M+ patients, 30,000+ doctors, 25,000+ hospitals/labs on the wider platform; plans by number of locations (one lab / 2-5 / 6+) and tests per day (under 50 / 50-200 / over 200); fixed-price or usage-based quote; no public prices.

## Priority A: replicate first (core to winning against IDC/Chughtai-class labs)

1. **Booking, billing and report from one record**: "bill and lab report created together", tests/panels/packages from a rate list, nothing typed twice. Itemised bill, invoice, payment receipt, compact bill; "100+ bill formats" with custom header/footer/payment details; owner-controlled rate and discount permissions with the discount shown on every bill; cash/UPI/card (for us: cash/card/bank/Easypaisa/JazzCash) with part payment and dues; day-end mode-wise collection summary; dues stay visible until cleared.
2. **Sample tracking with barcode**: barcode at collection, status from collection to final report, collection time and sample count tracked, tube list for handover and receipt, turnaround-time tracking per test with delayed-sample alerts.
3. **Result entry, verify and approve workflow**: stages seen in the live demo: Booking, Sample Collection, Test Process Done, Test Result Add, Result Check, Quality Check, Report Print, Report Share; the report goes out only after approval; "report print and share status".
4. **Branded, department-wise report formats** (see `drlogy-report-design.md`): logo, colours, 10 fonts, letterhead, header/footer styles, signature fields (up to 5+ doctors), extra page, abnormal highlighting (H/L, range bars), trend of past values, interpretation notes, 150+ sample formats by test, "Prime" and "Abnormality" report variants.
5. **QR code report access**: QR printed on the report after approval; opens the report on a phone for patient or referring doctor; Drlogy's own explainer stresses the privacy trade-off (open link vs check step vs login). We should add a verification step.
6. **Report delivery by WhatsApp, SMS, email, app and portal**, with report-ready notifications and appointment reminders; PDF shareable for second opinions.
7. **Patient portal**: sign in, see only own reports, open/download, see which are in process, history of past results, trend line, share switch, online test booking.
8. **Referring doctor portal**: doctor sees only patients they referred, sample status through stages, report-ready alert, referral history; the doctor and commission are recorded on the bill.
9. **Referral/commission management**: business and commission by referring doctor, collection centre and phlebotomist; feeds payouts; "referral and sharing management".
10. **Multi-branch / collection centres**: one platform for many centres with real-time sample status per centre; lab locations are a pricing dimension.
11. **Analyzer integration (LIS)**: RS232, TCP/IP, HL7, ASTM, LAN, FTP, HTTPS; example brands shown in a list include Mindray and Roche; results flow into the report without retyping; depends on model.
12. **Role-based permissions**: owner vs front desk (discount/rate control), pathologist, technician/staff views; "user permissions".

## Priority B: replicate next

13. **Phlebotomist / home-collection app**: assigned visits with patient, requisition, address and tests; tick tubes, mark collected, collection time and sample count; phlebotomist sharing and incentive management; ongoing/completed/pending home collections. (Site explicitly does not claim GPS or in-app navigation.)
14. **SMART (patient-friendly) report**: BMI, body fat, BMR from height/weight/vitals, parameters needing attention, plain-language tap-for-meaning, daily water and nutrition guidance, "AI-assisted analysis" reviewed by the lab before sharing; 4-page patient report. Needs a pathologist-review step and a disclaimer.
15. **Graphical test result analysis and trend charts** (range bars, past-visit trend).
16. **Quality control**: "result and quality check status", QC mention in report guidelines (accreditation, instruments, methods).
17. **Outsourcing / referral-lab management**: test outsourcing and an outsourcing management portal (we need this: IDC itself sends tests to Synlab and TDL).
18. **MIS and analytics**: "1,000+ advanced MIS reports", business analytics, daily collection reports, TAT reports, patient feedback collection.
19. **Online test booking and appointments**, with transparent pricing shown to the patient; "QR-based patient registration".
20. **Patient mobile app** and Android app listing; web and mobile access for staff and doctors.
21. **Test, panel and package master** management with import of existing test list, rates and report formats during onboarding; CSV export of data on exit.

## Priority C: later or India-specific

22. Insurance and TPA management (cashless claims). For Pakistan: corporate panels and insurer billing instead.
23. ABHA/ABDM integration, patient consent, Form F (India-only regulatory items); replace with local equivalents (consent records, NADRA CNIC capture, provincial health-care commission requirements).
24. Medical waste, machines and equipment management; hiring and recruitment; expenses and cashless payments.
25. Own lab website, Drlogy marketplace listing for leads, Google SEO for lab visibility, free lab listing; marketing guides.
26. Inventory is not prominently visible in the lab pages (the hospital product covers pharmacy/store/inventory; the lab FAQ mentions equipment, not stock). Our inventory and reagent/lot tracking can be a differentiator versus what is visible.
27. Letterhead/bill-template marketplace (letterheads sold at Rs. 799 each; "1000+" designs).
28. Hospital-side modules visible on the same site but out of scope: OPD, IPD, ICU, OT, EMR/EHR, MRD, ambulance, biomedical waste, radiology RIS (CT, MRI, X-ray, USG templates).

## What Drlogy does NOT visibly offer (opportunities)

- No public pricing; no real report screenshots without logging in (they use "illustrative / invented data" demos).
- Verification page behaviour for QR is explicitly "confirm in demo" (we can design and document a privacy-safe flow).
- No visible mention of critical-value call-back logging, delta checks, Westgard QC charts, reagent lot tracking, or Urdu/bilingual reports (all differentiators for a Pakistani lab software).
- Pakistani market needs: PMDC-registered signatories on report, IDC/Chughtai-style fast TAT on STAT tests, home sampling workflows, Easypaisa/JazzCash, NADRA CNIC, branch-level price lists, and WhatsApp-first delivery.

## Reference points from IDC (public site)

IDC advertises: all instruments interfaced to lab management software (no clerical transcription), internal QC daily plus external QA (EQAS Bio-Rad, RIQAS, CAP), rechecking of abnormal results before reporting, two-hour urgent reports, Total Lab Automation (Roche/Sysmex), referral partners Synlab Germany and The Doctor's Lab UK, free home sampling in 70+ cities, a mobile app and online report access, free repeat within 24-48 hours, health packages with discounted prices, corporate health screening. These are features a lab buyer in Pakistan compares against.
