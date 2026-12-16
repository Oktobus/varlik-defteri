<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Yardımcı fonksiyonlar
 */

/* =========================================================
 *  VERİTABANI ŞEMA KONTROLÜ (otomatik, tek seferlik)
 *
 *  Bu sürümde users tablosuna iki sütun eklendi:
 *    • avatar_key_dev → PIN/kilit ekranında fotoğrafın yalnızca o cihazda
 *                        çözülebilmesi için (bkz. includes/crypto.php)
 *    • active_session → tek cihazda oturum jetonu
 *
 *  Kullanıcının phpMyAdmin'e girip SQL çalıştırmasına gerek kalmasın diye,
 *  eksik sütunlar ilk açılışta otomatik eklenir. Sonuç storage/.sema_surum
 *  dosyasına yazılır; sonraki isteklerde veritabanına HİÇ sorulmaz (ek yük
 *  yoktur). Yetki yetersizse sessizce geçilir — ilgili iki özellik pasif
 *  kalır, site normal çalışmaya devam eder (sql/guncelleme_revizyon.sql
 *  elle de çalıştırılabilir).
 * ========================================================= */
define('APP_SEMA_SURUM', '2026.08-revizyon');

function dbSemaGuncelle(PDO $pdo): void
{
    static $yapildi = false;
    if ($yapildi) {
        return;
    }
    $yapildi = true;

    $isaret = __DIR__ . '/../storage/.sema_surum';
    if (is_file($isaret) && trim((string) @file_get_contents($isaret)) === APP_SEMA_SURUM) {
        return; // Bu sürüm zaten uygulanmış
    }

    $gerekli = [
        'avatar_key_dev' => "ALTER TABLE `users` ADD COLUMN `avatar_key_dev` VARCHAR(512) DEFAULT NULL
                             COMMENT 'Cihaz guven tokeni ile sarmalanmis avatar anahtari'",
        'active_session' => "ALTER TABLE `users` ADD COLUMN `active_session` VARCHAR(64) DEFAULT NULL
                             COMMENT 'Tek cihazda oturum: hesabin gecerli oturum jetonu'",
    ];

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `users`");
        $mevcut = array_column($stmt->fetchAll(), 'Field');

        foreach ($gerekli as $sutun => $sql) {
            if (!in_array($sutun, $mevcut, true)) {
                $pdo->exec($sql);
            }
        }

        // Başarılı: bir daha kontrol etme
        @file_put_contents($isaret, APP_SEMA_SURUM, LOCK_EX);
    } catch (PDOException $e) {
        // Yetki yok / tablo kilitli vb. — özellik pasif kalır, site çalışır.
        error_log('Şema güncellemesi yapılamadı: ' . $e->getMessage());
    }
}

/** Çıktıyı XSS'e karşı güvenli hale getirir */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * CSS/JS dosyalarına sürüm damgası ekler: assets/js/portfoy.js?v=1755200000
 * Dosya her güncellendiğinde adres değiştiği için tarayıcı ESKİ ÖNBELLEKLENMİŞ
 * sürümü kullanamaz. (Aksi halde yeni PHP + eski JS karışımı, "buton çalışmıyor"
 * gibi hatalara yol açar.)
 */
function asset(string $path): string
{
    $tam = dirname(__DIR__) . '/' . ltrim($path, '/');
    $v = is_file($tam) ? filemtime($tam) : null;
    return e($path . ($v ? '?v=' . $v : ''));
}

