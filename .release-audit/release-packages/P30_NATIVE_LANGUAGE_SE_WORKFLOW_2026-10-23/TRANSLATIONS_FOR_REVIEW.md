# P30 — Hindi / Marathi wording: review record

Build 34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11. 386 texts, in workflow order. Placeholder parity checked for every text (English = Hindi = Marathi).

**Review status (recorded exactly as the owner described it):**

* ✔ **8 owner-accepted** (2026-10-24) — wording supplied and accepted by the owner.
* ✎ **47 corrected** in an **AI-assisted wording review supplied by the owner** (2026-10-25, ChatGPT; all 378 previously unreviewed
  entries examined) — applied exactly as supplied (for `srv.gstin` also the English).
* ◆ **8 corrected after a context check** of the code the owner asked for (section 5 of that review) — decisions below.
* **323 unchanged after that AI-assisted review**.
* **Genuinely unresolved context-dependent entries: none.**

This is an AI-assisted language review supplied by the owner. It is **not** native-speaker certification, it did not test the
application or certify business rules, and it is not production verification or deployment approval.

## Context-check decisions (section 5)

| Key | Decision |
|---|---|
| `api.causeOffline` | corrected: SADMS से कनेक्ट नहीं हो पा रहा है / SADMS शी कनेक्ट होत नाही — same condition inside the uncertain-save message; English too |
| `api.noConnection` | corrected: SADMS से कनेक्ट नहीं हो पा रहा है। मोबाइल डेटा या Wi-Fi देखें। / SADMS शी कनेक्ट होत नाही. मोबाइल डेटा किंवा Wi-Fi तपासा. — shown for every request that got no answer (offline, server unreachable, blocked) — no claim the phone is offline; English too |
| `dash.productsOk` | corrected: कुल {total} · सभी रीऑर्डर स्तर से ऊपर / एकूण {total} · सर्व रीऑर्डर पातळीच्या वर — low stock = available ≤ reorder level (DashboardController), so "all above" in all three; Marathi corrected |
| `inc.bestRun` | corrected: सबसे लंबा सिलसिला: लगातार {n} दिन / सर्वात मोठी मालिका: सलग {n} दिवस — shown only for daily schemes, so the count is days; reads as a complete phrase |
| `inc.cleared` | corrected: {kg} KG का लक्ष्य पूरा हुआ: / {kg} KG चे लक्ष्य पूर्ण झाले: — renders "<kg> KG … <count> <days/months> · <rate> each" — now a complete clause |
| `order.packSize` | corrected: पैक आकार: {n} इकाइयाँ/केस / पॅक आकार: {n} एकके/केस — selling units per case (product.packSize), not necessarily pieces → इकाइयाँ / एकके |
| `order.units` | corrected: {n} इकाइयाँ / {n} एकके — a sum of line quantities, which may be KG/BAG, not a count of pieces → इकाइयाँ / एकके |
| `paystatus.CREDITED` | corrected: क्रेडिट नोट से समायोजित / क्रेडिट नोटने समायोजित — credit notes reduced the invoice to zero (lib/paymentStatus.ts); not payment received, not "full" |
| `od.volume` | kept — physical volume — the screen shows totalVolumeLtr in L, so आयतन / घनफळ is right |
| `beat.pending` | kept — a beat-change request waiting for the office (status PENDING → APPROVED/REJECTED), so "approval pending" is right |
| `city.pune` | kept — fixed option label only; the stored value stays "Pune" (retailerFields.ts) |
| `api.timeout` | kept — used only for non-save requests; order and retailer saves use the uncertain-save, check-first messages |
| `inc.time` | kept — "times" after a count for non-threshold incentive rules; Marathi "वेळा" kept for singular and plural |
| `{field}` | server field names map to the form's translated labels (added: Shop type, Credit limit, Credit days, Salesperson); identifiers unchanged |
| `{status}`, `{list}`, `{button}`, `{confirm}`, `{label}` | filled with translated display labels (statusLabel, nav.orders / nav.retailers, order.place / rf.create, the stale-choice labels, rf.alreadySaved) |
| `srv.onlyAvailable` | matches the calculation: available = stock − quantity on PENDING / APPROVED / PACKED orders (Stock::availableFor); stock logic unchanged |

## 1. Sign-in and language selection (17)

| English | हिंदी | मराठी |
|---|---|---|
| Language | भाषा | भाषा |
| Sales Force Automation & Order Management | सेल्स फ़ोर्स ऑटोमेशन और ऑर्डर प्रबंधन | सेल्स फोर्स ऑटोमेशन आणि ऑर्डर व्यवस्थापन |
| Email or mobile number | ईमेल या मोबाइल नंबर | ईमेल किंवा मोबाइल नंबर |
| Field staff can sign in with their 10-digit mobile number. | फ़ील्ड स्टाफ़ अपने 10 अंकों के मोबाइल नंबर से लॉग इन कर सकते हैं। | फील्ड स्टाफ त्यांच्या 10 अंकी मोबाइल नंबरने लॉग इन करू शकतात. |
| you@company.com or 9XXXXXXXXX | you@company.com या 9XXXXXXXXX | you@company.com किंवा 9XXXXXXXXX |
| Password | पासवर्ड | पासवर्ड |
| Hide password | पासवर्ड छिपाएँ | पासवर्ड लपवा |
| Show password | पासवर्ड दिखाएँ | पासवर्ड दाखवा |
| Sign in | लॉग इन करें | लॉग इन करा |
| The credentials you entered are incorrect. | ईमेल/मोबाइल नंबर या पासवर्ड गलत है। | ईमेल/मोबाइल नंबर किंवा पासवर्ड चुकीचा आहे. |
| ✔ Your session has expired. Please sign in again. | आपका लॉगिन सत्र समाप्त हो गया है। कृपया दोबारा लॉग इन करें। | तुमचे लॉगिन सत्र संपले आहे. कृपया पुन्हा लॉग इन करा. |
| ✔ Signed out because this account was signed in on another device. | इस खाते से किसी दूसरे डिवाइस पर लॉग इन किया गया है, इसलिए यहाँ से लॉग आउट कर दिया गया है। | या खात्यातून दुसऱ्या डिव्हाइसवर लॉग इन केले गेले आहे, त्यामुळे येथून लॉग आउट करण्यात आले आहे. |
| Please sign in to continue. | आगे बढ़ने के लिए लॉग इन करें। | पुढे जाण्यासाठी लॉग इन करा. |
| ✎ This account is no longer active. | यह खाता अब सक्रिय नहीं है। | हे खाते आता सक्रिय नाही. |
| This account has been disabled. Please contact your administrator. | यह खाता बंद कर दिया गया है। अपने एडमिन से संपर्क करें। | हे खाते बंद केले आहे. तुमच्या ॲडमिनशी संपर्क करा. |
| You must change your password before continuing. | आगे बढ़ने से पहले अपना पासवर्ड बदलें। | पुढे जाण्यापूर्वी तुमचा पासवर्ड बदला. |
| ✔ Too many failed attempts. Try again in {n} minutes. | लॉगिन के कई प्रयास असफल रहे। {n} मिनट बाद फिर कोशिश करें। | लॉगिनचे अनेक प्रयत्न अयशस्वी झाले. {n} मिनिटांनी पुन्हा प्रयत्न करा. |

