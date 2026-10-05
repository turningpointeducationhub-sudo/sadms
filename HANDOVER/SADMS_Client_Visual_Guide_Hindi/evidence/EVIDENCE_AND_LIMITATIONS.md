# SADMS Client Visual Guide (Hindi): evidence and limitations note

**Inspection date:** 2026-10-05
**Prepared by:** Turning Point Infotech Pvt. Ltd.

**Status:** this is a guide, not an acceptance certificate. Final client acceptance and handover ownership have not been confirmed.

## 1. What the guide is based on

### Production code baseline (read-only inspection, 2026-10-05; nothing was changed)

- **Backend**
  - PHP 8.2.33.
  - All 92 of 92 backend source files are identical to the local source.
  - Migration ledger: 29.
  - Database: MariaDB 11.8.9, 64 tables.
- **Frontend**
  - Live index `67e03b42…`.
  - The local source, including the deployed LoginPage `aa38bfb7`, reproduces this index exactly.
- **Releases live in production**
  - P18: security fixes. The authenticated check passed 23 of 23 for the Driver and Super Admin roles.
  - P20: notification toasts.
  - P21: driver Delivered screen, deployed 2026-10-02.
  - CA / Tally Export with the invoice issue snapshot, deployed 2026-10-04.
- **Local-only change:** the LoginPage placeholder "Enter your email or mobile number" (`9b22c21d`). It is not deployed.
- **Proposal, not deployed:** P19, which would block Super Admin cancellation after dispatch or invoicing.
- **Source repository**
  - Private Git repository, commit `954dba32`.
  - This commit **predates** P20, P21 and CA / Tally Export, so the repository does not yet contain the latest deployed source.

### Production counts used in the guide (counts only; no personal data)

- **Orders:** 1,369 in total.
  - PENDING 60.
  - APPROVED 112.
  - PACKED 49.
  - DISPATCHED 72.
  - OUT_FOR_DELIVERY 839.
  - DELIVERED 19.
  - CANCELLED 218.
- **Invoices:** 1,119 in total. Only 2 of them carry the new buyer snapshot.
- **Payment rows:** 4, all reversed.
- **Zero records** for each of: credit notes, refunds, closures, returns and driver delivery collections.
- **Retailers:** 1,086. None has a credit limit.
- **Vehicle plans:**
  - Draft 1.
  - Planned 3.
  - Dispatched 6.
  - Completed 1.
  - Cancelled 2.
- **Accounts:**
  - SUPER_ADMIN: 1 active.
  - SALES_EXECUTIVE: 14 active.
  - DRIVER: 1 active, 1 suspended.
  - RETAILER: 1, suspended.
- **Settings not configured:**
  - Company GSTIN and address.
  - UPI details.
  - Active incentive scheme.
  - Targets after 2026-08-31.

### Backup state (verified read-only on 2026-10-05 at 08:45 UTC)

- The daily set for 2026-10-04 completed with status SUCCESS.
- The Google Drive off-site copy was VERIFIED.
- The health check reported 0 problems.
- The weekly digest ran on 2026-10-04.
- The last restore test passed on 2026-09-29. The next one is due by 2026-10-29.
- Pruning is intentionally disabled.

## 2. How the worked examples were produced

- `guide_scenarios_harness.php` and `guide_scenarios_router.php` ran the production-identical API source against an **isolated MariaDB 11.8** database (`sadms_visual_guide`). No production data was used.
- All data in the examples is fictional:
  - Organisation: Demo Distributors.
  - Shop: Demo Store.
  - Product: Demo Product.
  - People: Demo Admin, Demo Driver and Demo Executive.
- The example incentive scheme (₹1 per KG) is fictional, because production has no active scheme.
- `scenarios.jsonl` is the raw output. Section 7 of the PDF is generated from it by `src/gen_scenarios.py`, so the tables contain no hand-typed figures.
- Scenarios covered:
  - A: full delivery, cash.
  - B: balance, collected later.
  - C: partial delivery.
  - D: later delivery.
  - E: closure and credit note.
  - F, F2, F3: refused deliveries.
  - G: cancellation before dispatch.
  - H: cancellation after dispatch.
  - I: cheque cleared.
  - I2: cheque bounced.
  - J: advance payment, credit note and refund.
  - K: credit limit.
  - T and T2: GST.
  - R: rate-change request.

## 3. Evidence labels used in the guide

| Label | Meaning |
|---|---|
| लाइव | Deployed, and matched against production on 2026-10-05. |
| परीक्षण | Run on the isolated copy with fictional data. |
| कोड | Confirmed by reading the source only. |
| केवल स्थानीय | Exists in the local source only; not deployed. |
| प्रस्ताव | Proposal only; not available. |
| असत्यापित | Not verified in this guide. |
| निष्क्रिय | Present in the code but not set up, or not in use, in production. |

## 4. Not verified in this guide

- **Sales Executive production screens.** I did not sign in with employee accounts, to avoid disrupting their sessions.
- **Retailer production screens.** The only Retailer account is suspended.
- **Driver production use of P21.** No real driver has used the P21 screen yet: production has 0 delivery collections.
- **Company Settings save.** I did not check whether "Saving is not available yet" appears in production. It depends on legacy seller snapshots.
- **First real dispatch after the snapshot release.** The snapshot and PDF from the first real dispatch have not been checked yet.
- **CA test import into Tally.** Batch B0001 was generated but has not been imported.

## 5. Known workflow limitations (from code and tests)

1. **Closed-shortfall orders stay OUT_FOR_DELIVERY.** They never reach DELIVERED and earn no incentive (examples E, F and J).
2. **Fully refused orders have no Release button.** After Cancel Delivery, the order stays DISPATCHED. The only screen route is:
   1. Out for Delivery button.
   2. Close Remaining Quantity.
   3. Credit note.

   Release for redelivery worked only through the API (example F2). The Release button appears only when the state is PARTIAL.
3. **Office cancellation after dispatch keeps the invoice.** It is still allowed: stock is restored, but no credit note is created (example H). P19 is pending a decision.
4. **No retry on the same trip.** A second delivery attempt on the same trip is refused (example F3).
5. **No Reject button.** REJECTED status exists only through the API.
6. **UPI is not bank-verified.** A driver's UPI entry is not checked against the bank.
7. **Reversal after refund.** A payment can be reversed after a refund without any warning.
8. **Idempotency key reuse.** Reusing a payment idempotency key with a different payload can return the earlier result. This is an earlier technical finding.
9. **Retailer can read any shop.** A RETAILER can read any shop's record through `/retailers/{id}`, because `RetailerController::scope()` filters only SALES_EXECUTIVE. Fix this before enabling retailer logins.
10. **Sales figures are not net.** Sales Reports and the Dashboard use ordered line value. Credit notes and undelivered quantities are not deducted.
11. **Legacy invoices use current buyer details.** Invoices issued before the snapshot release use the current retailer record, and CA export flags them as "legacy".

## 6. Safety

- **No changes.** I did not modify any application code, production data, permissions, accounts or configuration. Nothing was deployed and no migrations were run.
- **No sensitive data in the guide.** The PDF and its sources contain no passwords, tokens, server addresses, real phone numbers or customer details.
