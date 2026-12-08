<?php
declare(strict_types=1);

/*
 * Abonnements et minutes (Stripe).
 *
 * Chaque abonnement Stripe contient 2 lignes :
 *   1. le forfait (79 / 149 / 249 € par mois)
 *   2. les « minutes en plus », facturées à l'usage via un compteur (Meter) Stripe
 * On ne déclare à Stripe QUE les minutes qui dépassent le forfait.
 */

function plan_minutes(?string $plan): int
{
    return PLANS[$plan]['minutes'] ?? 0;
}

function plan_from_price(string $priceId): ?string
{
    $key = array_search($priceId, STRIPE_PRICES, true);
    return $key === false ? null : (string) $key;
}

/** Minutes consommées sur la période en cours de l'abonnement. */
function period_usage(int $businessId, ?array $sub): int
{
    $start = $sub['period_start'] ?? null;
    if (!$start) {
        $start = date('Y-m-01 00:00:00');
    }
    return (int) q(
        'SELECT COALESCE(SUM(billed_minutes),0) FROM calls WHERE business_id = ? AND started_at >= ?',
        [$businessId, $start]
    )->fetchColumn();
}

/* ---------- Minutes offertes par l'admin ----------
 * businesses.bonus_minutes s'ajoutent au forfait de la période en cours (celle où elles ont été offertes).
 * Sans abonnement, elles servent d'essai gratuit : l'assistant répond jusqu'à ce qu'elles soient utilisées.
 */
function bonus_active(array $b, ?array $sub): bool
{
    if ((int) ($b['bonus_minutes'] ?? 0) <= 0) {
        return false;
    }
    if (!subscription_is_live($sub) || !$sub['period_start'] || !$b['bonus_since']) {
        return true;
    }
    return strtotime($sub['period_start']) <= strtotime($b['bonus_since']);   // offertes pendant cette période
}

/** Début de la période de comptage : celle de l'abonnement, sinon le moment où les minutes ont été offertes. */
function usage_start(array $b, ?array $sub): string
{
    if (subscription_is_live($sub) && $sub['period_start']) {
        return $sub['period_start'];
    }
    if (bonus_active($b, $sub) && $b['bonus_since']) {
        return $b['bonus_since'];
    }
    return $sub['period_start'] ?? date('Y-m-01 00:00:00');
}

function minutes_included(array $b, ?array $sub): int
{
    $plan = subscription_is_live($sub) ? plan_minutes($sub['plan'] ?? null) : 0;
    return $plan + (bonus_active($b, $sub) ? (int) $b['bonus_minutes'] : 0);
}

function usage_for(array $b, ?array $sub): int
{
    return (int) q('SELECT COALESCE(SUM(billed_minutes),0) FROM calls WHERE business_id = ? AND started_at >= ?',
        [$b['id'], usage_start($b, $sub)])->fetchColumn();
}

/** Le client a-t-il droit au service ? Abonnement en cours, ou minutes offertes pas encore utilisées. */
function has_service(array $b, ?array $sub): bool
{
    if (subscription_is_live($sub)) {
        return true;
    }
    return bonus_active($b, $sub) && usage_for($b, $sub) < (int) $b['bonus_minutes'];
}

/** Crée (une fois) le client Stripe de l'utilisateur et renvoie son ID. */
function ensure_stripe_customer(array $user): string
{
    $sub = subscription_for((int) $user['id']);
    if ($sub) {
        return $sub['stripe_customer_id'];
    }
    $customer = stripe('POST', 'customers', [
        'email' => $user['email'],
        'name'  => $user['name'],
        'metadata' => ['user_id' => $user['id']],
    ], 'customer-user-' . $user['id']);
    q('INSERT INTO subscriptions (user_id, stripe_customer_id) VALUES (?, ?)', [$user['id'], $customer['id']]);
    return $customer['id'];
}