## 2. Retailer creation and required-field errors (78)

| English | हिंदी | मराठी |
|---|---|---|
| Retailer | दुकान | दुकान |
| Assignment | ज़िम्मेदारी | जबाबदारी |
| Shop | दुकान | दुकान |
| Statutory | कानूनी जानकारी | कायदेशीर माहिती |
| Address | पता | पत्ता |
| Terms | शर्तें | अटी |
| Salesperson | सेल्समैन | सेल्समन |
| ✎ Unassigned | किसी को आवंटित नहीं | कोणालाही नेमलेले नाही |
| Beat / route | बीट / रूट | बीट / रूट |
| Not on a beat | किसी बीट पर नहीं | कोणत्याही बीटवर नाही |
| Beat | बीट | बीट |
| Select a beat… | बीट चुनें… | बीट निवडा… |
| Shop name | दुकान का नाम | दुकानाचे नाव |
| Owner name | मालिक का नाम | मालकाचे नाव |
| Mobile number | मोबाइल नंबर | मोबाइल नंबर |
| ✎ 10 digits, starting 6–9. | 10 अंकों का नंबर, जिसका पहला अंक 6, 7, 8 या 9 हो। | 10 अंकी नंबर; पहिला अंक 6, 7, 8 किंवा 9 असावा. |
| Shop type | दुकान का प्रकार | दुकानाचा प्रकार |
| Validated including the check digit. Leave blank if unregistered. | चेक अंक सहित जाँचा जाता है। GST पंजीकरण न हो तो खाली छोड़ें। | चेक अंकासह तपासला जातो. GST नोंदणी नसल्यास रिकामे ठेवा. |
| Address line 1 | पता (पंक्ति 1) | पत्ता (ओळ 1) |
| City | शहर | शहर |
| Pune | पुणे | पुणे |
| Credit limit (₹) | क्रेडिट सीमा (₹) | क्रेडिट मर्यादा (₹) |
| ✎ Credit days | उधार चुकाने की अवधि (दिन) | उधारी भरण्याची मुदत (दिवस) |
| Enable retailer portal login | दुकानदार पोर्टल लॉग इन चालू करें | दुकानदार पोर्टल लॉग इन सुरू करा |
| Requires an email address and a portal password. | ईमेल पता और पोर्टल पासवर्ड ज़रूरी है। | ईमेल पत्ता आणि पोर्टल पासवर्ड आवश्यक आहे. |
| Portal password | पोर्टल पासवर्ड | पोर्टल पासवर्ड |
| ✎ At least 10 characters. Hand it over in person. | कम से कम 10 कैरेक्टर। पासवर्ड संबंधित व्यक्ति को आमने-सामने दें। | किमान 10 कॅरेक्टर. पासवर्ड संबंधित व्यक्तीला प्रत्यक्ष भेटून द्या. |
| ✎ Active | सक्रिय | सक्रिय |
| New retailer | नई दुकान | नवीन दुकान |
| Register a shop in the distribution network. | वितरण नेटवर्क में दुकान जोड़ें। | वितरण नेटवर्कमध्ये दुकान जोडा. |
| Create retailer | दुकान जोड़ें | दुकान जोडा |
| Shop image | दुकान की फ़ोटो | दुकानाचा फोटो |
| Location updated. | लोकेशन अपडेट हो गई। | लोकेशन अपडेट झाले. |
| Kirana | किराना | किराणा |
| Supermarket | सुपरमार्केट | सुपरमार्केट |
| Wholesaler | थोक विक्रेता | घाऊक विक्रेता |
| Pharmacy | दवा की दुकान | औषधाचे दुकान |
| Cosmetics | कॉस्मेटिक्स | कॉस्मेटिक्स |
| Stationery | स्टेशनरी | स्टेशनरी |
| Hotel | होटल | हॉटेल |
| Other | अन्य | इतर |
| Capture location | लोकेशन लें | लोकेशन घ्या |
| Capturing… | लोकेशन ली जा रही है… | लोकेशन घेतले जात आहे… |
| Recapture location | लोकेशन फिर से लें | लोकेशन पुन्हा घ्या |
| Location captured · ±{m} m | लोकेशन ली गई · ±{m} मी. | लोकेशन घेतले · ±{m} मी. |
| Location unavailable | लोकेशन उपलब्ध नहीं | लोकेशन उपलब्ध नाही |
| View Map | नक्शा देखें | नकाशा पहा |
| Location permission is blocked. Please allow precise location for SADMS in your browser settings and try again. | लोकेशन की अनुमति बंद है। ब्राउज़र सेटिंग में SADMS के लिए सटीक लोकेशन चालू करें और फिर से कोशिश करें। | लोकेशनची परवानगी बंद आहे. ब्राउझर सेटिंग्जमध्ये SADMS साठी अचूक लोकेशन सुरू करा आणि पुन्हा प्रयत्न करा. |
| Your phone could not determine your location. Turn on Location/GPS and Google Location Accuracy, then try again. | आपका फ़ोन लोकेशन नहीं ढूँढ पाया। लोकेशन/GPS और Google लोकेशन सटीकता चालू करें, फिर कोशिश करें। | तुमच्या फोनला लोकेशन सापडले नाही. लोकेशन/GPS आणि Google लोकेशन अचूकता सुरू करा, मग पुन्हा प्रयत्न करा. |
| Location detection took too long. Move to an open area or near a window and try again. | लोकेशन मिलने में बहुत देर लगी। खुली जगह या खिड़की के पास जाकर फिर कोशिश करें। | लोकेशन मिळायला खूप वेळ लागला. मोकळ्या जागी किंवा खिडकीजवळ जाऊन पुन्हा प्रयत्न करा. |
| Location services are not supported by this browser. Please use an updated Chrome browser. | यह ब्राउज़र लोकेशन सेवा नहीं चलाता। अपडेट किया हुआ Chrome ब्राउज़र इस्तेमाल करें। | हा ब्राउझर लोकेशन सेवा चालवत नाही. अपडेट केलेला Chrome ब्राउझर वापरा. |
| That image is {size}. The limit is 5 MB. | यह फ़ोटो {size} की है। सीमा 5 MB है। | हा फोटो {size} चा आहे. मर्यादा 5 MB आहे. |
| That image could not be uploaded. | फ़ोटो अपलोड नहीं हो सकी। | फोटो अपलोड होऊ शकला नाही. |
| Take Photo | फ़ोटो खींचें | फोटो काढा |
| Choose from Gallery | गैलरी से चुनें | गॅलरीतून निवडा |
| Uploading… | अपलोड हो रहा है… | अपलोड होत आहे… |
| Replace image | फ़ोटो बदलें | फोटो बदला |
| Choose image | फ़ोटो चुनें | फोटो निवडा |
| Remove | हटाएँ | काढा |
| JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP or TIFF · up to 5 MB · or drop a file here | JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP या TIFF · 5 MB तक · या फ़ाइल यहाँ छोड़ें | JPEG, PNG, WebP, GIF, AVIF, HEIC, BMP किंवा TIFF · 5 MB पर्यंत · किंवा फाइल इथे सोडा |
| ✔ Please correct the highlighted fields. | कृपया चिह्नित फ़ील्ड में दी गई जानकारी ठीक करें। | कृपया चिन्हांकित केलेल्या रकान्यांतील माहिती दुरुस्त करा. |
| {label} created. | सेव हो गया: {label}। | सेव्ह झाले: {label}. |
| The submitted data is invalid. | भरी गई जानकारी सही नहीं है। | भरलेली माहिती बरोबर नाही. |
| You may only assign a beat that is already allotted to you. | आप सिर्फ़ वही बीट चुन सकते हैं जो आपको दी गई है। | तुम्ही फक्त तुम्हाला दिलेलीच बीट निवडू शकता. |
| ✎ That GSTIN is not valid. Check the letters and digits and try again. | यह GSTIN मान्य नहीं है। अक्षर और अंक जाँचकर फिर कोशिश करें। | हा GSTIN वैध नाही. अक्षरे आणि अंक तपासून पुन्हा प्रयत्न करा. |
| That mobile number already has an account. | इस मोबाइल नंबर से पहले से खाता है। | या मोबाइल नंबरने आधीच खाते आहे. |
| That email address already has an account. | इस ईमेल से पहले से खाता है। | या ईमेलने आधीच खाते आहे. |
| That retailer code is already in use. | यह दुकान कोड पहले से इस्तेमाल में है। | हा दुकान कोड आधीच वापरात आहे. |
| Email | ईमेल | ईमेल |
| {field} is required. | {field} ज़रूरी है। | {field} आवश्यक आहे. |
| ✎ {field} must be exactly {n} digits. | {field} में ठीक {n} अंक होने चाहिए। | {field} मध्ये नेमके {n} अंक असावेत. |
| ✎ {field} must be at most {n} characters. | {field} में अधिकतम {n} कैरेक्टर हो सकते हैं। | {field} मध्ये जास्तीत जास्त {n} कॅरेक्टर असू शकतात. |
| ✎ {field} must be at least {n} characters. | {field} में कम से कम {n} कैरेक्टर होने चाहिए। | {field} मध्ये किमान {n} कॅरेक्टर असावेत. |
| ✎ {field} must be a number. | {field} में संख्या दर्ज करें। | {field} मध्ये संख्या भरा. |
| ✎ {field} is not a valid date. | {field} में मान्य तारीख दर्ज करें। | {field} मध्ये वैध तारीख भरा. |
| ✔ Retailer created. | दुकान जोड़ दी गई है। | दुकान जोडले गेले आहे. |
| SADMS did not get an answer for this shop more than 6 hours ago, so it can no longer tell whether it was saved. Tapping Create retailer again will not send it. Check the Retailers list first. Only if it is not there, choose "{confirm}". | 6 घंटे से ज़्यादा पहले SADMS को इस दुकान का जवाब नहीं मिला, इसलिए अब वह नहीं बता सकता कि दुकान सेव हुई या नहीं। "दुकान जोड़ें" फिर से दबाने पर यह नहीं भेजी जाएगी। पहले दुकानों की सूची देखें। सिर्फ़ तभी "{confirm}" चुनें जब वह वहाँ न हो। | 6 तासांपेक्षा जास्त आधी SADMS ला या दुकानाचे उत्तर मिळाले नाही, त्यामुळे दुकान सेव्ह झाले की नाही ते आता सांगता येत नाही. "दुकान जोडा" पुन्हा दाबल्यास ते पाठवले जाणार नाही. आधी दुकानांची यादी तपासा. ते तिथे नसेल तरच "{confirm}" निवडा. |
| Not in the Retailers list — save as a new shop | दुकानों की सूची में नहीं है — नई दुकान के रूप में सेव करें | दुकानांच्या यादीत नाही — नवीन दुकान म्हणून सेव्ह करा |

