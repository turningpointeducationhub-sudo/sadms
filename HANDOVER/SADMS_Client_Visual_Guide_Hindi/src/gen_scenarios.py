#!/usr/bin/env python3
"""Generates src/sections/07_scenarios.html from evidence/scenarios.jsonl (the isolated test run).
Every number in the tables comes from the harness output; only the Hindi wording is written here.
Run:  python3 src/gen_scenarios.py
"""
import json, html, os

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
rows = [json.loads(l) for l in open(os.path.join(ROOT, 'evidence', 'scenarios.jsonl'), encoding='utf-8')]

WHO = lambda w: 'Super Admin' if w == 'admin' else ('Driver' if w == 'drv' else 'Sales Executive')

# Hindi text for each step: (scenario, n) -> (screen/action, note)
STEP = {
 'common': {
   1: 'New Order → 10 × Demo Product @ ₹100 → <span class="btn">Submit Order</span>',
   2: 'Orders › ऑर्डर › <span class="btn">Approved</span>',
   3: 'Orders › ऑर्डर › <span class="btn">Packed</span>',
   4: 'Vehicle Plans › New Vehicle Plan › Mark as Planned › <span class="btn">Dispatch Vehicle</span>',
 },
 ('A', 5): 'My Deliveries › Delivered › <b>Full Delivery</b> › <b>Cash</b> ₹1,000 › Confirm',
 ('B', 5): 'My Deliveries › Delivered › <b>Full Delivery</b> › <b>Balance</b> (कुछ नहीं लिया)',
 ('B', 6): 'Payment summary › <span class="btn">Add payment</span> ₹1,000 (बाद में मिला नकद)',
 ('C', 5): 'My Deliveries › Delivered › <b>Partial Delivery</b>: 6 लिए, 4 नहीं › <b>Cash</b> ₹600',
 ('C', 6): 'Vehicle Plans › <span class="btn">Complete Plan</span>',
 ('D', 5): 'Partial Delivery 6 / 4 › Cash ₹600 (C जैसा)',
 ('D', 6): '<span class="btn">Complete Plan</span>',
 ('D', 7): 'Delivery Reconciliation › Receive Rejected Return › <b>Restock</b> 4',
 ('D', 8): 'Delivery Reconciliation › <span class="btn">Release Remaining for Re-planning</span>',
 ('D', 9): 'नई Vehicle Plan (ऑर्डर पात्र दिखता है) › <span class="btn">Dispatch Vehicle</span>',
 ('D', 10): 'ट्रिप 2 › Delivered › <b>Full Delivery</b> (बचे 4) › Cash ₹400',
 ('E', 5): 'Partial Delivery 6 / 4 › Cash ₹600 (C जैसा)',
 ('E', 6): '<span class="btn">Complete Plan</span>',
 ('E', 7): 'Receive Rejected Return › <b>Restock</b> 4',
 ('E', 8): 'Delivery Reconciliation › <span class="btn">Close Remaining Quantity</span> 4',
 ('E', 9): 'Credit note › <span class="btn">Issue credit note</span> (4 बंद इकाइयाँ)',
 ('E', 10): 'ऑर्डर पर <span class="btn">Delivered</span> बटन की कोशिश',
 ('F', 5): 'My Deliveries › Delivered › <b>Cancel Delivery</b> (कारण: Customer refused)',
 ('F', 6): '<span class="btn">Complete Plan</span>',
 ('F', 7): 'Receive Rejected Return › <b>Restock</b> 10',
 ('F', 8): 'Release for Re-planning (स्क्रीन पर बटन नहीं; नियम दिखाने हेतु API से)',
 ('F', 9): '<span class="btn">Close Remaining Quantity</span> (ऑर्डर अभी Dispatched)',
 ('F', 10): 'ऑर्डर पर <span class="btn">Cancel</span> की कोशिश',
 ('F', 11): 'ऑर्डर पर <span class="btn">Out for Delivery</span> बटन',
 ('F', 12): '<span class="btn">Close Remaining Quantity</span> 10',
 ('F', 13): 'Credit note › <span class="btn">Issue credit note</span> (10 इकाइयाँ)',
 ('F2', 5): 'My Deliveries › <b>Cancel Delivery</b> (कारण: Shop closed)',
 ('F2', 6): '<span class="btn">Complete Plan</span>',
 ('F2', 7): 'Receive Rejected Return › <b>Restock</b> 10',
 ('F2', 8): 'ऑर्डर पर <span class="btn">Out for Delivery</span> बटन',
 ('F2', 9): 'Release for Re-planning — <b>केवल API से</b> (स्क्रीन बटन नहीं दिखता)',
 ('F2', 10): 'नई Vehicle Plan › <span class="btn">Dispatch Vehicle</span>',
 ('F2', 11): 'ट्रिप 2 › <b>Full Delivery</b> › Cash ₹1,000',
 ('F3', 5): 'पहली बार: <b>Cancel Delivery</b> (दुकान बंद)',
 ('F3', 6): 'उसी ट्रिप पर बाद में: <b>Full Delivery</b> › Cash',
 ('G', 2): 'Order History › अपना Pending ऑर्डर › <span class="btn">Cancel</span>',
 ('G', 3): 'नया ऑर्डर (10 × ₹100)',
 ('G', 4): '<span class="btn">Approved</span>',
 ('G', 5): '<span class="btn">Packed</span>',
 ('G', 6): 'Packed ऑर्डर पर <span class="btn">Cancel</span>',
 ('H', 5): 'डिस्पैच के बाद <span class="btn">Cancel</span> की कोशिश',
 ('H', 6): 'डिस्पैच के बाद <span class="btn">Cancel</span> (आज अनुमति है)',
 ('I', 5): 'Delivered › <b>Full Delivery</b> › <b>Cheque</b> (नंबर, बैंक, तारीख)',
 ('I', 6): 'Delivery outcomes › <span class="btn">Mark cleared</span> + Cleared on',
 ('I2', 5): 'Delivered › <b>Full Delivery</b> › <b>Cheque</b>',
 ('I2', 6): 'Delivery outcomes › <span class="btn">Mark bounced</span> + Reason',
 ('J', 3): 'Payment summary › <span class="btn">Add payment</span> ₹1,000 अग्रिम',
 ('J', 4): '<span class="btn">Packed</span>',
 ('J', 5): '<span class="btn">Dispatch Vehicle</span>',
 ('J', 6): '<b>Partial Delivery</b>: 6 लिए, 4 टूटे › <b>Balance</b> (पहले ही भुगतान)',
 ('J', 7): '<span class="btn">Complete Plan</span>',
 ('J', 8): 'Receive Rejected Return › <b>Write Off</b> 4 (टूटे)',
 ('J', 9): '<span class="btn">Close Remaining Quantity</span> 4',
 ('J', 10): 'Credit note › <span class="btn">Issue credit note</span> (4)',
 ('J', 11): 'Credit note कार्ड › <span class="btn">Record completed refund</span> ₹400 (बैंक, UTR)',
 ('K', 5): '<b>Full Delivery</b> › <b>Balance</b> (₹1,000 बकाया)',
 ('K', 6): 'उसी दुकान का दूसरा ऑर्डर 10 × ₹100 → Submit',
 ('K', 7): 'छोटा ऑर्डर 5 × ₹100 → Submit',
 ('R', 2): 'Order History › ऑर्डर › Request rate change: ₹95',
 ('R', 3): 'रेट-अनुरोध लंबित रहते <span class="btn">Approved</span> की कोशिश',
 ('R', 4): 'Orders › rate-request कतार › Approve ₹95',
 ('R', 5): 'अब <span class="btn">Approved</span>',
}

