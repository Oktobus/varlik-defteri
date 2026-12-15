<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * MOBİL ALT MENÜ ÇUBUĞU
 * Telefonda ekranın altında sabit duran, başparmakla erişilebilen ana
 * gezinme çubuğu (mobil bankacılık uygulamalarının standardı).
 * Masaüstünde CSS ile tamamen gizlenir — üstteki gezinme orada kalır.
 *
 * NOT: "Rapor" bilinçli olarak YOKTUR. Rapor sayfası yazdırma/PDF odaklıdır
 * ve masaüstünde kullanılır; telefonda menüyü meşgul etmemesi için yalnızca
 * masaüstü gezinmesinde yer alır (sayfanın kendisi mobilde de açılabilir).
 *
 * Kullanım: sayfanın </body> etiketinden hemen önce
 *   $altMenuAktif = 'ana'|'portfoy'|'butce';
 *   require __DIR__ . '/includes/alt_menu.php';
 */
$altMenuAktif = $altMenuAktif ?? '';
$altMenuOgeler = [
    ['ana',     'dashboard', 'Ana Sayfa', 'M3 10.5 12 3l9 7.5M5 9.5V20h14V9.5'],
    ['portfoy', 'portfoy',   'Portföy',   'M4 19V9m5 10V5m5 14v-7m5 7V11'],
    ['butce',   'butce',     'Bütçe',     'M3 8h18v11H3zM3 8l2-4h14l2 4M8 13h8'],
];
?>
<nav class="alt-menu" aria-label="Ana gezinme">
  <?php foreach ($altMenuOgeler as [$anahtar, $url, $etiket, $ikon]): ?>
  <a href="<?= e($url) ?>" class="alt-menu-oge<?= $altMenuAktif === $anahtar ? ' aktif' : '' ?>"
     <?= $altMenuAktif === $anahtar ? 'aria-current="page"' : '' ?>>
    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
      <path d="<?= e($ikon) ?>" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
    <span><?= e($etiket) ?></span>
  </a>
  <?php endforeach; ?>
</nav>
