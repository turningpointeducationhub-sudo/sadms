# P30 — checks after deployment

Technical verification (tools/4) is not confirmation on a phone. Rollback target: P32 (`tools/9_rollback.sh <backup> --check` first). Record each row in `DEPLOYMENT_LOG.md`; leave anything not
done marked **pending**. Demo Exec's incident is resolved only after section B is done on his phone, in his chosen language.

## A. Owner — look only

| # | Check | Expected |
|---|---|---|
| A1 | Sign-in page on a phone set to Hindi (never chose before) | SADMS in हिंदी; English / हिंदी / मराठी buttons on the sign-in card |
| A2 | After sign-in, bottom bar → "भाषा · Language" → मराठी; reload; then English; reload | the choice stays after each reload |
| A3 | Sign out and sign in | the chosen language stays |
| A4 | Chrome: is a "Translate" offer or "Translated" shown for sadms.shop? | normally not offered; if a translation is forced, an amber warning in हिंदी / मराठी / English appears at the top |
| A5 | Ask SADMS (Help) → its own language buttons | the assistant keeps its own setting (separate) |
| A6 | Bill / Challan / Invoice PDF and an Excel export | still English, unchanged |
| A7 | (P31, included) New Order → shop list on a phone: scroll the list, search, search for a shop that does not exist | "+ नई दुकान जोड़ें" / "+ नवीन दुकान जोडा" / "+ Create New Retailer" stays visible directly below the list every time; a new search starts the list from the top; the button opens the New retailer form |
| A8 | Admin dashboard (owner login) | P32's Today's Bookings cards still shown, unchanged |
| A9 | Phone with a large text size (Android Settings → Display → Font size, larger): Retailers → New retailer, scroll the form, then **Cancel** (nothing is saved) | the whole form box is on the screen, its fields scroll inside it, Cancel and the green/blue save button are both visible and tappable; text is not made smaller |

## Existing records

`SO/2026-27/02261`, `SO/2026-27/02262`, `RTL742539` and `RTL755971` are not changed by P30 or by these checks; their business
purpose is the owner's decision.

## B. Coordinated real workflow on Demo Exec's phone (one real retailer + one real order the business wants)

| # | Step | Expected |
|---|---|---|
| B1 | Open sadms.shop. If Chrome shows "Translated" or SADMS shows the amber warning: ⋮ → Translate → turn off / "Never translate this site" | no translation; record what was shown |
| B2 | Sign in; bottom bar "भाषा · Language" → हिंदी (or मराठी) | SADMS in his language; stays while moving between screens |
| B3 | New Order → नई दुकान जोड़ें → fill → दुकान जोड़ें **once** | "दुकान जोड़ दी गई है।"; the shop appears once |
| B4 | Take order → add products → change a quantity → ऑर्डर की जाँच करें → ऑर्डर दें **once** | "ऑर्डर SO/… दर्ज हो गया है।"; order page in his language |
| B5 | Reload; close and reopen SADMS; sign out and in | same language every time; no "कुछ गड़बड़ हो गई" screen |
| B5a | Only if B3/B4 showed an error or the "कुछ गड़बड़ हो गई" screen: change nothing; reopen the form/New Order | the same data comes back with "…शायद पहले ही…" (may already be saved) — first tap "ऑर्डर इतिहास देखें" / check Retailers; tap the save button again only if it is not there; nothing is sent by itself |
| B5b | Only if a notice says SADMS did not get an answer more than 6 hours ago: tapping the save button sends nothing | check Order History / Retailers first; choose "ऑर्डर इतिहास में नहीं है — नया ऑर्डर दें" / "दुकानों की सूची में नहीं है — नई दुकान के रूप में सेव करें" only if it is not there |
| B6 | Office checks Orders and Retailers (read-only) | exactly one new retailer and one new order from B3/B4 |
