<?php
// Copy this file to config.php and fill in your values. config.php is never committed.
return [
    // Database. On Hostinger: create a MySQL database in hPanel and enter its details here.
    'db' => [
        'driver' => 'mysql',            // 'mysql' for the live site, 'sqlite' for local testing
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'u000000000_parshwa',
        'user' => 'u000000000_parshwa',
        'pass' => 'CHANGE_ME',
        // 'path' => __DIR__ . '/data/parshwa.sqlite',   // only for driver 'sqlite'
    ],

    // A long random string. Generate one with:  php -r "echo bin2hex(random_bytes(32));"
    'secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',

    'timezone' => 'Asia/Kolkata',

    // Login codes (OTP).
    //   'dev' : the code is shown in the app. Testing only, never on the live site.
    //   'log' : the code is written to server/data/otp.log. For trying the live site before SMS is set up.
    //   'sms' : the code is sent by SMS through the URL below ({phone} and {code} are filled in).
    //           Works with SMS providers that accept a simple GET request, e.g. Fast2SMS or MSG91.
    'otp' => [
        'mode' => 'log',
        'sms_url' => '',  // e.g. 'https://www.fast2sms.com/dev/bulkV2?authorization=YOUR_KEY&route=otp&variables_values={code}&numbers={phone}'
    ],

    // Phone app notifications (Firebase). The JSON key file must sit OUTSIDE the website folder, chmod 600.
    // 'fcm' => ['service_account' => __DIR__ . '/firebase.json'],

    // The phone apps are allowed to call the API (capacitor://localhost, https://localhost) without anything here.
    // Add other websites only if they must call the API from a browser: 'cors_origins' => ['https://example.com'],

    // Optional: connect SADMS (read-only) for Admin > Settings > Re-sync from SADMS.
    // 'sadms' => ['env' => '/home/u000000000/domains/sadms.shop/.env', 'public' => '/home/u000000000/domains/sadms.shop/public_html'],

    // Product photos are saved in <website folder>/uploads/products automatically.
    // Only set these if you need a different place:
    // 'uploads_dir' => '/home/u000000000/domains/yourshop.com/public_html/uploads/products',
    // 'uploads_url' => '/uploads/products',
];
