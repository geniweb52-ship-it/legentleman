<?php
/**
 * Commandes : facture, message WhatsApp complet et paiement Wave.
 */
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

/** Adresse absolue d'une image ou d'une page du site (les adresses externes sont gardées telles quelles). */
function absolute_url(string $url): string
{
    $url = image_normalize($url);
    if ($url === '' || preg_match('~^https?://~i', $url)) return $url;
    $base = rtrim(BASE_URL, '/');
    return site_url(ltrim($base !== '' && str_starts_with($url, $base) ? substr($url, strlen($base)) : $url, '/'));
}

/** Adresse absolue du site (ex. https://legentleman.sn/gentleman/facture.php). */
function site_url(string $path = ''): string
{
    if (SITE_URL !== '') return rtrim(SITE_URL, '/') . '/' . ltrim(url($path), '/');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    // Derrière un tunnel / proxy (devtunnels, ngrok…), l'hôte public arrive dans X-Forwarded-Host.
    $host = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'] ?? '')[0]) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https://' : 'http://') . $host . url($path);
}

/** Jeton infalsifiable donnant accès à la facture d'une commande. */
function order_token(string $reference): string
{
    return substr(hash_hmac('sha256', $reference, APP_SECRET), 0, 20);
}

function order_token_valid(string $reference, string $token): bool
{
    return $token !== '' && hash_equals(order_token($reference), $token);
}

function invoice_url(string $reference, bool $absolute = true): string
{
    $path = 'facture.php?ref=' . rawurlencode($reference) . '&t=' . order_token($reference);
    return $absolute ? site_url($path) : url($path);
}

function order_page_url(string $reference, array $extra = []): string
{
    return site_url('merci.php?' . http_build_query(['ref' => $reference, 't' => order_token($reference)] + $extra));
}

function find_order(PDO $pdo, string $reference): ?array
{
    $stmt = $pdo->prepare('SELECT o.*, dz.name zone_name FROM orders o LEFT JOIN delivery_zones dz ON dz.id=o.delivery_zone_id WHERE o.reference=?');
    $stmt->execute([$reference]);
    return $stmt->fetch() ?: null;
}

function order_items(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id=? ORDER BY id');
    $stmt->execute([$orderId]);
    $items = $stmt->fetchAll();
    if (!$items) return [];
    $componentStmt = $pdo->prepare(
        'SELECT oic.* FROM order_item_components oic
         JOIN order_items oi ON oi.id=oic.order_item_id
         WHERE oi.order_id=? ORDER BY oic.id'
    );
    $componentStmt->execute([$orderId]);
    $components = [];
    foreach ($componentStmt->fetchAll() as $component) {
        $components[(int) $component['order_item_id']][] = $component;
    }
    foreach ($items as &$item) $item['components'] = $components[(int) $item['id']] ?? [];
    unset($item);
    return $items;
}

/** Date à laquelle toute la commande sera prête (articles sur commande), ou null si tout est disponible. */
function order_ready_date(array $items): ?string
{
    $dates = array_filter(array_map(fn($item) => (string) ($item['ready_date'] ?? ''), $items));
    return $dates ? max($dates) : null;
}

/** Mention « Sur commande · prêt le … » d'une ligne de commande (vide si l'article était disponible). */
function order_item_ready_text(array $item): string
{
    return !empty($item['ready_date']) ? 'Sur commande · prêt le ' . date_fr((string) $item['ready_date']) : '';
}

/** Ajoute la colonne « channel » (site / WhatsApp) aux bases installées avant cette fonctionnalité. */
function orders_channel_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'channel'")->fetch()) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN channel ENUM('site','whatsapp') NOT NULL DEFAULT 'site' AFTER payment_method");
    }
}

/* ------------------------------------------------- Livraison / retrait */

/** La commande est à retirer en boutique (et non à livrer). */
function order_is_pickup(array $order): bool
{
    return ($order['fulfillment'] ?? 'livraison') === 'retrait';
}

/** Ajoute la colonne « fulfillment » (livraison / retrait en boutique) aux bases existantes. */
function orders_fulfillment_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'fulfillment'")->fetch()) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN fulfillment ENUM('livraison','retrait') NOT NULL DEFAULT 'livraison' AFTER delivery_zone_id");
    }
}

