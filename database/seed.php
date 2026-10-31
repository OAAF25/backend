<?php
/**
 * Seeds the real demo content (same categories, gallery, testimonials and
 * a representative product set as js/demo-data.js's defaultContent() and
 * js/products-data.js) so the React frontend looks identical to the
 * static site instead of showing placeholder/broken-image data.
 *
 * Safe to re-run — clears and re-inserts every table it touches.
 *
 * Usage: php database/seed.php
 */
require __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

use App\Database;

$pdo = Database::conn();

// Admin account — admins are just `users` rows with role='admin'
$adminPass = password_hash('ChangeMe123!', PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'admin')
    ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = 'admin'")
    ->execute(['Harshi', 'admin@oneaboveall.com', $adminPass]);

// Shop by Category — same four cards/images as the static demo's homepage
$pdo->exec("DELETE FROM categories");
$categories = [
    ['keychain', 'Keychain Pouches', 'From ₹15/pc', '/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM.jpeg', 'shop.html#keychain', 1],
    ['leather', 'Leather Pouches', 'From ₹149/pc', '/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg', 'shop.html#classic-collection', 2],
    ['large', 'Large Pouches', 'From ₹249/pc', '/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (1).jpeg', 'shop.html#storage-envelope', 3],
    ['custom', 'Custom & Bulk', 'For gifting & business', '/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg', 'customize.html', 4],
];
$catStmt = $pdo->prepare("INSERT INTO categories (slug, title, subtitle, image_url, link, priority) VALUES (?, ?, ?, ?, ?, ?)");
foreach ($categories as $c) {
    $catStmt->execute($c);
}
$catIdBySlug = $pdo->query("SELECT slug, id FROM categories")->fetchAll(PDO::FETCH_KEY_PAIR);

// Products — the FULL catalogue from js/products-data.js (all 12 entries),
// field for field: colour, colour hex, size options, rating and review
// count, so the React product card can render exactly what the static
// demo did (star rating, review count, size pills, bulk price line).
$pdo->exec("DELETE FROM products");
$img27 = '/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM.jpeg';
$img27a = '/images/products/WhatsApp Image 2026-10-08 at 11.01.27 PM (1).jpeg';
$img28 = '/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM.jpeg';
$img28a = '/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (1).jpeg';
$img30 = '/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM.jpeg';
$img30a = '/images/products/WhatsApp Image 2026-10-08 at 11.01.30 PM (1).jpeg';
$img31 = '/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM.jpeg';
$img31a = '/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM (1).jpeg';

