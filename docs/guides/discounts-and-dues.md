# Discounts, free of charge, and dues

## Kinds of discount

Settings > Discounts (needs `settings.update` and `discounts.approve`). A new lab starts with Senior citizen, Staff and family, Doctor's request, Needy patient and Free of charge. Each kind has:

- a usual size, filled in when it is picked at the counter;
- **At most %**: nobody gives more with that kind, approvers included;
- a switch to stop offering it. Discounts already given keep their kind.

"Free of charge" is a kind of 100%. A fully free invoice is settled at once: nothing is due and held reports go out. The home collection charge is not discounted.

## Who may give how much

1. A limit written on the person (Users > the person > Discount limit) decides, for approvers too.
2. Otherwise whoever holds `discounts.approve` has no limit.
3. Otherwise the limit of the role (Settings > Discounts), as a percentage and, if wanted, an amount.

Above the limit nothing is taken off: the order is made at full price and the request waits in Billing > Approvals for another person. All discounts given by hand on one invoice count together, so several small ones cannot pass the limit.

A discount is given on the New order screen ("Coupon or discount") or later from the invoice's menu ("Give a discount"). It cannot be combined with insurance.

## Dues

Money > Dues lists every patient with unpaid invoices, one row each, in the branches the person works in. Corporate accounts and the insurer's share are not here.

- **Take payment**: one amount; the oldest invoice is settled first and each invoice gets its own receipt. Cash needs an open shift.
- **Promise or note**: with a date the patient leaves "To collect" until that day; if it passes unpaid the row shows under "Not kept".
- **Remind on WhatsApp**: sent by the lab's connected account, at most once a day; without one, WhatsApp opens with the text ready to send.

Addresses: `GET /billing/dues`, `GET /lab/dues/{patient}`, `POST /lab/dues/{patient}/collect|follow-up|remind`, `POST /lab/invoices/{invoice}/discount`, `GET /lab/discount-types`, `GET|PUT /settings/discounts`.
