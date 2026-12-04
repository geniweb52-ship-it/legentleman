<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';

function purchases_table_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        product_id INT UNSIGNED NULL,
        variant_id INT UNSIGNED NULL,
        product_name VARCHAR(160) NOT NULL,
        variant_label VARCHAR(110) NULL,
        quantity INT UNSIGNED NOT NULL,
        unit_cost INT UNSIGNED NOT NULL DEFAULT 0,
        other_expenses INT UNSIGNED NOT NULL DEFAULT 0,
        supplier VARCHAR(160) NULL,
        purchase_date DATE NOT NULL,
        notes TEXT NULL,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_purchases_date (purchase_date, id),
        FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL,
        FOREIGN KEY (variant_id) REFERENCES variants(id) ON DELETE SET NULL,
        FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$pdo->query("SHOW COLUMNS FROM purchases LIKE 'other_expenses'")->fetch()) {
        $pdo->exec('ALTER TABLE purchases ADD COLUMN other_expenses INT UNSIGNED NOT NULL DEFAULT 0 AFTER unit_cost');
    }
    $done = true;
}

purchases_table_ensure($pdo);

$errors = [];
$form = [
    'product_id' => '',
    'variant_id' => '',
    'quantity' => '1',
    'unit_cost' => '0',
    'other_expenses' => '0',
    'supplier' => '',
    'purchase_date' => date('Y-m-d'),
    'notes' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_post_guard();
    $action = (string) ($_POST['form_action'] ?? '');

    if ($action === 'delete') {
        $purchaseId = (int) ($_POST['purchase_id'] ?? 0);
        $delete = $pdo->prepare('DELETE FROM purchases WHERE id=?');
        $delete->execute([$purchaseId]);
        $deleted = $delete->rowCount() > 0;
        flash($deleted ? 'Achat supprimé. Le stock n’a pas été modifié.' : 'Cet achat est introuvable.', $deleted ? 'success' : 'error');
        redirect('achats.php');
    }

    if ($action === 'create') {
        foreach ($form as $key => $default) {
            $form[$key] = trim((string) ($_POST[$key] ?? $default));
        }

        $productId = ctype_digit($form['product_id']) ? (int) $form['product_id'] : 0;
        $variantId = $form['variant_id'] !== '' && ctype_digit($form['variant_id']) ? (int) $form['variant_id'] : 0;
        $quantity = ctype_digit($form['quantity']) ? (int) $form['quantity'] : 0;
        $unitCost = ctype_digit($form['unit_cost']) ? (int) $form['unit_cost'] : -1;
        $otherExpenses = ctype_digit($form['other_expenses']) ? (int) $form['other_expenses'] : -1;
        $purchaseDate = DateTimeImmutable::createFromFormat('!Y-m-d', $form['purchase_date']);
        $dateErrors = DateTimeImmutable::getLastErrors();

        if ($productId < 1) $errors[] = 'Choisissez un produit.';
        if ($quantity < 1 || $quantity > 100000) $errors[] = 'La quantité doit être comprise entre 1 et 100 000.';
        if ($unitCost < 0 || $unitCost > 2147483647) $errors[] = 'Le coût unitaire doit être un montant valide en FCFA.';
        if ($otherExpenses < 0 || $otherExpenses > 2147483647) $errors[] = 'Les frais liés à l’achat doivent être un montant valide en FCFA.';
        if (
            !$purchaseDate
            || $purchaseDate->format('Y-m-d') !== $form['purchase_date']
            || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))
        ) {
            $errors[] = 'Choisissez une date d’achat valide.';
        }
        if (mb_strlen($form['supplier']) > 160) $errors[] = 'Le nom du fournisseur ne peut pas dépasser 160 caractères.';
        if (mb_strlen($form['notes']) > 2000) $errors[] = 'La note ne peut pas dépasser 2 000 caractères.';

        $productStmt = $pdo->prepare('SELECT id, name FROM products WHERE id=?');
        $productStmt->execute([$productId]);
        $product = $productStmt->fetch();
        if (!$product && $productId > 0) $errors[] = 'Le produit sélectionné n’existe plus.';

        $variant = null;
        if ($product) {
            if ($variantId > 0) {
                $variantStmt = $pdo->prepare('SELECT id, size, color FROM variants WHERE id=? AND product_id=?');
                $variantStmt->execute([$variantId, $productId]);
                $variant = $variantStmt->fetch();
                if (!$variant) $errors[] = 'La déclinaison choisie ne correspond pas au produit.';
            } else {
                $variantCount = $pdo->prepare('SELECT COUNT(*) FROM variants WHERE product_id=?');
                $variantCount->execute([$productId]);
                if ((int) $variantCount->fetchColumn() > 0) $errors[] = 'Choisissez la taille et la couleur de l’article acheté.';
            }
        }

        if (!$errors) {
            $variantLabel = $variant ? trim($variant['size'] . ' · ' . $variant['color']) : null;
            $insert = $pdo->prepare(
                'INSERT INTO purchases (product_id, variant_id, product_name, variant_label, quantity, unit_cost, other_expenses, supplier, purchase_date, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $productId,
                $variant ? $variantId : null,
                $product['name'],
                $variantLabel,
                $quantity,
                $unitCost,
                $otherExpenses,
                $form['supplier'] !== '' ? $form['supplier'] : null,
                $form['purchase_date'],
                $form['notes'] !== '' ? $form['notes'] : null,
                (int) admin_user($pdo)['id'],
            ]);
            flash('Achat enregistré. Le stock reste inchangé : vous pourrez le mettre à jour dans l’onglet Stocks.');
            redirect('achats.php');
        }
    }
}