/** Libellé d'un statut, adapté au retrait en boutique (« Prête à retirer », « Retirée »). */
function order_status_label(string $status, bool $pickup = false, string $default = ''): string
{
    if ($pickup && $status === 'expediee') return 'Prête à retirer';
    if ($pickup && $status === 'livree') return 'Retirée';
    return $default !== '' ? $default : $status;
}

/** Petit badge « Retrait boutique ». */
function order_pickup_badge(array $order): string
{
    if (!order_is_pickup($order)) return '';
    return '<span class="inline-flex items-center gap-1 rounded-full bg-amber-50 text-amber-800 px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap">' . icon('map-pin', 'w-3 h-3') . ' Retrait boutique</span>';
}

/** Petit badge « WhatsApp » pour les commandes passées via le bouton WhatsApp. */
function order_channel_badge(array $order): string
{
    if (($order['channel'] ?? 'site') !== 'whatsapp') return '';
    return '<span class="inline-flex items-center gap-1 rounded-full bg-[#25D366]/10 text-[#1DA851] px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap">' . icon('whatsapp', 'w-3 h-3') . ' WhatsApp</span>';
}

function payment_label(string $method): string
{
    return [
        'wave' => 'Wave',
        'orange' => 'Orange Money',
        'pay221' => 'Paiement en ligne (Wave / Orange Money)',
        'geniuspay' => 'Paiement en ligne (GeniusPay)', // anciennes commandes
        'delivery' => 'Espèces à la livraison',
        'credit' => 'À crédit',
    ][$method] ?? $method;
}

/** Ajoute des valeurs à la liste des modes de paiement (ENUM) sans retirer celles qui existent. */
function orders_payment_methods_ensure(PDO $pdo, string ...$methods): void
{
    $column = $pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_method'")->fetch();
    if (!$column) return;
    preg_match_all("/'([^']*)'/", (string) $column['Type'], $m);
    $values = $m[1];
    $missing = array_diff($methods, $values);
    if (!$missing) return;
    $list = implode(',', array_map(fn($v) => $pdo->quote($v), array_merge($values, $missing)));
    $pdo->exec("ALTER TABLE orders MODIFY payment_method ENUM($list) NOT NULL");
}

/* -------------------------------------------------------------- Crédit */
/*
 * Commande « à crédit » (saisie dans l'admin) : le client paie plus tard, en un ou plusieurs versements.
 * Les versements sont dans order_payments ; la commande passe « payée » quand ils couvrent le total.
 */

/** Ajoute le mode « credit » et la table des versements aux bases existantes. */
function orders_credit_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    orders_payment_methods_ensure($pdo, 'credit');
    $pdo->exec('CREATE TABLE IF NOT EXISTS order_payments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id INT UNSIGNED NOT NULL,
        amount INT UNSIGNED NOT NULL,
        note VARCHAR(160) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_order_payments_order (order_id),
        FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
}

function order_is_credit(array $order): bool
{
    return ($order['payment_method'] ?? '') === 'credit';
}

/** Versements enregistrés pour une commande (du plus ancien au plus récent). */
function order_payments(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare('SELECT * FROM order_payments WHERE order_id=? ORDER BY created_at, id');
    $stmt->execute([$orderId]);
    return $stmt->fetchAll();
}

/** Total déjà versé sur une commande à crédit. */
function order_credit_paid(PDO $pdo, int $orderId): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM order_payments WHERE order_id=?');
    $stmt->execute([$orderId]);
    return (int) $stmt->fetchColumn();
}

/** Enregistre un versement ; la commande devient payée si le total est atteint. Renvoie le reste à payer. */
function order_add_credit_payment(PDO $pdo, array $order, int $amount, string $note = ''): int
{
    $pdo->prepare('INSERT INTO order_payments (order_id, amount, note) VALUES (?,?,?)')
        ->execute([(int) $order['id'], $amount, $note !== '' ? mb_substr($note, 0, 160) : null]);
    $remaining = max(0, (int) $order['total'] - order_credit_paid($pdo, (int) $order['id']));
    if ($remaining === 0) mark_order_paid($pdo, (int) $order['id']);
    return $remaining;
}

