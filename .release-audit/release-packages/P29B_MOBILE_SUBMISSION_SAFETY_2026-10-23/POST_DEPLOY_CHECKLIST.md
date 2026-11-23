# P29b — checks after deployment

Technical verification (tools/6, signed out, read-only) is not confirmation on a phone. Record each row in `DEPLOYMENT_LOG.md`;
leave anything not actually done marked **pending**. The incident is not resolved until row B6 is done on Demo Exec's phone.

## A. Owner, signed in — look only, nothing is saved

| # | Check | Expected |
|---|---|---|
| A1 | Orders list, a known order, Retailers list, the Shop-wise Order Report | the same as before P29b |
| A2 | New Order → pick a shop → Submit Order → **do not** place it; Back | nothing saved; screens as before |
| A3 | Retailers → New retailer → fill only the shop name → Create retailer | "Please correct the highlighted fields." and the messages appear **under** Beat/Mobile/Address/City; nothing saved; the typed name stays |

## B. One coordinated real check on Demo Exec's phone (the field confirmation)

Only with the owner's agreement, at a time the owner chooses — it creates **one real retailer and one real order** that the
business actually wants (no dummy records). Note the time first.

| # | Step on Demo Exec's phone | Expected |
|---|---|---|
| B1 | Open sadms.shop; look at Chrome's address bar / ⋮ menu → is a "Translated" indicator shown? (record yes/no and the language) | recorded |
| B2 | Sign in | Dashboard (if a "Something went wrong" screen appears: screenshot — it now says whether the browser is translating) |
| B3 | New Order → Create New Retailer (a real new shop) → Create retailer **once** | "Retailer created."; the shop appears once in Retailers |
| B4 | Take order for that shop → Submit Order → Place Order **once** | "Order SO/… placed." and the order page opens |
| B5 | Only if B3/B4 showed an error: change nothing, tap the same button again once | either created, or "…already saved/placed by your earlier tap — not saved twice" |
| B6 | Office checks Orders and Retailers (read-only) | exactly one new retailer and one new order from B3/B4 |

If he uses Chrome translation (B1 yes) the crash screens may still appear in B2–B4 — that is the translation problem P30
removes; P29b's part is that nothing is saved twice and the screen says to check first.

## C. Existing records from 2026-10-23 (no action by the tools)

`SO/2026-27/02261` (RTL000001 "hitesh", 2 lines, ₹1,204), `SO/2026-27/02262` (RTL529440, same 2 lines, ₹1,204), retailer
`RTL742539` "a" — saved during the trouble. The owner decides whether they are wanted; P29b changes none of them.
