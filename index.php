<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

$isLoggedIn = isset($_SESSION['user_id']);
$userId     = (int) ($_SESSION['user_id'] ?? 0);
$username   = $_SESSION['username'] ?? 'Khách';
$role       = $_SESSION['role'] ?? 'Customer';
$roleId     = (int) ($_SESSION['role_id'] ?? 2);
$page       = $_GET['page'] ?? 'products';
$message    = '';
$error      = '';

// 1. Thêm sản phẩm vào giỏ hàng
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_to_cart'])) {
    if (!$isLoggedIn) {
        header("Location: login.php");
        exit;
    }

    $productId  = (int) ($_POST['milkproduct_id'] ?? -1);
    $qty        = max(1, (int) ($_POST['buy_qty'] ?? 1));
    $returnPage = in_array($_POST['return_page'] ?? '', ['home', 'products', 'categories', 'cart', 'profile', 'contact'], true)
                  ? $_POST['return_page']
                  : 'products';

    if ($productId >= 0) {
        $stmt = $conn->prepare("
            SELECT milkproduct_id, milkproduct_name, milkproduct_price, quantity, milkproduct_img
            FROM milk_products
            WHERE milkproduct_id = ?
            LIMIT 1
        ");
        if ($stmt) {
            $stmt->bind_param("i", $productId);
            $stmt->execute();
            $res = $stmt->get_result();

            if ($res && $res->num_rows === 1) {
                $prod   = $res->fetch_assoc();
                $inCart = (int) ($_SESSION['cart'][$productId]['qty'] ?? 0);
                $stock  = (int) $prod['quantity'];

                if ($inCart + $qty > $stock) {
                    header("Location: index.php?page=" . urlencode($returnPage) . "&err=overstock&max=" . $stock);
                    exit;
                }

                $_SESSION['cart'][$productId] = [
                    'id'    => (int) $prod['milkproduct_id'],
                    'name'  => $prod['milkproduct_name'],
                    'price' => (int) $prod['milkproduct_price'],
                    'img'   => $prod['milkproduct_img'],
                    'qty'   => $inCart + $qty
                ];

                $stmt->close();
                header("Location: index.php?page=" . urlencode($returnPage) . "&msg=added");
                exit;
            }
            $stmt->close();
        }
    }

    header("Location: index.php?page=" . urlencode($returnPage) . "&err=notfound");
    exit;
}

// 2. Cập nhật số lượng trong giỏ hàng
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_cart'])) {
    if (!$isLoggedIn) {
        header("Location: login.php");
        exit;
    }

    $productId = (int) ($_POST['milkproduct_id'] ?? -1);
    $newQty    = (int) ($_POST['qty'] ?? 0);

    if (isset($_SESSION['cart'][$productId])) {
        if ($newQty <= 0) {
            unset($_SESSION['cart'][$productId]);
            header("Location: index.php?page=cart&msg=removed");
            exit;
        } else {
            $stmt = $conn->prepare("SELECT quantity FROM milk_products WHERE milkproduct_id = ? LIMIT 1");
            $stmt->bind_param("i", $productId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($row && $newQty <= (int) $row['quantity']) {
                $_SESSION['cart'][$productId]['qty'] = $newQty;
                header("Location: index.php?page=cart&msg=updated");
                exit;
            } else {
                header("Location: index.php?page=cart&err=overstock&max=" . (int) ($row['quantity'] ?? 0));
                exit;
            }
        }
    }
}

// 3. Xóa 1 sản phẩm khỏi giỏ hàng
if (isset($_GET['remove_cart'])) {
    $removeId = (int) $_GET['remove_cart'];
    unset($_SESSION['cart'][$removeId]);
    header("Location: index.php?page=cart&msg=removed");
    exit;
}