/** Gerçek istemci IP adresini tespit etmeye çalışır (proxy güvenilmez, en azından REMOTE_ADDR temel alınır) */
function getClientIp(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/** User-Agent bilgisinden basit tarayıcı / işletim sistemi / cihaz tahmini çıkarır */
function parseUserAgent(string $ua): array
{
    $browser = 'Bilinmeyen Tarayıcı';
    $os      = 'Bilinmeyen Sistem';
    $device  = 'Masaüstü';

    if (preg_match('/Edg\//i', $ua)) {
        $browser = 'Edge';
    } elseif (preg_match('/OPR\//i', $ua)) {
        $browser = 'Opera';
    } elseif (preg_match('/Chrome\//i', $ua) && !preg_match('/Chromium/i', $ua)) {
        $browser = 'Chrome';
    } elseif (preg_match('/Firefox\//i', $ua)) {
        $browser = 'Firefox';
    } elseif (preg_match('/Safari\//i', $ua) && !preg_match('/Chrome/i', $ua)) {
        $browser = 'Safari';
    }

    if (preg_match('/Windows/i', $ua)) {
        $os = 'Windows';
    } elseif (preg_match('/Android/i', $ua)) {
        $os = 'Android';
    } elseif (preg_match('/iPhone|iPad|iOS/i', $ua)) {
        $os = 'iOS';
    } elseif (preg_match('/Mac OS X/i', $ua)) {
        $os = 'macOS';
    } elseif (preg_match('/Linux/i', $ua)) {
        $os = 'Linux';
    }

    if (preg_match('/Mobi/i', $ua)) {
        $device = 'Mobil';
    } elseif (preg_match('/Tablet|iPad/i', $ua)) {
        $device = 'Tablet';
    }

    return ['browser' => $browser, 'os' => $os, 'device' => $device];
}

/* =========================================================
 *  CSRF KORUMASI
 * ========================================================= */
function generateCsrfToken(): string
{
    if (!empty($_SESSION['user_id'])) {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    // Misafir: oturum dosyası açmamak için jeton yalnızca çerezde tutulur
    $token = guestCsrfToken();
    if ($token === '') {
        $token = bin2hex(random_bytes(32));
        setcookie(guestCsrfCookieName(), $token, [
            'expires'  => 0,
            'path'     => '/',
            'secure'   => appIsHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[guestCsrfCookieName()] = $token;
    }
    return $token;
}

function verifyCsrfToken(?string $token): bool
{
    $beklenen = !empty($_SESSION['user_id']) ? (string) ($_SESSION['csrf_token'] ?? '') : guestCsrfToken();
    return $beklenen !== '' && !empty($token) && hash_equals($beklenen, $token);
}

/** __Host- öneki, çerezin alt alan adlarından dayatılmasını engeller (yalnızca HTTPS'te geçerli) */
function guestCsrfCookieName(): string
{
    return appIsHttps() ? '__Host-csrf' : 'csrf';
}

function guestCsrfToken(): string
{
    $token = $_COOKIE[guestCsrfCookieName()] ?? '';
    return is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) ? $token : '';
}

/* =========================================================
 *  OTURUM DOSYALARI
 * ========================================================= */

/** Giriş anında oturumu başlatır (misafirlerde oturum açık değildir) */
function sessionBegin(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

/** Girişsiz bir oturumu dosyası ve çereziyle birlikte siler */
function sessionDiscard(): void
{
    $_SESSION = [];
    session_destroy();
    if (!headers_sent()) {
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => '/']);
    }
}

/**
 * Yeni girişte çağrılır: önceki cihazın oturum dosyasını siler.
 * Eski sürümden kalmış, 1 saatten eski girişsiz dosyaları da temizler.
 */
function sessionFilesCleanup(string $eskiJeton): void
{
    $mevcut = 'sess_' . session_id();
    foreach (glob(__DIR__ . '/../storage/sessions/sess_*') ?: [] as $dosya) {
        if (basename($dosya) === $mevcut) {
            continue;
        }
        $veri = @file_get_contents($dosya);
        if ($veri === false) {
            continue;
        }
        $eskiCihaz = $eskiJeton !== '' && str_contains($veri, '"' . $eskiJeton . '"');
        $misafir = !str_contains($veri, 'user_id|') && (int) @filemtime($dosya) < time() - 3600;
        if ($eskiCihaz || $misafir) {
            @unlink($dosya);
        }
    }
}

/* =========================================================
 *  IP ENGELLEME / BRUTE-FORCE KORUMASI
 * ========================================================= */

/** Verilen IP şu anda bloklu mu? Bloklu ise kalan saniyeyi döndürür, değilse null */
function getIpBlockRemaining(PDO $pdo, string $ip): ?int
{
    $stmt = $pdo->prepare('SELECT blocked_until FROM login_attempts WHERE ip_address = :ip LIMIT 1');
    $stmt->execute(['ip' => $ip]);
    $row = $stmt->fetch();

    if ($row && $row['blocked_until'] !== null) {
        $blockedUntil = strtotime($row['blocked_until']);
        $remaining = $blockedUntil - time();
        if ($remaining > 0) {
            return $remaining;
        }
    }
    return null;
}

/** Başarısız giriş denemesini kaydeder, gerekirse IP'yi bloklar */
function registerFailedAttempt(PDO $pdo, string $ip, ?string $username): void
{
    $stmt = $pdo->prepare('SELECT * FROM login_attempts WHERE ip_address = :ip LIMIT 1');
    $stmt->execute(['ip' => $ip]);
    $row = $stmt->fetch();

    $now = date('Y-m-d H:i:s');

    if (!$row) {
        $stmt = $pdo->prepare(
            'INSERT INTO login_attempts (ip_address, username_attempted, attempt_count, first_attempt, last_attempt, blocked_until)
             VALUES (:ip, :username, 1, :now1, :now2, NULL)'
        );
        $stmt->execute(['ip' => $ip, 'username' => $username, 'now1' => $now, 'now2' => $now]);
        return;
    }

    $newCount = (int) $row['attempt_count'] + 1;
    $blockedUntil = null;

    if ($newCount >= MAX_LOGIN_ATTEMPTS) {
        $blockedUntil = date('Y-m-d H:i:s', time() + (BLOCK_MINUTES * 60));
    }

    $stmt = $pdo->prepare(
        'UPDATE login_attempts
         SET attempt_count = :count, username_attempted = :username, last_attempt = :now, blocked_until = :blocked
         WHERE ip_address = :ip'
    );
    $stmt->execute([
        'count'    => $newCount,
        'username' => $username,
        'now'      => $now,
        'blocked'  => $blockedUntil,
        'ip'       => $ip,
    ]);
}

/** Başarılı girişte deneme sayacını sıfırlar */
function resetLoginAttempts(PDO $pdo, string $ip): void
{
    $stmt = $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = :ip');
    $stmt->execute(['ip' => $ip]);
}

/* ---------------------------------------------------------------------
 *  HESAP BAZLI KABA KUVVET KORUMASI
 *  Yalnızca IP bazlı koruma, saldırgan IP değiştirdiğinde (botnet, mobil
 *  şebeke, VPN) işe yaramıyordu. Artık HEDEF HESAP da ayrıca kilitlenir.
 * ------------------------------------------------------------------ */

function normalizeIdentifier(string $identifier): string
{
    return mb_strtolower(trim($identifier), 'UTF-8');
}

/** Hedef hesap şu anda kilitli mi? Kilitliyse kalan saniyeyi döndürür */
function getAccountBlockRemaining(PDO $pdo, string $identifier): ?int
{
    $identifier = normalizeIdentifier($identifier);
    if ($identifier === '') {
        return null;
    }
    $stmt = $pdo->prepare('SELECT blocked_until FROM account_attempts WHERE identifier = :i LIMIT 1');
    $stmt->execute(['i' => $identifier]);
    $row = $stmt->fetch();
    if ($row && $row['blocked_until'] !== null) {
        $remaining = strtotime($row['blocked_until']) - time();
        if ($remaining > 0) {
            return $remaining;
        }
    }
    return null;
}

function registerFailedAccountAttempt(PDO $pdo, string $identifier): void
{
    $identifier = normalizeIdentifier($identifier);
    if ($identifier === '') {
        return;
    }
    $now = date('Y-m-d H:i:s');
    $blocked = date('Y-m-d H:i:s', time() + (BLOCK_MINUTES * 60));

    // Tek sorguda ekle-veya-arttır (yarış durumuna karşı)
    $stmt = $pdo->prepare(
        'INSERT INTO account_attempts (identifier, attempt_count, first_attempt, last_attempt, blocked_until)
         VALUES (:i, 1, :n1, :n2, NULL)
         ON DUPLICATE KEY UPDATE
            attempt_count = attempt_count + 1,
            last_attempt  = VALUES(last_attempt),
            blocked_until = IF(attempt_count + 1 >= :max, :blocked, blocked_until)'
    );
    $stmt->execute(['i' => $identifier, 'n1' => $now, 'n2' => $now, 'max' => MAX_ACCOUNT_ATTEMPTS, 'blocked' => $blocked]);
}

function resetAccountAttempts(PDO $pdo, string $identifier): void
{
    $identifier = normalizeIdentifier($identifier);
    if ($identifier === '') {
        return;
    }
    $pdo->prepare('DELETE FROM account_attempts WHERE identifier = :i')->execute(['i' => $identifier]);
}

/* ---------------------------------------------------------------------
 *  BASİT IP BAZLI HIZ SINIRLAMA (rate limit)
 *  Kayıt ve kullanıcı adı sorgulama gibi açık uç noktalar içindir.
 *  Misafirlerin oturumu olmadığı için sayaçlar tek bir dosyada tutulur;
 *  süresi dolan kayıtlar her çağrıda ayıklanır.
 * ------------------------------------------------------------------ */
function rateLimitHit(string $bucket, int $limit, int $windowSeconds): bool
{
    $fp = @fopen(__DIR__ . '/../storage/.ratelimit.json', 'c+');
    if ($fp === false) {
        error_log('Hız sınırı dosyası açılamadı; storage/ klasörü yazılabilir olmalı.');
        return true;
    }
    flock($fp, LOCK_EX);

    $now  = time();
    $data = json_decode((string) stream_get_contents($fp), true);
    $data = array_filter(is_array($data) ? $data : [], static fn($k) => $k['until'] > $now);

    $key   = $bucket . '|' . hash('sha256', getClientIp());
    $kayit = $data[$key] ?? ['until' => $now + $windowSeconds, 'count' => 0];
    $kayit['count']++;
    $data[$key] = $kayit;

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data));
    fclose($fp);

    return $kayit['count'] <= $limit;
}

