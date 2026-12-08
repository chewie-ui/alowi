<?php

// true = test en local sans Stripe / ElevenLabs / Twilio (paiements, agents et appels simulés)
const DEMO_MODE = false;
/*
 * SECRETS — copier ce fichier en config.local.php et le remplir.
 * Ne JAMAIS envoyer config.local.php sur GitHub (il est dans .gitignore).
 */

// Adresse du site, sans slash final (sert pour les liens dans les emails et les webhooks)
const APP_URL = 'https://alowi.be';

// Email de l'admin : le compte créé avec cette adresse a accès à /admin
const ADMIN_EMAIL = 'contact@alowi.be';

// Expéditeur des emails : une adresse de TON domaine (sinon les emails finissent en spam)
const MAIL_FROM = 'contact@alowi.be';

// Base de données MySQL (Manager Infomaniak > Bases de données)
const DB_DSN  = 'mysql:host=XXXX.myd.infomaniak.com;dbname=XXXX_decroche;charset=utf8mb4';
const DB_USER = 'XXXX_decroche';
const DB_PASS = '';

// Stripe (Dashboard > Développeurs > Clés API). En test : sk_test_...
const STRIPE_SECRET_KEY     = 'sk_test_...';
const STRIPE_WEBHOOK_SECRET = 'whsec_...';          // Dashboard > Webhooks > ton endpoint > Signing secret
const STRIPE_PRICES = [                             // Dashboard > Catalogue de produits > chaque prix
    'essentiel' => 'price_...',
    'pro'       => 'price_...',
    'premium'   => 'price_...',
];
const STRIPE_EXTRA_PRICE = 'price_...';             // le prix « minutes en plus » (à l'usage, lié au compteur)
const STRIPE_METER_EVENT = 'minutes_supplementaires'; // le « nom de l'événement » du compteur Stripe
const STRIPE_WELCOME_COUPON = '';                   // ID du coupon Stripe « 50 % de réduction, une fois » (offre de bienvenue 48 h)

// ElevenLabs Agents (elevenlabs.io > Developers > API Keys)
const EL_API_KEY        = '';                       // clé API (droits : ElevenAgents en écriture)
const EL_VOICE_ID       = '';                       // ID de la voix française choisie (Voices > ⋯ > Copy voice ID)
const EL_WEBHOOK_SECRET = '';                       // secret HMAC du webhook « post-call » (Agents > Settings > Webhooks)
const EL_WEBHOOK_ID     = '';                       // facultatif : ID du webhook, pour le régler sur chaque agent
// Voix proposées au client (facultatif). Vide = les voix ajoutées à ton compte ElevenLabs (« My voices »).
// Pour choisir toi-même : const EL_VOICES = ['ID_voix_1' => 'Camille', 'ID_voix_2' => 'Thomas'];

// Twilio (optionnel au début : sans Twilio, le résumé part par email seulement)
const TWILIO_ACCOUNT_SID = '';
const TWILIO_AUTH_TOKEN  = '';
const TWILIO_SMS_FROM    = '';                      // facultatif : chaque assistant envoie ses SMS depuis SON numéro. Ceci ne sert que de secours.

// Numéros achetés automatiquement : dès qu'un client a payé et rempli sa fiche, son assistant reçoit un numéro et se met en service tout seul.
const NUMBER_AUTO        = false;                   // true pour activer
const NUMBER_COUNTRY     = 'BE';                    // 'BE' en réel, 'US' pour tester
const NUMBER_KIND        = 'Mobile';                // 'Mobile' en Belgique, 'Local' aux États-Unis
const TWILIO_BUNDLE_SID  = '';                      // Belgique : ID du dossier réglementaire approuvé (BU...)
const TWILIO_ADDRESS_SID = '';                      // Belgique : ID de l'adresse liée au dossier (AD...)


// « Continuer avec Google » (facultatif : sans ces 2 lignes, le bouton n'apparaît pas)
// Google Cloud Console > API et services > Identifiants > ID client OAuth (application Web).
// URI de redirection autorisé : APP_URL + compte/google.php
const GOOGLE_CLIENT_ID     = '';
const GOOGLE_CLIENT_SECRET = '';