MSG_HI = {
 'Part of this order was delivered item by item': 'मना: मात्रा-वार डिलीवरी हो चुकी है — मिलान से पूरा करें।',
 'Only an order that is OUT_FOR_DELIVERY can be released': 'मना: केवल Out for Delivery ऑर्डर Release हो सकता है; यह Dispatched है।',
 'Only an order that is OUT_FOR_DELIVERY can have remaining': 'मना: केवल Out for Delivery ऑर्डर की बाकी मात्रा बंद हो सकती है।',
 'Part of this order has already been delivered, returned or closed': 'मना: कुछ हिस्सा लौट / बंद हो चुका — Cancel की जगह Close / Return।',
 'Nothing is left to deliver for this order on this trip': 'मना: "Nothing is left to deliver for this order on this trip."',
 'This order has already been dispatched or invoiced': 'मना (403): "…already been dispatched or invoiced. Please ask the office to handle it."',
 'This order takes Demo Store to 2000.00': 'मना (422): "This order takes Demo Store to 2000.00 against a credit limit of 1500.00…"',
 'This order has a rate change request awaiting a decision': 'मना (422): "This order has a rate change request awaiting a decision."',
}

ST = {'PENDING': 'Pending', 'APPROVED': 'Approved', 'PACKED': 'Packed', 'DISPATCHED': 'Dispatched',
      'OUT_FOR_DELIVERY': 'Out for Delivery', 'DELIVERED': 'Delivered', 'CANCELLED': 'Cancelled'}
