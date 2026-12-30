<?php

return [
    'name' => env('APP_NAME', 'Lynomia Business Hub'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    'timezone' => env('APP_TIMEZONE', 'Asia/Kuwait'),
    'locale' => env('APP_LOCALE', 'ar'),
    'fallback_locale' => 'en',
    'faker_locale' => 'ar_SA',
    'cipher' => 'AES-256-CBC',
    'key' => env('APP_KEY'),
    // ما عُمّي بمفتاحٍ سابقٍ يُقرأ ما دام مذكوراً هنا (بفواصل)، حتى يعيد `hub:rekey` تعميتَه بالقائم
    'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_PREVIOUS_KEYS', ''))))),
    'maintenance' => ['driver' => 'file'],
];