/** Renvoie l'adresse de la page de paiement Stripe pour la formule choisie. */
function start_checkout(array $user, string $plan): string
{
    if (!isset(PLANS[$plan])) {
        throw new ServiceError('Formule inconnue.');
    }
    // Mode démo, ou Stripe pas encore branché : l'abonnement démarre sans paiement
    if (DEMO_MODE || STRIPE_SECRET_KEY === '') {
        return demo_checkout($user, $plan);
    }
    if (!isset(STRIPE_PRICES[$plan])) {
        throw new ServiceError('Prix Stripe manquant pour la formule ' . $plan . '.');
    }
    $customerId = ensure_stripe_customer($user);
    $params = [
        'mode'     => 'subscription',
        'customer' => $customerId,
        'client_reference_id' => (string) $user['id'],
        'line_items' => [
            ['price' => STRIPE_PRICES[$plan], 'quantity' => 1],
            ['price' => STRIPE_EXTRA_PRICE],                 // à l'usage : pas de quantité
        ],
        'subscription_data' => ['metadata' => ['user_id' => (string) $user['id'], 'plan' => $plan]],
        'customer_update'   => ['address' => 'auto', 'name' => 'auto'],
        'billing_address_collection' => 'required',
        'tax_id_collection' => ['enabled' => 'true'],
        'allow_promotion_codes' => 'true',
        'locale'      => 'fr',
        'success_url' => url('compte/?paiement=ok'),
        'cancel_url'  => url('compte/abonnement.php?paiement=annule'),
    ];
    // Offre de bienvenue : coupon Stripe « -50 %, une fois », si le client est encore dans les 48 h
    $coupon = defined('STRIPE_WELCOME_COUPON') ? STRIPE_WELCOME_COUPON : '';
    if (welcome_deadline($user) && $coupon !== '') {
        $params['discounts'] = [['coupon' => $coupon]];
        unset($params['allow_promotion_codes']);           // Stripe refuse les deux à la fois
    }
    $session = stripe('POST', 'checkout/sessions', $params);
    return $session['url'];
}

/**
 * Offre de bienvenue : renvoie l'heure de fin (timestamp) si le client y a encore droit, sinon null.
 * Une seule fois par compte (had_trial passe à 1 dès le premier abonnement) et uniquement
 * pendant WELCOME_HOURS heures après la création du compte. Le délai est réel : il ne se relance jamais.
 */
function welcome_deadline(array $user): ?int
{
    if (!empty($user['had_trial']) || WELCOME_DISCOUNT <= 0) {
        return null;
    }
    $end = strtotime((string) $user['created_at']) + WELCOME_HOURS * 3600;
    return $end > time() ? $end : null;
}

/** Prix du 1er mois avec l'offre de bienvenue, au format belge (39,50). */
function welcome_price(int $price): string
{
    return number_format($price * (100 - WELCOME_DISCOUNT) / 100, 2, ',', ' ');
}

/** Page Stripe où le client gère sa carte, ses factures, change de formule ou résilie. */
function open_portal(array $user): string
{
    $sub = subscription_for((int) $user['id']);
    if (!$sub) {
        throw new ServiceError('Aucun abonnement.');
    }
    $session = stripe('POST', 'billing_portal/sessions', [
        'customer'   => $sub['stripe_customer_id'],
        'return_url' => url('compte/'),
        'locale'     => 'fr',
    ]);
    return $session['url'];
}

