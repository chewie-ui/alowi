<?php
declare(strict_types=1);

/*
 * Webhook Stripe. À déclarer dans Stripe : Développeurs > Webhooks > Ajouter un endpoint
 *   URL : https://TON-DOMAINE/webhooks/stripe.php
 *   Événements : checkout.session.completed, checkout.session.async_payment_succeeded, customer.subscription.created,
 *                customer.subscription.updated, customer.subscription.deleted,
 *                invoice.payment_failed
 */

require __DIR__ . '/../lib/bootstrap.php';

$payload = (string) file_get_contents('php://input');
$sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

if (!stripe_verify_signature($payload, $sig, STRIPE_WEBHOOK_SECRET)) {
    http_response_code(400);
    exit('Signature invalide');
}

$event = json_decode($payload, true);
if (!is_array($event) || empty($event['id'])) {
    http_response_code(400);
    exit('Contenu invalide');
}

// Déjà traité ? (Stripe peut renvoyer le même événement plusieurs fois)
try {
    q('INSERT INTO stripe_events (id) VALUES (?)', [$event['id']]);
} catch (PDOException $e) {
    http_response_code(200);
    exit('Déjà traité');
}

try {
    $obj = $event['data']['object'] ?? [];
    switch ($event['type']) {
        case 'checkout.session.async_payment_succeeded':   // Bancontact & co : paiement confirmé plus tard
            topup_paid($obj);
            break;

        case 'checkout.session.completed':
            if (($obj['mode'] ?? '') === 'payment') {        // recharge de minutes
                topup_paid($obj);
                break;
            }
            if (!empty($obj['subscription'])) {
                sync_subscription(stripe('GET', 'subscriptions/' . $obj['subscription']));
                $row = q('SELECT user_id FROM subscriptions WHERE stripe_customer_id = ?', [$obj['customer']])->fetch();
                if ($row) {
                    $b = business_for((int) $row['user_id']);
                    wake_agents($b);       // assistants en pause : repartent ; les nouveaux passent « à activer » si leur fiche est prête
                    send_mail(CONTACT_EMAIL, 'Nouvel abonnement : ' . $b['company'],
                        "{$b['company']} vient de s'abonner. Numéro Twilio à préparer puis activation : " . url('admin/client.php?id=' . $b['id']));
                }
            }
            break;

        case 'customer.subscription.created':
        case 'customer.subscription.updated':
        case 'customer.subscription.deleted':
            sync_subscription($obj);
            break;

        case 'invoice.payment_failed':
            $row = q('SELECT u.email, u.name FROM subscriptions s JOIN users u ON u.id = s.user_id WHERE s.stripe_customer_id = ?', [$obj['customer'] ?? ''])->fetch();
            if ($row) {
                send_mail($row['email'], 'Votre paiement n\'est pas passé',
                    "Bonjour {$row['name']},\n\nLe paiement de votre abonnement " . BRAND . " n'a pas fonctionné.\n"
                    . "Mettez votre carte à jour pour que votre assistant continue de répondre : " . url('compte/abonnement.php') . "\n\n" . BRAND);
            }
            break;
    }
} catch (Throwable $e) {
    // On retire l'événement du journal pour que Stripe puisse le renvoyer plus tard
    q('DELETE FROM stripe_events WHERE id = ?', [$event['id']]);
    error_log('Webhook Stripe ' . $event['type'] . ' : ' . $e->getMessage());
    http_response_code(500);
    exit('Erreur');
}

http_response_code(200);
echo 'OK';
