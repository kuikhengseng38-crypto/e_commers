<?php
require_once 'config/config.php';

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$alerts = [];
$searchQuery = trim((string)($_GET['q'] ?? ''));
$searchQuery = preg_replace('/\s+/', ' ', $searchQuery);
$sortOption = (string)($_GET['sort'] ?? 'newest');
$stockFilter = (string)($_GET['stock'] ?? 'all');
$userId = $_SESSION['user_id'] ?? null;

$allowedSortOptions = ['newest', 'price_low', 'price_high', 'name_az'];
if (!in_array($sortOption, $allowedSortOptions, true)) {
    $sortOption = 'newest';
}

$allowedStockFilters = ['all', 'in_stock', 'out_of_stock'];
if (!in_array($stockFilter, $allowedStockFilters, true)) {
    $stockFilter = 'all';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $alerts[] = ['type' => 'danger', 'text' => 'Invalid request. Please refresh and try again.'];
    } elseif (in_array($action, ['add_to_cart', 'buy_now'], true)) {
        if ($userId === null) {
            $returnUrl = 'index.php#products';
            header('Location: member_login.php?redirect=' . urlencode($returnUrl));
            exit;
        } else {
            $productId = $_POST['product_id'] ?? '';
            $quantityInput = (int)($_POST['quantity'] ?? 1);
            $quantity = max(1, $quantityInput);

            try {
                $productStmt = $pdo->prepare("SELECT ProductId, ProductName, StockQuantity FROM Products WHERE ProductId = :product_id LIMIT 1");
                $productStmt->execute([':product_id' => $productId]);
                $product = $productStmt->fetch(PDO::FETCH_ASSOC);

                if (!$product) {
                    $alerts[] = ['type' => 'danger', 'text' => 'Product not found.'];
                } elseif ((int)$product['StockQuantity'] <= 0) {
                    $alerts[] = ['type' => 'warning', 'text' => 'This product is out of stock.'];
                } else {
                    $cartCheckStmt = $pdo->prepare("SELECT CartId, Quantity FROM Carts WHERE UserId = :user_id AND ProductId = :product_id LIMIT 1");
                    $cartCheckStmt->execute([
                        ':user_id' => $userId,
                        ':product_id' => $productId,
                    ]);
                    $existing = $cartCheckStmt->fetch(PDO::FETCH_ASSOC);

                    $currentQty = $existing ? (int)$existing['Quantity'] : 0;
                    $newQty = $currentQty + $quantity;
                    $stockQty = (int)$product['StockQuantity'];

                    if ($newQty > $stockQty) {
                        $alerts[] = ['type' => 'warning', 'text' => 'Not enough stock. Available quantity: ' . $stockQty . '.'];
                    } else {
                        if ($existing) {
                            $updateCartStmt = $pdo->prepare("UPDATE Carts SET Quantity = :quantity WHERE CartId = :cart_id");
                            $updateCartStmt->execute([
                                ':quantity' => $newQty,
                                ':cart_id' => $existing['CartId'],
                            ]);
                        } else {
                            $insertCartStmt = $pdo->prepare("INSERT INTO Carts (CartId, UserId, ProductId, Quantity) VALUES (UUID(), :user_id, :product_id, :quantity)");
                            $insertCartStmt->execute([
                                ':user_id' => $userId,
                                ':product_id' => $productId,
                                ':quantity' => $quantity,
                            ]);
                        }

                        if ($action === 'buy_now') {
                            header('Location: checkout.php');
                        } else {
                            $_SESSION['cart_flash'] = ['type' => 'success', 'text' => $product['ProductName'] . ' added to your cart.'];
                            header('Location: cart.php');
                        }
                        exit;
                    }
                }
            } catch (Exception $e) {
                $alerts[] = ['type' => 'danger', 'text' => 'Failed to update cart: ' . $e->getMessage()];
            }
        }
    }
}

$hasCategoryTable = false;
$hasProductImagesTable = false;

try {
    $tableCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND LOWER(table_name) = 'category'");
    $tableCheckStmt->execute();
    $hasCategoryTable = (bool)$tableCheckStmt->fetchColumn();
} catch (Exception $e) {
    $hasCategoryTable = false;
}

try {
    $tableCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND LOWER(table_name) = 'productimages'");
    $tableCheckStmt->execute();
    $hasProductImagesTable = (bool)$tableCheckStmt->fetchColumn();
} catch (Exception $e) {
    $hasProductImagesTable = false;
}

$selectFields = [
    'p.ProductId',
    'p.ProductName',
    'p.Description',
    'p.Price',
    'p.StockQuantity',
];

$fromClause = ' FROM Products p';

if ($hasCategoryTable) {
    $selectFields[] = 'c.CategoryName';
    $fromClause .= ' LEFT JOIN category c ON c.CategoryId = p.CategoryId';
} else {
    $selectFields[] = "'' AS CategoryName";
}

if ($hasProductImagesTable) {
    $selectFields[] = '(SELECT pi.ImageUrl FROM ProductImages pi WHERE pi.ProductId = p.ProductId ORDER BY pi.IsPrimary DESC, pi.ImageId ASC LIMIT 1) AS ProductImageUrl';
} else {
    $selectFields[] = "'' AS ProductImageUrl";
}

$productSQL = 'SELECT ' . implode(', ', $selectFields) . $fromClause;

$productParams = [];
$whereClauses = [];

if ($searchQuery !== '') {
    $terms = preg_split('/\s+/', $searchQuery);
    $searchClauses = [];

    foreach ($terms as $index => $term) {
        if ($term === '') {
            continue;
        }

        $nameParam = ':q_name_' . $index;
        $descParam = ':q_desc_' . $index;
        $termClause = "(p.ProductName LIKE {$nameParam} OR p.Description LIKE {$descParam}";
        $productParams[$nameParam] = '%' . $term . '%';
        $productParams[$descParam] = '%' . $term . '%';

        if ($hasCategoryTable) {
            $catParam = ':q_cat_' . $index;
            $termClause .= " OR c.CategoryName LIKE {$catParam}";
            $productParams[$catParam] = '%' . $term . '%';
        }

        $termClause .= ")";
        $searchClauses[] = $termClause;
    }

    if (!empty($searchClauses)) {
        $whereClauses[] = implode(' AND ', $searchClauses);
    }
}

