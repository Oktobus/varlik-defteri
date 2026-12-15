<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Oturum koruma yardımcı fonksiyonları
 * config.php dosyasından SONRA include edilmelidir (session ve $pdo hazır olmalı).
 *
 * Akış:
 *  - Aktif ve KİLİTLİ oturum varsa      -> unlock.php (6 haneli PIN ile kilit açma)
 *  - Aktif ve kilitli olmayan oturum    -> dashboard.php
 *  - Aktif oturum yok ama cihaz
 *    güvenilir + PIN aktifse            -> pin_login.php (6 haneli hızlı giriş)
 *  - Aksi halde                         -> login.php (ana şifre)
 *
 * "Kilit" (lock) mekanizması: PHP oturumu (session) sunucu tarafında canlı
 * kalmaya devam eder, ancak $_SESSION['locked'] = true olduğunda korunan
 * hiçbir sayfaya erişilemez; sadece unlock.php üzerinden doğru PIN girilerek
 * kilit açılabilir. "Güvenli Çıkış Yap" ise oturumu tamamen sonlandırır ve
 * cihaz güvenini kaldırır (bir sonraki girişte ana şifre zorunlu olur).
 *
 * BU SÜRÜMDE EKLENEN GÜVENLİK KATMANLARI
 *  - Hareketsizlik ve mutlak oturum zaman aşımı
 *  - Oturumun, açıldığı tarayıcıya bağlanması (çerez çalınırsa işe yaramaz)
 *  - Periyodik oturum kimliği yenileme
 *  - BANLANAN veya silinen kullanıcının açık oturumunun anında düşürülmesi
 *  - Admin paneli için ayrı yetki kapısı (requireAdmin)
 */

/** Oturumu tamamen sonlandırır ve çerezini siler */
function destroySession(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? (defined('AUTH_COOKIE_SAMESITE') ? AUTH_COOKIE_SAMESITE : 'Lax'),
        ]);
    }
    @session_destroy();
}

/**
 * Oturumu bağlayan parmak izi.
 *
 * IP dahil DEĞİL: mobil şebekede IP sürekli değişir.
 * Tarayıcının TAM sürüm metni de dahil DEĞİL: Chrome, Edge, Safari gibi
 * tarayıcılar birkaç haftada bir kendini günceller ve User-Agent metni
 * değişir. Ham metin karşılaştırılsaydı "oturum süresiz açık kalsın" isteği
 * her tarayıcı güncellemesinde sessizce bozulurdu. Bu yüzden yalnızca kolay
 * kolay değişmeyen kaba özellikler (tarayıcı ailesi + işletim sistemi +
 * cihaz tipi) kullanılır; çerez başka bir cihaza/tarayıcıya taşınırsa oturum
 * yine de geçersiz olur.
 */
function sessionFingerprint(): string
{
    $info = parseUserAgent($_SERVER['HTTP_USER_AGENT'] ?? '');
    return hash('sha256', $info['browser'] . '|' . $info['os'] . '|' . $info['device']);
}

/** Yeni bir oturum açıldığında çağrılır: zaman damgalarını ve parmak izini kurar */
function sessionBootstrap(int $userId, array $user): void
{
    $now = time();
    $_SESSION['user_id']     = $userId;
    $_SESSION['full_name']   = $user['full_name'] ?? '';
    $_SESSION['username']    = $user['username'] ?? '';
    $_SESSION['yetki']       = (int) ($user['yetki'] ?? 0);
    $_SESSION['fingerprint'] = sessionFingerprint();
    $_SESSION['created_at']  = $now;
    $_SESSION['last_seen']   = $now;
    $_SESSION['last_regen']  = $now;
}

/**
 * Oturumun hâlâ geçerli olup olmadığını denetler.
 * Geçersizse oturumu yok eder ve false döner (yönlendirme YAPMAZ).
 *
 * ZAMAN AŞIMI MANTIĞI (SÜRESİZ OTURUM):
 *  - Oturumun kendiliğinden sona ermesi YOKTUR. Mutlak süre ~10 yıl olarak
 *    tanımlıdır; oturumu bitiren tek şey kullanıcının kendi çıkışıdır.
 *  - Hareketsizlik (15 dk): PIN etkinse oturum SİLİNMEZ, sadece KİLİTLENİR
 *    ($_SESSION['locked']=true) — kullanıcı unlock.php üzerinden 6 haneli
 *    PIN ile devam eder; kullanıcı adı ve ana şifre İSTENMEZ.
 *  - Her istekte hem oturum çerezinin hem cihaz güven çerezinin bitiş
 *    tarihi ileri atılır, böylece çerezler hiçbir zaman zaman aşımına
 *    uğramaz (tarayıcı/telefon kapatılsa bile diskte kalırlar).
 */