/* ---------------------------------------------------------------------
 *  GÜVENLİ YÖNLENDİRME
 *  Kullanıcıdan gelen bir adrese asla doğrudan yönlendirme yapılmaz
 *  (açık yönlendirme / open redirect zafiyeti).
 * ------------------------------------------------------------------ */
function safeRedirect(string $path): void
{
    // Yalnızca site içi, göreli yollar kabul edilir
    if ($path === '' || $path[0] === '/' || preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:|^//#', $path)) {
        $path = 'dashboard';
    }
    header('Location: ' . $path);
    exit;
}

/* =========================================================
 *  KULLANICI DOĞRULAMA
 * ========================================================= */

function isUsernameTaken(PDO $pdo, string $username): bool
{
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
    $stmt->execute(['u' => $username]);
    return (bool) $stmt->fetch();
}

function isEmailTaken(PDO $pdo, string $email): bool
{
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
    $stmt->execute(['e' => $email]);
    return (bool) $stmt->fetch();
}

/** Kullanıcı adı formatı: 3-20 karakter, harf/rakam/alt çizgi */
function isValidUsernameFormat(string $username): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_]{3,20}$/', $username);
}

/** Parola en az 8 karakter, en az 1 harf ve 1 rakam içermeli */
function isStrongPassword(string $password): bool
{
    return strlen($password) >= 8
        && preg_match('/[A-Za-z]/', $password)
        && preg_match('/[0-9]/', $password);
}