/**
 * Répartition du chiffre d'affaires des commandes non annulées créées dans [since, until[ :
 * total = encaissé (payées + versements des crédits) + crédit restant dû + autres paiements en attente.
 */
function orders_revenue_split(PDO $pdo, string $since, ?string $until = null): array
{
    orders_credit_ensure($pdo);
    $paid = 'CAST(COALESCE(op.paid,0) AS SIGNED)';
    $sql = "SELECT COALESCE(SUM(o.total),0) total,
        COALESCE(SUM(CASE WHEN o.paid_at IS NOT NULL THEN o.total WHEN o.payment_method='credit' THEN LEAST(o.total, $paid) ELSE 0 END),0) cashed,
        COALESCE(SUM(CASE WHEN o.paid_at IS NULL AND o.payment_method='credit' THEN GREATEST(CAST(o.total AS SIGNED) - $paid, 0) ELSE 0 END),0) credit_due,
        COALESCE(SUM(o.payment_method='credit'),0) credit_n,
        COALESCE(SUM(o.paid_at IS NULL AND o.payment_method='credit'),0) credit_open,
        COALESCE(SUM(CASE WHEN o.paid_at IS NULL AND o.payment_method<>'credit' THEN o.total ELSE 0 END),0) pending
        FROM orders o LEFT JOIN (SELECT order_id, SUM(amount) paid FROM order_payments GROUP BY order_id) op ON op.order_id=o.id
        WHERE o.status<>'annulee' AND o.created_at>=?" . ($until !== null ? ' AND o.created_at<?' : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute($until !== null ? [$since, $until] : [$since]);
    return array_map('intval', $stmt->fetch());
}

/** Libellé du paiement d'une commande (« delivery » = à la réception : au livreur ou en boutique). */
function order_payment_label(array $order): string
{
    if (($order['payment_method'] ?? '') === 'delivery' && order_is_pickup($order)) return 'Paiement en boutique au retrait';
    return payment_label((string) ($order['payment_method'] ?? ''));
}

/**
 * Modes de paiement proposés au client : [valeur, libellé, précision, couleur].
 * Paiement en ligne actif : « Payer en ligne » ou « Payer à la livraison / en boutique ». Sinon : Wave, Orange Money (via WhatsApp) ou à la réception.
 * La valeur « delivery » signifie « paiement à la réception » : au livreur, ou en boutique pour un retrait.
 */
function checkout_payment_options(bool $pickup = false): array
{
    $delivery = $pickup
        ? ['delivery', 'Payer en boutique', 'Au moment du retrait', '#2E4A36']
        : ['delivery', 'Payer à la livraison', 'Espèces à la réception', '#2E4A36'];
    if (online_payment_enabled()) {
        return [[ONLINE_PAYMENT_METHOD, 'Payer en ligne', 'Wave ou Orange Money, paiement sécurisé', '#C8A15A'], $delivery];
    }
    return [
        ['wave', 'Wave', 'Lien envoyé sur WhatsApp après envoi de la commande', '#1DC3F2'],
        ['orange', 'Orange Money', 'Instructions envoyées sur WhatsApp après envoi', '#FF7900'],
        $delivery,
    ];
}

/** Valeur enregistrée pour une commande payée en ligne (prestataire actuel : 221 Pay). */
const ONLINE_PAYMENT_METHOD = 'pay221';

/** Lien (à partager) qui envoie le client sur la page de paiement en ligne de sa commande. */
function online_pay_link(string $reference): string
{
    return site_url('payer.php?ref=' . rawurlencode($reference) . '&t=' . order_token($reference));
}

/** Revérifie le paiement auprès du prestataire (Wave ou 221 Pay) et renvoie la commande à jour. */
function order_sync_payment(PDO $pdo, array $order): array
{
    return match ($order['payment_method']) {
        'wave' => wave_sync_order($pdo, $order),
        'pay221' => pay221_sync_order($pdo, $order),
        default => $order,
    };
}

function order_is_paid(array $order): bool
{
    return !empty($order['paid_at']);
}

