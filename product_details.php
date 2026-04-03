<?php
require_once 'config/config.php';

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$productId = $_GET['id'] ?? '';
$alerts = [];
$userId = $_SESSION['user_id'] ?? null;
$hasProductCommentsTable = false;
$comments = [];
$reviewSummary = ['total' => 0, 'sum' => 0, 'avg' => 0.0];

try {
    $commentTableCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND LOWER(table_name) = 'productcomments'");
    $commentTableCheckStmt->execute();
    $hasProductCommentsTable = (bool)$commentTableCheckStmt->fetchColumn();

    if (!$hasProductCommentsTable) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ProductComments (
            CommentId CHAR(36) PRIMARY KEY,
            ProductId CHAR(36) NOT NULL,
            UserId CHAR(36) NOT NULL,
            CommentText TEXT NOT NULL,
            RatingValue TINYINT UNSIGNED NOT NULL DEFAULT 5,
            IsActive BOOLEAN DEFAULT TRUE,
            CreatedDate DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (ProductId) REFERENCES Products(ProductId) ON DELETE CASCADE,
            FOREIGN KEY (UserId) REFERENCES Users(UserId) ON DELETE CASCADE,
            INDEX idx_comment_product_date (ProductId, CreatedDate DESC)
        )");
        $hasProductCommentsTable = true;
    } else {
        $ratingColumnCheckStmt = $pdo->prepare("SELECT COUNT(*)
                                                FROM information_schema.columns
                                                WHERE table_schema = DATABASE()
                                                  AND LOWER(table_name) = 'productcomments'
                                                  AND LOWER(column_name) = 'ratingvalue'");
        $ratingColumnCheckStmt->execute();
        $hasRatingValueColumn = (bool)$ratingColumnCheckStmt->fetchColumn();

        if (!$hasRatingValueColumn) {
            $pdo->exec("ALTER TABLE ProductComments
                        ADD COLUMN RatingValue TINYINT UNSIGNED NOT NULL DEFAULT 5");
        }
    }
} catch (Exception $e) {
    $hasProductCommentsTable = false;
}

// Validate product ID
if (empty($productId)) {
    $alerts[] = ['type' => 'danger', 'text' => 'Product not found.'];
    $product = null;
    $images = [];
} else {
    try {
        // Get product details
        $selectFields = [
            'p.ProductId',
            'p.ProductName',
            'p.Description',
            'p.Price',
            'p.StockQuantity',
            'p.CreateDate',
        ];

        $fromClause = ' FROM Products p';
        $hasCategoryTable = false;

        try {
            $tableCheckStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND LOWER(table_name) = 'category'");
            $tableCheckStmt->execute();
            $hasCategoryTable = (bool)$tableCheckStmt->fetchColumn();
        } catch (Exception $e) {
            $hasCategoryTable = false;
        }

        if ($hasCategoryTable) {
            $selectFields[] = 'c.CategoryName';
            $fromClause .= ' LEFT JOIN category c ON c.CategoryId = p.CategoryId';
        } else {
            $selectFields[] = "'' AS CategoryName";
        }

        $productSQL = 'SELECT ' . implode(', ', $selectFields) . $fromClause . ' WHERE p.ProductId = :product_id LIMIT 1';
        $productStmt = $pdo->prepare($productSQL);
        $productStmt->execute([':product_id' => $productId]);
        $product = $productStmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            $alerts[] = ['type' => 'danger', 'text' => 'Product not found.'];
            $images = [];
        } else {
            // Get product images
            $imagesStmt = $pdo->prepare("SELECT ImageId, ImageUrl, IsPrimary FROM ProductImages WHERE ProductId = :product_id ORDER BY IsPrimary DESC, ImageId ASC");
            $imagesStmt->execute([':product_id' => $productId]);
            $images = $imagesStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {
        $alerts[] = ['type' => 'danger', 'text' => 'Error loading product: ' . $e->getMessage()];
        $product = null;
        $images = [];
    }
}

// Handle add to cart
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $product) {
    $action = $_POST['action'] ?? '';
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $alerts[] = ['type' => 'danger', 'text' => 'Invalid request. Please refresh and try again.'];
    } elseif ($action === 'add_to_cart') {
        if ($userId === null) {
            $returnUrl = 'product_details.php?id=' . urlencode((string)$productId);
            header('Location: member_login.php?redirect=' . urlencode($returnUrl));
            exit;
        } else {
            $quantityInput = (int)($_POST['quantity'] ?? 1);
            $quantity = max(1, $quantityInput);

            try {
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

                    $_SESSION['cart_flash'] = ['type' => 'success', 'text' => $product['ProductName'] . ' added to your cart.'];
                    header('Location: cart.php');
                    exit;
                }
            } catch (Exception $e) {
                $alerts[] = ['type' => 'danger', 'text' => 'Failed to update cart: ' . $e->getMessage()];
            }
        }
    } elseif ($action === 'add_comment') {
        if (!$hasProductCommentsTable) {
            $alerts[] = ['type' => 'warning', 'text' => 'Comments are temporarily unavailable.'];
        } elseif ($userId === null) {
            $returnUrl = 'product_details.php?id=' . urlencode((string)$productId) . '#comments';
            header('Location: member_login.php?redirect=' . urlencode($returnUrl));
            exit;
        } else {
            $commentText = trim((string)($_POST['comment_text'] ?? ''));
            $ratingValue = (int)($_POST['rating_value'] ?? 5);
            $ratingValue = max(1, min(5, $ratingValue));

            if ($commentText === '') {
                $alerts[] = ['type' => 'warning', 'text' => 'Please enter your comment.'];
            } elseif (mb_strlen($commentText) > 1000) {
                $alerts[] = ['type' => 'warning', 'text' => 'Comment is too long. Maximum 1000 characters.'];
            } else {
                try {
                    $insertCommentStmt = $pdo->prepare("INSERT INTO ProductComments (CommentId, ProductId, UserId, CommentText, RatingValue) VALUES (UUID(), :product_id, :user_id, :comment_text, :rating_value)");
                    $insertCommentStmt->execute([
                        ':product_id' => $productId,
                        ':user_id' => $userId,
                        ':comment_text' => $commentText,
                        ':rating_value' => $ratingValue,
                    ]);
                    header('Location: product_details.php?id=' . urlencode((string)$productId) . '#comments');
                    exit;
                } catch (Exception $e) {
                    $alerts[] = ['type' => 'danger', 'text' => 'Failed to post comment: ' . $e->getMessage()];
                }
            }
        }
    }
}

