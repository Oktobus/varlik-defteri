<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Genel yapılandırma dosyası
 * - Zaman dilimi
 * - Güvenli oturum (session) ayarları
 * - Güvenlik HTTP başlıkları
 * - Uygulama genelinde kullanılan sabitler
 */

// Türkiye / İstanbul saat dilimi
date_default_timezone_set('Europe/Istanbul');

/* ---------------------------------------------------------------------
 * ÇALIŞMA ORTAMI
 * Canlı sunucuda 'production' olmalıdır. 'development' yapılırsa hatalar
 * ekrana basılır — internete açık bir sitede ASLA kullanmayın.
 * ------------------------------------------------------------------ */
if (!defined('APP_ENV')) {
    define('APP_ENV', 'production');
}

// Hataları kullanıcıya gösterme, sadece logla
ini_set('display_errors', APP_ENV === 'development' ? '1' : '0');
ini_set('display_startup_errors', APP_ENV === 'development' ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// --- Güvenlik sabitleri ---
define('MAX_LOGIN_ATTEMPTS', 3);          // İzin verilen yanlış giriş sayısı (IP başına)
define('MAX_ACCOUNT_ATTEMPTS', 5);        // Aynı hesaba yapılan yanlış giriş sayısı
define('BLOCK_MINUTES', 40);              // Blok süresi (dakika)
define('MAX_LOGIN_LOG_ENTRIES', 30);      // Kullanıcı başına saklanacak son giriş kaydı sayısı
define('SESSION_NAME', 'auth_sess');

/* ---------------------------------------------------------------------
 * OTURUM ÖMRÜ — "SÜRESİZ OTURUM" MODELİ
 *
 *  KURAL 1 (süresiz oturum):
 *    Kullanıcı adı + ana şifre ile bir kez giriş yapıldıktan sonra oturum,
 *    kullanıcı KENDİSİ "Güvenli Çıkış Yap" demedikçe kapanmaz. Sekme
 *    kapatılsa, tarayıcı tamamen kapatılsa, telefon/bilgisayar kapatılsa
 *    ve aylar sonra girilse bile ana şifre BİR DAHA sorulmaz.
 *
 *  KURAL 2 (15 dk hareketsizlik → yalnızca PIN):
 *    15 dakika işlem yapılmazsa oturum SİLİNMEZ, sadece KİLİTLENİR.
 *    Kilit 6 haneli PIN ile açılır; kullanıcı adı / ana şifre istenmez.
 *
 *  KURAL 3 (kullanıcı çıkış yaparsa):
 *    "Güvenli Çıkış Yap" hem oturumu hem cihaz güven çerezini siler;
 *    bir sonraki girişte kullanıcı adı + ana şifre zorunlu olur.
 *
 *  Bu nedenle aşağıdaki "mutlak" süre, pratikte sonsuz kabul edilecek
 *  kadar uzun (~10 yıl) seçilmiştir. Oturumu bitiren tek şey, kullanıcının
 *  kendi çıkışıdır.
 * ------------------------------------------------------------------ */
define('SESSION_IDLE_TIMEOUT', 15 * 60);            // 15 dk hareketsizlikte oturum KİLİTLENİR (PIN ile açılır)
define('SESSION_ABSOLUTE_TIMEOUT', 3650 * 86400);   // ~10 yıl → pratikte süresiz
// Oturum kimliğinin periyodik yenilenmesi. Yenileme sırasında eski oturum
// dosyası silindiği için, çok sık yenilemek (eskiden 15 dk) yıllarca açık
// kalacak bir oturumda "iki sekme aynı anda istek attı" durumunda seyrek de
// olsa oturum düşmesine yol açabiliyordu. Kimlik zaten her giriş ve her kilit
// açmada yenilendiğinden, periyodik yenileme 24 saate çekildi.
define('SESSION_REGEN_INTERVAL', 24 * 3600);
define('REMEMBER_ME_DAYS', 3650);                   // Cihaz güven çerezi ~10 yıl → pratikte süresiz

// Oturum ve cihaz güven çerezlerinin ortak SameSite politikası.
// 'Strict' yerine 'Lax': dışarıdan gelen bir bağlantıyla (e-posta, yer imi,
// WhatsApp vb.) siteye girildiğinde çerez GÖNDERİLMEDİĞİ için oturum kapalı
// görünüyordu. 'Lax' bu sorunu çözer; CSRF koruması zaten token ile ayrıca
// sağlanıyor (POST istekleri Lax'te de cross-site gönderilmez).
define('AUTH_COOKIE_SAMESITE', 'Lax');

// --- Profil fotoğrafı: ŞİFRELİ depo (web'den erişilemez) ---
define('AVATAR_DIR', __DIR__ . '/../storage/avatars/');
// Eski sürümden kalan şifresiz fotoğrafların bulunduğu klasör (göç için)
define('LEGACY_PHOTO_DIR', __DIR__ . '/../uploads/userDb/');
define('AVATAR_MAX_BYTES', 3 * 1024 * 1024);    // 3 MB
define('AVATAR_MAX_SIDE', 512);                 // Kaydedilen görselin azami kenar uzunluğu (px)

/* ---------------------------------------------------------------------
 * OTURUM SERTLEŞTİRME (session_start'tan ÖNCE ayarlanmalı)
 * ------------------------------------------------------------------ */
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') === '443')
    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

// Yalnızca sunucunun ürettiği oturum kimlikleri kabul edilir (session fixation koruması)
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
if (PHP_VERSION_ID < 80400) {
    // PHP 8.4'te bu iki ayar kullanımdan kaldırıldı (varsayılanlar zaten güvenli)
    @ini_set('session.sid_length', '48');
    @ini_set('session.sid_bits_per_character', '5');
}
/* ---------------------------------------------------------------------
 * OTURUM DOSYALARININ SAKLANDIĞI YER
 *
 * Paylaşımlı hostinglerde tüm siteler oturum dosyalarını aynı geçici
 * klasöre (/tmp gibi) yazar ve BAŞKA bir sitenin "24 dakika" ayarıyla
 * çalışan temizleyicisi bizim oturum dosyamızı da silebilir. Bu, "1 ay
 * sonra girsem bile açık kalsın" isteğini sessizce bozan en yaygın
 * nedendir. Bu yüzden oturum dosyalarını kendi klasörümüzde tutuyoruz
 * (storage/sessions — web'den erişim .htaccess ile tamamen kapalıdır).
 * ------------------------------------------------------------------ */
$sessionDir = __DIR__ . '/../storage/sessions';
if (!is_dir($sessionDir)) {
    @mkdir($sessionDir, 0700, true);
}
if (is_dir($sessionDir) && is_writable($sessionDir)) {
    session_save_path($sessionDir);
}

// Çöp toplayıcı ancak ~10 yıl dokunulmamış oturumları siler → pratikte hiç
ini_set('session.gc_maxlifetime', (string) SESSION_ABSOLUTE_TIMEOUT);
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '1000');
ini_set('session.cookie_lifetime', (string) SESSION_ABSOLUTE_TIMEOUT);

