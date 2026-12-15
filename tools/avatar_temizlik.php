<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * =====================================================================
 *  BAKIM ARACI — ESKİ AÇIK FOTOĞRAFLARI TEMİZLE / SAHİPSİZ DOSYALARI SİL
 * =====================================================================
 *
 *  KULLANIM (yalnızca komut satırından çalışır, web'den çalıştırılamaz):
 *      php tools/avatar_temizlik.php            → sadece rapor verir
 *      php tools/avatar_temizlik.php --uygula   → gerçekten siler
 *
 *  NE YAPAR?
 *   1) uploads/userDb/ altında kalmış ESKİ ŞİFRESİZ fotoğrafları listeler.
 *      Bu dosyalar, kullanıcı bir kez ana parolasıyla giriş yaptığında
 *      otomatik olarak şifreli depoya taşınır. Uzun süre giriş yapmayan
 *      hesaplar için burada kalırlar; --uygula ile hepsini silebilirsiniz
 *      (fotoğraf kaybolur, hesap etkilenmez).
 *   2) storage/avatars/ içinde veritabanında karşılığı olmayan
 *      (sahipsiz / artık) şifreli dosyaları bulur ve siler.
 *
 *  NOT: Hosting panelinizde "Cron Jobs" veya "SSH" yoksa bu aracı
 *  çalıştırmanız zorunlu değildir; sistem onsuz da güvenli çalışır.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Bulunamadı.');
}

require_once __DIR__ . '/../config/config.php';

$uygula = in_array('--uygula', $argv ?? [], true);

echo "==============================================\n";
echo " Avatar bakım aracı " . ($uygula ? "[UYGULAMA MODU]" : "[ÖNİZLEME — hiçbir şey silinmez]") . "\n";
echo "==============================================\n\n";

/* --- 1. Eski şifresiz fotoğraflar --- */
$eskiler = glob(LEGACY_PHOTO_DIR . '*.{png,jpg,jpeg,gif,webp}', GLOB_BRACE) ?: [];
echo "1) uploads/userDb içindeki şifresiz dosyalar: " . count($eskiler) . "\n";
foreach ($eskiler as $f) {
    echo '   - ' . basename($f) . ' (' . round(filesize($f) / 1024) . " KB)\n";
    if ($uygula) {
        @unlink($f);
    }
}
if ($uygula && $eskiler) {
    echo "   → silindi.\n";
}

/* --- 2. Sahipsiz şifreli dosyalar --- */
$kayitli = [];
foreach ($pdo->query('SELECT avatar_file FROM users WHERE avatar_file IS NOT NULL') as $r) {
    $kayitli[$r['avatar_file']] = true;
}

$diskte = glob(AVATAR_DIR . '*.enc') ?: [];
$artik = [];
foreach ($diskte as $f) {
    if (!isset($kayitli[basename($f)])) {
        $artik[] = $f;
    }
}

echo "\n2) storage/avatars içindeki toplam şifreli dosya: " . count($diskte) . "\n";
echo "   Veritabanında karşılığı olmayan (sahipsiz): " . count($artik) . "\n";
foreach ($artik as $f) {
    echo '   - ' . basename($f) . "\n";
    if ($uygula) {
        @unlink($f);
    }
}
if ($uygula && $artik) {
    echo "   → silindi.\n";
}

echo "\nBitti." . ($uygula ? "\n" : " Gerçekten silmek için: php tools/avatar_temizlik.php --uygula\n");