$products = $pdo->query('SELECT id, name FROM products ORDER BY name')->fetchAll();
$variants = $pdo->query(
    'SELECT v.id, v.product_id, v.size, v.color, p.name AS product_name
     FROM variants v JOIN products p ON p.id=v.product_id
     ORDER BY p.name, v.color, v.size'
)->fetchAll();
$summary = $pdo->query(
    'SELECT COUNT(*) AS entry_count, COALESCE(SUM(quantity), 0) AS total_units,
            COALESCE(SUM(quantity * unit_cost + other_expenses), 0) AS total_spent
     FROM purchases'
)->fetch();
$purchases = $pdo->query(
    'SELECT id, product_name, variant_label, quantity, unit_cost, other_expenses, supplier, purchase_date, notes
     FROM purchases ORDER BY purchase_date DESC, id DESC'
)->fetchAll();

$pageTitle = 'Achats';
$pageSubtitle = 'Notez le coût des articles et les frais liés, sans modifier le stock.';
require __DIR__ . '/layout.php';
?>
<div class="grid sm:grid-cols-3 gap-4 mb-5">
  <?php foreach ([
      ['Achats répertoriés', (int) $summary['entry_count'], 'package'],
      ['Articles achetés', (int) $summary['total_units'], 'bag'],
      ['Dépenses totales (articles + frais)', fcfa((int) $summary['total_spent']), 'card'],
  ] as [$label, $value, $iconName]): ?>
    <div class="bg-white rounded-2xl border border-line p-4 flex items-center gap-3">
      <span class="w-11 h-11 rounded-full bg-[#EFE9DC] text-forest flex items-center justify-center"><?= icon($iconName, 'w-5 h-5') ?></span>
      <div><p class="text-xs text-muted"><?= e($label) ?></p><p class="font-display text-xl"><?= e($value) ?></p></div>
    </div>
  <?php endforeach; ?>
</div>