session_name(SESSION_NAME);
session_set_cookie_params([
    // ÖNEMLİ: 0 (tarayıcı kapanınca sil) DEĞİL — KALICI çerez kullanılır.
    // Süre ~10 yıl olduğu için tarayıcı, sekme, telefon veya bilgisayar
    // tamamen kapatılsa bile çerez kaybolmaz; kullanıcı aylar sonra
    // girdiğinde oturumu hâlâ tanınır.
    'lifetime' => SESSION_ABSOLUTE_TIMEOUT,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $isHttps,   // localhost http üzerinde otomatik false olur
    'httponly' => true,       // JS üzerinden çereze erişimi engelle (XSS koruması)
    'samesite' => AUTH_COOKIE_SAMESITE,
]);

/* ---------------------------------------------------------------------
 * CSP NONCE
 * Sayfa içi <script> blokları yalnızca bu tek kullanımlık değeri
 * taşıyorsa çalışır. Böylece XSS ile sayfaya enjekte edilen bir script
 * tarayıcı tarafından reddedilir.
 * ------------------------------------------------------------------ */
if (!defined('CSP_NONCE')) {
    define('CSP_NONCE', base64_encode(random_bytes(16)));
}

/* ---------------------------------------------------------------------
 * GÜVENLİK HTTP BAŞLIKLARI
 * ------------------------------------------------------------------ */
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Permitted-Cross-Domain-Policies: none');
header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=(), interest-cohort=()');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header(
    "Content-Security-Policy: default-src 'self'; "
    . "base-uri 'self'; "
    . "object-src 'none'; "
    . "frame-ancestors 'none'; "
    . "form-action 'self'; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
    . "font-src 'self' https://fonts.gstatic.com; "
    . "script-src 'self' 'nonce-" . CSP_NONCE . "'; "
    . "img-src 'self' data: blob:; "
    . "connect-src 'self';"
);
if ($isHttps) {
    header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
}
// Sunucu/PHP sürümünü sızdıran başlığı kaldırmayı dene
header_remove('X-Powered-By');

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/functions.php';

/* ---------------------------------------------------------------------
 * OTURUM YALNIZCA GİRİŞ YAPMIŞ KULLANICILAR İÇİN
 * Anonim ziyaretçiye oturum açılmaz, dolayısıyla diske dosya yazılmaz.
 * Oturum yalnızca giriş anında (sessionBegin) oluşturulur. Geçersiz ya da
 * giriş yapılmamış bir oturum çerezi gelirse dosyası hemen silinir.
 * ------------------------------------------------------------------ */
if (!empty($_COOKIE[SESSION_NAME]) && session_status() === PHP_SESSION_NONE) {
    session_start();
    if (empty($_SESSION['user_id'])) {
        sessionDiscard();
    }
}

/* ---------------------------------------------------------------------
 * ÇEREZ ÖMRÜNÜ HER İSTEKTE TAZELE (kayan / sliding expiry)
 *
 * Tarayıcı, çerezi ilk aldığı andaki bitiş tarihiyle saklar. Her istekte
 * aynı oturum kimliğini yeni bir "10 yıl sonrası" tarihiyle tekrar
 * göndererek çerezin bitiş tarihini sürekli ileri atıyoruz. Böylece
 * oturum gerçekten süresiz olur.
 * ------------------------------------------------------------------ */
if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
    setcookie(session_name(), session_id(), [
        'expires'  => time() + SESSION_ABSOLUTE_TIMEOUT,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => AUTH_COOKIE_SAMESITE,
    ]);
}

/* ---------------------------------------------------------------------
 * OTOMATİK SÜTUN KONTROLÜ
 * Bu sürümde users tablosuna iki sütun eklendi (avatar_key_dev,
 * active_session). SQL dosyasını elle çalıştırmayı beklemeden, eksikse
 * bir kereliğine otomatik eklenir; sonuç storage/.sema_surum dosyasına
 * işaretlenir ve bir daha veritabanına hiç sorulmaz.
 * ------------------------------------------------------------------ */
dbSemaGuncelle($pdo);