/** Message WhatsApp prérempli avec toutes les informations de la commande. */
function order_whatsapp_message(array $order, array $items): string
{
    $lines = ['Bonjour ' . SHOP_NAME . ', voici ma commande :', '', '🧾 Référence : ' . $order['reference'], ''];
    $lines[] = '👤 Prénom : ' . ($order['first_name'] ?: $order['customer_name']);
    if (!empty($order['last_name'])) $lines[] = '👤 Nom : ' . $order['last_name'];
    $lines[] = '📞 Téléphone : ' . $order['phone'];
    $lines[] = order_is_pickup($order)
        ? '🏬 Retrait en boutique : ' . pickup_place_text()
        : '📍 Livraison : ' . trim(($order['zone_name'] ?? '') . ' — ' . $order['address'], ' —');
    if (!empty($order['note'])) $lines[] = '📝 Instructions : ' . $order['note'];
    $lines[] = '';
    $lines[] = '🛍️ Articles :';
    foreach ($items as $it) {
        $line = '• ' . $it['product_name'];
        if (!empty($it['components'])) {
            $line .= ' : ' . implode(', ', array_map(
                function ($component) {
                    $options = array_filter([
                        !empty($component['size']) ? 'taille ' . $component['size'] : '',
                        !empty($component['color']) ? 'couleur ' . $component['color'] : '',
                    ]);
                    return $component['product_name'] . ($options ? ' (' . implode(', ', $options) . ')' : '') . ' × ' . (int) $component['quantity_per_bundle'];
                },
                $it['components']
            ));
        } else {
            $line .= ' (taille ' . $it['size'] . ', ' . $it['color'] . ')';
        }
        $lines[] = $line . ' × ' . (int) $it['quantity'] . ' = ' . money((int) $it['price'] * (int) $it['quantity'])
            . (!empty($it['ready_date']) ? ' — sur commande, prêt le ' . date_fr((string) $it['ready_date']) : '');
    }
    if ($readyDate = order_ready_date($items)) {
        $lines[] = '';
        $lines[] = '🗓️ Commande prête le ' . date_fr($readyDate, true) . ' (articles sur commande).';
    }
    $lines[] = '';
    $lines[] = 'Sous-total : ' . money((int) $order['subtotal']);
    $lines[] = order_is_pickup($order) ? 'Livraison : aucune (retrait en boutique)' : 'Livraison : ' . ((int) $order['delivery_fee'] ? money((int) $order['delivery_fee']) : 'offerte');
    $lines[] = '💰 Total : ' . money((int) $order['total']);
    $paymentMethod = (string) $order['payment_method'];
    $lines[] = '💳 Paiement : ' . order_payment_label($order) . (order_is_paid($order) ? ' — PAYÉ ✅' . ($order['wave_transaction_id'] ? ' (transaction ' . $order['wave_transaction_id'] . ')' : '') : ' — en attente');
    if (!order_is_paid($order)) {
        if ($paymentMethod === ONLINE_PAYMENT_METHOD) $lines[] = 'Je règle en ligne (Wave ou Orange Money) : ' . online_pay_link((string) $order['reference']);
        elseif ($paymentMethod === 'wave') $lines[] = 'Merci de m’envoyer le lien de paiement Wave. Après le règlement, je vous transmettrai une capture du reçu.';
        elseif ($paymentMethod === 'orange') $lines[] = 'Merci de m’envoyer les instructions de paiement Orange Money. Après le règlement, je vous transmettrai une capture du reçu.';
        elseif ($paymentMethod === 'credit') $lines[] = 'Paiement à crédit, selon l’accord convenu.';
        else $lines[] = order_is_pickup($order) ? 'Je réglerai le montant en boutique au moment du retrait.' : 'Je réglerai le montant au livreur à la réception.';
    }
    $lines[] = '';
    $lines[] = '📄 Ma facture : ' . invoice_url((string) $order['reference']);
    return implode("\n", $lines);
}

/** Marque une commande comme payée (une seule fois). */
function mark_order_paid(PDO $pdo, int $orderId, ?string $transactionId = null): void
{
    $pdo->prepare("UPDATE orders SET paid_at=COALESCE(paid_at, NOW()), wave_transaction_id=COALESCE(?, wave_transaction_id), status=IF(status='nouvelle','payee',status) WHERE id=?")
        ->execute([$transactionId, $orderId]);
}

/* ---------------------------------------------------------------- Wave */