/* =========================================================
 *  JSON LOG YARDIMCISI (giriş logu + profil güncelleme logu ortak altyapısı)
 * ========================================================= */

/** users tablosundaki verilen JSON-log sütununa yeni bir kayıt ekler, en fazla MAX_LOG_ENTRIES kayıt tutar */
function appendJsonLog(PDO $pdo, int $userId, string $column, array $entry, int $maxEntries = MAX_LOGIN_LOG_ENTRIES): void
{
    $allowedColumns = ['last_login_log', 'profile_update_log'];
    if (!in_array($column, $allowedColumns, true)) {
        return; // Beklenmeyen sütun adı — SQL injection'a karşı beyaz liste kontrolü
    }

    $stmt = $pdo->prepare("SELECT `$column` FROM users WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $userId]);
    $row = $stmt->fetch();

    $logs = [];
    if ($row && !empty($row[$column])) {
        $decoded = json_decode($row[$column], true);
        if (is_array($decoded)) {
            $logs = $decoded;
        }
    }

    $logs[] = $entry;

    if (count($logs) > $maxEntries) {
        $logs = array_slice($logs, count($logs) - $maxEntries);
    }

    $stmt = $pdo->prepare("UPDATE users SET `$column` = :log, updated_log = NOW() WHERE id = :id");
    $stmt->execute(['log' => json_encode($logs, JSON_UNESCAPED_UNICODE), 'id' => $userId]);
}

/** İstek bilgilerinden ortak bir log satırı üretir (tarih İstanbul saati, IP, tarayıcı, sistem, cihaz) */
function buildLogEntry(string $ip, string $userAgent, array $extra = []): array
{
    $uaInfo = parseUserAgent($userAgent);
    return array_merge([
        'datetime'   => date('Y-m-d H:i:s'), // Europe/Istanbul (config.php içinde ayarlı)
        'ip'         => $ip,
        'browser'    => $uaInfo['browser'],
        'os'         => $uaInfo['os'],
        'device'     => $uaInfo['device'],
        'user_agent' => mb_substr($userAgent, 0, 255),
    ], $extra);
}

/* =========================================================
 *  GİRİŞ GEÇMİŞİ (last_login_log) — SON 30 KAYIT, JSON
 * ========================================================= */

/** Kullanıcının last_login_log alanına yeni bir kayıt ekler (giriş türü: master / pin) */
function addLoginLogEntry(PDO $pdo, int $userId, string $ip, string $userAgent, string $method = 'master'): void
{
    $entry = buildLogEntry($ip, $userAgent, ['method' => $method]);
    appendJsonLog($pdo, $userId, 'last_login_log', $entry, MAX_LOGIN_LOG_ENTRIES);
}

/** Kullanıcının profile_update_log alanına yeni bir kayıt ekler (fotoğraf değişti, PIN değişti vb.) */
function addProfileUpdateLogEntry(PDO $pdo, int $userId, string $action, string $ip, string $userAgent): void
{
    $entry = buildLogEntry($ip, $userAgent, ['action' => $action]);
    appendJsonLog($pdo, $userId, 'profile_update_log', $entry, MAX_LOGIN_LOG_ENTRIES);
}

/* =========================================================
 *  CİHAZ GÜVENİ (device trust) — hızlı PIN girişi için
 *  NOT: Bu artık "sessiz otomatik giriş" YAPMAZ. Sadece cihazın
 *  daha önce onaylanıp onaylanmadığını doğrular; gerçek oturum
 *  yalnızca doğru 6 haneli PIN girildiğinde açılır (pin_login.php).
 * ========================================================= */

/** İstek HTTPS üzerinden mi geldi? (proxy/CDN arkasındaki kurulumları da kapsar) */
function appIsHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
}

