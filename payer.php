<?php
/** Envoie le client sur la page de paiement en ligne (221 Pay : Wave ou Orange Money) de sa commande. */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/orders.php';

$ref = strtoupper(trim((string) ($_GET['ref'] ?? '')));
$order = $ref !== '' ? find_order($pdo, $ref) : null;
if (!$order || !order_token_valid($ref, (string) ($_GET['t'] ?? '')) || $order['payment_method'] !== ONLINE_PAYMENT_METHOD || $order['status'] === 'annulee') {
    redirect(url('suivi.php'));
}
$order = pay221_sync_order($pdo, $order);
if (order_is_paid($order)) redirect(order_page_url($ref));
$checkoutUrl = pay221_checkout_url($pdo, $order);
redirect($checkoutUrl ?? order_page_url($ref, ['p221' => 'indisponible']));
