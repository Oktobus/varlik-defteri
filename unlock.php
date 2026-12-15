<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

// Bu sayfa kendine özgü bir erişim kuralına sahiptir (requireLogin/requireGuest kullanmaz):
// oturum yoksa login.php'ye, kilitli değilse dashboard.php'ye yönlendirir.
// Oturum yoksa veya düştüyse: cihaz hâlâ güvenilirse 6 haneli PIN ekranına,
// değilse ana şifre ekranına gidilir. (Ana şifre yalnızca kullanıcı kendisi
// çıkış yaptıysa ya da hesaba başka cihazdan girildiyse sorulur.)
if (empty($_SESSION['user_id'])) {
    redirectToAuthScreen($pdo);
}
if (!sessionStillValid($pdo)) {
    redirectToAuthScreen($pdo);
}
if (empty($_SESSION['locked'])) {
    header('Location: dashboard');
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $_SESSION['user_id']]);
$user = $stmt->fetch();

// PIN artık kullanılamıyorsa (devre dışı bırakılmış, hesap silinmiş vb.) güvenli tarafta kal: tam çıkış yaptır
if (!$user || $user['status'] !== 'active' || (int) $user['pin_enabled'] !== 1 || empty($user['pin_code'])) {
    session_destroy();
    header('Location: login');
    exit;
}

$errors = [];
$ip = getClientIp();
$blockRemaining = getPinBlockRemaining($pdo, $ip);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($blockRemaining !== null) {
        $mins = ceil($blockRemaining / 60);
        $errors[] = "Çok fazla hatalı PIN denemesi yaptınız. Lütfen yaklaşık {$mins} dakika sonra tekrar deneyin.";
    } elseif (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
    } else {
        $pin = $_POST['pin'] ?? '';

        if (!isValidPinFormat($pin)) {
            $errors[] = 'Lütfen 6 haneli PIN kodunuzu eksiksiz girin.';
        } elseif (!verifyPin($user['pin_code'], $pin)) {
            registerFailedPinAttempt($pdo, $ip);
            $errors[] = 'PIN kodu hatalı.';
        } else {
            resetPinAttempts($pdo, $ip);
            session_regenerate_id(true);
            $_SESSION['last_regen'] = time();
            $_SESSION['last_seen'] = time();
            $_SESSION['locked'] = false;

            // Kilit açılırken fotoğraf anahtarını da (varsa) tazele
            if (avatarKeyGet() === null) {
                avatarUnlockWithPin($user, $pin);
            }
            // Cihaz güven çerezinin ömrünü ileri at (oturum kalıcı kalsın)
            touchDeviceTrustCookie();

            addLoginLogEntry($pdo, (int) $user['id'], $ip, $_SERVER['HTTP_USER_AGENT'] ?? 'Bilinmiyor', 'unlock');

            header('Location: dashboard');
            exit;
        }
    }
}

$csrfToken = generateCsrfToken();
$initials = mb_strtoupper(mb_substr($user['full_name'], 0, 1));

/* Oturum kilitlenirken fotoğraf anahtarı bellekten silinir; bu yüzden kilit
 * ekranında fotoğraf, PIN ekranındaki gibi CİHAZ GÜVEN ÇEREZİ üzerinden
 * çözülür. Çerezi taşımayan hiç kimse fotoğrafı göremez. */
$trustedDev = getTrustedDeviceUser($pdo);
$fotoVar = hasViewableAvatar($user)
    || ($trustedDev && (int) $trustedDev['id'] === (int) $user['id'] && deviceAvatarReady($trustedDev));
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Oturum Kilitli · Varlık Defteri</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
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

    <div class="identity-avatar">
      <?php if ($fotoVar): ?>
        <img src="<?= e(avatarUrl($user)) ?>" alt="Profil fotoğrafı">
      <?php else: ?>
        <?= e($initials) ?>
      <?php endif; ?>
    </div>
    <div class="identity-name"><?= e($user['full_name']) ?></div>
    <div class="identity-username">@<?= e($user['username']) ?></div>

    <p class="subtitle" style="margin-bottom:4px;">Oturumunuz kilitli. Devam etmek için 6 haneli PIN kodunuzu girin.</p>

    <?php if (!empty($errors)): ?>
      <div class="alert error" style="margin-top:16px;">
        <div><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
      </div>
    <?php endif; ?>

    <form method="POST" action="unlock" id="pin-login-form">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

      <div class="pin-boxes" data-hidden-input="pin-hidden">
        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off" <?= $blockRemaining !== null ? 'disabled' : '' ?>>
        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off" <?= $blockRemaining !== null ? 'disabled' : '' ?>>
        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off" <?= $blockRemaining !== null ? 'disabled' : '' ?>>
        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off" <?= $blockRemaining !== null ? 'disabled' : '' ?>>
        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off" <?= $blockRemaining !== null ? 'disabled' : '' ?>>
        <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off" <?= $blockRemaining !== null ? 'disabled' : '' ?>>
      </div>
      <input type="hidden" name="pin" id="pin-hidden">

      <button type="submit" class="btn" style="margin-top:18px;" <?= $blockRemaining !== null ? 'disabled' : '' ?>>Kilidi Aç</button>
    </form>

    <div class="switch-link">
      <form method="POST" action="logout" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <button type="submit" style="background:none; border:none; padding:0; color:var(--accent-2); font-weight:500; font-size:.86rem; cursor:pointer; text-decoration:underline;">Güvenli Çıkış Yap</button>
      </form>
    </div>
  </div>
</div>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<script nonce="<?= e(CSP_NONCE) ?>">
  const pinForm = document.getElementById('pin-login-form');
  if (pinForm) {
    pinForm.addEventListener('pin-complete', () => pinForm.submit());
  }
</script>
</body>
</html>
