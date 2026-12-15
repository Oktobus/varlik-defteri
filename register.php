<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

requireGuest();

$errors = [];
$old = ['full_name' => '', 'username' => '', 'email' => ''];

$ip = getClientIp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Güvenlik doğrulaması başarısız oldu. Lütfen formu tekrar gönderin.';
    } elseif (!rateLimitHit('register', 5, 600)) {
        // Otomatik hesap açma (bot) saldırılarına karşı: 10 dakikada en fazla 5 deneme
        $errors[] = 'Çok fazla kayıt denemesi yaptınız. Lütfen birkaç dakika sonra tekrar deneyin.';
    } else {
        $fullName  = trim($_POST['full_name'] ?? '');
        $username  = trim($_POST['username'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $password  = $_POST['password'] ?? '';
        $password2 = $_POST['password_confirm'] ?? '';

        $old = ['full_name' => $fullName, 'username' => $username, 'email' => $email];

        if ($fullName === '' || mb_strlen($fullName) < 3 || mb_strlen($fullName) > 150) {
            $errors[] = 'Lütfen adınızı ve soyadınızı eksiksiz girin (3-150 karakter).';
        }
        if (strlen($password) > 1024) {
            $errors[] = 'Parola çok uzun.';
        }
        if (mb_strlen($email) > 150) {
            $errors[] = 'E-posta adresi çok uzun.';
        }
        if (!isValidUsernameFormat($username)) {
            $errors[] = 'Kullanıcı adı 3-20 karakter olmalı ve sadece harf, rakam, alt çizgi içermelidir.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Geçerli bir e-posta adresi girin.';
        }
        if (!isStrongPassword($password)) {
            $errors[] = 'Parola en az 8 karakter olmalı ve en az bir harf ile bir rakam içermelidir.';
        }
        if ($password !== $password2) {
            $errors[] = 'Girdiğiniz parolalar birbiriyle eşleşmiyor.';
        }
        if (empty($errors) && isUsernameTaken($pdo, $username)) {
            $errors[] = 'Bu kullanıcı adı zaten alınmış, lütfen başka bir kullanıcı adı seçin.';
        }
        if (empty($errors) && isEmailTaken($pdo, $email)) {
            $errors[] = 'Bu e-posta adresi ile zaten bir hesap bulunuyor.';
        }

        if (empty($errors)) {
            $hashed = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $stmt = $pdo->prepare(
                'INSERT INTO users
                    (username, email, password, full_name, profile_photo, role, status,
                     last_login_log, remember_token, pin_code, pin_enabled, profile_update_log,
                     email_verified_at, created_at)
                 VALUES
                    (:username, :email, :password, :full_name, NULL, "user", "active",
                     NULL, NULL, NULL, 0, NULL,
                     NULL, NOW())'
            );
            try {
                $stmt->execute([
                    'username'  => $username,
                    'email'     => $email,
                    'password'  => $hashed,
                    'full_name' => $fullName,
                ]);
                $_SESSION['flash_success'] = 'Hesabınız başarıyla oluşturuldu. Şimdi giriş yapabilirsiniz.';
                header('Location: login');
                exit;
            } catch (PDOException $ex) {
                error_log('Kayıt hatası: ' . $ex->getMessage());
                $driverErrorCode = $ex->errorInfo[1] ?? null;
                if ($driverErrorCode === 1062) {
                    // Gerçek bir UNIQUE ihlali (nadir bir yarış durumu — ön kontrolden sonra biri aynı anda kayıt oldu)
                    $errors[] = 'Bu kullanıcı adı veya e-posta zaten kullanılıyor.';
                } else {
                    // Ayrıntı yalnızca sunucu günlüğüne yazılır; ziyaretçiye
                    // veritabanı/dosya yapısı hakkında bilgi verilmez.
                    $errors[] = 'Kayıt sırasında beklenmeyen bir hata oluştu. Lütfen daha sonra tekrar deneyin.';
                }
            }
        }
    }
}

$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Kayıt Ol · Varlık Defteri</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/mobil.css') ?>">
</head>
<body>
<div class="auth-shell">
  <div class="auth-card">

    <div class="auth-logo">
      <img src="assets/img/logo.png" alt="Varlık Defteri">
      <div class="app-name">Varlık Defteri</div>
      <div class="app-tag">Yeni hesap oluşturun</div>
    </div>

    <h2>Kayıt Ol</h2>
    <p class="subtitle">Birkaç saniyede hesabınızı oluşturun.</p>

    <?php if (!empty($errors)): ?>
      <div class="alert error">
        <div>
          <?php foreach ($errors as $err): ?>
            <div><?= e($err) ?></div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <form id="register-form" method="POST" action="register" autocomplete="off" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

      <div class="field">
        <label for="full_name">Ad Soyad</label>
        <input type="text" id="full_name" name="full_name" placeholder="Adınız Soyadınız" value="<?= e($old['full_name']) ?>" required maxlength="150">
      </div>

      <div class="field">
        <label for="username">Kullanıcı Adı</label>
        <input type="text" id="username" name="username" placeholder="kullanici_adi" value="<?= e($old['username']) ?>" required maxlength="20" autocomplete="off">
        <div class="field-hint muted" id="username-hint"></div>
      </div>

      <div class="field">
        <label for="email">E-posta</label>
        <input type="email" id="email" name="email" placeholder="ornek@eposta.com" value="<?= e($old['email']) ?>" required maxlength="150">
      </div>

      <div class="field">
        <label for="password">Parola</label>
        <div class="field-input-wrap">
          <input type="password" id="password" name="password" placeholder="En az 8 karakter" required minlength="8">
          <button type="button" class="toggle-pass" data-target="password">GÖSTER</button>
        </div>
        <div class="strength-meter"><span></span><span></span><span></span><span></span></div>
        <div class="field-hint muted" id="strength-hint"></div>
      </div>

      <div class="field">
        <label for="password_confirm">Parola Tekrar</label>
        <div class="field-input-wrap">
          <input type="password" id="password_confirm" name="password_confirm" placeholder="Parolanızı tekrar girin" required minlength="8">
          <button type="button" class="toggle-pass" data-target="password_confirm">GÖSTER</button>
        </div>
        <div class="field-hint muted" id="confirm-hint"></div>
      </div>

      <button type="submit" class="btn" style="margin-top:6px;">Hesap Oluştur</button>
    </form>

    <div class="switch-link">
      Zaten bir hesabınız var mı? <a href="login">Giriş yapın</a>
    </div>
  </div>
</div>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
</body>
</html>
