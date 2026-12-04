<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/images.php';

$feedOrigin = SITE_URL !== '' ? rtrim(SITE_URL, '/') : 'https://legentleman.shop';
$assetsRoot = realpath(__DIR__ . '/assets');

$publicImageUrl = static function (?string $image) use ($assetsRoot, $feedOrigin): ?string {
    $image = image_normalize($image);
    if ($image === '') return null;

    if (preg_match('~^https://~i', $image)) {
        $parts = parse_url($image);
        if (
            filter_var($image, FILTER_VALIDATE_URL) === false
            || $parts === false
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }
        return $image;
    }

    $assetPosition = strpos($image, 'assets/');
    if ($assetPosition === false || $assetsRoot === false) return null;

    $imagePath = preg_split('/[?#]/', substr($image, $assetPosition), 2)[0] ?? '';
    $localPath = image_local_path($image);
    $realPath = $localPath ? realpath($localPath) : false;
    if (
        $imagePath === ''
        || $realPath === false
        || !is_file($realPath)
        || !str_starts_with($realPath, $assetsRoot . DIRECTORY_SEPARATOR)
    ) {
        return null;
    }

    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $imagePath)));
    return $feedOrigin . '/' . ltrim($encodedPath, '/');
};

try {
    $statement = $pdo->query(
        "SELECT p.id, p.name, p.description, p.price, p.image, p.image_back,
                p.is_gift_box, c.name AS category_name, c.slug AS category_slug,
                v.id AS variant_id, v.size, v.color, v.stock
         FROM products p
         LEFT JOIN categories c ON c.id = p.category_id
         LEFT JOIN variants v ON v.product_id = p.id
             AND (
                 ((p.is_gift_box = 1 OR c.slug = 'coffrets') AND v.size = 'Unique' AND v.color = 'Coffret')
                 OR (p.is_gift_box = 0 AND (c.slug IS NULL OR c.slug <> 'coffrets'))
             )
         WHERE p.active = 1
         ORDER BY p.id, v.id"
    );
    $rows = $statement->fetchAll();
} catch (PDOException $exception) {
    error_log('Meta WhatsApp product feed query failed: ' . $exception->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Le flux produits est temporairement indisponible.');
}

$products = [];
foreach ($rows as $row) {
    $productId = (int) $row['id'];
    if (!isset($products[$productId])) {
        $products[$productId] = [
            'product' => $row,
            'has_variant' => false,
            'variants' => [],
            'sizes' => [],
            'colors' => [],
        ];
    }

    if ($row['variant_id'] === null) continue;

    $products[$productId]['has_variant'] = true;
    $variant = [
        'id' => (int) $row['variant_id'],
        'size' => (string) $row['size'],
        'color' => (string) $row['color'],
        'stock' => (int) $row['stock'],
    ];
    $products[$productId]['variants'][] = $variant;
    if ($variant['stock'] <= 0) continue;

    $isGiftBox = !empty($row['is_gift_box']) || $row['category_slug'] === 'coffrets';
    if (!$isGiftBox) {
        $products[$productId]['sizes'][$variant['size']] = true;
        $products[$productId]['colors'][$variant['color']] = true;
    }
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: inline; filename="meta-whatsapp-products.csv"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$output = fopen('php://output', 'wb');
if ($output === false) {
    http_response_code(500);
    exit('Impossible de générer le flux produits.');
}

fputcsv($output, [
    'id',
    'title',
    'description',
    'availability',
    'condition',
    'price',
    'link',
    'image_link',
    'brand',
    'product_type',
    'additional_image_link',
    'item_group_id',
    'color',
    'size',
], ',', '"', '', "\r\n");

foreach ($products as $productData) {
    $product = $productData['product'];
    $title = trim(preg_replace('/\s+/u', ' ', (string) $product['name']) ?? '');
    $price = (int) $product['price'];
    $imageUrl = $publicImageUrl((string) ($product['image'] ?? ''));
    if ($title === '' || $price <= 0 || $imageUrl === null) continue;

    $isGiftBox = !empty($product['is_gift_box']) || $product['category_slug'] === 'coffrets';
    $sizes = sort_sizes(array_keys($productData['sizes']));
    $colors = array_keys($productData['colors']);
    $description = rtrim($title, ". \t") . '.';

    if ($isGiftBox || !$productData['has_variant']) {
        $parentDescription = html_entity_decode(
            strip_tags((string) ($product['description'] ?? '')),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        $parentDescription = trim(preg_replace('/\s+/u', ' ', $parentDescription) ?? '');
        if ($parentDescription !== '') $description .= "\n\n" . $parentDescription;
    }

    if (!$isGiftBox && $productData['has_variant']) {
        if ($sizes) $description .= "\n\nTailles disponibles : " . implode(', ', $sizes) . '.';
        if ($colors) $description .= "\n\nCouleurs disponibles : " . implode(', ', $colors) . '.';
    }
    $description .= $productData['has_variant'] || $isGiftBox
        ? "\n\nConsultez notre site pour choisir votre taille et votre couleur."
        : "\n\nConsultez notre site pour découvrir ce produit.";

    $additionalImageUrl = $publicImageUrl((string) ($product['image_back'] ?? ''));
    if ($additionalImageUrl === $imageUrl) $additionalImageUrl = null;

    $productType = trim((string) ($product['category_name'] ?? '')) ?: 'Mode masculine';
    $link = $feedOrigin . '/produit.php?id=' . (int) $product['id'];

    if ($isGiftBox) {
        $giftVariant = $productData['variants'][0] ?? null;
        $feedItems = [[
            'id' => (string) (int) $product['id'],
            'stock' => $giftVariant['stock'] ?? 0,
            'item_group_id' => '',
            'color' => '',
            'size' => '',
        ]];
    } elseif ($productData['variants']) {
        $feedItems = [];
        foreach ($productData['variants'] as $variant) {
            $feedItems[] = [
                'id' => 'p' . (int) $product['id'] . '-v' . $variant['id'],
                'stock' => $variant['stock'],
                'item_group_id' => 'p' . (int) $product['id'],
                'color' => $variant['color'],
                'size' => $variant['size'],
            ];
        }
    } else {
        $feedItems = [[
            'id' => (string) (int) $product['id'],
            'stock' => 0,
            'item_group_id' => '',
            'color' => '',
            'size' => '',
        ]];
    }

    foreach ($feedItems as $item) {
        fputcsv($output, [
            $item['id'],
            $title,
            $description,
            (int) $item['stock'] > 0 ? 'in stock' : 'out of stock',
            'new',
            number_format($price, 0, '.', '') . ' XOF',
            $link,
            $imageUrl,
            'Le Gentleman',
            $productType,
            $additionalImageUrl ?? '',
            $item['item_group_id'],
            $item['color'],
            $item['size'],
        ], ',', '"', '', "\r\n");
    }
}

fclose($output);
