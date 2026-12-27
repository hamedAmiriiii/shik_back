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
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'moadian' => [
        'production_url' => env('MOADIAN_PRODUCTION_URL', 'https://tp.tax.gov.ir/requestsmanager/api/v2'),
        'sandbox_url' => env('MOADIAN_SANDBOX_URL', 'https://sandboxrc.tax.gov.ir/requestsmanager/api/v2'),
        'timeout' => (int) env('MOADIAN_TIMEOUT', 30),
        'stuff_lookup_timeout' => (int) env('MOADIAN_STUFF_LOOKUP_TIMEOUT', 25),
        'batch_size' => (int) env('MOADIAN_BATCH_SIZE', 20),
        'log_retention_days' => (int) env('MOADIAN_LOG_RETENTION_DAYS', 90),
    ],

    'google_sheets' => [
        // مسیر فایل JSON کلید Service Account (نسبت به ریشه پروژه یا مسیر مطلق)
        'credentials_path' => env('GOOGLE_SHEETS_CREDENTIALS_PATH', 'storage/app/google/service-account.json'),
        // اگر سرور مستقیم به گوگل دسترسی ندارد، آدرس واسط (relay) را اینجا بگذارید
        'token_url' => env('GOOGLE_SHEETS_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'api_base' => env('GOOGLE_SHEETS_API_BASE', 'https://sheets.googleapis.com/v4'),
        'proxy' => env('GOOGLE_SHEETS_PROXY'),
        'timeout' => (int) env('GOOGLE_SHEETS_TIMEOUT', 60),
        // ورود با حساب گوگلِ هر فروشگاه (OAuth Client از نوع Web application)
        'oauth_client_id' => env('GOOGLE_SHEETS_OAUTH_CLIENT_ID'),
        'oauth_client_secret' => env('GOOGLE_SHEETS_OAUTH_CLIENT_SECRET'),
        // پیش‌فرض: {APP_URL}/api/google-sheet/oauth/callback — همین آدرس باید در Google Cloud ثبت شود
        'oauth_redirect_uri' => env('GOOGLE_SHEETS_OAUTH_REDIRECT_URI'),
        'oauth_auth_url' => env('GOOGLE_SHEETS_OAUTH_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
    ],

];