/**
 * Cihaz güven çerezini yazar.
 *
 * SÜRESİZLİK: expires = şimdi + ~10 yıl. Bu KALICI (persistent) bir çerezdir;
 * tarayıcı kapatılsa, sekme kapatılsa, telefon/bilgisayar tamamen kapatılsa
 * bile diskte kalır. Kullanıcı 1 ay sonra girse bile cihaz hâlâ tanınır ve
 * yalnızca 6 haneli PIN sorulur.
 */
function writeDeviceTrustCookie(string $value): void
{
    if (headers_sent()) {
        return;
    }
    setcookie('device_trust', $value, [
        'expires'  => time() + (REMEMBER_ME_DAYS * 86400),
        'path'     => '/',
        'domain'   => '',
        'secure'   => appIsHttps(),
        'httponly' => true,
        'samesite' => defined('AUTH_COOKIE_SAMESITE') ? AUTH_COOKIE_SAMESITE : 'Lax',
    ]);
    $_COOKIE['device_trust'] = $value;
}

/** Cihazı bu kullanıcı için güvenilir işaretler (selector:hash modeli, ham değer sadece çerezde durur) */
function setDeviceTrustCookie(PDO $pdo, int $userId): void
{
    $selector  = bin2hex(random_bytes(9));
    $validator = bin2hex(random_bytes(33));
    $hashedValidator = hash('sha256', $validator);

    $stmt = $pdo->prepare('UPDATE users SET remember_token = :token WHERE id = :id');
    $stmt->execute(['token' => $selector . ':' . $hashedValidator, 'id' => $userId]);

    writeDeviceTrustCookie($selector . ':' . $validator);

    // Profil fotoğrafı anahtarını bu cihaza da sarmala: böylece PIN/kilit
    // ekranında (henüz PIN girilmeden) fotoğraf YALNIZCA bu cihazda görünür.
    avatarWrapForDevice($pdo, $userId, $validator);
}

/**
 * Cihaz güven çerezi zaten varken (yeniden ana parolayla giriş gibi) fotoğraf
 * anahtarının cihaz sarmalamasını tazeler. Token DEĞİŞMEZ; yalnızca eksik ya da
 * eskimiş sarmalama yenilenir.
 */
function refreshDeviceAvatarWrap(PDO $pdo, int $userId): void
{
    $cookie = $_COOKIE['device_trust'] ?? '';
    if ($cookie === '' || strpos($cookie, ':') === false) {
        return;
    }
    [, $validator] = explode(':', $cookie, 2);
    if ($validator !== '') {
        avatarWrapForDevice($pdo, $userId, $validator);
    }
}

/**
 * Mevcut cihaz güven çerezinin bitiş tarihini ileri atar (kayan ömür).
 * Token DEĞİŞMEZ, sadece çerezin ömrü tazelenir; böylece kullanıcı siteyi
 * kullandığı sürece çerez hiçbir zaman zaman aşımına uğramaz.
 */
function touchDeviceTrustCookie(): void
{
    $cookie = $_COOKIE['device_trust'] ?? '';
    if ($cookie !== '' && strpos($cookie, ':') !== false) {
        writeDeviceTrustCookie($cookie);
    }
}

/** Cihaz güvenini kaldırır (kullanıcı "Güvenli Çıkış Yap" dediğinde çağrılır) — bir sonraki girişte ana şifre zorunlu olur */
function clearDeviceTrustCookie(PDO $pdo, ?int $userId = null): void
{
    if ($userId) {
        $stmt = $pdo->prepare('UPDATE users SET remember_token = NULL WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        // Cihaz güveni kalktı: fotoğrafın cihaz sarmalaması da geçersiz olmalı
        avatarDevKeyStore($pdo, $userId, null);
    }
    if (!headers_sent()) {
        setcookie('device_trust', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => appIsHttps(),
            'httponly' => true,
            'samesite' => defined('AUTH_COOKIE_SAMESITE') ? AUTH_COOKIE_SAMESITE : 'Lax',
        ]);
    }
    unset($_COOKIE['device_trust']);
}

