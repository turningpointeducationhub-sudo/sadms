# Store listing pack: Parshwa Trading Company

Copy these into Google Play Console and App Store Connect. Replace **[brackets]** with the client's details.
Character limits are in brackets after each field.

**Links (live website):**
- Privacy policy: `https://[domain]/privacy.html`
- Terms: `https://[domain]/terms.html`
- Account deletion: `https://[domain]/delete-account.html`
- Support / marketing: `https://[domain]/`
- Support email: **[support email]** (also set it in Admin → Settings)

---

## Texts (both stores)

**App name** (30): `Parshwa: Grocery Delivery`
**Subtitle, Apple only** (30): `Daily essentials, on your time`
**Short description, Google only** (80):
`Order groceries & daily essentials. Pick a delivery slot. Pay by UPI or cash.`

**Promotional text, Apple only** (170):
`Fresh offers every week. Order staples, snacks, dairy and household items and get them delivered at the time you choose.`

**Full description** (4000):
```
Parshwa Trading Company brings your daily essentials to your door, at the time that suits you.

WHY PARSHWA
• Hundreds of everyday products: staples, dry fruits, snacks, dairy, beverages, personal and home care
• Choose your delivery slot: today or the next few days, in 2-hour windows
• Prices below MRP, clearly shown with the per-kg rate
• Free delivery above the minimum order

EASY ORDERING
• Search, filter by price, pack size and brand
• "Buy again" from your past orders in one tap
• Apply coupons and see your savings before you pay

PAY YOUR WAY
• Pay online with any UPI app (Google Pay, PhonePe, Paytm, BHIM)
• Or pay on delivery: cash or UPI at the door

KNOW WHERE YOUR ORDER IS
• Live order status: confirmed, packed, out for delivery, delivered
• Notifications at every step
• See how many deliveries are before yours

HASSLE-FREE RETURNS
• Hand back a damaged item at the door, or ask for a return in the app
• Refunds by UPI or cash

Your data stays private: we never sell it, and you can delete your account at any time from Profile.

Delivering in [city / areas]. Questions? Call [support phone] or email [support email].
```

**Keywords, Apple only** (100, comma separated, no spaces):
`grocery,kirana,delivery,daily essentials,dry fruits,staples,atta,dal,UPI,home delivery,shopping`

**What's new / release notes** (first version):
`First release: order groceries, choose a delivery slot, pay by UPI or cash, track your order and get notifications.`

---

## Google Play Console

| Setting | Answer |
|---|---|
| App or game | App |
| Free or paid | Free |
| Category | Shopping |
| Contact email / phone / website | [support email] / [support phone] / https://[domain]/ |
| Privacy policy | https://[domain]/privacy.html |
| **App access** | *All or some functionality is restricted* → add instructions: **"Log in with phone [review phone], code [review code]. This test account can browse and place orders (choose Pay on delivery)."** |
| Ads | No, the app does not contain ads |
| Content rating (IARC questionnaire) | Category *Shopping / All other app types*. Answer **No** to violence, sexuality, language, controlled substances, gambling. Users interact/share content: **No**. Shares location: **No** (location stays with us for delivery). Digital purchases: **No**. → rated *Everyone / 3+* |
| Target audience | **18 and over** (keeps the app out of the Families programme) |
| News app | No |
| Government app | No |
| Financial features | *My app doesn't provide any financial features* (UPI payment happens in the customer's own UPI app) |
| Health | No health features |
| **Account deletion** | *Users can create an account* → Yes. Deletion link: https://[domain]/delete-account.html. In-app: Profile → Delete my account |

### Data safety form (Google)

*Does your app collect or share user data?* **Yes.** *Is all data encrypted in transit?* **Yes.**
*Can users request deletion?* **Yes.**

