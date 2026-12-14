<?php
session_start();
require_once '../db.php';
// 1. Bắt buộc đăng nhập
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// 2. Xác minh lại quyền Admin trực tiếp từ database (chặn Customer gõ URL trực tiếp)
$uid = (int) $_SESSION['user_id'];
$roleCheck = $conn->prepare("
    SELECT u.RoleID, r.RoleName
    FROM users u
    JOIN roles r ON u.RoleID = r.RoleID
    WHERE u.UserID = ?
    LIMIT 1
");
$isAdmin = false;
if ($roleCheck) {
    $roleCheck->bind_param("i", $uid);
    $roleCheck->execute();
    $roleRow = $roleCheck->get_result()->fetch_assoc();
    $roleCheck->close();

    if ($roleRow && ((int)$roleRow['RoleID'] === 1 || strcasecmp($roleRow['RoleName'], 'Admin') === 0)) {
        $isAdmin = true;
    }
}

if (!$isAdmin) {
    // Customer hoặc tài khoản không phải Admin bị chặn ngay lập tức
    header("Location: ../index.php?err=forbidden");
    exit;
}

// 3. Kiểm tra đăng nhập
if (!isset($_SESSION['user_id'])) {
    header("Location: ../login.php");
    exit;
}

// 4. Kiểm tra quyền Admin
if (!isset($_SESSION['role']) || strcasecmp($_SESSION['role'], 'Admin') !== 0) {
    header("Location: ../index.php");
    exit;
}

$username = $_SESSION['username'] ?? 'Admin';
$activeTab = ($_GET['tab'] ?? 'products') === 'warehouse' ? 'warehouse' : 'products';
$message = '';
$error = '';

// 3. Xử lý thêm sản phẩm mới vào bảng milk_products
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_product'])) {
    $name = trim($_POST['milkproduct_name'] ?? '');
    $price = (int) ($_POST['milkproduct_price'] ?? 0);
    $quantity = (int) ($_POST['quantity'] ?? 0);
    $description = trim($_POST['milkproduct_description'] ?? '');
    $imgName = 'default-milk.jpg';

    if (isset($_FILES['milkproduct_img']) && $_FILES['milkproduct_img']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = '../uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $ext = strtolower(pathinfo($_FILES['milkproduct_img']['name'], PATHINFO_EXTENSION));
        $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

        if (!in_array($ext, $allowedExt, true)) {
            $error = 'Chỉ chấp nhận file ảnh JPG, JPEG, PNG, WEBP hoặc GIF.';
        } else {
            $newFileName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $_FILES['milkproduct_img']['name']);
            if (move_uploaded_file($_FILES['milkproduct_img']['tmp_name'], $uploadDir . $newFileName)) {
                $imgName = $newFileName;
            } else {
                $error = 'Không thể lưu file ảnh lên máy chủ.';
            }
        }
    }

    if ($error === '') {
        if ($name === '' || $price <= 0 || $quantity < 0) {
            $error = 'Vui lòng nhập Tên sản phẩm, Giá bán (> 0) và Số lượng tồn (>= 0) hợp lệ.';
        } else {
            $stmt = $conn->prepare("
                INSERT INTO milk_products (milkproduct_name, milkproduct_price, quantity, milkproduct_img, milkproduct_description)
                VALUES (?, ?, ?, ?, ?)
            ");
            if ($stmt) {
                $stmt->bind_param("siiss", $name, $price, $quantity, $imgName, $description);
                if ($stmt->execute()) {
                    header("Location: index.php?tab=products&msg=added");
                    exit;
                } else {
                    $error = 'Không thể thêm sản phẩm: ' . $stmt->error;
                }
                $stmt->close();
            } else {
                $error = 'Lỗi truy vấn cơ sở dữ liệu: ' . $conn->error;
            }
        }
    }
}

// 4. Xử lý cập nhật số lượng tồn kho tại tab KHO HÀNG
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_stock'])) {
    $productId = (int) ($_POST['milkproduct_id'] ?? 0);
    $newQuantity = (int) ($_POST['quantity'] ?? -1);

    if ($productId > 0 && $newQuantity >= 0) {
        $stmt = $conn->prepare("UPDATE milk_products SET quantity = ? WHERE milkproduct_id = ?");
        if ($stmt) {
            $stmt->bind_param("ii", $newQuantity, $productId);
            if ($stmt->execute()) {
                header("Location: index.php?tab=warehouse&msg=stock_updated");
                exit;
            } else {
                $error = 'Không thể cập nhật tồn kho: ' . $stmt->error;
            }
            $stmt->close();
        }
    } else {
        $error = 'Số lượng tồn kho phải lớn hơn hoặc bằng 0.';
    }
}

