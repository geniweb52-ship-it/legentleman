<?php
/**
 * Webhook 221 Pay (événement payment.succeeded).
 * À déclarer dans l'espace 221 Pay (Développeurs > Webhooks) avec l'adresse
 * https://votre-site/pay221-webhook.php, puis copier le secret (whsec_…) dans PAY221_WEBHOOK_SECRET.
 * Le corps ne contient que l'identifiant du paiement : on relit toujours le paiement auprès de 221 Pay.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/orders.php';

header('Content-Type: application/json');
$secret = payment_config('PAY221_WEBHOOK_SECRET');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $secret === '') { http_response_code(404); exit('{}'); }

// Signature : « v1= » + HMAC-SHA256(secret, "<X-221-Timestamp>.<corps brut>"), horodatage de moins de 5 minutes.
$body = (string) file_get_contents('php://input');
$timestamp = (string) ($_SERVER['HTTP_X_221_TIMESTAMP'] ?? '');
$signature = trim((string) ($_SERVER['HTTP_X_221_SIGNATURE'] ?? ''));
$valid = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300
    && hash_equals('v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature);
if (!$valid) { http_response_code(401); exit('{"error":"invalid signature"}'); }

$event = json_decode($body, true) ?: [];
if (($event['type'] ?? '') === 'payment.succeeded' && ($event['object_type'] ?? 'payment') === 'payment' && !empty($event['object_id'])) {
    [$code, $payment] = pay221_request('GET', '/v1/payments/' . rawurlencode((string) $event['object_id']));
    $linkId = $code === 200 ? pay221_payment_link_id($payment) : '';
    if ($linkId !== '') {
        orders_pay221_ensure($pdo);
        $stmt = $pdo->prepare('SELECT reference FROM orders WHERE pay221_link_id=? LIMIT 1');
        $stmt->execute([$linkId]);
        $order = ($ref = $stmt->fetchColumn()) ? find_order($pdo, (string) $ref) : null;
        if ($order && !order_is_paid($order) && pay221_payment_settles($payment, $order)) {
            pay221_mark_paid($pdo, $order, $payment);
        }
    }
}
echo '{"ok":true}';