<?php if ($errors): ?>
  <div class="mb-5 rounded-xl border border-terra/30 bg-terra/5 p-4 text-sm text-terra" role="alert">
    <?php foreach ($errors as $error): ?><p><?= e($error) ?></p><?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="grid xl:grid-cols-[340px_1fr] gap-5 items-start">
  <?= card_open('Répertorier un achat', 'plus') ?>
    <form method="post" class="space-y-4">
      <?= csrf_field() ?><input type="hidden" name="form_action" value="create">
      <label class="block"><span class="label">Produit</span>
        <select name="product_id" required class="field" data-purchase-product>
          <option value="">Choisir un produit…</option>
          <?php foreach ($products as $productOption): ?>
            <option value="<?= (int) $productOption['id'] ?>" <?= (int) $form['product_id'] === (int) $productOption['id'] ? 'selected' : '' ?>><?= e($productOption['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="block"><span class="label">Taille et couleur <span class="font-normal text-muted">(si le produit a des déclinaisons)</span></span>
        <select name="variant_id" class="field" data-purchase-variant>
          <option value="">Sans déclinaison</option>
          <?php foreach ($variants as $variantOption): ?>
            <option value="<?= (int) $variantOption['id'] ?>" data-product-id="<?= (int) $variantOption['product_id'] ?>" <?= (int) $form['variant_id'] === (int) $variantOption['id'] ? 'selected' : '' ?>>
              <?= e($variantOption['product_name'] . ' · ' . $variantOption['size'] . ' · ' . $variantOption['color']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="grid grid-cols-2 gap-3">
        <label class="block"><span class="label">Quantité achetée</span><input type="number" name="quantity" min="1" max="100000" required value="<?= e($form['quantity']) ?>" class="field"></label>
        <label class="block"><span class="label">Coût unitaire (FCFA)</span><input type="number" name="unit_cost" min="0" max="2147483647" required value="<?= e($form['unit_cost']) ?>" class="field"></label>
      </div>
      <label class="block"><span class="label">Frais liés à l’achat (FCFA) <span class="font-normal text-muted">transport, douane…</span></span><input type="number" name="other_expenses" min="0" max="2147483647" required value="<?= e($form['other_expenses']) ?>" class="field"></label>
      <p class="-mt-2 text-xs leading-relaxed text-muted">Si les frais couvrent plusieurs articles enregistrés séparément, saisissez-les sur une seule ligne pour éviter de les compter plusieurs fois.</p>
      <label class="block"><span class="label">Fournisseur <span class="font-normal text-muted">(facultatif)</span></span><input name="supplier" maxlength="160" value="<?= e($form['supplier']) ?>" class="field"></label>
      <label class="block"><span class="label">Date d’achat</span><input type="date" name="purchase_date" required value="<?= e($form['purchase_date']) ?>" class="field"></label>
      <label class="block"><span class="label">Note <span class="font-normal text-muted">(facultatif)</span></span><textarea name="notes" rows="3" maxlength="2000" class="field"><?= e($form['notes']) ?></textarea></label>
      <p class="rounded-xl bg-cream p-3 text-xs leading-relaxed text-muted">Cet achat sera seulement enregistré ici. Il n’ajoute aucune quantité au stock. Pour approvisionner le stock plus tard, utilisez l’onglet <a href="stock.php" class="font-semibold text-forest underline">Stocks</a>.</p>
      <button class="btn btn-primary w-full"><?= icon('check', 'w-4 h-4') ?> Enregistrer l’achat</button>
    </form>
  </section>

  <?= card_open('Historique des achats') ?>
    <?php if (!$purchases): ?>
      <?= empty_state('Aucun achat répertorié pour le moment.', 'bag') ?>
    <?php else: ?>
      <div class="overflow-x-auto -mx-5 sm:-mx-6">
        <table class="tbl w-full min-w-[880px]">
          <thead><tr><th class="!pl-5 sm:!pl-6">Date</th><th>Article</th><th>Quantité</th><th>Coût unitaire</th><th>Frais</th><th>Total dépensé</th><th>Fournisseur / note</th><th class="!pr-5 sm:!pr-6"></th></tr></thead>
          <tbody>
            <?php foreach ($purchases as $purchase): ?>
              <tr>
                <td class="!pl-5 sm:!pl-6 whitespace-nowrap"><?= e(date('d/m/Y', strtotime($purchase['purchase_date']))) ?></td>
                <td><span class="block font-semibold"><?= e($purchase['product_name']) ?></span><?php if ($purchase['variant_label']): ?><span class="block text-xs text-muted"><?= e($purchase['variant_label']) ?></span><?php endif; ?></td>
                <td class="tabular-nums"><?= number_format((int) $purchase['quantity'], 0, ',', ' ') ?></td>
                <td class="whitespace-nowrap"><?= fcfa((int) $purchase['unit_cost']) ?></td>
                <td class="whitespace-nowrap"><?= fcfa((int) $purchase['other_expenses']) ?></td>
                <td class="whitespace-nowrap font-semibold"><?= fcfa((int) $purchase['quantity'] * (int) $purchase['unit_cost'] + (int) $purchase['other_expenses']) ?></td>
                <td><span class="block"><?= e($purchase['supplier'] ?: '—') ?></span><?php if ($purchase['notes']): ?><span class="block max-w-[220px] truncate text-xs text-muted" title="<?= e($purchase['notes']) ?>"><?= e($purchase['notes']) ?></span><?php endif; ?></td>
                <td class="!pr-5 sm:!pr-6 text-right">
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="form_action" value="delete"><input type="hidden" name="purchase_id" value="<?= (int) $purchase['id'] ?>"><button class="text-xs text-terra hover:underline" data-confirm="Supprimer cet achat répertorié ? Le stock ne sera pas modifié.">Supprimer</button></form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</div>

<script>
(() => {
  const product = document.querySelector('[data-purchase-product]');
  const variant = document.querySelector('[data-purchase-variant]');
  if (!product || !variant) return;
  const filterVariants = () => {
    const selectedProduct = product.value;
    [...variant.options].forEach((option) => {
      if (!option.dataset.productId) return;
      const visible = option.dataset.productId === selectedProduct;
      option.hidden = !visible;
      option.disabled = !visible;
      if (!visible && option.selected) variant.value = '';
    });
  };
  product.addEventListener('change', filterVariants);
  filterVariants();
})();
</script>
<?php require __DIR__ . '/layout-end.php'; ?>
