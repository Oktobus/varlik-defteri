<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

requireGuest();

// Cihaz bu hesap için güvenilir işaretliyse (daha önce PIN etkinleştirilmişse)
// ve kullanıcı "farklı hesap" ile giriş yapmak istemiyorsa PIN ekranına yönlendir.
$forceMasterLogin = isset($_GET['switch']);
if (!$forceMasterLogin && getTrustedDeviceUser($pdo)) {
    header('Location: pin_login');
    exit;
}

$errors = [];
$success = $_SESSION['flash_success'] ?? null;
$flashError = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);
if ($flashError) {
    $errors[] = $flashError;
}

$ip = getClientIp();
$blockRemaining = getIpBlockRemaining($pdo, $ip);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($blockRemaining !== null) {
        $mins = ceil($blockRemaining / 60);
        $errors[] = "Çok fazla hatalı deneme yaptınız. Lütfen yaklaşık {$mins} dakika sonra tekrar deneyin.";
    } elseif (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Güvenlik doğrulaması başarısız oldu. Lütfen formu tekrar gönderin.';
    } else {
        $identifier = trim($_POST['username'] ?? '');
        $password   = $_POST['password'] ?? '';

        // Hesap bazlı kilit: saldırgan IP değiştirse bile hedef hesap korunur
        $accountBlock = getAccountBlockRemaining($pdo, $identifier);

        if ($identifier === '' || $password === '') {
            $errors[] = 'Kullanıcı adı ve parola alanları zorunludur.';
        } elseif (mb_strlen($identifier) > 150 || strlen($password) > 1024) {
            // Aşırı uzun girdilerle bcrypt/DB yormaya çalışan istekleri erken reddet
            $errors[] = 'Kullanıcı adı veya parola hatalı.';
        } elseif ($accountBlock !== null) {
            $mins = ceil($accountBlock / 60);
            $errors[] = "Bu hesap, çok sayıda hatalı giriş nedeniyle geçici olarak kilitlendi. Yaklaşık {$mins} dakika sonra tekrar deneyin.";
        } else {
            $stmt = $pdo->prepare('SELECT * FROM users WHERE username = :identifier OR email = :identifier2 LIMIT 1');
            $stmt->execute(['identifier' => $identifier, 'identifier2' => $identifier]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password'])) {
                registerFailedAttempt($pdo, $ip, $identifier);
                registerFailedAccountAttempt($pdo, $identifier);
                // Hesabın var olup olmadığını sızdırmamak için tek ve aynı mesaj
                $errors[] = 'Kullanıcı adı veya parola hatalı.';
            } elseif ($user['status'] !== 'active') {
                $statusMessages = [
                    'inactive' => 'Hesabınız henüz aktif değil.',
                    'banned'   => 'Hesabınız engellenmiştir. Lütfen destek ile iletişime geçin.',
                ];
                $errors[] = $statusMessages[$user['status']] ?? 'Hesabınıza şu anda giriş yapılamıyor.';
            } else {
                // Başarılı giriş (ana şifre)
                resetLoginAttempts($pdo, $ip);
                resetAccountAttempts($pdo, $identifier);
                session_regenerate_id(true);

                sessionBootstrap((int) $user['id'], $user);
                $_SESSION['role']   = $user['role'];
                $_SESSION['locked'] = false;

                // TEK CİHAZ: bu oturum artık hesabın tek geçerli oturumudur;
                // varsa diğer cihazdaki oturum ilk isteğinde düşer.
                sessionTokenIssue($pdo, (int) $user['id']);

                // Profil fotoğrafı şifre çözme anahtarını oturuma yükle
                // (aynı zamanda eski şifresiz fotoğrafları şifreli depoya taşır)
                avatarUnlockWithPassword($pdo, $user, $password);

                addLoginLogEntry($pdo, (int) $user['id'], $ip, $_SERVER['HTTP_USER_AGENT'] ?? 'Bilinmiyor', 'master');

                // Cihaz bu kullanıcı için zaten güvenilir mi kontrol et
                $trusted = getTrustedDeviceUser($pdo);
                if ($trusted && (int) $trusted['id'] === (int) $user['id']) {
                    // Fotoğrafın cihaz sarmalamasını tazele: ana parolayla her
                    // girişten sonra fotoğraf PIN ekranında da görünür kalsın.
                    refreshDeviceAvatarWrap($pdo, (int) $user['id']);
                    header('Location: dashboard');
                } else {
                    // TEK CİHAZ KURALI: hesap başka bir cihazda güvenilir
                    // işaretliyse o cihazın PIN ile girme hakkı burada iptal
                    // edilir (ve fotoğrafının cihaz sarmalaması silinir).
                    // Böylece eski cihaz, oturumu düştükten sonra PIN'le değil
                    // yalnızca kullanıcı adı + ana parola ile girebilir.
                    clearDeviceTrustCookie($pdo, (int) $user['id']);

                    // Yeni cihaz / güven yok -> kimlik onayı ekranına yönlendir
                    header('Location: confirm_identity');
                }
                exit;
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
<title>Giriş Yap · Varlık Defteri</title>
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
      <div class="app-tag">Güvenli hesap girişi</div>
    </div>

    <h2>Giriş Yap</h2>
    <p class="subtitle">Devam etmek için hesap bilgilerinizi girin.</p>

    <?php if ($success): ?>
      <div class="alert success"><div><?= e($success) ?></div></div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
      <div class="alert error">
        <div>
          <?php foreach ($errors as $err): ?>
            <div><?= e($err) ?></div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <form method="POST" action="login" autocomplete="off" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

      <div class="field">
        <label for="username">Kullanıcı Adı veya E-posta</label>
        <input type="text" id="username" name="username" placeholder="kullanici_adi" required <?= $blockRemaining !== null ? 'disabled' : '' ?>>
      </div>

      <div class="field">
        <label for="password">Parola</label>
        <div class="field-input-wrap">
          <input type="password" id="password" name="password" placeholder="Parolanız" required <?= $blockRemaining !== null ? 'disabled' : '' ?>>
          <button type="button" class="toggle-pass" data-target="password" <?= $blockRemaining !== null ? 'disabled' : '' ?>>GÖSTER</button>
        </div>
      </div>

      <button type="submit" class="btn" style="margin-top:6px;" <?= $blockRemaining !== null ? 'disabled' : '' ?>>Giriş Yap</button>
    </form>

    <div class="switch-link">
      Hesabınız yok mu? <a href="register">Kayıt olun</a>
    </div>

    <div class="trust-badges">
      <div class="trust-badge"><div class="n">bcrypt</div><div class="l">Şifreleme</div></div>
      <div class="trust-badge"><div class="n"><?= MAX_LOGIN_ATTEMPTS ?> deneme</div><div class="l">Blok Eşiği</div></div>
      <div class="trust-badge"><div class="n"><?= BLOCK_MINUTES ?> dk</div><div class="l">IP Blok</div></div>
    </div>
  </div>
</div>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
</body>
</html>
