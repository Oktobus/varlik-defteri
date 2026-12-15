<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

// Bu ekran sadece az önce ana şifreyle giriş yapmış bir oturum için anlamlıdır
requireLogin();

$stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    header('Location: logout');
    exit;
}

// Cihaz zaten bu kullanıcı için güvenilirse tekrar sormaya gerek yok
$trusted = getTrustedDeviceUser($pdo);
if ($trusted && (int) $trusted['id'] === (int) $user['id']) {
    header('Location: dashboard');
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'decline') {
            // Kullanıcı "bu ben değilim / bu cihazı hatırlama" dedi -> hiçbir şey kaydetme
            header('Location: dashboard');
            exit;
        }

        if ($action === 'approve') {
            if (empty($user['pin_code'])) {
                // Bu hesapta henüz PIN yok -> önce PIN oluşturması gerekiyor
                header('Location: set_pin');
                exit;
            }
            // PIN zaten var, sadece bu cihazı güvenilir işaretle
            setDeviceTrustCookie($pdo, (int) $user['id']);
            addProfileUpdateLogEntry($pdo, (int) $user['id'], 'Cihaz güvenilir olarak işaretlendi (hızlı PIN girişi etkin)', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');
            header('Location: dashboard');
            exit;
        }
    }
}

$csrfToken = generateCsrfToken();
$initials = mb_strtoupper(mb_substr($user['full_name'], 0, 1));
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Kimlik Onayı · Varlık Defteri</title>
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

    <?php if (!empty($errors)): ?>
      <div class="alert error">
        <div><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
      </div>
    <?php endif; ?>

    <div class="identity-avatar">
      <?php if (hasViewableAvatar($user)): ?>
        <img src="<?= e(avatarUrl($user)) ?>" alt="Profil fotoğrafı">
      <?php else: ?>
        <?= e($initials) ?>
      <?php endif; ?>
    </div>
    <div class="identity-name"><?= e($user['full_name']) ?></div>
    <div class="identity-username">@<?= e($user['username']) ?></div>

    <p class="subtitle" style="margin-bottom:22px;">Bu hesap size mi ait? Onaylarsanız bu cihazı güvenilir olarak işaretleriz ve bir sonraki girişte sadece 6 haneli PIN kodunuzu kullanabilirsiniz.</p>

    <form method="POST" action="confirm_identity">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <div class="btn-row">
        <button type="submit" name="action" value="decline" class="btn btn-secondary">Hayır, bu ben değilim</button>
        <button type="submit" name="action" value="approve" class="btn">Evet, onaylıyorum</button>
      </div>
    </form>
  </div>
</div>
</body>
</html>
