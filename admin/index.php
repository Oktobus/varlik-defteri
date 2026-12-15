<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * =====================================================================
 *  YÖNETİM PANELİ — KULLANICI YÖNETİMİ
 * =====================================================================
 *  Bu panel, kullanıcıların gördüğü panelden (dashboard) TAMAMEN AYRIDIR.
 *  Yalnızca users.yetki = 1 olan hesaplar erişebilir; diğer herkes 404 alır.
 */

require_once __DIR__ . '/_bootstrap.php';

/* =====================================================================
 *  POST İŞLEMLERİ
 * ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['admin_flash_error'] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
        adminRedirect('index.php');
    }

    $action   = $_POST['action'] ?? '';
    $targetId = (int) ($_POST['user_id'] ?? 0);

    // Geri dönülecek adres: yalnızca izin verilen parametreler yeniden kurulur
    // (kullanıcıdan gelen ham adrese asla yönlendirme yapılmaz)
    $backQuery = [];
    parse_str((string) parse_url((string) ($_POST['back'] ?? ''), PHP_URL_QUERY), $bq);
    foreach (['q', 'f', 's'] as $k) {
        if (isset($bq[$k]) && is_string($bq[$k]) && $bq[$k] !== '') {
            $backQuery[$k] = mb_substr($bq[$k], 0, 100);
        }
    }
    $back = 'index.php' . ($backQuery ? '?' . http_build_query($backQuery) : '');

    $result = ['ok' => false, 'msg' => 'Bilinmeyen işlem.'];

    switch ($action) {
        case 'ban':
            $result = adminBanUser($pdo, $admin, $targetId, (string) ($_POST['reason'] ?? ''));
            break;

        case 'unban':
            $result = adminUnbanUser($pdo, $admin, $targetId);
            break;

        case 'grant_admin':
            $result = adminSetYetki($pdo, $admin, $targetId, 1);
            break;

        case 'revoke_admin':
            $result = adminSetYetki($pdo, $admin, $targetId, 0);
            break;

        case 'delete':
            // Silme, kullanıcı adının harfi harfine yazılmasını gerektirir
            $target = adminGetUser($pdo, $targetId);
            $typed  = trim((string) ($_POST['confirm_username'] ?? ''));
            if (!$target) {
                $result = ['ok' => false, 'msg' => 'Kullanıcı bulunamadı.'];
            } elseif ($typed !== $target['username']) {
                $result = ['ok' => false, 'msg' => 'Silme onaylanmadı: kullanıcı adını birebir yazmalısınız.'];
            } else {
                $result = adminDeleteUser($pdo, $admin, $targetId);
            }
            break;
    }

    $_SESSION[$result['ok'] ? 'admin_flash' : 'admin_flash_error'] = $result['msg'];
    adminRedirect($back);
}

/* =====================================================================
 *  LİSTE VERİSİ
 * ===================================================================== */
$q       = trim((string) ($_GET['q'] ?? ''));
$filter  = in_array($_GET['f'] ?? '', ['active', 'banned', 'admin'], true) ? $_GET['f'] : '';
$page    = max(1, (int) ($_GET['s'] ?? 1));
$perPage = 20;

$total   = adminUserCount($pdo, $q, $filter);
$pages   = max(1, (int) ceil($total / $perPage));
$page    = min($page, $pages);
$users   = adminUserList($pdo, $q, $filter, $page, $perPage);
$stats   = adminDashboardStats($pdo);

$queryBase = http_build_query(array_filter(['q' => $q, 'f' => $filter]));
$backParam = 'index.php' . ($queryBase ? '?' . $queryBase . '&s=' . $page : '?s=' . $page);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title>Yönetim Paneli · Varlık Defteri</title>
<link rel="stylesheet" href="<?= e('../assets/css/admin.css?v=' . (is_file(__DIR__ . '/../assets/css/admin.css') ? filemtime(__DIR__ . '/../assets/css/admin.css') : 1)) ?>">
</head>
<body>

<header class="ad-top">
  <div class="ad-top-in">
    <div class="ad-brand">
      <span class="ad-shield">🛡</span>
      <div>
        <div class="ad-title">Yönetim Paneli</div>
        <div class="ad-sub">Varlık Defteri · yalnızca yetkili erişim</div>
      </div>
    </div>
    <div class="ad-top-right">
      <span class="ad-who"><?= e($admin['full_name']) ?> <b>@<?= e($admin['username']) ?></b></span>
      <a class="ad-btn ad-btn-ghost" href="log.php">Denetim Kaydı</a>
      <a class="ad-btn ad-btn-ghost" href="../dashboard">Kullanıcı Paneli</a>
      <form method="POST" action="../logout" style="display:inline;">
        <input type="hidden" name="csrf_token" value="<?= e($adminCsrf) ?>">
        <button type="submit" class="ad-btn ad-btn-ghost">Çıkış</button>
      </form>
    </div>
  </div>
</header>