PS = {'UNPAID': 'Unpaid', 'PARTIAL': 'Partial', 'PAID': 'Paid', 'REFUND_DUE': 'Refund due', 'CREDITED': 'Credited'}

def rs(v):
    v = float(v)
    return '₹' + (f'{v:,.0f}' if v == int(v) else f'{v:,.2f}')

def cells(s):
    if not s:
        return None
    q, m = s['qty'], s['money']
    status = f"{ST.get(s['orderStatus'], s['orderStatus'])}<br/><span class='small'>{PS.get(s['paymentStatus'], s['paymentStatus'])}</span>"
    qty = f"दी {q['delivered']:g} · लौटनी {q['pendingReturn']:g}<br/>बंद {q['closed']:g} · खुली {q['open']:g}<br/><b>स्टॉक {s['stock']:g}</b>"
    inv = rs(m['invoiceTotal']) if m['invoiceTotal'] else '—'
    money = f"Inv {inv}" + (f" · CN {rs(m['creditNotes'])}" if m['creditNotes'] else '')
    money += f"<br/>मिला {rs(m['payments'])}" + (f" · चेक {rs(m['pendingCheques'])}" if m['pendingCheques'] else '') + (f" · रिफंड {rs(m['refunds'])}" if m['refunds'] else '')
    money += f"<br/><b>बकाया {rs(m['outstanding'])}</b>" + (f" · Refund due {rs(m['refundDue'])}" if m['refundDue'] else '')
    tgt = f"{s['targets']['kg']:g} KG<br/>{rs(s['targets']['revenue'])}<br/>Inc. ₹{s['incentive']:g}"
    return [status, qty, money, tgt]

scen = {}
order = []
for r in rows:
    if r['type'] == 'scenario':
        scen[r['id']] = {'title': r['title'], 'steps': [], 'extra': []}
        order.append(r['id'])
    elif r['type'] == 'step':
        scen[r['scenario']]['steps'].append(r)
    else:
        if 'scenario' in r: scen[r['scenario']]['extra'].append(r)

