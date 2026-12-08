# Alowi — réceptionniste IA (PHP + MySQL)

Site vitrine + espace client + paiement Stripe + agents vocaux ElevenLabs (Agents Platform).

```
index.php               page d'accueil (landing)
config.php              réglages : nom, formules, minutes, agent vocal
config.local.php        TES SECRETS (à créer depuis config.local.example.php, jamais sur GitHub)
schema.sql              tables de la base de données
compte/                 espace client : inscription, connexion, tableau de bord, appels,
                        fiche entreprise, renvoi d'appel, abonnement
admin/                  ta page admin : liste des clients, bouton « Activer l'agent »
webhooks/stripe.php     Stripe prévient le site (paiement, résiliation…)
webhooks/elevenlabs.php ElevenLabs prévient le site à la fin de chaque appel
lib/                    le moteur (base de données, Stripe, ElevenLabs, SMS, emails)
assets/app.css          design de l'espace client
```

## Comment ça marche

1. Le client choisit une formule sur la page d'accueil → crée son compte → paie sur Stripe (offre de bienvenue : -50 % sur le 1er mois si la formule est choisie dans les 48 h ; coupon Stripe « 50 %, une fois » à mettre dans STRIPE_WELCOME_COUPON).
2. Il remplit la fiche de son entreprise (services, zone, GSM pour les SMS).
3. Tu reçois un email. Tu achètes un numéro belge dans Twilio, tu le colles dans `/admin` → « Activer l'agent ».
   Le site crée l'agent chez ElevenLabs avec un prompt écrit à partir de sa fiche, et y importe le numéro Twilio.
4. Le client reçoit un email et tape le code de renvoi d'appel affiché dans son espace (`/compte/telephone.php`).
5. À chaque appel : l'appel s'affiche dans son espace, il reçoit un SMS + un email,
   et les minutes au-delà du forfait sont envoyées à Stripe, qui les facture sur la facture suivante.
6. S'il résilie ou ne paie plus : l'agent est mis en pause automatiquement.

## Mise en route (dans cet ordre)

### 1. Base de données (Infomaniak)
- Manager › Hébergement › Bases de données › Créer. Note l'hôte, le nom de la base, l'utilisateur, le mot de passe.
- Importer `schema.sql` (phpMyAdmin › Importer, ou `mysql -h HOTE -u USER -p BASE < schema.sql`).

### 2. Stripe (commence en mode Test)
1. **Produits** › Ajouter un produit « Alowi » avec 3 prix récurrents mensuels : 79 €, 149 €, 249 €.
   Copie les 3 identifiants `price_...` dans `STRIPE_PRICES`.
2. **Compteur (Meter)** : Facturation › Compteurs › Créer. Nom de l'événement : `minutes_supplementaires`,
   agrégation : Somme. (Même nom que `STRIPE_METER_EVENT`.)
3. **Prix « minutes en plus »** : sur le même produit, ajoute un prix récurrent **à l'usage**, lié à ce compteur,
   0,35 € par unité, mensuel. Copie son `price_...` dans `STRIPE_EXTRA_PRICE`.
4. **Portail client** : Paramètres › Facturation › Portail client › Activer. Autorise : mise à jour de la carte,
   factures, résiliation, et changement entre tes 3 prix.
5. **Webhook** : Développeurs › Webhooks › Ajouter un endpoint : `https://TON-DOMAINE/webhooks/stripe.php`
   avec les événements `checkout.session.completed`, `customer.subscription.created`,
   `customer.subscription.updated`, `customer.subscription.deleted`, `invoice.payment_failed`.
   Copie le « Signing secret » `whsec_...` dans `STRIPE_WEBHOOK_SECRET`.
6. Clé secrète (`sk_test_...`) dans `STRIPE_SECRET_KEY`.
7. Pour Bancontact : Paramètres › Moyens de paiement › activer Bancontact.

Carte de test Stripe : `4242 4242 4242 4242`, n'importe quelle date future, n'importe quel CVC.

### 3. ElevenLabs (agents vocaux)
- **Clé API** : elevenlabs.io › Developers › API Keys › créer une clé avec l'accès « ElevenAgents » en écriture → `EL_API_KEY`.
- **Voix** : Voices › choisis une voix française (Voice Library, filtre French) › « Add to my voices » › ⋯ › Copy voice ID → `EL_VOICE_ID`.
- **Webhook de fin d'appel** : Agents › Settings › Post-call webhook › Create webhook :
  URL `https://alowi.be/webhooks/elevenlabs.php`, authentification HMAC. Copie le **secret** → `EL_WEBHOOK_SECRET`
  (et l'ID du webhook → `EL_WEBHOOK_ID`, facultatif : le site le règle alors sur chaque agent).
- Le modèle (`EL_LLM`), la voix de synthèse (`EL_TTS_MODEL`) et la durée max d'un appel se règlent dans `config.php`.
- Anciens assistants Vapi : dans `/admin`, bouton « Renvoyer à ElevenLabs » sur chaque assistant → il est recréé chez ElevenLabs et son numéro Twilio est rebranché.

### 4. Twilio
- `TWILIO_ACCOUNT_SID` et `TWILIO_AUTH_TOKEN` (Console › Account Info).
- Numéros belges : Phone Numbers › Regulatory Compliance › créer le dossier (justificatif d'adresse). Compte quelques jours.
- `TWILIO_SMS_FROM` : un numéro Twilio ou un nom court (ex. `Decroche`). Sans Twilio, les résumés partent par email seulement.

### 5. Mise en ligne
1. Copie `config.local.example.php` en `config.local.php` et remplis-le.
2. Envoie tout le dossier à la racine du domaine (avec les fichiers cachés `.htaccess`).
3. Crée ton compte sur le site avec l'adresse `ADMIN_EMAIL` : tu as accès à `/admin`.
4. Fais un parcours complet en mode test : inscription → paiement → fiche → activation → appel test.

## Passer en réel
Remplace les clés `sk_test`/`price_` de test par celles du mode réel (et recrée le webhook en mode réel).

## Sécurité
- `.htaccess` bloque l'accès web à `lib/`, `config*.php`, `schema.sql`, `.git`.
- `config.local.php` est dans `.gitignore` : ne le mets jamais sur GitHub.
- Mots de passe hachés, protection CSRF sur tous les formulaires, webhooks signés.