if ($product && $hasProductCommentsTable) {
    try {
        $commentsStmt = $pdo->prepare("SELECT
                                            pc.CommentId,
                                            pc.CommentText,
                                            pc.RatingValue,
                                            pc.CreatedDate,
                                            COALESCE(
                                                NULLIF(TRIM(CONCAT(COALESCE(up.FirstName, ''), ' ', COALESCE(up.LastName, ''))), ''),
                                                SUBSTRING_INDEX(u.Email, '@', 1),
                                                'Member'
                                            ) AS DisplayName,
                                            COALESCE(NULLIF(up.ProfilePhotoUrl, ''), 'asset/image/default_avatar.png') AS AvatarUrl
                                        FROM ProductComments pc
                                        JOIN Users u ON u.UserId = pc.UserId
                                        LEFT JOIN UserProfile up ON up.UserId = pc.UserId
                                        WHERE pc.ProductId = :product_id
                                          AND pc.IsActive = 1
                                        ORDER BY pc.CreatedDate DESC
                                        LIMIT 50");
        $commentsStmt->execute([':product_id' => $productId]);
        $comments = $commentsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($comments as $commentRow) {
            $rowRating = (int)($commentRow['RatingValue'] ?? 5);
            $rowRating = max(1, min(5, $rowRating));
            $reviewSummary['sum'] += $rowRating;
            $reviewSummary['total']++;
        }

        if ($reviewSummary['total'] > 0) {
            $reviewSummary['avg'] = round($reviewSummary['sum'] / $reviewSummary['total'], 1);
        }
    } catch (Exception $e) {
        $alerts[] = ['type' => 'warning', 'text' => 'Unable to load comments right now.'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $product ? htmlspecialchars($product['ProductName']) . ' | BM Commerce' : 'Product | BM Commerce'; ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&family=Space+Grotesk:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <style>
        body { font-family: 'Outfit', sans-serif; background: #f8fbf9; color: #1b2530; }

        .breadcrumb { background: transparent; padding: 1rem 0; }
        .breadcrumb-item.active { color: #0f8f6f; }
        .breadcrumb-item a { color: #0f8f6f; text-decoration: none; }
        .breadcrumb-item a:hover { text-decoration: underline; }

        .product-header { margin-bottom: 3rem; }
        .product-header h1 {
            font-family: 'Space Grotesk', sans-serif;
            font-size: 2.2rem;
            font-weight: 700;
            line-height: 1.2;
            margin-bottom: 0.5rem;
        }

        .product-category {
            display: inline-block;
            font-size: 12px;
            color: #3a5f53;
            font-weight: 600;
            background: #eff8f4;
            border: 1px solid #d7ebe4;
            border-radius: 999px;
            padding: 6px 14px;
            margin-bottom: 1rem;
        }

        .product-images-container {
            background: #fff;
            border: 1px solid #e2ede9;
            border-radius: 18px;
            padding: 1.5rem;
            margin-bottom: 2rem;
        }

        .main-image-container {
            background: linear-gradient(135deg, #eef8f4, #e8f3ff);
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 400px;
            margin-bottom: 1.5rem;
            position: relative;
            overflow: hidden;
        }

        .main-image-container img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            padding: 2rem;
            cursor: zoom-in;
        }

        .main-image-container.no-image {
            font-size: 5rem;
            color: rgba(15, 143, 111, 0.3);
        }

        .thumbnail-gallery {
            display: flex;
            gap: 1rem;
            justify-content: flex-start;
            overflow-x: auto;
            padding-bottom: 0.5rem;
        }

        .thumbnail {
            width: 80px;
            height: 80px;
            border-radius: 10px;
            border: 2px solid #e2ede9;
            cursor: pointer;
            background: linear-gradient(135deg, #f5fbf8, #f0f5ff);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            transition: border-color 0.3s ease;
        }

        .thumbnail:hover, .thumbnail.active {
            border-color: #0f8f6f;
        }

        .thumbnail img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            padding: 0.5rem;
            cursor: zoom-in;
        }

        .zoom-modal-image {
            width: 100%;
            max-height: 78vh;
            object-fit: contain;
            border-radius: 10px;
        }

        .product-details {
            background: #fff;
            border: 1px solid #e2ede9;
            border-radius: 18px;
            padding: 2rem;
        }

        .price-section {
            display: flex;
            align-items: center;
            gap: 1.5rem;
            margin: 1.5rem 0;
            padding: 1.5rem 0;
            border-top: 1px solid #e2ede9;
            border-bottom: 1px solid #e2ede9;
        }

        .price-tag {
            font-family: 'Space Grotesk', sans-serif;
            font-size: 2rem;
            font-weight: 700;
            color: #0b6f56;
        }

        .stock-badge {
            font-size: 1rem;
        }

        .product-meta {
            display: flex;
            flex-direction: column;
            gap: 1rem;
            margin: 1.5rem 0;
        }

        .meta-item {
            display: flex;
            align-items: center;
            padding: 0.75rem 0;
            border-bottom: 1px solid #f0f5f2;
        }

        .meta-item:last-child {
            border-bottom: none;
        }

        .meta-label {
            font-weight: 600;
            color: #6b7c8d;
            min-width: 120px;
        }

        .meta-value {
            color: #1b2530;
        }

        .description-section {
            margin: 1.5rem 0;
            padding: 1.5rem 0;
            border-top: 1px solid #e2ede9;
            border-bottom: 1px solid #e2ede9;
        }

        .description-section h3 {
            font-weight: 700;
            font-size: 1.1rem;
            margin-bottom: 1rem;
        }

        .description-section p {
            line-height: 1.7;
            color: #6b7c8d;
        }

        .btn-primary-custom {
            background: linear-gradient(135deg, #0f8f6f, #0b6f56);
            border: none;
            border-radius: 12px;
            color: #fff;
            font-weight: 700;
            padding: 14px 28px;
            font-size: 15px;
            transition: transform .15s ease, box-shadow .15s ease;
        }

        .btn-primary-custom:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(11, 111, 86, .30);
            color: #fff;
        }

        .btn-primary-custom:disabled {
            background: #ccc;
            cursor: not-allowed;
            box-shadow: none;
            transform: none;
        }

        .quantity-control {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .quantity-control input {
            width: 80px;
            text-align: center;
        }

        .add-to-cart-form {
            display: flex;
            flex-direction: column;
            gap: 1rem;
            margin-top: 1.5rem;
            padding-top: 1.5rem;
            border-top: 1px solid #e2ede9;
        }

        .add-to-cart-form button {
            width: 100%;
        }

        .back-button {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            color: #0f8f6f;
            text-decoration: none;
            font-weight: 600;
            margin-bottom: 1.5rem;
            transition: gap 0.2s ease;
        }

        .back-button:hover {
            gap: 0.75rem;
            color: #0b6f56;
        }

        .back-button i {
            font-size: 0.9rem;
        }

        .comments-section {
            margin-top: 2.5rem;
            background: #fff;
            border: 1px solid #e2ede9;
            border-radius: 18px;
            padding: 1.6rem;
        }

        .comment-form textarea {
            border-radius: 12px;
            resize: vertical;
            min-height: 110px;
        }

        .comment-item {
            display: flex;
            gap: 0.9rem;
            padding: 1rem 0;
            border-bottom: 1px solid #eef5f2;
        }

        .comment-item:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }

        .comment-avatar {
            width: 42px;
            height: 42px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #dceee6;
            flex-shrink: 0;
        }

        .comment-author {
            font-weight: 700;
            color: #214438;
            margin-bottom: 0.2rem;
        }

        .comment-date {
            font-size: 12px;
            color: #758695;
        }

        .comment-text {
            margin: 0.45rem 0 0;
            color: #425667;
            line-height: 1.6;
            white-space: pre-wrap;
            word-break: break-word;
        }

        .star-rating-input {
            display: inline-flex;
            flex-direction: row-reverse;
            gap: 6px;
        }

        .star-rating-input input[type="radio"] {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }

        .star-rating-input label {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            border: 1px solid #dceee6;
            color: #c9d3de;
            background: #fff;
            cursor: pointer;
            transition: color .15s ease, border-color .15s ease, transform .15s ease, background .15s ease;
        }

        .star-rating-input label:hover,
        .star-rating-input label:hover ~ label {
            color: #f59e0b;
            border-color: #ffdca0;
            background: #fff9ec;
        }

        .star-rating-input input[type="radio"]:checked + label,
        .star-rating-input input[type="radio"]:checked + label ~ label {
            color: #f59e0b;
            border-color: #ffdca0;
            background: #fff9ec;
        }

        .star-rating-input label:hover {
            transform: translateY(-1px);
        }

        .review-summary-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            border: 1px solid #dceee6;
            border-radius: 999px;
            padding: 6px 12px;
            background: #f7fcfa;
            color: #305447;
        }

        .comment-stars {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: 12px;
            color: #d0d8e1;
        }

        .comment-stars .filled {
            color: #f59e0b;
        }

        footer { background: #1b2530; color: rgba(255, 255, 255, .7); font-size: 14px; }
    </style>
</head>
<body>
<?php include 'layout/nav.php'; ?>

<section class="py-5">
    <div class="container py-3">
        <a href="index.php" class="back-button">
            <i class="fas fa-arrow-left"></i> Back to Shopping
        </a>

        <?php if (!empty($alerts)): ?>
            <div class="mb-4">
                <?php foreach ($alerts as $alert): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($alert['type']); ?> alert-dismissible fade show" role="alert">
                        <?php echo htmlspecialchars($alert['text']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if (!$product): ?>
            <div class="alert alert-warning" role="alert">
                <i class="fas fa-exclamation-triangle me-2"></i>Product not found. <a href="index.php">Return to shopping</a>
            </div>
        <?php else: ?>
            <div class="row g-4">
                <!-- Product Images -->
                <div class="col-lg-6">
                    <div class="product-images-container">
                        <div class="main-image-container <?php echo empty($images) ? 'no-image' : ''; ?>" id="mainImageContainer">
                            <?php if (!empty($images)): ?>
                                <img
                                    id="mainImage"
                                    src="<?php echo htmlspecialchars($images[0]['ImageUrl']); ?>"
                                    alt="<?php echo htmlspecialchars($product['ProductName']); ?>"
                                    data-bs-toggle="modal"
                                    data-bs-target="#imageZoomModal"
                                    data-image-title="<?php echo htmlspecialchars($product['ProductName'], ENT_QUOTES, 'UTF-8'); ?>"
                                >
                            <?php else: ?>
                                📦
                            <?php endif; ?>
                        </div>

                        <?php if (count($images) > 1): ?>
                            <div class="thumbnail-gallery">
                                <?php foreach ($images as $index => $image): ?>
                                    <div class="thumbnail <?php echo $index === 0 ? 'active' : ''; ?>" onclick="changeMainImage(this)" data-src="<?php echo htmlspecialchars($image['ImageUrl']); ?>" title="<?php echo htmlspecialchars($product['ProductName']); ?>">
                                        <img src="<?php echo htmlspecialchars($image['ImageUrl']); ?>" alt="Product image">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Product Details -->
                <div class="col-lg-6">
                    <div class="product-details">
                        <?php if (!empty($product['CategoryName'])): ?>
                            <span class="product-category"><?php echo htmlspecialchars($product['CategoryName']); ?></span>
                        <?php endif; ?>

                        <div class="product-header">
                            <h1><?php echo htmlspecialchars($product['ProductName']); ?></h1>
                        </div>

                        <div class="price-section">
                            <div class="price-tag">RM <?php echo number_format((float)$product['Price'], 2); ?></div>
                            <?php if ((int)$product['StockQuantity'] > 0): ?>
                                <span class="badge text-bg-success stock-badge">In Stock (<?php echo (int)$product['StockQuantity']; ?> available)</span>
                            <?php else: ?>
                                <span class="badge text-bg-danger stock-badge">Out of Stock</span>
                            <?php endif; ?>
                        </div>

                        <div class="product-meta">
                            <div class="meta-item">
                                <span class="meta-label"><i class="fas fa-box me-2"></i>Stock:</span>
                                <span class="meta-value"><?php echo (int)$product['StockQuantity']; ?> units</span>
                            </div>
                            <div class="meta-item">
                                <span class="meta-label"><i class="fas fa-calendar me-2"></i>Added:</span>
                                <span class="meta-value"><?php echo date('M d, Y', strtotime($product['CreateDate'])); ?></span>
                            </div>
                        </div>

                        <?php if (!empty($product['Description'])): ?>
                            <div class="description-section">
                                <h3>Description</h3>
                                <p><?php echo htmlspecialchars($product['Description']); ?></p>
                            </div>
                        <?php endif; ?>

                        <?php if ((int)$product['StockQuantity'] > 0): ?>
                            <form method="post" action="product_details.php?id=<?php echo urlencode($productId); ?>" class="add-to-cart-form">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                <input type="hidden" name="action" value="add_to_cart">

                                <div>
                                    <label for="quantity" class="form-label fw-600">Quantity:</label>
                                    <div class="quantity-control">
                                        <input type="number" id="quantity" name="quantity" class="form-control" min="1" max="<?php echo (int)$product['StockQuantity']; ?>" value="1" required>
                                        <small class="text-muted">(Max: <?php echo (int)$product['StockQuantity']; ?>)</small>
                                    </div>
                                </div>

                                <button class="btn btn-primary-custom btn-lg" type="submit">
                                    <i class="fas fa-shopping-cart me-2"></i>Add to Cart
                                </button>
                            </form>
                        <?php else: ?>
                            <div class="alert alert-warning mt-3">
                                <i class="fas fa-info-circle me-2"></i>This product is currently out of stock.
                            </div>
                        <?php endif; ?>

                        <div style="margin-top: 2rem; padding-top: 1.5rem; border-top: 1px solid #e2ede9;">
                            <a href="cart.php" class="btn btn-outline-secondary w-100">
                                <i class="fas fa-shopping-bag me-2"></i>View My Cart
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            <div class="comments-section" id="comments">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h3 class="mb-0" style="font-family:'Space Grotesk',sans-serif;font-size:1.35rem;">Comments</h3>
                    <span class="badge text-bg-light border"><?php echo count($comments); ?> comment(s)</span>
                </div>

                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="review-summary-chip"><i class="fas fa-star" style="color:#f59e0b;"></i> Average: <?php echo number_format((float)$reviewSummary['avg'], 1); ?>/5</span>
                    <span class="review-summary-chip"><i class="fas fa-comment"></i> Reviews: <?php echo (int)$reviewSummary['total']; ?></span>
                </div>

                <?php if ($hasProductCommentsTable): ?>
                    <?php if ($userId !== null): ?>
                        <form method="post" action="product_details.php?id=<?php echo urlencode((string)$productId); ?>#comments" class="comment-form mb-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                            <input type="hidden" name="action" value="add_comment">
                            <label for="commentText" class="form-label fw-semibold">Write a comment</label>
                            <div class="mb-2">
                                <div class="small text-muted mb-1">Select rating</div>
                                <div class="star-rating-input" role="radiogroup" aria-label="Star rating">
                                    <input type="radio" id="star5" name="rating_value" value="5" checked>
                                    <label for="star5" title="5 stars"><i class="fas fa-star"></i></label>
                                    <input type="radio" id="star4" name="rating_value" value="4">
                                    <label for="star4" title="4 stars"><i class="fas fa-star"></i></label>
                                    <input type="radio" id="star3" name="rating_value" value="3">
                                    <label for="star3" title="3 stars"><i class="fas fa-star"></i></label>
                                    <input type="radio" id="star2" name="rating_value" value="2">
                                    <label for="star2" title="2 stars"><i class="fas fa-star"></i></label>
                                    <input type="radio" id="star1" name="rating_value" value="1">
                                    <label for="star1" title="1 star"><i class="fas fa-star"></i></label>
                                </div>
                            </div>
                            <textarea id="commentText" name="comment_text" class="form-control" maxlength="1000" placeholder="Share your thoughts about this product..."></textarea>
                            <div class="d-flex justify-content-end mt-2">
                                <button type="submit" class="btn btn-primary-custom">
                                    <i class="fas fa-paper-plane me-2"></i>Post Comment
                                </button>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="alert alert-info">
                            <i class="fas fa-user-circle me-2"></i>
                            Please <a href="member_login.php?redirect=<?php echo urlencode('product_details.php?id=' . (string)$productId . '#comments'); ?>">login</a> to post a comment.
                        </div>
                    <?php endif; ?>

                    <?php if (empty($comments)): ?>
                        <div class="text-muted">No comments yet. Be the first to comment on this product.</div>
                    <?php else: ?>
                        <?php foreach ($comments as $comment): ?>
                            <div class="comment-item">
                                <img src="<?php echo htmlspecialchars($comment['AvatarUrl']); ?>" alt="Avatar" class="comment-avatar">
                                <div class="flex-grow-1">
                                    <?php $commentRating = max(1, min(5, (int)($comment['RatingValue'] ?? 5))); ?>
                                    <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                                        <div>
                                            <div class="comment-author"><?php echo htmlspecialchars($comment['DisplayName']); ?></div>
                                            <div class="comment-stars" aria-label="<?php echo $commentRating; ?> out of 5 stars">
                                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                                    <i class="fas fa-star <?php echo $i <= $commentRating ? 'filled' : ''; ?>"></i>
                                                <?php endfor; ?>
                                            </div>
                                        </div>
                                        <div class="comment-date"><?php echo date('M d, Y H:i', strtotime($comment['CreatedDate'])); ?></div>
                                    </div>
                                    <p class="comment-text"><?php echo htmlspecialchars($comment['CommentText']); ?></p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="alert alert-warning mb-0">Comments feature is not ready in the database yet.</div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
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

<!-- ════════════════════ FOOTER ════════════════════ -->
<footer class="mt-5 py-5 border-top">
    <div class="container py-3">
        <div class="row g-4 mb-4">
            <div class="col-md-3">
                <div class="footer-brand mb-2">🛍️ ShopHub</div>
                <p class="small text-muted">Your one-stop shop for quality products at unbeatable prices.</p>
            </div>
            <div class="col-md-3">
                <h6 class="fw-600 mb-3">Shop</h6>
                <ul class="list-unstyled small">
                    <li><a href="index.php">All Products</a></li>
                    <li><a href="index.php#categories">Categories</a></li>
                    <li><a href="index.php?stock=in_stock">In Stock</a></li>
                </ul>
            </div>
            <div class="col-md-3">
                <h6 class="fw-600 mb-3">Account</h6>
                <ul class="list-unstyled small">
                    <li><a href="member_login.php">Login</a></li>
                    <li><a href="member_register.php">Register</a></li>
                    <li><a href="cart.php">My Cart</a></li>
                </ul>
            </div>
            <div class="col-md-3">
                <h6 class="fw-600 mb-3">Support</h6>
                <ul class="list-unstyled small">
                    <li><a href="#">Contact Us</a></li>
                    <li><a href="#">Shipping Info</a></li>
                    <li><a href="#">Returns</a></li>
                </ul>
            </div>
        </div>
        <div class="footer-divider"></div>
        <div class="row align-items-center mt-4">
            <div class="col-md-6">
                <p class="small text-muted mb-0">&copy; 2024 ShopHub. All rights reserved.</p>
            </div>
            <div class="col-md-6 text-md-end">
                <p class="small text-muted mb-0">Made with <i class="fas fa-heart" style="color: #e74c3c;"></i> for shoppers everywhere.</p>
            </div>
        </div>
    </div>
</footer>

<script>
function changeMainImage(thumbnail) {
    const mainImageContainer = document.getElementById('mainImageContainer');
    const mainImage = document.getElementById('mainImage');
    const newSrc = thumbnail.getAttribute('data-src');

    mainImage.style.opacity = '0.5';
    mainImage.style.transition = 'opacity 0.3s ease';

    setTimeout(() => {
        mainImage.src = newSrc;
        mainImage.style.opacity = '1';
    }, 150);

    // Update active thumbnail
    document.querySelectorAll('.thumbnail').forEach(t => t.classList.remove('active'));
    thumbnail.classList.add('active');
}

document.addEventListener('DOMContentLoaded', function () {
    const mainImage = document.getElementById('mainImage');
    const zoomImageEl = document.getElementById('zoomImageEl');
    const zoomImageTitle = document.getElementById('zoomImageTitle');

    if (mainImage) {
        mainImage.addEventListener('click', function () {
            zoomImageEl.src = mainImage.src;
            zoomImageTitle.textContent = mainImage.getAttribute('data-image-title') || 'Product image';
        });
    }

    document.querySelectorAll('.thumbnail img').forEach(function (img) {
        img.addEventListener('click', function (event) {
            event.stopPropagation();
            zoomImageEl.src = img.src;
            zoomImageTitle.textContent = '<?php echo addslashes($product['ProductName'] ?? 'Product image'); ?>';
            const zoomModal = new bootstrap.Modal(document.getElementById('imageZoomModal'));
            zoomModal.show();
        });
    });
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>