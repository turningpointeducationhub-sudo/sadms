# SADMS Help Assistant (P22)

**Status:** built and tested locally only (2026-10-07). **Not deployed.**

## 1. What it is

The SADMS Help Assistant is **guided help with live SADMS information**. It is **not generative AI**:

- It does not use an AI service, an API key, a paid model or any outside service.
- It makes no outbound internet requests.
- It runs entirely on the existing SADMS hosting (PHP + MariaDB).

It is available to **Admin**, **Sales Executive** and **Driver**. Retailers do not see it.

It works in three ways:

| How | What happens |
|---|---|
| **Buttons first** | Each role sees its own quick actions. Each answer offers follow-up buttons: pick an order, pick a shop, see how much can be collected, and so on. |
| **Typed text, as a convenience** | Common English, Hindi, Marathi and Romanized phrases are matched with reviewed rules and synonyms. They lead to the same lookups the buttons use. |
| **Fixed answers** | Every answer is a reviewed template in all three languages, filled with real figures from existing SADMS calculations, or a reviewed help article. Nothing is made up. |

It **never changes anything**:

- It cannot create, approve, dispatch, deliver, cancel, record or edit any business record.
- Its buttons only open existing SADMS screens, where the user does the normal action.
- The only things it stores are each user's language choice, their own conversations, and request counts.

### Labels users see

| Label | Meaning |
|---|---|
| **"Guided help • Live SADMS data"** + "Checked: … — time" | The answer was read from the live SADMS database just now, inside the user's permissions. |
| **"Guided help"** + "Help topic: …" | Fixed help text. No live lookup happened, and no check time is shown. |

### Entry points

| User | Where to open it |
|---|---|
| Admin / Sales Executive, phones and tablets | The **Help** half of the bottom bar |
| Admin / Sales Executive, desktop | The **Help** button in the header |
| Driver | The **Help** button in the header, and also the **Help** button inside the Delivered screen |

The panel never covers page buttons or notifications:

- **Desktop:** it is a side panel, and the page moves left to make room.
- **Phones:** it is a sheet that starts below the notification band and stops above the bottom bar.
- **Delivered screen:** it opens as a layer, so quantities, reason, payment and proof entries are kept exactly as typed.
- **Long values:** amounts and instructions are always shown in full.

Every answer has **Back**, **Main menu** and **Start again**.

- **Back** repeats the previous step with fresh, re-permissioned data.
- **Main menu** shows the role's quick actions again.
- **Start again** clears the conversation.

## 2. Supported topics by role

All live answers are limited to what the user's own screens allow:

- **Admin:** their own company only.
- **Sales Executive:** their own shops and orders only.
- **Driver:** their own trips only.

### Admin

| Quick action | What it does |
|---|---|
| **Find an order** | Shows the latest orders, or lets you type a number. The answer gives status, billed / received / outstanding, any pending driver cheque (shown separately — not a payment), and the last delivery attempt. Buttons: how much can be collected, why it is not moving. |
| **Check a retailer balance** | Lists shops with money due, largest first, or a shop you type. The answer gives the outstanding amount by order, pending cheques, and credit limit / used / available. |
| **Pending orders** | Open orders by status. Each order can be opened. |
| **Why is an order blocked?** | For a **new order**, pick a shop: inactive shop or credit limit (limit, used, room left; a typed ₹ amount is checked). For an **existing order**, pick it: the status explanation, a pending rate-change request, and what you can change it to. |
| **CA/Tally export help** | Choose this month or last month. Shows the live export check: invoices, blocked invoices, error and warning codes with example invoices, and the next step. |
| **UPI setup help** | Whether business UPI details are set, the exact setup steps, and a reminder that showing a QR is not payment confirmation. |
| **Today's summary** | Orders created, payments recorded and delivery attempts, for today (India time; the date is shown). |
| **All help topics** | All help topics an Admin may read. |

### Sales Executive

| Quick action | What it does |
|---|---|
| **My orders** | Your latest orders. |
| **My pending orders** | Your open orders. |
| **My retailer balances** | Your shops with money due. |
| **Why is my order blocked?** | Same as Admin, for your shops and orders. It also explains when Cancel is not available to you because an invoice exists. |
| **How to use the sales screens** | Placing an order, order statuses, recording a payment, pending cheques, returned goods, credit notes, shop balances, attendance and beat. |

### Driver