// 4. Đặt hàng và trừ tồn kho
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['checkout'])) {
    if (!$isLoggedIn) {
        header("Location: login.php");
        exit;
    }

    if (empty($_SESSION['cart'])) {
        header("Location: index.php?page=cart&err=emptycart");
        exit;
    }

    $conn->begin_transaction();
    try {
        foreach ($_SESSION['cart'] as $pid => $item) {
            $checkStmt = $conn->prepare("SELECT quantity FROM milk_products WHERE milkproduct_id = ? FOR UPDATE");
            $checkStmt->bind_param("i", $pid);
            $checkStmt->execute();
            $stockRow = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();

            if (!$stockRow || (int) $stockRow['quantity'] < (int) $item['qty']) {
                throw new Exception("Sản phẩm \"" . $item['name'] . "\" không đủ số lượng tồn kho.");
            }

            $updStmt = $conn->prepare("UPDATE milk_products SET quantity = quantity - ? WHERE milkproduct_id = ?");
            $updStmt->bind_param("ii", $item['qty'], $pid);
            $updStmt->execute();
            $updStmt->close();
        }

        $conn->commit();
        $_SESSION['cart'] = [];
        header("Location: index.php?page=cart&msg=ordered");
        exit;
    } catch (Exception $e) {
        $conn->rollback();
        $error = $e->getMessage();
        $page = 'cart';
    }
}

// 5. Cập nhật thông tin hồ sơ cá nhân (Profile)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $page = 'profile';
    if (!$isLoggedIn || $userId <= 0) {
        header("Location: login.php");
        exit;
    }

    $fullName = trim($_POST['fullname'] ?? '');
    $email    = trim($_POST['email'] ?? '');

    if ($fullName === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Vui lòng nhập đầy đủ Họ tên và địa chỉ Email hợp lệ.';
    } else {
        $stmt = $conn->prepare("UPDATE users SET FullName = ?, Email = ? WHERE UserID = ?");
        if ($stmt) {
            $stmt->bind_param("ssi", $fullName, $email, $userId);
            if ($stmt->execute()) {
                $message = 'Đã cập nhật hồ sơ cá nhân thành công!';
            } else {
                $error = 'Không thể cập nhật hồ sơ: ' . $stmt->error;
            }
            $stmt->close();
        }
    }
}

// 6. Gửi form liên hệ (Contact)
$contactSuccess = '';
$contactError   = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_contact'])) {
    $page          = 'contact';
    $senderName    = trim($_POST['sender_name'] ?? '');
    $senderEmail   = trim($_POST['sender_email'] ?? '');
    $senderSubject = trim($_POST['sender_subject'] ?? '');
    $senderMessage = trim($_POST['sender_message'] ?? '');

    if ($senderName === '' || $senderEmail === '' || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL) || $senderMessage === '') {
        $contactError = 'Vui lòng nhập đầy đủ Họ tên, Email hợp lệ và nội dung liên hệ.';
    } else {
        $contactSuccess = "Cảm ơn $senderName! Tin nhắn của bạn đã được ghi nhận, cửa hàng MILK STORE sẽ phản hồi qua email $senderEmail sớm nhất.";
    }
}

// Thông báo từ URL
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'added') {
        $message = 'Đã thêm sản phẩm vào giỏ hàng thành công!';
    } elseif ($_GET['msg'] === 'updated') {
        $message = 'Đã cập nhật số lượng giỏ hàng!';
    } elseif ($_GET['msg'] === 'removed') {
        $message = 'Đã xóa sản phẩm khỏi giỏ hàng.';
    } elseif ($_GET['msg'] === 'ordered') {
        $message = 'Đặt hàng thành công! Tồn kho đã được cập nhật.';
    }
}

if (isset($_GET['err'])) {
    if ($_GET['err'] === 'forbidden') {
        $error = 'Bạn không có quyền truy cập vào trang Quản trị (chỉ dành cho Admin)!';
    } elseif ($_GET['err'] === 'overstock') {
        $max = (int) ($_GET['max'] ?? 0);
        $error = "Số lượng đặt vượt quá tồn kho hiện có ($max sản phẩm).";
    } elseif ($_GET['err'] === 'notfound') {
        $error = 'Không tìm thấy sản phẩm trong cơ sở dữ liệu.';
    } elseif ($_GET['err'] === 'emptycart') {
        $error = 'Giỏ hàng của bạn đang trống!';
    }
}

// Lấy thông tin hồ sơ người dùng hiện tại từ bảng users
$profileData = [
    'UserID'   => $userId,
    'FullName' => $username,
    'UserName' => $username,
    'Email'    => '',
    'RoleName' => $role
];

