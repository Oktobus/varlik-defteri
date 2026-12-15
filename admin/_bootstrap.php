<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * YÖNETİM PANELİ ÖN YÜKLEYİCİ
 *
 * admin/ klasöründeki HER dosyanın ilk satırı bu dosyayı çağırmalıdır.
 * Buradan geçmeden panelin hiçbir sayfası çalışmaz.
 *
 * Kapı: users.yetki = 1  →  içeri; başka her değer  →  404.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../includes/admin_functions.php';

// Yönetim paneli asla önbelleğe alınmasın / dizine eklenmesin
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('X-Robots-Tag: noindex, nofollow, noarchive');

/** @var array $admin Oturum sahibi yönetici kaydı */
$admin = requireAdmin();

$adminCsrf   = generateCsrfToken();
$adminFlash  = $_SESSION['admin_flash'] ?? null;
$adminFlashE = $_SESSION['admin_flash_error'] ?? null;
unset($_SESSION['admin_flash'], $_SESSION['admin_flash_error']);

/** Panel içi yönlendirme (yalnızca panel içi göreli adresler) */
function adminRedirect(string $path = 'index.php'): never
{
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:|^//|^/#', $path)) {
        $path = 'index.php';
    }
    header('Location: ' . $path);
    exit;
}

/** Tarih biçimlendirme */
function adminTarih(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('d.m.Y H:i', $ts) : '—';
}
