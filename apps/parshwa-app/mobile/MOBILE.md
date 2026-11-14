# Parshwa phone apps (Android + iPhone)

The customer shop, packaged as real apps with **Capacitor**. The shop's files live inside the app; orders,
products and photos come from the live website's API. The admin panel and the delivery partner app stay on the web.

```
mobile/
  capacitor.config.json   app name, bundle id (com.parshwatrading.shop), splash, push
  site.txt                the live website the app talks to (https://…)
  scripts/build-web.sh    copies ../public (shop only) into www/ and points it at site.txt
  resources/              icon + splash sources (replace with the client's logo, then `npm run assets`)
  android/                Android Studio project
  ios/                    Xcode project
  STORE-LISTING.md        every text and answer for Google Play and the App Store
```

> **Decide before the first upload, then never change:** the bundle id `com.parshwatrading.shop`
> (in `capacitor.config.json`, `android/app/build.gradle` and the Xcode project). Stores tie the app to it forever.

---

## 0. One-time setup on the Mac

1. **Node 22** (`node -v`). Install from nodejs.org if missing.
2. **Android Studio** (developer.android.com/studio). Open it once and let it install the Android SDK.
3. **Xcode** from the Mac App Store (large download). Open it once, accept the licence, then
   *Xcode → Settings → Accounts → +* and sign in with the client's Apple Developer account.
4. In this folder: `npm install`

## 1. Point the app at the live website

```bash
echo https://jspaccounts.online > site.txt     # or the client's final domain
npm run sync                                   # builds www/ and copies it into both apps
```

Run `npm run sync` again every time the shop's code (`../public`) changes.
The website must already be running the matching server code (account deletion, push, app access).

## 2. Icon and splash (when the client's logo arrives)

Replace these with the real artwork (PNG, no transparency on `icon-only.png`), then run `npm run assets`:

| File | Size | Use |
|---|---|---|
| `resources/icon-only.png` | 1024×1024 | iPhone icon and fallback |
| `resources/icon-foreground.png` + `icon-background.png` | 1024×1024 | Android adaptive icon (logo inside the middle 66%) |
| `resources/splash.png` / `splash-dark.png` | 2732×2732 | splash screens (logo in the centre) |
| `resources/store-icon-512.png` | 512×512 | Google Play listing icon |
| `resources/feature-graphic-1024x500.png` | 1024×500 | Google Play feature graphic |

## 3. Push notifications (Firebase, free)

1. console.firebase.google.com → **Add project** (client's Google account) → name it "Parshwa".
2. **Add app → Android**, package name `com.parshwatrading.shop` → download **google-services.json**
   → put it in `android/app/google-services.json` (never commit it).
3. **Add app → iOS**, bundle id `com.parshwatrading.shop` → download **GoogleService-Info.plist**
   → drag it into Xcode under *App/App* (tick "Copy items if needed"; never commit it).
4. **Apple push key:** developer.apple.com → Certificates, IDs & Profiles → **Keys → +** → tick
   *Apple Push Notifications service (APNs)* → download the `.p8` file (only once!) and note the Key ID and Team ID.
   Firebase → Project settings → **Cloud Messaging → Apple app configuration → Upload** the `.p8` with those IDs.
5. **Firebase in Xcode:** `npm run ios` opens Xcode. *File → Add Package Dependencies…* → paste
   `https://github.com/firebase/firebase-ios-sdk` → *Up to Next Major* → add **FirebaseMessaging** (and FirebaseCore)
   to the **App** target. The app's code already handles the rest.
6. **Server key:** Firebase → Project settings → **Service accounts → Generate new private key** (JSON).
   Upload it to the server **outside the website folder**, e.g. `~/domains/<site>/parshwa-server/firebase.json`,
   `chmod 600`, and add to `parshwa-server/config.php`:
   ```php
   'fcm' => ['service_account' => __DIR__ . '/firebase.json'],
   ```
   Admin → Settings → *Phone apps* then shows **App notifications: Connected**.

## 4. Android: test, then release

```bash
npm run android        # builds, syncs and opens Android Studio
```
* **Test on a phone:** enable Developer options + USB debugging on an Android phone, plug it in, press ▶ Run.
* **Upload key (once):** Android Studio → *Build → Generate Signed App Bundle → Create new…* Save the `.jks` file
  **outside this folder**, write the passwords down, and **back up the .jks in two safe places**.
  Then create `android/keystore.properties` (never commit it):
  ```
  storeFile=/Users/you/keys/parshwa-upload.jks
  storePassword=…
  keyAlias=upload
  keyPassword=…
  ```
* **Release build:** `cd android && ./gradlew bundleRelease` →
  `android/app/build/outputs/bundle/release/app-release.aab`.
* **Each new release:** raise `versionCode` (1, 2, 3…) and `versionName` ("1.0.1") in `android/app/build.gradle`.
* Play Console → your app → **Testing → Internal testing → Create release** → upload the `.aab`
  (accept **Play App Signing**) → add testers' emails → install from the link on real phones.
  When it works: **Production → Create release** with the same `.aab`.

## 5. iPhone: test, then release

```bash
npm run ios            # builds, syncs and opens Xcode
```
* Xcode → *App* target → **Signing & Capabilities**: Team = the client's company, *Automatically manage signing*.
  Click **+ Capability → Push Notifications** if it is not listed (the entitlement file is already there).
* **Test:** plug in an iPhone, choose it at the top, press ▶ (enable Developer Mode on the phone when asked).
* **Each new release:** raise *Version* (1.0.1) and *Build* (2, 3…) under *General*.
* **Upload:** choose *Any iOS Device (arm64)* → *Product → Archive* → *Distribute App → App Store Connect → Upload*.
* App Store Connect → **TestFlight**: the build appears in ~15 minutes; install it with the TestFlight app.
  When it works: **App Store** tab → add the build to version 1.0 → *Submit for Review*.

## 6. Before you press "Submit"

- [ ] Website on its final domain; `site.txt` points to it; `npm run sync` run after the last change
- [ ] SMS login codes live (`otp.mode = sms`), **reviewer login** set in Admin → Settings → *Phone apps*
- [ ] Shop details filled in Admin → Settings: company name, address, GSTIN, support phone and **support email**
- [ ] Privacy, terms and delete-account pages open on the website (Admin → Settings → *Phone apps* links)
- [ ] Push works on both phones (place an order, accept it in Admin, see "Order confirmed ✅")
- [ ] Account deletion works (Profile → Delete my account)
- [ ] Tested on a small/cheap Android phone and an iPhone: login, address with location, order, coupon, UPI app opens, cancel, return
- [ ] Store texts, screenshots and answers from `STORE-LISTING.md` entered

## Updating the apps later

* **Prices, products, banners, coupons, settings:** change them in Admin. No app update needed.
* **Shop screens or features changed (`../public`):** `npm run sync`, raise the version numbers, upload new builds
  to both stores (Google: hours to a day, Apple: 1–2 days).
* **Server-only changes:** deploy to the website as usual; the apps pick them up immediately.
