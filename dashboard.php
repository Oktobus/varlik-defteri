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
    session_destroy();
    header('Location: login');
    exit;
}

$flashSuccess = $_SESSION['flash_success'] ?? null;
$flashError   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$activeTab = 'overview';

/* =========================================================
 *  POST İŞLEMLERİ (Ayarlar sekmesi)
 * ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['flash_error'] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
        header('Location: dashboard?tab=settings');
        exit;
    }

    if ($action === 'lock_session') {
        if ((int) $user['pin_enabled'] === 1) {
            $_SESSION['locked'] = true;
            header('Location: unlock');
            exit;
        }
        $_SESSION['flash_error'] = 'Oturumu kilitleyebilmek için önce Ayarlar bölümünden 6 haneli PIN oluşturmalısınız.';
        header('Location: dashboard?tab=settings');
        exit;
    }

    if ($action === 'update_photo') {
        // Yeni fotoğraf şifrelenerek, web'den erişilemeyen klasöre yazılır
        $result = uploadProfilePhoto($_FILES['profile_photo'] ?? [], (int) $user['id']);
        if ($result['success']) {
            $eskiDosya = $user['avatar_file'] ?? null;
            $stmt = $pdo->prepare(
                'UPDATE users SET avatar_file = :f, avatar_mime = :m, avatar_updated_at = NOW(), profile_photo = NULL
                 WHERE id = :id'
            );
            $stmt->execute(['f' => $result['file'], 'm' => $result['mime'], 'id' => $user['id']]);
            avatarDeleteFile($eskiDosya);
            addProfileUpdateLogEntry($pdo, (int) $user['id'], 'Profil fotoğrafı güncellendi', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');
            $_SESSION['flash_success'] = 'Profil fotoğrafınız şifrelenerek güncellendi.';
        } else {
            $_SESSION['flash_error'] = $result['error'];
        }
        header('Location: dashboard?tab=settings');
        exit;
    }

    if ($action === 'delete_photo') {
        $eskiDosya = $user['avatar_file'] ?? null;
        $pdo->prepare('UPDATE users SET avatar_file = NULL, avatar_mime = NULL, avatar_updated_at = NULL, profile_photo = NULL WHERE id = :id')
            ->execute(['id' => $user['id']]);
        avatarDeleteFile($eskiDosya);
        addProfileUpdateLogEntry($pdo, (int) $user['id'], 'Profil fotoğrafı kaldırıldı', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');
        $_SESSION['flash_success'] = 'Profil fotoğrafınız kaldırıldı.';
        header('Location: dashboard?tab=settings');
        exit;
    }

    if ($action === 'change_pin') {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPin  = $_POST['new_pin'] ?? '';
        $newPin2 = $_POST['new_pin_confirm'] ?? '';

        if (!password_verify($currentPassword, $user['password'])) {
            $_SESSION['flash_error'] = 'Ana şifreniz hatalı. PIN değiştirmek için mevcut şifrenizi doğru girmelisiniz.';
        } elseif (!isValidPinFormat($newPin)) {
            $_SESSION['flash_error'] = 'Yeni PIN kodu tam olarak 6 rakamdan oluşmalıdır.';
        } elseif ($newPin !== $newPin2) {
            $_SESSION['flash_error'] = 'Girdiğiniz yeni PIN kodları eşleşmiyor.';
        } elseif (preg_match('/^(\d)\1{5}$/', $newPin) || in_array($newPin, ['123456', '654321', '012345'], true)) {
            $_SESSION['flash_error'] = 'Lütfen daha güvenli bir PIN seçin.';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET pin_code = :pin, pin_enabled = 1 WHERE id = :id');
            $stmt->execute(['pin' => hashPin($newPin), 'id' => $user['id']]);
            // Fotoğraf anahtarını yeni PIN ile yeniden sarmala
            avatarWrapForPin($pdo, (int) $user['id'], $newPin);
            addProfileUpdateLogEntry($pdo, (int) $user['id'], '6 haneli PIN kodu değiştirildi', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');
            $_SESSION['flash_success'] = 'PIN kodunuz başarıyla güncellendi.';
        }
        header('Location: dashboard?tab=settings');
        exit;
    }

    /* -----------------------------------------------------------------
     *  ANA ŞİFRE DEĞİŞTİRME
     *  Kullanıcı, mevcut ana şifresini doğrulayarak ana şifresini
     *  güncelleyebilir. Şifre değişince profil fotoğrafının şifreleme
     *  anahtarı (DEK) yeni şifreyle yeniden sarmalanır; fotoğraf ve PIN
     *  çalışmaya aynen devam eder, oturum kapanmaz.
     * ----------------------------------------------------------------- */
    if ($action === 'change_password') {
        $currentPassword = $_POST['current_master_password'] ?? '';
        $newPassword     = $_POST['new_master_password'] ?? '';
        $newPassword2    = $_POST['new_master_password_confirm'] ?? '';

        if ($currentPassword === '' || $newPassword === '') {
            $_SESSION['flash_error'] = 'Lütfen tüm şifre alanlarını doldurun.';
        } elseif (strlen($newPassword) > 1024) {
            $_SESSION['flash_error'] = 'Yeni şifre çok uzun.';
        } elseif (!password_verify($currentPassword, $user['password'])) {
            $_SESSION['flash_error'] = 'Mevcut ana şifreniz hatalı. Şifrenizi değiştirebilmek için önce mevcut şifrenizi doğru girmelisiniz.';
        } elseif (!isStrongPassword($newPassword)) {
            $_SESSION['flash_error'] = 'Yeni şifre en az 8 karakter olmalı ve en az bir harf ile bir rakam içermelidir.';
        } elseif ($newPassword !== $newPassword2) {
            $_SESSION['flash_error'] = 'Girdiğiniz yeni şifreler birbiriyle eşleşmiyor.';
        } elseif (password_verify($newPassword, $user['password'])) {
            $_SESSION['flash_error'] = 'Yeni şifreniz mevcut şifrenizle aynı olamaz.';
        } else {
            // 1) Fotoğraf anahtarı (DEK) oturumda yoksa, mevcut şifreyle çözmeyi dene.
            //    Aksi hâlde şifre değişince fotoğraf bir daha açılamazdı.
            if (avatarKeyGet() === null) {
                $dek = cryptoUnwrapKey($user['avatar_key_pw'] ?? null, $currentPassword, CRYPTO_ITER_PW);
                if ($dek !== null) {
                    avatarKeySet($dek);
                }
            }

            // 2) Yeni şifreyi kaydet
            $stmt = $pdo->prepare('UPDATE users SET password = :p WHERE id = :id');
            $stmt->execute([
                'p'  => password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]),
                'id' => $user['id'],
            ]);

            // 3) Fotoğraf anahtarını yeni şifreyle yeniden sarmala
            //    (PIN sarmalaması aynı kalır; PIN girişi etkilenmez)
            $rewrapped = avatarRewrapForNewPassword($pdo, (int) $user['id'], $newPassword);

            // 4) Oturum kimliğini yenile — şifre değişiminde standart güvenlik adımı.
            //    Oturum KAPANMAZ, kullanıcı panelde kalmaya devam eder.
            session_regenerate_id(true);
            $_SESSION['last_regen'] = time();
            $_SESSION['last_seen']  = time();

            addProfileUpdateLogEntry($pdo, (int) $user['id'], 'Ana şifre değiştirildi', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');

            if (!$rewrapped && !empty($user['avatar_file'])) {
                $_SESSION['flash_success'] = 'Ana şifreniz güncellendi. (Profil fotoğrafınızın şifreleme anahtarı tazelenemedi; fotoğrafınız görünmezse yeniden yükleyin.)';
            } else {
                $_SESSION['flash_success'] = 'Ana şifreniz başarıyla güncellendi. Oturumunuz açık kalmaya devam ediyor.';
            }
        }
        header('Location: dashboard?tab=settings');
        exit;
    }

    if ($action === 'disable_pin') {
        $currentPassword = $_POST['current_password_disable'] ?? '';
        if (!password_verify($currentPassword, $user['password'])) {
            $_SESSION['flash_error'] = 'Ana şifreniz hatalı.';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET pin_enabled = 0, pin_code = NULL, remember_token = NULL, avatar_key_pin = NULL WHERE id = :id');
            $stmt->execute(['id' => $user['id']]);
            // Cihaz sarmalaması da geçersiz olsun (ayrı sorgu: sütun yoksa atlanır)
            avatarDevKeyStore($pdo, (int) $user['id'], null);
            clearDeviceTrustCookie($pdo);
            addProfileUpdateLogEntry($pdo, (int) $user['id'], 'Hızlı PIN girişi devre dışı bırakıldı', getClientIp(), $_SERVER['HTTP_USER_AGENT'] ?? '');
            $_SESSION['flash_success'] = 'Hızlı PIN girişi devre dışı bırakıldı. Bir sonraki girişte ana şifrenizi kullanmanız gerekecek.';
        }
        header('Location: dashboard?tab=settings');
        exit;
    }
}

