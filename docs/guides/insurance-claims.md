# Guide: insurance and claims

For receptionists, accountants, branch managers and owners. This module is **optional**. A lab that does not bill insurers, TPAs, government schemes or employers never sees any of it. You do not need to know accounting: the finance entries are posted for you.

## 1. Turn it on or off

Settings > **Insurance and claims** (`/settings/insurance`), owner or anyone with `settings.update`. The switch is **off by default**.

| While it is OFF | While it is ON |
|---|---|
| No Insurance menu, no insurance step on new orders, no Coverage tab on patients | The Insurance menu, the insurance step on orders and the Coverage tab appear for people who have the permission |
| Every `/insurance/...` address answers 404, the JSON API is hidden | Addresses answer 403 for people without the permission |
| Existing data stays in the database untouched; nothing is deleted | Everything is available again exactly as it was |

Two keys must both be open: the lab's own switch and the **plan** (the platform administrator can leave the Insurance module out of a plan; the owner then sees a notice and cannot switch it on). Turning it on for the first time also fills the list of denial reasons. The two finance accounts it needs are already in every chart of accounts (added when the update is installed).

Defaults you can change on the same page: how many days ahead to warn about claims that must be filed or approvals that expire (7), how long an approval is valid when the insurer gives no end date (15), and the claim filing window when a panel does not set its own (30 days).

## 2. Who can do what

| Permission | Meaning | Default roles |
|---|---|---|
| `insurance.view` | see insurers, panels, plans and a patient's cards | Receptionist, Accountant, Branch Manager, Owner |
| `insurance.manage` | add and change insurers, panels, plans, coverage rules, denial reasons | Branch Manager, Owner |
| `insurance.verify` | add a patient's card, record a check with the insurer | Receptionist, Branch Manager, Owner |
| `insurance.preauth` | request and record pre-authorisations | Receptionist, Branch Manager, Owner |
| `claims.create` | mark ready, cancel and close claims | Accountant, Branch Manager, Owner |
| `claims.submit` | make batches, mark sent, record the insurer's decision, appeal, send again | Accountant, Branch Manager, Owner |
| `claims.post_remittance` | record insurer payments and match them to claims | Accountant, Branch Manager, Owner |
| `claims.write_off` | write off an amount that will not be received; cancel a recorded payment | **Owner and Branch Manager only** |
| `insurance.reports` | insurance reports and CSV exports | Accountant, Branch Manager, Owner |

Technicians and pathologists have none. A per-user allow or deny in Settings > Users still works.

## 3. Setting up an insurer (once)

Menu **Insurance > Insurers and panels**.

1. **Add insurer.** Type: private insurer, TPA, government scheme (Sehat Sahulat style), employer self-funded, or takaful. The list is empty to begin with; the software ships no insurer names and no prices.
2. Open the insurer and **Add panel agreement**. This is the contract with that insurer:
   * dates it is valid;
   * prices: your standard prices, a separate price list (see Settings > Price lists), and/or a percentage off;
   * the patient's share (copay): none, a percentage, or a fixed amount;
   * when pre-authorisation is needed: never, only for tests marked as needing it, always, or when the bill is above an amount;
   * how many days the insurer takes to pay, how many days you have to send a claim, and how often you send batches.
3. **Add plan** under the panel (Gold, Silver, Staff...). A plan can have its own copay, a yearly limit and a per-visit limit.
4. **Coverage rules** (optional): mark tests the insurer does not cover, tests that need approval, or tests with their own agreed price. Everything else follows the panel.

### How the patient's share is worked out

The first of these that is set wins: the patient's own copay, then the plan's, then the panel's. Tests not covered are paid fully by the patient. If a yearly or per-visit limit is nearly used up, the insurer pays only what is left and the patient pays the rest; a notice says so. The limit year follows the card's validity dates.

## 4. At the counter

1. Open the patient. **Coverage** tab: **Add insurance card** (insurer and plan, policy number, member number, relation, valid dates). Optionally **Check with insurer** and note who confirmed it and the reference they gave (no online call is made: the check is recorded by hand).
2. **New order.** Choose the patient and the tests as usual. A card **Bill to insurance** appears when the patient has a card. Switch it on and you see, line by line: covered or not covered, the contract price, what the insurer pays, the copay, and **what the patient pays now**. Warnings appear in plain words (approval missing, limit used up, card not checked lately).
3. The payment box fills with the patient's share only. Confirm. The invoice is issued, a **draft claim** is opened for the insurer's share, and the receipt shows only the patient's part.

Insured orders cannot also carry a discount, coupon or corporate-client credit: one payer per order. A test that needs approval can still be billed to the patient; the claim simply cannot be marked ready until the approval is there.

### Pre-authorisation