## 3. New Order and order confirmation (61)

| English | हिंदी | मराठी |
|---|---|---|
| Select Retailer | दुकान चुनें | दुकान निवडा |
| Select Products | उत्पाद चुनें | उत्पादने निवडा |
| ✎ Review Order | ऑर्डर की जाँच करें | ऑर्डर तपासा |
| Retailer | दुकान | दुकान |
| Search by shop name or owner… | दुकान या मालिक के नाम से खोजें… | दुकान किंवा मालकाच्या नावाने शोधा… |
| Search retailers | दुकानें खोजें | दुकाने शोधा |
| Loading retailers… | दुकानें लोड हो रही हैं… | दुकाने लोड होत आहेत… |
| No retailers found. | कोई दुकान नहीं मिली। | एकही दुकान सापडले नाही. |
| No shop matches "{search}". | "{search}" से कोई दुकान नहीं मिली। | "{search}" शी जुळणारे दुकान नाही. |
| Create New Retailer | नई दुकान जोड़ें | नवीन दुकान जोडा |
| Shop Name: | दुकान का नाम: | दुकानाचे नाव: |
| Owner: | मालिक: | मालक: |
| Mobile: | मोबाइल: | मोबाइल: |
| Address: | पता: | पत्ता: |
| New order | नया ऑर्डर | नवीन ऑर्डर |
| Prices, tax and stock are re-checked on the server when the order is placed. | ऑर्डर देते समय कीमत, टैक्स और स्टॉक सर्वर पर फिर से जाँचे जाते हैं। | ऑर्डर देताना किंमत, कर आणि स्टॉक सर्व्हरवर पुन्हा तपासले जातात. |
| Take Order | ऑर्डर लें | ऑर्डर घ्या |
| Change Retailer | दुकान बदलें | दुकान बदला |
| ✎ Catalogue | उत्पाद सूची | उत्पादनांची यादी |
| Search by name, SKU or barcode… | नाम, SKU या बारकोड से खोजें… | नाव, SKU किंवा बारकोडने शोधा… |
| Search catalogue | उत्पाद खोजें | उत्पादने शोधा |
| ✎ No products match | खोज से मेल खाने वाला कोई उत्पाद नहीं मिला | शोधाशी जुळणारे कोणतेही उत्पादन सापडले नाही |
| Try a different search term. | कोई दूसरा शब्द खोजें। | दुसरा शब्द शोधून पहा. |
| Bag size: {n} KG | बैग का आकार: {n} KG | बॅगचा आकार: {n} KG |
| Pieces per bag: {n} PCS | प्रति बैग नग: {n} PCS | प्रति बॅग नग: {n} PCS |
| ◆ Pack size: {n} units/case | पैक आकार: {n} इकाइयाँ/केस | पॅक आकार: {n} एकके/केस |
| Out of stock | स्टॉक में नहीं | स्टॉक संपला |
| {n} in stock | स्टॉक: {n} | स्टॉक: {n} |
| Decrease quantity | मात्रा घटाएँ | प्रमाण कमी करा |
| Increase quantity | मात्रा बढ़ाएँ | प्रमाण वाढवा |
| Quantity for {name} | {name} की मात्रा | {name} चे प्रमाण |
| Add | जोड़ें | जोडा |
| Load more products | और उत्पाद दिखाएँ | आणखी उत्पादने दाखवा |
| Order details | ऑर्डर विवरण | ऑर्डर तपशील |
| Credit remaining: | बाकी क्रेडिट: | उरलेले क्रेडिट: |
| This order exceeds the credit limit and will be rejected. | यह ऑर्डर क्रेडिट सीमा से ज़्यादा है और अस्वीकार हो जाएगा। | ही ऑर्डर क्रेडिट मर्यादेपेक्षा जास्त आहे आणि नाकारली जाईल. |
| Notes | टिप्पणी | टीप |
| Delivery instructions… | डिलीवरी के निर्देश… | डिलिव्हरीच्या सूचना… |
| Cart ({n}) | कार्ट ({n}) | कार्ट ({n}) |
| Cart is empty | कार्ट खाली है | कार्ट रिकामी आहे |
| ✎ Add products from the catalogue. | उत्पाद सूची से उत्पाद जोड़ें। | उत्पादनांच्या यादीतून उत्पादने जोडा. |
| Remove {name} | {name} हटाएँ | {name} काढा |
| Only {n} in stock | स्टॉक में सिर्फ़ {n} | स्टॉकमध्ये फक्त {n} |
| Taxable value | कर योग्य मूल्य | करपात्र मूल्य |
| Total | कुल | एकूण |
| ◆ {n} units | {n} इकाइयाँ | {n} एकके |
| ✔ Review Order | ऑर्डर की जाँच करें | ऑर्डर तपासा |
| Order items ({n}) | ऑर्डर के आइटम ({n}) | ऑर्डरमधील वस्तू ({n}) |
| Edit Order | ऑर्डर बदलें | ऑर्डर बदला |
| Place Order | ऑर्डर दें | ऑर्डर द्या |
| ✔ Order {number} placed. | ऑर्डर {number} दर्ज हो गया है। | ऑर्डर {number} नोंदवली गेली आहे. |
| Add at least one product to the order. | ऑर्डर में कम से कम एक उत्पाद जोड़ें। | ऑर्डरमध्ये किमान एक उत्पादन जोडा. |
| The same product appears more than once. Combine the quantities. | एक ही उत्पाद एक से ज़्यादा बार है। मात्राएँ जोड़कर एक करें। | एकच उत्पादन एकापेक्षा जास्त वेळा आहे. प्रमाण एकत्र करा. |
| Quantity must be greater than zero. | मात्रा शून्य से ज़्यादा होनी चाहिए। | प्रमाण शून्यापेक्षा जास्त असले पाहिजे. |
| One of the selected products is unavailable. | चुने गए उत्पादों में से एक उपलब्ध नहीं है। | निवडलेल्या उत्पादनांपैकी एक उपलब्ध नाही. |
| ✎ This retailer is inactive and cannot be ordered for. | यह दुकान सिस्टम में निष्क्रिय है। इसके लिए ऑर्डर दर्ज नहीं किया जा सकता। | हे दुकान सिस्टीममध्ये निष्क्रिय आहे. त्यासाठी ऑर्डर नोंदवता येत नाही. |
| ✎ That shop is not assigned to you. Ask the office to reassign it before ordering. | यह दुकान आपको आवंटित नहीं है। ऑर्डर दर्ज करने से पहले ऑफिस से इसका आवंटन करवाएँ। | हे दुकान तुम्हाला नेमून दिलेले नाही. ऑर्डर नोंदवण्यापूर्वी ऑफिसकडून ते तुमच्याकडे नेमून घ्या. |
| ✎ Only {qty} of "{name}" is available. {stock} is in stock, the rest is on orders waiting to be dispatched. | "{name}" की उपलब्ध मात्रा केवल {qty} है। कुल स्टॉक {stock} है; बाकी मात्रा उन ऑर्डरों के लिए आरक्षित है जिन्हें अभी भेजना है। | "{name}" चे उपलब्ध प्रमाण फक्त {qty} आहे. एकूण स्टॉक {stock} आहे; उर्वरित प्रमाण अद्याप पाठवायच्या ऑर्डरसाठी राखीव आहे. |
| This order takes {shop} to {amount} against a credit limit of {limit}. Collect payment or raise the limit first. | इस ऑर्डर से {shop} का बकाया {amount} हो जाएगा, जबकि क्रेडिट सीमा {limit} है। पहले भुगतान लें या सीमा बढ़वाएँ। | या ऑर्डरमुळे {shop} ची थकबाकी {amount} होईल, तर क्रेडिट मर्यादा {limit} आहे. आधी पेमेंट घ्या किंवा मर्यादा वाढवून घ्या. |
| SADMS did not get an answer for this order more than 6 hours ago, so it can no longer tell whether it was placed. Tapping Place Order again will not send it. Check Order History first. Only if it is not there, choose "{confirm}". | 6 घंटे से ज़्यादा पहले SADMS को इस ऑर्डर का जवाब नहीं मिला, इसलिए अब वह नहीं बता सकता कि ऑर्डर दर्ज हुआ या नहीं। "ऑर्डर दें" फिर से दबाने पर यह नहीं भेजा जाएगा। पहले ऑर्डर इतिहास देखें। सिर्फ़ तभी "{confirm}" चुनें जब वह वहाँ न हो। | 6 तासांपेक्षा जास्त आधी SADMS ला या ऑर्डरचे उत्तर मिळाले नाही, त्यामुळे ऑर्डर नोंदवली गेली की नाही ते आता सांगता येत नाही. "ऑर्डर द्या" पुन्हा दाबल्यास ती पाठवली जाणार नाही. आधी ऑर्डर इतिहास तपासा. ती तिथे नसेल तरच "{confirm}" निवडा. |
| Not in Order History — place as a new order | ऑर्डर इतिहास में नहीं है — नया ऑर्डर दें | ऑर्डर इतिहासात नाही — नवीन ऑर्डर द्या |

