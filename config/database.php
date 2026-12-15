<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Veritabanı bağlantı dosyası
 * PDO kullanılarak güvenli bir şekilde MySQL veritabanına bağlanılır.
 *
 * GÜVENLİK NOTU
 * -------------
 * Gerçek şifreyi bu dosyaya YAZMAYIN. Aynı klasöre `config.local.php`
 * adında bir dosya oluşturup bilgileri orada tanımlayın; bu dosya
 * sürüm kontrolüne (git) girmez ve yedeklerde paylaşılmaz.
 *
 *   <?php
 *   define('DB_HOST', 'localhost');
 *   define('DB_NAME', 'veritabani_adi');
 *   define('DB_USER', 'kullanici');
 *   define('DB_PASS', 'guclu_bir_sifre');
 *
 * Hazır şablon için `config/config.local.example.php` dosyasına bakın:
 * onu `config.local.php` adıyla kopyalayıp kendi bilgilerinizi yazın.
 * config.local.php yoksa aşağıdaki yer tutucu (placeholder) değerler
 * kullanılır ve bağlantı kurulamaz — bu kasıtlıdır.
 */

if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

if (!defined('DB_HOST')) { define('DB_HOST', 'localhost'); }
if (!defined('DB_NAME')) { define('DB_NAME', 'db_varlik'); }
if (!defined('DB_USER')) { define('DB_USER', 'BURAYA_KULLANICI_ADINIZI_GIRIN'); }
if (!defined('DB_PASS')) { define('DB_PASS', 'BURAYA_SIFRENIZI_GIRIN'); }
if (!defined('DB_CHARSET')) { define('DB_CHARSET', 'utf8mb4'); }

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Hataları exception olarak fırlat
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,        // Sonuçları associative array olarak döndür
    PDO::ATTR_EMULATE_PREPARES   => false,                   // Gerçek prepared statement kullan (SQL Injection'a karşı ek koruma)
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci",
];

if (!extension_loaded('pdo_mysql')) {
    error_log('PHP pdo_mysql eklentisi etkin değil.');
    http_response_code(500);
    die('Sunucu yapılandırma hatası. Lütfen daha sonra tekrar deneyin.');
}

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    // Gerçek hatayı asla son kullanıcıya gösterme, sadece logla.
    // (Eski sürüm; veritabanı adını, olası nedenleri ve sunucu ayrıntılarını
    //  ziyaretçiye gösteriyordu — bu bilgi sızıntısıydı.)
    error_log('Veritabanı bağlantı hatası: ' . $e->getMessage());
    http_response_code(503);
    if (defined('APP_ENV') && APP_ENV === 'development') {
        die('Veritabanı bağlantısı kurulamadı: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
    die('Hizmet şu anda kullanılamıyor. Lütfen birazdan tekrar deneyin.');
}
