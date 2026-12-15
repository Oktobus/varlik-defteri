<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Güvenli çıkış
 * Yalnızca POST + geçerli CSRF token ile çalışır; böylece bir saldırgan
 * <img src="…/logout"> gibi bir hileyle kullanıcıyı zorla çıkartamaz.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    $userId = $_SESSION['user_id'] ?? null;

    if ($userId) {
        clearDeviceTrustCookie($pdo, (int) $userId);
        // Tek-cihaz oturum kaydını da temizle
        sessionTokenClear($pdo, (int) $userId);
    }

    // Profil fotoğrafı çözme anahtarını bellekten sil
    avatarKeyForget();

    // Oturumu tamamen sonlandır ve çerezini temizle
    destroySession();
}

header('Location: login');
exit;