// Kullanıcıyı taze veriyle tekrar oku (POST sonrası GET akışında da doğru veri için)
$stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $_SESSION['user_id']]);
$user = $stmt->fetch();

$loginLogs = [];
if (!empty($user['last_login_log'])) {
    $decoded = json_decode($user['last_login_log'], true);
    if (is_array($decoded)) { $loginLogs = array_reverse($decoded); }
}

$profileLogs = [];
if (!empty($user['profile_update_log'])) {
    $decoded = json_decode($user['profile_update_log'], true);
    if (is_array($decoded)) { $profileLogs = array_reverse($decoded); }
}

$initials = mb_strtoupper(mb_substr($user['full_name'], 0, 1));
$roleLabel = $user['role'] === 'admin' ? 'Yönetici' : 'Kullanıcı';
$statusLabels = ['active' => 'Aktif', 'inactive' => 'Pasif', 'banned' => 'Engelli'];
$statusLabel = $statusLabels[$user['status']] ?? ucfirst($user['status']);
$csrfToken = generateCsrfToken();
$methodLabels = ['master' => 'Ana Şifre', 'pin' => '6 Haneli PIN', 'unlock' => 'PIN (Kilit Açma)'];

/* =========================================================
 *  ANA SAYFA (mobil bankacılık görünümü) VERİLERİ
 * ========================================================= */
require_once __DIR__ . '/includes/portfoy_functions.php';
require_once __DIR__ . '/includes/butce_functions.php';

$userId = (int) $user['id'];
pf_ensureSetup($pdo, $userId);
$ayarlar  = pf_getAyarlar($pdo, $userId);
bt_ensureSetup($pdo, $userId, $ayarlar);

