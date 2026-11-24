<?php declare(strict_types=1);

namespace App\Assistant;

/**
 * P22 — fixed server-side sentences in English / Hindi / Marathi: failure messages (used by every engine) and the
 * demo engine's answer templates. On-screen button labels stay in English inside quotes, exactly as the app shows
 * them; order numbers, shop codes and amounts are inserted unchanged.
 */
final class Phrases
{
    private const T = [
        // ---- failures / limits (all engines)
        'off' => [
            'en' => 'The SADMS Help Assistant is switched off on this server.',
            'hi' => 'इस सर्वर पर SADMS Help Assistant बंद है।',
            'mr' => 'या सर्व्हरवर SADMS Help Assistant बंद आहे.',
        ],
        'rate_user' => [
            'en' => 'You have asked many questions in the last hour. Please try again a little later.',
            'hi' => 'आपने पिछले एक घंटे में बहुत सवाल पूछे हैं। कृपया थोड़ी देर बाद फिर पूछें।',
            'mr' => 'तुम्ही गेल्या तासात खूप प्रश्न विचारले आहेत. कृपया थोड्या वेळाने पुन्हा विचारा.',
        ],
        'rate_tenant' => [
            'en' => 'Today\'s question limit for your company has been reached. It resets tomorrow (India time).',
            'hi' => 'आपकी कंपनी की आज की सवालों की सीमा पूरी हो गई है। कल (भारतीय समय) फिर शुरू होगी।',
            'mr' => 'तुमच्या कंपनीची आजची प्रश्नांची मर्यादा पूर्ण झाली आहे. उद्या (भारतीय वेळ) पुन्हा सुरू होईल.',
        ],
        'too_long' => [
            'en' => 'Please keep the question shorter (up to {max} characters).',
            'hi' => 'कृपया सवाल छोटा रखें ({max} अक्षरों तक)।',
            'mr' => 'कृपया प्रश्न लहान ठेवा ({max} अक्षरांपर्यंत).',
        ],
        'context_dropped' => [
            'en' => 'The record open on your screen is not available to you, so I did not use it.',
            'hi' => 'आपकी स्क्रीन पर खुला रिकॉर्ड आपके लिए उपलब्ध नहीं है, इसलिए मैंने उसका उपयोग नहीं किया।',
            'mr' => 'तुमच्या स्क्रीनवर उघडा असलेला रेकॉर्ड तुमच्यासाठी उपलब्ध नाही, म्हणून मी तो वापरला नाही.',
        ],


        // ---- P22b guided help: menus, prompts, pickers
        'm_find_order' => ['en' => 'Find an order', 'hi' => 'ऑर्डर खोजें', 'mr' => 'ऑर्डर शोधा'],
        'm_retailer_balance' => ['en' => 'Check a retailer balance', 'hi' => 'दुकान का बकाया देखें', 'mr' => 'दुकानाची थकबाकी पाहा'],
        'm_my_balances' => ['en' => 'My retailer balances', 'hi' => 'मेरी दुकानों का बकाया', 'mr' => 'माझ्या दुकानांची थकबाकी'],
        'm_pending_orders' => ['en' => 'Pending orders', 'hi' => 'लंबित ऑर्डर', 'mr' => 'प्रलंबित ऑर्डर'],
        'm_my_pending' => ['en' => 'My pending orders', 'hi' => 'मेरे लंबित ऑर्डर', 'mr' => 'माझ्या प्रलंबित ऑर्डर'],
        'm_my_orders' => ['en' => 'My orders', 'hi' => 'मेरे ऑर्डर', 'mr' => 'माझ्या ऑर्डर'],
        'm_order_blocked' => ['en' => 'Why is an order blocked?', 'hi' => 'ऑर्डर क्यों रुका है?', 'mr' => 'ऑर्डर का अडली आहे?'],
        'm_my_order_blocked' => ['en' => 'Why is my order blocked?', 'hi' => 'मेरा ऑर्डर क्यों रुका है?', 'mr' => 'माझी ऑर्डर का अडली आहे?'],
        'm_ca_export' => ['en' => 'CA/Tally export help', 'hi' => 'CA/Tally export मदद', 'mr' => 'CA/Tally export मदत'],
        'm_upi_help' => ['en' => 'UPI setup help', 'hi' => 'UPI सेटअप मदद', 'mr' => 'UPI सेटअप मदत'],
        'm_upi_driver' => ['en' => 'UPI QR help', 'hi' => 'UPI QR मदद', 'mr' => 'UPI QR मदत'],
        'm_today_summary' => ['en' => 'Today’s summary', 'hi' => 'आज का सारांश', 'mr' => 'आजचा सारांश'],
        'm_sales_help' => ['en' => 'How to use the sales screens', 'hi' => 'सेल्स स्क्रीन कैसे इस्तेमाल करें', 'mr' => 'सेल्स स्क्रीन कशा वापरायच्या'],
        'm_my_trips' => ['en' => 'My assigned trips', 'hi' => 'मेरी ट्रिप', 'mr' => 'माझ्या ट्रिप'],
        'm_remaining' => ['en' => 'Remaining deliveries', 'hi' => 'बाकी डिलीवरी', 'mr' => 'उरलेल्या डिलिव्हरी'],
        'm_payment_help' => ['en' => 'Cash / UPI / cheque / balance help', 'hi' => 'कैश / UPI / चेक / बैलेंस मदद', 'mr' => 'रोख / UPI / चेक / बॅलन्स मदत'],
        'm_all_topics' => ['en' => 'All help topics', 'hi' => 'सभी मदद विषय', 'mr' => 'सर्व मदत विषय'],
        'p_menu' => [
            'en' => 'What do you need help with? Choose a topic, or type your question.',
            'hi' => 'किस बारे में मदद चाहिए? विषय चुनें, या अपना सवाल लिखें।',
            'mr' => 'कशाबद्दल मदत हवी आहे? विषय निवडा, किंवा तुमचा प्रश्न लिहा.',
        ],
        'p_topics' => [
            'en' => 'Help topics you can open:',
            'hi' => 'ये मदद विषय खोल सकते हैं:',
            'mr' => 'हे मदत विषय उघडू शकता:',
        ],
        'unsupported' => [
            'en' => 'I can’t answer that here. I can help with these topics — choose one, or type an order number or shop name:',
            'hi' => 'इसका जवाब मैं यहाँ नहीं दे सकता। इन विषयों में मदद कर सकता हूँ — एक चुनें, या ऑर्डर नंबर या दुकान का नाम लिखें:',
            'mr' => 'याचे उत्तर मी इथे देऊ शकत नाही. या विषयांमध्ये मदत करू शकतो — एक निवडा, किंवा ऑर्डर नंबर किंवा दुकानाचे नाव लिहा:',
        ],
        'clarify_intent' => [
            'en' => 'Which of these do you mean?',
            'hi' => 'आपका मतलब इनमें से कौन सा है?',
            'mr' => 'तुम्हाला यापैकी कोणते म्हणायचे आहे?',
        ],
        'shop_what' => [
            'en' => 'What do you want to know about {shop} ({code})?',
            'hi' => '{shop} ({code}) के बारे में क्या जानना है?',
            'mr' => '{shop} ({code}) बद्दल काय जाणून घ्यायचे आहे?',
        ],
        'o_shop_balance' => ['en' => 'How much it owes', 'hi' => 'कितना बकाया है', 'mr' => 'किती थकबाकी आहे'],
        'o_shop_place' => ['en' => 'Can a new order be placed?', 'hi' => 'नया ऑर्डर हो सकता है?', 'mr' => 'नवी ऑर्डर होऊ शकते का?'],
        'p_find_order' => [
            'en' => 'Type the order number (for example SO/2026-27/00011), or choose one of the latest orders you can see:',
            'hi' => 'ऑर्डर नंबर लिखें (जैसे SO/2026-27/00011), या आपको दिखने वाले हाल के ऑर्डर में से चुनें:',
            'mr' => 'ऑर्डर नंबर लिहा (उदा. SO/2026-27/00011), किंवा तुम्हाला दिसणाऱ्या अलीकडच्या ऑर्डरपैकी एक निवडा:',
        ],
        'p_find_order_driver' => [
            'en' => 'Choose an order from your current trips, or type its number:',
            'hi' => 'अपनी चालू ट्रिप का ऑर्डर चुनें, या उसका नंबर लिखें:',
            'mr' => 'तुमच्या चालू ट्रिपमधील ऑर्डर निवडा, किंवा तिचा नंबर लिहा:',
        ],
        'no_orders_visible' => [
            'en' => 'There are no orders you can see yet.',
            'hi' => 'अभी आपको दिखने वाला कोई ऑर्डर नहीं है।',
            'mr' => 'अजून तुम्हाला दिसणारी कोणतीही ऑर्डर नाही.',
        ],
        'p_pick_shop' => [
            'en' => 'Choose a shop, or type its name or code:',
            'hi' => 'दुकान चुनें, या उसका नाम या कोड लिखें:',
            'mr' => 'दुकान निवडा, किंवा त्याचे नाव किंवा कोड लिहा:',
        ],
        'p_pick_shop_more' => [
            'en' => 'Only the first 12 are shown — type the name to find another shop.',
            'hi' => 'सिर्फ पहली 12 दिखाई गई हैं — दूसरी दुकान के लिए नाम लिखें।',
            'mr' => 'फक्त पहिली 12 दाखवली आहेत — दुसऱ्या दुकानासाठी नाव लिहा.',
        ],
        'balances_list' => [
            'en' => 'Shops with money due ({count} in total; largest first). Choose one for details, or type a shop name:',
            'hi' => 'जिन दुकानों पर बकाया है (कुल {count}; सबसे ज़्यादा पहले)। विवरण के लिए एक चुनें, या दुकान का नाम लिखें:',
            'mr' => 'ज्या दुकानांकडे थकबाकी आहे (एकूण {count}; सर्वात जास्त आधी). तपशिलासाठी एक निवडा, किंवा दुकानाचे नाव लिहा:',
        ],
        'balances_none' => [
            'en' => 'No shop you can see has money due right now. You can still type a shop name to check it.',
            'hi' => 'अभी आपको दिखने वाली किसी दुकान पर बकाया नहीं है। फिर भी किसी दुकान का नाम लिखकर जाँच सकते हैं।',
            'mr' => 'सध्या तुम्हाला दिसणाऱ्या कोणत्याही दुकानाकडे थकबाकी नाही. तरीही दुकानाचे नाव लिहून तपासू शकता.',
        ],
        'shops_none' => [
            'en' => 'No shops are assigned to you yet. Ask the office to assign your shops.',
            'hi' => 'अभी आपको कोई दुकान असाइन नहीं है। ऑफिस से अपनी दुकानें असाइन करवाएं।',
            'mr' => 'अजून तुम्हाला कोणतेही दुकान दिलेले नाही. ऑफिसकडून तुमची दुकाने दिली जातील असे करा.',
        ],
        'p_blocked_which' => [
            'en' => 'What is blocked?',
            'hi' => 'क्या रुका है?',
            'mr' => 'काय अडले आहे?',
        ],
        'o_blocked_new' => ['en' => 'A new order cannot be placed', 'hi' => 'नया ऑर्डर नहीं बन रहा', 'mr' => 'नवी ऑर्डर होत नाही'],
        'o_blocked_existing' => ['en' => 'An existing order is not moving', 'hi' => 'पुराना ऑर्डर आगे नहीं बढ़ रहा', 'mr' => 'जुनी ऑर्डर पुढे जात नाही'],
        'o_order_collect' => ['en' => 'How much can be collected?', 'hi' => 'कितनी रकम ली जा सकती है?', 'mr' => 'किती रक्कम घेता येईल?'],
        'o_order_blocked' => ['en' => 'Why is it not moving?', 'hi' => 'यह आगे क्यों नहीं बढ़ रहा?', 'mr' => 'ही पुढे का जात नाही?'],
        'p_ca_period' => [
            'en' => 'Which invoice period should I check?',
            'hi' => 'किस अवधि के इनवॉइस जाँचूँ?',
            'mr' => 'कोणत्या कालावधीचे इनव्हॉइस तपासू?',
        ],
        'o_this_month' => ['en' => 'This month', 'hi' => 'इस महीने', 'mr' => 'हा महिना'],
        'o_last_month' => ['en' => 'Last month', 'hi' => 'पिछला महीना', 'mr' => 'मागचा महिना'],
        'o_how_export' => ['en' => 'How the export works', 'hi' => 'export कैसे काम करता है', 'mr' => 'export कसे काम करते'],
        'p_payment_help' => [
            'en' => 'Which payment type do you need help with?',
            'hi' => 'किस भुगतान तरीके में मदद चाहिए?',
            'mr' => 'कोणत्या पेमेंट प्रकाराबद्दल मदत हवी आहे?',
        ],
        'o_cash' => ['en' => 'Cash', 'hi' => 'कैश', 'mr' => 'रोख'],
        'o_upi' => ['en' => 'UPI', 'hi' => 'UPI', 'mr' => 'UPI'],
        'o_cheque' => ['en' => 'Cheque', 'hi' => 'चेक', 'mr' => 'चेक'],
        'o_balance' => ['en' => 'Balance (pay later)', 'hi' => 'बैलेंस (बाद में भुगतान)', 'mr' => 'बॅलन्स (नंतर पेमेंट)'],
        'o_due_rule' => ['en' => 'Why is the amount due lower?', 'hi' => 'देय रकम कम क्यों है?', 'mr' => 'देय रक्कम कमी का आहे?'],
        'p_sales_help' => [
            'en' => 'Which screen do you need help with?',
            'hi' => 'किस स्क्रीन में मदद चाहिए?',
            'mr' => 'कोणत्या स्क्रीनबद्दल मदत हवी आहे?',
        ],
        'p_pick_delivery' => [
            'en' => 'Choose the order:',
            'hi' => 'ऑर्डर चुनें:',
            'mr' => 'ऑर्डर निवडा:',
        ],
        'remaining_head' => [
            'en' => 'Still to deliver on your current trips: {count}.',
            'hi' => 'आपकी चालू ट्रिप में अभी देना बाकी: {count}।',
            'mr' => 'तुमच्या चालू ट्रिपमध्ये अजून द्यायचे बाकी: {count}.',
        ],
        'remaining_none' => [
            'en' => 'Nothing is left to deliver on your current trips.',
            'hi' => 'आपकी चालू ट्रिप में देने को कुछ बाकी नहीं है।',
            'mr' => 'तुमच्या चालू ट्रिपमध्ये द्यायचे काहीही बाकी नाही.',
        ],
        'next_open_trip' => [
            'en' => 'Next: open the trip and tap "Arrived at This Stop" at the shop, then "Delivered".',
            'hi' => 'आगे: ट्रिप खोलें, दुकान पर "Arrived at This Stop" और फिर "Delivered" पर टैप करें।',
            'mr' => 'पुढे: ट्रिप उघडा, दुकानावर "Arrived at This Stop" आणि मग "Delivered" वर टॅप करा.',
        ],
        'driver_last_collection' => [
            'en' => 'Last collection recorded: {method} ₹{amount} — {state}.',
            'hi' => 'आखिरी दर्ज वसूली: {method} ₹{amount} — {state}।',
            'mr' => 'शेवटची नोंदलेली वसुली: {method} ₹{amount} — {state}.',
        ],
        'coll_RECORDED' => ['en' => 'recorded (as entered; not bank-verified)', 'hi' => 'दर्ज (जैसा लिखा; बैंक से जाँचा नहीं)', 'mr' => 'नोंदले (लिहिल्याप्रमाणे; बँकेकडून तपासले नाही)'],
        'coll_CHEQUE_PENDING' => ['en' => 'cheque waiting to clear — not yet a payment', 'hi' => 'चेक क्लियर होना बाकी — अभी भुगतान नहीं', 'mr' => 'चेक क्लिअर व्हायचा आहे — अजून पेमेंट नाही'],
        'coll_CHEQUE_CLEARED' => ['en' => 'cheque cleared — counted as a payment', 'hi' => 'चेक क्लियर — भुगतान में गिना गया', 'mr' => 'चेक क्लिअर — पेमेंटमध्ये मोजला'],
        'coll_CHEQUE_BOUNCED' => ['en' => 'cheque bounced — not a payment', 'hi' => 'चेक बाउंस — भुगतान नहीं', 'mr' => 'चेक बाउन्स — पेमेंट नाही'],
        'upi_qr_not_payment' => [
            'en' => 'Showing the QR does not confirm a payment. Save UPI only after the money is seen in the business UPI app; SADMS does not check UPI with the bank.',
            'hi' => 'QR दिखाने से भुगतान पक्का नहीं होता। बिज़नेस UPI ऐप में पैसा दिखने के बाद ही UPI सेव करें; SADMS बैंक से UPI नहीं जाँचता।',
            'mr' => 'QR दाखवल्याने पेमेंट पक्के होत नाही. बिझनेस UPI अ‍ॅपमध्ये पैसे दिसल्यानंतरच UPI सेव्ह करा; SADMS बँकेकडून UPI तपासत नाही.',
        ],
        'live_redacted' => [
            'en' => 'Live SADMS answer from {time} — figures are not kept in history. Check again for current figures.',
            'hi' => '{time} का लाइव SADMS जवाब — आंकड़े इतिहास में नहीं रखे जाते। मौजूदा आंकड़ों के लिए फिर से जाँचें।',
            'mr' => '{time} चे लाइव्ह SADMS उत्तर — आकडे इतिहासात ठेवले जात नाहीत. सध्याच्या आकड्यांसाठी पुन्हा तपासा.',
        ],
        'o_check_again' => ['en' => 'Check again', 'hi' => 'फिर से जाँचें', 'mr' => 'पुन्हा तपासा'],
        'blk_rate_change' => [
            'en' => 'Confirmed block: a rate change request on this order is waiting for a decision. The order cannot be approved until Admin decides it.',
            'hi' => 'पक्की रुकावट: इस ऑर्डर पर रेट बदलने का अनुरोध फैसले का इंतज़ार कर रहा है। Admin के फैसले तक ऑर्डर approve नहीं हो सकता।',
            'mr' => 'नक्की अडथळा: या ऑर्डरवर रेट बदलाची विनंती निर्णयाच्या प्रतीक्षेत आहे. Admin निर्णय घेईपर्यंत ऑर्डर approve होऊ शकत नाही.',
        ],
        'st_PENDING' => [
            'en' => 'It is waiting for approval by the office (Admin).',
            'hi' => 'यह ऑफिस (Admin) की मंज़ूरी का इंतज़ार कर रहा है।',
            'mr' => 'ही ऑफिसच्या (Admin) मंजुरीची वाट पाहत आहे.',
        ],
        'st_APPROVED' => [
            'en' => 'It is approved; next the office marks it "Packed".',
            'hi' => 'यह मंज़ूर है; आगे ऑफिस इसे "Packed" करेगा।',
            'mr' => 'ही मंजूर आहे; पुढे ऑफिस तिला "Packed" करेल.',
        ],
        'st_PACKED' => [
            'en' => 'It is packed; next the office dispatches it — normally on a vehicle plan in "Vehicle Plans". The invoice is created at dispatch.',
            'hi' => 'यह पैक है; आगे ऑफिस इसे भेजेगा — आमतौर पर "Vehicle Plans" में वाहन योजना से। इनवॉइस dispatch पर बनता है।',
            'mr' => 'ही पॅक आहे; पुढे ऑफिस ती पाठवेल — साधारणपणे "Vehicle Plans" मधील वाहन योजनेतून. इनव्हॉइस dispatch वेळी तयार होते.',
        ],
        'st_DISPATCHED' => [
            'en' => 'It has been dispatched and is with the driver; the driver records the delivery in "My Deliveries".',
            'hi' => 'यह भेजा जा चुका है और ड्राइवर के पास है; ड्राइवर "My Deliveries" में डिलीवरी दर्ज करेगा।',
            'mr' => 'ही पाठवली आहे आणि ड्रायव्हरकडे आहे; ड्रायव्हर "My Deliveries" मध्ये डिलिव्हरी नोंदवेल.',
        ],
        'st_OUT_FOR_DELIVERY' => [
            'en' => 'It is out for delivery with the driver; the driver records the result in "My Deliveries".',
            'hi' => 'यह डिलीवरी के लिए ड्राइवर के पास है; ड्राइवर "My Deliveries" में नतीजा दर्ज करेगा।',
            'mr' => 'ही डिलिव्हरीसाठी ड्रायव्हरकडे आहे; ड्रायव्हर "My Deliveries" मध्ये निकाल नोंदवेल.',
        ],
        'st_DELIVERED' => [
            'en' => 'It is delivered — nothing is blocking it. Any money still due is recorded from "Payment summary".',
            'hi' => 'यह डिलीवर हो चुका है — कोई रुकावट नहीं। बाकी रकम "Payment summary" से दर्ज होती है।',
            'mr' => 'ही डिलिव्हर झाली आहे — कोणताही अडथळा नाही. उरलेली रक्कम "Payment summary" मधून नोंदवली जाते.',
        ],
        'st_CANCELLED' => [
            'en' => 'It is cancelled and cannot move further. Place a new order if needed.',
            'hi' => 'यह रद्द है और आगे नहीं बढ़ सकता। ज़रूरत हो तो नया ऑर्डर बनाएं।',
            'mr' => 'ही रद्द आहे आणि पुढे जाऊ शकत नाही. गरज असल्यास नवी ऑर्डर करा.',
        ],
        'st_REJECTED' => [
            'en' => 'It was rejected and cannot move further. Place a new order if needed.',
            'hi' => 'यह अस्वीकार हुआ और आगे नहीं बढ़ सकता। ज़रूरत हो तो नया ऑर्डर बनाएं।',
            'mr' => 'ही नाकारली गेली आणि पुढे जाऊ शकत नाही. गरज असल्यास नवी ऑर्डर करा.',
        ],
        'you_can_move' => [
            'en' => 'You can change its status to: {list}.',
            'hi' => 'आप इसकी स्थिति बदल सकते हैं: {list}।',
            'mr' => 'तुम्ही तिची स्थिती बदलू शकता: {list}.',
        ],
        'you_cannot_move' => [
            'en' => 'Your role cannot change its status; the office does the next step.',
            'hi' => 'आपकी भूमिका इसकी स्थिति नहीं बदल सकती; अगला कदम ऑफिस करेगा।',
            'mr' => 'तुमच्या भूमिकेला तिची स्थिती बदलता येत नाही; पुढचे पाऊल ऑफिस घेईल.',
        ],
        'se_cancel_invoice' => [
            'en' => 'Cancel is not available to you because an invoice already exists — ask the office.',
            'hi' => 'आपके लिए Cancel उपलब्ध नहीं क्योंकि इनवॉइस बन चुका है — ऑफिस से कहें।',
            'mr' => 'तुमच्यासाठी Cancel उपलब्ध नाही कारण इनव्हॉइस आधीच तयार आहे — ऑफिसला सांगा.',
        ],

        // ---- tool errors
        'ORDER_NOT_FOUND' => [
            'en' => 'I could not find order {ref} among the orders you can see. Check the number, or open Orders.',
            'hi' => 'आपको दिखने वाले ऑर्डर में {ref} नहीं मिला। नंबर जाँचें, या Orders खोलें।',
            'mr' => 'तुम्हाला दिसणाऱ्या ऑर्डरमध्ये {ref} सापडला नाही. नंबर तपासा, किंवा Orders उघडा.',
        ],
        'NEED_ORDER' => [
            'en' => 'Which order? Type the order number (for example SO/2026-27/00011) or open the order and ask again.',
            'hi' => 'कौन सा ऑर्डर? ऑर्डर नंबर लिखें (जैसे SO/2026-27/00011) या ऑर्डर खोलकर फिर पूछें।',
            'mr' => 'कोणती ऑर्डर? ऑर्डर नंबर लिहा (उदा. SO/2026-27/00011) किंवा ऑर्डर उघडून पुन्हा विचारा.',
        ],
        'BAD_ORDER_REF' => [
            'en' => 'That does not look like an order number. Order numbers look like SO/2026-27/00011.',
            'hi' => 'यह ऑर्डर नंबर जैसा नहीं लगता। ऑर्डर नंबर SO/2026-27/00011 जैसा होता है।',
            'mr' => 'हा ऑर्डर नंबर वाटत नाही. ऑर्डर नंबर SO/2026-27/00011 असा असतो.',
        ],
        'RETAILER_NOT_FOUND' => [
            'en' => 'I could not find that shop among the shops you can see. Check the name or shop code.',
            'hi' => 'आपको दिखने वाली दुकानों में यह दुकान नहीं मिली। नाम या दुकान कोड जाँचें।',
            'mr' => 'तुम्हाला दिसणाऱ्या दुकानांमध्ये हे दुकान सापडले नाही. नाव किंवा दुकान कोड तपासा.',
        ],
        'NEED_RETAILER' => [
            'en' => 'Which shop? Type the shop name or shop code.',
            'hi' => 'कौन सी दुकान? दुकान का नाम या कोड लिखें।',
            'mr' => 'कोणते दुकान? दुकानाचे नाव किंवा कोड लिहा.',
        ],
        'TOOL_NOT_AVAILABLE' => [
            'en' => 'That information is not available for your role.',
            'hi' => 'यह जानकारी आपकी भूमिका (role) के लिए उपलब्ध नहीं है।',
            'mr' => 'ही माहिती तुमच्या भूमिकेसाठी (role) उपलब्ध नाही.',
        ],
        'CHECK_FAILED' => [
            'en' => 'I could not check this right now, so I am not guessing. Try again, or open the screen below.',
            'hi' => 'मैं अभी यह जाँच नहीं पाया, इसलिए अंदाज़ा नहीं लगा रहा। फिर कोशिश करें, या नीचे की स्क्रीन खोलें।',
            'mr' => 'मी आत्ता हे तपासू शकलो नाही, म्हणून अंदाज लावत नाही. पुन्हा प्रयत्न करा, किंवा खालील स्क्रीन उघडा.',
        ],
        'BAD_ARGUMENTS' => [
            'en' => 'I could not understand the dates or values. Use dates like 2026-10-07.',
            'hi' => 'तारीख या मान समझ नहीं आए। तारीख 2026-10-07 जैसी लिखें।',
            'mr' => 'तारीख किंवा मूल्य समजले नाही. तारीख 2026-10-07 अशी लिहा.',
        ],
        'RANGE_TOO_LONG' => [
            'en' => 'Please ask for at most 92 days at a time.',
            'hi' => 'कृपया एक बार में अधिकतम 92 दिनों के लिए पूछें।',
            'mr' => 'कृपया एका वेळी जास्तीत जास्त 92 दिवसांसाठी विचारा.',
        ],
        'clarify_retailer' => [
            'en' => 'More than one shop matches. Which one do you mean?',
            'hi' => 'एक से ज़्यादा दुकानें मिलती हैं। आपका मतलब कौन सी है?',
            'mr' => 'एकापेक्षा जास्त दुकाने जुळतात. तुम्हाला कोणते म्हणायचे आहे?',
        ],
        'clarify_order' => [
            'en' => 'More than one order matches. Which one do you mean?',
            'hi' => 'एक से ज़्यादा ऑर्डर मिलते हैं। आपका मतलब कौन सा है?',
            'mr' => 'एकापेक्षा जास्त ऑर्डर जुळतात. तुम्हाला कोणती म्हणायची आहे?',
        ],

        // ---- demo engine templates
        'no_match' => [
            'en' => 'I could not find this in the SADMS guide. Try one of the suggested questions, or ask the office.',
            'hi' => 'यह SADMS गाइड में नहीं मिला। सुझाए गए सवालों में से एक पूछें, या ऑफिस से संपर्क करें।',
            'mr' => 'हे SADMS मार्गदर्शकात सापडले नाही. सुचवलेल्या प्रश्नांपैकी एक विचारा, किंवा ऑफिसशी संपर्क करा.',
        ],
        'order_status' => [
            'en' => '{order} is "{status}". Billed ₹{billed}, received ₹{received}, outstanding ₹{outstanding}.',
            'hi' => '{order} की स्थिति "{status}" है। बिल ₹{billed}, प्राप्त ₹{received}, बकाया ₹{outstanding}।',
            'mr' => '{order} ची स्थिती "{status}" आहे. बिल ₹{billed}, मिळाले ₹{received}, थकबाकी ₹{outstanding}.',
        ],
        'order_cheque_hold' => [
            'en' => '₹{amount} is held by a pending driver cheque until Admin marks it cleared or bounced.',
            'hi' => '₹{amount} ड्राइवर के लंबित चेक में रुका है, जब तक Admin उसे cleared या bounced नहीं करता।',
            'mr' => '₹{amount} ड्रायव्हरच्या प्रलंबित चेकमध्ये अडकले आहेत, जोपर्यंत Admin तो cleared किंवा bounced करत नाही.',
        ],
        'order_last_attempt' => [
            'en' => 'Last delivery attempt: {outcome} on {at}.',
            'hi' => 'आखिरी डिलीवरी प्रयास: {outcome}, {at}।',
            'mr' => 'शेवटचा डिलिव्हरी प्रयत्न: {outcome}, {at}.',
        ],
        'driver_order' => [
            'en' => '{order} (trip {trip}) is "{status}".',
            'hi' => '{order} (ट्रिप {trip}) की स्थिति "{status}" है।',
            'mr' => '{order} (ट्रिप {trip}) ची स्थिती "{status}" आहे.',
        ],
        'collect_office' => [
            'en' => 'You can record up to ₹{now} on {order} now.',
            'hi' => '{order} पर अभी अधिकतम ₹{now} दर्ज कर सकते हैं।',
            'mr' => '{order} वर आत्ता जास्तीत जास्त ₹{now} नोंदवू शकता.',
        ],
        'collect_office_reason_cheque' => [
            'en' => 'Reason: outstanding is ₹{outstanding}, and ₹{cheque} of it is covered by a pending driver cheque. That part opens up only when Admin marks the cheque "Mark cleared" (it becomes the payment) or "Mark bounced" (only if the bank really returned it).',
            'hi' => 'कारण: बकाया ₹{outstanding} है, जिसमें से ₹{cheque} ड्राइवर के लंबित चेक से कवर है। वह हिस्सा तभी खुलेगा जब Admin चेक पर "Mark cleared" (वही भुगतान बन जाएगा) या "Mark bounced" (सिर्फ अगर बैंक ने सच में लौटाया हो) करेगा।',
            'mr' => 'कारण: थकबाकी ₹{outstanding} आहे, त्यापैकी ₹{cheque} ड्रायव्हरच्या प्रलंबित चेकने झाकले आहेत. तो भाग तेव्हाच खुला होईल जेव्हा Admin चेकवर "Mark cleared" (तेच पेमेंट होईल) किंवा "Mark bounced" (फक्त बँकेने खरोखर परत केला असेल तर) करेल.',
        ],
        'collect_office_reason' => [
            'en' => 'Reason: this is the unpaid balance (bill ₹{billed} − received ₹{received}, after credit notes).',
            'hi' => 'कारण: यह बाकी रकम है (बिल ₹{billed} − प्राप्त ₹{received}, क्रेडिट नोट के बाद)।',
            'mr' => 'कारण: ही उरलेली रक्कम आहे (बिल ₹{billed} − मिळाले ₹{received}, क्रेडिट नोटनंतर).',
        ],
        'collect_office_next' => [
            'en' => 'Next: open the order → "Payment summary" → "Add payment".',
            'hi' => 'आगे: ऑर्डर खोलें → "Payment summary" → "Add payment" पर टैप करें।',
            'mr' => 'पुढे: ऑर्डर उघडा → "Payment summary" → "Add payment" वर टॅप करा.',
        ],
        'collect_driver' => [
            'en' => 'If the customer accepts everything left on this trip, you can collect up to ₹{now} on {order}.',
            'hi' => 'अगर ग्राहक इस ट्रिप का बचा हुआ सारा माल ले, तो {order} पर अधिकतम ₹{now} ले सकते हैं।',
            'mr' => 'ग्राहकाने या ट्रिपचा उरलेला सर्व माल घेतला, तर {order} वर जास्तीत जास्त ₹{now} घेऊ शकता.',
        ],
        'collect_driver_reason' => [
            'en' => 'Reason: delivered value ₹{delivered} − money already received ₹{retained} − pending cheques ₹{cheques}, never above the bill balance ₹{outstanding}. If only part is accepted ("Partial Delivery"), the amount is lower — the screen shows it under "See amounts".',
            'hi' => 'कारण: दिया गया माल ₹{delivered} − पहले से मिला ₹{retained} − लंबित चेक ₹{cheques}, बिल बकाया ₹{outstanding} से ज़्यादा नहीं। अगर कुछ ही माल लिया ("Partial Delivery"), तो रकम कम होगी — "See amounts" में दिखेगी।',
            'mr' => 'कारण: दिलेला माल ₹{delivered} − आधी मिळालेले ₹{retained} − प्रलंबित चेक ₹{cheques}, बिल थकबाकी ₹{outstanding} पेक्षा जास्त नाही. काहीच माल घेतला ("Partial Delivery") तर रक्कम कमी होईल — "See amounts" मध्ये दिसेल.',
        ],
        'collect_driver_inactive' => [
            'en' => '{order} is not on an active (dispatched) trip of yours, so there is nothing to collect on it now.',
            'hi' => '{order} आपकी किसी चालू (dispatched) ट्रिप पर नहीं है, इसलिए अभी इस पर कुछ लेना नहीं है।',
            'mr' => '{order} तुमच्या कोणत्याही चालू (dispatched) ट्रिपवर नाही, त्यामुळे आत्ता त्यावर काही घ्यायचे नाही.',
        ],
        'collect_driver_nothing_left' => [
            'en' => 'Nothing is left to deliver for {order} on this trip, so there is nothing more to collect on it now. The office follows up on any balance.',
            'hi' => 'इस ट्रिप पर {order} का कुछ भी देना बाकी नहीं है, इसलिए अभी इस पर और कुछ लेना नहीं है। बाकी रकम ऑफिस देखेगा।',
            'mr' => 'या ट्रिपवर {order} चे काहीही द्यायचे बाकी नाही, त्यामुळे आत्ता त्यावर आणखी काही घ्यायचे नाही. उरलेली रक्कम ऑफिस पाहील.',
        ],
        'retailer_balance' => [
            'en' => '{shop} ({code}) owes ₹{total} on {count} order(s).',
            'hi' => '{shop} ({code}) पर {count} ऑर्डर का ₹{total} बकाया है।',
            'mr' => '{shop} ({code}) कडे {count} ऑर्डरची ₹{total} थकबाकी आहे.',
        ],
        'retailer_credit' => [
            'en' => 'Credit limit ₹{limit}, used ₹{exposure}, available ₹{available}.',
            'hi' => 'क्रेडिट लिमिट ₹{limit}, उपयोग ₹{exposure}, उपलब्ध ₹{available}।',
            'mr' => 'क्रेडिट मर्यादा ₹{limit}, वापरले ₹{exposure}, उपलब्ध ₹{available}.',
        ],
        'retailer_no_limit' => [
            'en' => 'No credit limit is set for this shop.',
            'hi' => 'इस दुकान की कोई क्रेडिट लिमिट तय नहीं है।',
            'mr' => 'या दुकानाची क्रेडिट मर्यादा ठरवलेली नाही.',
        ],
        'retailer_cheques' => [
            'en' => 'Pending driver cheques: ₹{amount} (not yet counted as received).',
            'hi' => 'लंबित ड्राइवर चेक: ₹{amount} (अभी प्राप्त में नहीं गिना)।',
            'mr' => 'प्रलंबित ड्रायव्हर चेक: ₹{amount} (अजून मिळालेल्यात मोजले नाहीत).',
        ],
        'place_blocked_credit' => [
            'en' => 'The order will be refused by the credit limit. Limit ₹{limit}, already used ₹{exposure}, room left ₹{room}{planned}.',
            'hi' => 'क्रेडिट लिमिट के कारण ऑर्डर रुकेगा। लिमिट ₹{limit}, पहले से उपयोग ₹{exposure}, बची जगह ₹{room}{planned}।',
            'mr' => 'क्रेडिट मर्यादेमुळे ऑर्डर अडेल. मर्यादा ₹{limit}, आधीच वापरले ₹{exposure}, उरलेली जागा ₹{room}{planned}.',
        ],
        'place_blocked_credit_next' => [
            'en' => 'Next: collect a payment first, or ask Admin to raise the limit in "Retailers".',
            'hi' => 'आगे: पहले भुगतान लें, या Admin से "Retailers" में लिमिट बढ़वाएं।',
            'mr' => 'पुढे: आधी पेमेंट घ्या, किंवा Admin कडून "Retailers" मध्ये मर्यादा वाढवून घ्या.',
        ],
        'place_room_note' => [
            'en' => 'Credit limit ₹{limit}, already used ₹{exposure}: an order worth more than ₹{room} will be refused until a payment is collected or Admin raises the limit.',
            'hi' => 'क्रेडिट लिमिट ₹{limit}, पहले से उपयोग ₹{exposure}: ₹{room} से ज़्यादा का ऑर्डर तब तक रुकेगा जब तक भुगतान न लिया जाए या Admin लिमिट न बढ़ाए।',
            'mr' => 'क्रेडिट मर्यादा ₹{limit}, आधीच वापरले ₹{exposure}: ₹{room} पेक्षा जास्त किंमतीची ऑर्डर पेमेंट घेईपर्यंत किंवा Admin मर्यादा वाढवेपर्यंत अडेल.',
        ],
        'place_inactive' => [
            'en' => '{shop} ({code}) is inactive, so orders cannot be placed for it. Ask Admin to reactivate it in "Retailers".',
            'hi' => '{shop} ({code}) निष्क्रिय (inactive) है, इसलिए ऑर्डर नहीं हो सकता। Admin से "Retailers" में फिर से चालू करवाएं।',
            'mr' => '{shop} ({code}) निष्क्रिय (inactive) आहे, त्यामुळे ऑर्डर होऊ शकत नाही. Admin कडून "Retailers" मध्ये पुन्हा चालू करून घ्या.',
        ],
        'place_ok' => [
            'en' => 'No shop-level block found for {shop} ({code}){room}. If "Place Order" still fails, read the red message: inactive product, below minimum order quantity, or the same product added twice.',
            'hi' => '{shop} ({code}) पर दुकान स्तर की कोई रोक नहीं मिली{room}। अगर "Place Order" फिर भी न हो, तो लाल संदेश पढ़ें: बंद प्रोडक्ट, न्यूनतम मात्रा से कम, या एक ही प्रोडक्ट दो बार।',
            'mr' => '{shop} ({code}) वर दुकान पातळीवर कोणताही अडथळा सापडला नाही{room}. तरीही "Place Order" होत नसेल, तर लाल संदेश वाचा: बंद प्रॉडक्ट, किमान प्रमाणापेक्षा कमी, किंवा एकच प्रॉडक्ट दोनदा.',
        ],
        'orders_found' => [
            'en' => '{count} {what} {scope}{range}: {breakdown}.',
            'hi' => '{scope}{range} {count} {what}: {breakdown}।',
            'mr' => '{scope}{range} {count} {what}: {breakdown}.',
        ],
        'orders_none' => [
            'en' => 'No {what} {scope}{range}.',
            'hi' => '{scope}{range} कोई {what} नहीं।',
            'mr' => '{scope}{range} एकही {what} नाही.',
        ],
        'what_open' => ['en' => 'open orders', 'hi' => 'खुले ऑर्डर', 'mr' => 'खुल्या ऑर्डर'],
        'what_orders' => ['en' => 'orders', 'hi' => 'ऑर्डर', 'mr' => 'ऑर्डर'],
        'scope_mine' => ['en' => 'for your shops', 'hi' => 'आपकी दुकानों के', 'mr' => 'तुमच्या दुकानांच्या'],
        'scope_all' => ['en' => 'in the company', 'hi' => 'कंपनी में', 'mr' => 'कंपनीत'],
        'trips' => [
            'en' => 'Trip {trip} ({date}): to deliver {todo}, delivered {done}, partly delivered {partial}, cancelled attempts {cancelled}.',
            'hi' => 'ट्रिप {trip} ({date}): देना बाकी {todo}, दिया {done}, आंशिक {partial}, रद्द प्रयास {cancelled}।',
            'mr' => 'ट्रिप {trip} ({date}): द्यायचे बाकी {todo}, दिले {done}, अंशतः {partial}, रद्द प्रयत्न {cancelled}.',
        ],
        'trips_none' => [
            'en' => 'You have no assigned trips right now.',
            'hi' => 'अभी आपकी कोई ट्रिप असाइन नहीं है।',
            'mr' => 'सध्या तुम्हाला कोणतीही ट्रिप दिलेली नाही.',
        ],
        'upi_ok' => [
            'en' => 'Business UPI details are set up (payee "{payee}"). The QR appears only after you choose UPI on the payment step and enter a valid amount (more than ₹0 and not above the amount due).',
            'hi' => 'बिज़नेस UPI जानकारी सेट है (payee "{payee}")। QR तभी दिखेगा जब पेमेंट स्टेप पर UPI चुनें और सही रकम डालें (₹0 से ज़्यादा और देय रकम से ज़्यादा नहीं)।',
            'mr' => 'बिझनेस UPI माहिती सेट आहे (payee "{payee}"). QR तेव्हाच दिसेल जेव्हा पेमेंट स्टेपवर UPI निवडाल आणि योग्य रक्कम टाकाल (₹0 पेक्षा जास्त आणि देय रकमेपेक्षा जास्त नाही).',
        ],
        'upi_missing_admin' => [
            'en' => 'The QR is not showing because the business UPI details are not configured. Open "Company Settings" → "UPI payment details", enter the UPI ID and payee name, then tap "Save UPI details".',
            'hi' => 'QR नहीं दिख रहा क्योंकि बिज़नेस UPI जानकारी सेट नहीं है। "Company Settings" → "UPI payment details" खोलें, UPI ID और payee नाम डालें, फिर "Save UPI details" पर टैप करें।',
            'mr' => 'QR दिसत नाही कारण बिझनेस UPI माहिती सेट केलेली नाही. "Company Settings" → "UPI payment details" उघडा, UPI ID आणि payee नाव टाका, मग "Save UPI details" वर टॅप करा.',
        ],
        'upi_missing_staff' => [
            'en' => 'The QR is not showing because the business UPI details are not configured. Only Admin can add them (Company Settings). Until then, take Cash or Cheque, or record the UPI reference the customer shows.',
            'hi' => 'QR नहीं दिख रहा क्योंकि बिज़नेस UPI जानकारी सेट नहीं है। इसे सिर्फ Admin जोड़ सकता है (Company Settings)। तब तक Cash या Cheque लें, या ग्राहक का UPI reference दर्ज करें।',
            'mr' => 'QR दिसत नाही कारण बिझनेस UPI माहिती सेट केलेली नाही. ती फक्त Admin जोडू शकतो (Company Settings). तोपर्यंत Cash किंवा Cheque घ्या, किंवा ग्राहकाचा UPI reference नोंदवा.',
        ],
        'upi_not_verified' => [
            'en' => 'SADMS does not verify UPI payments with the bank — check the payment on your UPI app.',
            'hi' => 'SADMS बैंक से UPI भुगतान की पुष्टि नहीं करता — भुगतान अपने UPI ऐप पर जाँचें।',
            'mr' => 'SADMS बँकेकडून UPI पेमेंटची पडताळणी करत नाही — पेमेंट तुमच्या UPI अ‍ॅपवर तपासा.',
        ],
        'ca_summary' => [
            'en' => 'CA / Tally export check for {range}: {invoices} invoice(s), {blocked} blocked, {errors} error(s), {warnings} warning(s).',
            'hi' => '{range} का CA / Tally export जाँच: {invoices} इनवॉइस, {blocked} रुके (blocked), {errors} त्रुटि, {warnings} चेतावनी।',
            'mr' => '{range} चा CA / Tally export तपास: {invoices} इनव्हॉइस, {blocked} अडलेले (blocked), {errors} त्रुटी, {warnings} इशारे.',
        ],
        'ca_next_blocked' => [
            'en' => 'Next: fix the records named above, or in "CA / Tally Export" generate with blocked invoices excluded. Warnings do not block.',
            'hi' => 'आगे: ऊपर बताए रिकॉर्ड ठीक करें, या "CA / Tally Export" में blocked इनवॉइस छोड़कर बनाएं। चेतावनी से रुकावट नहीं होती।',
            'mr' => 'पुढे: वर सांगितलेले रेकॉर्ड दुरुस्त करा, किंवा "CA / Tally Export" मध्ये blocked इनव्हॉइस वगळून तयार करा. इशाऱ्यांमुळे अडथळा येत नाही.',
        ],
        'ca_next_ok' => [
            'en' => 'Nothing is blocked. Open "CA / Tally Export" and tap "Generate Excel". (The CA test import is still pending.)',
            'hi' => 'कुछ भी रुका नहीं है। "CA / Tally Export" खोलें और "Generate Excel" पर टैप करें। (CA का टेस्ट इम्पोर्ट अभी बाकी है।)',
            'mr' => 'काहीही अडलेले नाही. "CA / Tally Export" उघडा आणि "Generate Excel" वर टॅप करा. (CA चा टेस्ट इम्पोर्ट अजून बाकी आहे.)',
        ],
        'summary_head' => [
            'en' => '{range} {scope}: {orders} order(s) created worth ₹{value}; {payments} payment(s) recorded ₹{paid}.',
            'hi' => '{range} {scope}: {orders} ऑर्डर बने, मूल्य ₹{value}; {payments} भुगतान दर्ज ₹{paid}।',
            'mr' => '{range} {scope}: {orders} ऑर्डर झाल्या, मूल्य ₹{value}; {payments} पेमेंट नोंदले ₹{paid}.',
        ],
        'summary_attempts' => [
            'en' => 'Delivery attempts: {list}.',
            'hi' => 'डिलीवरी प्रयास: {list}।',
            'mr' => 'डिलिव्हरी प्रयत्न: {list}.',
        ],
        'summary_driver' => [
            'en' => '{range}: delivery attempts {list}; collections {coll}.',
            'hi' => '{range}: डिलीवरी प्रयास {list}; वसूली {coll}।',
            'mr' => '{range}: डिलिव्हरी प्रयत्न {list}; वसुली {coll}.',
        ],
        'none' => ['en' => 'none', 'hi' => 'कोई नहीं', 'mr' => 'काहीही नाही'],
    ];

    public static function t(string $key, string $lang, array $vars = []): string
    {
        $row = self::T[$key] ?? null;
        if ($row === null) {
            return $key;
        }
        $s = $row[$lang] ?? $row['en'];
        foreach ($vars as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }

        return $s;
    }

    public static function has(string $key): bool
    {
        return isset(self::T[$key]);
    }

    /** ₹ amounts exactly as stored (2 decimals), Indian digit grouping: 1,23,456.50 */
    public static function inr(float|int|string $amount): string
    {
        $neg = (float) $amount < 0;
        $s = number_format(abs((float) $amount), 2, '.', '');
        [$int, $dec] = explode('.', $s);
        if (strlen($int) > 3) {
            $last3 = substr($int, -3);
            $rest = substr($int, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest . ',' . $last3;
        }

        return ($neg ? '-' : '') . $int . '.' . $dec;
    }
}
