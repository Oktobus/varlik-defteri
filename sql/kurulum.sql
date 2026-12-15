-- =====================================================================
--  VARLIK DEFTERİ — KURULUM VE GÜNCELLEME (TEK DOSYA)
--
--  Sistemin çalışması için gereken TÜM veritabanı yapısı burada.
--  Kimlik doğrulama + Portföy + Bütçe + Kredi Kartı modülleri dahil.
--
--  KULLANIM
--    phpMyAdmin > SQL sekmesi > bu dosyanın tamamını yapıştır > Git
--    (veya Import ile dosyayı yükleyin).
--
--  İKİ DURUMDA DA ÇALIŞIR:
--    • Sıfırdan kurulum  → eksik veritabanı ve tabloları oluşturur
--    • Mevcut kurulum    → var olan veriye DOKUNMADAN eksik sütunları ekler
--    Betiği istediğiniz kadar tekrar çalıştırabilirsiniz; var olan bir
--    tabloyu veya sütunu ikinci kez oluşturmaya çalışmaz, veri silmez.
--
--  Gerçekten sıfırdan başlamak isterseniz (TÜM VERİLER SİLİNİR):
--    DROP DATABASE IF EXISTS db_varlik;
--  komutunu önce ayrıca çalıştırın.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS `db_varlik`
    CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci;

USE `db_varlik`;

-- =====================================================================
-- BÖLÜM 1 — KİMLİK DOĞRULAMA (kayıt / giriş / PIN)
-- =====================================================================

