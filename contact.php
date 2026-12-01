<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/helpers.php';
$pageTitle = 'Contact';
$pageDescription = 'Contactez Le Gentleman à Dakar par WhatsApp ou téléphone : questions sur un article, une taille, une commande ou une livraison au Sénégal.';
$pageIntro = 'Une question sur une taille, une livraison ou une commande ? Nous vous répondons rapidement.';
$display = phone_display(SHOP_PHONE);
ob_start(); ?>
<div class="grid sm:grid-cols-2 gap-4">
  <a href="<?= e(whatsapp_url("Bonjour LE GENTLEMAN, j'ai une question.")) ?>" target="_blank" rel="noopener" class="rounded-2xl bg-white border border-line p-6 hover:border-forest transition-colors">
    <span class="w-12 h-12 rounded-full bg-[#25D366]/10 text-[#1DA851] flex items-center justify-center"><?= icon('whatsapp', 'w-6 h-6') ?></span>
    <p class="!mb-0 mt-4 font-semibold !text-ink">WhatsApp</p><p class="!mb-0 text-sm mt-1">Réponse rapide, 24 h/24, 7 j/7</p>
    <p class="!mb-0 mt-4 text-sm font-semibold !text-forest inline-flex items-center gap-1.5">Démarrer la discussion <?= icon('arrow-right', 'w-4 h-4') ?></p>
  </a>
  <a href="tel:+<?= e(SHOP_PHONE) ?>" class="rounded-2xl bg-white border border-line p-6 hover:border-forest transition-colors">
    <span class="w-12 h-12 rounded-full bg-forest/10 text-forest flex items-center justify-center"><?= icon('phone', 'w-6 h-6') ?></span>
    <p class="!mb-0 mt-4 font-semibold !text-ink">Téléphone</p><p class="!mb-0 text-sm mt-1">24 h/24, 7 j/7</p>
    <p class="!mb-0 mt-4 text-sm font-semibold !text-forest tabular-nums"><?= e($display) ?></p>
  </a>
  <?php if (defined('SHOP_TIKTOK') && SHOP_TIKTOK !== ''): ?>
  <a href="<?= e(SHOP_TIKTOK) ?>" target="_blank" rel="noopener" class="sm:col-span-2 rounded-2xl bg-white border border-line p-6 hover:border-forest transition-colors flex items-center gap-4">
    <span class="w-12 h-12 shrink-0 rounded-full bg-ink text-white flex items-center justify-center"><svg class="w-6 h-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16.6 5.82A4.28 4.28 0 0 1 15.54 3h-3.09v12.4a2.59 2.59 0 0 1-2.59 2.5c-1.42 0-2.6-1.16-2.6-2.6 0-1.72 1.66-3.01 3.37-2.48V9.66c-3.45-.46-6.47 2.22-6.47 5.64 0 3.33 2.76 5.7 5.69 5.7 3.14 0 5.69-2.55 5.69-5.7V9.01a7.35 7.35 0 0 0 4.3 1.38V7.3s-1.88.09-3.24-1.48z"/></svg></span>
    <span class="flex-1"><span class="block font-semibold text-ink">TikTok</span><span class="block text-sm mt-1">Nouveautés, essayages et looks du moment : @legentleman395</span></span>
    <span class="hidden sm:inline-flex items-center gap-1.5 text-sm font-semibold text-forest">Suivre <?= icon('arrow-right', 'w-4 h-4') ?></span>
  </a>
  <?php endif; ?>
</div>
<h2>Questions fréquentes</h2>
<div class="divide-y divide-line border-y border-line">
  <?php foreach ([
    ['Quels sont les délais de livraison ?', '24 à 48 h à Dakar, 2 à 4 jours ouvrés dans les régions.'],
    ...(pickup_enabled() ? [['Puis-je retirer ma commande en boutique ?', 'Oui, gratuitement : choisissez « Retrait en boutique » à la commande. ' . (online_payment_enabled() ? 'Payez en ligne à l’avance ou sur place, puis récupérez-la' : 'Vous réglez sur place et la récupérez') . ' à ' . pickup_place_text() . ' dès que nous vous prévenons.']] : []),
    ['Comment payer ma commande ?', online_payment_enabled() ? 'En ligne au moment de la commande (Wave ou Orange Money, paiement sécurisé 221 Pay), ou en espèces à la livraison.' : 'Par Wave, Orange Money ou en espèces à la livraison.'],
    ['Puis-je échanger un article ?', "Oui, sous 7 jours si la taille ne convient pas, article non porté et dans son état d'origine."],
    ['Comment suivre ma commande ?', 'Rendez-vous sur la page « Suivre ma commande » avec votre référence et votre numéro.'],
  ] as [$q, $a]): ?>
    <details class="py-4"><summary class="flex items-center justify-between font-semibold text-ink"><?= e($q) ?><span class="chev transition-transform"><?= icon('chevron-down', 'w-4 h-4') ?></span></summary><p class="pt-3 !mb-0"><?= e($a) ?></p></details>
  <?php endforeach; ?>
</div>
<?php $pageBody = ob_get_clean();
require __DIR__ . '/includes/page.php';