$birimler  = pf_getBirimler($pdo, $userId);
$turler    = pf_getTurler($pdo, $userId);
$varliklar = pf_getVarliklar($pdo, $userId);
$anaId     = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
$anaBirim  = $birimler[$anaId] ?? null;
$anaKod    = $anaBirim['kod'] ?? '?';
$anaSembol = ($anaBirim['sembol'] ?? '') !== '' ? $anaBirim['sembol'] : $anaKod;

$pf = pf_portfoy($pdo, $userId, $varliklar, $birimler, $turler, $ayarlar);
$portfoyDeger = $pf['toplam']['deger'];

$hesaplar    = bt_getHesaplar($pdo, $userId);
$kategoriler = bt_getKategoriler($pdo, $userId);
$bakiyeler   = bt_bakiyeler($pdo, $userId, $hesaplar);
$bakiyeOzet  = bt_bakiyeOzet($hesaplar, $bakiyeler, $birimler, $ayarlar);
$toplamVarlik = $portfoyDeger + $bakiyeOzet['toplam'];

/* Kredi kartı özetleri — ödeme vadesi en yakın olan başta */
$kartOzetler = [];
foreach ($hesaplar as $hid => $h) {
    if ($h['tip'] === 'kredi_karti') {
        $kartOzetler[$hid] = bt_kartOzet($pdo, $userId, $h + ['id' => $hid], (float) ($bakiyeler[$hid] ?? 0));
    }
}
uasort($kartOzetler, function ($a, $b) {
    return ($a['sonOdemeTarihi'] ?? '9999') <=> ($b['sonOdemeTarihi'] ?? '9999');
});
$kartBorcToplam = $bakiyeOzet['kartBorc'];

$buAy = bt_donem('bu-ay');
$buAyOzet = bt_donemOzet($pdo, $userId, $hesaplar, $birimler, $ayarlar, $buAy['bas'], $buAy['son']);
$buAyNet = $buAyOzet['gelir'] - $buAyOzet['gider'];
$sonHareketler = bt_sonHareketler($pdo, $userId, 6);