if ($isLoggedIn && $userId > 0) {
    $pStmt = $conn->prepare("
        SELECT u.UserID, u.FullName, u.UserName, u.Email, r.RoleName
        FROM users u
        LEFT JOIN roles r ON u.RoleID = r.RoleID
        WHERE u.UserID = ?
        LIMIT 1
    ");
    if ($pStmt) {
        $pStmt->bind_param("i", $userId);
        $pStmt->execute();
        $pRes = $pStmt->get_result();
        if ($pRes && $pRes->num_rows === 1) {
            $profileData = $pRes->fetch_assoc();
        }
        $pStmt->close();
    }
}

// Lấy danh sách sản phẩm
$keyword  = trim($_GET['q'] ?? '');
$category = trim($_GET['cat'] ?? '');
$products = [];

$sql = "SELECT milkproduct_id, milkproduct_name, milkproduct_price, quantity, milkproduct_img, milkproduct_description
        FROM milk_products WHERE 1=1";
$params = [];
$types  = "";

if ($keyword !== '') {
    $sql .= " AND (milkproduct_name LIKE ? OR milkproduct_description LIKE ?)";
    $like = '%' . $keyword . '%';
    $params[] = $like;
    $params[] = $like;
    $types .= "ss";
}

if ($category !== '') {
    $sql .= " AND (milkproduct_name LIKE ? OR milkproduct_description LIKE ?)";
    $catLike = '%' . $category . '%';
    $params[] = $catLike;
    $params[] = $catLike;
    $types .= "ss";
}

$sql .= " ORDER BY milkproduct_id ASC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $products[] = $row;
    }
    $stmt->close();
}

$totalCartQty = 0;
$totalCartPrice = 0;
foreach ($_SESSION['cart'] as $cItem) {
    $totalCartQty += (int) $cItem['qty'];
    $totalCartPrice += (int) $cItem['qty'] * (int) $cItem['price'];
}

