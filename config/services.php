<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Agrégateur SMS MTarget (SMS_DRIVER=mtarget). Identifiants à renseigner dans .env, jamais journalisés.
    */
    'mtarget' => [
        'url' => env('MTARGET_URL'),
        'username' => env('MTARGET_USERNAME'),
        'password' => env('MTARGET_PASSWORD'),
        'sender' => env('MTARGET_SENDER', 'ACCESTRANS'),
        'timeout' => (int) env('MTARGET_TIMEOUT', 30),
        'verify_ssl' => (bool) env('MTARGET_VERIFY_SSL', true),
    ],

    /*
    | Agrégateur de paiement FineoPay (PAYMENT_DRIVER=fineopay) : lien de paiement hébergé, puis callback sur
    | /api/v1/payments/webhook/fineopay protégé par FINEOPAY_CALLBACK_TOKEN. Identifiants dans .env, jamais journalisés.
    */
    'fineopay' => [
        'base_url' => env('FINEOPAY_BASE_URL', 'https://api.fineopay.com/api/v1/business/dev'),
        'checkout_path' => env('FINEOPAY_CHECKOUT_PATH', '/checkout-link'),
        'business_code' => env('FINEOPAY_BUSINESS_CODE'),
        'api_key' => env('FINEOPAY_API_KEY'),
        'callback_token' => env('FINEOPAY_CALLBACK_TOKEN'),
        'timeout' => (int) env('FINEOPAY_TIMEOUT', 15),
    ],

    /*
    | Apple Wallet : pass .pkpass signé avec le certificat « Pass Type ID » (chemins relatifs à la racine du projet ;
    | en Docker, déposer les fichiers dans le volume storage/app). Les fichiers ne sont jamais versionnés.
    */
    'apple_wallet' => [
        'pass_type_identifier' => env('APPLE_PASS_TYPE_IDENTIFIER'),
        'team_identifier' => env('APPLE_TEAM_IDENTIFIER'),
        'organization_name' => env('APPLE_WALLET_ORGANIZATION_NAME', env('APP_NAME')),
        'description' => env('APPLE_WALLET_DESCRIPTION', 'Pass transport ACCES TRANS'),
        'logo_text' => env('APPLE_WALLET_LOGO_TEXT', env('APP_NAME')),
        'foreground_color' => env('APPLE_WALLET_FOREGROUND_COLOR', 'rgb(255, 255, 255)'),
        'background_color' => env('APPLE_WALLET_BACKGROUND_COLOR', 'rgb(201, 162, 39)'),
        'label_color' => env('APPLE_WALLET_LABEL_COLOR', 'rgb(255, 255, 255)'),
        'certificate_path' => env('APPLE_PASS_CERT_PATH'),
        'key_path' => env('APPLE_PASS_KEY_PATH'),
        'key_password' => env('APPLE_PASS_KEY_PASSWORD'),
        'wwdr_path' => env('APPLE_WWDR_CERT_PATH'),
        'asset_path' => env('APPLE_PASS_ASSET_PATH', 'resources/wallet/apple'),
    ],

    /*
    | Google Wallet : lien « Enregistrer dans Google Wallet » (JWT signé par le compte de service).
    */
    /*
     * Notifications push (PUSH_DRIVER=fcm) : compte de service du projet Firebase des applications, au format JSON
     * (Console Firebase › Paramètres du projet › Comptes de service › Générer une nouvelle clé privée).
     */
    'firebase' => [
        'service_account_path' => env('FIREBASE_SERVICE_ACCOUNT_PATH'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
    ],

    'google_wallet' => [
        'issuer_id' => env('GOOGLE_WALLET_ISSUER_ID'),
        'class_id' => env('GOOGLE_WALLET_CLASS_ID'),
        'service_account_path' => env('GOOGLE_WALLET_SERVICE_ACCOUNT_PATH'),
        'background_color' => env('GOOGLE_WALLET_BACKGROUND_COLOR', '#C9A227'),
        'logo_url' => env('GOOGLE_WALLET_LOGO_URL'),
        'watermark_url' => env('GOOGLE_WALLET_WATERMARK_URL'),
    ],

    /*
    | Recherche de lieux (carte des points d'embarquement) : OpenStreetMap Nominatim, appelé par le serveur.
    */
    'geocoding' => [
        'url' => env('GEOCODING_URL', 'https://nominatim.openstreetmap.org/search'),
    ],

];
