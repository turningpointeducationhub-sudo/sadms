<?php

declare(strict_types=1);

/*
 * Plain-language privacy notice for the website chat and WhatsApp assistant.
 * A starting point only: have it reviewed for the Digital Personal Data Protection Act, 2023 before launch.
 */

use SalesAgent\Config;
use SalesAgent\Env;

$appRoot = getenv('SALES_AGENT_ROOT') ?: ($_SERVER['SALES_AGENT_ROOT'] ?? dirname(__DIR__));
require $appRoot . '/vendor/autoload.php';
Env::load($appRoot . '/.env');
$config = Config::fromEnvironment($appRoot);
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$contact = $config->salesEmail !== '' ? $config->salesEmail : ($config->salesPhone !== '' ? $config->salesPhone : 'the contact details on our website');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Privacy · SADMS</title>
<style>
:root{--bg:#fff;--ink:#122019;--muted:#4f5d57;--brand:#0b6e4f}
@media (prefers-color-scheme: dark){:root:not([data-theme="light"]){--bg:#0e1613;--ink:#e6efeb;--muted:#a3b3ac;--brand:#2fae84}}
:root[data-theme="dark"]{--bg:#0e1613;--ink:#e6efeb;--muted:#a3b3ac;--brand:#2fae84}
body{margin:0;background:var(--bg);color:var(--ink);font:17px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif}
main{max-width:760px;margin:0 auto;padding:32px 16px 64px}
h1{font-size:32px;margin:0 0 8px}h2{font-size:21px;margin:28px 0 6px}
p,li{color:var(--muted)}a{color:var(--brand)}
</style>
</head>
<body>
<main>
  <p><a href="./">← Back to SADMS</a></p>
  <h1>Privacy notice</h1>
  <p>This notice explains how <?= $e($config->companyName) ?> ("we") handles information you share with the SADMS assistant on our website and on WhatsApp.</p>

  <h2>What we collect</h2>
  <ul>
    <li>What you type in the chat, and the details you choose to share: your name, mobile number, e-mail, business name, city and information about your business.</li>
    <li>On WhatsApp, your WhatsApp number, because that is how the conversation reaches us.</li>
    <li>Basic technical data used to stop abuse, such as your IP address and the page you chatted from.</li>
  </ul>

  <h2>Why we use it</h2>
  <ul>
    <li>To answer your questions about SADMS.</li>
    <li>To contact you about a demo or a quotation, only if you agree to be contacted.</li>
    <li>To protect the service from misuse.</li>
  </ul>

  <h2>The AI assistant</h2>
  <p>The assistant is an AI. Your messages are sent to Anthropic, our AI provider, to generate replies. The assistant can make mistakes; our team confirms prices, features and demo times. Please do not share passwords, OTPs, bank or card details, Aadhaar or PAN numbers in the chat.</p>

  <h2>How long we keep it</h2>
  <p>Chat transcripts are deleted after about 180 days. Contact details you give us are kept while we are in touch about SADMS, and deleted when you ask.</p>

  <h2>Your choices</h2>
  <p>You can ask us to show, correct or delete the information we hold about you, or to stop contacting you, by writing to <?= $e($contact) ?>.</p>

  <h2>Contact</h2>
  <p><?= $e($config->companyName) ?> · <?= $e($contact) ?></p>
</main>
</body>
</html>
