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

    // Folder hasil export perangkat face recognition, untuk foto otomatis tombol "Kirim ke Server".
    // Isi wajib: userpic/*.jpg dan personNew/personData_1.csv (atau person/personData_1.csv).
    // Jeda (detik) antar perintah VaultSite saat "Kirim ke Server": setelah hapus data lama,
    // dan setelah AddCard sebelum download wajah ke perangkat FR.
    'vaultsite' => [
        'resync_delay' => env('VAULTSITE_RESYNC_DELAY', 3),
    ],

    'import_foto' => [
        'path' => env('IMPORT_FOTO_PATH'),
    ],

];