**Insurance > Pre-authorisations > New request.** Choose the patient, the card and the tests, record the request. When the insurer answers, press **Record the answer**: approved or rejected, the approval code, the approved amount and how long it is valid. The next order finds a valid approval by itself. An approval caps the insurer's share; a rejected test is paid by the patient. Expired approvals are marked expired and shown on the dashboard a few days before.

## 5. Claims (accountant, manager)

Menu **Insurance > Claims**. Statuses:

`Draft` > `Ready to send` > `Sent` > `Received by insurer` > `Under review` > `Approved` / `Partly approved` / `Rejected` > `Partly paid` / `Paid` > `Closed`. A rejected or short-paid claim can be **appealed** or **sent again** with a reason, as many times as needed. A claim that was never sent can be cancelled; cancelling the order withdraws its claim.

1. **Mark ready to send.** Checked first: every test that needs approval has one, the same patient has no other claim for the same day (otherwise you must explain why it is not a duplicate), and the filing window has not passed (otherwise you must give the reason it is late).
2. **Insurance > Claim batches** lists what is ready per insurer. **Make a batch** gives you a cover letter with the line detail (PDF) and a CSV that opens in Excel. **Mark as sent** with the way it was sent (email, portal, courier, by hand) and a reference.
3. **Insurer received it** (their reference), then **Record the decision**: approved, partly approved (amount and reason per test) or rejected (choose the reason from the list of denial reasons).
4. Rejection reasons are a managed list (eligibility, coverage, pre-authorisation, documents, pricing, duplicate, late filing, clinical, other). The owner can add more.

## 6. Money from insurers

Menu **Insurance > Insurer payments > Record a payment.** Type the amount, the date, the cheque or bank reference, the bank account (the main bank account if left alone) and press **Fill oldest first**, or enter an amount for each open claim. Part payments are fine. If the insurer paid less than billed, enter the missing amount in **Short paid**. The same reference cannot be entered twice for an insurer. Money that is not matched to a claim yet stays as "Not yet matched" and can be matched later.

When a claim is not going to be paid in full, someone with `claims.write_off` uses **Write off** on the claim: contract difference, short payment or bad debt, with a reason. It is recorded with the person's name. A recorded payment entered by mistake can be cancelled by the same people.

## 7. What the books do (you never touch this)

| Event | Posted automatically |
|---|---|
| Insured order confirmed | Revenue at the contract price. The patient's part is owed by the patient; the insurer's part goes to **Receivables - Insurers & TPAs** |
| Patient pays the copay | Cash, card or bank goes up; the patient's balance goes down |
| Insurer payment recorded | Bank goes up, **Receivables - Insurers** goes down per claim. Unmatched money is held as an advance from the insurer |
| Write-off, contract difference or short payment | Debit **Insurance Contractual Adjustments** (a deduction from revenue), credit the insurer receivable |
| Write-off, bad debt | Debit **Bad Debts Written Off**, credit the insurer receivable |
| Order or test cancelled, payment cancelled | The opposite entries; the claim is withdrawn or recalculated |

The trial balance stays balanced, the insurer receivable in the books equals the unpaid claims, and the aging report ties to it. Existing labs get the two new accounts and their role mapping when the update is installed; the daily books and period locks apply as for any other entry.

## 8. Dashboard, aging and reports

* **Insurance** (dashboard): the claim funnel (not sent, ready, sent, decided, paid), what insurers owe by age (0-30, 31-60, 61-90, 90+ days from the service date), and things needing attention: claims whose filing window is closing or has passed, approvals about to end, payments past the credit period.
* **Insurance reports**: claims by status, why claims were rejected, what each insurer owes, aging, how fast each insurer answers and pays. Each has a CSV button. Filters are hidden until you press **Filters**.

## 9. FAQ

**Can a small lab ignore all this?** Yes. Leave the switch off and nothing changes.

**The patient has two cards.** Both are kept; the order screen lets you choose which one to bill.

**An approval expired before the patient came.** Ask the insurer again: record a new request. Until then the test shows "Approval missing" and the claim cannot be made ready.

**The card has expired or the limit is used up.** The order screen says so and does not allow billing that card; the patient pays or you add a valid card.

**We typed a wrong remittance.** Cancel the payment (owner or manager) and enter it again; the claims return to unpaid.

**Does it connect to the insurer online?** No. Checking a card and pre-authorisation are recorded by hand. The code has a place to plug an online checker in later (`EligibilityGateway`), and it makes no network call today.

**Are there insurer names or price lists included?** No. Only the list of denial reasons and the five insurer types. The demo lab, when seeded, has a few invented example insurers for screenshots.

## 10. Not included (on purpose)

Online eligibility and pre-authorisation with insurers, EDI or insurer-specific file formats (the CSV is a plain bundle), automatic reading of remittance advice files, multi-currency, secondary insurance (a second payer after the first), and approval workflows with more than one approver for write-offs.
