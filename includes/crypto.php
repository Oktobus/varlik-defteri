<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * =====================================================================
 *  ŞİFRELEME KATMANI — Profil fotoğraflarının uçtan uca korunması
 * =====================================================================
 *
 *  AMAÇ
 *  ----
 *  Profil fotoğrafları artık sunucuda AÇIK (okunabilir) olarak durmaz.
 *  Diske yazılan dosya AES-256-GCM ile şifrelenmiş bir bayt yığınıdır;
 *  sunucuya doğrudan erişen biri (hosting paneli, yedek dosyası, çalınan
 *  disk) dosyayı açtığında anlamsız veri görür.
 *
 *  ANAHTAR MİMARİSİ (zarf şifreleme / envelope encryption)
 *  -------------------------------------------------------
 *  1) Her kullanıcı için rastgele 32 baytlık bir DOSYA ANAHTARI (DEK)
 *     üretilir. Fotoğraf bu anahtarla şifrelenir.
 *  2) DEK'in kendisi de şifrelenerek (sarmalanarak) veritabanında durur:
 *       • avatar_key_pw  → kullanıcının ANA PAROLASINDAN türetilen anahtarla
 *       • avatar_key_pin → kullanıcının 6 haneli PIN'inden türetilen anahtarla
 *  3) Ne parola ne de PIN sunucuda açık saklanmadığı için, DEK yalnızca
 *     kullanıcı gerçekten giriş yaptığı anda (parolasını/PIN'ini girdiği
 *     anda) çözülebilir ve oturum boyunca bellekte (session) tutulur.
 *
 *  SONUÇ: Veritabanı ve dosya sistemi birlikte çalınsa bile, kullanıcının
 *  parolası bilinmeden fotoğraf çözülemez.
 *
 *  NOT: Kullanıcı parolasını değiştirirse DEK yeniden sarmalanmalıdır
 *  (bkz. avatarRewrapForNewPassword). Parola sıfırlama (unutma) akışı
 *  eklenirse, fotoğrafın kurtarılamayacağı unutulmamalıdır — bu, tasarımın
 *  doğal ve kabul edilen sonucudur.
 */

// ---------------------------------------------------------------------
// Ayarlar
// ---------------------------------------------------------------------
define('CRYPTO_CIPHER', 'aes-256-gcm');
define('CRYPTO_TAG_LEN', 16);
define('CRYPTO_SALT_LEN', 16);

// PBKDF2 tur sayıları. PIN yalnızca 6 rakam olduğu için (1 milyon olasılık)
// PIN sarmalamasında kasıtlı olarak çok daha yüksek bir tur sayısı kullanılır;
// böylece veritabanı sızsa bile PIN'i kaba kuvvetle denemek pahalı olur.
define('CRYPTO_ITER_PW', 150000);
define('CRYPTO_ITER_PIN', 400000);
// Cihaz güven token'ı (66 haneli rastgele değer) zaten çok yüksek entropili
// olduğu için kaba kuvvetle denenemez; bu yüzden burada yüksek tur sayısına
// gerek yoktur. Bu sarmalama, PIN ekranında (henüz kimlik doğrulanmadan)
// yalnızca O CİHAZIN kendi fotoğrafını çözebilmesi için kullanılır.
define('CRYPTO_ITER_DEV', 20000);

/** OpenSSL eklentisi var mı? (yoksa şifreleme devre dışı kalır, sistem çalışmaya devam eder) */
function cryptoAvailable(): bool
{
    static $ok = null;
    if ($ok === null) {
        $ok = extension_loaded('openssl')
            && in_array(CRYPTO_CIPHER, openssl_get_cipher_methods(), true);
    }
    return $ok;
}

/** Kriptografik olarak güvenli rastgele anahtar üretir (32 bayt = 256 bit) */
function cryptoNewKey(): string
{
    return random_bytes(32);
}

/** Parola/PIN gibi bir sırdan, tuz kullanarak 32 baytlık anahtar türetir */
function cryptoDeriveKey(string $secret, string $salt, int $iterations): string
{
    return hash_pbkdf2('sha256', $secret, $salt, $iterations, 32, true);
}

/**
 * Ham veriyi verilen 32 baytlık anahtarla şifreler.
 * Dönüş biçimi (ham bayt): [12 bayt IV][16 bayt GCM etiketi][şifreli veri]
 */
function cryptoSeal(string $plain, string $key): ?string
{
    if (!cryptoAvailable()) {
        return null;
    }
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, CRYPTO_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', CRYPTO_TAG_LEN);
    if ($ct === false) {
        return null;
    }
    return $iv . $tag . $ct;
}

