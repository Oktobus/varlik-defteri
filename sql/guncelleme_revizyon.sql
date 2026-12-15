-- =====================================================================
--  VARLIK DEFTERİ — REVİZYON GÜNCELLEMESİ
--
--  NE YAPAR?
--   1) users.avatar_key_dev  → Profil fotoğrafının, CİHAZ GÜVEN TOKEN'IYLA
--      sarmalanmış şifre çözme anahtarı. PIN / kilit ekranında fotoğrafın
--      YALNIZCA o cihazda görünebilmesi için gereklidir.
--   2) users.active_session  → Hesabın tek geçerli oturum jetonu.
--      Başka bir cihazda giriş yapıldığında eski cihazın oturumu düşer.
--
--  KULLANIM
--    phpMyAdmin > db_varlik veritabanını seç > SQL sekmesi >
--    bu dosyanın tamamını yapıştır > Git
--
--  GÜVENLİDİR: Var olan hiçbir veriyi silmez veya değiştirmez.
--  İstediğiniz kadar tekrar çalıştırabilirsiniz.
--
--  NOT: Bu dosya çalıştırılmadan da site çalışmaya devam eder; yalnızca
--  yukarıdaki iki özellik sessizce pasif kalır (PHP tarafında kontrol edilir).
-- =====================================================================

USE `db_varlik`;

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `avatar_key_dev` VARCHAR(512) DEFAULT NULL
    COMMENT 'Cihaz guven tokeni ile sarmalanmis dosya sifreleme anahtari (PIN ekraninda foto icin)',
  ADD COLUMN IF NOT EXISTS `active_session` VARCHAR(64) DEFAULT NULL
    COMMENT 'Tek cihazda oturum: hesabin su anki gecerli oturum jetonu';

-- Kontrol:
-- SHOW COLUMNS FROM `users` LIKE 'avatar\_key\_dev';
-- SHOW COLUMNS FROM `users` LIKE 'active\_session';