$pageTitles = [
    'home'       => 'Trang chủ',
    'products'   => 'Danh sách sản phẩm',
    'categories' => 'Loại sữa / Danh mục',
    'cart'       => 'Giỏ hàng của bạn',
    'profile'    => 'Hồ sơ cá nhân',
    'contact'    => 'Liên hệ'
];
$currentTitle = $pageTitles[$page] ?? 'Danh sách sản phẩm';
$isAdminUser  = $isLoggedIn && ($roleId === 1 || strcasecmp($role, 'Admin') === 0);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MILK STORE - <?= htmlspecialchars($currentTitle) ?></title>
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Segoe UI', Arial, sans-serif;
        }

        body {
            background: #f5f7fa;
            color: #1f2937;
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 245px;
            background: #ffffff;
            border-right: 1px solid #e5e7eb;
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
        }

        .sidebar-brand {
            padding: 22px 20px;
            border-bottom: 1px solid #f1f5f9;
        }

        .sidebar-brand h1 {
            color: #f97316;
            font-size: 20px;
            font-weight: 800;
            letter-spacing: 0.4px;
        }

        .sidebar-brand p {
            color: #6b7280;
            font-size: 12px;
            margin-top: 3px;
        }

        .menu-group {
            padding: 14px 0;
        }

        .menu-label {
            padding: 6px 20px;
            font-size: 11px;
            font-weight: 700;
            color: #9ca3af;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .menu-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 11px 20px;
            color: #374151;
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
            border-left: 3px solid transparent;
            transition: all 0.2s;
        }

        .menu-item:hover {
            background: #fff7ed;
            color: #f97316;
        }

        .menu-item.active {
            background: #fff7ed;
            color: #f97316;
            font-weight: 700;
            border-left-color: #f97316;
        }

        .menu-item.logout {
            color: #ef4444;
        }

        .cart-badge {
            background: #f97316;
            color: #ffffff;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 99px;
        }

        .main-wrapper {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
        }

        .topbar {
            height: 60px;
            background: #ffffff;
            border-bottom: 1px solid #e5e7eb;
            padding: 0 28px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .topbar-title {
            font-size: 14px;
            color: #6b7280;
            font-weight: 600;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .cart-quick-btn {
            text-decoration: none;
            background: #fff7ed;
            color: #ea580c;
            border: 1px solid #fed7aa;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 700;
        }

        .user-pill {
            background: #f9fafb;
            border: 1px solid #e5e7eb;
            padding: 6px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            color: #111827;
        }

        .content {
            padding: 26px 28px;
            flex: 1;
        }

        .alert {
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 14px;
            font-weight: 600;
        }

        .alert-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
        }

        .alert-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .home-grid {
            display: grid;
            grid-template-columns: 1.7fr 1fr;
            gap: 22px;
        }

        .card {
            background: #ffffff;
            border-radius: 14px;
            padding: 26px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
        }

        .welcome-title {
            font-size: 28px;
            font-weight: 800;
            color: #111827;
            line-height: 1.25;
        }

        .welcome-name {
            color: #f97316;
            display: block;
        }

        .news-heading {
            margin-top: 20px;
            padding-bottom: 12px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 15px;
            font-weight: 700;
            color: #374151;
        }

        .news-item {
            padding: 14px 0;
            border-bottom: 1px solid #f1f5f9;
        }

        .news-item:last-child {
            border-bottom: none;
        }

        .news-date {
            font-size: 12px;
            color: #9ca3af;
            margin-bottom: 4px;
        }

        .news-text {
            font-size: 13.5px;
            color: #374151;
            line-height: 1.5;
        }

        .promo-banner {
            background: linear-gradient(160deg, #fb923c, #f97316);
            border-radius: 14px;
            color: #ffffff;
            padding: 32px 24px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
        }

        .milk-icon-box {
            width: 84px;
            height: 84px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.22);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 38px;
            margin-bottom: 18px;
        }

        .promo-banner h3 {
            font-size: 20px;
            margin-bottom: 10px;
        }

        .promo-banner p {
            font-size: 13px;
            opacity: 0.94;
            line-height: 1.5;
            margin-bottom: 20px;
        }

        .btn-white {
            background: #ffffff;
            color: #ea580c;
            padding: 10px 18px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .toolbar h2 {
            font-size: 22px;
            font-weight: 800;
            color: #111827;
        }

        .search-form {
            display: flex;
            gap: 8px;
        }

        .search-form input {
            padding: 9px 12px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            width: 240px;
            font-size: 13.5px;
        }

        .btn-orange {
            background: #f97316;
            color: #ffffff;
            border: none;
            padding: 9px 15px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 13px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }

        .btn-orange:hover {
            background: #ea580c;
        }

        .btn-disabled {
            background: #cbd5e1;
            color: #475569;
            cursor: not-allowed;
        }

        .cat-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 20px;
        }

        .cat-pill {
            padding: 8px 16px;
            border-radius: 99px;
            background: #ffffff;
            border: 1px solid #e5e7eb;
            color: #374151;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }

        .cat-pill.active,
        .cat-pill:hover {
            background: #f97316;
            color: #ffffff;
            border-color: #f97316;
        }

        .product-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: 20px;
        }

        .product-card {
            background: #ffffff;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 3px 12px rgba(15, 23, 42, 0.06);
            display: flex;
            flex-direction: column;
            max-width: 340px;
        }

        .product-img {
            width: 100%;
            height: 210px;
            object-fit: cover;
            background: #f1f5f9;
        }

        .product-img-placeholder {
            width: 100%;
            height: 210px;
            background: #c7c7c7;
            color: #9ca3af;
            font-size: 24px;
            font-weight: 500;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .product-body {
            padding: 16px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }

        .product-title {
            font-size: 17px;
            font-weight: 700;
            color: #111827;
            margin-bottom: 8px;
        }

        .product-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 14px;
        }

        .product-price {
            font-size: 16px;
            font-weight: 800;
            color: #f97316;
        }

        .product-stock {
            font-size: 12px;
            color: #6b7280;
            background: #f3f4f6;
            padding: 4px 10px;
            border-radius: 99px;
        }

        .add-cart-form {
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .add-cart-form input[type="number"] {
            width: 66px;
            padding: 9px 8px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            text-align: center;
            font-size: 14px;
        }

        .add-cart-form button {
            flex: 1;
            padding: 10px 14px;
            font-size: 14px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
        }

        th,
        td {
            padding: 12px 14px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            font-size: 14px;
        }

        th {
            background: #f9fafb;
            color: #4b5563;
            font-size: 12.5px;
            text-transform: uppercase;
        }

        .inline-qty-form {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .qty-input-sm {
            width: 65px;
            padding: 5px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
        }

        .btn-sm {
            padding: 6px 10px;
        }

        .btn-remove-item {
            color: #ef4444;
            font-weight: 700;
            text-decoration: none;
        }

        .cart-summary {
            margin-top: 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .continue-link {
            color: #f97316;
            font-weight: 600;
            text-decoration: none;
        }

        .checkout-area {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .total-label {
            font-size: 16px;
            margin-right: 8px;
        }

        .total-amount {
            color: #ea580c;
            font-size: 20px;
        }

        .inline-form {
            display: inline;
        }

        .btn-checkout {
            padding: 11px 20px;
            font-size: 14px;
        }

        .empty-msg {
            color: #6b7280;
            margin: 16px 0;
        }

        /* Profile & Contact */
        .two-col {
            display: grid;
            grid-template-columns: 1fr 1.2fr;
            gap: 22px;
        }

        .form-group {
            margin-bottom: 14px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #374151;
            margin-bottom: 6px;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            font-size: 14px;
        }

        .form-group input[readonly] {
            background: #f9fafb;
            color: #6b7280;
        }

        .info-line {
            padding: 10px 0;
            border-bottom: 1px solid #f1f5f9;
            font-size: 14px;
        }

        .info-line:last-child {
            border-bottom: none;
        }

        @media (max-width: 960px) {
            body {
                flex-direction: column;
            }

            .sidebar {
                width: 100%;
            }

            .home-grid,
            .two-col {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>

    <aside class="sidebar">
        <div class="sidebar-brand">
            <h1>MILK STORE</h1>
            <p>Hệ thống Quản lý Sữa</p>
        </div>

        <div class="menu-group">
            <div class="menu-label">MENU CHÍNH</div>
            <a href="index.php?page=home" class="menu-item <?= $page === 'home' ? 'active' : '' ?>">
                <span>🏠 Trang chủ</span>
            </a>
            <a href="index.php?page=profile" class="menu-item <?= $page === 'profile' ? 'active' : '' ?>">
                <span>👤 Hồ sơ cá nhân</span>
            </a>
        </div>

        <div class="menu-group">
            <div class="menu-label">QUẢN LÝ SẢN PHẨM</div>
            <a href="index.php?page=products" class="menu-item <?= $page === 'products' ? 'active' : '' ?>">
                <span>📦 Danh sách sản phẩm</span>
            </a>
            <a href="index.php?page=categories" class="menu-item <?= $page === 'categories' ? 'active' : '' ?>">
                <span>🏷️ Loại sữa / Danh mục</span>
            </a>
            <a href="index.php?page=cart" class="menu-item <?= $page === 'cart' ? 'active' : '' ?>">
                <span>🛒 Giỏ hàng</span>
                <span class="cart-badge"><?= $totalCartQty ?></span>
            </a>
        </div>

        <div class="menu-group">
            <div class="menu-label">HỆ THỐNG</div>
            <a href="index.php?page=contact" class="menu-item <?= $page === 'contact' ? 'active' : '' ?>">
                <span>✉️ Liên hệ</span>
            </a>
            <?php if ($isAdminUser): ?>
                <a href="admin/index.php" class="menu-item">
                    <span>⚙️ Trang Quản trị</span>
                </a>
            <?php endif; ?>
            <?php if ($isLoggedIn): ?>
                <a href="logout.php" class="menu-item logout">
                    <span>↪ Đăng xuất</span>
                </a>
            <?php else: ?>
                <a href="login.php" class="menu-item">
                    <span>🔑 Đăng nhập</span>
                </a>
            <?php endif; ?>
        </div>
    </aside>

    <div class="main-wrapper">
        <header class="topbar">
            <div class="topbar-title"><?= htmlspecialchars($currentTitle) ?></div>
            <div class="topbar-right">
                <a href="index.php?page=cart" class="cart-quick-btn">🛒 Giỏ hàng (<?= $totalCartQty ?>)</a>
                <a href="index.php?page=profile" class="user-pill" style="text-decoration:none;">👤 <?= htmlspecialchars($username) ?> (<?= htmlspecialchars($role) ?>)</a>
            </div>
        </header>

        <main class="content">
            <?php if ($message !== ''): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <?php if ($page === 'home'): ?>
                <div class="home-grid">
                    <section class="card">
                        <h2 class="welcome-title">
                            Xin chào,
                            <span class="welcome-name"><?= htmlspecialchars($username) ?></span>
                        </h2>

                        <div class="news-heading">📢 Thông báo mới nhất từ cửa hàng</div>

                        <div class="news-item">
                            <div class="news-date">11/11/2026 08:30</div>
                            <div class="news-text"><strong>[CHƯƠNG TRÌNH KHUYẾN MÃI]</strong> Giảm giá 20% cho tất cả các dòng sữa tươi nguyên chất trong tuần lễ tri ân khách hàng.</div>
                        </div>

                        <div class="news-item">
                            <div class="news-date">05/11/2026 14:15</div>
                            <div class="news-text"><strong>[THÔNG BÁO NHẬP HÀNG]</strong> Đã cập nhật lô hàng sữa bột dinh dưỡng mới về kho, khách hàng có thể đặt mua ngay.</div>
                        </div>

                        <div class="news-item">
                            <div class="news-date">01/11/2026 09:00</div>
                            <div class="news-text"><strong>[HỆ THỐNG]</strong> Cập nhật giao diện quản lý kho và danh mục sản phẩm nhằm tối ưu trải nghiệm người dùng.</div>
                        </div>
                    </section>

                    <aside class="promo-banner">
                        <div class="milk-icon-box">🥛</div>
                        <h3>Milk Products Management</h3>
                        <p>Quản lý sản phẩm, tồn kho và đặt mua các dòng sữa tươi, sữa chua, sữa hạt nhanh chóng, tiện lợi.</p>
                        <a href="index.php?page=products" class="btn-white">Mua sắm ngay →</a>
                    </aside>
                </div>

            <?php elseif ($page === 'profile'): ?>
                <!-- HỒ SƠ CÁ NHÂN -->
                <div class="two-col">
                    <section class="card">
                        <h2 style="margin-bottom:14px;">👤 Thông tin tài khoản</h2>
                        <?php if ($isLoggedIn): ?>
                            <div class="info-line"><strong>Mã người dùng:</strong> #<?= (int) $profileData['UserID'] ?></div>
                            <div class="info-line"><strong>Tên đăng nhập:</strong> <?= htmlspecialchars($profileData['UserName']) ?></div>
                            <div class="info-line"><strong>Họ và tên:</strong> <?= htmlspecialchars($profileData['FullName'] ?: $profileData['UserName']) ?></div>
                            <div class="info-line"><strong>Email:</strong> <?= htmlspecialchars($profileData['Email'] ?: 'Chưa cập nhật') ?></div>
                            <div class="info-line"><strong>Vai trò:</strong> <?= htmlspecialchars($profileData['RoleName'] ?? $role) ?></div>
                            <div class="info-line"><strong>Sản phẩm đang trong giỏ:</strong> <?= $totalCartQty ?> món</div>
                        <?php else: ?>
                            <p class="empty-msg">Bạn chưa đăng nhập tài khoản.</p>
                            <a href="login.php" class="btn-orange">Đăng nhập ngay</a>
                        <?php endif; ?>
                    </section>

                    <section class="card">
                        <h2 style="margin-bottom:14px;">✏️ Cập nhật hồ sơ</h2>
                        <?php if ($isLoggedIn): ?>
                            <form method="POST" action="index.php?page=profile">
                                <div class="form-group">
                                    <label for="username">Tên đăng nhập</label>
                                    <input type="text" id="username" value="<?= htmlspecialchars($profileData['UserName']) ?>" readonly>
                                </div>
                                <div class="form-group">
                                    <label for="fullname">Họ và tên</label>
                                    <input type="text" id="fullname" name="fullname" value="<?= htmlspecialchars($profileData['FullName'] ?? '') ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="email">Địa chỉ Email</label>
                                    <input type="email" id="email" name="email" value="<?= htmlspecialchars($profileData['Email'] ?? '') ?>" required>
                                </div>
                                <button type="submit" name="update_profile" class="btn-orange">Lưu thay đổi</button>
                            </form>
                        <?php else: ?>
                            <p class="empty-msg">Vui lòng đăng nhập để chỉnh sửa thông tin hồ sơ cá nhân.</p>
                        <?php endif; ?>
                    </section>
                </div>

            <?php elseif ($page === 'contact'): ?>
                <!-- LIÊN HỆ -->
                <div class="two-col">
                    <section class="card">
                        <h2 style="margin-bottom:14px;">🏪 Thông tin liên hệ MILK STORE</h2>
                        <div class="info-line"><strong>Địa chỉ:</strong> Khu vực Từ Liêm, Hà Nội, Việt Nam</div>
                        <div class="info-line"><strong>Hotline hỗ trợ:</strong> 1900 6868</div>
                        <div class="info-line"><strong>Email CSKH:</strong> support@milkstore.local</div>
                        <div class="info-line"><strong>Giờ mở cửa:</strong> 07:00 – 21:30 (Thứ 2 – Chủ nhật)</div>
                    </section>

                    <section class="card">
                        <h2 style="margin-bottom:14px;">✉️ Gửi tin nhắn cho cửa hàng</h2>

                        <?php if ($contactSuccess !== ''): ?>
                            <div class="alert alert-success"><?= htmlspecialchars($contactSuccess) ?></div>
                        <?php endif; ?>

                        <?php if ($contactError !== ''): ?>
                            <div class="alert alert-error"><?= htmlspecialchars($contactError) ?></div>
                        <?php endif; ?>

                        <form method="POST" action="index.php?page=contact">
                            <div class="form-group">
                                <label for="sender_name">Họ và tên</label>
                                <input type="text" id="sender_name" name="sender_name" value="<?= htmlspecialchars($isLoggedIn ? ($profileData['FullName'] ?: $username) : '') ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="sender_email">Email liên hệ</label>
                                <input type="email" id="sender_email" name="sender_email" value="<?= htmlspecialchars($isLoggedIn ? ($profileData['Email'] ?? '') : '') ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="sender_subject">Chủ đề</label>
                                <input type="text" id="sender_subject" name="sender_subject" placeholder="Ví dụ: Tư vấn đặt sữa số lượng lớn">
                            </div>
                            <div class="form-group">
                                <label for="sender_message">Nội dung</label>
                                <textarea id="sender_message" name="sender_message" rows="4" placeholder="Nhập nội dung cần hỗ trợ..." required></textarea>
                            </div>
                            <button type="submit" name="send_contact" class="btn-orange">Gửi liên hệ</button>
                        </form>
                    </section>
                </div>

            <?php elseif ($page === 'products' || $page === 'categories'): ?>
                <div class="card">
                    <div class="toolbar">
                        <h2><?= $page === 'categories' ? 'Loại sữa / Danh mục sản phẩm' : 'Danh sách sản phẩm sữa' ?></h2>
                        <form method="GET" action="index.php" class="search-form">
                            <input type="hidden" name="page" value="<?= htmlspecialchars($page) ?>">
                            <input type="text" name="q" value="<?= htmlspecialchars($keyword) ?>" placeholder="Tìm tên sữa hoặc mô tả...">
                            <button type="submit" class="btn-orange">Tìm kiếm</button>
                        </form>
                    </div>

                    <?php if ($page === 'categories'): ?>
                        <div class="cat-pills">
                            <a href="index.php?page=categories" class="cat-pill <?= $category === '' ? 'active' : '' ?>">Tất cả</a>
                            <a href="index.php?page=categories&cat=Sữa tươi" class="cat-pill <?= $category === 'Sữa tươi' ? 'active' : '' ?>">Sữa tươi</a>
                            <a href="index.php?page=categories&cat=Sữa chua" class="cat-pill <?= $category === 'Sữa chua' ? 'active' : '' ?>">Sữa chua</a>
                            <a href="index.php?page=categories&cat=Sữa hạt" class="cat-pill <?= $category === 'Sữa hạt' ? 'active' : '' ?>">Sữa hạt</a>
                            <a href="index.php?page=categories&cat=Phomat" class="cat-pill <?= $category === 'Phomat' ? 'active' : '' ?>">Phomat / Bơ</a>
                        </div>
                    <?php endif; ?>

                    <?php if (count($products) > 0): ?>
                        <div class="product-grid">
                            <?php foreach ($products as $item): ?>
                                <?php
                                    $imgPath = 'uploads/' . ($item['milkproduct_img'] ?? '');
                                    $hasImg  = !empty($item['milkproduct_img']) && $item['milkproduct_img'] !== 'default-milk.jpg' && file_exists($imgPath);
                                    $stock   = (int) $item['quantity'];
                                ?>
                                <article class="product-card">
                                    <?php if ($hasImg): ?>
                                        <img src="<?= htmlspecialchars($imgPath) ?>" alt="<?= htmlspecialchars($item['milkproduct_name']) ?>" class="product-img">
                                    <?php else: ?>
                                        <div class="product-img-placeholder">Milk Product</div>
                                    <?php endif; ?>

                                    <div class="product-body">
                                        <h3 class="product-title"><?= htmlspecialchars($item['milkproduct_name']) ?></h3>

                                        <div class="product-row">
                                            <span class="product-price"><?= number_format((float) $item['milkproduct_price'], 0, ',', '.') ?> đ</span>
                                            <span class="product-stock"><?= $stock > 0 ? "Còn $stock" : "Hết hàng" ?></span>
                                        </div>

                                        <?php if ($stock > 0): ?>
                                            <form method="POST" action="index.php?page=<?= htmlspecialchars($page) ?>" class="add-cart-form">
                                                <input type="hidden" name="return_page" value="<?= htmlspecialchars($page) ?>">
                                                <input type="hidden" name="milkproduct_id" value="<?= (int) $item['milkproduct_id'] ?>">
                                                <input type="number" name="buy_qty" value="1" min="1" max="<?= $stock ?>" required>
                                                <button type="submit" name="add_to_cart" class="btn-orange">+ Thêm giỏ</button>
                                            </form>
                                        <?php else: ?>
                                            <button type="button" class="btn-orange btn-disabled" disabled>Hết hàng</button>
                                        <?php endif; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="empty-msg">Chưa có sản phẩm nào phù hợp trong danh mục này.</p>
                    <?php endif; ?>
                </div>

            <?php elseif ($page === 'cart'): ?>
                <div class="card">
                    <h2>🛒 Giỏ hàng của bạn</h2>

                    <?php if (!empty($_SESSION['cart'])): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>Sản phẩm</th>
                                    <th>Đơn giá</th>
                                    <th>Số lượng</th>
                                    <th>Thành tiền</th>
                                    <th>Thao tác</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($_SESSION['cart'] as $pid => $cItem): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($cItem['name']) ?></strong></td>
                                        <td><?= number_format((float) $cItem['price'], 0, ',', '.') ?> đ</td>
                                        <td>
                                            <form method="POST" action="index.php?page=cart" class="inline-qty-form">
                                                <input type="hidden" name="milkproduct_id" value="<?= (int) $pid ?>">
                                                <input type="number" name="qty" value="<?= (int) $cItem['qty'] ?>" min="0" class="qty-input-sm">
                                                <button type="submit" name="update_cart" class="btn-orange btn-sm">Cập nhật</button>
                                            </form>
                                        </td>
                                        <td><strong><?= number_format((float) ($cItem['price'] * $cItem['qty']), 0, ',', '.') ?> đ</strong></td>
                                        <td>
                                            <a href="index.php?remove_cart=<?= (int) $pid ?>" class="btn-remove-item">Xóa</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <div class="cart-summary">
                            <a href="index.php?page=products" class="continue-link">← Tiếp tục chọn sản phẩm</a>
                            <div class="checkout-area">
                                <span class="total-label">
                                    Tổng thanh toán: <strong class="total-amount"><?= number_format((float) $totalCartPrice, 0, ',', '.') ?> đ</strong>
                                </span>
                                <form method="POST" action="index.php?page=cart" class="inline-form">
                                    <button type="submit" name="checkout" class="btn-orange btn-checkout">
                                        <?= $isLoggedIn ? 'Xác nhận đặt hàng' : 'Đăng nhập để đặt hàng' ?>
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php else: ?>
                        <p class="empty-msg">Giỏ hàng của bạn hiện đang trống.</p>
                        <a href="index.php?page=products" class="btn-orange">Xem danh sách sản phẩm</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>

</body>
</html>
