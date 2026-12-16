<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

requireGuest();

$trusted = getTrustedDeviceUser($pdo);
if (!$trusted) {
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
        } else {
            // Cihaz kaydı POST sırasında da tekrar doğrulanır (taze veri için)
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $trusted['id']]);
            $user = $stmt->fetch();

            if (!$user || $user['status'] !== 'active' || (int) $user['pin_enabled'] !== 1 || empty($user['pin_code'])) {
                $errors[] = 'Hızlı giriş şu anda kullanılamıyor. Lütfen ana şifrenizle giriş yapın.';
            } elseif (!verifyPin($user['pin_code'], $pin)) {
                registerFailedPinAttempt($pdo, $ip);
                $errors[] = 'PIN kodu hatalı.';
            } else {
                resetPinAttempts($pdo, $ip);
                sessionBegin();
                session_regenerate_id(true);

                sessionBootstrap((int) $user['id'], $user);
                $_SESSION['role']   = $user['role'];
                $_SESSION['locked'] = false;

                // TEK CİHAZ: bu giriş de hesabın tek geçerli oturumu olur
                sessionTokenIssue($pdo, (int) $user['id']);

                // Profil fotoğrafı çözme anahtarını PIN ile aç.
                // PIN sarmalaması yoksa (eski hesaplar) cihaz sarmalamasından
                // çözülür; böylece token yenilenirken anahtar kaybolmaz.
                avatarUnlockWithPin($user, $pin);
                if (avatarKeyGet() === null) {
                    $dek = avatarDekFromDevice($trusted, $trusted['_validator'] ?? null);
                    if ($dek !== null) {
                        avatarKeySet($dek);
                    }
                }

                addLoginLogEntry($pdo, (int) $user['id'], $ip, $_SERVER['HTTP_USER_AGENT'] ?? 'Bilinmiyor', 'pin');

                /* Cihaz güven token'ı BURADA YENİLENMEZ.
                 *
                 * Eskiden her PIN girişinde token rotate ediliyordu. Bu, her
                 * girişi tek bir "Set-Cookie başlığı yerine ulaştı mı?" şansına
                 * bağlıyordu: yanıt yarıda kesilse, kullanıcı geri tuşuna bassa
                 * ya da araya bir vekil sunucu girse veritabanındaki token
                 * yenilenmiş ama tarayıcıdaki eskisi kalmış oluyor ve cihaz
                 * güveni KALICI olarak kayboluyordu — sonuç: kullanıcıdan
                 * durduk yere ana şifre istenmesi.
                 *
                 * Token zaten 66 haneli rastgele, httponly ve (HTTPS'te)
                 * secure bir değer; tek cihaz kuralı da veritabanı üzerinden
                 * ayrıca uygulanıyor. Bu yüzden yenilemek yerine yalnızca
                 * çerezin bitiş tarihi ileri atılır. */
                touchDeviceTrustCookie();
                refreshDeviceAvatarWrap($pdo, (int) $user['id']);

                header('Location: dashboard');
                exit;
            }
        }
    }
}

$csrfToken = generateCsrfToken();
$initials = mb_strtoupper(mb_substr($trusted['full_name'], 0, 1));
// Fotoğraf yalnızca bu cihazda çözülebiliyorsa gösterilir (bkz. aşağıdaki not)
$fotoVar = deviceAvatarReady($trusted);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Hızlı Giriş · Varlık Defteri</title>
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

    <!--
      GÜVENLİK NOTU
      Fotoğraf burada gösterilebiliyorsa, bunun tek nedeni bu tarayıcının
      CİHAZ GÜVEN ÇEREZİNİ taşımasıdır: fotoğrafın şifre çözme anahtarı,
      çerezdeki ham token ile sarmalanmıştır (bkz. includes/crypto.php).
      • Çerezi olmayan hiç kimse — adresi bilse bile — fotoğrafı göremez.
      • Veritabanı ve dosyalar birlikte çalınsa dahi çözülemez; ham token
        hiçbir yerde saklanmaz.
      • "Güvenli Çıkış" veya cihaz güveninin kaldırılması sarmalamayı da siler.
    -->
    <div class="identity-avatar">
      <?php if ($fotoVar): ?>
        <img src="avatar?v=<?= (int) strtotime((string) ($trusted['avatar_updated_at'] ?? '')) ?>" alt="Profil fotoğrafı">
      <?php else: ?>
        <?= e($initials) ?>
      <?php endif; ?>
    </div>
    <div class="identity-name"><?= e($trusted['full_name']) ?></div>
    <div class="identity-username">@<?= e($trusted['username'] ?? '') ?></div>

    <p class="subtitle" style="margin-bottom:4px;">Devam etmek için 6 haneli PIN kodunuzu girin.</p>

    <?php if (!empty($errors)): ?>
      <div class="alert error" style="margin-top:16px;">
        <div><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
      </div>
    <?php endif; ?>

    <form method="POST" action="pin_login" id="pin-login-form">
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

      <button type="submit" class="btn" style="margin-top:18px;" <?= $blockRemaining !== null ? 'disabled' : '' ?>>Giriş Yap</button>
    </form>

    <div class="switch-link">
      <a href="login?switch=1">Farklı bir hesapla giriş yap</a>
    </div>
  </div>
</div>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<script nonce="<?= e(CSP_NONCE) ?>">
  // PIN 6 haneye ulaştığında formu otomatik gönder
  const pinForm = document.getElementById('pin-login-form');
  if (pinForm) {
    pinForm.addEventListener('pin-complete', () => pinForm.submit());
  }
</script>
</body>
</html>