/**
 * Çerezdeki cihaz güven token'ını doğrular ve eşleşen kullanıcıyı döndürür (oturum AÇMAZ).
 * PIN girişi ekranının gösterilip gösterilmeyeceğine karar vermek için kullanılır.
 */
function getTrustedDeviceUser(PDO $pdo): ?array
{
    $cookie = $_COOKIE['device_trust'] ?? '';
    if (strpos($cookie, ':') === false) {
        return null;
    }
    [$selector, $validator] = explode(':', $cookie, 2);
    if ($selector === '' || $validator === '') {
        return null;
    }

    // avatar_* sütunları PIN ekranında fotoğrafı gösterebilmek için gerekir.
    // avatar_key_dev henüz eklenmemişse (SQL güncellemesi çalıştırılmamışsa)
    // eski sorguya düşülür ve özellik sessizce pasif kalır.
    $temel = 'id, username, remember_token, status, full_name, role, profile_photo, pin_enabled,
              avatar_file, avatar_mime, avatar_updated_at';
    try {
        $stmt = $pdo->prepare("SELECT $temel, avatar_key_dev FROM users WHERE remember_token LIKE :selector LIMIT 1");
        $stmt->execute(['selector' => $selector . ':%']);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        $stmt = $pdo->prepare("SELECT $temel FROM users WHERE remember_token LIKE :selector LIMIT 1");
        $stmt->execute(['selector' => $selector . ':%']);
        $user = $stmt->fetch();
    }

    if (!$user) {
        return null;
    }

    [$storedSelector, $storedHash] = array_pad(explode(':', $user['remember_token'], 2), 2, '');
    $incomingHash = hash('sha256', $validator);

    if (!hash_equals($storedSelector, $selector) || !hash_equals($storedHash, $incomingHash)) {
        return null;
    }

    if ($user['status'] !== 'active' || (int) $user['pin_enabled'] !== 1) {
        return null;
    }

    // Çerez geçerli: bitiş tarihini ileri at (süresiz PIN girişi hakkı)
    touchDeviceTrustCookie();

    // Ham token, fotoğraf anahtarını çözmek için gerekir. Yalnızca bellekte
    // taşınır; hiçbir yere yazılmaz, hiçbir sayfada basılmaz.
    $user['_validator'] = $validator;

    return $user;
}

/**
 * PIN / kilit ekranında profil fotoğrafı gösterilebilir mi?
 * Yalnızca cihaz güven çerezini taşıyan tarayıcıda true döner.
 */
function deviceAvatarReady(?array $trusted): bool
{
    if (empty($trusted['avatar_file']) || empty($trusted['avatar_key_dev']) || empty($trusted['_validator'])) {
        return false;
    }
    return avatarDekFromDevice($trusted, (string) $trusted['_validator']) !== null;
}

/* =========================================================
 *  TEK CİHAZDA OTURUM
 *  Bir hesap aynı anda YALNIZCA bir cihazda açık kalabilir.
 *  Her başarılı girişte yeni bir oturum jetonu üretilip veritabanına
 *  yazılır; jetonu eskiyen cihaz ilk isteğinde oturumunu kaybeder ve
 *  kullanıcı adı + ana parola ile yeniden girmek zorunda kalır.
 * ========================================================= */

