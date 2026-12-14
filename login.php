<?php
include 'db.php';
session_start();

$redirectUrl = 'index.php';

if (isset($_POST['login'])) {
    $username = trim($_POST['username'] ?? '');
    $rawPassword = $_POST['password'] ?? '';

    if ($username === '' || $rawPassword === '') {
        $error = "Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu!";
    } else {
        $stmt = $conn->prepare("
            SELECT u.UserID, u.UserName, u.Password, u.RoleID, r.RoleName
            FROM users u
            JOIN roles r ON u.RoleID = r.RoleID
            WHERE u.UserName = ?
            LIMIT 1
        ");

        if (!$stmt) {
            $error = "Lỗi truy vấn hệ thống: " . $conn->error;
        } else {
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result && $result->num_rows === 1) {
                $user = $result->fetch_assoc();
                $storedHash = $user['Password'];
                $isValidPassword = false;

                // Hỗ trợ cả mật khẩu tạo bằng password_hash() và mật khẩu cũ md5()
                if (password_verify($rawPassword, $storedHash)) {
                    $isValidPassword = true;
                } elseif (hash_equals($storedHash, md5($rawPassword))) {
                    $isValidPassword = true;
                    // Nâng cấp hash MD5 cũ sang password_hash() sau khi đăng nhập đúng
                    $newHash = password_hash($rawPassword, PASSWORD_DEFAULT);
                    $upStmt = $conn->prepare("UPDATE users SET Password = ? WHERE UserID = ?");
                    if ($upStmt) {
                        $upStmt->bind_param("si", $newHash, $user['UserID']);
                        $upStmt->execute();
                        $upStmt->close();
                    }
                }

                if ($isValidPassword) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['UserID'];
                    $_SESSION['username'] = $user['UserName'];
                    $_SESSION['role_id'] = (int)$user['RoleID'];
                    $_SESSION['role'] = $user['RoleName']; // 'Admin' hoặc 'Customer'

                    // Điều hướng tới 2 trang khác nhau theo role
                    if (strcasecmp($user['RoleName'], 'Admin') === 0 || (int)$user['RoleID'] === 1) {
                        $redirectUrl = 'admin/index.php'; // Trang dành cho Admin
                    } else {
                        $redirectUrl = 'index.php'; // Trang dành cho Customer
                    }

                    $success = "Đăng nhập thành công!";
                } else {
                    $error = "Sai tên đăng nhập hoặc mật khẩu!";
                }
            } else {
                $error = "Sai tên đăng nhập hoặc mật khẩu!";
            }

            $stmt->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="UTF-8">
<title>Đăng nhập</title>
<link rel="stylesheet" href="style.css">
<style>
.toast {
  visibility: hidden; background: #4CAF50; color: white; padding: 12px 20px;
  border-radius: 8px; position: fixed; bottom: 30px; left: 50%;
  transform: translateX(-50%); opacity: 0; transition: opacity .5s; font-weight: 600; z-index: 1000;
}
.toast.show { visibility: visible; opacity: 1; }
.toast.error { background: #f44336; }
</style>
</head>
<body>
<div class="form-container">
  <h2>Login Account</h2>
  <form method="POST">
    <label>UserName:</label>
    <input type="text" name="username" required>

    <label>Password:</label>
    <input type="password" name="password" required>

    <button type="submit" name="login">Login</button>
  </form>
  <p>Chưa có tài khoản? <a href="register.php">Đăng ký ngay</a></p>
</div>

<div id="toast" class="toast"></div>

<script>
function showToast(msg, err=false){
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.className = "toast show" + (err ? " error" : "");
  setTimeout(()=>t.className="toast", 3000);
}
<?php if(isset($success)){ ?>
showToast(<?= json_encode($success) ?>);
setTimeout(()=>{window.location = <?= json_encode($redirectUrl) ?>;}, 1200);
<?php } elseif(isset($error)){ ?>
showToast(<?= json_encode($error) ?>, true);
<?php } ?>
</script>
</body>
</html>