// 5. Xử lý xóa sản phẩm theo milkproduct_id
if (isset($_GET['delete_id'])) {
    $delete_id = (int) $_GET['delete_id'];
    if ($delete_id > 0) {
        $stmt = $conn->prepare("DELETE FROM milk_products WHERE milkproduct_id = ?");
        if ($stmt) {
            $stmt->bind_param("i", $delete_id);
            if ($stmt->execute()) {
                header("Location: index.php?tab=products&msg=deleted");
                exit;
            } else {
                $error = 'Không thể xóa sản phẩm: ' . $stmt->error;
            }
            $stmt->close();
        }
    }
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'added') {
        $message = 'Đã thêm sản phẩm mới thành công!';
    } elseif ($_GET['msg'] === 'deleted') {
        $message = 'Đã xóa sản phẩm thành công!';
    } elseif ($_GET['msg'] === 'stock_updated') {
        $message = 'Đã cập nhật số lượng tồn kho thành công!';
    }
}

// 6. Lấy danh sách sản phẩm từ bảng milk_products
$products = [];
$sql = "SELECT milkproduct_id, milkproduct_name, milkproduct_price, quantity, milkproduct_img, milkproduct_description
        FROM milk_products
        ORDER BY milkproduct_id ASC";
$result = $conn->query($sql);
if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $products[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $activeTab === 'warehouse' ? 'Quản lý Kho lưu trữ & Tồn kho' : 'Quản lý Danh mục Sản phẩm' ?> - Admin</title>
    <link rel="stylesheet" href="style_admin.css">
    <style>
        .badge {
            display: inline-block;
            padding: 5px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
        }
        .badge-ok { background-color: #dcfce7; color: #15803d; }
        .badge-low { background-color: #fee2e2; color: #b91c1c; }
        .badge-out { background-color: #e2e8f0; color: #475569; }
        .stock-form { display: inline-flex; align-items: center; gap: 6px; }
        .stock-form input[type="number"] {
            width: 76px;
            padding: 6px 8px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 13px;
        }
        .btn-save-stock {
            padding: 6px 11px;
            background-color: #0284c7;
            color: #fff;
            border: none;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-save-stock:hover { background-color: #0369a1; }
    </style>
</head>
<body>

    <header class="navbar">
        <a href="index.php?tab=products" class="brand">QUẢN LÝ APP</a>

        <nav class="nav-links">
            <a href="index.php?tab=products" class="<?= $activeTab === 'products' ? 'active' : '' ?>">SẢN PHẨM</a>
            <a href="index.php?tab=warehouse" class="<?= $activeTab === 'warehouse' ? 'active' : '' ?>">KHO HÀNG</a>
            <a href="../index.php">TRANG KHÁCH</a>
        </nav>

        <div class="user-actions">
            <span class="greeting">Xin chào, <?= htmlspecialchars($username) ?></span>
            <a href="../logout.php" class="btn-logout">Đăng xuất</a>
        </div>
    </header>

    <div class="banner">
        <?= $activeTab === 'warehouse' ? 'Quản lý Kho lưu trữ & Tồn kho' : 'Quản lý Danh mục Sản phẩm' ?>
    </div>

    <main class="container">
        <?php if ($message !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($activeTab === 'products'): ?>
            <!-- TAB 1: DANH MỤC SẢN PHẨM -->
            <section class="card">
                <div class="card-header">
                    <h2>Danh sách Sản phẩm</h2>
                    <button type="button" class="btn-add" onclick="openModal()">+ Thêm sản phẩm</button>
                </div>

                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Mã SP</th>
                                <th>Ảnh</th>
                                <th>Tên sản phẩm</th>
                                <th>Mô tả</th>
                                <th>Số lượng</th>
                                <th>Giá bán (VNĐ)</th>
                                <th>Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($products) > 0): ?>
                                <?php foreach ($products as $item): ?>
                                    <tr>
                                        <td>SP<?= str_pad((string)$item['milkproduct_id'], 3, '0', STR_PAD_LEFT) ?></td>
                                        <td>
                                            <?php if (!empty($item['milkproduct_img']) && file_exists('../uploads/' . $item['milkproduct_img'])): ?>
                                                <img src="../uploads/<?= htmlspecialchars($item['milkproduct_img']) ?>"
                                                     alt="<?= htmlspecialchars($item['milkproduct_name']) ?>"
                                                     style="width: 50px; height: 50px; object-fit: cover; border-radius: 6px;">
                                            <?php else: ?>
                                                <span><?= htmlspecialchars($item['milkproduct_img'] ?? 'N/A') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($item['milkproduct_name']) ?></td>
                                        <td><?= htmlspecialchars($item['milkproduct_description'] ?? '') ?></td>
                                        <td><?= (int)$item['quantity'] ?></td>
                                        <td><?= number_format((float)$item['milkproduct_price'], 0, ',', '.') ?> đ</td>
                                        <td>
                                            <a href="index.php?tab=products&delete_id=<?= (int)$item['milkproduct_id'] ?>"
                                               class="btn-delete"
                                               onclick="return confirm('Bạn có chắc muốn xóa sản phẩm này không?');">Xóa</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="empty-row">Chưa có sản phẩm nào trong danh mục.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php else: ?>
            <!-- TAB 2: KHO HÀNG & TỒN KHO -->
            <section class="card">
                <div class="card-header">
                    <h2>Báo cáo Tồn kho Tổng hợp</h2>
                </div>

                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Mã SP</th>
                                <th>Tên sản phẩm</th>
                                <th>Số lượng tồn</th>
                                <th>Trạng thái kho</th>
                                <th>Cập nhật tồn kho</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($products) > 0): ?>
                                <?php foreach ($products as $item): ?>
                                    <?php
                                        $qty = (int)$item['quantity'];
                                        if ($qty <= 0) {
                                            $statusText = 'Hết hàng';
                                            $statusClass = 'badge-out';
                                        } elseif ($qty <= 50) {
                                            $statusText = 'Sắp hết hàng';
                                            $statusClass = 'badge-low';
                                        } else {
                                            $statusText = 'Còn hàng';
                                            $statusClass = 'badge-ok';
                                        }
                                    ?>
                                    <tr>
                                        <td>SP<?= str_pad((string)$item['milkproduct_id'], 3, '0', STR_PAD_LEFT) ?></td>
                                        <td><?= htmlspecialchars($item['milkproduct_name']) ?></td>
                                        <td><strong><?= $qty ?></strong></td>
                                        <td><span class="badge <?= $statusClass ?>"><?= $statusText ?></span></td>
                                        <td>
                                            <form method="POST" action="index.php?tab=warehouse" class="stock-form">
                                                <input type="hidden" name="milkproduct_id" value="<?= (int)$item['milkproduct_id'] ?>">
                                                <input type="number" name="quantity" value="<?= $qty ?>" min="0" required>
                                                <button type="submit" name="update_stock" class="btn-save-stock">Lưu</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="empty-row">Chưa có dữ liệu tồn kho trong hệ thống.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <!-- Modal Thêm sản phẩm -->
    <div class="modal-backdrop" id="addProductModal">
        <div class="modal">
            <h3>Thêm sản phẩm mới</h3>
            <form method="POST" action="index.php?tab=products" enctype="multipart/form-data">
                <div class="form-group">
                    <label for="milkproduct_name">Tên sản phẩm</label>
                    <input type="text" id="milkproduct_name" name="milkproduct_name" placeholder="Ví dụ: Sữa tươi tiệt trùng 1L" required>
                </div>

                <div class="form-group">
                    <label for="milkproduct_price">Giá bán (VNĐ)</label>
                    <input type="number" id="milkproduct_price" name="milkproduct_price" min="1" step="100" placeholder="Ví dụ: 35000" required>
                </div>

                <div class="form-group">
                    <label for="quantity">Số lượng tồn kho</label>
                    <input type="number" id="quantity" name="quantity" min="0" step="1" placeholder="Ví dụ: 120" required>
                </div>

                <div class="form-group">
                    <label for="milkproduct_img">Hình ảnh sản phẩm</label>
                    <input type="file" id="milkproduct_img" name="milkproduct_img" accept="image/*">
                </div>

                <div class="form-group">
                    <label for="milkproduct_description">Mô tả</label>
                    <input type="text" id="milkproduct_description" name="milkproduct_description" placeholder="Ví dụ: Sữa tươi nguyên chất ít đường">
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeModal()">Hủy</button>
                    <button type="submit" name="add_product" class="btn-submit">Lưu sản phẩm</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const modal = document.getElementById('addProductModal');

        function openModal() {
            if (modal) modal.classList.add('show');
        }

        function closeModal() {
            if (modal) modal.classList.remove('show');
        }

        if (modal) {
            modal.addEventListener('click', function (e) {
                if (e.target === modal) {
                    closeModal();
                }
            });
        }
    </script>
</body>
</html>
