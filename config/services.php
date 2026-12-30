<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'razorpay' => [
        'key' => env('RAZORPAY_KEY'),
        'secret' => env('RAZORPAY_SECRET'),
        // Set in Razorpay Dashboard → Webhooks; signs the subscription events we receive.
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

    // Read these with config(), never env(): env() is empty outside config files once
    // "php artisan config:cache" has run, and then nobody can log in.
    'passport' => [
        'password_client_id' => env('PASSWORD_CLIENT_ID'),
        'password_client_secret' => env('PASSWORD_CLIENT_SECRET'),
    ],

    'agora' => [
        'app_id' => env('AGORA_APP_ID'),
        'app_certificate' => env('AGORA_APP_CERTIFICATE'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'test_secret' => env('STRIPE__test_SECRET'),
    ],

];
