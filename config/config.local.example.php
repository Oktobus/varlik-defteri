<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * YEREL YAPILANDIRMA ŞABLONU
 * --------------------------
 * Bu dosyayı AYNI KLASÖRDE `config.local.php` adıyla kopyalayın ve
 * değerleri kendi sunucunuza göre doldurun:
 *
 *     cp config/config.local.example.php config/config.local.php
 *
 * `config.local.php` .gitignore içindedir; GitHub'a ASLA gönderilmez.
 * Gerçek şifrenizi yalnızca o dosyaya yazın, bu şablona yazmayın.
 */

// --- Veritabanı ---
define('DB_HOST', 'localhost');
define('DB_NAME', 'db_varlik');                       // phpMyAdmin'de oluşturduğunuz veritabanı
define('DB_USER', 'BURAYA_KULLANICI_ADINIZI_GIRIN');  // MySQL/MariaDB kullanıcı adı
define('DB_PASS', 'BURAYA_SIFRENIZI_GIRIN');          // MySQL/MariaDB şifresi