<main class="ad-wrap">

  <?php if ($adminFlash): ?>
    <div class="ad-alert ad-ok"><?= e($adminFlash) ?></div>
  <?php endif; ?>
  <?php if ($adminFlashE): ?>
    <div class="ad-alert ad-err"><?= e($adminFlashE) ?></div>
  <?php endif; ?>

  <!-- ÖZET -->
  <section class="ad-stats">
    <div class="ad-stat"><div class="n"><?= (int) $stats['toplam'] ?></div><div class="l">Toplam Kullanıcı</div></div>
    <div class="ad-stat"><div class="n ok"><?= (int) $stats['aktif'] ?></div><div class="l">Aktif</div></div>
    <div class="ad-stat"><div class="n bad"><?= (int) $stats['engelli'] ?></div><div class="l">Engelli</div></div>
    <div class="ad-stat"><div class="n"><?= (int) $stats['yonetici'] ?></div><div class="l">Yönetici</div></div>
    <div class="ad-stat"><div class="n"><?= (int) $stats['bugun'] ?></div><div class="l">Bugün Kayıt</div></div>
  </section>

  <!-- ARAMA / FİLTRE -->
  <section class="ad-card">
    <form method="GET" action="index.php" class="ad-filter">
      <input type="text" name="q" value="<?= e($q) ?>" placeholder="Kullanıcı adı, e-posta veya ad soyad ara…" maxlength="100">
      <select name="f">
        <option value="">Tümü</option>
        <option value="active" <?= $filter === 'active' ? 'selected' : '' ?>>Yalnızca aktif</option>
        <option value="banned" <?= $filter === 'banned' ? 'selected' : '' ?>>Yalnızca engelli</option>
        <option value="admin"  <?= $filter === 'admin'  ? 'selected' : '' ?>>Yalnızca yönetici</option>
      </select>
      <button type="submit" class="ad-btn">Ara</button>
      <?php if ($q !== '' || $filter !== ''): ?>
        <a class="ad-btn ad-btn-ghost" href="index.php">Temizle</a>
      <?php endif; ?>
    </form>
  </section>

  <!-- KULLANICI TABLOSU -->
  <section class="ad-card">
    <div class="ad-card-head">
      <h2>Kullanıcılar</h2>
      <span class="ad-count"><?= (int) $total ?> kayıt · sayfa <?= (int) $page ?>/<?= (int) $pages ?></span>
    </div>

    <?php if (!$users): ?>
      <p class="ad-empty">Aramanıza uyan kullanıcı bulunamadı.</p>
    <?php else: ?>
    <div class="ad-table-scroll">
      <table class="ad-table">
        <thead>
          <tr>
            <th>#</th>
            <th>Kullanıcı</th>
            <th>E-posta</th>
            <th>Durum</th>
            <th>Yetki</th>
            <th>Son Giriş</th>
            <th>Kayıt</th>
            <th class="right">İşlem</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <?php
            $son = adminSonGiris($u['last_login_log'] ?? null);
            $isSelf = (int) $u['id'] === (int) $admin['id'];
          ?>
          <tr class="<?= $u['status'] === 'banned' ? 'banned' : '' ?>">
            <td class="mono"><?= (int) $u['id'] ?></td>
            <td>
              <div class="ad-user">
                <span class="ad-ava"><?= e(mb_strtoupper(mb_substr($u['full_name'] ?: $u['username'], 0, 1))) ?></span>
                <span>
                  <b><?= e($u['full_name']) ?></b><?= $isSelf ? ' <span class="ad-tag">siz</span>' : '' ?>
                  <small>@<?= e($u['username']) ?></small>
                </span>
              </div>
            </td>
            <td class="mono small"><?= e($u['email']) ?></td>
            <td>
              <?php if ($u['status'] === 'banned'): ?>
                <span class="ad-pill bad">Engelli</span>
              <?php elseif ($u['status'] === 'active'): ?>
                <span class="ad-pill ok">Aktif</span>
              <?php else: ?>
                <span class="ad-pill">Pasif</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ((int) $u['yetki'] === 1): ?>
                <span class="ad-pill admin">Yönetici</span>
              <?php else: ?>
                <span class="ad-pill muted">Kullanıcı</span>
              <?php endif; ?>
            </td>
            <td class="small"><?= $son ? e(($son['datetime'] ?? '—') . ' · ' . ($son['ip'] ?? '')) : '—' ?></td>
            <td class="small"><?= e(adminTarih($u['created_at'])) ?></td>
            <td class="right nowrap">
              <a class="ad-btn ad-btn-sm ad-btn-ghost" href="kullanici.php?id=<?= (int) $u['id'] ?>">Detay</a>

              <?php if (!$isSelf): ?>
                <?php if ($u['status'] === 'banned'): ?>
                  <form method="POST" action="index.php" class="inline">
                    <input type="hidden" name="csrf_token" value="<?= e($adminCsrf) ?>">
                    <input type="hidden" name="action" value="unban">
                    <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                    <input type="hidden" name="back" value="<?= e($backParam) ?>">
                    <button type="submit" class="ad-btn ad-btn-sm ad-btn-ok">Engeli Kaldır</button>
                  </form>
                <?php else: ?>
                  <a class="ad-btn ad-btn-sm ad-btn-warn" href="kullanici.php?id=<?= (int) $u['id'] ?>#ban">Engelle</a>
                <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($pages > 1): ?>
      <nav class="ad-pager">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
          <a class="<?= $i === $page ? 'on' : '' ?>"
             href="index.php?<?= e($queryBase ? $queryBase . '&' : '') ?>s=<?= $i ?>"><?= $i ?></a>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
    <?php endif; ?>
  </section>

  <p class="ad-note">
    <b>Engelleme:</b> kullanıcının verileri sistemde kalır, yalnızca giriş yapamaz; açık oturumu da anında düşer.<br>
    <b>Silme:</b> kullanıcıya ait portföy, bütçe, hesap, işlem, kategori ve şifreli profil fotoğrafı dâhil <u>her şey</u> kalıcı olarak silinir. Geri alınamaz.
  </p>

</main>
</body>
</html>