/** cryptoSeal ile üretilmiş veriyi çözer. Bozulmuş/oynanmış veride null döner. */
function cryptoOpen(string $blob, string $key): ?string
{
    if (!cryptoAvailable() || strlen($blob) < 12 + CRYPTO_TAG_LEN) {
        return null;
    }
    $iv  = substr($blob, 0, 12);
    $tag = substr($blob, 12, CRYPTO_TAG_LEN);
    $ct  = substr($blob, 12 + CRYPTO_TAG_LEN);
    $plain = openssl_decrypt($ct, CRYPTO_CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

/**
 * Bir dosya anahtarını (DEK), parola/PIN gibi bir sırla sarmalar.
 * Dönüş: veritabanında saklanabilir base64 metin — [tuz][IV][etiket][şifreli DEK]
 */
function cryptoWrapKey(string $dek, string $secret, int $iterations): ?string
{
    if (!cryptoAvailable()) {
        return null;
    }
    $salt = random_bytes(CRYPTO_SALT_LEN);
    $kek  = cryptoDeriveKey($secret, $salt, $iterations);
    $sealed = cryptoSeal($dek, $kek);
    if ($sealed === null) {
        return null;
    }
    return base64_encode($salt . $sealed);
}

/** cryptoWrapKey ile sarmalanmış anahtarı açar. Yanlış parola/PIN'de null döner. */
function cryptoUnwrapKey(?string $wrapped, string $secret, int $iterations): ?string
{
    if (!cryptoAvailable() || $wrapped === null || $wrapped === '') {
        return null;
    }
    $raw = base64_decode($wrapped, true);
    if ($raw === false || strlen($raw) <= CRYPTO_SALT_LEN) {
        return null;
    }
    $salt = substr($raw, 0, CRYPTO_SALT_LEN);
    $kek  = cryptoDeriveKey($secret, $salt, $iterations);
    return cryptoOpen(substr($raw, CRYPTO_SALT_LEN), $kek);
}

/* =====================================================================
 *  OTURUM İÇİNDE ANAHTAR TAŞIMA
 *  DEK yalnızca aktif oturumun belleğinde (PHP session) tutulur.
 *  Oturum kapanınca kaybolur; yeniden giriş yapılınca tekrar çözülür.
 * ===================================================================== */

function avatarKeySet(string $dek): void
{
    $_SESSION['avatar_dek'] = base64_encode($dek);
}

function avatarKeyGet(): ?string
{
    if (empty($_SESSION['avatar_dek'])) {
        return null;
    }
    $raw = base64_decode($_SESSION['avatar_dek'], true);
    return ($raw !== false && strlen($raw) === 32) ? $raw : null;
}

function avatarKeyForget(): void
{
    unset($_SESSION['avatar_dek']);
}

/* =====================================================================
 *  GİRİŞ ANINDA ÇAĞRILAN YARDIMCILAR
 * ===================================================================== */

/**
 * Ana parolayla giriş yapıldığında çağrılır.
 * - Kullanıcının DEK'i varsa parolayla çözer ve oturuma koyar.
 * - Yoksa yeni bir DEK üretir, parolayla sarmalayıp kaydeder ve
 *   (varsa) ESKİ AÇIK profil fotoğrafını şifreli depoya taşır.
 */
function avatarUnlockWithPassword(PDO $pdo, array $user, string $password): void
{
    if (!cryptoAvailable()) {
        return;
    }

    $dek = cryptoUnwrapKey($user['avatar_key_pw'] ?? null, $password, CRYPTO_ITER_PW);

    if ($dek === null) {
        // Henüz anahtarı yok (yeni kullanıcı) veya parola değişmiş de anahtar
        // güncellenmemiş — yeni anahtar üret.
        $dek = cryptoNewKey();
        $wrapped = cryptoWrapKey($dek, $password, CRYPTO_ITER_PW);
        if ($wrapped === null) {
            return;
        }
        $stmt = $pdo->prepare('UPDATE users SET avatar_key_pw = :k, avatar_key_pin = NULL WHERE id = :id');
        $stmt->execute(['k' => $wrapped, 'id' => (int) $user['id']]);
        // Yeni DEK üretildi: eski cihaz sarmalaması artık geçersiz
        avatarDevKeyStore($pdo, (int) $user['id'], null);

        // Eski (şifresiz) fotoğrafı şifreli depoya taşı — tek seferlik göç
        avatarMigrateLegacy($pdo, $user, $dek);
    }

    avatarKeySet($dek);
}

/**
 * PIN ile giriş / kilit açma sırasında çağrılır: DEK'i PIN ile çözüp
 * oturuma koyar. PIN sarmalaması yoksa fotoğraf o oturumda görünmez
 * (kullanıcı bir kez ana parolayla girip PIN'ini yenilediğinde oluşur).
 */
function avatarUnlockWithPin(array $user, string $pin): void
{
    if (!cryptoAvailable()) {
        return;
    }
    $dek = cryptoUnwrapKey($user['avatar_key_pin'] ?? null, $pin, CRYPTO_ITER_PIN);
    if ($dek !== null) {
        avatarKeySet($dek);
    }
}

/**
 * Kullanıcı PIN oluşturduğunda/değiştirdiğinde çağrılır: oturumdaki DEK'i
 * yeni PIN ile de sarmalar, böylece PIN girişinde de fotoğraf çözülebilir.
 */
function avatarWrapForPin(PDO $pdo, int $userId, string $pin): void
{
    if (!cryptoAvailable()) {
        return;
    }
    $dek = avatarKeyGet();
    if ($dek === null) {
        return;
    }
    $wrapped = cryptoWrapKey($dek, $pin, CRYPTO_ITER_PIN);
    if ($wrapped !== null) {
        $pdo->prepare('UPDATE users SET avatar_key_pin = :k WHERE id = :id')
            ->execute(['k' => $wrapped, 'id' => $userId]);
    }
}

/* =====================================================================
 *  CİHAZA BAĞLI SARMALAMA — PIN / KİLİT EKRANINDA FOTOĞRAF
 * =====================================================================
 *  SORUN
 *  -----
 *  DEK yalnızca parola/PIN girildikten SONRA çözülebildiği için, PIN
 *  giriş ekranında (henüz hiçbir şey girilmemişken) fotoğraf gösterilemiyor,
 *  yalnızca ad-soyad baş harfi çıkıyordu.
 *
 *  ÇÖZÜM
 *  -----
 *  DEK, üçüncü bir anahtarla daha sarmalanır: CİHAZ GÜVEN TOKEN'ININ ham
 *  değeri (validator). Bu değer YALNIZCA o tarayıcının httponly çerezinde
 *  durur; veritabanında sadece sha256 özeti saklanır. Yani:
 *    • O cihaz  → çerezi taşıdığı için fotoğrafı çözebilir (PIN ekranında da).
 *    • Başkası  → çerezi olmadığı için ne DB'den ne dosyadan çözemez.
 *    • DB sızsa → ham validator hiçbir yerde yazılı olmadığı için yine çözemez.
 *  Kullanıcı "Güvenli Çıkış" yaptığında veya cihaz güveni kaldırıldığında
 *  bu sarmalama da silinir; fotoğraf o cihazda bir daha görünmez.
 * ===================================================================== */

/** avatar_key_dev sütununu güvenle yazar (sütun henüz eklenmemişse sessizce atlar) */
function avatarDevKeyStore(PDO $pdo, int $userId, ?string $wrapped): void
{
    try {
        $pdo->prepare('UPDATE users SET avatar_key_dev = :k WHERE id = :id')
            ->execute(['k' => $wrapped, 'id' => $userId]);
    } catch (PDOException $e) {
        // sql/guncelleme_revizyon.sql henüz çalıştırılmamış — özellik pasif kalır
    }
}

/**
 * Oturumdaki DEK'i, cihaz güven token'ının ham değeriyle sarmalar.
 * Oturumda DEK yoksa eski sarmalama silinir (yanlış anahtar bırakmamak için).
 */
function avatarWrapForDevice(PDO $pdo, int $userId, string $validator): void
{
    if (!cryptoAvailable() || $validator === '') {
        return;
    }
    $dek = avatarKeyGet();
    if ($dek === null) {
        avatarDevKeyStore($pdo, $userId, null);
        return;
    }
    $wrapped = cryptoWrapKey($dek, $validator, CRYPTO_ITER_DEV);
    avatarDevKeyStore($pdo, $userId, $wrapped);
}

/** Cihaz token'ıyla sarmalanmış DEK'i çözer. Çerez yoksa/yanlışsa null. */
function avatarDekFromDevice(?array $user, ?string $validator): ?string
{
    if (!cryptoAvailable() || empty($user['avatar_key_dev']) || empty($validator)) {
        return null;
    }
    return cryptoUnwrapKey((string) $user['avatar_key_dev'], $validator, CRYPTO_ITER_DEV);
}

/** PIN devre dışı bırakıldığında PIN sarmalamasını da siler */
function avatarForgetPinWrap(PDO $pdo, int $userId): void
{
    $pdo->prepare('UPDATE users SET avatar_key_pin = NULL WHERE id = :id')
        ->execute(['id' => $userId]);
}

/**
 * Parola değişimi eklenirse burası çağrılmalıdır: aynı DEK'i yeni parolayla
 * yeniden sarmalar (fotoğrafın yeniden şifrelenmesine gerek kalmaz).
 */
function avatarRewrapForNewPassword(PDO $pdo, int $userId, string $newPassword): bool
{
    $dek = avatarKeyGet();
    if ($dek === null || !cryptoAvailable()) {
        return false;
    }
    $wrapped = cryptoWrapKey($dek, $newPassword, CRYPTO_ITER_PW);
    if ($wrapped === null) {
        return false;
    }
    $pdo->prepare('UPDATE users SET avatar_key_pw = :k WHERE id = :id')
        ->execute(['k' => $wrapped, 'id' => $userId]);
    return true;
}

/* =====================================================================
 *  ESKİ (ŞİFRESİZ) FOTOĞRAFLARIN GÖÇÜ
 * ===================================================================== */

/**
 * uploads/userDb/ altında açık duran eski profil fotoğrafını okur,
 * şifreleyip storage/avatars/ altına yazar, açık dosyayı siler ve
 * veritabanını günceller. Yalnızca bir kez çalışır.
 */
function avatarMigrateLegacy(PDO $pdo, array $user, string $dek): void
{
    $legacy = $user['profile_photo'] ?? null;
    if (!$legacy) {
        return;
    }

    // Yol geçişi (path traversal) engellemek için yalnızca dosya adını al
    $name = basename((string) $legacy);
    $path = LEGACY_PHOTO_DIR . $name;

    if (!is_file($path)) {
        // Dosya yok — sadece veritabanı kaydını temizle
        $pdo->prepare('UPDATE users SET profile_photo = NULL WHERE id = :id')
            ->execute(['id' => (int) $user['id']]);
        return;
    }

    $info = @getimagesize($path);
    $mime = ($info && isset($info['mime'])) ? $info['mime'] : 'image/jpeg';
    if (!in_array($mime, ['image/png', 'image/jpeg'], true)) {
        $mime = 'image/jpeg';
    }

    $data = @file_get_contents($path);
    if ($data === false) {
        return;
    }

    $stored = avatarStoreEncrypted($data, $dek);
    if ($stored === null) {
        return;
    }

    $pdo->prepare(
        'UPDATE users SET avatar_file = :f, avatar_mime = :m, avatar_updated_at = NOW(), profile_photo = NULL
         WHERE id = :id'
    )->execute(['f' => $stored, 'm' => $mime, 'id' => (int) $user['id']]);

    @unlink($path);
}

/* =====================================================================
 *  ŞİFRELİ DOSYA DEPOSU
 * ===================================================================== */

/** Şifreli avatar dosyalarının bulunduğu klasörün var olduğundan emin olur */
function avatarEnsureDir(): void
{
    if (!is_dir(AVATAR_DIR)) {
        @mkdir(AVATAR_DIR, 0700, true);
    }
}

/**
 * Ham görsel baytlarını şifreleyip diske yazar.
 * Dönüş: dosya adı (tahmin edilemez rastgele) veya null.
 */
function avatarStoreEncrypted(string $imageBytes, string $dek): ?string
{
    avatarEnsureDir();
    $sealed = cryptoSeal($imageBytes, $dek);
    if ($sealed === null) {
        return null;
    }
    // Rastgele ad: kullanıcı kimliği, tarih veya orijinal dosya adı SIZDIRMAZ
    $name = bin2hex(random_bytes(20)) . '.enc';
    $path = AVATAR_DIR . $name;
    if (file_put_contents($path, $sealed, LOCK_EX) === false) {
        return null;
    }
    @chmod($path, 0600);
    return $name;
}

/** Şifreli avatarı okuyup çözer. Anahtar yanlışsa veya dosya yoksa null. */
function avatarReadDecrypted(?string $fileName, ?string $dek): ?string
{
    if (!$fileName || !$dek) {
        return null;
    }
    $name = basename($fileName);
    if (!preg_match('/^[a-f0-9]{40}\.enc$/', $name)) {
        return null;
    }
    $path = AVATAR_DIR . $name;
    if (!is_file($path)) {
        return null;
    }
    $blob = @file_get_contents($path);
    if ($blob === false) {
        return null;
    }
    return cryptoOpen($blob, $dek);
}

/** Şifreli avatar dosyasını diskten siler */
function avatarDeleteFile(?string $fileName): void
{
    if (!$fileName) {
        return;
    }
    $name = basename($fileName);
    if (!preg_match('/^[a-f0-9]{40}\.enc$/', $name)) {
        return;
    }
    $path = AVATAR_DIR . $name;
    if (is_file($path)) {
        @unlink($path);
    }
}
