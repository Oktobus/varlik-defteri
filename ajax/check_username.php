<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Kullanıcı adı müsaitlik kontrolü (kayıt formu için)
 *
 * GÜVENLİK NOTU
 * -------------
 * Bu uç nokta doğası gereği "bu kullanıcı adı var mı?" sorusunu yanıtlar.
 * Kötüye kullanıldığında bir kullanıcı adı listesi çıkarmak için
 * kullanılabilir. Bu yüzden:
 *   • Yalnızca aynı siteden gelen (same-origin) isteklere yanıt verilir
 *   • Oturum başına dakikada en fazla 20 sorgu kabul edilir
 *   • Yanıt önbelleğe alınmaz ve arama motorlarına kapalıdır
 */

require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

/* --- Yalnızca site içinden yapılan istekler --- */
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
if ($fetchSite !== null && !in_array($fetchSite, ['same-origin', 'same-site', 'none'], true)) {
    http_response_code(403);
    echo json_encode(['available' => false, 'reason' => 'forbidden']);
    exit;
}

/* --- Hız sınırı: 60 saniyede en fazla 20 sorgu --- */
if (!rateLimitHit('check_username', 20, 60)) {
    http_response_code(429);
    echo json_encode(['available' => false, 'reason' => 'rate_limited']);
    exit;
}

$username = trim($_GET['username'] ?? '');

if (!isValidUsernameFormat($username)) {
    echo json_encode(['available' => false, 'reason' => 'invalid_format']);
    exit;
}

echo json_encode(['available' => !isUsernameTaken($pdo, $username)]);
