<?php
/**
 * Saisie manuelle d'une commande reçue sur WhatsApp (ou par téléphone, en boutique…).
 * La commande est enregistrée comme celles du site : canal « whatsapp », stock déduit, fiche client, facture.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';
require_once dirname(__DIR__) . '/includes/orders.php';
require_once dirname(__DIR__) . '/includes/cart.php';
orders_channel_ensure($pdo);
orders_fulfillment_ensure($pdo);
orders_credit_ensure($pdo);

$zones = $pdo->query('SELECT id, name, fee FROM delivery_zones WHERE active=1 ORDER BY fee, name')->fetchAll();
$variantRows = $pdo->query(
    'SELECT v.id, v.size, v.color, v.stock, p.id product_id, p.name, p.price, p.active
     FROM variants v JOIN products p ON p.id=v.product_id
     ORDER BY p.active DESC, p.name, v.size, v.color'
)->fetchAll();
$paymentChoices = ['delivery' => 'À la livraison / en boutique (espèces)', 'wave' => 'Wave', 'orange' => 'Orange Money'];
if (online_payment_enabled()) $paymentChoices[ONLINE_PAYMENT_METHOD] = 'Lien de paiement en ligne (Wave / Orange Money)';
$paymentChoices['credit'] = 'À crédit (le client paie plus tard)';

$errors = [];
$form = $_POST;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_post_guard();
    $firstName = mb_substr(trim((string) ($_POST['first_name'] ?? '')), 0, 80);
    $lastName = mb_substr(trim((string) ($_POST['last_name'] ?? '')), 0, 80);
    $name = trim($firstName . ' ' . $lastName);
    $phone = preg_replace('/\s+/', ' ', trim((string) ($_POST['phone'] ?? '')));
    $address = mb_substr(trim((string) ($_POST['address'] ?? '')), 0, 255);
    $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 160);
    $isPickup = ($_POST['fulfillment'] ?? '') === 'retrait';
    $zoneId = (int) ($_POST['zone_id'] ?? 0);
    $payment = (string) ($_POST['payment_method'] ?? '');
    $isCredit = $payment === 'credit';
    $alreadyPaid = !$isCredit && !empty($_POST['paid']);
    $deposit = $isCredit ? max(0, (int) ($_POST['deposit'] ?? 0)) : 0;
    $deliveryFee = max(0, (int) ($_POST['delivery_fee'] ?? 0));

    if ($firstName === '') $errors[] = 'Indiquez au moins le prénom du client.';
    if ($phone === '' || !preg_match('/^\+?[0-9\s]{8,20}$/', $phone)) $errors[] = 'Numéro de téléphone invalide.';
    if (!isset($paymentChoices[$payment])) $errors[] = 'Choisissez un mode de paiement.';
    if ($isPickup) {
        $address = 'Retrait en boutique';
        $zoneId = 0;
        $deliveryFee = 0;
    } else {
        $zoneStmt = $pdo->prepare('SELECT id FROM delivery_zones WHERE id=?');
        $zoneStmt->execute([$zoneId]);
        if (!$zoneStmt->fetchColumn()) $errors[] = 'Choisissez une zone de livraison.';
        if ($address === '') $address = 'À préciser sur WhatsApp';
    }

    // Lignes : variante, quantité, prix unitaire (modifiable pour un prix négocié).
    $wanted = [];
    foreach ((array) ($_POST['items'] ?? []) as $row) {
        $variantId = (int) ($row['variant_id'] ?? 0);
        $quantity = (int) ($row['quantity'] ?? 0);
        if (!$variantId || $quantity < 1) continue;
        $wanted[] = ['variant_id' => $variantId, 'quantity' => min(999, $quantity), 'price' => ($row['price'] ?? '') === '' ? null : max(0, (int) $row['price'])];
    }
    if (!$wanted) $errors[] = 'Ajoutez au moins un article.';

    if (!$errors) {
        if ($payment === ONLINE_PAYMENT_METHOD) orders_pay221_ensure($pdo);
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT v.id, v.stock, v.size, v.color, p.name, p.price, p.ready_days FROM variants v JOIN products p ON p.id=v.product_id WHERE v.id=? FOR UPDATE');
            $lines = [];
            $reserved = [];
            $subtotal = 0;
            foreach ($wanted as $w) {
                $stmt->execute([$w['variant_id']]);
                $variant = $stmt->fetch();
                if (!$variant) throw new RuntimeException('Un des articles choisis n\'existe plus.');
                $already = $reserved[$w['variant_id']] ?? 0;
                if ((int) $variant['stock'] - $already < $w['quantity']) {
                    throw new RuntimeException('Stock insuffisant pour « ' . $variant['name'] . ' » (' . $variant['size'] . ', ' . $variant['color'] . ') : ' . max(0, (int) $variant['stock'] - $already) . ' disponible(s).');
                }
                $reserved[$w['variant_id']] = $already + $w['quantity'];
                $price = $w['price'] ?? (int) $variant['price'];
                $subtotal += $price * $w['quantity'];
                $readyDays = product_ready_days($variant['ready_days'] ?? null);
                $lines[] = [$w['variant_id'], $variant['name'], $variant['size'], $variant['color'], $price, $w['quantity'], $readyDays ? ready_date_from_days($readyDays) : null];
            }
            $total = $subtotal + $deliveryFee;
            if ($deposit > $total) throw new RuntimeException('L\'acompte (' . fcfa($deposit) . ') dépasse le total de la commande (' . fcfa($total) . ').');
            $reference = 'LG-' . strtoupper(bin2hex(random_bytes(4)));

            // Réutilise la fiche client si le numéro est déjà connu.
            $find = $pdo->prepare('SELECT id FROM customers WHERE REPLACE(phone," ","")=? LIMIT 1');
            $find->execute([str_replace(' ', '', $phone)]);
            $customerId = (int) $find->fetchColumn();
            $customerAddress = $isPickup || $address === 'À préciser sur WhatsApp' ? null : $address;
            if ($customerId) {
                $pdo->prepare('UPDATE customers SET name=?, address=COALESCE(?, address) WHERE id=?')->execute([$name, $customerAddress, $customerId]);
            } else {
                $pdo->prepare('INSERT INTO customers (name,phone,address) VALUES (?,?,?)')->execute([$name, $phone, $customerAddress]);
                $customerId = (int) $pdo->lastInsertId();
            }

            $pdo->prepare('INSERT INTO orders (reference,customer_id,delivery_zone_id,fulfillment,customer_name,first_name,last_name,phone,address,note,payment_method,channel,subtotal,delivery_fee,total,status,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,"whatsapp",?,?,?,?,?)')
                ->execute([$reference, $customerId, $isPickup ? null : $zoneId, $isPickup ? 'retrait' : 'livraison', $name, $firstName, $lastName ?: null, $phone, $address, $note ?: null, $payment, $subtotal, $deliveryFee, $total, $alreadyPaid ? 'payee' : 'nouvelle', $alreadyPaid ? date('Y-m-d H:i:s') : null]);
            $orderId = (int) $pdo->lastInsertId();
            $itemStmt = $pdo->prepare('INSERT INTO order_items (order_id,variant_id,product_name,size,color,price,quantity,ready_date) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($lines as $line) $itemStmt->execute([$orderId, ...$line]);
            $stockStmt = $pdo->prepare('UPDATE variants SET stock=stock-? WHERE id=? AND stock>=?');
            foreach ($reserved as $variantId => $quantity) {
                $stockStmt->execute([$quantity, $variantId, $quantity]);
                if ($stockStmt->rowCount() !== 1) throw new RuntimeException('Le stock a changé pendant l\'enregistrement. Réessayez.');
            }
            $creditInfo = '';
            if ($isCredit) {
                $remaining = $deposit > 0 ? order_add_credit_payment($pdo, ['id' => $orderId, 'total' => $total], $deposit, 'Acompte à la commande') : $total;
                $creditInfo = ' · à crédit, reste ' . fcfa($remaining);
            }
            $pdo->commit();
            flash('Commande ' . $reference . ' créée (' . fcfa($total) . $creditInfo . '). Envoyez la confirmation au client ci-dessous.');
            redirect('commandes.php?ref=' . rawurlencode($reference));
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = $exception->getMessage();
        }
    }
}

// Clients connus : le téléphone saisi préremplit nom et adresse.
$customers = $pdo->query('SELECT name, phone, address FROM customers ORDER BY id DESC LIMIT 500')->fetchAll();
$variantsJs = [];
foreach ($variantRows as $v) $variantsJs[(int) $v['id']] = ['price' => (int) $v['price'], 'stock' => (int) $v['stock']];
$productsGrouped = [];
foreach ($variantRows as $v) $productsGrouped[(int) $v['product_id']][] = $v;
$formItems = array_values(array_filter((array) ($form['items'] ?? []), fn($r) => !empty($r['variant_id']))) ?: [['variant_id' => '', 'quantity' => 1, 'price' => '']];
$pickupSelected = ($form['fulfillment'] ?? '') === 'retrait';

$pageTitle = 'Nouvelle commande';
$pageSubtitle = 'Commande reçue sur WhatsApp, par téléphone ou en boutique';
$pageActions = '<a href="commandes.php" class="btn btn-outline">' . icon('chevron-left', 'w-4 h-4') . ' Toutes les commandes</a>';
require __DIR__ . '/layout.php';

$variantOptions = function (string $selected) use ($productsGrouped): string {
    $html = '<option value="">— Choisir un article —</option>';
    foreach ($productsGrouped as $variants) {
        $p = $variants[0];
        $html .= '<optgroup label="' . e($p['name'] . ' · ' . fcfa((int) $p['price']) . ($p['active'] ? '' : ' (masqué)')) . '">';
        foreach ($variants as $v) {
            $html .= '<option value="' . (int) $v['id'] . '"' . ((string) $v['id'] === $selected ? ' selected' : '') . ((int) $v['stock'] < 1 ? ' disabled' : '') . '>'
                . e($p['name'] . ' — ' . $v['size'] . ' / ' . $v['color'] . ' (stock ' . (int) $v['stock'] . ')') . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
};
?>
<?php if ($errors): ?>
  <div class="mb-5 rounded-xl border border-terra/30 bg-terra/5 p-4 text-sm text-terra" role="alert">
    <?php foreach ($errors as $error): ?><p><?= e($error) ?></p><?php endforeach; ?>
  </div>
<?php endif; ?>

<form method="post" class="grid xl:grid-cols-[1fr_360px] gap-5 items-start" data-manual-order>
  <?= csrf_field() ?>
  <div class="space-y-5">
    <?= card_open('Client', 'user') ?>
      <div class="grid sm:grid-cols-3 gap-4">
        <label class="block"><span class="label">Téléphone *</span><input name="phone" list="known-customers" value="<?= e($form['phone'] ?? '') ?>" required placeholder="77 123 45 67" class="field" data-phone autocomplete="off"></label>
        <label class="block"><span class="label">Prénom *</span><input name="first_name" value="<?= e($form['first_name'] ?? '') ?>" required class="field" data-first></label>
        <label class="block"><span class="label">Nom</span><input name="last_name" value="<?= e($form['last_name'] ?? '') ?>" class="field" data-last></label>
      </div>
      <datalist id="known-customers"><?php foreach ($customers as $c): ?><option value="<?= e($c['phone']) ?>"><?= e($c['name']) ?></option><?php endforeach; ?></datalist>
      <p class="mt-2 text-xs text-muted">Client déjà connu : tapez son numéro, le nom et l'adresse se remplissent.</p>
    </section>

    <?= card_open('Articles', 'bag') ?>
      <div class="space-y-3" data-lines>
        <?php foreach ($formItems as $i => $row): ?>
          <div class="grid grid-cols-[1fr_80px_120px_auto] gap-2 items-end" data-line>
            <label class="block min-w-0"><span class="label">Article</span><select name="items[<?= $i ?>][variant_id]" class="field" data-variant><?= $variantOptions((string) ($row['variant_id'] ?? '')) ?></select></label>
            <label class="block"><span class="label">Qté</span><input type="number" name="items[<?= $i ?>][quantity]" min="1" value="<?= (int) ($row['quantity'] ?? 1) ?: 1 ?>" class="field" data-qty></label>
            <label class="block"><span class="label">Prix unit.</span><input type="number" name="items[<?= $i ?>][price]" min="0" step="1" value="<?= e((string) ($row['price'] ?? '')) ?>" class="field" data-price></label>
            <button type="button" class="btn btn-outline !h-11 !px-3" data-remove title="Retirer">✕</button>
          </div>
        <?php endforeach; ?>
      </div>
      <button type="button" class="mt-4 btn btn-outline btn-sm" data-add>+ Ajouter un article</button>
      <p class="mt-3 text-xs text-muted">Le prix est celui du site (promo comprise) ; vous pouvez le modifier pour un prix négocié. Les articles en rupture sont grisés.</p>
    </section>

    <?= card_open('Livraison', 'map-pin') ?>
      <div class="flex flex-wrap gap-4 text-sm">
        <label class="inline-flex items-center gap-2 cursor-pointer"><input type="radio" name="fulfillment" value="livraison" class="accent-[#2E4A36]" <?= $pickupSelected ? '' : 'checked' ?> data-fulfillment> Livraison</label>
        <?php if (pickup_enabled()): ?><label class="inline-flex items-center gap-2 cursor-pointer"><input type="radio" name="fulfillment" value="retrait" class="accent-[#2E4A36]" <?= $pickupSelected ? 'checked' : '' ?> data-fulfillment> Retrait en boutique</label><?php endif; ?>
      </div>
      <div class="mt-4 grid sm:grid-cols-[1fr_160px] gap-4 <?= $pickupSelected ? 'hidden' : '' ?>" data-delivery-fields>
        <label class="block"><span class="label">Zone</span>
          <select name="zone_id" class="field" data-zone>
            <option value="">— Choisir —</option>
            <?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>" data-fee="<?= (int) $z['fee'] ?>" <?= (int) ($form['zone_id'] ?? 0) === (int) $z['id'] ? 'selected' : '' ?>><?= e($z['name']) ?> · <?= fcfa((int) $z['fee']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="block"><span class="label">Frais de livraison</span><input type="number" name="delivery_fee" min="0" value="<?= e((string) ($form['delivery_fee'] ?? '0')) ?>" class="field" data-fee></label>
        <label class="block sm:col-span-2"><span class="label">Adresse</span><input name="address" value="<?= e(($form['address'] ?? '') === 'À préciser sur WhatsApp' ? '' : ($form['address'] ?? '')) ?>" placeholder="Quartier, repère…" class="field" data-address></label>
      </div>
      <label class="block mt-4"><span class="label">Note <span class="font-normal text-muted">(facultatif)</span></span><input name="note" maxlength="160" value="<?= e($form['note'] ?? '') ?>" class="field" placeholder="Ex. livrer après 18 h"></label>
    </section>
  </div>

  <div class="xl:sticky xl:top-24 space-y-5">
    <?= card_open('Paiement & total', 'tag') ?>
      <div class="space-y-2 text-sm">
        <?php foreach ($paymentChoices as $value => $label): ?>
          <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="payment_method" value="<?= e($value) ?>" class="accent-[#2E4A36]" <?= ($form['payment_method'] ?? 'delivery') === $value ? 'checked' : '' ?>> <?= e($label) ?></label>
        <?php endforeach; ?>
        <label class="flex items-center gap-2 cursor-pointer pt-3 mt-3 border-t border-line font-medium <?= ($form['payment_method'] ?? '') === 'credit' ? 'hidden' : '' ?>" data-paid-box><input type="checkbox" name="paid" value="1" class="w-4 h-4 accent-[#2E4A36]" <?= !empty($form['paid']) ? 'checked' : '' ?>> Déjà payée</label>
        <label class="block pt-3 mt-3 border-t border-line <?= ($form['payment_method'] ?? '') === 'credit' ? '' : 'hidden' ?>" data-deposit-box><span class="label">Acompte versé maintenant <span class="font-normal text-muted">(facultatif)</span></span><input type="number" name="deposit" min="0" value="<?= e((string) ($form['deposit'] ?? '')) ?>" placeholder="0" class="field" data-deposit></label>
      </div>
      <dl class="mt-5 pt-4 border-t border-line space-y-2 text-sm">
        <div class="flex justify-between"><dt class="text-muted">Sous-total</dt><dd class="tabular-nums" data-subtotal>0 FCFA</dd></div>
        <div class="flex justify-between"><dt class="text-muted">Livraison</dt><dd class="tabular-nums" data-fee-out>0 FCFA</dd></div>
        <div class="flex justify-between text-base font-bold pt-2 border-t border-line"><dt>Total</dt><dd class="tabular-nums" data-total>0 FCFA</dd></div>
        <div class="flex justify-between font-semibold text-terra hidden" data-remaining-row><dt>Reste à payer (crédit)</dt><dd class="tabular-nums" data-remaining>0 FCFA</dd></div>
      </dl>
      <button class="mt-5 btn btn-primary w-full"><?= icon('check', 'w-4 h-4') ?> Créer la commande</button>
      <p class="mt-3 text-xs text-muted leading-relaxed">Le stock est déduit tout de suite. Vous arrivez ensuite sur la commande pour envoyer la confirmation et la facture au client sur WhatsApp.</p>
    </section>
  </div>
</form>

<script>
(() => {
  const form = document.querySelector('[data-manual-order]');
  const variants = <?= json_encode($variantsJs) ?>;
  const customers = <?= json_encode(array_map(fn($c) => ['phone' => preg_replace('/\D/', '', (string) $c['phone']), 'name' => $c['name'], 'address' => $c['address']], $customers), JSON_UNESCAPED_UNICODE) ?>;
  const freeThreshold = <?= (int) FREE_DELIVERY_THRESHOLD ?>;
  const money = n => new Intl.NumberFormat('fr-FR').format(n).replace(/ | /g, ' ') + ' FCFA';
  const lines = form.querySelector('[data-lines]');
  const feeInput = form.querySelector('[data-fee]');
  const zone = form.querySelector('[data-zone]');
  let feeTouched = feeInput.value !== '0' && feeInput.value !== '';
  let index = lines.children.length;

  const isPickup = () => form.querySelector('[data-fulfillment]:checked')?.value === 'retrait';
  const subtotal = () => [...lines.querySelectorAll('[data-line]')].reduce((sum, line) => {
    const v = variants[line.querySelector('[data-variant]').value];
    const price = line.querySelector('[data-price]').value;
    return sum + (v ? (price === '' ? v.price : +price) * Math.max(0, +line.querySelector('[data-qty]').value) : 0);
  }, 0);
  const refresh = () => {
    const sub = subtotal();
    if (!feeTouched) {
      const zoneFee = +(zone.selectedOptions[0]?.dataset.fee || 0);
      feeInput.value = sub >= freeThreshold ? 0 : zoneFee;
    }
    const fee = isPickup() ? 0 : +feeInput.value || 0;
    form.querySelector('[data-subtotal]').textContent = money(sub);
    form.querySelector('[data-fee-out]').textContent = isPickup() ? 'Retrait' : (fee ? money(fee) : 'Offerte');
    form.querySelector('[data-total]').textContent = money(sub + fee);
    const credit = form.querySelector('[name="payment_method"]:checked')?.value === 'credit';
    form.querySelector('[data-paid-box]').classList.toggle('hidden', credit);
    form.querySelector('[data-deposit-box]').classList.toggle('hidden', !credit);
    form.querySelector('[data-remaining-row]').classList.toggle('hidden', !credit);
    form.querySelector('[data-remaining]').textContent = money(Math.max(0, sub + fee - (+form.querySelector('[data-deposit]').value || 0)));
  };

  form.addEventListener('change', e => {
    if (e.target.matches('[data-variant]')) {
      const v = variants[e.target.value];
      const line = e.target.closest('[data-line]');
      line.querySelector('[data-price]').value = v ? v.price : '';
      line.querySelector('[data-qty]').max = v ? v.stock : '';
    }
    if (e.target.matches('[data-fulfillment]')) form.querySelector('[data-delivery-fields]').classList.toggle('hidden', isPickup());
    if (e.target === zone) feeTouched = false;
    refresh();
  });
  form.addEventListener('input', e => {
    if (e.target === feeInput) feeTouched = true;
    if (e.target.matches('[data-phone]')) {
      const digits = e.target.value.replace(/\D/g, '');
      const c = digits.length >= 8 && customers.find(c => c.phone === digits || c.phone.endsWith(digits));
      if (c) {
        const [first, ...rest] = c.name.split(' ');
        const firstInput = form.querySelector('[data-first]'), lastInput = form.querySelector('[data-last]'), addr = form.querySelector('[data-address]');
        if (!firstInput.value) firstInput.value = first;
        if (!lastInput.value) lastInput.value = rest.join(' ');
        if (!addr.value && c.address) addr.value = c.address;
      }
    }
    refresh();
  });
  form.addEventListener('click', e => {
    if (e.target.closest('[data-add]')) {
      const line = lines.querySelector('[data-line]').cloneNode(true);
      line.querySelectorAll('[name]').forEach(el => el.name = el.name.replace(/items\[\d+\]/, `items[${index}]`));
      line.querySelector('[data-variant]').value = '';
      line.querySelector('[data-qty]').value = 1;
      line.querySelector('[data-price]').value = '';
      lines.append(line);
      index++;
      line.querySelector('[data-variant]').focus();
    }
    const remove = e.target.closest('[data-remove]');
    if (remove) {
      const line = remove.closest('[data-line]');
      if (lines.children.length > 1) line.remove();
      else { line.querySelector('[data-variant]').value = ''; line.querySelector('[data-price]').value = ''; }
      refresh();
    }
  });
  refresh();
})();
</script>
<?php require __DIR__ . '/layout-end.php'; ?>
