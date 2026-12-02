<?php

return [

    /*
    | Double authentification obligatoire pour les espaces web (NF-03).
    */
    'two_factor' => [
        'enforced' => (bool) env('TWO_FACTOR_ENFORCED', true),
    ],

    /*
    | Le super administrateur se connecte uniquement par cette adresse, distincte de /login
    | (réservée aux autres comptes). Choisir un chemin difficile à deviner en production.
    */
    'super_admin' => [
        'login_path' => trim((string) env('SUPER_ADMIN_LOGIN_PATH', 'console-sa/connexion'), '/'),
    ],

    /*
    | Codes OTP (spectateurs, convoyeurs, techniciens).
    */
    'otp' => [
        'length' => 6,
        'ttl_minutes' => 5,
        'max_attempts' => 5,
        'resend_cooldown_seconds' => 60,
        // Code passe-partout pour des numéros de test (comptes de démonstration, revue App Store / Google Play) :
        // valable seulement pour les numéros listés, jamais pour les autres. Vide : désactivé. Chaque usage est tracé.
        'master_code' => env('OTP_MASTER_CODE'),
        'master_phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('OTP_MASTER_PHONES', ''))))),
    ],

    /*
    | Indicatif par défaut pour les numéros saisis sans indicatif (Côte d'Ivoire).
    */
    'default_country_code' => '225',

    /*
    | Pilotes des services externes (fake / log tant que les fournisseurs ne sont pas choisis).
    */
    'drivers' => [
        'sms' => env('SMS_DRIVER', 'log'),
        'payment' => env('PAYMENT_DRIVER', 'fake'),
        'whatsapp' => env('WHATSAPP_DRIVER', 'log'),
        'push' => env('PUSH_DRIVER', 'log'),
    ],

    'sms' => [
        'sender_name' => env('SMS_SENDER_NAME', 'ACCESTRANS'),
        // Secret partagé avec la passerelle pour les SMS entrants (alerte panne en mode dégradé, CV-19).
        'inbound_secret' => env('SMS_INBOUND_SECRET'),
    ],

    /*
    | Événements : zones tarifaires (RG-06), grille par défaut (exemple du CDC, AD-03), horaires.
    */
    'events' => [
        // Bornes supérieures en km (zone 3 = au-delà de 25 km).
        'zones' => [1 => 15, 2 => 25, 3 => null],
        'default_fee_rate' => 2,
        // Délai entre la convocation du spectateur et le départ du bus (minutes).
        'boarding_lead_minutes' => 15,
        // Vitesse moyenne utilisée pour estimer la durée de trajet tant que l'itinéraire n'est pas calculé.
        'estimated_speed_kmh' => 30,
        'default_price_grid' => [
            'aller_retour' => [
                1 => ['standard' => 3000, 'premium' => 5000, 'gold' => 10000],
                2 => ['standard' => 3500, 'premium' => 5500, 'gold' => 10000],
                3 => ['standard' => 4000, 'premium' => 6000, 'gold' => 10000],
            ],
            'aller_simple' => [1 => ['standard' => 2000]],
            'retour_simple' => [1 => ['standard' => 2000]],
        ],
    ],

    /*
    | Communes desservies : code à 3 lettres (utilisé dans le code du Pass, RG-02) => nom.
    */
    'communes' => [
        'ABO' => 'Abobo',
        'ADJ' => 'Adjamé',
        'ANY' => 'Anyama',
        'ATT' => 'Attécoubé',
        'BIN' => 'Bingerville',
        'COC' => 'Cocody',
        'KOU' => 'Koumassi',
        'MAR' => 'Marcory',
        'PLA' => 'Plateau',
        'PBT' => 'Port-Bouët',
        'SON' => 'Songon',
        'TRE' => 'Treichville',
        'YOP' => 'Yopougon',
    ],

    /*
    | Vente des Pass.
    */
    'sales' => [
        // Places bloquées pendant le paiement (§ 11 CDC, statut « en attente de paiement »).
        'hold_minutes' => 15,
        // Limite de Pass par commande (SP-06, décision du 13/11).
        'max_passes_per_order' => 10,
    ],

    /*
    | Qualité de service (§ 8.2 CDC) et messages du promoteur (PR-04).
    */
    'quality' => [
        // Un départ est « à l'heure » s'il part au plus 10 min après l'heure prévue (QU-01).
        'on_time_tolerance_minutes' => 10,
        // Au-delà, une réclamation collective est ouverte pour les passagers du bus.
        'collective_delay_minutes' => 20,
    ],

    'promoter_messages' => [
        // Plafond de messages par événement (protection des spectateurs et du budget SMS).
        'max_per_event' => 10,
        'max_length' => 320,
    ],

    /*
    | Reversements à la compagnie (RG-14, PA-05) : J + 5 jours ouvrés après l'événement.
    | Jours fériés ivoiriens (AAAA-MM-JJ) : les fêtes mobiles (Pâques, Ascension, Pentecôte, fêtes musulmanes)
    | sont à compléter chaque année par ACCES EVENT.
    */
    'payouts' => [
        'delay_business_days' => 5,
        'holidays' => [
            '2026-01-01', '2026-03-20', '2026-04-06', '2026-05-01', '2026-05-14', '2026-05-25', '2026-05-27',
            '2026-08-07', '2026-08-15', '2026-08-25', '2026-11-01', '2026-11-15', '2026-12-25',
            '2027-01-01', '2027-05-01', '2027-08-07', '2027-08-15', '2027-11-01', '2027-11-15', '2027-12-25',
        ],
    ],

    /*
    | Sécurité (NF-03) et données personnelles (NF-12, loi ivoirienne n° 2013-450).
    */
    'security' => [
        // Politique de sécurité du contenu : active en production (désactivée en local pour le serveur Vite).
        'csp' => env('SECURITY_CSP', env('APP_ENV') === 'production'),
    ],

    /*
    | Exploitation (NF-08) : destinataires des alertes de supervision.
    */
    'ops' => [
        'alert_email' => env('OPS_ALERT_EMAIL'),
        'slack_webhook' => env('OPS_SLACK_WEBHOOK'),
        // Au-delà, la file est signalée en retard par /api/v1/health.
        'max_queue_backlog' => 1000,
    ],

    // Documentation de l'API (/docs/api, /docs/swagger) ouverte sans compte hors local : recette, pour l'équipe mobile.
    'api_docs_public' => (bool) env('API_DOCS_PUBLIC', false),

    'legal' => [
        // Version des CGV et de la politique de confidentialité, enregistrée sur chaque commande (NF-14).
        'terms_version' => '2026-11',
        // Adresse affichée dans la politique de confidentialité et la page de suppression de compte.
        'contact_email' => env('LEGAL_CONTACT_EMAIL', 'contact@accestrans.com'),
    ],

    'privacy' => [
        // Durées de conservation, purgées chaque nuit (model:prune).
        'positions_retention_days' => 90,
        'otp_retention_days' => 30,
        'sms_retention_days' => 180,
    ],

    /*
    | Paiement. Le pilote « fake » simule l'agrégateur (attente, confirmation, webhook signé).
    */
    'payment' => [
        'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),
        // Délai après lequel un paiement en attente est vérifié auprès de l'agrégateur (PA-03).
        'reconcile_after_minutes' => 2,
    ],

    /*
    | Signature des QR des Pass (NF-01). Sans clé configurée, une paire Ed25519 est dérivée de APP_KEY.
    */
    'pass_signing' => [
        'secret_key' => env('PASS_SIGNING_SECRET_KEY'),
    ],

    /*
     * Tenue de charge (NF-05) : durée du cache des lectures publiques du catalogue (0 : désactivé).
     */
    'performance' => [
        'catalog_cache_seconds' => (int) env('CATALOG_CACHE_SECONDS', 10),
        // Appels sans connexion par minute et par adresse IP.
        'public_rate_per_ip' => (int) env('API_PUBLIC_RATE_PER_IP', 3000),
    ],

    /*
     * QR tournant (NF-02) : code TOTP (RFC 6238, HMAC-SHA1) ajouté au jeton signé, renouvelé toutes les `period`
     * secondes ; un code est accepté une période avant ou après l'heure du scan. `rotation_required` : refuser un
     * QR fixe (capture d'écran), sauf celui d'Apple Wallet, accepté en orange (« vérifier la pièce »).
     */
    'qr' => [
        'period' => 30,
        'digits' => 8,
        'tolerance_periods' => 1,
        'rotation_required' => (bool) env('QR_ROTATION_REQUIRED', true),
    ],

    /*
    | Version web de l'app convoyeur (/pro) : PWA qui passe par l'API pro, utilisable sans réseau.
    | breakdown_sms_number : numéro de la passerelle SMS « PANNE <bus> <TYPE> » proposé sans data (facultatif).
    */
    'pro_web' => [
        'version' => '1.0.0',
        'breakdown_sms_number' => env('BREAKDOWN_SMS_NUMBER'),
    ],

];