## 4. Timeout, uncertain save, retry and duplicate protection (20)

| English | हिंदी | मराठी |
|---|---|---|
| ✔ Order {number} was already placed by your earlier tap — it has not been placed twice. | ऑर्डर {number} आपके पिछले प्रयास में ही दर्ज हो गया था — इसे दोबारा दर्ज नहीं किया गया है। | ऑर्डर {number} तुमच्या आधीच्या प्रयत्नातच नोंदवली गेली होती — ती पुन्हा नोंदवलेली नाही. |
| ✎ {label} was already saved by your earlier tap — it has not been saved twice. | {label}: आपके पिछले प्रयास में ही सेव हो गया था — दोबारा सेव नहीं किया गया है। | {label}: तुमच्या आधीच्या प्रयत्नातच सेव्ह झाले होते — पुन्हा सेव्ह केलेले नाही. |
| Request failed. | अनुरोध पूरा नहीं हुआ। | विनंती पूर्ण झाली नाही. |
| The server took too long to answer. Please try again. | सर्वर ने जवाब देने में बहुत देर की। फिर से कोशिश करें। | सर्व्हरने उत्तर द्यायला खूप उशीर केला. पुन्हा प्रयत्न करा. |
| ◆ Cannot connect to SADMS. Check your mobile data or Wi-Fi. | SADMS से कनेक्ट नहीं हो पा रहा है। मोबाइल डेटा या Wi-Fi देखें। | SADMS शी कनेक्ट होत नाही. मोबाइल डेटा किंवा Wi-Fi तपासा. |
| The server took too long to answer | सर्वर ने जवाब देने में बहुत देर की | सर्व्हरने उत्तर द्यायला खूप उशीर केला |
| ◆ Cannot connect to SADMS | SADMS से कनेक्ट नहीं हो पा रहा है | SADMS शी कनेक्ट होत नाही |
| The server had a problem | सर्वर में समस्या आई | सर्व्हरमध्ये अडचण आली |
| {cause}, so we do not know if this was saved. Check the list first. If it is not there, tap "{button}" again when you have signal — if the first try did reach SADMS, SADMS shows that record instead of adding another. | {cause}, इसलिए पता नहीं कि यह सेव हुआ या नहीं। पहले सूची देखें। अगर वहाँ नहीं है, तो नेटवर्क आने पर "{button}" फिर से दबाएँ — अगर पहली कोशिश SADMS तक पहुँच गई थी, तो SADMS नया जोड़ने के बजाय वही रिकॉर्ड दिखाएगा। | {cause}, त्यामुळे हे सेव्ह झाले की नाही ते माहीत नाही. आधी यादी तपासा. तिथे नसेल तर नेटवर्क आल्यावर "{button}" पुन्हा दाबा — पहिला प्रयत्न SADMS पर्यंत पोहोचला असेल तर SADMS नवीन न जोडता तोच रेकॉर्ड दाखवेल. |
| {cause}, so we do not know if this was saved. Check the {list} list before entering it again. | {cause}, इसलिए पता नहीं कि यह सेव हुआ या नहीं। दोबारा भरने से पहले {list} की सूची देखें। | {cause}, त्यामुळे हे सेव्ह झाले की नाही ते माहीत नाही. पुन्हा भरण्यापूर्वी {list} ची यादी तपासा. |
| This order form was already used for a different order. Check Order History first — the earlier order may already be saved. If it is not there, reload the page and enter the order again. | यह ऑर्डर फ़ॉर्म किसी दूसरे ऑर्डर के लिए इस्तेमाल हो चुका है। पहले ऑर्डर इतिहास देखें — पिछला ऑर्डर शायद पहले ही सेव हो चुका है। अगर वहाँ नहीं है, तो पेज रीलोड करके ऑर्डर फिर से भरें। | हा ऑर्डर फॉर्म दुसऱ्या ऑर्डरसाठी वापरला गेला आहे. आधी ऑर्डर इतिहास तपासा — मागची ऑर्डर कदाचित आधीच सेव्ह झाली आहे. तिथे नसेल तर पान रीलोड करून ऑर्डर पुन्हा भरा. |
| This retailer form was already used for a different shop. Check the Retailers list first — the earlier shop may already be saved. If it is not there, close this form and open New retailer again. | यह दुकान फ़ॉर्म किसी दूसरी दुकान के लिए इस्तेमाल हो चुका है। पहले दुकानों की सूची देखें — पिछली दुकान शायद पहले ही सेव हो चुकी है। अगर वहाँ नहीं है, तो यह फ़ॉर्म बंद करके "नई दुकान" फिर से खोलें। | हा दुकान फॉर्म दुसऱ्या दुकानासाठी वापरला गेला आहे. आधी दुकानांची यादी तपासा — मागचे दुकान कदाचित आधीच सेव्ह झाले आहे. तिथे नसेल तर हा फॉर्म बंद करून "नवीन दुकान" पुन्हा उघडा. |
| Something went wrong on our side. | हमारी तरफ़ से कुछ गड़बड़ हुई। | आमच्या बाजूने काहीतरी चुकले. |
| ✎ Your last order may already have been placed. | आपका पिछला ऑर्डर शायद पहले ही दर्ज हो चुका है। | तुमची मागची ऑर्डर कदाचित आधीच नोंदवली गेली आहे. |
| SADMS did not get an answer for it. Check Order History first. Tap Place Order only if it is not there. | SADMS को इसका जवाब नहीं मिला। पहले ऑर्डर इतिहास देखें। "ऑर्डर दें" तभी दबाएँ जब वह वहाँ न हो। | SADMS ला याचे उत्तर मिळाले नाही. आधी ऑर्डर इतिहास तपासा. ती तिथे नसेल तरच "ऑर्डर द्या" दाबा. |
| Check Order History | ऑर्डर इतिहास देखें | ऑर्डर इतिहास पहा |
| ✎ Discard and start a new order | भरी हुई जानकारी छोड़ें और नया ऑर्डर शुरू करें | भरलेली माहिती सोडून नवीन ऑर्डर सुरू करा |
| This shop may already have been saved — SADMS did not get an answer last time. Check the Retailers list first. Tap Create retailer only if it is not there. | यह दुकान शायद पहले ही सेव हो चुकी है — पिछली बार SADMS को जवाब नहीं मिला। पहले दुकानों की सूची देखें। "दुकान जोड़ें" तभी दबाएँ जब वह वहाँ न हो। | हे दुकान कदाचित आधीच सेव्ह झाले आहे — मागच्या वेळी SADMS ला उत्तर मिळाले नाही. आधी दुकानांची यादी तपासा. ते तिथे नसेल तरच "दुकान जोडा" दाबा. |
| ✎ Discard these details and close | भरी हुई जानकारी छोड़ें और फ़ॉर्म बंद करें | भरलेली माहिती सोडून फॉर्म बंद करा |
| ✎ This shop was already saved by your earlier tap — it has not been added twice. | यह दुकान आपके पिछले प्रयास में ही जोड़ दी गई थी — इसे दोबारा नहीं जोड़ा गया है। | हे दुकान तुमच्या आधीच्या प्रयत्नातच जोडले गेले होते — ते पुन्हा जोडलेले नाही. |