if ($stockFilter === 'in_stock') {
    $whereClauses[] = 'p.StockQuantity > 0';
} elseif ($stockFilter === 'out_of_stock') {
    $whereClauses[] = 'p.StockQuantity <= 0';
}

if (!empty($whereClauses)) {
    $productSQL .= ' WHERE ' . implode(' AND ', $whereClauses);
}

$orderByClause = 'p.CreateDate DESC';
if ($sortOption === 'price_low') {
    $orderByClause = 'p.Price ASC, p.CreateDate DESC';
} elseif ($sortOption === 'price_high') {
    $orderByClause = 'p.Price DESC, p.CreateDate DESC';
} elseif ($sortOption === 'name_az') {
    $orderByClause = 'p.ProductName ASC';
}

$productSQL .= " ORDER BY {$orderByClause}";
$productStmt = $pdo->prepare($productSQL);
foreach ($productParams as $key => $value) {
    $productStmt->bindValue($key, $value, PDO::PARAM_STR);
}
$productStmt->execute();
$products = $productStmt->fetchAll(PDO::FETCH_ASSOC);

$cartSummary = ['items' => 0, 'total' => 0.00];
if ($userId !== null) {
    $cartSummaryStmt = $pdo->prepare("SELECT COALESCE(SUM(c.Quantity), 0) AS total_items,
                                             COALESCE(SUM(c.Quantity * p.Price), 0) AS total_amount
                                      FROM Carts c
                                      JOIN Products p ON c.ProductId = p.ProductId
                                      WHERE c.UserId = :user_id");
    $cartSummaryStmt->execute([':user_id' => $userId]);
    $cartData = $cartSummaryStmt->fetch(PDO::FETCH_ASSOC);

    if ($cartData) {
        $cartSummary['items'] = (int)$cartData['total_items'];
        $cartSummary['total'] = (float)$cartData['total_amount'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BM Commerce | Home</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&family=Space+Grotesk:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <style>
        body { font-family: 'Outfit', sans-serif; background: #f8fbf9; color: #1b2530; }

        /* ── Hero ── */
        .hero {
            background:
                radial-gradient(circle at 8% 30%, rgba(15,143,111,.22), transparent 42%),
                radial-gradient(circle at 92% 70%, rgba(39,124,198,.18), transparent 36%),
                linear-gradient(135deg, #f0faf5, #e6f4ff);
            padding: 90px 0 80px;
        }
        .hero-pill {
            display: inline-block;
            background: rgba(15,143,111,.12);
            color: #0b6f56;
            border: 1px solid rgba(15,143,111,.25);
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 600;
            letter-spacing: .07em;
            text-transform: uppercase;
            padding: 6px 14px;
            margin-bottom: 18px;
        }
        .hero h1 {
            font-family: 'Space Grotesk', sans-serif;
            font-size: clamp(2.4rem, 5vw, 3.6rem);
            font-weight: 800;
            line-height: 1.06;
            letter-spacing: -.025em;
            max-width: 14ch;
        }
        .hero h1 span { color: #0f8f6f; }
        .hero p.lead { max-width: 42ch; opacity: .82; font-size: 1.05rem; line-height: 1.6; }
        .hero-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 6px;
        }
        .hero-badge-item {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 7px 12px;
            border: 1px solid rgba(15,143,111,.24);
            background: rgba(255,255,255,.7);
            color: #1f4e41;
            font-size: 12px;
            font-weight: 600;
        }
        .btn-primary-custom {
            background: linear-gradient(135deg,#0f8f6f,#0b6f56);
            border: none;
            border-radius: 12px;
            color: #fff;
            font-weight: 700;
            padding: 13px 28px;
            font-size: 15px;
            transition: transform .15s ease, box-shadow .15s ease;
        }
        .btn-primary-custom:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(11,111,86,.30);
            color: #fff;
        }
        .btn-outline-custom {
            border: 1.5px solid rgba(27,37,48,.22);
            border-radius: 12px;
            color: #1b2530;
            font-weight: 600;
            padding: 12px 28px;
            font-size: 15px;
            background: rgba(255,255,255,.7);
            transition: border-color .15s ease, background .15s ease;
        }
        .btn-outline-custom:hover {
            border-color: #0f8f6f;
            color: #0b6f56;
            background: rgba(15,143,111,.06);
        }
        .hero-img-wrap {
            position: relative;
        }
        .hero-img-wrap::before {
            content: '';
            position: absolute;
            inset: -16px;
            border-radius: 28px;
            background: rgba(15,143,111,.10);
            transform: rotate(-2deg);
            z-index: 0;
        }
        .hero-img-wrap img { position: relative; z-index: 1; border-radius: 22px; }
        .hero-stage {
            min-height: 380px;
            display: grid;
            place-items: center;
            position: relative;
            isolation: isolate;
        }
        .hero-stage-card {
            width: min(360px, 88%);
            border-radius: 22px;
            border: 1px solid rgba(15,143,111,.22);
            background: rgba(255,255,255,.82);
            box-shadow: 0 24px 46px rgba(12, 61, 47, 0.16);
            backdrop-filter: blur(10px);
            padding: 22px;
            position: relative;
            z-index: 2;
        }
        .hero-stage-price {
            font-family: 'Space Grotesk', sans-serif;
            font-size: 2rem;
            font-weight: 700;
            color: #0b6f56;
            line-height: 1;
        }
        .hero-stage-list {
            margin: 14px 0 0;
            padding: 0;
            list-style: none;
            display: grid;
            gap: 8px;
            font-size: 13px;
            color: #2f5b4f;
        }
        .hero-stage-list li {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .hero-orb {
            position: absolute;
            border-radius: 999px;
            filter: blur(2px);
            pointer-events: none;
            z-index: 1;
            animation: floaty 6.2s ease-in-out infinite;
        }
        .hero-orb.one {
            width: 100px;
            height: 100px;
            right: 8%;
            top: 8%;
            background: radial-gradient(circle at 30% 30%, rgba(255,255,255,.9), rgba(15,143,111,.35));
        }
        .hero-orb.two {
            width: 72px;
            height: 72px;
            left: 6%;
            bottom: 18%;
            background: radial-gradient(circle at 30% 30%, rgba(255,255,255,.8), rgba(39,124,198,.35));
            animation-delay: -2.8s;
        }
        @keyframes floaty {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-12px); }
        }

        /* ── Stats strip ── */
        .stats-strip {
            background: #fff;
            border-top: 1px solid #e2ede9;
            border-bottom: 1px solid #e2ede9;
        }
        .stat-item { padding: 22px 0; }
        .stat-item .num {
            font-family: 'Space Grotesk', sans-serif;
            font-size: 1.75rem;
            font-weight: 700;
            color: #0f8f6f;
            line-height: 1;
        }
        .stat-item .lbl { font-size: 13px; color: #6b7c8d; margin-top: 4px; }

        /* ── Section headings ── */
        .section-label {
            display: inline-block;
            background: rgba(15,143,111,.1);
            color: #0b6f56;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            padding: 5px 12px;
            margin-bottom: 10px;
        }
        .section-title {
            font-family: 'Space Grotesk', sans-serif;
            font-size: clamp(1.6rem, 3vw, 2.2rem);
            font-weight: 700;
            letter-spacing: -.018em;
            line-height: 1.1;
        }

        /* ── Feature cards ── */
        .feature-card {
            background: #fff;
            border: 1px solid #e2ede9;
            border-radius: 18px;
            padding: 28px 24px;
            height: 100%;
            transition: box-shadow .2s ease, transform .2s ease;
        }
        .feature-card:hover { box-shadow: 0 12px 32px rgba(10,36,60,.09); transform: translateY(-3px); }
        .feature-icon {
            width: 50px; height: 50px;
            border-radius: 14px;
            background: rgba(15,143,111,.12);
            display: flex; align-items: center; justify-content: center;
            font-size: 22px;
            color: #0f8f6f;
            margin-bottom: 16px;
        }
        .feature-card h5 {
            font-weight: 700;
            font-size: 1.05rem;
            margin-bottom: 8px;
        }
        .feature-card p { font-size: 14px; color: #6b7c8d; margin: 0; line-height: 1.55; }

        /* ── Category cards ── */
        .category-card {
            border-radius: 18px;
            overflow: hidden;
            position: relative;
            height: 180px;
            background: linear-gradient(135deg, #e3f5ef, #d4ede5);
            cursor: pointer;
            transition: transform .2s ease, box-shadow .2s ease;
            display: flex; align-items: flex-end;
        }
        .category-card:hover { transform: translateY(-4px); box-shadow: 0 14px 28px rgba(10,36,60,.12); }
        .category-card .cc-inner {
            padding: 18px 20px;
            background: linear-gradient(to top, rgba(11,111,86,.5), transparent);
            width: 100%;
        }
        .category-card .cc-inner strong { color: #fff; font-size: 1rem; font-weight: 700; display: block; }
        .category-card .cc-inner span { color: rgba(255,255,255,.8); font-size: 13px; }
        .category-card .cc-emoji {
            position: absolute;
            top: 16px; right: 20px;
            font-size: 2.4rem;
            opacity: .75;
        }

        /* ── CTA banner ── */
        .cta-banner {
            background: linear-gradient(135deg, #0f8f6f, #0b6f56);
            border-radius: 24px;
            padding: 52px 48px;
            color: #fff;
            position: relative;
            overflow: hidden;
        }
        .cta-banner::before {
            content: '';
            position: absolute;
            width: 280px; height: 280px;
            border-radius: 50%;
            background: rgba(255,255,255,.06);
            top: -80px; right: -60px;
        }
        .cta-banner::after {
            content: '';
            position: absolute;
            width: 180px; height: 180px;
            border-radius: 50%;
            background: rgba(255,255,255,.05);
            bottom: -60px; left: 30px;
        }
        .cta-banner h2 { font-family:'Space Grotesk',sans-serif; font-weight:800; font-size: clamp(1.6rem,3vw,2.2rem); letter-spacing:-.02em; margin-bottom:10px; }
        .cta-banner p { opacity:.88; font-size:15px; max-width:44ch; margin-bottom:0; }
        .btn-cta-white {
            background: #fff;
            color: #0b6f56;
            border: none;
            border-radius: 12px;
            font-weight: 700;
            padding: 13px 28px;
            font-size: 15px;
            transition: transform .15s ease, box-shadow .15s ease;
            white-space: nowrap;
        }
        .btn-cta-white:hover { transform: translateY(-2px); box-shadow: 0 8px 18px rgba(0,0,0,.18); color: #0b6f56; }

        /* ── Footer ── */
        footer { background: #1b2530; color: rgba(255,255,255,.7); font-size: 14px; }
        footer a { color: rgba(255,255,255,.6); text-decoration: none; }
        footer a:hover { color: #fff; }
        .footer-brand { font-family: 'Space Grotesk',sans-serif; font-weight: 700; font-size: 1.2rem; color: #fff; }
        .footer-divider { border-color: rgba(255,255,255,.1); }

        /* -- Cart + products -- */
        .cart-summary-card {
            border: 1px solid #dceee6;
            border-radius: 18px;
            background: linear-gradient(140deg, #ffffff 0%, #f5fbf8 100%);
            box-shadow: 0 12px 28px rgba(10, 36, 60, 0.06);
        }
        .cart-summary-num {
            font-family: 'Space Grotesk', sans-serif;
            font-size: 1.75rem;
            font-weight: 700;
            color: #0f8f6f;
            line-height: 1;
        }
        .product-card {
            border: 1px solid #e2ede9;
            border-radius: 16px;
            background: #fff;
            overflow: hidden;
            box-shadow: 0 8px 20px rgba(10, 36, 60, 0.06);
            height: 100%;
            display: flex;
            flex-direction: column;
            transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
        }
        .product-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 18px 34px rgba(10, 36, 60, 0.12);
            border-color: #cfe6de;
        }
        .product-card::after {
            content: '';
            position: absolute;
            top: 0;
            left: -120%;
            width: 40%;
            height: 100%;
            background: linear-gradient(110deg, transparent, rgba(255,255,255,.36), transparent);
            transform: skewX(-14deg);
            transition: left .55s ease;
            pointer-events: none;
        }
        .product-card:hover::after {
            left: 130%;
        }
        .product-card-top {
            background: linear-gradient(135deg, #eef8f4, #e8f3ff);
            min-height: 105px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.9rem;
            position: relative;
        }
        .product-media {
            width: 100%;
            height: 155px;
            object-fit: cover;
            display: block;
            transition: transform .45s ease;
        }
        .product-image-trigger:hover .product-media {
            transform: scale(1.06);
        }
        .product-image-trigger {
            width: 100%;
            border: none;
            background: transparent;
            padding: 0;
            cursor: zoom-in;
        }
        .product-emoji-placeholder {
            width: 100%;
            min-height: 105px;
            border: none;
            background: transparent;
            font-size: 1.9rem;
            cursor: default;
        }
        .product-filter-card {
            border: 1px solid #dceee6;
            border-radius: 16px;
            background: #fff;
            padding: 14px;
            margin-bottom: 18px;
            box-shadow: 0 10px 22px rgba(10, 36, 60, 0.04);
        }
        .product-filter-label {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .05em;
            text-transform: uppercase;
            color: #5b6e7f;
            margin-bottom: 6px;
            display: inline-block;
        }
        .filter-chip {
            display: inline-flex;
            align-items: center;
            border: 1px solid #d7e9e2;
            border-radius: 999px;
            padding: 6px 12px;
            font-size: 12px;
            color: #275045;
            background: #f7fcfa;
            margin-right: 8px;
            margin-top: 6px;
        }
        .product-category {
            font-size: 12px;
            color: #3a5f53;
            font-weight: 600;
            background: #eff8f4;
            border: 1px solid #d7ebe4;
            border-radius: 999px;
            padding: 4px 10px;
            display: inline-flex;
            max-width: 100%;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-bottom: 8px;
        }
        .product-card .card-body {
            display: flex;
            flex-direction: column;
        }
        .product-grid > div {
            animation: fadeLift .55s ease both;
        }
        .product-grid > div:nth-child(1) { animation-delay: .03s; }
        .product-grid > div:nth-child(2) { animation-delay: .06s; }
        .product-grid > div:nth-child(3) { animation-delay: .09s; }
        .product-grid > div:nth-child(4) { animation-delay: .12s; }
        .product-grid > div:nth-child(5) { animation-delay: .15s; }
        .product-grid > div:nth-child(6) { animation-delay: .18s; }
        .product-name {
            font-weight: 700;
            margin-bottom: 5px;
            font-size: .98rem;
        }
        .product-desc {
            color: #6b7c8d;
            font-size: 12px;
            line-height: 1.45;
            min-height: 34px;
            margin-bottom: 8px;
        }
        .price-tag {
            font-family: 'Space Grotesk', sans-serif;
            font-weight: 700;
            font-size: 1.08rem;
            color: #0b6f56;
        }
        .product-action-form {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .qty-row {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 12px;
            color: #5f7182;
            font-weight: 600;
        }
        .qty-input {
            max-width: 84px;
            border-radius: 10px;
        }
        .btn-cart-action {
            border-radius: 10px;
            padding: 9px 12px;
            font-size: 13px;
            line-height: 1.2;
        }
        .btn-buy-now {
            border: none;
            border-radius: 10px;
            background: linear-gradient(135deg, #ff8a00, #ff6a00);
            color: #fff;
            font-weight: 700;
            padding: 9px 12px;
            font-size: 13px;
            line-height: 1.2;
            transition: transform .15s ease, box-shadow .15s ease;
        }
        .btn-buy-now:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 18px rgba(255, 122, 0, 0.28);
            color: #fff;
        }
        .btn-buy-now:disabled {
            opacity: .65;
            cursor: not-allowed;
            box-shadow: none;
        }
        .zoom-modal-image {
            width: 100%;
            max-height: 78vh;
            object-fit: contain;
            border-radius: 10px;
        }

        /* ── Signature refresh ── */
        :root {
            --ink-900: #1b2530;
            --mint-500: #0f8f6f;
            --mint-600: #0b6f56;
            --sky-300: #9fd8ff;
            --sun-300: #ffd38a;
            --paper: #f8fbf9;
        }
        body {
            position: relative;
            overflow-x: hidden;
            background:
                radial-gradient(circle at 12% 8%, rgba(159, 216, 255, 0.22), transparent 32%),
                radial-gradient(circle at 88% 12%, rgba(255, 211, 138, 0.25), transparent 34%),
                radial-gradient(circle at 18% 86%, rgba(15, 143, 111, 0.18), transparent 32%),
                var(--paper);
        }
        body::before,
        body::after {
            content: '';
            position: fixed;
            width: 420px;
            height: 420px;
            border-radius: 42% 58% 51% 49% / 36% 34% 66% 64%;
            filter: blur(28px);
            opacity: .3;
            z-index: -1;
            animation: blobFloat 15s ease-in-out infinite;
            pointer-events: none;
        }
        body::before {
            top: -130px;
            right: -120px;
            background: linear-gradient(135deg, rgba(15, 143, 111, .65), rgba(159, 216, 255, .5));
        }
        body::after {
            bottom: -160px;
            left: -140px;
            background: linear-gradient(135deg, rgba(255, 211, 138, .62), rgba(15, 143, 111, .45));
            animation-delay: -6s;
        }
        @keyframes blobFloat {
            0%, 100% { transform: translate3d(0, 0, 0) rotate(0deg) scale(1); }
            33% { transform: translate3d(24px, -18px, 0) rotate(12deg) scale(1.05); }
            66% { transform: translate3d(-20px, 14px, 0) rotate(-10deg) scale(.97); }
        }
        @keyframes fadeLift {
            from { opacity: 0; transform: translateY(16px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .hero,
        .stats-strip,
        #products,
        #features,
        #categories,
        .cta-banner,
        footer {
            animation: fadeLift .75s ease both;
        }
        #products { animation-delay: .05s; }
        #features { animation-delay: .1s; }
        #categories { animation-delay: .15s; }

        .hero {
            position: relative;
            overflow: hidden;
            border-bottom: 1px solid rgba(15, 143, 111, .14);
        }
        .hero::before {
            content: '';
            position: absolute;
            inset: 0;
            background-image:
                linear-gradient(rgba(15, 143, 111, 0.05) 1px, transparent 1px),
                linear-gradient(90deg, rgba(15, 143, 111, 0.05) 1px, transparent 1px);
            background-size: 28px 28px;
            mask-image: radial-gradient(circle at 50% 20%, #000 30%, transparent 78%);
            pointer-events: none;
        }
        .hero-pill {
            background: rgba(255, 255, 255, .7);
            backdrop-filter: blur(8px);
            border-color: rgba(15, 143, 111, .3);
        }
        .hero-img-wrap {
            background: rgba(255, 255, 255, .55);
            border: 1px solid rgba(15, 143, 111, .18);
            border-radius: 30px;
            padding: 28px 10px;
            backdrop-filter: blur(8px);
        }

        .stats-strip {
            background: rgba(255, 255, 255, .84);
            backdrop-filter: blur(8px);
            border-top: 1px solid rgba(15, 143, 111, .14);
            border-bottom: 1px solid rgba(15, 143, 111, .14);
        }
        .deal-ticker-wrap {
            border-top: 1px solid rgba(15, 143, 111, .14);
            border-bottom: 1px solid rgba(15, 143, 111, .14);
            background: linear-gradient(90deg, #effaf6, #edf7ff);
            overflow: hidden;
        }
        .deal-ticker-track {
            display: flex;
            align-items: center;
            gap: 28px;
            white-space: nowrap;
            padding: 11px 0;
            animation: tickerMove 30s linear infinite;
            color: #254f43;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: .02em;
        }
        .deal-ticker-track span {
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }
        @keyframes tickerMove {
            from { transform: translateX(0); }
            to { transform: translateX(-50%); }
        }

        .cart-summary-card,
        .product-filter-card,
        .feature-card,
        .product-card,
        .category-card,
        .cta-banner {
            backdrop-filter: blur(10px);
        }
        .product-filter-card {
            border: 1px solid rgba(15, 143, 111, .16);
            background: rgba(255, 255, 255, .82);
        }
        .product-card {
            background: linear-gradient(180deg, rgba(255, 255, 255, .96), rgba(248, 252, 250, .92));
        }
        .product-card-top {
            background:
                radial-gradient(circle at 18% 18%, rgba(15, 143, 111, .17), transparent 45%),
                radial-gradient(circle at 82% 78%, rgba(159, 216, 255, .26), transparent 42%),
                linear-gradient(135deg, #eef8f4, #e8f3ff);
        }
        .btn-primary-custom,
        .btn-outline-custom,
        .btn-buy-now,
        .btn-cta-white {
            position: relative;
            overflow: hidden;
        }
        .btn-primary-custom::after,
        .btn-buy-now::after,
        .btn-cta-white::after {
            content: '';
            position: absolute;
            top: -120%;
            left: -50%;
            width: 34%;
            height: 280%;
            background: rgba(255, 255, 255, .34);
            transform: rotate(22deg);
            transition: left .45s ease;
            pointer-events: none;
        }
        .btn-primary-custom:hover::after,
        .btn-buy-now:hover::after,
        .btn-cta-white:hover::after {
            left: 125%;
        }

        .feature-card {
            border: 1px solid rgba(15, 143, 111, .16);
            background: linear-gradient(150deg, rgba(255,255,255,.96), rgba(244,251,247,.9));
        }
        .feature-icon {
            background: linear-gradient(135deg, rgba(15,143,111,.2), rgba(159,216,255,.3));
        }
        .category-card {
            border: 1px solid rgba(255, 255, 255, .65);
        }

        footer {
            background:
                radial-gradient(circle at 12% 0%, rgba(67, 139, 118, .24), transparent 42%),
                radial-gradient(circle at 85% 100%, rgba(95, 145, 185, .2), transparent 45%),
                #16212c;
        }

        @media (max-width: 991.98px) {
            .hero { padding: 72px 0 62px; }
            .deal-ticker-track { font-size: 12px; gap: 18px; }
            .cart-summary-card .d-flex.justify-content-md-end {
                justify-content: flex-start !important;
            }
            .hero-stage { min-height: 290px; }
            .hero-stage-card { width: min(320px, 90%); }
            .product-media { height: 165px; }
        }
        @media (max-width: 575.98px) {
            .hero-pill { font-size: 11px; }
            .cta-banner { padding: 36px 24px; }
            .product-card .card-body { padding: 14px !important; }
            .qty-row { justify-content: space-between; }
            .qty-input { max-width: 110px; }
            .hero-badges { gap: 7px; }
            .hero-badge-item { font-size: 11px; padding: 6px 10px; }
        }

        .scroll-top-btn {
            position: fixed;
            right: 18px;
            bottom: 20px;
            width: 44px;
            height: 44px;
            border: none;
            border-radius: 50%;
            background: linear-gradient(135deg, #0f8f6f, #0b6f56);
            color: #fff;
            box-shadow: 0 12px 24px rgba(11, 78, 61, .32);
            z-index: 1040;
            opacity: 0;
            transform: translateY(10px);
            pointer-events: none;
            transition: opacity .2s ease, transform .2s ease;
        }
        .scroll-top-btn.show {
            opacity: 1;
            transform: translateY(0);
            pointer-events: auto;
        }
    </style>
</head>
<body>
<?php include 'layout/nav.php'; ?>

<!-- ════════════════════ HERO ════════════════════ -->
<section class="hero">
    <div class="container">
        <div class="row align-items-center g-5">
            <div class="col-lg-6">
                <span class="hero-pill">✦ New arrivals every week</span>
                <h1>Shop the things you <span>love,</span> delivered fast.</h1>
                <p class="lead mt-3 mb-4">Discover thousands of products at unbeatable prices. Free shipping on orders over RM 50.</p>
                <div class="d-flex flex-wrap gap-3">
                    <a href="#categories" class="btn btn-primary-custom">
                        <i class="fas fa-shopping-bag me-2"></i>Shop Now
                    </a>
                    <a href="#features" class="btn btn-outline-custom">Learn More</a>
                </div>
                <div class="hero-badges mt-4">
                    <span class="hero-badge-item"><i class="fas fa-check-circle"></i> Trusted Sellers</span>
                    <span class="hero-badge-item"><i class="fas fa-award"></i> Quality Guaranteed</span>
                    <span class="hero-badge-item"><i class="fas fa-clock"></i> Fast Dispatch</span>
                </div>
            </div>
            <div class="col-lg-6 d-none d-lg-block">
                <div class="hero-img-wrap text-center">
                    <div class="hero-stage">
                        <span class="hero-orb one"></span>
                        <span class="hero-orb two"></span>
                        <div class="hero-stage-card text-start">
                            <div class="d-flex align-items-center justify-content-between mb-3">
                                <strong style="font-size:1rem;color:#1f4e41;">Top Picks Bundle</strong>
                                <span class="badge text-bg-success">Today</span>
                            </div>
                            <div class="hero-stage-price">RM 39.90</div>
                            <small class="text-secondary">Limited stock offer with free shipping</small>
                            <ul class="hero-stage-list">
                                <li><i class="fas fa-circle-check text-success"></i> 3 curated items included</li>
                                <li><i class="fas fa-circle-check text-success"></i> Ships within 24 hours</li>
                                <li><i class="fas fa-circle-check text-success"></i> 7-day easy return</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ════════════════════ STATS ════════════════════ -->
<div class="stats-strip">
    <div class="container">
        <div class="row text-center g-0">
            <div class="col-6 col-md-3 stat-item border-end">
                <div class="num">10K+</div>
                <div class="lbl">Products</div>
            </div>
            <div class="col-6 col-md-3 stat-item border-end">
                <div class="num">50K+</div>
                <div class="lbl">Happy Customers</div>
            </div>
            <div class="col-6 col-md-3 stat-item border-end">
                <div class="num">99%</div>
                <div class="lbl">Satisfaction Rate</div>
            </div>
            <div class="col-6 col-md-3 stat-item">
                <div class="num">24/7</div>
                <div class="lbl">Customer Support</div>
            </div>
        </div>
    </div>
</div>

<div class="deal-ticker-wrap">
    <div class="deal-ticker-track">
        <span><i class="fas fa-bolt"></i> Flash Sale: up to 40% off selected items</span>
        <span><i class="fas fa-truck"></i> Free shipping above RM 50</span>
        <span><i class="fas fa-shield-alt"></i> 100% secure checkout</span>
        <span><i class="fas fa-gift"></i> New member coupon: WELCOME10</span>
        <span><i class="fas fa-star"></i> Top rated picks updated daily</span>
        <span><i class="fas fa-bolt"></i> Flash Sale: up to 40% off selected items</span>
        <span><i class="fas fa-truck"></i> Free shipping above RM 50</span>
        <span><i class="fas fa-shield-alt"></i> 100% secure checkout</span>
        <span><i class="fas fa-gift"></i> New member coupon: WELCOME10</span>
        <span><i class="fas fa-star"></i> Top rated picks updated daily</span>
    </div>
</div>

<!-- ════════════════════ PRODUCTS + CART ════════════════════ -->
<section class="py-5" id="products">
    <div class="container py-2">
        <?php if (!empty($alerts)): ?>
            <div class="mb-4">
                <?php foreach ($alerts as $alert): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($alert['type']); ?> mb-2" role="alert">
                        <?php echo htmlspecialchars($alert['text']); ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="cart-summary-card p-4 mb-4" id="cart-summary">
            <div class="row align-items-center g-3">
                <div class="col-md-7">
                    <span class="section-label">Your cart</span>
                    <h3 class="section-title mt-1 mb-2" style="font-size:1.6rem;">Keep shopping, your cart updates instantly</h3>
                    <p class="mb-0 text-secondary" style="font-size:14px;">
                        <?php if ($userId !== null): ?>
                            Add products from this page and we will save them to your account cart.
                        <?php else: ?>
                            Login to start adding items to your cart.
                        <?php endif; ?>
                    </p>
                </div>
                <div class="col-md-5">
                    <div class="d-flex justify-content-md-end gap-4 text-center text-md-start">
                        <div>
                            <div class="cart-summary-num"><?php echo $cartSummary['items']; ?></div>
                            <div class="text-muted" style="font-size:13px;">Items in cart</div>
                        </div>
                        <div>
                            <div class="cart-summary-num">RM <?php echo number_format($cartSummary['total'], 2); ?></div>
                            <div class="text-muted" style="font-size:13px;">Cart total</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
            <div>
                <span class="section-label">Products</span>
                <h2 class="section-title mt-1 mb-0">Find your next favorite item</h2>
            </div>
            <?php if ($searchQuery !== ''): ?>
                <span class="badge text-bg-light border">Search: <?php echo htmlspecialchars($searchQuery); ?></span>
            <?php endif; ?>
        </div>

        <div class="product-filter-card">
            <form class="row g-2 align-items-end" action="index.php#products" method="get" role="search">
                <div class="col-12 col-lg-5">
                    <label class="product-filter-label" for="search-products">Search products</label>
                    <input
                        id="search-products"
                        type="search"
                        name="q"
                        class="form-control"
                        placeholder="Search by product name, description, or category"
                        value="<?php echo htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8'); ?>"
                        aria-label="Search products"
                    >
                </div>
                <div class="col-6 col-md-4 col-lg-3">
                    <label class="product-filter-label" for="sort-products">Sort by</label>
                    <select id="sort-products" name="sort" class="form-select">
                        <option value="newest" <?php echo $sortOption === 'newest' ? 'selected' : ''; ?>>Newest</option>
                        <option value="price_low" <?php echo $sortOption === 'price_low' ? 'selected' : ''; ?>>Price: Low to High</option>
                        <option value="price_high" <?php echo $sortOption === 'price_high' ? 'selected' : ''; ?>>Price: High to Low</option>
                        <option value="name_az" <?php echo $sortOption === 'name_az' ? 'selected' : ''; ?>>Name: A to Z</option>
                    </select>
                </div>
                <div class="col-6 col-md-4 col-lg-2">
                    <label class="product-filter-label" for="stock-products">Stock</label>
                    <select id="stock-products" name="stock" class="form-select">
                        <option value="all" <?php echo $stockFilter === 'all' ? 'selected' : ''; ?>>All</option>
                        <option value="in_stock" <?php echo $stockFilter === 'in_stock' ? 'selected' : ''; ?>>In stock</option>
                        <option value="out_of_stock" <?php echo $stockFilter === 'out_of_stock' ? 'selected' : ''; ?>>Out of stock</option>
                    </select>
                </div>
                <div class="col-12 col-md-4 col-lg-2 d-flex gap-2">
                    <button class="btn btn-primary-custom flex-grow-1" type="submit">Apply</button>
                    <?php if ($searchQuery !== '' || $sortOption !== 'newest' || $stockFilter !== 'all'): ?>
                        <a class="btn btn-outline-secondary" href="index.php#products">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="mt-2">
                <small class="text-muted"><?php echo count($products); ?> result(s) shown</small>
                <?php if ($sortOption !== 'newest'): ?>
                    <span class="filter-chip">Sort: <?php echo htmlspecialchars(str_replace('_', ' ', $sortOption)); ?></span>
                <?php endif; ?>
                <?php if ($stockFilter !== 'all'): ?>
                    <span class="filter-chip">Stock: <?php echo $stockFilter === 'in_stock' ? 'In stock' : 'Out of stock'; ?></span>
                <?php endif; ?>
            </div>
        </div>

        <div class="row g-4 product-grid">
            <?php if (empty($products)): ?>
                <div class="col-12">
                    <div class="alert alert-warning mb-0">No products found<?php echo $searchQuery !== '' ? ' for "' . htmlspecialchars($searchQuery) . '"' : ''; ?>.</div>
                </div>
            <?php else: ?>
                <?php foreach ($products as $product): ?>
                    <div class="col-sm-6 col-lg-4 col-xl-3">
                        <div class="product-card">
                            <div class="product-card-top">
                                <?php if (!empty($product['ProductImageUrl'])): ?>
                                    <button
                                        type="button"
                                        class="product-image-trigger"
                                        data-bs-toggle="modal"
                                        data-bs-target="#imageZoomModal"
                                        data-image-src="<?php echo htmlspecialchars($product['ProductImageUrl'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-image-title="<?php echo htmlspecialchars($product['ProductName'], ENT_QUOTES, 'UTF-8'); ?>"
                                    >
                                        <img src="<?php echo htmlspecialchars($product['ProductImageUrl']); ?>" alt="<?php echo htmlspecialchars($product['ProductName']); ?>" class="product-media">
                                    </button>
                                <?php else: ?>
                                    <div class="product-emoji-placeholder">📦</div>
                                <?php endif; ?>
                            </div>
                            <div class="card-body p-3">
                                <?php if (!empty($product['CategoryName'])): ?>
                                    <span class="product-category"><?php echo htmlspecialchars($product['CategoryName']); ?></span>
                                <?php endif; ?>
                                <div class="product-name"><?php echo htmlspecialchars($product['ProductName']); ?></div>
                                <div class="product-desc"><?php echo htmlspecialchars($product['Description'] ?? ''); ?></div>

                                <div class="d-flex justify-content-between align-items-center mt-auto mb-3">
                                    <span class="price-tag">RM <?php echo number_format((float)$product['Price'], 2); ?></span>
                                    <?php if ((int)$product['StockQuantity'] > 0): ?>
                                        <span class="badge text-bg-success">Stock: <?php echo (int)$product['StockQuantity']; ?></span>
                                    <?php else: ?>
                                        <span class="badge text-bg-danger">Out of stock</span>
                                    <?php endif; ?>
                                </div>

                                <div class="d-grid gap-2 mb-2">
                                    <a href="product_details.php?id=<?php echo urlencode($product['ProductId']); ?>" class="btn btn-outline-custom">
                                        <i class="fas fa-eye me-2"></i>View Details
                                    </a>
                                </div>

                                <form method="post" action="index.php<?php echo $searchQuery !== '' ? '?q=' . urlencode($searchQuery) : ''; ?>" class="product-action-form">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                    <input type="hidden" name="product_id" value="<?php echo htmlspecialchars($product['ProductId']); ?>">

                                    <div class="qty-row">
                                        <span>Qty</span>
                                        <input
                                            type="number"
                                            name="quantity"
                                            class="form-control qty-input"
                                            min="1"
                                            max="<?php echo max(1, (int)$product['StockQuantity']); ?>"
                                            value="1"
                                            <?php echo (int)$product['StockQuantity'] <= 0 ? 'disabled' : ''; ?>
                                        >
                                    </div>

                                    <div class="d-grid gap-2">
                                        <button class="btn btn-primary-custom btn-cart-action" type="submit" name="action" value="add_to_cart" <?php echo (int)$product['StockQuantity'] <= 0 ? 'disabled' : ''; ?>>
                                            <i class="fas fa-shopping-cart me-1"></i>Add to Cart
                                        </button>
                                        <button class="btn btn-buy-now" type="submit" name="action" value="buy_now" <?php echo (int)$product['StockQuantity'] <= 0 ? 'disabled' : ''; ?>>
                                            <i class="fas fa-bolt me-1"></i>Buy Now
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<div class="modal fade" id="imageZoomModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content bg-dark border-0">
            <div class="modal-header border-0">
                <h6 class="modal-title text-white" id="zoomImageTitle">Image Preview</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body pt-0 text-center">
                <img src="" alt="Zoomed product image" id="zoomImageEl" class="zoom-modal-image">
            </div>
        </div>
    </div>
</div>

<!-- ════════════════════ FEATURES ════════════════════ -->
<section class="py-5 mt-2" id="features">
    <div class="container py-3">
        <div class="text-center mb-5">
            <span class="section-label">Why choose us</span>
            <h2 class="section-title mt-1">Shopping made <em>effortless</em></h2>
        </div>
        <div class="row g-4">
            <div class="col-sm-6 col-lg-3">
                <div class="feature-card">
                    <div class="feature-icon"><i class="fas fa-shipping-fast"></i></div>
                    <h5>Free Shipping</h5>
                    <p>Orders above RM 50 ship completely free to your doorstep.</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="feature-card">
                    <div class="feature-icon"><i class="fas fa-shield-alt"></i></div>
                    <h5>Secure Payments</h5>
                    <p>Your data and transactions are protected end-to-end.</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="feature-card">
                    <div class="feature-icon"><i class="fas fa-undo-alt"></i></div>
                    <h5>Easy Returns</h5>
                    <p>Changed your mind? Return within 30 days, no questions asked.</p>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="feature-card">
                    <div class="feature-icon"><i class="fas fa-headset"></i></div>
                    <h5>24/7 Support</h5>
                    <p>Our team is always here to help you with any query.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ════════════════════ CATEGORIES ════════════════════ -->
<section class="py-5 bg-white" id="categories">
    <div class="container py-3">
        <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
            <div>
                <span class="section-label">Browse</span>
                <h2 class="section-title mt-1 mb-0">Shop by category</h2>
            </div>
            <a href="#" class="text-decoration-none text-success fw-semibold" style="font-size:14px;">View all <i class="fas fa-arrow-right ms-1"></i></a>
        </div>
        <div class="row g-3">
            <div class="col-6 col-md-4 col-lg-2">
                <div class="category-card" style="background:linear-gradient(135deg,#fef3e2,#fde8c8);">
                    <span class="cc-emoji">👗</span>
                    <div class="cc-inner" style="background:linear-gradient(to top,rgba(180,90,10,.5),transparent);">
                        <strong>Fashion</strong><span>1,200+ items</span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <div class="category-card" style="background:linear-gradient(135deg,#e8f0ff,#d5e4ff);">
                    <span class="cc-emoji">💻</span>
                    <div class="cc-inner" style="background:linear-gradient(to top,rgba(30,60,180,.5),transparent);">
                        <strong>Electronics</strong><span>840+ items</span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <div class="category-card" style="background:linear-gradient(135deg,#fde8f0,#fcd0e0);">
                    <span class="cc-emoji">💄</span>
                    <div class="cc-inner" style="background:linear-gradient(to top,rgba(160,30,80,.5),transparent);">
                        <strong>Beauty</strong><span>660+ items</span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <div class="category-card" style="background:linear-gradient(135deg,#e5f5e8,#caecce);">
                    <span class="cc-emoji">🌿</span>
                    <div class="cc-inner">
                        <strong>Home & Garden</strong><span>980+ items</span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <div class="category-card" style="background:linear-gradient(135deg,#fff3e0,#ffe0b2);">
                    <span class="cc-emoji">⚽</span>
                    <div class="cc-inner" style="background:linear-gradient(to top,rgba(180,80,10,.5),transparent);">
                        <strong>Sports</strong><span>520+ items</span>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <div class="category-card" style="background:linear-gradient(135deg,#f3e5f5,#e1bee7);">
                    <span class="cc-emoji">📚</span>
                    <div class="cc-inner" style="background:linear-gradient(to top,rgba(100,30,140,.5),transparent);">
                        <strong>Books</strong><span>340+ items</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ════════════════════ CTA BANNER ════════════════════ -->
<section class="py-5">
    <div class="container py-2">
        <div class="cta-banner d-flex flex-column flex-md-row align-items-center justify-content-between gap-4">
            <div style="position:relative;z-index:1;">
                <h2 class="mb-2">Ready to start shopping?</h2>
                <p>Create a free account today and unlock exclusive member deals.</p>
            </div>
            <div class="d-flex gap-3 flex-shrink-0" style="position:relative;z-index:1;">
                <?php if (!isset($_SESSION['user_id'])): ?>
                    <a href="member_register.php" class="btn btn-cta-white">
                        Create Account <i class="fas fa-arrow-right ms-1"></i>
                    </a>
                <?php else: ?>
                    <a href="#categories" class="btn btn-cta-white">
                        Browse Products <i class="fas fa-arrow-right ms-1"></i>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- ════════════════════ FOOTER ════════════════════ -->
<footer class="py-5 mt-3">
    <div class="container">
        <div class="row g-4 mb-4">
            <div class="col-md-4">
                <div class="footer-brand mb-2">🛍 BM Commerce</div>
                <p style="font-size:13.5px;max-width:32ch;line-height:1.6;">Your one-stop shop for quality products at great prices, delivered right to your door.</p>
            </div>
            <div class="col-6 col-md-2">
                <div class="fw-semibold text-white mb-3" style="font-size:13px;letter-spacing:.04em;text-transform:uppercase;">Shop</div>
                <ul class="list-unstyled" style="font-size:13.5px;line-height:2;">
                    <li><a href="#">New Arrivals</a></li>
                    <li><a href="#">Best Sellers</a></li>
                    <li><a href="#">On Sale</a></li>
                </ul>
            </div>
            <div class="col-6 col-md-2">
                <div class="fw-semibold text-white mb-3" style="font-size:13px;letter-spacing:.04em;text-transform:uppercase;">Account</div>
                <ul class="list-unstyled" style="font-size:13.5px;line-height:2;">
                    <li><a href="member_login.php">Login</a></li>
                    <li><a href="member_register.php">Register</a></li>
                    <li><a href="userProfile.php">My Profile</a></li>
                </ul>
            </div>
            <div class="col-md-4">
                <div class="fw-semibold text-white mb-3" style="font-size:13px;letter-spacing:.04em;text-transform:uppercase;">Stay Updated</div>
                <p style="font-size:13.5px;">Subscribe for deals and new arrivals.</p>
                <form class="d-flex gap-2" onsubmit="return false;">
                    <input type="email" class="form-control form-control-sm" placeholder="you@example.com" style="background:rgba(255,255,255,.08);border-color:rgba(255,255,255,.15);color:#fff;">
                    <button class="btn btn-sm btn-primary-custom flex-shrink-0">Subscribe</button>
                </form>
            </div>
        </div>
        <hr class="footer-divider">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2" style="font-size:12.5px;">
            <span>&copy; <?php echo date('Y'); ?> BM Commerce. All rights reserved.</span>
            <div class="d-flex gap-3">
                <a href="#"><i class="fab fa-facebook-f"></i></a>
                <a href="#"><i class="fab fa-instagram"></i></a>
                <a href="#"><i class="fab fa-twitter"></i></a>
            </div>
        </div>
    </div>
</footer>

<button type="button" class="scroll-top-btn" id="scrollTopBtn" aria-label="Back to top">
    <i class="fas fa-arrow-up"></i>
</button>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const zoomImageEl = document.getElementById('zoomImageEl');
    const zoomImageTitle = document.getElementById('zoomImageTitle');
    const scrollTopBtn = document.getElementById('scrollTopBtn');

    document.querySelectorAll('.product-image-trigger').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            const src = trigger.getAttribute('data-image-src') || '';
            const title = trigger.getAttribute('data-image-title') || 'Image Preview';
            zoomImageEl.src = src;
            zoomImageTitle.textContent = title;
        });
    });

    if (scrollTopBtn) {
        window.addEventListener('scroll', function () {
            if (window.scrollY > 320) {
                scrollTopBtn.classList.add('show');
            } else {
                scrollTopBtn.classList.remove('show');
            }
        });

        scrollTopBtn.addEventListener('click', function () {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    }
});
</script>
</body>
</html>