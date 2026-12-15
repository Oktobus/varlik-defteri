-- =====================================================================
--  VARLIK DEFTERİ — GÜVENLİK GÜNCELLEMESİ (v2)
--
--  NE YAPAR?
--   1) users tablosuna `yetki` sütununu ekler (1 = admin paneline girebilir)
--   2) Profil fotoğraflarının ŞİFRELİ saklanması için gereken sütunları ekler
--   3) Ban (askıya alma) bilgisi için sütunlar ekler
--   4) Kullanıcı bazlı kaba-kuvvet koruması ve oturum kayıtları için
--      yardımcı tablolar oluşturur
--
--  KULLANIM
--    phpMyAdmin > db_varlik veritabanını seç > SQL sekmesi >
--    bu dosyanın tamamını yapıştır > Git
--
--  GÜVENLİDİR: Var olan hiçbir veriyi silmez veya değiştirmez.
--  İstediğiniz kadar tekrar çalıştırabilirsiniz.
--
--  ÖNEMLİ: Bu dosyayı çalıştırdıktan SONRA kendinizi admin yapmak için
--  en alttaki örnek UPDATE komutunu kullanıcı adınızla çalıştırın.
-- =====================================================================

USE `db_varlik`;

-- ---------------------------------------------------------------------
-- 1) users — yetki, ban ve şifreli avatar sütunları
-- ---------------------------------------------------------------------
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `yetki` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = admin paneline girebilir, diğer tüm değerler = giremez';

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `avatar_file` VARCHAR(120) DEFAULT NULL
    COMMENT 'storage/avatars altındaki şifreli dosyanin rastgele adi',
  ADD COLUMN IF NOT EXISTS `avatar_mime` VARCHAR(32) DEFAULT NULL
    COMMENT 'Cozuldugunde gonderilecek MIME tipi (image/jpeg vb.)',
  ADD COLUMN IF NOT EXISTS `avatar_key_pw` VARCHAR(512) DEFAULT NULL
    COMMENT 'Ana parola ile sarmalanmis dosya sifreleme anahtari',
  ADD COLUMN IF NOT EXISTS `avatar_key_pin` VARCHAR(512) DEFAULT NULL
    COMMENT 'PIN ile sarmalanmis dosya sifreleme anahtari',
  ADD COLUMN IF NOT EXISTS `avatar_updated_at` DATETIME DEFAULT NULL;

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `banned_at` DATETIME DEFAULT NULL
    COMMENT 'Hesabin engellendigi an (status = banned ile birlikte)',
  ADD COLUMN IF NOT EXISTS `ban_reason` VARCHAR(255) DEFAULT NULL
    COMMENT 'Yoneticinin girdigi engelleme gerekcesi',
  ADD COLUMN IF NOT EXISTS `banned_by` INT UNSIGNED DEFAULT NULL
    COMMENT 'Engelleme islemini yapan yonetici kullanici id';

ALTER TABLE `users`
  ADD INDEX IF NOT EXISTS `idx_yetki` (`yetki`);

-- ---------------------------------------------------------------------
-- 2) login_attempts — kullanıcı adı bazlı kaba kuvvet koruması
--    (Sadece IP bazlı koruma, saldırganın IP değiştirmesiyle aşılabiliyordu.)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `account_attempts` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `identifier`     VARCHAR(150) NOT NULL COMMENT 'Denenen kullanici adi / e-posta (kucuk harf)',
    `attempt_count`  INT UNSIGNED NOT NULL DEFAULT 1,
    `first_attempt`  DATETIME NOT NULL,
    `last_attempt`   DATETIME NOT NULL,
    `blocked_until`  DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_identifier` (`identifier`),
    KEY `idx_blocked` (`blocked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- 3) admin_log — yönetici işlemlerinin denetim kaydı
--    Kullanıcı silindiğinde bile kaydın kalması için user_id'ye
--    kasıtlı olarak yabancı anahtar konmamıştır.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_log` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `admin_id`       INT UNSIGNED NOT NULL,
    `admin_username` VARCHAR(50)  NOT NULL,
    `action`         VARCHAR(40)  NOT NULL COMMENT 'ban / unban / delete / grant_admin / revoke_admin',
    `target_id`      INT UNSIGNED DEFAULT NULL,
    `target_username` VARCHAR(50) DEFAULT NULL,
    `detail`         VARCHAR(255) DEFAULT NULL,
    `ip_address`     VARCHAR(45)  DEFAULT NULL,
    `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_admin` (`admin_id`, `created_at`),
    KEY `idx_target` (`target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- 4) Yabancı anahtar düzeltmeleri
--    Bir kullanıcı silindiğinde kategorilerin/kategorilere bağlı
--    hareketlerin de sorunsuz silinebilmesi için eksik ON DELETE
--    kuralları tamamlanır. (Uygulama zaten sıralı silme yapar; bu
--    ek bir güvenlik ağıdır. Hata verirse görmezden gelebilirsiniz.)
-- ---------------------------------------------------------------------
-- NOT: Aşağıdaki iki blok, kısıtlama zaten doğruysa hata verebilir.
--      phpMyAdmin'de hata görürseniz sorun değildir, atlayın.

-- ALTER TABLE `varliklar` DROP FOREIGN KEY `fk_varlik_tur`;
-- ALTER TABLE `varliklar` ADD CONSTRAINT `fk_varlik_tur`
--   FOREIGN KEY (`tur_id`) REFERENCES `varlik_turleri`(`id`) ON DELETE CASCADE;

-- ALTER TABLE `hesap_hareketleri` DROP FOREIGN KEY `fk_hh_kat`;
-- ALTER TABLE `hesap_hareketleri` ADD CONSTRAINT `fk_hh_kat`
--   FOREIGN KEY (`kategori_id`) REFERENCES `harcama_kategorileri`(`id`) ON DELETE SET NULL;

-- =====================================================================
--  SON ADIM — KENDİNİZİ YÖNETİCİ YAPIN
--  Aşağıdaki satırdaki 'kullanici_adiniz' kısmını kendi kullanıcı
--  adınızla değiştirip çalıştırın:
-- =====================================================================
-- UPDATE `users` SET `yetki` = 1 WHERE `username` = 'kullanici_adiniz';

-- Kontrol:
-- SELECT id, username, email, yetki, status FROM users;