INFO = {
 'A': ('पूरी डिलीवरी, दरवाज़े पर नकद', 'Driver', 'कोई नहीं — ऑर्डर पूरा।', 'Delivered + Paid। स्टॉक 90, Invoice ₹1,000, लक्ष्य 10 KG / ₹1,000, Incentive ₹10 (काल्पनिक ₹1 / KG योजना)।', None),
 'B': ('पूरी डिलीवरी, भुगतान बाद में (Balance)', 'Super Admin / Sales Executive', 'ऑफ़िस या SE — बकाया वसूली।', 'Delivered + Unpaid, बकाया ₹1,000 → बाद में Add payment से Paid।', 'Balance चुनने पर ड्राइवर कुछ दर्ज नहीं करता; वसूली ऑफ़िस की ज़िम्मेदारी।'),
 'C': ('आंशिक डिलीवरी: 6 लिए, 4 नहीं (6 का नकद)', 'Super Admin', 'ऑफ़िस — बचे 4 का निर्णय: फिर भेजें (D) या बंद करें (E)।', 'Out for Delivery, Payment Partial, बकाया ₹400, 4 इकाइयाँ "लौटनी"। लक्ष्य में केवल दिया हिस्सा (6 KG / ₹600); Incentive ₹0 (ऑर्डर Delivered नहीं)।', 'Complete Plan के बाद ही Release / Close बटन सक्रिय होते हैं।'),
 'D': ('C से आगे: बचे 4 अगली ट्रिप में (बाद में डिलीवरी)', 'Driver', 'कोई नहीं — ऑर्डर पूरा।', 'Delivered + Paid। स्टॉक: वापसी पर 94, दूसरी डिस्पैच पर फिर 90। नया Invoice नहीं बना। Incentive ₹10।', 'नई ट्रिप में जोड़ने से पहले लौटे माल की वापसी दर्ज होनी चाहिए।'),
 'E': ('C से आगे: बचे 4 बंद, क्रेडिट नोट', 'Super Admin', 'कोई नहीं — हिसाब पूरा।', 'Payment Paid, बकाया ₹0 (₹600 मिला + ₹400 क्रेडिट नोट = ₹1,000)। स्टॉक 94।', 'ऑर्डर <b>Out for Delivery ही रहता है</b> (Closed with Shortfall); Delivered बटन मना; Incentive ₹0। यह मौजूदा कोड का व्यवहार है।'),
 'F': ('ग्राहक ने पूरा माल मना किया (Cancel Delivery) → बंद', 'Super Admin', 'कोई नहीं — हिसाब पूरा।', 'Payment Credited, बकाया ₹0, स्टॉक 100 (सब लौटा)। Invoice ₹1,000 और क्रेडिट नोट ₹1,000 दोनों रिकॉर्ड में।', 'Cancel Delivery के बाद ऑर्डर Dispatched रहता है — Release / Close / Cancel तीनों मना। रास्ता: ऑफ़िस Out for Delivery बटन → Close → Credit note। ऑर्डर Out for Delivery ही रहता है।'),
 'F2': ('पूरा माल मना → बाद की ट्रिप में फिर भेजना', 'Driver', 'कोई नहीं।', 'दूसरी ट्रिप पर Delivered + Paid।', '<b>स्क्रीन पर Release बटन नहीं दिखता</b> (मिलान-स्थिति OPEN है, PARTIAL नहीं)। यह रास्ता परीक्षण में केवल सीधे API से चला — स्क्रीन से उपलब्ध नहीं। ज़रूरत हो तो डेवलपर सहायता लें।'),
 'F3': ('उसी ट्रिप पर दोबारा कोशिश', 'Super Admin', 'ऑफ़िस — F या F2 का रास्ता।', 'दूसरी कोशिश सर्वर ने मना की; ऑर्डर Dispatched, 10 इकाइयाँ लौटनी।', 'एक ट्रिप पर एक ऑर्डर का परिणाम एक ही बार।'),
 'G': ('डिस्पैच से पहले रद्दीकरण', '—', 'कोई नहीं।', 'दोनों ऑर्डर Cancelled; स्टॉक 100 (कभी घटा ही नहीं); कोई Invoice नहीं।', 'तालिका का "बकाया" कॉलम रद्द ऑर्डर का ऑर्डर-मूल्य दिखाता है; रद्द ऑर्डर से कुछ वसूलना नहीं।'),
 'H': ('डिस्पैच / Invoice के बाद रद्दीकरण', 'Super Admin', 'ऑफ़िस / CA — Invoice का लेखा-निर्णय।', 'SE को मना (403)। Super Admin Cancel कर सकता है: स्टॉक 100 पर लौटता है, पर <b>Invoice ₹1,000 बना रहता है</b> और कोई क्रेडिट नोट नहीं बनता।', 'सीमा: रद्द ऑर्डर पर Invoice बचा रहता है (CA / Tally Export रद्द ऑर्डर को छोड़ देता है)। इसे रोकने का प्रस्ताव P19 <b>लागू नहीं</b> — क्लाइंट निर्णय लंबित।'),
 'I': ('दरवाज़े पर चेक, बाद में पास', 'Super Admin', 'कोई नहीं।', 'चेक मिलने पर Unpaid + "चेक ₹1,000 लंबित"; Mark cleared के बाद Paid।', 'चेक पास होने तक बकाया खुला दिखता है।'),
 'I2': ('दरवाज़े पर चेक, बाद में बाउंस', 'Super Admin / Sales Executive', 'ऑफ़िस / SE — नई वसूली।', 'Mark bounced के बाद Unpaid, बकाया ₹1,000।', 'माल दिया जा चुका है (Delivered); बाउंस से डिलीवरी नहीं बदलती।'),
 'J': ('अग्रिम भुगतान, आंशिक डिलीवरी, क्रेडिट नोट, रिफंड', 'Super Admin', 'कोई नहीं।', 'अंत में Paid: ₹1,000 मिला − ₹400 क्रेडिट नोट − ₹400 रिफंड। स्टॉक 90 (4 Write Off)।', 'रिफंड का पैसा SADMS के बाहर (बैंक) भेजा जाता है; SADMS केवल दर्ज करता है। ऑर्डर Out for Delivery रहता है।'),
 'K': ('क्रेडिट-सीमा ₹1,500', 'Sales Executive', 'SE / ऑफ़िस — भुगतान लें या सीमा बढ़ाएँ।', 'पहला ₹1,000 बकाया; दूसरा ₹1,000 ऑर्डर मना (कुल ₹2,000 &gt; ₹1,500); ₹500 का ऑर्डर स्वीकार (कुल ठीक ₹1,500)।', 'उत्पादन में किसी दुकान पर अभी सीमा सेट नहीं।'),
 'T': ('GST 5%, "Prices include GST" चालू (डिफ़ॉल्ट)', '—', '—', 'कर-योग्य ₹952.38 + CGST ₹23.81 + SGST ₹23.81 = <b>₹1,000.00</b>; Invoice भी ₹1,000.00; round off 0.00।', None),
 'T2': ('GST 5%, "Prices include GST" बंद', '—', '—', 'कर-योग्य ₹1,000.00 + CGST ₹25.00 + SGST ₹25.00 = <b>₹1,050.00</b>।', None),
 'R': ('रेट-परिवर्तन अनुरोध पर स्वीकृति रुकना', 'Super Admin', 'ऑफ़िस — Packed, ट्रिप।', 'अनुरोध लंबित रहते Approve मना; ₹95 स्वीकृत होने पर ऑर्डर-कुल ₹950, फिर Approved।', None),
}