/** Bu cihazı hesabın TEK aktif oturumu yapar (diğer cihazlardaki oturumlar düşer) */
function sessionTokenIssue(PDO $pdo, int $userId): void
{
    $token = bin2hex(random_bytes(24));
    try {
        $stmt = $pdo->prepare('SELECT active_session FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        $eskiJeton = (string) $stmt->fetchColumn();

        $pdo->prepare('UPDATE users SET active_session = :t WHERE id = :id')
            ->execute(['t' => $token, 'id' => $userId]);
    } catch (PDOException $e) {
        return; // sütun yoksa özellik pasif
    }
    $_SESSION['session_token'] = $token;
    sessionFilesCleanup($eskiJeton);
}

/** Çıkışta aktif oturum kaydını temizler */
function sessionTokenClear(PDO $pdo, int $userId): void
{
    try {
        $pdo->prepare('UPDATE users SET active_session = NULL WHERE id = :id')
            ->execute(['id' => $userId]);
    } catch (PDOException $e) {
        // sütun yok — yapılacak bir şey de yok
    }
    unset($_SESSION['session_token']);
}

/* =========================================================
 *  6 HANELİ PIN — HIZLI GİRİŞ
 * ========================================================= */

/** PIN formatı: tam olarak 6 rakam */
function isValidPinFormat(string $pin): bool
{
    return (bool) preg_match('/^[0-9]{6}$/', $pin);
}

function hashPin(string $pin): string
{
    return password_hash($pin, PASSWORD_BCRYPT, ['cost' => 12]);
}

function verifyPin(string $hash, string $pin): bool
{
    return password_verify($pin, $hash);
}

/** Verilen IP, PIN denemeleri yüzünden şu anda bloklu mu? Bloklu ise kalan saniyeyi döndürür */
function getPinBlockRemaining(PDO $pdo, string $ip): ?int
{
    $stmt = $pdo->prepare('SELECT blocked_until FROM pin_attempts WHERE ip_address = :ip LIMIT 1');
    $stmt->execute(['ip' => $ip]);
    $row = $stmt->fetch();

    if ($row && $row['blocked_until'] !== null) {
        $remaining = strtotime($row['blocked_until']) - time();
        if ($remaining > 0) {
            return $remaining;
        }
    }
    return null;
}

function registerFailedPinAttempt(PDO $pdo, string $ip): void
{
    $stmt = $pdo->prepare('SELECT * FROM pin_attempts WHERE ip_address = :ip LIMIT 1');
    $stmt->execute(['ip' => $ip]);
    $row = $stmt->fetch();
    $now = date('Y-m-d H:i:s');

    if (!$row) {
        $stmt = $pdo->prepare(
            'INSERT INTO pin_attempts (ip_address, attempt_count, first_attempt, last_attempt, blocked_until)
             VALUES (:ip, 1, :now1, :now2, NULL)'
        );
        $stmt->execute(['ip' => $ip, 'now1' => $now, 'now2' => $now]);
        return;
    }

    $newCount = (int) $row['attempt_count'] + 1;
    $blockedUntil = $newCount >= MAX_LOGIN_ATTEMPTS ? date('Y-m-d H:i:s', time() + (BLOCK_MINUTES * 60)) : null;

    $stmt = $pdo->prepare(
        'UPDATE pin_attempts SET attempt_count = :count, last_attempt = :now, blocked_until = :blocked WHERE ip_address = :ip'
    );
    $stmt->execute(['count' => $newCount, 'now' => $now, 'blocked' => $blockedUntil, 'ip' => $ip]);
}

function resetPinAttempts(PDO $pdo, string $ip): void
{
    $stmt = $pdo->prepare('DELETE FROM pin_attempts WHERE ip_address = :ip');
    $stmt->execute(['ip' => $ip]);
}

/* =========================================================
 *  PROFİL FOTOĞRAFI — ŞİFRELİ YÜKLEME
 *
 *  Eski davranış: dosya uploads/userDb/ altına AÇIK olarak yazılıyor ve
 *  adresi tahmin edilebilir olduğu için, hiç giriş yapmamış birisi bile
 *  tarayıcıya URL yazarak fotoğrafı görebiliyordu.
 *
 *  Yeni davranış:
 *   1) Görsel GD ile YENİDEN ÜRETİLİR (içine gizlenmiş kod/EXIF verisi yok olur)
 *   2) AES-256-GCM ile şifrelenir
 *   3) Web'den erişilemeyen storage/avatars/ klasörüne rastgele adla yazılır
 *   4) Yalnızca avatar.php üzerinden, oturum sahibinin kendi anahtarıyla açılır
 * ========================================================= */

/**
 * Yüklenen profil fotoğrafını doğrular, yeniden üretir, şifreler ve kaydeder.
 * Dönüş: ['success' => bool, 'file' => string|null, 'mime' => string|null, 'error' => string|null]
 */
function uploadProfilePhoto(array $file, int $userId): array
{
    $fail = static fn(string $msg) => ['success' => false, 'file' => null, 'mime' => null, 'error' => $msg];

    if (empty($file) || !isset($file['error'])) {
        return $fail('Lütfen bir dosya seçin.');
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE   => 'Dosya, sunucunun izin verdiği azami boyutu aşıyor.',
            UPLOAD_ERR_FORM_SIZE  => 'Dosya, formun izin verdiği azami boyutu aşıyor.',
            UPLOAD_ERR_PARTIAL    => 'Dosya yalnızca kısmen yüklendi, lütfen tekrar deneyin.',
            UPLOAD_ERR_NO_FILE    => 'Lütfen bir dosya seçin.',
            UPLOAD_ERR_NO_TMP_DIR => 'Sunucuda geçici klasör bulunamadı.',
            UPLOAD_ERR_CANT_WRITE => 'Dosya diske yazılamadı.',
        ];
        return $fail($uploadErrors[$file['error']] ?? 'Dosya yüklenemedi, lütfen tekrar deneyin.');
    }

    // Dosyanın gerçekten HTTP yüklemesiyle geldiğini doğrula
    if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return $fail('Geçersiz yükleme isteği.');
    }

    if (($file['size'] ?? 0) > AVATAR_MAX_BYTES) {
        return $fail('Dosya boyutu 3MB\'ı geçemez.');
    }

    // Gerçek dosya içeriğinden tip doğrula (uzantı sahteciliğine karşı)
    $imageInfo = @getimagesize($file['tmp_name']);
    if ($imageInfo === false) {
        return $fail('Geçersiz görsel dosyası.');
    }

    $allowed = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg'];
    $type = $imageInfo[2] ?? null;
    if (!isset($allowed[$type])) {
        return $fail('Sadece PNG, JPG/JPEG formatları desteklenir.');
    }

    // Aşırı büyük piksel boyutlarıyla bellek tüketimi saldırısını engelle
    [$w, $h] = [(int) $imageInfo[0], (int) $imageInfo[1]];
    if ($w < 8 || $h < 8 || $w > 8000 || $h > 8000) {
        return $fail('Görsel boyutları desteklenmiyor (en fazla 8000x8000 piksel).');
    }

    $dek = avatarKeyGet();
    if ($dek === null) {
        return $fail('Fotoğrafınızı şifreleyebilmek için oturumunuzun yenilenmesi gerekiyor. Lütfen çıkış yapıp ana parolanızla tekrar giriş yapın.');
    }

    // --- Görseli yeniden üret: içine gömülmüş her türlü veri temizlenir ---
    $bytes = avatarRebuildImage($file['tmp_name'], $type, $w, $h);
    if ($bytes === null) {
        // GD yoksa ham baytları kullan (yine de şifreli saklanacak)
        $bytes = @file_get_contents($file['tmp_name']);
        if ($bytes === false) {
            return $fail('Dosya okunamadı, lütfen tekrar deneyin.');
        }
        $mime = $allowed[$type];
    } else {
        $mime = 'image/jpeg';
    }

    $stored = avatarStoreEncrypted($bytes, $dek);
    if ($stored === null) {
        return $fail('Fotoğraf güvenli şekilde kaydedilemedi, lütfen tekrar deneyin.');
    }

    return ['success' => true, 'file' => $stored, 'mime' => $mime, 'error' => null];
}