// name, slug, color, colorLabel, colorHex, price, bulk, size, sizes[], rating, reviewsCount, badge, image, gallery[], desc
$products = [
    ['Royal Charm Keychain Trio', 'keychain', 'purple', 'Purple, Blue & Gold', '#6A3FA0', 15.00, 12.00, '6.5 x 6 cm', ['6.5 x 6 cm', '9 x 7 cm'], 4.9, 52, 'Bestseller', $img27a, [$img27a, $img27], 'A trio of hand-finished silk brocade mini pouches on a sturdy keyring — perfect for coins, earrings or a tiny gift. Shown in Purple, Ocean Blue and Champagne Gold.'],
    ['Floral Silk Keychain Set — 5 Shades', 'keychain', 'pink', '5 Colour Options', '#D08A96', 15.00, 12.00, '7.5 x 7 cm', ['7.5 x 7 cm', '9 x 7 cm'], 4.8, 41, 'None', $img27, [$img27, $img27a], 'Jacquard floral pouches with a brass snap closure and keyring, available in Purple, Blue, Gold, Grey and Blush Pink. Mix and match for gifting.'],
    ['Ocean Bloom Keychain Pouch', 'keychain', 'blue', 'Ocean Blue', '#2F6E93', 15.00, 12.00, '7.5 cm', ['7.5 cm', '9 x 7 cm'], 4.7, 24, 'New', $img28, [$img28, $img30], 'A compact 7.5cm floral-textured pouch in deep ocean blue — light enough for a keychain, roomy enough for your little essentials.'],
    ['Classic Leather Pouch Collection', 'leather', 'navy', 'Navy, Grey, Pink & Mauve', '#32465A', 149.00, 119.00, '7 x 5.5 cm', ['7 x 5.5 cm', '9 x 7 cm'], 4.8, 33, 'None', $img30, [$img30, $img30a], 'Our signature scalloped-flap PU leather pouch, offered across four everyday shades. Soft structure, wipeable finish, snap closure.'],
    ['Dusk Rose Leather Pouch', 'leather', 'mauve', 'Dusk Mauve', '#A9707B', 149.00, 119.00, '7 x 5.5 cm', ['7 x 5.5 cm', '9 x 7 cm'], 4.9, 29, 'New', $img30a, [$img30a, $img30], 'A refined envelope pouch in dusty mauve PU leather with a soft snap closure — ideal for rings, studs, cash or small tools.'],
    ['Blossom & Champagne Duo', 'leather', 'gold', 'Blush & Champagne', '#D8B978', 149.00, 119.00, '7 x 6 cm', ['7 x 6 cm', '9 x 7 cm'], 4.9, 46, 'Bestseller', $img31a, [$img31a, $img31], 'Our best-loved colourway — soft blush pink paired with shimmering champagne leather. Beautiful alone or gifted as a pair.'],
    ['Golden Hour Leather Pouch Set', 'leather', 'gold', 'Champagne Gold', '#C7A253', 149.00, 119.00, '7 x 6 cm', ['7 x 6 cm', '9 x 7 cm'], 4.7, 19, 'New', $img31, [$img31, $img31a], 'Warm champagne-gold pouches with a pearlescent finish — catches the light beautifully, perfect for festive gifting.'],
    ['Storage Envelope Clutch (Large)', 'large', 'pink', 'Dusty Rose', '#C97B86', 249.00, 199.00, '17 x 6 cm', ['17 x 6 cm', '12 x 7 cm'], 4.8, 17, 'New', $img28a, [$img28a], 'A roomy envelope pouch that fits sunglasses, stationery, cables or makeup — our largest silhouette yet, same signature finish.'],
    ['Mauve & Grey Keychain Trio', 'keychain', 'mauve', 'Mauve, Grey & Pink', '#A9707B', 15.00, 12.00, '6.5 x 6 cm', ['6.5 x 6 cm', '9 x 7 cm'], 4.7, 22, 'None', $img30, [$img30], 'Soft scalloped mini pouches in mauve, grey and blush pink — a quieter, everyday-neutral take on our signature keychain pouch.'],
    ['Champagne Shimmer Pouch', 'leather', 'gold', 'Champagne Shimmer', '#D8B978', 149.00, 119.00, '7 x 6 cm', ['7 x 6 cm', '9 x 7 cm'], 4.8, 31, 'None', $img31a, [$img31a], 'A softly shimmering champagne-gold leather pouch — same signature snap closure, dressed up for festive gifting.'],
    ['Everyday Coin Keeper', 'keychain', 'purple', 'Royal Purple', '#6A3FA0', 15.00, 12.00, '6.5 x 6 cm', ['6.5 x 6 cm', '9 x 7 cm'], 4.6, 14, 'None', $img27a, [$img27a], 'A compact everyday pouch for coins, bobby pins or earbuds — clips onto any bag or belt loop with the keyring attached.'],
    ['Stationery & Desk Pouch', 'large', 'navy', 'Deep Navy', '#32465A', 249.00, 199.00, '17 x 6 cm', ['17 x 6 cm', '12 x 7 cm'], 4.7, 11, 'None', $img30a, [$img30a], 'The same roomy envelope silhouette in deep navy — great for pens, chargers or makeup brushes on a desk or in a bag.'],
];
$prodStmt = $pdo->prepare(
    "INSERT INTO products (name, category_id, color, color_label, color_hex, price, bulk_price, size, sizes, rating, reviews_count, badge_tag, image_url, gallery, description)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
$productIds = [];
foreach ($products as $p) {
    [$name, $slug, $color, $colorLabel, $colorHex, $price, $bulk, $size, $sizes, $rating, $reviewsCount, $badge, $image, $gallery, $desc] = $p;
    $prodStmt->execute([
        $name, $catIdBySlug[$slug] ?? null, $color, $colorLabel, $colorHex,
        $price, $bulk, $size, json_encode($sizes), $rating, $reviewsCount, $badge, $image, json_encode($gallery), $desc,
    ]);
    $productIds[$name] = (int) $pdo->lastInsertId();
}

// Loved by You (featured products) — same four as the demo's defaultContent()
$pdo->exec("DELETE FROM featured_products");
$featured = [
    'Royal Charm Keychain Trio' => 1,
    'Dusk Rose Leather Pouch' => 2,
    'Ocean Bloom Keychain Pouch' => 3,
    'Storage Envelope Clutch (Large)' => 4,
];
$featStmt = $pdo->prepare("INSERT INTO featured_products (product_id, priority, is_enabled) VALUES (?, ?, 1)");
foreach ($featured as $name => $priority) {
    if (isset($productIds[$name])) {
        $featStmt->execute([$productIds[$name], $priority]);
    }
}

// See Them in Action (gallery) — same five images/captions as the demo
$pdo->exec("DELETE FROM gallery_items");
$gallery = [
    ['/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM.jpeg', 'Designed for Everyday Carry', 'Roomy enough for stationery, glasses or cables.', 1],
    ['/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (3).jpeg', 'Waterproof. Wipeable. Reliable.', 'Keeps your valuables protected, rain or shine.', 2],
    ['/images/products/WhatsApp Image 2026-10-08 at 11.01.29 PM.jpeg', 'One Pouch, Endless Uses', 'Jewellery today, earbuds tomorrow, medicines on a trip.', 3],
    ['/images/products/WhatsApp Image 2026-10-08 at 11.01.28 PM (2).jpeg', 'Slips Right Into Any Bag', 'Light enough to carry daily without adding bulk.', 4],
    ['/images/products/WhatsApp Image 2026-10-08 at 11.01.31 PM.jpeg', 'Gift-Ready, Straight Out the Box', "No extra wrapping needed — it already looks the part.", 5],
];
$galStmt = $pdo->prepare("INSERT INTO gallery_items (image_url, title, subtitle, priority) VALUES (?, ?, ?, ?)");
foreach ($gallery as $g) {
    $galStmt->execute($g);
}

// Customer Love (testimonials) — same three as the demo
$pdo->exec("DELETE FROM testimonials");
$testimonials = [
    ['Ananya Sharma', 'AS', 5, 'Royal Charm Keychain Trio', "These are so much prettier in person! I got the purple one on my keychain and it still looks brand new after two months of daily use.", 1],
    ['Simran Kaur', 'SK', 5, 'Storage Envelope Clutch', "I run a small jewellery page and ordered these in bulk for packaging — customers kept asking where the pouch was from!", 2],
    ['Kavita Reddy', 'KR', 4, 'Classic Leather Pouch Collection', "Lovely little pouches, use the navy one for earphones in my bag. Quality feels genuinely premium for the price.", 3],
];
$tStmt = $pdo->prepare("INSERT INTO testimonials (customer_name, initials, rating, product_name, review_text, priority) VALUES (?, ?, ?, ?, ?, ?)");
foreach ($testimonials as $t) {
    $tStmt->execute($t);
}

echo "Seed complete (real demo data). Admin login: admin@oneaboveall.com / ChangeMe123!\n";
