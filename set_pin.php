<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

requireLogin();

$stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    header('Location: logout');
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
    } else {
        $pin  = $_POST['pin'] ?? '';
        $pin2 = $_POST['pin_confirm'] ?? '';

        if (!isValidPinFormat($pin)) {
            $errors[] = 'PIN kodu tam olarak 6 rakamdan oluşmalıdır.';
        } elseif ($pin !== $pin2) {
            $errors[] = 'Girdiğiniz PIN kodları eşleşmiyor.';
        } elseif (preg_match('/^(\d)\1{5}$/', $pin) || in_array($pin, ['123456', '654321', '012345'], true)) {
            $errors[] = 'Lütfen daha güvenli bir PIN seçin (ör. 111111 veya 123456 gibi kolay tahmin edilen kodlardan kaçının).';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET pin_code = :pin, pin_enabled = 1 WHERE id = :id');
            $stmt->execute(['pin' => hashPin($pin), 'id' => $user['id']]);

            // Fotoğraf anahtarını yeni PIN ile de sarmala (PIN girişinde çözülebilsin)
            avatarWrapForPin($pdo, (int) $user['id'], $pin);

            setDeviceTrustCookie($pdo, (int) $user['id']);
            addProfileUpdateLogEntry($pdo, (int) $user['id'], '6 haneli hızlı giriş PIN kodu oluşturuldu', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');

            header('Location: dashboard');
            exit;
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
<title>PIN Oluştur · Varlık Defteri</title>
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
    </div>

    <h2>6 Haneli PIN Oluştur</h2>
    <p class="subtitle">Bundan sonra bu cihazda hızlı giriş için sadece bu PIN kodunu kullanacaksınız. PIN'i yalnızca ana şifrenizle değiştirebilirsiniz.</p>

    <?php if (!empty($errors)): ?>
      <div class="alert error">
        <div><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
      </div>
    <?php endif; ?>

    <form method="POST" action="set_pin">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

      <div class="field">
        <label>Yeni PIN</label>
        <div class="pin-boxes" data-hidden-input="pin-hidden-1">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
        </div>
        <input type="hidden" name="pin" id="pin-hidden-1">
      </div>

      <div class="field">
        <label>PIN Tekrar</label>
        <div class="pin-boxes" data-hidden-input="pin-hidden-2">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
          <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
        </div>
        <input type="hidden" name="pin_confirm" id="pin-hidden-2">
      </div>

      <button type="submit" class="btn" style="margin-top:10px;">PIN'i Kaydet</button>
    </form>
  </div>
</div>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
</body>
</html>