/* Bayat fiyat/kur sayısı (Portföy > Fiyatlar rozetiyle aynı mantık) */
$uyariGun  = (int) ($ayarlar['uyari_gun'] ?? 7);
$kritikGun = (int) ($ayarlar['kritik_gun'] ?? 30);
$bayatSayisi = 0;
foreach ($pf['varliklar'] as $r) {
    if (empty($r['aktifMi'])) continue;   // pasife alınan varlık için fiyat uyarısı üretilmez
    if ((int) $r['bayat'] >= 1) $bayatSayisi++;
}
foreach ($birimler as $bid => $b) {
    if ($bid === $anaId) continue;
    if (pf_staleLevel(pf_daysSince($b['kur_guncelleme']), $uyariGun, $kritikGun) >= 1) $bayatSayisi++;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Panel · Varlık Defteri</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/portfoy.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/mobil.css') ?>">
</head>
<body>
<div class="dash-shell">

  <nav class="dash-nav">
    <div class="dash-brand">
      <img src="assets/img/logo.png" alt="Varlık Defteri">
      <div class="name">Varlık Defteri</div>
    </div>

    <div class="nav-right">
      <a href="dashboard" class="pf-navlink active">Ana Sayfa</a>
      <a href="portfoy" class="pf-navlink">Portföy</a>
      <a href="butce" class="pf-navlink">Bütçe</a>
      <a href="cikti" class="pf-navlink">Rapor</a>
      <?php if ((int) ($user['yetki'] ?? 0) === 1): ?>
      <a href="admin/" class="pf-navlink" style="color:#b42318;">Yönetim</a>
      <?php endif; ?>
      <div class="nav-desktop-links avatar-dropdown">
        <button type="button" class="avatar-btn" id="avatar-btn" title="<?= e($user['full_name']) ?>">
          <?php if (hasViewableAvatar($user)): ?>
            <img src="<?= e(avatarUrl($user)) ?>" alt="">
          <?php else: ?>
            <?= e($initials) ?>
          <?php endif; ?>
        </button>
        <div class="dropdown-panel" id="dropdown-panel">
          <div style="padding:8px 12px 10px;">
            <div style="font-size:.85rem; font-weight:600;"><?= e($user['full_name']) ?></div>
            <div style="font-size:.72rem; color:var(--text-faint);">@<?= e($user['username']) ?></div>
          </div>
          <div class="dropdown-divider"></div>
          <?php if ((int) $user['pin_enabled'] === 1): ?>
          <form method="POST" action="dashboard">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="lock_session">
            <button type="submit" class="dropdown-item">Oturumu Kilitle</button>
          </form>
          <?php else: ?>
          <div style="padding:10px 12px; font-size:.78rem; color:var(--text-faint);">Kilitlemek için Ayarlar'dan PIN oluşturun.</div>
          <?php endif; ?>
        </div>
      </div>

      <button type="button" class="menu-btn" id="menu-btn" aria-label="Menü">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
      </button>
    </div>
  </nav>

  <!-- Mobil sağdan açılan menü -->
  <div class="mobile-menu-overlay" id="mobile-menu-overlay"></div>
  <aside class="mobile-menu" id="mobile-menu">
    <div class="mobile-menu-head">
      <div class="avatar-btn">
        <?php if (hasViewableAvatar($user)): ?>
          <img src="<?= e(avatarUrl($user)) ?>" alt="">
        <?php else: ?>
          <?= e($initials) ?>
        <?php endif; ?>
      </div>
      <div>
        <div style="font-size:.88rem; font-weight:600;"><?= e($user['full_name']) ?></div>
        <div style="font-size:.72rem; color:var(--text-faint);">@<?= e($user['username']) ?></div>
      </div>
      <button type="button" class="mobile-menu-close" id="mobile-menu-close">&times;</button>
    </div>
    <a href="portfoy" class="mobile-menu-item" style="display:block; text-decoration:none;">Portföy</a>
    <a href="butce" class="mobile-menu-item" style="display:block; text-decoration:none;">Bütçe</a>
    <?php if ((int) ($user['yetki'] ?? 0) === 1): ?>
    <a href="admin/" class="mobile-menu-item" style="display:block; text-decoration:none; color:#b42318;">Yönetim Paneli</a>
    <?php endif; ?>
    <?php if ((int) $user['pin_enabled'] === 1): ?>
    <form method="POST" action="dashboard">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="lock_session">
      <button type="submit" class="mobile-menu-item">Oturumu Kilitle</button>
    </form>
    <?php else: ?>
    <div style="padding:13px 10px; font-size:.85rem; color:var(--text-faint);">Kilitlemek için Ayarlar'dan PIN oluşturun.</div>
    <?php endif; ?>
  </aside>

  <main class="dash-main">

    <div class="tab-bar">
      <button type="button" data-tab-target="overview">Genel Bakış</button>
      <button type="button" data-tab-target="settings">Ayarlar</button>
    </div>

    <?php if ($flashSuccess): ?><div class="alert success" style="margin-top:16px;"><div><?= e($flashSuccess) ?></div></div><?php endif; ?>
    <?php if ($flashError): ?><div class="alert error" style="margin-top:16px;"><div><?= e($flashError) ?></div></div><?php endif; ?>

    <!-- ===================== ANA SAYFA ===================== -->
    <div data-tab-panel="overview">

      <!--
        NOT (mobil sıralama): Her bölüm <section class="home-sec home-sec-*">
        ile sarmalanmıştır. Masaüstünde bunun hiçbir görsel etkisi yoktur
        (aşağıdaki sıralama ile bire bir aynı akar). Yalnızca dar ekranda
        assets/css/mobil.css içindeki "ANA SAYFA — MOBİL UYGULAMA SIRALAMASI"
        bölümü, section'lara `order` vererek görünüm sırasını mobil bankacılık
        uygulaması mantığına (önce hesaplar, sonra hızlı işlemler, sonra toplam
        varlık) göre değiştirir. Kaynak sırası bilerek değiştirilmedi.
      -->

      <!-- Hesaplar (+ Yatırımlarım) -->
      <section class="home-sec home-sec-hesaplar">
        <div class="home-bolum">
          <h3>Hesaplarım</h3>
          <a href="butce?tab=hesaplar">tümü →</a>
        </div>
        <?php if (empty($hesaplar)): ?>
          <div class="empty-state" style="padding:24px;">Henüz hesap yok. <a href="butce?tab=hesaplar">Bütçe</a> sayfasından banka hesabınızı veya cüzdanınızı ekleyin.</div>
        <?php endif; ?>
        <div class="home-hesaplar">
          <?php foreach ($hesaplar as $hid => $h):
            if ($h['tip'] === 'kredi_karti') continue;   // kartlar kendi bölümünde
            $bSem = $birimler[(int) $h['para_birimi_id']]['sembol'] ?: ($birimler[(int) $h['para_birimi_id']]['kod'] ?? '');
            $bak = $bakiyeler[$hid] ?? 0;
            $renk = $h['renk'] ?: ($h['tip'] === 'nakit' ? '#158A5A' : '#10192B');
          ?>
          <a href="butce?tab=hesaplar" class="home-hesap" style="--c: <?= e($renk) ?>">
            <div class="ad"><?= e($h['ad']) ?></div>
            <div class="tip"><?= $h['tip'] === 'nakit' ? '💵 Nakit' : '🏦 Banka' ?></div>
            <div class="bak <?= $bak < 0 ? 'neg' : '' ?>"><?= e(pf_num($bak)) ?> <?= e($bSem) ?></div>
          </a>
          <?php endforeach; ?>
          <!-- Yatırımlarım — hesap şeridinin sonunda, mobil bankacılık uygulamalarındaki
               "Yatırım Hesabım" kartı gibi; portföy sayfasına götürür.
               MOBİLDE GİZLİDİR (sadece-masaustu): portföy değeri telefonda ana
               sayfada tekrar edilmez, alt menüdeki "Portföy" sekmesinde zaten var. -->
          <a href="portfoy" class="home-hesap home-hesap-yatirim sadece-masaustu" style="--c: var(--gold)">
            <div class="ad">Yatırımlarım</div>
            <div class="tip">📈 Portföy değeri</div>
            <div class="bak"><?= e(pf_num($portfoyDeger)) ?> <?= e($anaSembol) ?></div>
          </a>
        </div>
      </section>

      <!-- Hızlı işlemler -->
      <section class="home-sec home-sec-hizli">
        <div class="home-quick">
          <a href="butce?tab=hareketler&amp;yeni=gider" class="hq-gider"><span class="hq-ikon">−</span>Gider Ekle</a>
          <a href="butce?tab=hareketler&amp;yeni=gelir" class="hq-gelir"><span class="hq-ikon">+</span>Gelir Ekle</a>
          <a href="butce?tab=hareketler&amp;yeni=transfer"><span class="hq-ikon">⇄</span>Transfer</a>
          <!-- Fiyat Güncelle / Portföy: mobilde gizli (alt menüdeki "Portföy"
               sekmesinden erişilir), masaüstünde aynen durur. -->
          <a href="portfoy?tab=fiyatlar" class="sadece-masaustu"><span class="hq-ikon">🏷</span>Fiyat Güncelle</a>
          <a href="portfoy" class="sadece-masaustu"><span class="hq-ikon">📊</span>Portföy</a>
          <a href="butce"><span class="hq-ikon">🏦</span>Hesaplar</a>
          <a href="cikti" class="sadece-masaustu"><span class="hq-ikon">🖨</span>Rapor Al</a>
        </div>
      </section>

      <!-- Toplam varlık kartı -->
      <section class="home-sec home-sec-varlik">
        <div class="home-hero">
          <div class="l">Toplam Varlık (<?= e($anaKod) ?>)</div>
          <div class="v"><?= e(pf_num($toplamVarlik)) ?> <?= e($anaSembol) ?></div>
          <?php if ($kartBorcToplam > 0): ?>
            <div class="home-hero-net">
              Kredi kartı borcu düşülünce net: <strong><?= e(pf_num($toplamVarlik - $kartBorcToplam)) ?> <?= e($anaSembol) ?></strong>
            </div>
          <?php endif; ?>
          <div class="home-hero-dagilim">
            <span class="home-hero-chip">📊 Portföy <span class="mono"><?= e(pf_num($portfoyDeger)) ?></span></span>
            <span class="home-hero-chip">🏦 Banka <span class="mono"><?= e(pf_num($bakiyeOzet['banka'])) ?></span></span>
            <span class="home-hero-chip">💵 Nakit <span class="mono"><?= e(pf_num($bakiyeOzet['nakit'])) ?></span></span>
            <?php if ($kartBorcToplam > 0): ?>
            <a href="butce?tab=hesaplar" class="home-hero-chip borc">💳 Kart borcu <span class="mono"><?= e(pf_num($kartBorcToplam)) ?></span></a>
            <?php endif; ?>
            <?php if ($bayatSayisi > 0): ?>
            <a href="portfoy?tab=fiyatlar" class="home-hero-chip uyari">⚠ <?= $bayatSayisi ?> fiyat/kur güncel değil</a>
            <?php endif; ?>
          </div>
        </div>
      </section>

      <?php if (!empty($kartOzetler)): ?>
      <!-- Kredi kartları (ödeme vadesi yaklaşanlar önce) -->
      <section class="home-sec home-sec-kartlar">
        <div class="home-bolum">
          <h3>Kredi Kartlarım</h3>
          <a href="butce?tab=hesaplar">tümü →</a>
        </div>
        <div class="home-kartlar">
          <?php foreach ($kartOzetler as $hid => $ko):
            $kh = $hesaplar[$hid];
            $kSem = $birimler[(int) $kh['para_birimi_id']]['sembol'] ?: ($birimler[(int) $kh['para_birimi_id']]['kod'] ?? '');
          ?>
          <a href="butce?tab=hesaplar" class="home-kart" style="--c: <?= e($kh['renk'] ?: '#C0293B') ?>">
            <div class="ust">
              <span class="ad"><?= e($kh['ad']) ?></span>
              <?php /* Gecikme rozeti yalnızca gerçekten ödenmemiş borç varsa kırmızı olur */ ?>
              <?php if ($ko['durum'] === 'gecikmis'): ?>
                <span class="vade gecti"><?= (int) $ko['gecikmeGun'] ?> gün gecikti</span>
              <?php elseif ($ko['durum'] === 'odenecek' && $ko['odemeKalanGun'] !== null): ?>
                <span class="vade <?= $ko['odemeKalanGun'] <= 3 ? 'yakin' : '' ?>">
                  <?= $ko['odemeKalanGun'] === 0 ? 'bugün son gün' : (int) $ko['odemeKalanGun'] . ' gün kaldı' ?>
                </span>
              <?php elseif ($ko['durum'] === 'temiz' && $ko['kesimKalanGun'] !== null): ?>
                <span class="vade temiz">ekstreye <?= max(0, (int) $ko['kesimKalanGun']) ?> gün</span>
              <?php endif; ?>
            </div>
            <div class="borc-l">Dönem borcu</div>
            <div class="borc"><?= e(pf_num($ko['donemBorcu'])) ?> <?= e($kSem) ?></div>
            <?php if ($ko['durum'] === 'temiz'): ?>
              <div class="kart-not">
                <?php if ($ko['sonrakiKesim']): ?>
                  Ekstre <?= e(date('d.m', strtotime($ko['sonrakiKesim']))) ?> ·
                  bu dönemde <?= e(pf_num($ko['sonrakiDonem'])) ?> <?= e($kSem) ?> harcandı
                <?php else: ?>
                  Ödenecek borç yok
                <?php endif; ?>
              </div>
            <?php elseif ($ko['sonOdemeTarihi']): ?>
              <div class="kart-not">
                Son ödeme <?= e(date('d.m', strtotime($ko['sonOdemeTarihi']))) ?> ·
                <?= e(pf_num($ko['donemBorcu'])) ?> <?= e($kSem) ?> ödenmeli
              </div>
            <?php endif; ?>
            <div class="alt">
              <?php if ($ko['gelecekTaksit'] > 0): ?>
                <span>+<?= e(pf_num($ko['gelecekTaksit'])) ?> gelecek taksit</span>
              <?php endif; ?>
              <?php if ($ko['kullanilabilir'] !== null): ?>
                <span>Limit: <?= e(pf_num($ko['kullanilabilir'], 0)) ?> boşta</span>
              <?php endif; ?>
            </div>
            <?php if ($ko['limit'] !== null): ?>
            <div class="limit-cubuk"><div class="dolgu <?= $ko['kullanimPct'] >= 90 ? 'kritik' : ($ko['kullanimPct'] >= 70 ? 'uyari' : '') ?>" style="width:<?= round($ko['kullanimPct'], 1) ?>%"></div></div>
            <?php endif; ?>
          </a>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <!-- Bu ay -->
      <section class="home-sec home-sec-buay">
        <div class="home-bolum">
          <h3>Bu Ay</h3>
          <a href="butce?tab=analiz">analiz →</a>
        </div>
        <?php $buAyYatirim = (float) ($buAyOzet['yatirim'] ?? 0);
              $buAyYatirimGeri = (float) ($buAyOzet['yatirimGeri'] ?? 0);
              $buAyYatirimVar = ($buAyYatirim > 0 || $buAyYatirimGeri > 0); ?>
        <div class="cards<?= $buAyYatirimVar ? ' pf-cards4' : '' ?>" style="margin-top:0;">
          <div class="card">
            <div class="l">Gelir</div>
            <div class="v ok">+<?= e(pf_num($buAyOzet['gelir'])) ?> <?= e($anaSembol) ?></div>
            <?php if ($buAyYatirimGeri > 0): ?><div class="pf-mini muted">yatırım bozumu hariç</div><?php endif; ?>
          </div>
          <div class="card">
            <div class="l">Gider</div>
            <div class="v bad">−<?= e(pf_num($buAyOzet['gider'])) ?> <?= e($anaSembol) ?></div>
            <?php if ($buAyYatirim > 0): ?><div class="pf-mini muted">yatırım hariç</div><?php endif; ?>
          </div>
          <?php if ($buAyYatirimVar): ?>
          <div class="card bt-kart-yatirim">
            <div class="l">Yatırım</div>
            <div class="v yat">→<?= e(pf_num($buAyYatirim)) ?> <?= e($anaSembol) ?></div>
            <div class="pf-mini muted"><?= $buAyYatirimGeri > 0 ? '← ' . e(pf_num($buAyYatirimGeri)) . ' bozdurulup döndü' : 'harcama değil' ?></div>
          </div>
          <?php endif; ?>
          <div class="card">
            <div class="l">Net</div>
            <div class="v <?= $buAyNet >= 0 ? 'ok' : 'bad' ?>"><?= $buAyNet >= 0 ? '+' : '' ?><?= e(pf_num($buAyNet)) ?> <?= e($anaSembol) ?></div>
            <?php $buAyDuz = (float) ($buAyOzet['duzeltmeGelir'] ?? 0) + (float) ($buAyOzet['duzeltmeGider'] ?? 0); ?>
            <?php if ($buAyDuz > 0): ?><div class="pf-mini muted">düzeltme kayıtları hariç</div><?php endif; ?>
          </div>
        </div>
      </section>

      <!-- Portföy özeti -->
      <section class="home-sec home-sec-portfoy">
        <div class="home-bolum">
          <h3>Portföy</h3>
          <a href="portfoy">detay →</a>
        </div>
        <div class="home-portfoy">
          <div>
            <div class="l" style="font-size:.68rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--text-faint);">Toplam Değer</div>
            <div class="v"><?= e(pf_num($portfoyDeger)) ?> <?= e($anaSembol) ?></div>
          </div>
          <?php
            $tNet = $pf['toplam']['netAna'];
            $tKz  = $portfoyDeger - $tNet;
            $tKzY = $tNet > 0 ? $tKz / $tNet * 100 : null;
          ?>
          <div>
            <div class="l" style="font-size:.68rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--text-faint);">Nominal K/Z</div>
            <div class="v <?= $tKz >= 0 ? 'pos' : 'neg' ?>" style="font-size:1rem;"><?= $tKz >= 0 ? '+' : '' ?><?= e(pf_num($tKz)) ?> <?= e($anaSembol) ?><?php if ($tKzY !== null): ?> <span class="pf-mini">(<?= $tKzY >= 0 ? '+' : '' ?>%<?= e(pf_num($tKzY)) ?>)</span><?php endif; ?></div>
          </div>
          <a href="portfoy" class="btn btn-secondary pf-btn-fit" style="text-decoration:none;">Portföye Git</a>
        </div>
      </section>

      <!-- Son hareketler -->
      <section class="home-sec home-sec-hareketler">
        <div class="home-bolum">
          <h3>Son Hareketler</h3>
          <a href="butce?tab=hareketler">tümü →</a>
        </div>
        <?php if (empty($sonHareketler)): ?>
          <div class="empty-state" style="padding:24px;">Henüz para hareketi yok. Yukarıdaki hızlı tuşlarla ilk gelir/giderinizi kaydedin.</div>
        <?php else: ?>
        <div class="home-liste">
          <?php foreach ($sonHareketler as $h):
            $hesap = $hesaplar[(int) $h['hesap_id']] ?? null;
            $kat = $h['kategori_id'] ? ($kategoriler[(int) $h['kategori_id']] ?? null) : null;
            $karsi = $h['karsi_hesap_id'] ? ($hesaplar[(int) $h['karsi_hesap_id']] ?? null) : null;
            $bSem = $hesap ? ($birimler[(int) $hesap['para_birimi_id']]['sembol'] ?: $birimler[(int) $hesap['para_birimi_id']]['kod']) : '';
            if ($h['tip'] === 'transfer') {
              $ikon = '⇄'; $renk = '#2F6FED';
              $baslik = 'Transfer → ' . ($karsi ? $karsi['ad'] : 'silinmiş hesap');
            } else {
              $ikon = $kat['ikon'] ?? ($h['tip'] === 'gider' ? '💸' : '💰');
              $renk = $kat['renk'] ?? '#64748B';
              $baslik = $kat['ad'] ?? '—';
            }
          ?>
          <div class="bt-hareket">
            <span class="bt-h-ikon" style="--c: <?= e($renk) ?>"><?= e($ikon) ?></span>
            <div class="bt-h-orta">
              <div class="bt-h-baslik"><?= e($baslik) ?></div>
              <div class="bt-h-alt"><?= e($hesap['ad'] ?? 'silinmiş hesap') ?> · <?= e(date('d.m.Y', strtotime($h['tarih']))) ?></div>
            </div>
            <div class="bt-h-sag">
              <div class="bt-h-tutar <?= $h['tip'] === 'gider' ? 'neg' : ($h['tip'] === 'gelir' ? 'pos' : '') ?>">
                <?= $h['tip'] === 'gider' ? '−' : ($h['tip'] === 'gelir' ? '+' : '') ?><?= e(pf_num((float) $h['tutar'])) ?> <?= e($bSem) ?>
              </div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </section>

    </div>

    <!-- ===================== AYARLAR ===================== -->
    <div data-tab-panel="settings">
      <div class="settings-grid" style="margin-top:18px;">

        <div class="settings-panel">
          <h3>Profil Fotoğrafı</h3>
          <div class="desc">
            PNG, JPG veya JPEG formatında, en fazla 3MB.
            <br><span style="color:var(--text-faint);">Fotoğrafınız sunucuda şifrelenerek saklanır ve yalnızca siz görebilirsiniz.</span>
          </div>
          <form method="POST" action="dashboard?tab=settings" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="update_photo">
            <div class="photo-row">
              <div class="photo-preview" id="photo-preview-img">
                <?php if (hasViewableAvatar($user)): ?>
                  <img src="<?= e(avatarUrl($user)) ?>" alt="">
                <?php else: ?>
                  <?= e($initials) ?>
                <?php endif; ?>
              </div>
              <div>
                <label class="file-input-label">
                  <input type="file" name="profile_photo" id="profile_photo_input" accept=".png,.jpg,.jpeg,image/png,image/jpeg" required>
                  Fotoğraf Seç
                </label>
                <div class="file-hint" id="file-selected-name">Henüz dosya seçilmedi.</div>
              </div>
            </div>
            <button type="submit" class="btn">Fotoğrafı Güncelle</button>
          </form>
          <?php if (!empty($user['avatar_file'])): ?>
          <form method="POST" action="dashboard?tab=settings" style="margin-top:10px;">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="delete_photo">
            <button type="submit" class="btn btn-secondary">Fotoğrafı Kaldır</button>
          </form>
          <?php endif; ?>
        </div>

        <div class="settings-panel">
          <h3>Ana Şifreyi Değiştir</h3>
          <div class="desc">
            Mevcut ana şifrenizi doğrulayarak yeni bir ana şifre belirleyebilirsiniz.
            <br><span style="color:var(--text-faint);">Şifre en az 8 karakter olmalı, en az bir harf ve bir rakam içermelidir. Şifre değişince oturumunuz kapanmaz ve 6 haneli PIN kodunuz aynen çalışmaya devam eder.</span>
          </div>
          <form method="POST" action="dashboard?tab=settings" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="change_password">

            <div class="field">
              <label for="current_master_password">Mevcut Ana Şifreniz</label>
              <div class="field-input-wrap">
                <input type="password" id="current_master_password" name="current_master_password" placeholder="Mevcut şifreniz" autocomplete="current-password" required>
                <button type="button" class="toggle-pass" data-target="current_master_password">GÖSTER</button>
              </div>
            </div>

            <div class="field">
              <label for="new_master_password">Yeni Ana Şifre</label>
              <div class="field-input-wrap">
                <input type="password" id="new_master_password" name="new_master_password" placeholder="Yeni şifreniz" autocomplete="new-password" required>
                <button type="button" class="toggle-pass" data-target="new_master_password">GÖSTER</button>
              </div>
            </div>

            <div class="field">
              <label for="new_master_password_confirm">Yeni Ana Şifre (Tekrar)</label>
              <div class="field-input-wrap">
                <input type="password" id="new_master_password_confirm" name="new_master_password_confirm" placeholder="Yeni şifreniz (tekrar)" autocomplete="new-password" required>
                <button type="button" class="toggle-pass" data-target="new_master_password_confirm">GÖSTER</button>
              </div>
            </div>

            <button type="submit" class="btn">Ana Şifreyi Güncelle</button>
          </form>
        </div>

        <div class="settings-panel">
          <h3>6 Haneli PIN Kodunu Değiştir</h3>
          <div class="desc">PIN değiştirmek için ana şifrenizi doğrulamanız gerekir.</div>
          <form method="POST" action="dashboard?tab=settings">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="change_pin">

            <div class="field">
              <label for="current_password">Mevcut Ana Şifreniz</label>
              <div class="field-input-wrap">
                <input type="password" id="current_password" name="current_password" placeholder="Ana şifreniz" required>
                <button type="button" class="toggle-pass" data-target="current_password">GÖSTER</button>
              </div>
            </div>

            <div class="field">
              <label>Yeni PIN</label>
              <div class="pin-boxes" data-hidden-input="new-pin-hidden">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
              </div>
              <input type="hidden" name="new_pin" id="new-pin-hidden">
            </div>

            <div class="field">
              <label>Yeni PIN Tekrar</label>
              <div class="pin-boxes" data-hidden-input="new-pin-confirm-hidden">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
                <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="1" autocomplete="off">
              </div>
              <input type="hidden" name="new_pin_confirm" id="new-pin-confirm-hidden">
            </div>

            <button type="submit" class="btn">PIN'i Güncelle</button>
          </form>
        </div>

        <?php if ((int) $user['pin_enabled'] === 1): ?>
        <div class="settings-panel">
          <h3>Hızlı PIN Girişini Kapat</h3>
          <div class="desc">Bu işlem sonrası bu cihaz dahil hiçbir yerde PIN ile giriş yapılamaz; her girişte ana şifreniz gerekir.</div>
          <form method="POST" action="dashboard?tab=settings">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="disable_pin">
            <div class="field">
              <label for="current_password_disable">Mevcut Ana Şifreniz</label>
              <input type="password" id="current_password_disable" name="current_password_disable" placeholder="Ana şifreniz" required>
            </div>
            <button type="submit" class="btn btn-danger">Hızlı PIN Girişini Devre Dışı Bırak</button>
          </form>
        </div>
        <?php endif; ?>

        <div class="settings-panel">
          <h3>Profil Güncelleme Geçmişi</h3>
          <div class="desc">Fotoğraf ve PIN üzerindeki son <?= MAX_LOGIN_LOG_ENTRIES ?> değişiklik burada listelenir.</div>
          <div class="log-table-wrap">
            <?php if (empty($profileLogs)): ?>
              <div class="empty-state">Henüz bir profil güncellemesi yapılmadı.</div>
            <?php else: ?>
              <table class="log-table">
                <thead><tr><th>Tarih / Saat</th><th>İşlem</th><th>IP Adresi</th><th>Cihaz</th></tr></thead>
                <tbody>
                  <?php foreach ($profileLogs as $log): ?>
                    <tr>
                      <td><?= e($log['datetime'] ?? '-') ?></td>
                      <td><?= e($log['action'] ?? '-') ?></td>
                      <td><?= e($log['ip'] ?? '-') ?></td>
                      <td><?= e(($log['browser'] ?? '-') . ' / ' . ($log['os'] ?? '-')) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </div>

        <div class="settings-panel">
          <h3>Son Giriş Kayıtları</h3>
          <p class="desc">Hesabınıza ait son <?= MAX_LOGIN_LOG_ENTRIES ?> giriş; yöntem, tarih/saat, IP, tarayıcı ve cihaz bilgisiyle listelenir.</p>
          <div class="log-table-wrap" style="margin-top:10px;">
            <?php if (empty($loginLogs)): ?>
              <div class="empty-state">Henüz kayıtlı giriş geçmişi yok.</div>
            <?php else: ?>
              <table class="log-table">
                <thead><tr><th>Tarih / Saat (İstanbul)</th><th>Yöntem</th><th>IP Adresi</th><th>Tarayıcı</th><th>Sistem</th><th>Cihaz</th></tr></thead>
                <tbody>
                  <?php foreach ($loginLogs as $idx => $log): ?>
                    <tr>
                      <td><?= e($log['datetime'] ?? '-') ?><?php if ($idx === 0): ?> <span class="badge">bu oturum</span><?php endif; ?></td>
                      <td><span class="badge gold"><?= e($methodLabels[$log['method'] ?? 'master'] ?? 'Ana Şifre') ?></span></td>
                      <td><?= e($log['ip'] ?? '-') ?></td>
                      <td><?= e($log['browser'] ?? '-') ?></td>
                      <td><?= e($log['os'] ?? '-') ?></td>
                      <td><?= e($log['device'] ?? '-') ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </div>

        <div class="settings-panel">
          <h3>Güvenli Çıkış</h3>
          <div class="desc">Bu cihazdaki oturumu ve hızlı PIN girişi hakkını tamamen sonlandırır. Bir sonraki girişte kullanıcı adı ve ana şifrenizle giriş yapmanız gerekir.</div>
          <form method="POST" action="logout">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <button type="submit" class="btn btn-danger">Güvenli Çıkış Yap</button>
          </form>
        </div>

      </div>
    </div>

  </main>
</div>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<?php $altMenuAktif = 'ana'; require __DIR__ . '/includes/alt_menu.php'; ?>
</body>
</html>
