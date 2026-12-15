<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * YÖNETİM PANELİ — KULLANICI DETAYI
 * Tek kullanıcının bilgileri, veri özeti, giriş geçmişi ve
 * engelleme / yetki / kalıcı silme işlemleri.
 */

require_once __DIR__ . '/_bootstrap.php';

$id = (int) ($_GET['id'] ?? 0);
$u  = adminGetUser($pdo, $id);

if (!$u) {
    $_SESSION['admin_flash_error'] = 'Kullanıcı bulunamadı.';
    adminRedirect('index.php');
}

$isSelf   = (int) $u['id'] === (int) $admin['id'];
$stats    = adminUserStats($pdo, $id);
$toplamKayit = array_sum($stats);

$loginLogs = [];
if (!empty($u['last_login_log'])) {
    $d = json_decode($u['last_login_log'], true);
    if (is_array($d)) { $loginLogs = array_slice(array_reverse($d), 0, 10); }
}

$profileLogs = [];
if (!empty($u['profile_update_log'])) {
    $d = json_decode($u['profile_update_log'], true);
    if (is_array($d)) { $profileLogs = array_slice(array_reverse($d), 0, 10); }
}

$banliYapan = null;
if (!empty($u['banned_by'])) {
    $b = adminGetUser($pdo, (int) $u['banned_by']);
    $banliYapan = $b['username'] ?? null;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?= e($u['username']) ?> · Yönetim Paneli</title>
<link rel="stylesheet" href="<?= e('../assets/css/admin.css?v=' . (is_file(__DIR__ . '/../assets/css/admin.css') ? filemtime(__DIR__ . '/../assets/css/admin.css') : 1)) ?>">
</head>
<body>

<header class="ad-top">
  <div class="ad-top-in">
    <div class="ad-brand">
      <span class="ad-shield">🛡</span>
      <div>
        <div class="ad-title">Kullanıcı Detayı</div>
        <div class="ad-sub">Yönetim Paneli</div>
      </div>
    </div>
    <div class="ad-top-right">
      <a class="ad-btn ad-btn-ghost" href="index.php">← Listeye Dön</a>
    </div>
  </div>
</header>

<main class="ad-wrap">

  <?php if ($adminFlash): ?><div class="ad-alert ad-ok"><?= e($adminFlash) ?></div><?php endif; ?>
  <?php if ($adminFlashE): ?><div class="ad-alert ad-err"><?= e($adminFlashE) ?></div><?php endif; ?>

  <!-- KİMLİK KARTI -->
  <section class="ad-card">
    <div class="ad-profile">
      <div class="ad-ava big"><?= e(mb_strtoupper(mb_substr($u['full_name'] ?: $u['username'], 0, 1))) ?></div>
      <div class="ad-profile-info">
        <h2><?= e($u['full_name']) ?> <?= $isSelf ? '<span class="ad-tag">siz</span>' : '' ?></h2>
        <div class="ad-profile-meta">
          <span class="mono">@<?= e($u['username']) ?></span>
          <span class="mono"><?= e($u['email']) ?></span>
          <span class="mono">ID: <?= (int) $u['id'] ?></span>
        </div>
        <div class="ad-profile-pills">
          <?php if ($u['status'] === 'banned'): ?>
            <span class="ad-pill bad">Engelli</span>
          <?php elseif ($u['status'] === 'active'): ?>
            <span class="ad-pill ok">Aktif</span>
          <?php else: ?>
            <span class="ad-pill">Pasif</span>
          <?php endif; ?>
          <span class="ad-pill <?= (int) $u['yetki'] === 1 ? 'admin' : 'muted' ?>">
            <?= (int) $u['yetki'] === 1 ? 'Yönetici (yetki=1)' : 'Standart kullanıcı (yetki=' . (int) $u['yetki'] . ')' ?>
          </span>
          <span class="ad-pill muted">PIN <?= (int) $u['pin_enabled'] === 1 ? 'açık' : 'kapalı' ?></span>
          <span class="ad-pill muted">Fotoğraf <?= !empty($u['avatar_file']) ? 'var (şifreli)' : 'yok' ?></span>
        </div>
      </div>
    </div>

    <div class="ad-kv">
      <div><span>Kayıt tarihi</span><b><?= e(adminTarih($u['created_at'])) ?></b></div>
      <div><span>Son güncelleme</span><b><?= e(adminTarih($u['updated_log'])) ?></b></div>
      <?php if ($u['status'] === 'banned'): ?>
        <div><span>Engellenme</span><b><?= e(adminTarih($u['banned_at'])) ?></b></div>
        <div><span>Engelleyen</span><b><?= e($banliYapan ? '@' . $banliYapan : '—') ?></b></div>
        <div class="wide"><span>Gerekçe</span><b><?= e($u['ban_reason'] ?: '—') ?></b></div>
      <?php endif; ?>
    </div>

    <p class="ad-privacy">
      Bu kullanıcının profil fotoğrafı, yalnızca kendi parolasıyla açılabilen bir anahtarla şifrelenmiştir;
      yönetici dâhil hiç kimse sunucu üzerinden göremez.
    </p>
  </section>

  <!-- VERİ ÖZETİ -->
  <section class="ad-card">
    <div class="ad-card-head"><h2>Kullanıcının Verileri</h2><span class="ad-count"><?= (int) $toplamKayit ?> kayıt</span></div>
    <div class="ad-datagrid">
      <?php foreach ($stats as $label => $count): ?>
        <div class="ad-data"><div class="n"><?= (int) $count ?></div><div class="l"><?= e($label) ?></div></div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- İŞLEMLER -->
  <section class="ad-card">
    <div class="ad-card-head"><h2>İşlemler</h2></div>

    <?php if ($isSelf): ?>
      <p class="ad-empty">Kendi hesabınız üzerinde engelleme, yetki kaldırma veya silme işlemi yapamazsınız.</p>
    <?php else: ?>

      <!-- YETKİ -->
      <div class="ad-action">
        <div>
          <b>Yönetici yetkisi</b>
          <p>yetki sütunu 1 olduğunda bu kullanıcı yönetim paneline girebilir. Başka her değerde giremez.</p>
        </div>
        <form method="POST" action="index.php">
          <input type="hidden" name="csrf_token" value="<?= e($adminCsrf) ?>">
          <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
          <input type="hidden" name="back" value="<?= e('index.php') ?>">
          <?php if ((int) $u['yetki'] === 1): ?>
            <input type="hidden" name="action" value="revoke_admin">
            <button type="submit" class="ad-btn ad-btn-warn">Yetkiyi Kaldır</button>
          <?php else: ?>
            <input type="hidden" name="action" value="grant_admin">
            <button type="submit" class="ad-btn">Yönetici Yap</button>
          <?php endif; ?>
        </form>
      </div>

      <!-- BAN -->
      <div class="ad-action" id="ban">
        <div>
          <b>Hesabı engelle (ban)</b>
          <p>Kullanıcının <u>tüm verileri sistemde kalır</u>; yalnızca giriş yapamaz. Açık oturumu ilk istekte düşer, güvenilir cihaz kaydı silinir.</p>
        </div>
        <?php if ($u['status'] === 'banned'): ?>
          <form method="POST" action="index.php">
            <input type="hidden" name="csrf_token" value="<?= e($adminCsrf) ?>">
            <input type="hidden" name="action" value="unban">
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <button type="submit" class="ad-btn ad-btn-ok">Engeli Kaldır</button>
          </form>
        <?php else: ?>
          <form method="POST" action="index.php" class="ad-stack">
            <input type="hidden" name="csrf_token" value="<?= e($adminCsrf) ?>">
            <input type="hidden" name="action" value="ban">
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <input type="text" name="reason" maxlength="255" placeholder="Engelleme gerekçesi (isteğe bağlı)">
            <button type="submit" class="ad-btn ad-btn-warn">Hesabı Engelle</button>
          </form>
        <?php endif; ?>
      </div>

      <!-- SİL -->
      <div class="ad-action danger">
        <div>
          <b>Hesabı kalıcı olarak sil</b>
          <p>
            Bu kullanıcıya ait <u>her şey</u> silinir: portföy varlıkları ve işlemleri, hesaplar, kredi kartları,
            gelir-gider hareketleri, kategoriler, para birimleri, fiyat geçmişi, enflasyon kayıtları, giriş
            günlükleri ve şifreli profil fotoğrafı dosyası. <b>Bu işlem geri alınamaz.</b>
          </p>
        </div>
        <form method="POST" action="index.php" class="ad-stack">
          <input type="hidden" name="csrf_token" value="<?= e($adminCsrf) ?>">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
          <label class="ad-confirm-label">Onaylamak için kullanıcı adını yazın: <code><?= e($u['username']) ?></code></label>
          <input type="text" name="confirm_username" autocomplete="off" placeholder="<?= e($u['username']) ?>" required>
          <button type="submit" class="ad-btn ad-btn-danger">Kalıcı Olarak Sil</button>
        </form>
      </div>

    <?php endif; ?>
  </section>

  <!-- GÜNLÜKLER -->
  <section class="ad-grid2">
    <div class="ad-card">
      <div class="ad-card-head"><h2>Son Girişler</h2></div>
      <?php if (!$loginLogs): ?>
        <p class="ad-empty">Kayıt yok.</p>
      <?php else: ?>
        <ul class="ad-log">
          <?php foreach ($loginLogs as $l): ?>
            <li>
              <span class="mono"><?= e($l['datetime'] ?? '—') ?></span>
              <span><?= e(($l['browser'] ?? '?') . ' · ' . ($l['os'] ?? '?') . ' · ' . ($l['device'] ?? '?')) ?></span>
              <span class="mono small"><?= e($l['ip'] ?? '') ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>

    <div class="ad-card">
      <div class="ad-card-head"><h2>Profil Hareketleri</h2></div>
      <?php if (!$profileLogs): ?>
        <p class="ad-empty">Kayıt yok.</p>
      <?php else: ?>
        <ul class="ad-log">
          <?php foreach ($profileLogs as $l): ?>
            <li>
              <span class="mono"><?= e($l['datetime'] ?? '—') ?></span>
              <span><?= e($l['action'] ?? '') ?></span>
              <span class="mono small"><?= e($l['ip'] ?? '') ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  </section>

</main>
</body>
</html>