## 5. Crash recovery and browser-translation warning (7)

| English | हिंदी | मराठी |
|---|---|---|
| Try again | फिर से कोशिश करें | पुन्हा प्रयत्न करा |
| Retry | फिर से कोशिश करें | पुन्हा प्रयत्न करा |
| Something went wrong | कुछ गड़बड़ हो गई | काहीतरी चुकले |
| This screen ran into a problem. If you had just tapped a save button (Place Order, Create retailer), it may already be saved — check the list before entering it again. | इस स्क्रीन में समस्या आई। अगर आपने अभी कोई सेव बटन ("ऑर्डर दें", "दुकान जोड़ें") दबाया था, तो वह शायद सेव हो चुका है — दोबारा भरने से पहले सूची देखें। | या स्क्रीनमध्ये अडचण आली. तुम्ही आत्ताच सेव्ह बटण ("ऑर्डर द्या", "दुकान जोडा") दाबले असेल, तर ते कदाचित सेव्ह झाले आहे — पुन्हा भरण्यापूर्वी यादी तपासा. |
| Your browser is translating this page, which can break SADMS screens. Turn the browser's translation off for this site (Chrome ⋮ → Translate) and use SADMS's own language instead: the Language button at the bottom of the screen, or Language in the menu. | आपका ब्राउज़र इस पेज का अनुवाद कर रहा है, जिससे SADMS की स्क्रीन बिगड़ सकती है। इस साइट के लिए ब्राउज़र का अनुवाद बंद करें (Chrome ⋮ → Translate) और SADMS की अपनी भाषा चुनें: स्क्रीन के नीचे "भाषा · Language" बटन, या मेनू में भाषा। | तुमचा ब्राउझर या पानाचे भाषांतर करत आहे, त्यामुळे SADMS च्या स्क्रीन बिघडू शकतात. या साइटसाठी ब्राउझरचे भाषांतर बंद करा (Chrome ⋮ → Translate) आणि SADMS ची स्वतःची भाषा निवडा: स्क्रीनच्या खाली "भाषा · Language" बटण, किंवा मेनूमध्ये भाषा. |
| Your browser is translating SADMS. | आपका ब्राउज़र SADMS का अनुवाद कर रहा है। | तुमचा ब्राउझर SADMS चे भाषांतर करत आहे. |
| This can break screens. Turn it off: in Chrome tap ⋮ → Translate → turn translation off (or "Never translate this site"). Then choose your language below — SADMS itself shows English, हिंदी and मराठी. | इससे स्क्रीन बिगड़ सकती है। इसे बंद करें: Chrome में ⋮ → Translate → अनुवाद बंद करें (या "इस साइट का कभी अनुवाद न करें")। फिर नीचे अपनी भाषा चुनें — SADMS खुद English, हिंदी और मराठी में दिखता है। | यामुळे स्क्रीन बिघडू शकते. ते बंद करा: Chrome मध्ये ⋮ → Translate → भाषांतर बंद करा (किंवा "ही साइट कधीही भाषांतरित करू नका"). मग खाली तुमची भाषा निवडा — SADMS स्वतः English, हिंदी आणि मराठीत दिसते. |