def msg_hi(m):
    if not m:
        return ''
    for k, v in MSG_HI.items():
        if k in m:
            return v
    return html.escape(m)

out = []
out.append('<!-- GENERATED by src/gen_scenarios.py from evidence/scenarios.jsonl — edit the generator, not this file. -->')
out.append('''<h1 id="s7"><span class="num">7.</span> एक ऑर्डर, कई परिस्थितियाँ (उदाहरण A–J)</h1>
<p>सभी उदाहरण <b>काल्पनिक</b> हैं: दुकान "Demo Store", उत्पाद "Demo Product" (₹100 प्रति इकाई, 1 KG, शुरुआती स्टॉक 100), ऑर्डर 10 इकाई = ₹1,000, GST 0% (उदाहरण T को छोड़कर)। हर पंक्ति के आँकड़े उत्पादन जैसे ही कोड की <b>अलग परीक्षण-प्रति</b> (MariaDB 11.8, काल्पनिक डेटा) पर असल में चलाकर लिए गए हैं — हाथ से गढ़े नहीं। Incentive के लिए ₹1 प्रति KG की <b>काल्पनिक</b> योजना रखी गई (उत्पादन में कोई सक्रिय योजना नहीं)। <span class="tag test">परीक्षण · 05-10-2026</span></p>
<div class="box"><span class="h">तालिका कैसे पढ़ें</span>
<ul>
<li><b>मात्रा</b>: दी = दुकान ने ली · लौटनी = ड्राइवर वापस लाया, ऑफ़िस में दर्ज होना बाकी · बंद = Close Remaining से बंद · खुली = न दी, न बंद।</li>
<li><b>पैसा</b>: Inv = Invoice · CN = Credit note · मिला = सक्रिय भुगतान · चेक = पास होने का इंतज़ार।</li>
<li>पीली कोशिका = इस कदम से बदला। लाल पाठ = सर्वर ने मना किया (कुछ नहीं बदला)।</li>
</ul></div>''')