| Data type | Collected | Shared | Optional? | Purpose |
|---|---|---|---|---|
| Personal info → **Name** | Yes | No | Optional | App functionality (delivery) |
| Personal info → **Phone number** | Yes | No | Required | Account management, app functionality |
| Personal info → **Address** | Yes | No | Required | App functionality (delivery) |
| Location → **Precise location** | Yes | No | Optional | App functionality (fill delivery address) |
| Financial info → **Purchase history** | Yes | No | Required | App functionality |
| App info → **App interactions** (ratings) | Yes | No | Optional | App functionality |
| Device or other IDs (push token) | Yes | No | Optional | App functionality (order notifications) |

"Shared" means given to a third party for their own use; service providers working for you (hosting, SMS, Firebase) do not count as sharing.

### Graphics (Google)
- App icon 512×512: `resources/store-icon-512.png`
- Feature graphic 1024×500: `resources/feature-graphic-1024x500.png`
- Phone screenshots: at least 2, ideally 6, portrait (see *Screenshots* below)

---

## App Store Connect (Apple)

| Setting | Answer |
|---|---|
| Bundle ID | com.parshwatrading.shop |
| SKU | PARSHWA-IOS-1 |
| Primary / secondary category | Shopping / Food & Drink |
| Age rating | Answer **None** to everything → **4+** |
| Price | Free |
| Availability | India only (first release) |
| Content rights | Does not contain third-party content you lack rights to |
| Support URL / Marketing URL | https://[domain]/ |
| Privacy policy URL | https://[domain]/privacy.html |
| Copyright | 2026 [Legal company name] |
| Export compliance | Already answered in the app (standard HTTPS only, `ITSAppUsesNonExemptEncryption = NO`) |

### App Privacy ("nutrition label")

*Do you or your third-party partners collect data?* **Yes.** For every type below: **Linked to the user: Yes · Used for tracking: No · Purpose: App Functionality**.

- Contact Info → **Name**, **Phone Number**, **Physical Address**
- Location → **Precise Location** (only when the customer taps "Use my current location")
- Purchases → **Purchase History**
- User Content → **Other User Content** (product ratings, return notes)

Not collected: email, health, financial info (no card or bank details), contacts, browsing history,
advertising data, device ID for tracking.

### App Review information (most important)

**Sign-in required:** Yes
- User name: **[review phone]**
- Password: **[review code]**

**Notes for the reviewer** (paste):
```
Parshwa Trading Company is a grocery delivery shop in [city], India. Customers log in with their mobile number and a
one-time SMS code. For review, use the test number above: enter it, tap Send code, then enter the code above (no SMS is sent).

You can browse, add items, apply coupon [coupon code, if any], and place an order with "Pay on delivery". The app
sells physical goods only; online payment opens the customer's own UPI app (outside our app), so In-App Purchase does
not apply.

Native features: order status push notifications, location to fill the delivery address, haptics and offline notice.
Account deletion: Profile → Delete my account (type DELETE).
Contact: [name], [phone], [email].
```

### Screenshots (Apple)
- **6.9" iPhone** (1320×2868), 3 to 10 images. The app is iPhone-only, so no iPad screenshots are needed.

---

## Screenshots

`node scripts/screenshots.mjs` takes the screenshots for both stores from the live website (after the review login is set):

```bash
cd mobile
npm i -D playwright@1.64.1 && npx playwright install chromium
PTC_SITE=https://[domain] REVIEW_PHONE=[review phone] REVIEW_CODE=[review code] node scripts/screenshots.mjs
```

Before running it, log in once in the shop with the reviewer number and **save a delivery address** and place one
"Pay on delivery" test order (then cancel it in Admin), so the checkout and tracking screens look complete.

It saves `store-screenshots/play/*.png` (1080×2340) and `store-screenshots/apple/*.png` (1320×2868): home, a category,
a product, the cart, checkout with a coupon, and order tracking. Check them before uploading. Real product photos make
the biggest difference.

---

## After approval

- Google: *Production → Countries: India → Roll out*. It appears in Play within hours.
- Apple: choose *Manually release* to control the launch day, or *Automatically release*.
- Put the store badges and links on the website and on WhatsApp/Instagram posts.