/** Met la base à jour à partir d'un objet « subscription » Stripe. */
function sync_subscription(array $s): void
{
    $customerId = is_array($s['customer']) ? $s['customer']['id'] : (string) $s['customer'];
    $row = q('SELECT * FROM subscriptions WHERE stripe_customer_id = ?', [$customerId])->fetch();
    if (!$row) {
        $uid = (int) ($s['metadata']['user_id'] ?? 0);
        if (!$uid) {
            error_log("Abonnement Stripe {$s['id']} sans utilisateur connu.");
            return;
        }
        q('INSERT INTO subscriptions (user_id, stripe_customer_id) VALUES (?, ?)', [$uid, $customerId]);
        $row = q('SELECT * FROM subscriptions WHERE stripe_customer_id = ?', [$customerId])->fetch();
    }

    // Formule = la ligne dont le prix correspond à un de nos forfaits
    $plan = null;
    $periodStart = $s['current_period_start'] ?? null;   // anciennes versions de l'API
    $periodEnd   = $s['current_period_end'] ?? null;
    foreach ($s['items']['data'] ?? [] as $item) {
        $p = plan_from_price((string) ($item['price']['id'] ?? ''));
        if ($p) {
            $plan = $p;
            $periodStart = $item['current_period_start'] ?? $periodStart;  // nouvelles versions
            $periodEnd   = $item['current_period_end'] ?? $periodEnd;
        }
    }

    q('UPDATE subscriptions SET stripe_subscription_id = ?, plan = ?, status = ?, period_start = ?, period_end = ?, cancel_at_period_end = ? WHERE id = ?', [
        $s['id'],
        $plan ?? $row['plan'],
        $s['status'],
        $periodStart ? date('Y-m-d H:i:s', (int) $periodStart) : null,
        $periodEnd ? date('Y-m-d H:i:s', (int) $periodEnd) : null,
        !empty($s['cancel_at_period_end']) ? 1 : 0,
        $row['id'],
    ]);

    $userId = (int) $row['user_id'];
    // Premier abonnement : l'offre de bienvenue est consommée
    if (in_array($s['status'], ['trialing', 'active', 'past_due'], true)) {
        q('UPDATE users SET had_trial = 1 WHERE id = ?', [$userId]);
    }

    // L'abonnement conditionne les assistants : résilié ou impayé → ils sont mis en pause
    $business = business_for($userId);
    $live = in_array($s['status'], ['trialing', 'active', 'past_due'], true);
    if (!$live) {
        if (($n = pause_all_agents($business)) > 0) {
            send_mail(CONTACT_EMAIL, 'Assistants mis en pause : ' . $business['company'], "Abonnement {$s['status']} pour {$business['company']}. $n assistant(s) mis en pause.");
        }
    } else {
        lift_limit($business);                   // nouvelle période ou formule supérieure : le forfait repart
        refresh_all_agents($business);
    }
}

/**
 * Enregistre la consommation d'un appel et déclare à Stripe les minutes hors forfait.
 * Renvoie le nombre de minutes facturées en plus pour cet appel.
 */
function bill_call(array $business, ?array $sub, string $callId, int $minutes): int
{
    if ($minutes <= 0) {
        return 0;
    }
    // Essai offert sans abonnement : une fois les minutes utilisées, les assistants s'arrêtent
    if (!subscription_is_live($sub)) {
        $bonus = (int) $business['bonus_minutes'];
        if ($bonus > 0 && usage_for($business, $sub) >= $bonus) {
            if (pause_all_agents($business) > 0) {
                $user = q('SELECT * FROM users WHERE id = ?', [$business['user_id']])->fetch();
                send_mail($business['owner_email'] ?: $user['email'], 'Vos minutes offertes sont utilisées',
                    "Bonjour,\n\nVous avez utilisé les {$bonus} minutes offertes : votre assistant est en pause.\n"
                    . 'Choisissez une formule pour qu\'il continue de répondre : ' . url('compte/abonnement.php') . "\n\n" . BRAND);
                send_mail(CONTACT_EMAIL, 'Essai terminé : ' . $business['company'], "{$business['company']} a utilisé ses {$bonus} minutes offertes. Assistants mis en pause.");
            }
        }
        return 0;
    }
    if (!$sub['plan']) {
        return 0;
    }
    $included = minutes_included($business, $sub);
    $usedAfter = usage_for($business, $sub);                  // l'appel est déjà enregistré
    $usedBefore = $usedAfter - $minutes;
    $extra = max(0, $usedAfter - max($included, $usedBefore));
    $overage = !empty($business['allow_overage']);

    // Pas de dépassement facturé : au-delà du forfait, on puise dans les minutes rechargées,
    // et quand il n'en reste plus, les assistants s'arrêtent (le dépassement de ce dernier appel est offert)
    if (!$overage) {
        if ($extra > 0) {
            q('UPDATE businesses SET topup_minutes = GREATEST(CAST(topup_minutes AS SIGNED) - ?, 0) WHERE id = ?', [$extra, $business['id']]);
        }
        $credit = topup_left((int) $business['id']);
        notify_usage($business, $sub, $usedAfter, $included);
        if ($included > 0 && $usedAfter >= $included && $credit <= 0) {
            hit_limit($business, $included);
        } elseif ($extra > 0 && $credit > 0 && $credit <= 15) {
            notify_low_credit($business, $credit);
        }
        return 0;
    }

    // Dépassement accepté : facturé (sauf pendant l'essai gratuit et en mode démo)
    if ($extra > 0 && $sub['status'] !== 'trialing' && !DEMO_MODE && STRIPE_SECRET_KEY !== '') {
        try {
            stripe('POST', 'billing/meter_events', [
                'event_name' => STRIPE_METER_EVENT,
                'identifier' => 'call-' . $callId,              // Stripe ignore un doublon
                'payload'    => ['stripe_customer_id' => $sub['stripe_customer_id'], 'value' => (string) $extra],
            ]);
        } catch (Throwable $e) {
            error_log("Minutes en plus non déclarées ($callId, $extra min) : " . $e->getMessage());
            send_mail(CONTACT_EMAIL, 'À vérifier : minutes non facturées', "Appel $callId : $extra minutes en plus n'ont pas pu être déclarées à Stripe.\n" . $e->getMessage());
        }
    }
    notify_usage($business, $sub, $usedAfter, $included);
    return $extra;
}

