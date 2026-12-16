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

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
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
    | 1.7 — Taux de change officiels de la Banque Centrale du Congo, lus chaque
    | jour sur sa page « Cours de change » (pas d'API publique).
    */
    'bcc' => [
        'rates_url' => env('BCC_RATES_URL', 'https://www.bcc.cd/operations-et-marches/domaine-operationnel/operations-de-change/cours-de-change'),
        'currencies' => env('BCC_CURRENCIES', 'USD,EUR'),
        'timeout' => (int) env('BCC_TIMEOUT', 20),
    ],

];