| Quick action | What it does |
|---|---|
| **My assigned trips** | Your trips, with how many orders are to deliver, delivered, partly delivered and cancelled. |
| **Remaining deliveries** | What is still to deliver, with a "how much can be collected" button per order (the server's own delivery quote). |
| **Full delivery / Partial delivery / Cancel delivery** | Step-by-step help that quotes the real button names. |
| **Cash / UPI / cheque / balance help** | Rules at the door. A cheque counts only after it clears. UPI is as entered and is not checked with the bank. |
| **Returned goods** | Where returns are recorded. |

Inside the Delivered screen, the current order is the context.

### Example typed questions

| Language | Example |
|---|---|
| English | "How much does Sharma Kirana owe?" |
| English | "Why can't I place a ₹200 order for Ganesh?" |
| English | "Status of SO/2026-27/00011" |
| English | "Customer accepted 7 out of 10 bags" |
| English | "Why is the UPI QR not showing?" |
| Hindi | "Sharma ka kitna baki hai?" |
| Hindi | "मेरे कौन से ऑर्डर लंबित हैं?" |
| Hindi | "ग्राहक ने 10 में से 7 बैग लिए" |
| Marathi | "Ganesh ची ऑर्डर का होत नाही?" |
| Marathi | "ग्राहकाने 10 पैकी 7 बॅग घेतल्या" |
| Marathi | "UPI QR ka disat nahi?" |

When several shops, orders or topics match, it asks which one and lists only records the user may see. It never guesses.

When it cannot answer, it says so and shows the topic buttons.

## 3. Settings

All settings are in `apps/api-php/.env`. All are optional, and **no key is needed**.

| Setting | Default | Meaning |
|---|---|---|
| `ASSISTANT_MODE` | `guided` | Set to `off` to switch the assistant off. The rest of SADMS is unaffected. |
| `ASSISTANT_MAX_INPUT_CHARS` | 300 | Longest typed question. |
| `ASSISTANT_RATE_PER_USER_HOUR` | 120 | Requests per user per hour. |
| `ASSISTANT_RATE_PER_TENANT_DAY` | 5000 | Requests per company per India-time day. |
| `ASSISTANT_RETENTION_DAYS` | 90 | How long conversations are kept. |

There is no AI cost. The only cost is a few ordinary database reads per tap, on the existing server.

## 4. Security

**Identity.** Every request re-checks the login token, that the user is active, the single-device session, the role and the company (`public_html/index.php`, `Auth`). A suspended user is refused on the next tap.

**Actions.** Button actions are validated before any lookup runs:

- The topic must be allowed for the role. For example, a Sales Executive cannot run the CA export check, and a Driver cannot look up shop balances.
- Parameters are checked against strict patterns: order number, shop name or code, period, dates, topic, amount.

**Lookups.** There are 12 narrow read-only lookups (`src/Assistant/Tools.php`):

- Each uses the same scope as the app's screens: `Auth::orderScope`, the Retailers scope, or the driver's own trips. Anything outside that scope is reported as "not found".
- Each gets its money figures from the existing services: `PaymentService::summaryForOrder`, `OrderFinancialPosition`, `RetailerExposure`, `DeliveryCollectionService::pendingChequeTotal`, `DriverPortalService::deliveryQuote` and `CaSalesExportService::preview`. The assistant has no money formula of its own.

**History never leaks.**

- Answers containing live figures are not stored.
- History shows "Live SADMS answer from <time> — check again". Checking again re-runs the lookup under the user's **current** permissions.
- So if a shop is moved to another Sales Executive, the first one can no longer see its figures, even in old conversations (tested).

**Privacy.**

- Conversations are private to their owner. Even the same company's Admin gets "not found".
- Shop names and notes are shown only as text and are never acted on.
- The screen sends only its route (plus the order id inside the Delivered screen), never form contents.

**Logs.** The server log records codes only, never questions or answers.

## 5. Adding or changing help: topics, translations, synonyms (no AI)

There are three plain files. Edit them, run the check, and release the files with the backend.

| File | What it holds | How to change it |
|---|---|---|
| `src/Assistant/knowledge/sadms_guide.json` | Help articles: `id`, `roles`, `title` and `body` in en/hi/mr, `keywords`, and the `screen` to open. | Check the live screen and the deployed code first, and describe only deployed behaviour. Keep button names in English, in quotes, exactly as on screen. Bump `version`. |
| `src/Assistant/knowledge/intents.json` | Typed-text rules for the live topics: lower-case `phrases` in any language, optional `regex`, `priority`, `covers` (help topics that a live answer replaces). | Add a synonym by appending it to `phrases`. If two topics tie, the higher `priority` wins; if they are equal, the user is asked to choose. |
| `src/Assistant/Phrases.php` | Every answer template, button label and message, in en/hi/mr, with `{placeholders}`. | Change all three languages together and keep the same placeholders. |

Then run `php test_assistant_knowledge.php`. It needs no database and checks:

- every article has a title and body in all three languages;
- roles are valid and screens are permitted;
- the intent rules are valid, and the menus offer only topics the role may use;
- placeholders match across languages;
- 17 sample typed questions in English, Hindi, Marathi and Romanized forms reach the right topic.

To add a new live topic:

1. Add a lookup to `Tools.php`, scoped like the matching screen.
2. Add a handler in `GuidedEngine.php`.
3. Add its labels and templates to `Phrases.php`.
4. Allow it in `GuidedEngine::ROLE_INTENTS`, and in `MENUS` if it should be a quick action.
5. Add a scenario to `tools/p22_scenarios.mjs`.

## 6. Data stored (migration M11) and retention

| Table | Contents |
|---|---|
| `assistant_preferences` | Language per user. |
| `assistant_conversations` | Title (first 60 characters), language, times. |
| `assistant_messages` | The user's typed text or button label, static help answers, and the "check again" details for live answers. **No live figures.** |
| `assistant_usage` | Topic, number of lookups, outcome, response time. No text. |

Retention:

- `php scripts/assistant_purge.php --apply`, run daily, deletes conversations older than `ASSISTANT_RETENTION_DAYS` and usage rows older than 400 days.
- Without `--apply` the script only reports what it would delete.
- A user's rows are removed with the user (`ON DELETE CASCADE`).

## 7. Known limitations

- **Typed text only matches the phrases in the rules.** Unusual wording gets the topic buttons instead. Add common wordings to `intents.json` as they show up.
- **No free-form explanations.** Answers are the reviewed templates and articles only.
- **Lists are capped.** Pickers show at most 12 shops and 6 orders; type a name or number for others. "Shops with money due" lists the largest 8.
- **Summaries are per day.** Today's summary covers today; other date ranges are not offered as buttons.
- **Text only.** No voice.
- **UPI and cheques** are explained as recorded, never as bank-verified.
- **Tally compatibility** is not claimed until the CA test import is done.