/** Prévient le client à 80 % puis à 100 % de son forfait (une fois par période). */
function notify_usage(array $business, ?array $sub, int $used, int $included): void
{
    if ($included <= 0) {
        return;
    }
    $user = q('SELECT * FROM users WHERE id = ?', [$business['user_id']])->fetch();
    $to = $business['owner_email'] ?: $user['email'];
    $period = usage_start($business, $sub);

    $overage = !empty($business['allow_overage']);
    $credit = topup_left((int) $business['id']);
    if ($used >= $included && $business['alert100_period'] !== $period) {
        q('UPDATE businesses SET alert100_period = ?, alert80_period = ? WHERE id = ?', [$period, $period, $business['id']]);
        if (!$overage && $credit > 0) {          // le forfait est épuisé, les minutes rechargées prennent le relais
            send_mail($to, 'Forfait du mois épuisé : vos minutes rechargées prennent le relais',
                "Bonjour,\n\nVous avez utilisé les {$included} minutes de votre forfait. Votre assistant continue de répondre grâce à vos minutes rechargées : il vous en reste {$credit}.\n\n"
                . "Recharger ou changer de formule : " . url('compte/abonnement.php') . "\n\n" . BRAND);
        } elseif ($overage) {                    // sans dépassement ni recharge, c'est hit_limit() qui prévient
            send_mail($to, 'Votre forfait de minutes est atteint',
                "Bonjour,\n\nVous avez utilisé vos {$included} minutes du mois. Comme vous l'avez choisi, votre assistant continue de répondre.\n"
                . "Les minutes en plus sont facturées " . EXTRA_MINUTE_PRICE . " € chacune sur votre prochaine facture.\n\n"
                . "Si ça arrive souvent, une formule supérieure vous reviendra moins cher : " . url('compte/abonnement.php') . "\n\n" . BRAND);
        }
    } elseif ($used >= $included * ALERT_THRESHOLD && $business['alert80_period'] !== $period) {
        q('UPDATE businesses SET alert80_period = ? WHERE id = ?', [$period, $business['id']]);
        send_mail($to, 'Vous avez utilisé 80 % de vos minutes',
            "Bonjour,\n\nVous avez utilisé {$used} minutes sur les {$included} de votre forfait ce mois-ci.\n"
            . ($overage
                ? "Au-delà, votre assistant continue de répondre et chaque minute en plus est facturée " . EXTRA_MINUTE_PRICE . " €.\n\n"
                : ($credit > 0
                    ? "Ensuite, vos {$credit} minutes rechargées prendront le relais.\n\n"
                    : "À 100 %, votre assistant se mettra en pause. Pour éviter ça, rechargez des minutes ou passez à une formule supérieure : " . url('compte/abonnement.php') . "\n\n"))
            . "Suivre votre consommation : " . url('compte/') . "\n\n" . BRAND);
    }
}

/* ---------- Limite de minutes ---------- */