-- ---------------------------------------------------------------------
-- Tablo: users
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username`            VARCHAR(20)  NOT NULL,
    `email`               VARCHAR(150) NOT NULL,
    `password`            VARCHAR(255) NOT NULL,
    `full_name`           VARCHAR(150) NOT NULL,
    `profile_photo`       VARCHAR(255)     DEFAULT NULL,
    `role`                ENUM('user','admin')            NOT NULL DEFAULT 'user',
    `status`              ENUM('active','inactive','banned') NOT NULL DEFAULT 'active',
    `last_login_log`      TEXT             DEFAULT NULL COMMENT 'Son 30 girişin IP/tarayici/cihaz/tarih kaydi (JSON string)',
    `remember_token`      VARCHAR(255)     DEFAULT NULL COMMENT 'Cihaz güven token (selector:hash) - PIN ile hizli giris icin',
    `pin_code`            VARCHAR(255)     DEFAULT NULL COMMENT '6 haneli hizli giris PIN kodu (hash''lenmis)',
    `pin_enabled`         TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'PIN ile hizli giris aktif mi',
    `profile_update_log`  TEXT             DEFAULT NULL COMMENT 'Son 30 profil guncelleme kaydi (JSON string)',
    `email_verified_at`   DATETIME         DEFAULT NULL,
    `updated_log`         TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at`          TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_username` (`username`),
    UNIQUE KEY `uq_email` (`email`),
    KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: login_attempts  (IP bazlı brute-force / kaba kuvvet koruması)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ip_address`         VARCHAR(45)  NOT NULL,
    `username_attempted` VARCHAR(150)     DEFAULT NULL,
    `attempt_count`      INT UNSIGNED NOT NULL DEFAULT 1,
    `first_attempt`      DATETIME     NOT NULL,
    `last_attempt`       DATETIME     NOT NULL,
    `blocked_until`      DATETIME         DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ip` (`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: pin_attempts  (IP bazlı 6 haneli PIN kaba kuvvet koruması)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `pin_attempts` (
    `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ip_address`         VARCHAR(45)  NOT NULL,
    `attempt_count`      INT UNSIGNED NOT NULL DEFAULT 1,
    `first_attempt`      DATETIME     NOT NULL,
    `last_attempt`       DATETIME     NOT NULL,
    `blocked_until`      DATETIME         DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ip` (`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- =====================================================================
-- BÖLÜM 2 — PORTFÖY MODÜLÜ
-- Tüm tablolar kullanıcı bazlıdır (user_id): her kullanıcının para
-- birimleri, kurları, varlıkları, işlemleri ve enflasyon verileri
-- birbirinden tamamen bağımsızdır. Varsayılan veriler (TRY/USD/EUR/GBP,
-- kategoriler, Gram Altın referansı) kullanıcı portföyü ilk açtığında
-- PHP tarafında otomatik oluşturulur — burada seed verisi yoktur.
-- =====================================================================

-- ---------------------------------------------------------------------
-- Tablo: kullanici_ayarlari
-- Kullanıcının ana para birimi, kıyas referansları (gram altın varlığı
-- ve USD birimi) ve "fiyat bayatladı" uyarı eşikleri.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `kullanici_ayarlari` (
    `user_id`              INT UNSIGNED NOT NULL,
    `ana_para_birimi_id`   INT UNSIGNED     DEFAULT NULL COMMENT 'Kullanıcının ana (raporlama) para birimi',
    `ref_altin_varlik_id`  INT UNSIGNED     DEFAULT NULL COMMENT 'Altın bazlı kıyas için referans varlık (örn. Gram Altın)',
    `ref_usd_birim_id`     INT UNSIGNED     DEFAULT NULL COMMENT 'Dolar bazlı kıyas için referans para birimi',
    `uyari_gun`            SMALLINT UNSIGNED NOT NULL DEFAULT 7  COMMENT 'Fiyat bu kadar gün güncellenmezse uyarı',
    `kritik_gun`           SMALLINT UNSIGNED NOT NULL DEFAULT 30 COMMENT 'Fiyat bu kadar gün güncellenmezse kritik uyarı',
    `created_at`           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`),
    CONSTRAINT `fk_ayar_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: para_birimleri
-- Kullanıcının tanımladığı para birimleri. `kur`: 1 birimin, kullanıcının
-- ANA para birimi cinsinden karşılığı (ana birimin kendisi daima 1'dir).
-- Kurlar kullanıcı tarafından ELLE güncellenir.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `para_birimleri` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `kod`             VARCHAR(10)  NOT NULL COMMENT 'TRY, USD, EUR, GBP...',
    `ad`              VARCHAR(60)  NOT NULL,
    `sembol`          VARCHAR(8)       DEFAULT NULL COMMENT '₺, $, €...',
    `kur`             DECIMAL(24,8) NOT NULL DEFAULT 1 COMMENT '1 birim = X ana para birimi',
    `kur_guncelleme`  DATETIME         DEFAULT NULL COMMENT 'Kurun son elle güncellenme zamanı',
    `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_kod` (`user_id`, `kod`),
    CONSTRAINT `fk_birim_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: varlik_turleri
-- Varlık kategorileri (Kıymetli Madenler, Fonlar, Hisseler, Kripto...).
-- `hedef_yuzde`: kullanıcının bu kategori için hedeflediği portföy payı
-- (opsiyonel) — hedef/gerçek dağılım kıyası grafiğinde kullanılır.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `varlik_turleri` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      INT UNSIGNED NOT NULL,
    `ad`           VARCHAR(60)  NOT NULL,
    `renk`         VARCHAR(7)   NOT NULL DEFAULT '#0E9384' COMMENT 'Grafiklerde kullanılacak renk',
    `hedef_yuzde`  DECIMAL(5,2)     DEFAULT NULL COMMENT 'Hedef portföy payı % (opsiyonel)',
    `sira`         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_tur` (`user_id`, `ad`),
    CONSTRAINT `fk_tur_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: varliklar
-- Takip edilen varlıklar (altın, gümüş, fon, hisse, kripto, döviz...).
-- `kod`: kısa ikon/etiket kodu (BTC, XAU, TUPRS, TP2...) — arayüzde
--        renkli rozet olarak gösterilir.
-- `para_birimi_id`: fiyatın kote edildiği birim (örn. BTC fiyatı USD).
-- `bagli_para_birimi_id`: DOLU ise bu bir "döviz/nakit" varlığıdır;
--        birim fiyatı her zaman o para biriminin güncel kuruna eşittir
--        (kur güncellenince varlık fiyatı da otomatik güncellenmiş olur).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `varliklar` (
    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`               INT UNSIGNED NOT NULL,
    `tur_id`                INT UNSIGNED NOT NULL,
    `ad`                    VARCHAR(100) NOT NULL,
    `kod`                   VARCHAR(16)  NOT NULL COMMENT 'İkon/rozet kodu: BTC, XAU, TUPRS...',
    `renk`                  VARCHAR(7)       DEFAULT NULL COMMENT 'Rozet ve grafik rengi (boşsa otomatik)',
    `para_birimi_id`        INT UNSIGNED NOT NULL COMMENT 'Fiyatın kote edildiği para birimi',
    `bagli_para_birimi_id`  INT UNSIGNED     DEFAULT NULL COMMENT 'Doluysa fiyat = bu birimin kuru (döviz varlığı)',
    `guncel_fiyat`          DECIMAL(24,8) NOT NULL DEFAULT 0 COMMENT 'Birim fiyat (kendi para biriminde, elle güncellenir)',
    `komisyon_oran`         DECIMAL(6,3) NOT NULL DEFAULT 0 COMMENT 'Satışta düşülen komisyon/makas % (0 = yok)',
    `stopaj_oran`           DECIMAL(6,3) NOT NULL DEFAULT 0 COMMENT 'Kâr üzerinden kesilen stopaj % (0 = yok)',
    `fiyat_guncelleme`      DATETIME         DEFAULT NULL COMMENT 'Fiyatın son elle güncellenme zamanı',
    `aktif`                 TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = pasif/arşiv: listelerde görünmez, geçmiş veriler korunur',
    `uyari_gun`             SMALLINT UNSIGNED DEFAULT NULL COMMENT 'Varlığa özel uyarı eşiği (gün). NULL = genel ayar kullanılır',
    `kritik_gun`            SMALLINT UNSIGNED DEFAULT NULL COMMENT 'Varlığa özel kritik eşik (gün). NULL = genel ayar kullanılır',
    `notlar`                VARCHAR(255)     DEFAULT NULL,
    `created_at`            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_varlik_user` (`user_id`),
    CONSTRAINT `fk_varlik_user`  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_varlik_tur`   FOREIGN KEY (`tur_id`) REFERENCES `varlik_turleri`(`id`),
    CONSTRAINT `fk_varlik_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: varlik_islemleri
-- Alış/satış işlemleri. Maliyet, miktar ve kâr/zarar hesapları buradan
-- türetilir (ağırlıklı ortalama maliyet yöntemi).
-- `karsilik_*`: işlem tutarının, İŞLEM ANINDAKİ ana para birimi / USD /
-- gram altın karşılığı. Kayıt sırasında güncel kur ve referans altın
-- fiyatından otomatik hesaplanır, geçmiş tarihli işlemlerde kullanıcı
-- tarafından elle düzeltilebilir. "Altına karşı / dolara karşı /
-- enflasyona karşı" kıyas mekanizmasının temelini bu alanlar oluşturur.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `varlik_islemleri` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `varlik_id`       INT UNSIGNED NOT NULL,
    `tip`             ENUM('alis','satis') NOT NULL,
    `miktar`          DECIMAL(24,8) NOT NULL,
    `birim_fiyat`     DECIMAL(24,8) NOT NULL COMMENT 'Varlığın kendi para biriminde',
    `tarih`           DATE NOT NULL,
    `karsilik_ana`    DECIMAL(24,8)    DEFAULT NULL COMMENT 'İşlem tutarının o günkü ana birim karşılığı',
    `karsilik_usd`    DECIMAL(24,8)    DEFAULT NULL COMMENT 'İşlem tutarının o günkü USD karşılığı',
    `karsilik_altin`  DECIMAL(24,8)    DEFAULT NULL COMMENT 'İşlem tutarının o günkü gram altın karşılığı',
    `notlar`          VARCHAR(255)     DEFAULT NULL,
    `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_islem_user_varlik` (`user_id`, `varlik_id`, `tarih`),
    CONSTRAINT `fk_islem_user`   FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_islem_varlik` FOREIGN KEY (`varlik_id`) REFERENCES `varliklar`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: fiyat_gecmisi
-- Her elle fiyat/kur güncellemesinin kaydı. Portföy değeri zaman grafiği
-- ve varlık fiyat geçmişi buradan üretilir. İşlem girişleri de o günün
-- fiyatı olarak buraya işlenir (geçmiş tarihli işlemler grafiği besler).
-- varlik_id veya para_birimi_id alanlarından yalnızca biri doludur.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `fiyat_gecmisi` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `varlik_id`       INT UNSIGNED     DEFAULT NULL,
    `para_birimi_id`  INT UNSIGNED     DEFAULT NULL,
    `fiyat`           DECIMAL(24,8) NOT NULL,
    `tarih`           DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_fg_varlik` (`user_id`, `varlik_id`, `tarih`),
    KEY `idx_fg_birim` (`user_id`, `para_birimi_id`, `tarih`),
    CONSTRAINT `fk_fg_user`   FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fg_varlik` FOREIGN KEY (`varlik_id`) REFERENCES `varliklar`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fg_birim`  FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: enflasyon
-- Para birimi bazında AYLIK enflasyon oranları (%). Kullanıcı elle girer
-- (örn. TÜİK aylık TÜFE, ABD aylık CPI). Reel getiri hesapları, işlem
-- tarihinden bugüne bu aylık oranların bileşik çarpımıyla yapılır.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `enflasyon` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `para_birimi_id`  INT UNSIGNED NOT NULL,
    `yil`             SMALLINT UNSIGNED NOT NULL,
    `ay`              TINYINT UNSIGNED  NOT NULL COMMENT '1-12',
    `oran`            DECIMAL(8,4) NOT NULL COMMENT 'Aylık enflasyon %',
    `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_enf` (`user_id`, `para_birimi_id`, `yil`, `ay`),
    CONSTRAINT `fk_enf_user`  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_enf_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- =====================================================================
-- BÖLÜM 3 — BÜTÇE MODÜLÜ (hesaplar, gelir/gider, transferler)
-- (sql/butce_schema.sql ile birebir aynı tablolar)
-- =====================================================================

-- ---------------------------------------------------------------------
-- Tablo: hesaplar
-- Vadesiz banka hesapları ve nakit (cüzdan). Güncel bakiye saklanmaz;
-- açılış bakiyesi + hareketlerden (gelir − gider − giden transfer +
-- gelen transfer) her seferinde yeniden hesaplanır — böylece hareket
-- düzenleme/silme işlemlerinde bakiye asla tutarsız kalmaz.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `hesaplar` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `ad`              VARCHAR(80)  NOT NULL COMMENT 'Örn: Garanti Bankası, Ziraat, Cüzdan',
    `tip`             ENUM('banka','nakit','kredi_karti') NOT NULL DEFAULT 'banka'
                      COMMENT 'kredi_karti: bakiyesi negatif olan borç hesabı',
    `para_birimi_id`  INT UNSIGNED NOT NULL,
    `acilis_bakiye`   DECIMAL(24,8) NOT NULL DEFAULT 0 COMMENT 'Takibe başlarkenki bakiye (kredi kartında devreden borç, negatif)',
    `kredi_limiti`    DECIMAL(24,8)    DEFAULT NULL COMMENT 'Kredi kartı: toplam limit',
    `kesim_gunu`      TINYINT UNSIGNED DEFAULT NULL COMMENT 'Kredi kartı: hesap kesim günü (1-28)',
    `son_odeme_gunu`  TINYINT UNSIGNED DEFAULT NULL COMMENT 'Kredi kartı: son ödeme günü (1-28)',
    `asgari_oran`     DECIMAL(5,2) NOT NULL DEFAULT 20.00 COMMENT 'Kredi kartı: asgari ödeme yüzdesi',
    `renk`            VARCHAR(7)       DEFAULT NULL,
    `sira`            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `notlar`          VARCHAR(255)     DEFAULT NULL,
    `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_hesap` (`user_id`, `ad`),
    CONSTRAINT `fk_hesap_user`  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_hesap_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: harcama_kategorileri
-- Gider VE gelir kategorileri (tip alanı ayırır). Emoji ikon ve renk,
-- mobil arayüzde hızlı tanıma içindir. İlk açılışta kapsamlı bir
-- varsayılan set kullanıcıya özel olarak kurulur.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `harcama_kategorileri` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`     INT UNSIGNED NOT NULL,
    `ad`          VARCHAR(60)  NOT NULL,
    `tip`         ENUM('gider','gelir') NOT NULL DEFAULT 'gider',
    `ikon`        VARCHAR(8)       DEFAULT NULL COMMENT 'Emoji: 🛒 🚌 🏠 ...',
    `renk`        VARCHAR(7)   NOT NULL DEFAULT '#0E9384',
    `yatirim`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = yatırım kategorisi: analizlerde gider sayılmaz, ayrı gösterilir',
    `duzeltme`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = düzeltme/eşitleme kategorisi: analizlerde gelir/gider sayılmaz',
    `sira`        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_kat` (`user_id`, `tip`, `ad`),
    CONSTRAINT `fk_hkat_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- ---------------------------------------------------------------------
-- Tablo: hesap_hareketleri
-- Gelir, gider ve transfer kayıtları.
--  - gelir/gider: hesap_id + kategori_id + tutar
--  - transfer:    hesap_id = KAYNAK, karsi_hesap_id = HEDEF hesap.
--    Farklı para birimli hesaplar arası transferde karsi_tutar,
--    hedef hesaba geçen tutardır (aynı birimde boş bırakılır = tutar).
-- Kaynak hesap silinirse hareketleri de silinir (transferler karşı
-- hesabın geçmişinden de düşer); hedef hesap silinirse transfer kaydı
-- kaynak hesapta kalır, karşı hesap "silinmiş hesap" olarak görünür.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `hesap_hareketleri` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED NOT NULL,
    `hesap_id`        INT UNSIGNED NOT NULL,
    `tip`             ENUM('gelir','gider','transfer') NOT NULL,
    `kategori_id`     INT UNSIGNED     DEFAULT NULL COMMENT 'Transferde boş',
    `tutar`           DECIMAL(24,8) NOT NULL,
    `karsi_hesap_id`  INT UNSIGNED     DEFAULT NULL COMMENT 'Transferde hedef hesap',
    `karsi_tutar`     DECIMAL(24,8)    DEFAULT NULL COMMENT 'Farklı birime transferde hedefe geçen tutar',
    `tarih`           DATE NOT NULL,
    `aciklama`        VARCHAR(255)     DEFAULT NULL,
    `taksit_grup`     CHAR(16)         DEFAULT NULL COMMENT 'Aynı alışverişin taksitlerini bağlar (tek çekimde NULL)',
    `taksit_no`       SMALLINT UNSIGNED DEFAULT NULL COMMENT 'Kaçıncı taksit',
    `taksit_adet`     SMALLINT UNSIGNED DEFAULT NULL COMMENT 'Toplam taksit sayısı',
    `ekstre_odeme`    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = kredi kartı ekstre ödemesi',
    `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_hh_hesap` (`user_id`, `hesap_id`, `tarih`),
    KEY `idx_hh_taksit` (`user_id`, `taksit_grup`),
    KEY `idx_hh_tarih` (`user_id`, `tarih`),
    KEY `idx_hh_kat`   (`user_id`, `kategori_id`),
    KEY `idx_hh_karsi` (`user_id`, `karsi_hesap_id`),
    CONSTRAINT `fk_hh_user`  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_hh_hesap` FOREIGN KEY (`hesap_id`) REFERENCES `hesaplar`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_hh_kat`   FOREIGN KEY (`kategori_id`) REFERENCES `harcama_kategorileri`(`id`),
    CONSTRAINT `fk_hh_karsi` FOREIGN KEY (`karsi_hesap_id`) REFERENCES `hesaplar`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;


-- =====================================================================
--  BÖLÜM 4 — MEVCUT KURULUMLARI GÜNCELLEME
--
--  Yukarıdaki CREATE TABLE komutları yalnızca OLMAYAN tabloları kurar.
--  Sisteme daha önce kurulmuş ve içinde verisi olan bir veritabanında,
--  yeni eklenen sütunlar (kredi kartı, taksit, komisyon/stopaj) tabloya
--  aşağıdaki komutlarla eklenir. Sütun zaten varsa atlanır — bu bölüm
--  veri SİLMEZ, DEĞİŞTİRMEZ; yalnızca eksik sütunu ekler.
--
--  Not: IF NOT EXISTS söz dizimi MariaDB'de desteklenir (sizin sunucunuz
--  MariaDB 10.4). Sıfırdan kurulumda bu komutlar zaten hiçbir şey yapmaz.
-- =====================================================================

-- --- hesaplar: kredi kartı desteği ---
ALTER TABLE `hesaplar`
  MODIFY COLUMN `tip` ENUM('banka','nakit','kredi_karti') NOT NULL DEFAULT 'banka'
  COMMENT 'kredi_karti: bakiyesi negatif olan borç hesabı';

ALTER TABLE `hesaplar`
  ADD COLUMN IF NOT EXISTS `kredi_limiti` DECIMAL(24,8) DEFAULT NULL
    COMMENT 'Kredi kartı: toplam limit',
  ADD COLUMN IF NOT EXISTS `kesim_gunu` TINYINT UNSIGNED DEFAULT NULL
    COMMENT 'Kredi kartı: hesap kesim günü (1-28)',
  ADD COLUMN IF NOT EXISTS `son_odeme_gunu` TINYINT UNSIGNED DEFAULT NULL
    COMMENT 'Kredi kartı: son ödeme günü (1-28)',
  ADD COLUMN IF NOT EXISTS `asgari_oran` DECIMAL(5,2) NOT NULL DEFAULT 20.00
    COMMENT 'Kredi kartı: asgari ödeme yüzdesi';

-- --- hesap_hareketleri: taksitli alışveriş ve ekstre ödemesi ---
ALTER TABLE `hesap_hareketleri`
  ADD COLUMN IF NOT EXISTS `taksit_grup` CHAR(16) DEFAULT NULL
    COMMENT 'Aynı alışverişin taksitlerini bağlar (tek çekimde NULL)',
  ADD COLUMN IF NOT EXISTS `taksit_no` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Kaçıncı taksit',
  ADD COLUMN IF NOT EXISTS `taksit_adet` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Toplam taksit sayısı',
  ADD COLUMN IF NOT EXISTS `ekstre_odeme` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = kredi kartı ekstre ödemesi';

ALTER TABLE `hesap_hareketleri`
  ADD INDEX IF NOT EXISTS `idx_hh_taksit` (`user_id`, `taksit_grup`);

-- --- varliklar: komisyon (alış-satış makası) ve stopaj (kâr vergisi) ---
--
--  KOMİSYON: sisteme girdiğiniz güncel fiyat REFERANS fiyattır. Bugün
--  bozdurursanız alıcı bu oranın altında bir fiyat verir (gram altın
--  6.000 TL, komisyon %3 → kuyumcu 5.820 TL'ye alır). Alışlarınızı zaten
--  ödediğiniz gerçek fiyattan girdiğiniz için komisyon MALİYETE eklenmez;
--  yalnızca bugünkü değeri düşürür.
--
--  STOPAJ: yalnızca KÂR üzerinden kesilir, ana parayı etkilemez.
--  Zarardaysanız hesaplanmaz. 0 = kesinti yok.
ALTER TABLE `varliklar`
  ADD COLUMN IF NOT EXISTS `komisyon_oran` DECIMAL(6,3) NOT NULL DEFAULT 0
    COMMENT 'Satışta düşülen komisyon/makas % (0 = yok)',
  ADD COLUMN IF NOT EXISTS `stopaj_oran` DECIMAL(6,3) NOT NULL DEFAULT 0
    COMMENT 'Kâr üzerinden kesilen stopaj % (0 = yok)';

-- --- harcama_kategorileri: yatırım kategorisi ---
--
--  Bir GİDER kategorisini "yatırım" olarak işaretler. Kayıt hesaptan yine
--  düşer (para gerçekten çıkmıştır) ama ANALİZLERDE GİDER SAYILMAZ; ayrı bir
--  "Yatırım" kalemi olarak gösterilir. Yatırıma ayrılan para harcanmamış,
--  yalnızca yer değiştirmiştir (hesaptan portföye).
ALTER TABLE `harcama_kategorileri`
  ADD COLUMN IF NOT EXISTS `yatirim` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = yatirim kategorisi: analizlerde gider sayilmaz, ayri gosterilir';

-- --- harcama_kategorileri: düzeltme / eşitleme kategorisi ---
--
--  Kasada veya hesapta açık ya da fazla çıktığında, bu kategoriden gelir
--  veya gider ekleyerek bakiyeyi GERÇEK tutara eşitlersiniz. Kayıt bakiyeye
--  tam olarak yansır ama ANALİZLERDE GELİR/GİDER SAYILMAZ — sayım farkı ne
--  kazançtır ne harcama. Hem gelir hem gider kategorilerinde kullanılabilir.
ALTER TABLE `harcama_kategorileri`
  ADD COLUMN IF NOT EXISTS `duzeltme` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = duzeltme/esitleme kategorisi: analizlerde gelir/gider sayilmaz';

-- --- varliklar: pasife alma (arşiv) ve varlığa özel bayatlık eşikleri ---
--
--  AKTIF: 0 yapılan varlık ARTIK TAKİP EDİLMİYOR demektir. Varlıklar
--  listesinde, fiyat güncelleme ekranında ve yeni alış/satış seçiminde
--  görünmez; buna karşılık geçmiş işlemleri, gerçekleşen kâr/zararı ve
--  fiyat geçmişi silinmez — geçmişe dönük tüm rapor ve analizlere katkı
--  vermeye devam eder. Yalnızca elinizde kalmamış (miktarı 0) varlıklar
--  pasife alınabilir; bu kural PHP tarafında denetlenir.
--
--  UYARI_GUN / KRITIK_GUN: "fiyat kaç gün güncellenmezse uyarı/kritik"
--  eşiğinin VARLIĞA ÖZEL karşılığı. NULL = Veriler & Ayarlar'daki genel
--  eşik kullanılır.
ALTER TABLE `varliklar`
  ADD COLUMN IF NOT EXISTS `aktif` TINYINT(1) NOT NULL DEFAULT 1
    COMMENT '0 = pasif/arsiv: listelerde gorunmez ama gecmis veriler korunur',
  ADD COLUMN IF NOT EXISTS `uyari_gun` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Varliga ozel uyari esigi (gun). NULL = genel ayar kullanilir',
  ADD COLUMN IF NOT EXISTS `kritik_gun` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Varliga ozel kritik esik (gun). NULL = genel ayar kullanilir';

-- =====================================================================
--  KURULUM TAMAM
--  Kontrol için: SHOW TABLES;  →  13 tablo görmelisiniz.
--  Ardından register.php üzerinden ilk hesabınızı oluşturun.
-- =====================================================================