function sessionStillValid(PDO $pdo): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }

    $now = time();

    // --- 1. Tarayıcı parmak izi ---
    if (!empty($_SESSION['fingerprint']) && !hash_equals($_SESSION['fingerprint'], sessionFingerprint())) {
        destroySession();
        return false;
    }

    // --- 2. Mutlak zaman aşımı ---
    // Pratikte devre dışıdır: SESSION_ABSOLUTE_TIMEOUT ~10 yıl olduğu için bu
    // koşul normal kullanımda hiçbir zaman gerçekleşmez. Kod, ileride farklı
    // bir politika istenirse tek satırlık ayarla geri getirilebilsin diye
    // korunmuştur.
    if (!empty($_SESSION['created_at']) && ($now - (int) $_SESSION['created_at']) > SESSION_ABSOLUTE_TIMEOUT) {
        destroySession();
        return false;
    }

    // --- 3. Hesap hâlâ var mı / banlı mı / pasif mi? + PIN durumu ---
    static $checked = null;
    static $pinEnabled = false;
    if ($checked === null) {
        // active_session sütunu, SQL güncellemesi henüz çalıştırılmadıysa
        // bulunmayabilir; o durumda eski sorguya düşülür ve tek-cihaz
        // denetimi sessizce pasif kalır (site çalışmaya devam eder).
        try {
            $stmt = $pdo->prepare('SELECT id, status, yetki, pin_enabled, active_session FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => (int) $_SESSION['user_id']]);
            $row = $stmt->fetch();
        } catch (PDOException $e) {
            $stmt = $pdo->prepare('SELECT id, status, yetki, pin_enabled FROM users WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => (int) $_SESSION['user_id']]);
            $row = $stmt->fetch();
        }

        if (!$row || $row['status'] !== 'active') {
            // Yönetici hesabı banladıysa veya sildiyse, açık oturum anında düşer
            destroySession();
            $checked = false;
            return false;
        }

        /* --- TEK CİHAZDA OTURUM ---
         * Hesaba başka bir cihazdan girildiyse veritabanındaki jeton değişmiştir.
         * Bu cihazdaki oturum düşürülür ve cihaz güveni (PIN hakkı) de yerel
         * olarak silinir; kullanıcı burada tekrar kullanıcı adı + ana parola
         * girmek zorunda kalır. Veritabanındaki remember_token'a DOKUNULMAZ —
         * o artık yeni cihaza aittir.
         *
         * ÖNEMLİ: Oturumda jeton YOKSA bu bir "eski oturum"dur (tek-cihaz
         * özelliği eklenmeden önce açılmış). Böyle bir oturumu düşürmek,
         * kullanıcıyı hiç istemediği hâlde ana şifre ekranına atardı. Bu
         * yüzden düşürmek yerine mevcut jeton oturuma DEVRALINIR; tek-cihaz
         * denetimi bir sonraki girişten itibaren normal çalışır. */
        if (array_key_exists('active_session', $row)) {
            $dbToken  = (string) ($row['active_session'] ?? '');
            $sesToken = (string) ($_SESSION['session_token'] ?? '');

            if ($dbToken !== '' && $sesToken === '') {
                $_SESSION['session_token'] = $dbToken;      // eski oturumu koru
            } elseif ($dbToken !== '' && !hash_equals($dbToken, $sesToken)) {
                clearDeviceTrustCookie($pdo);   // yalnızca bu tarayıcının çerezi silinir
                destroySession();
                $checked = false;
                return false;
            }
        }
        // Yetki değişmişse oturumdaki değeri tazele
        $_SESSION['yetki'] = (int) $row['yetki'];
        $pinEnabled = (int) $row['pin_enabled'] === 1;
        $checked = true;
    } elseif ($checked === false) {
        return false;
    }

    // --- 4. Hareketsizlik zaman aşımı: PIN aktifse KİLİTLE (tam çıkış değil) ---
    if ($pinEnabled
        && empty($_SESSION['locked'])
        && !empty($_SESSION['last_seen'])
        && ($now - (int) $_SESSION['last_seen']) > SESSION_IDLE_TIMEOUT
    ) {
        $_SESSION['locked'] = true;
        // Şifreli profil fotoğrafı anahtarını bellekten temizle; kilit
        // açılırken (unlock.php) PIN ile yeniden türetilecek.
        avatarKeyForget();
    }

    // --- 5. Periyodik oturum kimliği yenileme ---
    if (($now - (int) ($_SESSION['last_regen'] ?? 0)) > SESSION_REGEN_INTERVAL) {
        session_regenerate_id(true);
        $_SESSION['last_regen'] = $now;
    }

    // --- 6. Cihaz güven çerezinin ömrünü tazele (kayan ömür) ---
    // Kullanıcı siteyi kullandıkça çerezin bitiş tarihi sürekli ileri atılır;
    // böylece PIN ile giriş hakkı hiçbir zaman zaman aşımına uğramaz.
    touchDeviceTrustCookie();

    $_SESSION['last_seen'] = $now;
    return true;
}

/**
 * OTURUM DÜŞTÜĞÜNDE DOĞRU EKRANA GÖTÜR
 *
 * "Ana şifre yalnızca gerçekten gerektiğinde sorulsun" kuralının kalbi.
 * Oturum herhangi bir nedenle geçersizse (sunucudaki oturum dosyası
 * silinmiş, tarayıcı güncellenip parmak izi değişmiş, uzun süre
 * girilmemiş...) kullanıcıyı körü körüne ana şifre ekranına atmak
 * yerine ÖNCE cihaz güvenine bakarız:
 *
 *   • Cihaz hâlâ güvenilir  → pin_login (yalnızca 6 haneli PIN)
 *   • Cihaz güveni yok      → login (kullanıcı adı + ana şifre)
 *
 * Cihaz güveni yalnızca iki durumda kaybolur: kullanıcı "Güvenli Çıkış"
 * yapmıştır ya da hesaba başka bir cihazdan giriş yapılmıştır. Yani ana
 * şifre tam olarak kullanıcının beklediği iki durumda sorulur.
 */
function redirectToAuthScreen(PDO $pdo, string $prefix = ''): void
{
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($current !== 'pin_login.php') {
        $trusted = getTrustedDeviceUser($pdo);
        if ($trusted && (int) ($trusted['pin_enabled'] ?? 0) === 1) {
            header('Location: ' . $prefix . 'pin_login');
            exit;
        }
    }
    header('Location: ' . $prefix . 'login');
    exit;
}

/** Korumalı bir sayfa: oturum yoksa veya kilitliyse uygun sayfaya yönlendirir */
function requireLogin(): void
{
    global $pdo;

    if (!empty($_SESSION['user_id'])) {
        if (!sessionStillValid($pdo)) {
            // Oturum düştü — ama cihaz güvenilirse ana şifre DEĞİL, PIN sorulur
            redirectToAuthScreen($pdo);
        }

        if (!empty($_SESSION['locked'])) {
            $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
            if ($current !== 'unlock.php') {
                header('Location: unlock');
                exit;
            }
        }
        return;
    }

    redirectToAuthScreen($pdo);
}

/**
 * ADMIN PANELİ KAPISI
 * users.yetki = 1 olan kullanıcılar dışında HİÇ KİMSE geçemez.
 * Yetkisiz istek, panelin varlığını bile sızdırmamak için 404 ile biter.
 */
function requireAdmin(): array
{
    global $pdo;

    if (empty($_SESSION['user_id']) || !sessionStillValid($pdo)) {
        // Cihaz güvenilirse ana şifre değil, PIN ekranı gösterilir
        redirectToAuthScreen($pdo, '../');
    }

    // Kilitli oturumla admin paneline girilemez
    if (!empty($_SESSION['locked'])) {
        header('Location: ../unlock');
        exit;
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    $admin = $stmt->fetch();

    if (!$admin || $admin['status'] !== 'active' || (int) $admin['yetki'] !== 1) {
        // Panelin adresini doğrulamamak için sahte "bulunamadı" sayfası
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><title>404 Bulunamadı</title></head>'
           . '<body style="font-family:system-ui;padding:60px;text-align:center;color:#334">'
           . '<h1 style="font-size:3rem;margin:0">404</h1><p>Aradığınız sayfa bulunamadı.</p></body></html>';
        exit;
    }

    return $admin;
}

/**
 * Misafir sayfası (login.php / register.php / pin_login.php): aktif bir oturum
 * varsa buraya erişimi engeller. Kullanıcının PIN'i etkinse, doğrudan panele
 * atmak yerine oturumu kilitleyip 6 haneli PIN ile tekrar doğrulama ister —
 * böylece "login.php'ye tekrar girildiğinde otomatik panele atmasın" isteği
 * karşılanır.
 */
function requireGuest(): void
{
    global $pdo;

    if (empty($_SESSION['user_id'])) {
        return;
    }

    if (!sessionStillValid($pdo)) {
        return; // Oturum zaten düşürüldü, misafir gibi devam et
    }

    if (empty($_SESSION['locked'])) {
        $stmt = $pdo->prepare('SELECT pin_enabled FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $_SESSION['user_id']]);
        $row = $stmt->fetch();
        if ($row && (int) $row['pin_enabled'] === 1) {
            $_SESSION['locked'] = true;
        }
    }

    if (!empty($_SESSION['locked'])) {
        header('Location: unlock');
        exit;
    }

    header('Location: dashboard');
    exit;
}