## 6. Navigation, header, bottom bar, beat bar (34)

| English | हिंदी | मराठी |
|---|---|---|
| Dashboard | डैशबोर्ड | डॅशबोर्ड |
| Attendance | हाज़िरी | हजेरी |
| My Beat Today | आज की मेरी बीट | आजची माझी बीट |
| Order History | ऑर्डर इतिहास | ऑर्डर इतिहास |
| Orders | ऑर्डर | ऑर्डर |
| Products | उत्पाद | उत्पादने |
| Retailers | दुकानें (रिटेलर) | दुकाने (रिटेलर) |
| Sales Reports | बिक्री रिपोर्ट | विक्री अहवाल |
| Payment / Collection Summary | भुगतान / वसूली सारांश | पेमेंट / वसुली सारांश |
| Targets | लक्ष्य | लक्ष्य |
| Incentives | प्रोत्साहन | प्रोत्साहन |
| Masters | मास्टर | मास्टर |
| Performance | प्रदर्शन | कामगिरी |
| Order Management | ऑर्डर प्रबंधन | ऑर्डर व्यवस्थापन |
| Close menu | मेनू बंद करें | मेनू बंद करा |
| Open menu | मेनू खोलें | मेनू उघडा |
| Signed in as | लॉग इन: | लॉग इन: |
| New Order | नया ऑर्डर | नवीन ऑर्डर |
| Toggle theme | थीम बदलें | थीम बदला |
| Sign out | लॉग आउट | लॉग आउट |
| Return to dashboard | डैशबोर्ड पर वापस जाएँ | डॅशबोर्डवर परत जा |
| Home | होम | होम |
| Super Admin | सुपर एडमिन | सुपर ॲडमिन |
| Sales Executive | सेल्स एग्ज़िक्यूटिव | सेल्स एक्झिक्युटिव्ह |
| Retailer | रिटेलर | रिटेलर |
| Driver | ड्राइवर | ड्रायव्हर |
| Today's beat | आज की बीट | आजची बीट |
| Pending: {name} | मंज़ूरी बाकी: {name} | मंजुरी बाकी: {name} |
| No active beat | कोई सक्रिय बीट नहीं | सक्रिय बीट नाही |
| Punch in first | पहले हाज़िरी (पंच-इन) लगाएँ | आधी हजेरी (पंच-इन) लावा |
| Help | मदद | मदत |
| SADMS Help Assistant | SADMS मदद सहायक | SADMS मदत सहाय्यक |
| Notifications | सूचनाएँ | सूचना |
| Notifications, {n} unread | सूचनाएँ, {n} नहीं पढ़ीं | सूचना, {n} न वाचलेल्या |

## 7. Dashboard (tiles, incentive, targets, order status) (67)