# common start
a = scen['A']['steps']
out.append('<h2 id="s7-common">7.1 सामान्य शुरुआत (हर उदाहरण में कदम 1–4)</h2>')

def table(steps, start_prev=None, show_from=1):
    t = ['<table class="steps"><thead><tr><th style="width:12pt">#</th><th style="width:42pt">कौन</th><th>स्क्रीन → कदम</th><th style="width:58pt">स्टेटस / भुगतान</th><th style="width:70pt">मात्रा · स्टॉक</th><th style="width:104pt">पैसा</th><th style="width:44pt">लक्ष्य · Inc.</th></tr></thead><tbody>']
    prev = start_prev
    for st in steps:
        if st['n'] < show_from:
            if st.get('state'):
                prev = cells(st['state'])
            continue
        key = (st['scenario'], st['n'])
        what = STEP.get(key) or STEP['common'].get(st['n'], html.escape(st['what']))
        c = cells(st.get('state'))
        err = st['http'] >= 400
        if err:
            what += f"<br/><span class='msg' style='color:#a3262a'>{msg_hi(st.get('message'))}</span>"
        if c is None:
            c = ['Pending<br/><span class="small">Unpaid</span>', 'दी 0 · लौटनी 0<br/>बंद 0 · खुली 10<br/><b>स्टॉक 100</b>', 'Inv —<br/>मिला ₹0<br/><b>बकाया —</b>', '0 KG<br/>₹0<br/>Inc. ₹0']
            if err:
                c = ['—'] * 4
        tds = []
        for i, v in enumerate(c):
            cls = 'c'
            if prev is not None and v != prev[i] and not err:
                cls += ' chg'
            tds.append(f'<td class="{cls}">{v}</td>')
        t.append(f"<tr><td class='c'>{st['n']}</td><td>{WHO(st['who'])}</td><td{' class=err' if err else ''}>{what}</td>{''.join(tds)}</tr>")
        if not err:
            prev = c
    t.append('</tbody></table>')
    return '\n'.join(t)

out.append('<p>ऑर्डर बनने से डिस्पैच तक हर उदाहरण एक जैसा है। ध्यान दें: स्टॉक और Invoice <b>डिस्पैच पर</b> बदलते हैं, ऑर्डर या स्वीकृति पर नहीं।</p>')
out.append(table(a[:4]))

def block(sid, h2id, title_no):
    s = scen[sid]
    hi_title, nxt_who, nxt, final, lim = INFO[sid]
    start = 5
    if sid in ('G', 'R'):
        start = 1
    if sid == 'J':
        start = 3
    prev = None
    for st in s['steps']:
        if st['n'] < start and st.get('state'):
            prev = cells(st['state'])
    o = [f'<div class="scn" id="{h2id}"><div class="sh"><span class="id">{sid}</span><span class="t">{hi_title}</span></div><div class="sb">']
    if start > 1:
        o.append(f'<p class="small">कदम 1–{start - 1}: सामान्य शुरुआत (7.1)।</p>')
    o.append(table(s['steps'], start_prev=prev, show_from=start))
    o.append('<div class="outcome">')
    o.append(f'<div><b>अंतिम परिणाम:</b> {final}</div>')
    o.append(f'<div><b>अगला व्यक्ति:</b> {nxt}</div>')
    if lim:
        o.append(f'<div class="lim" style="grid-column:1 / span 2"><b>सीमा / ध्यान दें:</b> {lim}</div>')
    o.append('</div></div></div>')
    return '\n'.join(o)

