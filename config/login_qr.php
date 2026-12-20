<?php

/*
 * Logging a device into a branch by scanning a QR code.
 *
 * The QR holds the `login-qr` URL. Browsers opening it get a page that says to use the app;
 * the app logs in by sending a POST to the same URL.
 */
return [

    // Minutes a QR code can be used after it was created
    'ttl_minutes' => (int) env('LOGIN_QR_TTL_MINUTES', 15),

    // App versions before the POST login send a GET. Set to false once they are all updated:
    // then a GET can never log anyone in.
    'allow_get_login' => (bool) env('LOGIN_QR_ALLOW_GET', true),

    // Buttons on the page shown in browsers; hidden when empty
    'ios_store_url' => env('LOGIN_QR_IOS_STORE_URL'),
    'android_store_url' => env('LOGIN_QR_ANDROID_STORE_URL'),

    // iOS universal links: "TEAMID.bundle.id", comma separated
    'ios_app_ids' => array_values(array_filter(array_map('trim',
        explode(',', (string) env('LOGIN_QR_IOS_APP_IDS', ''))))),

    // Android app links: "package.name=SHA256 fingerprint", comma separated.
    // Repeat a package to give it more than one fingerprint.
    'android_apps' => array_values(array_filter(array_map('trim',
        explode(',', (string) env('LOGIN_QR_ANDROID_APPS', ''))))),
];