| English | हिंदी | मराठी |
|---|---|---|
| Welcome back, {name} | नमस्ते, {name} | नमस्कार, {name} |
| Your territory at a glance — figures cover the retailers assigned to you. | आपके क्षेत्र की झलक — आँकड़े आपको दी गई दुकानों के हैं। | तुमच्या क्षेत्राची झलक — आकडे तुम्हाला दिलेल्या दुकानांचे आहेत. |
| Business overview across all territories. | सभी क्षेत्रों का व्यापार सारांश। | सर्व क्षेत्रांचा व्यवसाय सारांश. |
| Sales this month | इस महीने की बिक्री | या महिन्याची विक्री |
| {n} KG delivered | {n} KG डिलीवर हुआ | {n} KG डिलिव्हर झाले |
| Today's Approved Sales | आज की मंज़ूर बिक्री | आजची मंजूर विक्री |
| {n} orders · Orders placed today and approved by Admin. | {n} ऑर्डर · आज दिए गए और एडमिन द्वारा मंज़ूर ऑर्डर। | {n} ऑर्डर · आज दिलेल्या आणि ॲडमिनने मंजूर केलेल्या ऑर्डर. |
| Total products | कुल उत्पाद | एकूण उत्पादने |
| {low} below reorder level · {total} on record | {low} रीऑर्डर स्तर से कम · कुल {total} | {low} रीऑर्डर पातळीखाली · एकूण {total} |
| ◆ {total} on record · all above reorder level | कुल {total} · सभी रीऑर्डर स्तर से ऊपर | एकूण {total} · सर्व रीऑर्डर पातळीच्या वर |
| Monthly sale | मासिक बिक्री | मासिक विक्री |
| {kg} KG · {last} same days last month | {kg} KG · पिछले महीने इन्हीं दिनों में {last} | {kg} KG · मागील महिन्यात याच दिवसांत {last} |
| {kg} KG · {n} orders approved | {kg} KG · {n} ऑर्डर मंज़ूर | {kg} KG · {n} ऑर्डर मंजूर |
| Approved Bills | मंज़ूर बिल | मंजूर बिले |
| {value} · {n} awaiting pack | {value} · {n} पैकिंग बाकी | {value} · {n} पॅकिंग बाकी |
| {value} approved this month | इस महीने {value} मंज़ूर | या महिन्यात {value} मंजूर |
| ✎ Pending Bills | लंबित बिल | प्रलंबित बिले |
| Pending approval | मंज़ूरी बाकी | मंजुरी बाकी |
| {d} delivered · {c} cancelled | {d} डिलीवर · {c} रद्द | {d} डिलिव्हर · {c} रद्द |
| ✎ Active retailers | सक्रिय दुकानें | सक्रिय दुकाने |
| Assigned to you | आपको दी गई | तुम्हाला दिलेली |
| Across all beats | सभी बीट में | सर्व बीटमध्ये |
| Lifetime revenue | कुल आमदनी (शुरू से) | एकूण उत्पन्न (सुरुवातीपासून) |
| {kg} KG · {n} orders all time | {kg} KG · अब तक {n} ऑर्डर | {kg} KG · आजपर्यंत {n} ऑर्डर |
| Sales trend — last 30 days | बिक्री का रुझान — पिछले 30 दिन | विक्रीचा कल — मागील 30 दिवस |
| Order status — this month | ऑर्डर की स्थिति — इस महीने | ऑर्डरची स्थिती — या महिन्यात |
| No orders yet this month | इस महीने अभी कोई ऑर्डर नहीं | या महिन्यात अजून ऑर्डर नाही |
| ✎ Pending | लंबित | प्रलंबित |
| Approved | मंज़ूर | मंजूर |
| Packed | पैक हुआ | पॅक झाले |
| Dispatched | रवाना | रवाना |
| Out for Delivery | डिलीवरी के लिए निकला | डिलिव्हरीसाठी निघाले |
| Delivered | डिलीवर हुआ | डिलिव्हर झाले |
| Cancelled | रद्द | रद्द |
| Rejected | अस्वीकार | नाकारले |
| {n} order · Orders placed today and approved by Admin. | {n} ऑर्डर · आज दिए गए और एडमिन द्वारा मंज़ूर ऑर्डर। | {n} ऑर्डर · आज दिलेल्या आणि ॲडमिनने मंजूर केलेल्या ऑर्डर. |
| Target achievement — 13,000 KG monthly | लक्ष्य प्राप्ति — मासिक 13,000 KG | लक्ष्यपूर्ती — मासिक 13,000 KG |
| No targets set | कोई लक्ष्य तय नहीं | कोणतेही लक्ष्य ठरलेले नाही |
| Assign monthly targets to see progress here. | प्रगति यहाँ देखने के लिए मासिक लक्ष्य तय करें। | प्रगती इथे पाहण्यासाठी मासिक लक्ष्य ठरवा. |
| Achieved | प्राप्त | पूर्ण |
| Remaining | बाकी | बाकी |
| Top products | सबसे ज़्यादा बिकने वाले उत्पाद | सर्वाधिक विकली जाणारी उत्पादने |
| ✎ Top retailers | शीर्ष दुकानें | आघाडीची दुकाने |
| ✎ Top sales executives | शीर्ष सेल्स एग्ज़िक्यूटिव | आघाडीचे सेल्स एक्झिक्युटिव्ह |
| No data yet | अभी कोई आँकड़ा नहीं | अजून माहिती नाही |
| ✎ My Incentive | मेरी प्रोत्साहन राशि | माझी प्रोत्साहन रक्कम |
| This month | इस महीने | या महिन्यात |
| Last month | पिछले महीने | मागील महिन्यात |
| ✎ Generated Incentive This Month | इस महीने की गणना की गई प्रोत्साहन राशि | या महिन्यासाठी गणना केलेली प्रोत्साहन रक्कम |
| ✎ Generated Incentive Last Month | पिछले महीने की गणना की गई प्रोत्साहन राशि | मागील महिन्यासाठी गणना केलेली प्रोत्साहन रक्कम |
| No schemes running | कोई योजना नहीं चल रही | कोणतीही योजना सुरू नाही |
| Incentive schemes set by the office will appear here. | ऑफ़िस द्वारा तय प्रोत्साहन योजनाएँ यहाँ दिखेंगी। | ऑफिसने ठरवलेल्या प्रोत्साहन योजना इथे दिसतील. |
| {kg} KG delivered so far this month | इस महीने अब तक {kg} KG डिलीवर | या महिन्यात आतापर्यंत {kg} KG डिलिव्हर |
| {kg} KG delivered last month | पिछले महीने {kg} KG डिलीवर | मागील महिन्यात {kg} KG डिलिव्हर |
| ◆ Cleared {kg} KG on | {kg} KG का लक्ष्य पूरा हुआ: | {kg} KG चे लक्ष्य पूर्ण झाले: |
| ✎ {rate} each | प्रत्येक के लिए {rate} | प्रत्येकी {rate} |
| ◆ best run {n} in a row | सबसे लंबा सिलसिला: लगातार {n} दिन | सर्वात मोठी मालिका: सलग {n} दिवस |
| {kg} KG to go | {kg} KG बाकी | {kg} KG बाकी |
| for {rate} | {rate} के लिए | {rate} साठी |
| {done} of {target} KG | {target} KG में से {done} | {target} KG पैकी {done} |
| ✎ capped | अधिकतम सीमा लागू | कमाल मर्यादा लागू |
| time | बार | वेळा |
| times | बार | वेळा |
| day | दिन | दिवस |
| days | दिन | दिवस |
| month | महीना | महिना |
| months | महीने | महिने |

## 8. Retailers list (32)

| English | हिंदी | मराठी |
|---|---|---|
| ✎ Retailer master | दुकानों की सूची | दुकानांची यादी |
| {n} shops assigned to you | आपको दी गई {n} दुकानें | तुम्हाला दिलेली {n} दुकाने |
| {n} shops across all beats | सभी बीट में {n} दुकानें | सर्व बीटमध्ये {n} दुकाने |
| Shop | दुकान | दुकान |
| Code | कोड | कोड |
| Contact | संपर्क | संपर्क |
| Location | लोकेशन | लोकेशन |
| Credit limit | क्रेडिट सीमा | क्रेडिट मर्यादा |
| Portal | पोर्टल | पोर्टल |
| Status | स्थिति | स्थिती |
| Unregistered | GST पंजीकरण नहीं | GST नोंदणी नाही |
| Enabled | चालू | सुरू |
| ✎ Inactive | निष्क्रिय | निष्क्रिय |
| View orders report for {name} | {name} की ऑर्डर रिपोर्ट देखें | {name} चा ऑर्डर अहवाल पहा |
| View Orders Report | ऑर्डर रिपोर्ट देखें | ऑर्डर अहवाल पहा |
| ✎ Edit {name} | {name} की जानकारी बदलें | {name} ची माहिती बदला |
| Delete {name} | {name} हटाएँ | {name} काढा |
| Search shop, owner, phone, code or GSTIN… | दुकान, मालिक, फ़ोन, कोड या GSTIN खोजें… | दुकान, मालक, फोन, कोड किंवा GSTIN शोधा… |
| ✎ Filter by salesperson | सेल्समैन के अनुसार फ़िल्टर करें | सेल्समननुसार फिल्टर करा |
| All salespersons | सभी सेल्समैन | सर्व सेल्समन |
| ✎ Filter by GST status | GST स्थिति के अनुसार फ़िल्टर करें | GST स्थितीनुसार फिल्टर करा |
| Any GST status | कोई भी GST स्थिति | कोणतीही GST स्थिती |
| GST registered | GST पंजीकृत | GST नोंदणीकृत |
| ✎ Filter by status | स्थिति के अनुसार फ़िल्टर करें | स्थितीनुसार फिल्टर करा |
| Any status | कोई भी स्थिति | कोणतीही स्थिती |
| No retailers found | कोई दुकान नहीं मिली | एकही दुकान सापडले नाही |
| Try clearing your filters, or register the first shop. | फ़िल्टर हटाकर देखें, या पहली दुकान जोड़ें। | फिल्टर काढून पहा, किंवा पहिले दुकान जोडा. |
| Delivery addresses are managed separately from this form. | डिलीवरी पते इस फ़ॉर्म से अलग संभाले जाते हैं। | डिलिव्हरी पत्ते या फॉर्मपासून वेगळे सांभाळले जातात. |
| Add a delivery address for this shop before capturing its location. | लोकेशन लेने से पहले इस दुकान का डिलीवरी पता जोड़ें। | लोकेशन घेण्यापूर्वी या दुकानाचा डिलिव्हरी पत्ता जोडा. |
| Delete retailer? | दुकान हटाएँ? | दुकान काढायचे? |
| "{name}" will be removed. Orders in progress will block the delete; its code and GSTIN become free to reuse. | "{name}" हटा दी जाएगी। चालू ऑर्डर होने पर हटाना रुक जाएगा; इसका कोड और GSTIN फिर से इस्तेमाल हो सकेंगे। | "{name}" काढले जाईल. चालू ऑर्डर असल्यास काढणे थांबेल; त्याचा कोड आणि GSTIN पुन्हा वापरता येतील. |
| {n}d terms | {n} दिन उधार | {n} दिवस उधारी |

