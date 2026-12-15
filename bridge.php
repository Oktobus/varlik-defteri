<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Giriş noktası: oturum durumuna göre doğru sayfaya yönlendirir.
 * (Dizin listelemesi yerine buranın çalışması, klasör içeriğinin
 *  hiçbir koşulda görünmemesini de garanti eder.)
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';

if (!empty($_SESSION['user_id']) && sessionStillValid($pdo)) {
    header('Location: ' . (!empty($_SESSION['locked']) ? 'unlock' : 'dashboard'));
    exit;
}

// Oturum yok: cihaz güvenilirse PIN ekranı, değilse ana şifre ekranı
redirectToAuthScreen($pdo);
