<?php

declare(strict_types=1);

/*
 * SADMS landing page with the chat widget. Prices come from pricing.json and contact details from
 * .env, so the page and the AI assistant always say the same thing. Every claim on this page must
 * match knowledge/01-product.md.
 */

use SalesAgent\Config;
use SalesAgent\Env;
use SalesAgent\Pricing;

$appRoot = getenv('SALES_AGENT_ROOT') ?: ($_SERVER['SALES_AGENT_ROOT'] ?? dirname(__DIR__));
require $appRoot . '/vendor/autoload.php';
Env::load($appRoot . '/.env');
$config = Config::fromEnvironment($appRoot);
$pricing = Pricing::fromFile($appRoot . '/pricing.json');
$offer = $pricing->activeOffer(new DateTimeImmutable('now', new DateTimeZone($config->timezone)));

$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$rs = static fn (int $n): string => '₹' . Pricing::indianNumber($n);
$wa = $config->salesWhatsapp !== '' ? 'https://wa.me/' . $config->salesWhatsapp . '?text=' . rawurlencode('Hi, I want to know about SADMS') : '';
$offerEnd = $offer !== null && !empty($offer['valid_until']) ? (new DateTimeImmutable((string) $offer['valid_until']))->format('j F Y') : '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>SADMS · Distribution Software</title>
<meta name="description" content="SADMS runs a distributor's salesman orders, GST invoices, delivery photo-proof and payment collection in one web app. Made in Maharashtra, with training in Marathi and Hindi.">
<meta name="theme-color" content="#0b6e4f">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Mukta:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--bg:#ffffff;--soft:#f2f8f5;--ink:#122019;--muted:#4f5d57;--line:#dce6e1;--brand:#0b6e4f;--brand-deep:#08523b;--brand-ink:#ffffff;--accent:#e8a317;--card:#ffffff;--ok:#13795b}
@media (prefers-color-scheme: dark){:root:not([data-theme="light"]){--bg:#0e1613;--soft:#13201b;--ink:#e6efeb;--muted:#a3b3ac;--line:#24342e;--brand:#2fae84;--brand-deep:#1f8a66;--brand-ink:#04130d;--card:#15211c;--ok:#4cc79c}}
:root[data-theme="dark"]{--bg:#0e1613;--soft:#13201b;--ink:#e6efeb;--muted:#a3b3ac;--line:#24342e;--brand:#2fae84;--brand-deep:#1f8a66;--brand-ink:#04130d;--card:#15211c;--ok:#4cc79c}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;background:var(--bg);color:var(--ink);font:17px/1.55 Mukta,system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif}
a{color:var(--brand)}
img,svg{max-width:100%}
.wrap{max-width:1120px;margin:0 auto;padding:0 16px}
header{position:sticky;top:0;z-index:5;background:color-mix(in srgb,var(--bg) 92%,transparent);backdrop-filter:blur(8px);border-bottom:1px solid var(--line)}
.bar{display:flex;align-items:center;gap:16px;height:64px}
.logo{display:flex;align-items:baseline;gap:8px;text-decoration:none;color:var(--ink)}
.logo b{font-size:26px;font-weight:800;letter-spacing:.5px;color:var(--brand)}
.logo span{font-size:13px;color:var(--muted);display:none}
@media (min-width:640px){.logo span{display:inline}}
nav{margin-left:auto;display:flex;gap:20px;align-items:center}
nav a{text-decoration:none;color:var(--ink);font-weight:500}
nav .hide-sm{display:none}
@media (min-width:860px){nav .hide-sm{display:inline}}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:0;cursor:pointer;text-decoration:none;font:inherit;font-weight:700;border-radius:10px;padding:12px 18px;line-height:1.2;white-space:nowrap}
.btn-primary{background:var(--brand);color:var(--brand-ink)}
.btn-primary:hover{background:var(--brand-deep)}
.btn-ghost{background:transparent;color:var(--ink);border:1.5px solid var(--line)}
.btn-ghost:hover{border-color:var(--brand)}
.btn:focus-visible,a:focus-visible,summary:focus-visible{outline:3px solid var(--accent);outline-offset:2px}
.hero{padding:48px 0 40px}
.hero-grid{display:grid;gap:36px}
@media (min-width:900px){.hero-grid{grid-template-columns:1.1fr .9fr;align-items:center}}
h1{font-size:clamp(34px,5.4vw,54px);line-height:1.08;margin:0 0 16px;font-weight:800;letter-spacing:-.5px}
.lead{font-size:20px;color:var(--muted);margin:0 0 14px;max-width:38em}
.lines{margin:0 0 24px;color:var(--ink);font-weight:600;font-size:18px}
.lines span{display:block}
.ctas{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:22px}
.facts{display:flex;flex-wrap:wrap;gap:8px 20px;padding:0;margin:0;list-style:none;color:var(--muted);font-size:15px}
.facts li::before{content:"";display:inline-block;width:8px;height:8px;border-radius:2px;background:var(--ok);margin-right:8px;vertical-align:middle}
.phone{justify-self:center;width:min(360px,100%);background:var(--card);border:1px solid var(--line);border-radius:26px;padding:18px;box-shadow:0 18px 50px rgba(8,82,59,.14)}
.phone h3{margin:0 0 4px;font-size:15px;color:var(--muted);font-weight:600}
.phone .order{font-weight:700;font-size:17px;margin-bottom:12px}
.steps{list-style:none;margin:0;padding:0;display:grid;gap:10px}
.steps li{display:grid;grid-template-columns:26px 1fr;gap:10px;align-items:start;padding:10px;border:1px solid var(--line);border-radius:12px}
.steps li i{width:26px;height:26px;border-radius:8px;display:grid;place-items:center;background:var(--soft);color:var(--brand);font-style:normal;font-weight:800;font-size:14px}
.steps li b{display:block;font-size:15px}
.steps li small{color:var(--muted);font-size:13.5px}
.steps li.done i{background:var(--brand);color:var(--brand-ink)}
.sample{margin:10px 2px 0;font-size:12px;color:var(--muted)}
section{padding:56px 0}
section.soft{background:var(--soft)}
h2{font-size:clamp(28px,3.6vw,38px);line-height:1.15;margin:0 0 10px;font-weight:800}
.sub{color:var(--muted);margin:0 0 28px;max-width:44em;font-size:18px}
.grid{display:grid;gap:16px}
@media (min-width:700px){.g2{grid-template-columns:repeat(2,1fr)}.g3{grid-template-columns:repeat(3,1fr)}.g4{grid-template-columns:repeat(2,1fr)}}
@media (min-width:1000px){.g4{grid-template-columns:repeat(4,1fr)}}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:20px}
.card h3{margin:0 0 6px;font-size:19px}
.card p{margin:0;color:var(--muted)}
.pain{font-size:14px;font-weight:700;color:var(--accent);text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px}
.flow{counter-reset:s;list-style:none;margin:0;padding:0;display:grid;gap:14px}
@media (min-width:800px){.flow{grid-template-columns:repeat(3,1fr)}}
.flow li{counter-increment:s;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px 18px 18px 64px;position:relative}
.flow li::before{content:counter(s);position:absolute;left:18px;top:18px;width:32px;height:32px;border-radius:9px;background:var(--brand);color:var(--brand-ink);display:grid;place-items:center;font-weight:800}
.flow b{display:block;font-size:18px}
.flow span{color:var(--muted)}
.role ul{margin:10px 0 0;padding-left:18px;color:var(--muted)}
.role li{margin:4px 0}
.plans{display:grid;gap:16px}
@media (min-width:860px){.plans{grid-template-columns:repeat(3,1fr)}}
.plan{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:24px;display:flex;flex-direction:column;gap:8px}
.plan.pick{border:2px solid var(--brand)}
.plan h3{margin:0;font-size:22px}
.price{font-size:34px;font-weight:800;line-height:1.1}
.price small{font-size:15px;font-weight:500;color:var(--muted)}
.plan ul{margin:6px 0 0;padding-left:18px;color:var(--muted)}
.note{color:var(--muted);font-size:15px;margin-top:18px}
.offer{display:flex;flex-wrap:wrap;gap:6px 16px;align-items:center;background:var(--card);border:1.5px dashed var(--accent);border-radius:14px;padding:14px 18px;margin-bottom:22px}
.offer b{color:var(--ink)}
details{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px 18px}
details+details{margin-top:10px}
summary{cursor:pointer;font-weight:700;font-size:18px}
details p{margin:10px 0 0;color:var(--muted)}
.final{text-align:center}
.final .ctas{justify-content:center}
footer{border-top:1px solid var(--line);padding:28px 0 96px;color:var(--muted);font-size:15px}
footer .wrap{display:flex;flex-wrap:wrap;gap:12px 28px;justify-content:space-between}
</style>
</head>
<body>
<header>
  <div class="wrap bar">
    <a class="logo" href="#top" aria-label="SADMS home"><b>SADMS</b><span>by <?= $e($config->companyName) ?></span></a>
    <nav aria-label="Main">
      <a class="hide-sm" href="#how">How it works</a>
      <a class="hide-sm" href="#pricing">Pricing</a>
      <a class="hide-sm" href="#faq">FAQ</a>
      <button class="btn btn-primary" type="button" data-ask="I would like a free demo of SADMS.">Free demo</button>
    </nav>
  </div>
</header>

<main id="top">
  <div class="hero">
    <div class="wrap hero-grid">
      <div>
        <h1>From order to payment, your whole distribution business in one app.</h1>
        <p class="lead">Salesmen take orders on their phone. The GST invoice is made at dispatch. Drivers record delivery with a photo and signature. You see every rupee that shops still owe.</p>
        <p class="lines" lang="hi"><span>ऑर्डर से पेमेंट तक — पूरा डिस्ट्रीब्यूशन एक ही ऐप में।</span><span lang="mr">ऑर्डरपासून पेमेंटपर्यंत — संपूर्ण डिस्ट्रिब्युशन एकाच ॲपमध्ये.</span></p>
        <div class="ctas">
          <button class="btn btn-primary" type="button" data-ask="">Ask our assistant now</button>
          <?php if ($wa !== ''): ?><a class="btn btn-ghost" href="<?= $e($wa) ?>" target="_blank" rel="noopener">WhatsApp us</a><?php endif; ?>
        </div>
        <ul class="facts">
          <li>Works in any phone browser</li>
          <li>Marathi and Hindi names on bills</li>
          <li>Live in about a week</li>
        </ul>
      </div>
      <div class="phone" aria-label="Example of one order moving through SADMS">
        <h3>One order in SADMS</h3>
        <div class="order">SO/2026-27/00123 · Demo Store</div>
        <ol class="steps">
          <li class="done"><i>1</i><div><b>Order on the salesman's phone</b><small>Atta 10 kg × 10 bags, stock checked</small></div></li>
          <li class="done"><i>2</i><div><b>Approved and packed</b><small>Rate change approved by the office</small></div></li>
          <li class="done"><i>3</i><div><b>Dispatched, GST invoice ready</b><small>INV/2026-27/00968 · ₹10,500.00</small></div></li>
          <li class="done"><i>4</i><div><b>Delivered with proof</b><small>Photo and shop signature captured</small></div></li>
          <li><i>5</i><div><b>Payment collected</b><small>UPI QR shown at the door · Paid</small></div></li>
        </ol>
        <p class="sample">Sample data for illustration.</p>
      </div>
    </div>
  </div>

  <section class="soft" id="problems">
    <div class="wrap">
      <h2>Built for the problems distributors face every day</h2>
      <p class="sub">SADMS was built with a working wholesale distributor in Maharashtra and runs their business daily.</p>
      <div class="grid g2">
        <div class="card"><div class="pain">Orders on paper and WhatsApp</div><h3>Orders straight from the salesman's phone</h3><p>Search products in Marathi or English, see price, stock and bag size, and submit. No retyping in the office.</p></div>
        <div class="card"><div class="pain">"Maal nahi mila"</div><h3>Delivery proof with photo and signature</h3><p>Drivers record full or partial delivery item by item, with reasons for anything rejected.</p></div>
        <div class="card"><div class="pain">Who owes what?</div><h3>Payment status on every order</h3><p>Cash, UPI, cheque or bank transfer recorded against each order, with a collection summary by shop.</p></div>
        <div class="card"><div class="pain">Managing the field team</div><h3>Beats, attendance and approvals</h3><p>Weekly beats, punch-in with selfie and GPS, and office approval for any negotiated rate.</p></div>
      </div>
    </div>
  </section>

  <section id="how">
    <div class="wrap">
      <h2>How it works</h2>
      <p class="sub">The same six steps every day, with each one recorded once and visible to the right people.</p>
      <ol class="flow">
        <li><b>Take the order</b><span>Salesman orders for shops on today's beat; stock and credit limit are checked.</span></li>
        <li><b>Approve and pack</b><span>The office approves rates and orders, then marks them packed.</span></li>
        <li><b>Plan the trip</b><span>Group orders into a vehicle plan, check capacity, set the stop order.</span></li>
        <li><b>Dispatch and invoice</b><span>One click takes stock out and creates the GST tax invoices.</span></li>
        <li><b>Deliver with proof</b><span>The driver records delivery, photo, signature and payment at the door.</span></li>
        <li><b>Collect and report</b><span>See outstanding by shop, sales reports in Excel and a sales file for your CA.</span></li>
      </ol>
    </div>
  </section>

  <section class="soft" id="roles">
    <div class="wrap">
      <h2>One app, four roles</h2>
      <p class="sub">Each person sees only their own work, so the owner keeps control.</p>
      <div class="grid g4">
        <div class="card role"><h3>Owner</h3><ul><li>Dashboard of sales and trends</li><li>Unpaid amount for every shop</li><li>12 sales reports with Excel export</li><li>Incentive schemes for salesmen</li></ul></div>
        <div class="card role"><h3>Office</h3><ul><li>Approvals and rate requests</li><li>Vehicle plans and dispatch</li><li>GST invoices, challans, credit notes</li><li>21-column sales Excel for your CA</li></ul></div>
        <div class="card role"><h3>Salesman</h3><ul><li>Punch-in with selfie and GPS</li><li>Today's beat and shops</li><li>Orders with live stock</li><li>Own incentive on the dashboard</li></ul></div>
        <div class="card role"><h3>Driver</h3><ul><li>Assigned trips with map links</li><li>Full or partial delivery</li><li>Photo and signature proof</li><li>Cash, UPI QR or cheque at the door</li></ul></div>
      </div>
    </div>
  </section>

  <section id="pricing">
    <div class="wrap">
      <h2>Simple pricing by team size</h2>
      <p class="sub">Field users are salesmen and drivers who each have a login. Prices exclude <?= $e((string) $pricing->gstPercent()) ?>% GST.</p>
      <?php if ($offer !== null): ?>
      <div class="offer"><b><?= $e((string) ($offer['name'] ?? 'Launch offer')) ?>:</b><span><?= $e((string) ($offer['description'] ?? '')) ?></span><?php if ($offerEnd !== ''): ?><span>Valid until <?= $e($offerEnd) ?>.</span><?php endif; ?></div>
      <?php endif; ?>
      <div class="plans">
        <?php foreach ($pricing->plans() as $i => $plan): ?>
        <div class="plan<?= $i === 1 ? ' pick' : '' ?>">
          <h3><?= $e((string) $plan['name']) ?></h3>
          <div class="price"><?= $e($rs((int) $plan['monthly_price_annual_billing'])) ?> <small>a month, billed yearly</small></div>
          <div><?= $e($rs((int) $plan['monthly_price_monthly_billing'])) ?> a month on monthly billing</div>
          <ul>
            <li>Up to <?= (int) $plan['max_field_users'] ?> field users</li>
            <li><?= (int) $plan['office_logins'] ?> office logins</li>
            <li>Onboarding <?= $e($rs((int) $plan['onboarding_fee'])) ?>, one time</li>
          </ul>
        </div>
        <?php endforeach; ?>
      </div>
      <p class="note">Need a few more users? Add field users to any plan for <?= $e($rs($pricing->extraUserPrice('annual'))) ?> a month each on yearly billing. Every plan includes your own installation, hosting, daily backups, updates and support. Onboarding includes data import from Excel and training in Marathi, Hindi or English.</p>
      <div class="ctas"><button class="btn btn-primary" type="button" data-ask="What would SADMS cost for my team?">Get a price for my team</button></div>
    </div>
  </section>

  <section class="soft" id="faq">
    <div class="wrap">
      <h2>Questions distributors ask</h2>
      <details><summary>Is there a mobile app?</summary><p>SADMS opens in the phone's browser, so there is nothing to install or update. You can add it to the home screen so it opens like an app.</p></details>
      <details><summary>Does it work without internet?</summary><p>No, SADMS needs mobile data or Wi-Fi. In a weak-signal spot, the salesman enters the order when the signal returns.</p></details>
      <details><summary>Does it work with Tally?</summary><p>Keep Tally for accounts. SADMS gives your CA a 21-column sales Excel designed for Tally import; we are still completing test imports with CAs, so we confirm it for your setup.</p></details>
      <details><summary>Can it make e-invoices and e-way bills?</summary><p>Not today. SADMS makes GST tax invoice PDFs. If your business must issue e-invoices, talk to us about how it would fit.</p></details>
      <details><summary>Can product names be in Marathi or Hindi?</summary><p>Yes. Product and shop names can be in Marathi, Hindi or English, salesmen can search them, and invoices print them correctly. The app's menus are in English.</p></details>
      <details><summary>How long does it take to start?</summary><p>About a week: setup and data import, one office training, one field training, a short parallel run, then go-live.</p></details>
      <details><summary>Is my data safe?</summary><p>You get your own installation and database, each role sees only its own work, and there are daily backups with an encrypted off-site copy. We export your data to Excel whenever you ask.</p></details>
    </div>
  </section>

  <section class="final">
    <div class="wrap">
      <h2>See SADMS on your own phone</h2>
      <p class="sub" style="margin-left:auto;margin-right:auto">A free 20-minute demo, online or in person in Maharashtra. Ask the assistant to book one, or message us.</p>
      <div class="ctas">
        <button class="btn btn-primary" type="button" data-ask="I would like a free demo of SADMS.">Book a free demo</button>
        <?php if ($wa !== ''): ?><a class="btn btn-ghost" href="<?= $e($wa) ?>" target="_blank" rel="noopener">WhatsApp us</a><?php endif; ?>
        <?php if ($config->salesPhone !== ''): ?><a class="btn btn-ghost" href="tel:<?= $e(preg_replace('/[^\d+]/', '', $config->salesPhone) ?? '') ?>">Call <?= $e($config->salesPhone) ?></a><?php endif; ?>
      </div>
    </div>
  </section>
</main>

<footer>
  <div class="wrap">
    <div>© <?= date('Y') ?> <?= $e($config->companyName) ?>. SADMS: Sales &amp; Distribution Management System.</div>
    <div>
      <?php if ($config->salesEmail !== ''): ?><a href="mailto:<?= $e($config->salesEmail) ?>"><?= $e($config->salesEmail) ?></a> · <?php endif; ?>
      <a href="<?= $e($config->privacyUrl) ?>">Privacy</a>
    </div>
  </div>
</footer>

<script>
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-ask]');
  if (!b || !window.SADMSChat) return;
  var q = b.getAttribute('data-ask');
  if (q) { window.SADMSChat.ask(q); } else { window.SADMSChat.open(); }
});
</script>
<script src="widget.js" defer
  data-endpoint="chat.php"
  data-agent-name="<?= $e($config->agentName) ?>"
  data-whatsapp="<?= $e($config->salesWhatsapp) ?>"
  data-privacy-url="<?= $e($config->privacyUrl) ?>"
  data-max-chars="<?= (int) $config->maxMessageChars ?>"></script>
</body>
</html>
