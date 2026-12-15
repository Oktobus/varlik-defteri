<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * YÖNETİM PANELİ — DENETİM KAYDI
 * Hangi yönetici, ne zaman, hangi kullanıcıya ne yaptı?
 * Kayıtlar silinen kullanıcılar için de korunur.
 */

require_once __DIR__ . '/_bootstrap.php';

$page    = max(1, (int) ($_GET['s'] ?? 1));
$perPage = 40;
$offset  = ($page - 1) * $perPage;

$total = 0;
$rows  = [];
try {
    $total = (int) ($pdo->query('SELECT COUNT(*) AS c FROM admin_log')->fetch()['c'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM admin_log ORDER BY id DESC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset);
    $stmt->execute();
    $rows = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('admin_log okunamadi: ' . $e->getMessage());
}
$pages = max(1, (int) ceil($total / $perPage));

$etiket = [
    'ban'          => ['Engelledi', 'bad'],
    'unban'        => ['Engeli kaldırdı', 'ok'],
    'delete'       => ['Kalıcı sildi', 'bad'],
    'grant_admin'  => ['Yönetici yaptı', 'admin'],
    'revoke_admin' => ['Yetkiyi aldı', 'muted'],
];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Denetim Kaydı · Yönetim Paneli</title>
<link rel="stylesheet" href="<?= e('../assets/css/admin.css?v=' . (is_file(__DIR__ . '/../assets/css/admin.css') ? filemtime(__DIR__ . '/../assets/css/admin.css') : 1)) ?>">
</head>
<body>

<header class="ad-top">
  <div class="ad-top-in">
    <div class="ad-brand">
      <span class="ad-shield">🛡</span>
      <div><div class="ad-title">Denetim Kaydı</div><div class="ad-sub">Yönetici işlemleri geçmişi</div></div>
    </div>
    <div class="ad-top-right"><a class="ad-btn ad-btn-ghost" href="index.php">← Listeye Dön</a></div>
  </div>
</header>

<main class="ad-wrap">
  <section class="ad-card">
    <div class="ad-card-head"><h2>Kayıtlar</h2><span class="ad-count"><?= (int) $total ?> kayıt</span></div>

    <?php if (!$rows): ?>
      <p class="ad-empty">Henüz yönetici işlemi yapılmadı.</p>
    <?php else: ?>
    <div class="ad-table-scroll">
      <table class="ad-table">
        <thead><tr><th>Tarih</th><th>Yönetici</th><th>İşlem</th><th>Hedef</th><th>Açıklama</th><th>IP</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <?php [$lbl, $cls] = $etiket[$r['action']] ?? [$r['action'], 'muted']; ?>
          <tr>
            <td class="small mono"><?= e(adminTarih($r['created_at'])) ?></td>
            <td class="small">@<?= e($r['admin_username']) ?></td>
            <td><span class="ad-pill <?= e($cls) ?>"><?= e($lbl) ?></span></td>
            <td class="small">@<?= e($r['target_username'] ?? '—') ?> <span class="mono">#<?= (int) $r['target_id'] ?></span></td>
            <td class="small"><?= e($r['detail'] ?? '—') ?></td>
            <td class="small mono"><?= e($r['ip_address'] ?? '—') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($pages > 1): ?>
      <nav class="ad-pager">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
          <a class="<?= $i === $page ? 'on' : '' ?>" href="log.php?s=<?= $i ?>"><?= $i ?></a>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