/**
 * Görseli GD ile yeniden çizip JPEG olarak döndürür (kare kırpma + küçültme).
 * GD yoksa null döner.
 */
function avatarRebuildImage(string $tmpPath, int $type, int $w, int $h): ?string
{
    if (!function_exists('imagecreatetruecolor')) {
        return null;
    }

    $src = match ($type) {
        IMAGETYPE_PNG  => function_exists('imagecreatefrompng')  ? @imagecreatefrompng($tmpPath)  : false,
        IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($tmpPath) : false,
        default        => false,
    };
    if (!$src) {
        return null;
    }

    // Ortadan kare kırp
    $side = min($w, $h);
    $sx = (int) (($w - $side) / 2);
    $sy = (int) (($h - $side) / 2);
    $target = min($side, AVATAR_MAX_SIDE);

    $dst = imagecreatetruecolor($target, $target);
    // Şeffaf PNG'lerin siyah çıkmaması için beyaz zemin
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $target, $target, $white);
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $target, $target, $side, $side);
    imagedestroy($src);

    ob_start();
    imagejpeg($dst, null, 88);
    $out = ob_get_clean();
    imagedestroy($dst);

    return ($out === false || $out === '') ? null : $out;
}

/**
 * Kullanıcının profil fotoğrafı gösterilebilir durumda mı?
 * (Şifreli dosyası var VE oturumda çözme anahtarı mevcut.)
 */
function hasViewableAvatar(?array $user): bool
{
    return !empty($user['avatar_file']) && avatarKeyGet() !== null;
}

/** Profil fotoğrafının güvenli adresi — her zaman OTURUM SAHİBİNİN fotoğrafını verir */
function avatarUrl(?array $user): string
{
    $v = !empty($user['avatar_updated_at']) ? strtotime((string) $user['avatar_updated_at']) : 0;
    return 'avatar?v=' . $v;
}