/** L'API Wave Checkout est utilisable : clé présente et site en https (exigé par Wave). */
function wave_api_enabled(): bool
{
    return WAVE_API_KEY !== '' && str_starts_with(site_url(), 'https://');
}

/** Appel à l'API Wave. Renvoie [code HTTP, réponse décodée]. */
function wave_request(string $method, string $path, ?array $body = null): array
{
    $ch = curl_init('https://api.wave.com' . $path);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . WAVE_API_KEY, 'Content-Type: application/json'],
    ];
    if ($body !== null) $options[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$code, is_string($raw) ? (json_decode($raw, true) ?: []) : []];
}

/**
 * Lien de paiement Wave pour une commande.
 * Avec l'API : session Checkout au montant exact, retour automatique sur le site.
 * Sans l'API : lien marchand classique (le client saisit le montant affiché).
 */
function wave_payment_url(PDO $pdo, array $order): string
{
    if (!wave_api_enabled()) return WAVE_PAYMENT_LINK;

    [$code, $session] = wave_request('POST', '/v1/checkout/sessions', [
        'amount' => (string) (int) $order['total'],
        'currency' => 'XOF',
        'client_reference' => (string) $order['reference'],
        'success_url' => order_page_url((string) $order['reference'], ['wave' => 'success']),
        'error_url' => order_page_url((string) $order['reference'], ['wave' => 'error']),
    ]);
    if ($code >= 200 && $code < 300 && !empty($session['wave_launch_url'])) {
        $pdo->prepare('UPDATE orders SET wave_session_id=? WHERE id=?')->execute([$session['id'] ?? null, (int) $order['id']]);
        return (string) $session['wave_launch_url'];
    }
    error_log('Wave checkout: HTTP ' . $code . ' ' . json_encode($session));
    return WAVE_PAYMENT_LINK;
}

/** Vérifie auprès de Wave si la session de la commande est payée ; met la commande à jour. */
function wave_sync_order(PDO $pdo, array $order): array
{
    if (order_is_paid($order) || empty($order['wave_session_id']) || WAVE_API_KEY === '') return $order;
    [$code, $session] = wave_request('GET', '/v1/checkout/sessions/' . rawurlencode((string) $order['wave_session_id']));
    if ($code === 200 && ($session['payment_status'] ?? '') === 'succeeded'
        && (int) ($session['amount'] ?? 0) >= (int) $order['total']) {
        mark_order_paid($pdo, (int) $order['id'], $session['transaction_id'] ?? null);
        return find_order($pdo, (string) $order['reference']) ?? $order;
    }
    return $order;
}

/* ------------------------------------------------------------- 221 Pay */
/*
 * Paiement en ligne Wave / Orange Money via 221 Pay (https://221.orvlabs.com/pay).
 * Pour chaque commande on crée un lien de paiement au montant exact ; le client y choisit Wave ou
 * Orange Money. 221 Pay rattache chaque paiement au lien (merchant_reference « link:<id du lien>:… »).
 */

/** Clés de test (sk_221_pay_test_…) : aucun argent réel n'est débité. */
function pay221_is_test(): bool
{
    return str_contains(payment_config('PAY221_API_KEY'), '_test_');
}

/** Ajoute « pay221 » aux modes de paiement et la colonne du lien 221 Pay aux bases existantes. */
function orders_pay221_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    orders_payment_methods_ensure($pdo, 'pay221');
    if (!$pdo->query("SHOW COLUMNS FROM orders LIKE 'pay221_link_id'")->fetch()) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN pay221_link_id VARCHAR(64) NULL AFTER wave_transaction_id, ADD INDEX idx_orders_pay221_link (pay221_link_id)');
    }
}

/** Appel à l'API 221 Pay. Renvoie [code HTTP, réponse décodée]. */
function pay221_request(string $method, string $path, ?array $body = null): array
{
    $base = payment_config('PAY221_API_URL') ?: 'https://apps.orvlabs.com';
    $ch = curl_init(rtrim($base, '/') . $path);
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . payment_config('PAY221_API_KEY'),
            'Content-Type: application/json',
            'Accept: application/json',
            'Accept-Language: fr',
        ],
    ];
    if ($body !== null) $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false) error_log('221 Pay : ' . curl_error($ch));
    return [$code, is_string($raw) ? (json_decode($raw, true) ?: []) : []];
}