/** Forfait épuisé (et dépassement non accepté) : tous les assistants en pause, le client est prévenu. */
function hit_limit(array $business, int $included): void
{
    $already = !empty($business['limit_hit']);
    q('UPDATE businesses SET limit_hit = 1 WHERE id = ?', [$business['id']]);
    $n = pause_all_agents($business);           // (re)met en pause, même si quelqu'un les a relancés entre-temps
    if ($already) {
        return;                                 // le client a déjà été prévenu
    }
    $user = q('SELECT * FROM users WHERE id = ?', [$business['user_id']])->fetch();
    send_mail($business['owner_email'] ?: $user['email'], 'Forfait atteint : votre assistant est en pause',
        "Bonjour,\n\nVous avez utilisé les {$included} minutes de votre forfait : votre assistant ne prend plus les appels.\n\n"
        . "Pour qu'il reparte tout de suite, au choix :\n"
        . "- recharger des minutes (paiement unique, elles n'expirent pas) ;\n"
        . "- passer à une formule avec plus de minutes chaque mois.\n\n"
        . "C'est ici : " . url('compte/abonnement.php') . "\n\nSinon, il reprendra automatiquement au début de votre prochaine période.\n\n" . BRAND);
    if (!empty($business['sms_addon'])) send_sms($business['owner_mobile'], BRAND . ' : minutes épuisées, votre assistant est en pause. Rechargez ici : ' . url('compte/abonnement.php'),
        q('SELECT ai_number FROM agents WHERE business_id = ? AND ai_number IS NOT NULL LIMIT 1', [$business['id']])->fetchColumn() ?: null);
    send_mail(CONTACT_EMAIL, 'Forfait atteint : ' . $business['company'], "{$business['company']} a utilisé ses {$included} minutes. $n assistant(s) en pause.");
}

/** Le blocage n'a plus lieu d'être (dépassement accepté, formule supérieure, minutes offertes, nouvelle période) : on relance. */
function lift_limit(array $business): bool
{
    $business = q('SELECT * FROM businesses WHERE id = ?', [$business['id']])->fetch();
    if (!$business || empty($business['limit_hit'])) {
        return false;
    }
    $sub = subscription_for((int) $business['user_id']);
    $user = q('SELECT disabled FROM users WHERE id = ?', [$business['user_id']])->fetch();
    if (!subscription_is_live($sub) || !empty($user['disabled'])) {
        return false;
    }
    if (empty($business['allow_overage']) && (int) $business['topup_minutes'] <= 0
        && usage_for($business, $sub) >= minutes_included($business, $sub)) {
        return false;                           // toujours au-dessus du forfait, sans minutes rechargées
    }
    q('UPDATE businesses SET limit_hit = 0 WHERE id = ?', [$business['id']]);
    wake_agents($business);
    return true;
}

/** Mode démo : l'abonnement est créé directement, sans passer par Stripe. */
function demo_checkout(array $user, string $plan): string
{
    $uid = (int) $user['id'];
    $start = date('Y-m-d 00:00:00');
    $end = date('Y-m-d 00:00:00', strtotime('+1 month'));
    if (!subscription_for($uid)) {
        q('INSERT INTO subscriptions (user_id, stripe_customer_id) VALUES (?, ?)', [$uid, 'demo_cus_' . $uid]);
    }
    q('UPDATE subscriptions SET stripe_subscription_id = ?, plan = ?, status = ?, period_start = ?, period_end = ?, cancel_at_period_end = 0 WHERE user_id = ?',
        ['demo_sub_' . $uid, $plan, 'active', $start, $end, $uid]);
    q('UPDATE users SET had_trial = 1 WHERE id = ?', [$uid]);
    q('UPDATE businesses SET limit_hit = 0 WHERE user_id = ?', [$uid]);   // nouvelle période : le forfait repart
    wake_agents(business_for($uid));
    return url('compte/?paiement=ok');
}

/* ---------- Recharges de minutes ----------
 * Achat unique (Stripe Checkout en mode « payment »). Les minutes rechargées servent quand le forfait du mois
 * est épuisé et n'expirent pas. Solde : businesses.topup_minutes. Journal : table topups.
 */

function topup_left(int $businessId): int
{
    return (int) q('SELECT topup_minutes FROM businesses WHERE id = ?', [$businessId])->fetchColumn();
}

/**
 * Ajoute des minutes au solde (une seule fois par référence : session Stripe, etc.) et relance les assistants.
 * Renvoie false si cette recharge a déjà été enregistrée.
 */