sections = [
 ('s7-delivery', '7.2 डिलीवरी और भुगतान के मूल रास्ते', ['A', 'B', 'I', 'I2']),
 ('s7-partial', '7.3 आंशिक डिलीवरी — फिर भेजना या बंद करना', ['C', 'D', 'E']),
 ('s7-refused', '7.4 पूरा माल मना (असफल डिलीवरी)', ['F', 'F2', 'F3']),
 ('s7-cancel', '7.5 रद्दीकरण', ['G', 'H']),
 ('s7-advance', '7.6 अग्रिम भुगतान, क्रेडिट नोट और रिफंड', ['J']),
 ('s7-rules', '7.7 नियम जो ऑर्डर रोकते हैं', ['K', 'R']),
]
for hid, title, ids in sections:
    out.append(f'<h2 id="{hid}">{title}</h2>')
    for sid in ids:
        out.append(block(sid, 'scn-' + sid.lower(), title))

# tax illustration
tax = {e['scenario']: e for s_ in ('T', 'T2') for e in scen[s_]['extra'] if e['type'] == 'tax'}
t1, t2 = tax['T']['order'], tax['T2']['order']
out.append('<h2 id="s7-tax">7.8 GST का असर (उदाहरण T और T2)</h2>')
out.append('<p>वही 10 × ₹100, पर उत्पाद पर GST 5% (राज्य के अंदर: CGST + SGST)। अंतर केवल उत्पाद की सेटिंग <b>"Prices include GST"</b> का है।</p>')
out.append(f'''<table class="keep"><thead><tr><th></th><th>T: Prices include GST <b>चालू</b> (डिफ़ॉल्ट)</th><th>T2: Prices include GST <b>बंद</b></th></tr></thead><tbody>
<tr><th>कर-योग्य राशि</th><td>₹{t1['taxable_amount']}</td><td>₹{t2['taxable_amount']}</td></tr>
<tr><th>CGST 2.5%</th><td>₹{t1['cgst_amount']}</td><td>₹{t2['cgst_amount']}</td></tr>
<tr><th>SGST 2.5%</th><td>₹{t1['sgst_amount']}</td><td>₹{t2['sgst_amount']}</td></tr>
<tr><th>ऑर्डर / Invoice कुल</th><td><b>₹{t1['total_amount']}</b></td><td><b>₹{t2['total_amount']}</b></td></tr>
<tr><th>Round off</th><td>{t1['round_off']}</td><td>{t2['round_off']}</td></tr>
</tbody></table>''')
out.append('<p class="small">राशि कभी पूरे रुपये में गोल नहीं की जाती — ठीक पैसे तक दर्ज होती है। T में आंशिक डिलीवरी (6) पर ड्राइवर को "Due now" ₹600 दिखा, क्योंकि उत्पाद की दर में GST शामिल है।</p>')

out.append('''<div class="box warn"><span class="h">इन उदाहरणों से सीख</span><ul>
<li>स्टॉक और Invoice <b>डिस्पैच</b> पर बदलते हैं; डिलीवरी पर नहीं।</li>
<li>आंशिक या असफल डिलीवरी के बाद ऑर्डर <b>Delivered तभी बनता है</b> जब बाकी माल किसी ट्रिप पर सच में दिया जाए (D, F2)। बंद (Close) किया गया ऑर्डर Out for Delivery ही रहता है (E, F, J) और Incentive नहीं कमाता।</li>
<li>पूरा माल मना होने पर दोबारा भेजने का स्क्रीन-रास्ता नहीं है (F2) — यह अनुभाग 11 की खुली सीमा है।</li>
<li>डिस्पैच के बाद ऑफ़िस-Cancel Invoice को नहीं हटाता (H)।</li>
</ul></div>''')

open(os.path.join(ROOT, 'src', 'sections', '07_scenarios.html'), 'w', encoding='utf-8').write('\n'.join(out) + '\n')
print('written 07_scenarios.html')