## 9. Order page after saving (status, lines, summary, payment, cancel) (50)

| English | हिंदी | मराठी |
|---|---|---|
| Could not generate the document. | दस्तावेज़ नहीं बन सका। | दस्तऐवज तयार होऊ शकला नाही. |
| Order moved to {status}. | ऑर्डर की स्थिति: {status}। | ऑर्डरची स्थिती: {status}. |
| Loading order… | ऑर्डर लोड हो रहा है… | ऑर्डर लोड होत आहे… |
| A rate change on this order is still awaiting a decision — the Bill is unavailable until it is resolved. | इस ऑर्डर पर रेट बदलाव का फ़ैसला अभी बाकी है — फ़ैसला होने तक बिल नहीं मिलेगा। | या ऑर्डरवरील दरबदलाचा निर्णय अजून बाकी आहे — निर्णय होईपर्यंत बिल मिळणार नाही. |
| Rate approval pending | रेट की मंज़ूरी बाकी | दराची मंजुरी बाकी |
| Bill | बिल | बिल |
| Challan | चालान | चलन |
| Invoice | इनवॉइस | इनव्हॉइस |
| Cancel is not available: {reason} | रद्द नहीं किया जा सकता: {reason} | रद्द करता येत नाही: {reason} |
| This order: {status} | यह ऑर्डर: {status} | ही ऑर्डर: {status} |
| Order lines | ऑर्डर के आइटम | ऑर्डरमधील वस्तू |
| Product | उत्पाद | उत्पादन |
| Qty | मात्रा | प्रमाण |
| Rate | रेट | दर |
| Taxable | कर योग्य | करपात्र |
| Weight | वज़न | वजन |
| ✎ Rate request | रेट बदलने का अनुरोध | दरबदलाची विनंती |
| Status timeline | स्थिति का इतिहास | स्थितीचा इतिहास |
| Summary | सारांश | सारांश |
| Subtotal | उप-योग | उप-एकूण |
| Discount | छूट | सवलत |
| Round off | राउंड ऑफ़ | राउंड ऑफ |
| Volume | आयतन | घनफळ |
| Raised {date} | बना: {date} | तयार: {date} |
| ✎ Placed by {name} | ऑर्डर दर्ज करने वाले: {name} | ऑर्डर नोंदवणारे: {name} |
| Cancel order {number}? | ऑर्डर {number} रद्द करें? | ऑर्डर {number} रद्द करायची? |
| This order is already closed. | यह ऑर्डर पहले ही बंद हो चुका है। | ही ऑर्डर आधीच बंद झाली आहे. |
| Stock already dispatched will be returned to inventory. | भेजा गया स्टॉक वापस इन्वेंटरी में जुड़ जाएगा। | पाठवलेला स्टॉक परत इन्व्हेंटरीत जमा होईल. |
| No stock has left inventory for this order yet. | इस ऑर्डर का कोई स्टॉक अभी गोदाम से नहीं निकला है। | या ऑर्डरचा कोणताही स्टॉक अजून गोदामातून निघालेला नाही. |
| Reason | कारण | कारण |
| Recorded on the order timeline. | ऑर्डर के इतिहास में दर्ज होगा। | ऑर्डरच्या इतिहासात नोंदवले जाईल. |
| Shop closed, stock unavailable… | दुकान बंद, स्टॉक नहीं… | दुकान बंद, स्टॉक नाही… |
| Keep order | ऑर्डर रहने दें | ऑर्डर ठेवा |
| Cancel order | ऑर्डर रद्द करें | ऑर्डर रद्द करा |
| ✎ Request rate change | रेट बदलने का अनुरोध करें | दरबदलाची विनंती करा |
| Special rate approved | विशेष रेट मंज़ूर | विशेष दर मंजूर |
| ✎ Rate request rejected | रेट बदलने का अनुरोध अस्वीकार किया गया | दरबदलाची विनंती नाकारली |
| Payment summary | भुगतान सारांश | पेमेंट सारांश |
| Loading payments… | भुगतान लोड हो रहे हैं… | पेमेंट लोड होत आहेत… |
| Final order amount | ऑर्डर की अंतिम राशि | ऑर्डरची अंतिम रक्कम |
| Invoice amount (billed) | इनवॉइस राशि (बिल की गई) | इनव्हॉइस रक्कम (बिल केलेली) |
| ✎ Received | प्राप्त राशि | मिळालेली रक्कम |
| Balance | बकाया | बाकी रक्कम |
| ✎ Refund due to retailer | दुकानदार को लौटाई जाने वाली राशि | दुकानदाराला परत द्यायची रक्कम |
| UNPAID | भुगतान बाकी | पेमेंट बाकी |
| PARTIAL | आंशिक भुगतान | अंशतः पेमेंट |
| PAID | भुगतान पूरा | पेमेंट पूर्ण |
| REFUND DUE | वापसी बाकी | परतावा बाकी |
| ◆ CREDITED | क्रेडिट नोट से समायोजित | क्रेडिट नोटने समायोजित |
| ✎ Order placed | ऑर्डर दर्ज हुआ | ऑर्डर नोंदवली गेली |

## 10. Other messages, shared buttons, lists and loading (20)

| English | हिंदी | मराठी |
|---|---|---|
| Back | वापस | मागे |
| Save changes | बदलाव सेव करें | बदल सेव्ह करा |
| Cancel | रद्द करें | रद्द करा |
| Save | सेव करें | सेव्ह करा |
| Delete | हटाएँ | काढा |
| Select… | चुनें… | निवडा… |
| None | कोई नहीं | काहीही नाही |
| Loading… | लोड हो रहा है… | लोड होत आहे… |
| No records found | कोई रिकॉर्ड नहीं मिला | एकही नोंद सापडली नाही |
| Try adjusting your filters. | फ़िल्टर बदलकर देखें। | फिल्टर बदलून पहा. |
| No records | कोई रिकॉर्ड नहीं | नोंदी नाहीत |
| Showing {from}–{to} of {total} | {total} में से {from}–{to} | {total} पैकी {from}–{to} |
| Previous page | पिछला पेज | मागील पान |
| Next page | अगला पेज | पुढील पान |
| Page {page} of {pages} | पेज {page} / {pages} | पान {page} / {pages} |
| Close | बंद करें | बंद करा |
| {label} updated. | बदलाव सेव हुए: {label}। | बदल सेव्ह झाले: {label}. |
| {label} deleted. | हटाया गया: {label}। | काढले: {label}. |
| Your role does not permit that. | आपकी भूमिका में इसकी अनुमति नहीं है। | तुमच्या भूमिकेत याची परवानगी नाही. |
| {what} not found. | {what} नहीं मिला। | {what} सापडले नाही. |