function add_topup(array $business, int $minutes, string $source, ?string $ref = null, int $amountCents = 0, bool $notify = true): bool
{
    if ($minutes <= 0) {
        return false;
    }
    try {
        q('INSERT INTO topups (business_id, minutes, amount_cents, source, ref) VALUES (?, ?, ?, ?, ?)',
            [$business['id'], $minutes, $amountCents, $source, $ref]);
    } catch (PDOException $e) {
        return false;                            // déjà enregistrée (même référence)
    }
    q('UPDATE businesses SET topup_minutes = topup_minutes + ? WHERE id = ?', [$minutes, $business['id']]);
    $relaunched = lift_limit($business);
    if ($notify) {
        $user = q('SELECT * FROM users WHERE id = ?', [$business['user_id']])->fetch();
        $left = topup_left((int) $business['id']);
        send_mail($business['owner_email'] ?: $user['email'], $minutes . ' minutes ajoutées à votre compte',
            "Bonjour,\n\n{$minutes} minutes ont été ajoutées à votre compte. Solde de minutes rechargées : {$left}.\n"
            . "Elles servent quand le forfait du mois est épuisé et n'expirent pas.\n"
            . ($relaunched ? "Vos assistants répondent de nouveau.\n" : '')
            . "\nVotre espace : " . url('compte/') . "\n\n" . BRAND);
    }
    send_mail(CONTACT_EMAIL, 'Recharge de minutes : ' . $business['company'],
        "{$business['company']} : +{$minutes} min ({$source}" . ($amountCents ? ', ' . number_format($amountCents / 100, 2, ',', ' ') . ' €' : '') . ').');
    return true;
}

/** Bientôt plus de minutes rechargées : un seul rappel tant que le solde reste bas. */
function notify_low_credit(array $business, int $credit): void
{
    $period = 'low-' . (int) q('SELECT COUNT(*) FROM topups WHERE business_id = ?', [$business['id']])->fetchColumn();
    if (($business['alert80_period'] ?? '') === $period) {
        return;
    }
    q('UPDATE businesses SET alert80_period = ? WHERE id = ?', [$period, $business['id']]);
    $user = q('SELECT * FROM users WHERE id = ?', [$business['user_id']])->fetch();
    send_mail($business['owner_email'] ?: $user['email'], 'Plus que ' . $credit . ' minutes',
        "Bonjour,\n\nVotre forfait du mois est épuisé et il ne vous reste que {$credit} minutes rechargées.\n"
        . "Quand elles seront utilisées, votre assistant se mettra en pause jusqu'au prochain mois.\n\n"
        . "Recharger : " . url('compte/abonnement.php#recharger') . "\n\n" . BRAND);
}

/** Démarre l'achat d'une recharge. Renvoie l'adresse où envoyer le client. */
function start_topup_checkout(array $user, array $business, string $pack): string
{
    $p = MINUTE_PACKS[$pack] ?? null;
    if (!$p) {
        throw new ServiceError('Recharge inconnue.');
    }
    if (DEMO_MODE) {                             // test en local : la recharge est ajoutée directement
        add_topup($business, $p['minutes'], 'demo', 'demo-' . bin2hex(random_bytes(6)), $p['price'] * 100);
        return url('compte/abonnement.php?recharge=ok');
    }
    $session = stripe('POST', 'checkout/sessions', [
        'mode'        => 'payment',
        'customer'    => ensure_stripe_customer($user),
        'locale'      => 'fr',
        'line_items'  => [[
            'quantity'   => 1,
            'price_data' => [
                'currency'     => 'eur',
                'unit_amount'  => $p['price'] * 100,
                'product_data' => ['name' => $p['minutes'] . ' minutes ' . BRAND, 'description' => 'Recharge de minutes, sans date d\'expiration'],
            ],
        ]],
        'metadata'    => ['user_id' => $user['id'], 'business_id' => $business['id'], 'topup_minutes' => $p['minutes']],
        'success_url' => url('compte/abonnement.php?recharge=ok'),
        'cancel_url'  => url('compte/abonnement.php?recharge=annule'),
    ]);
    return $session['url'];
}

/** Paiement Stripe d'une recharge confirmé (webhook) : on crédite les minutes. */
function topup_paid(array $session): void
{
    $minutes = (int) ($session['metadata']['topup_minutes'] ?? 0);
    $bid = (int) ($session['metadata']['business_id'] ?? 0);
    if ($minutes <= 0 || !$bid || ($session['payment_status'] ?? '') !== 'paid') {
        return;
    }
    $business = q('SELECT * FROM businesses WHERE id = ?', [$bid])->fetch();
    if ($business) {
        add_topup($business, $minutes, 'stripe', (string) $session['id'], (int) ($session['amount_total'] ?? 0));
    }
}
