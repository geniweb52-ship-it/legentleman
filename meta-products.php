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
                p.is_gift_box, c.name AS category_name,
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
    $products = $statement->fetchAll();
} catch (PDOException $exception) {
    error_log('Meta product feed query failed: ' . $exception->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Le flux produits est temporairement indisponible.');
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: inline; filename="meta-products.csv"');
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

foreach ($products as $product) {
    $title = trim(preg_replace('/\s+/u', ' ', (string) $product['name']) ?? '');
    $price = (int) $product['price'];
    $imageUrl = $publicImageUrl((string) ($product['image'] ?? ''));
    if ($title === '' || $price <= 0 || $imageUrl === null) continue;

    $description = html_entity_decode(
        strip_tags((string) ($product['description'] ?? '')),
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    );
    $description = trim(preg_replace('/\s+/u', ' ', $description) ?? '');
    if ($description === '') $description = $title;

    $additionalImageUrl = $publicImageUrl((string) ($product['image_back'] ?? ''));
    if ($additionalImageUrl === $imageUrl) $additionalImageUrl = null;

    $hasVariant = $product['variant_id'] !== null;
    $itemId = $hasVariant
        ? 'p' . (int) $product['id'] . '-v' . (int) $product['variant_id']
        : 'p' . (int) $product['id'];
    $variantStock = $hasVariant ? (int) $product['stock'] : 0;
    $productType = trim((string) ($product['category_name'] ?? '')) ?: 'Mode masculine';
    $link = $feedOrigin . '/produit.php?id=' . (int) $product['id'];

    fputcsv($output, [
        $itemId,
        $title,
        $description,
        $variantStock > 0 ? 'in stock' : 'out of stock',
        'new',
        number_format($price, 0, '.', '') . ' XOF',
        $link,
        $imageUrl,
        'Le Gentleman',
        $productType,
        $additionalImageUrl ?? '',
        $hasVariant ? 'p' . (int) $product['id'] : '',
        $hasVariant ? (string) $product['color'] : '',
        $hasVariant ? (string) $product['size'] : '',
    ], ',', '"', '', "\r\n");
}

fclose($output);