/**
 * Adresse de la page de paiement 221 Pay de la commande (lien réutilisé s'il est encore actif
 * et au bon montant, sinon nouveau lien valable 24 h), ou null en cas d'échec.
 */
function pay221_checkout_url(PDO $pdo, array $order): ?string
{
    if (!online_payment_enabled()) return null;
    orders_pay221_ensure($pdo);
    $reference = (string) $order['reference'];
    $amount = (string) (int) $order['total'];

    if (!empty($order['pay221_link_id'])) {
        [$code, $link] = pay221_request('GET', '/v1/payment-links/' . rawurlencode((string) $order['pay221_link_id']));
        if ($code === 200 && ($link['status'] ?? '') === 'active' && (string) ($link['amount'] ?? '') === $amount && !empty($link['link_to_pay'])) {
            return (string) $link['link_to_pay'];
        }
    }

    $body = [
        'amount' => $amount,
        'description' => mb_substr(SHOP_NAME . ' - commande ' . $reference, 0, 80),
        'expiry' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
    ];
    // 221 Pay n'accepte qu'une adresse de retour en https : en local (http://localhost), le client revient à la main.
    $returnUrl = order_page_url($reference, ['p221' => 'retour']);
    if (str_starts_with($returnUrl, 'https://')) $body['return_url'] = $returnUrl;
    [$code, $link] = pay221_request('POST', '/v1/payment-links', $body);
    if ($code >= 200 && $code < 300 && !empty($link['id']) && !empty($link['link_to_pay'])) {
        $pdo->prepare('UPDATE orders SET pay221_link_id=? WHERE id=?')->execute([(string) $link['id'], (int) $order['id']]);
        return (string) $link['link_to_pay'];
    }
    error_log('221 Pay lien ' . $reference . ' : HTTP ' . $code . ' ' . json_encode($link));
    return null;
}

/** Identifiant du lien 221 Pay d'un paiement (merchant_reference « link:<id>:<tentative> »), ou ''. */
function pay221_payment_link_id(array $payment): string
{
    $parts = explode(':', (string) ($payment['merchant_reference'] ?? ''));
    return count($parts) >= 2 && $parts[0] === 'link' ? $parts[1] : '';
}

/** Le paiement 221 Pay est confirmé, en francs CFA et au moins du montant de la commande. */
function pay221_payment_settles(array $payment, array $order): bool
{
    return ($payment['status'] ?? '') === 'confirmed'
        && strtoupper((string) ($payment['currency'] ?? 'XOF')) === 'XOF'
        && (int) ($payment['amount'] ?? 0) >= (int) $order['total'];
}

/** Commande payée : on l'enregistre et on désactive le lien pour éviter un second paiement. */
function pay221_mark_paid(PDO $pdo, array $order, array $payment): void
{
    mark_order_paid($pdo, (int) $order['id'], (string) ($payment['id'] ?? '') ?: null);
    if (!empty($order['pay221_link_id'])) {
        pay221_request('POST', '/v1/payment-links/' . rawurlencode((string) $order['pay221_link_id']) . '/status', ['status' => 'inactive']);
    }
}

/** Cherche auprès de 221 Pay un paiement confirmé sur le lien de la commande ; met la commande à jour. */
function pay221_sync_order(PDO $pdo, array $order): array
{
    if (order_is_paid($order) || empty($order['pay221_link_id']) || !online_payment_enabled()) return $order;
    $linkId = (string) $order['pay221_link_id'];
    [$code, $response] = pay221_request('GET', '/v1/payments?' . http_build_query(['status' => 'confirmed', 'limit' => 5, 'q' => 'link:' . $linkId . ':']));
    if ($code !== 200) return $order;
    $payments = array_is_list($response) ? $response : ($response['data'] ?? $response['items'] ?? $response['payments'] ?? []);
    foreach ((array) $payments as $payment) {
        if (is_array($payment) && pay221_payment_link_id($payment) === $linkId && pay221_payment_settles($payment, $order)) {
            pay221_mark_paid($pdo, $order, $payment);
            return find_order($pdo, (string) $order['reference']) ?? $order;
        }
    }
    return $order;
}
