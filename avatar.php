<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * =====================================================================
 *  avatar.php — PROFİL FOTOĞRAFI GÜVENLİ SERVİS UCU
 * =====================================================================
 *
 *  ESKİ SORUN
 *  ----------
 *  Fotoğraflar uploads/userDb/ altında açıkta duruyordu ve adresleri
 *  tahmin edilebilirdi:
 *      https://site.com/finance/uploads/userDb/1_2026-08-16_152613_profilphoto.jpg
 *  Bu adresi bilen (veya deneyerek bulan) HERKES, hiç giriş yapmadan
 *  fotoğrafı görebiliyordu.
 *
 *  ÇÖZÜM
 *  -----
 *  • Fotoğraflar artık web'den erişilemeyen storage/avatars/ klasöründe,
 *    AES-256-GCM ile ŞİFRELİ duruyor.
 *  • Bu betik HİÇBİR parametre (id, kullanıcı, dosya adı) kabul etmez.
 *    Her zaman yalnızca "isteği yapan oturumun sahibinin" fotoğrafını verir.
 *    Dolayısıyla başkasının fotoğrafını istemenin bir yolu yoktur.
 *  • Çözme anahtarı yalnızca kullanıcı parolasını/PIN'ini girdiğinde
 *    oturuma yüklenir; oturum yoksa dosya çözülemez bile.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

/* Bu görsel asla önbelleğe alınmamalı, paylaşılmamalı, indekslenmemeli */
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noimageindex');
header('Content-Disposition: inline; filename="avatar"');
header('Cross-Origin-Resource-Policy: same-origin');

/** Fotoğraf verilemiyorsa: bilgi sızdırmadan boş/şeffaf yanıt dön */
function avatarDeny(int $code = 403): never
{
    http_response_code($code);
    header('Content-Type: image/gif');
    // 1x1 şeffaf GIF — arayüzde kırık resim ikonu çıkmasın
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    exit;
}

/* =====================================================================
 *  İKİ GEÇERLİ YOL VARDIR — HER İKİSİ DE "YALNIZCA SAHİBİ" KURALINI KORUR
 *
 *  A) AÇIK OTURUM: Kullanıcı parolasını/PIN'ini girmiştir, çözme anahtarı
 *     oturumun belleğindedir. (Panel, menü, ayarlar...)
 *
 *  B) CİHAZ GÜVENİ: Henüz oturum yok (PIN giriş ekranı) ya da oturum kilitli.
 *     Bu durumda anahtar, YALNIZCA bu tarayıcının httponly çerezinde duran
 *     ham cihaz token'ıyla çözülür. Çerezi olmayan hiç kimse — adresi bilse,
 *     hatta veritabanını ele geçirse bile — fotoğrafı göremez.
 *
 *  Her iki yolda da istek hiçbir parametre kabul etmez: başkasının
 *  fotoğrafını istemenin bir yolu yoktur.
 * ===================================================================== */

$dek = null;
$row = null;

/* --- A) Açık (veya kilitli ama anahtarı duran) oturum --- */
if (!empty($_SESSION['user_id']) && sessionStillValid($pdo)) {
    $oturumDek = avatarKeyGet();
    if ($oturumDek !== null) {
        $stmt = $pdo->prepare('SELECT avatar_file, avatar_mime FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => (int) $_SESSION['user_id']]);
        $kayit = $stmt->fetch();
        if ($kayit && !empty($kayit['avatar_file'])) {
            $dek = $oturumDek;
            $row = $kayit;
        }
    }
}

/* --- B) Cihaz güven çerezi (PIN ekranı / kilitli oturum) --- */
if ($dek === null) {
    $trusted = getTrustedDeviceUser($pdo);
    if ($trusted && !empty($trusted['avatar_file'])) {
        $cihazDek = avatarDekFromDevice($trusted, $trusted['_validator'] ?? null);
        if ($cihazDek !== null) {
            $dek = $cihazDek;
            $row = $trusted;
        }
    }
}

if ($dek === null || $row === null) {
    avatarDeny(403);
}

/* --- 5. Çöz ve gönder --- */
$data = avatarReadDecrypted($row['avatar_file'], $dek);
if ($data === null) {
    avatarDeny(404);
}

$mime = in_array($row['avatar_mime'] ?? '', ['image/png', 'image/jpeg'], true)
    ? $row['avatar_mime']
    : 'image/jpeg';

header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($data));
echo $data;
