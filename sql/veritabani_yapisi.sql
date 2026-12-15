-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Dec 15, 2026 at 09:54 PM
-- Server version: 11.4.13-MariaDB
-- PHP Version: 8.4.28

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `db_varlik`
--

-- --------------------------------------------------------

--
-- Table structure for table `account_attempts`
--

CREATE TABLE `account_attempts` (
  `id` int(10) UNSIGNED NOT NULL,
  `identifier` varchar(150) NOT NULL COMMENT 'Denenen kullanici adi / e-posta (kucuk harf)',
  `attempt_count` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `first_attempt` datetime NOT NULL,
  `last_attempt` datetime NOT NULL,
  `blocked_until` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_log`
--

CREATE TABLE `admin_log` (
  `id` int(10) UNSIGNED NOT NULL,
  `admin_id` int(10) UNSIGNED NOT NULL,
  `admin_username` varchar(50) NOT NULL,
  `action` varchar(40) NOT NULL COMMENT 'ban / unban / delete / grant_admin / revoke_admin',
  `target_id` int(10) UNSIGNED DEFAULT NULL,
  `target_username` varchar(50) DEFAULT NULL,
  `detail` varchar(255) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `enflasyon`
--

CREATE TABLE `enflasyon` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `para_birimi_id` int(10) UNSIGNED NOT NULL,
  `yil` smallint(5) UNSIGNED NOT NULL,
  `ay` tinyint(3) UNSIGNED NOT NULL COMMENT '1-12',
  `oran` decimal(8,4) NOT NULL COMMENT 'Aylık enflasyon %',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fiyat_gecmisi`
--

CREATE TABLE `fiyat_gecmisi` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `varlik_id` int(10) UNSIGNED DEFAULT NULL,
  `para_birimi_id` int(10) UNSIGNED DEFAULT NULL,
  `fiyat` decimal(24,8) NOT NULL,
  `tarih` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `guvenlik_engelleri`
--

CREATE TABLE `guvenlik_engelleri` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED DEFAULT NULL,
  `ip_adresi` varchar(45) DEFAULT NULL,
  `sebep` varchar(255) DEFAULT NULL,
  `bitis` datetime NOT NULL COMMENT 'Engelin kalkacağı an',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `guvenlik_gunlugu`
--

CREATE TABLE `guvenlik_gunlugu` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `olay_turu` varchar(40) NOT NULL,
  `user_id` int(10) UNSIGNED DEFAULT NULL,
  `ip_adresi` varchar(45) DEFAULT NULL,
  `tarayici` varchar(255) DEFAULT NULL,
  `aciklama` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `harcama_kategorileri`
--

CREATE TABLE `harcama_kategorileri` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `ad` varchar(255) NOT NULL COMMENT 'ŞİFRELİ',
  `tip` enum('gider','gelir') NOT NULL DEFAULT 'gider',
  `ikon` varchar(8) DEFAULT NULL COMMENT 'Emoji: ? ? ? ...',
  `renk` varchar(7) NOT NULL DEFAULT '#0E9384',
  `sira` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `ad_bi` char(64) DEFAULT NULL COMMENT 'Adın kör indeksi',
  `yatirim` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = yatirim kategorisi: analizlerde gider sayilmaz, ayri gosterilir',
  `duzeltme` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = duzeltme/esitleme kategorisi: analizlerde gelir/gider sayilmaz'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `hesaplar`
--

CREATE TABLE `hesaplar` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `ad` varchar(255) NOT NULL COMMENT 'ŞİFRELİ — arama/UNIQUE ad_bi üzerinden',
  `tip` enum('banka','nakit','kredi_karti') NOT NULL DEFAULT 'banka' COMMENT 'kredi_karti: bakiyesi negatif olan borç hesabı',
  `para_birimi_id` int(10) UNSIGNED NOT NULL,
  `acilis_bakiye` decimal(24,8) NOT NULL DEFAULT 0.00000000 COMMENT 'Takibe başlarkenki bakiye',
  `renk` varchar(7) DEFAULT NULL,
  `sira` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `notlar` varchar(600) DEFAULT NULL COMMENT 'ŞİFRELİ',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `kredi_limiti` decimal(24,8) DEFAULT NULL COMMENT 'Kredi kartı: toplam limit',
  `kesim_gunu` tinyint(3) UNSIGNED DEFAULT NULL COMMENT 'Kredi kartı: hesap kesim günü (1-28)',
  `son_odeme_gunu` tinyint(3) UNSIGNED DEFAULT NULL COMMENT 'Kredi kartı: son ödeme günü (1-28)',
  `asgari_oran` decimal(5,2) NOT NULL DEFAULT 20.00 COMMENT 'Kredi kartı: asgari ödeme yüzdesi',
  `ad_bi` char(64) DEFAULT NULL COMMENT 'Adın kör indeksi'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `hesap_hareketleri`
--

CREATE TABLE `hesap_hareketleri` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `hesap_id` int(10) UNSIGNED NOT NULL,
  `tip` enum('gelir','gider','transfer') NOT NULL,
  `kategori_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Transferde boş',
  `tutar` decimal(24,8) NOT NULL,
  `karsi_hesap_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Transferde hedef hesap',
  `karsi_tutar` decimal(24,8) DEFAULT NULL COMMENT 'Farklı birime transferde hedefe geçen tutar',
  `tarih` date NOT NULL,
  `aciklama` varchar(600) DEFAULT NULL COMMENT 'ŞİFRELİ',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `taksit_grup` char(16) DEFAULT NULL COMMENT 'Aynı alışverişin taksitlerini bağlar (tek çekimde NULL)',
  `taksit_no` smallint(5) UNSIGNED DEFAULT NULL COMMENT 'Kaçıncı taksit',
  `taksit_adet` smallint(5) UNSIGNED DEFAULT NULL COMMENT 'Toplam taksit sayısı',
  `ekstre_odeme` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = kredi kartı ekstre ödemesi'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `kullanici_ayarlari`
--

CREATE TABLE `kullanici_ayarlari` (
  `user_id` int(10) UNSIGNED NOT NULL,
  `ana_para_birimi_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Kullanıcının ana (raporlama) para birimi',
  `ref_altin_varlik_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Altın bazlı kıyas için referans varlık (örn. Gram Altın)',
  `ref_usd_birim_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Dolar bazlı kıyas için referans para birimi',
  `uyari_gun` smallint(5) UNSIGNED NOT NULL DEFAULT 7 COMMENT 'Fiyat bu kadar gün güncellenmezse uyarı',
  `kritik_gun` smallint(5) UNSIGNED NOT NULL DEFAULT 30 COMMENT 'Fiyat bu kadar gün güncellenmezse kritik uyarı',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `login_attempts`
--

CREATE TABLE `login_attempts` (
  `id` int(10) UNSIGNED NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `username_attempted` varchar(400) DEFAULT NULL COMMENT 'ŞİFRELİ — denenen kullanıcı adı',
  `attempt_count` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `first_attempt` datetime NOT NULL,
  `last_attempt` datetime NOT NULL,
  `blocked_until` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `para_birimleri`
--

CREATE TABLE `para_birimleri` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `kod` varchar(10) NOT NULL COMMENT 'TRY, USD, EUR, GBP...',
  `ad` varchar(60) NOT NULL,
  `sembol` varchar(8) DEFAULT NULL COMMENT '₺, $, €...',
  `kur` decimal(24,8) NOT NULL DEFAULT 1.00000000 COMMENT '1 birim = X ana para birimi',
  `kur_guncelleme` datetime DEFAULT NULL COMMENT 'Kurun son elle güncellenme zamanı',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `pin_attempts`
--

CREATE TABLE `pin_attempts` (
  `id` int(10) UNSIGNED NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempt_count` int(10) UNSIGNED NOT NULL DEFAULT 1,
  `first_attempt` datetime NOT NULL,
  `last_attempt` datetime NOT NULL,
  `blocked_until` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `referans_kodlari`
--

CREATE TABLE `referans_kodlari` (
  `id` int(10) UNSIGNED NOT NULL,
  `kod` char(8) NOT NULL COMMENT '8 haneli, rakam+harf karışık',
  `olusturan_user_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Kodu üreten admin',
  `aciklama` varchar(150) DEFAULT NULL COMMENT 'Kimin için üretildi (not)',
  `durum` enum('aktif','kullanildi','iptal') NOT NULL DEFAULT 'aktif',
  `kullanim_limiti` smallint(5) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Kaç kez kullanılabilir',
  `kullanim_sayisi` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `son_gecerlilik` date DEFAULT NULL COMMENT 'NULL = süresiz',
  `kullanan_user_id` int(10) UNSIGNED DEFAULT NULL,
  `kullanim_tarihi` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL,
  `username` varchar(255) NOT NULL COMMENT 'ŞİFRELİ — arama username_bi üzerinden',
  `email` varchar(255) NOT NULL COMMENT 'ŞİFRELİ — arama email_bi üzerinden',
  `password` varchar(255) NOT NULL,
  `full_name` varchar(255) NOT NULL COMMENT 'ŞİFRELİ',
  `profile_photo` varchar(255) DEFAULT NULL,
  `role` enum('user','admin') NOT NULL DEFAULT 'user',
  `status` enum('active','inactive','banned') NOT NULL DEFAULT 'active',
  `last_login_log` text DEFAULT NULL COMMENT 'Son 30 girişin IP/tarayici/cihaz/tarih kaydi (JSON string)',
  `remember_token` varchar(255) DEFAULT NULL COMMENT 'Cihaz güven token (selector:hash) - PIN ile hizli giris icin',
  `pin_code` varchar(255) DEFAULT NULL COMMENT '6 haneli hizli giris PIN kodu (hash''lenmis)',
  `pin_enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'PIN ile hizli giris aktif mi',
  `profile_update_log` text DEFAULT NULL COMMENT 'Son 30 profil guncelleme kaydi (JSON string)',
  `email_verified_at` datetime DEFAULT NULL,
  `updated_log` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `authority` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 = admin paneline erişebilir; 0/diğer = erişemez',
  `onay_durumu` enum('onayli','bekliyor','reddedildi') NOT NULL DEFAULT 'onayli' COMMENT 'Referans kodsuz kayıtlar admin onayına düşer',
  `referans_kodu` varchar(8) DEFAULT NULL,
  `username_bi` char(64) DEFAULT NULL,
  `email_bi` char(64) DEFAULT NULL,
  `satir_imza` char(64) DEFAULT NULL,
  `yetki` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = admin paneline girebilir, diğer tüm değerler = giremez',
  `avatar_file` varchar(120) DEFAULT NULL COMMENT 'storage/avatars altındaki şifreli dosyanin rastgele adi',
  `avatar_mime` varchar(32) DEFAULT NULL COMMENT 'Cozuldugunde gonderilecek MIME tipi (image/jpeg vb.)',
  `avatar_key_pw` varchar(512) DEFAULT NULL COMMENT 'Ana parola ile sarmalanmis dosya sifreleme anahtari',
  `avatar_key_pin` varchar(512) DEFAULT NULL COMMENT 'PIN ile sarmalanmis dosya sifreleme anahtari',
  `avatar_updated_at` datetime DEFAULT NULL,
  `banned_at` datetime DEFAULT NULL COMMENT 'Hesabin engellendigi an (status = banned ile birlikte)',
  `ban_reason` varchar(255) DEFAULT NULL COMMENT 'Yoneticinin girdigi engelleme gerekcesi',
  `banned_by` int(10) UNSIGNED DEFAULT NULL COMMENT 'Engelleme islemini yapan yonetici kullanici id',
  `avatar_key_dev` varchar(512) DEFAULT NULL COMMENT 'Cihaz guven tokeni ile sarmalanmis dosya sifreleme anahtari (PIN ekraninda foto icin)',
  `active_session` varchar(64) DEFAULT NULL COMMENT 'Tek cihazda oturum: hesabin su anki gecerli oturum jetonu'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `varliklar`
--

CREATE TABLE `varliklar` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `tur_id` int(10) UNSIGNED NOT NULL,
  `ad` varchar(255) NOT NULL COMMENT 'ŞİFRELİ',
  `kod` varchar(16) NOT NULL COMMENT 'İkon/rozet kodu: BTC, XAU, TUPRS...',
  `renk` varchar(7) DEFAULT NULL COMMENT 'Rozet ve grafik rengi (boşsa otomatik)',
  `para_birimi_id` int(10) UNSIGNED NOT NULL COMMENT 'Fiyatın kote edildiği para birimi',
  `bagli_para_birimi_id` int(10) UNSIGNED DEFAULT NULL COMMENT 'Doluysa fiyat = bu birimin kuru (döviz varlığı)',
  `guncel_fiyat` decimal(24,8) NOT NULL DEFAULT 0.00000000 COMMENT 'Birim fiyat (kendi para biriminde, elle güncellenir)',
  `fiyat_guncelleme` datetime DEFAULT NULL COMMENT 'Fiyatın son elle güncellenme zamanı',
  `notlar` varchar(600) DEFAULT NULL COMMENT 'ŞİFRELİ',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `komisyon_oran` decimal(6,3) NOT NULL DEFAULT 0.000 COMMENT 'Satışta düşülen komisyon/makas % (0 = yok)',
  `stopaj_oran` decimal(6,3) NOT NULL DEFAULT 0.000 COMMENT 'Kâr üzerinden kesilen stopaj % (0 = yok)',
  `ad_bi` char(64) DEFAULT NULL COMMENT 'Adın kör indeksi',
  `aktif` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = pasif/arsiv: listelerde gorunmez ama gecmis veriler korunur',
  `uyari_gun` smallint(5) UNSIGNED DEFAULT NULL COMMENT 'Varliga ozel uyari esigi (gun). NULL = genel ayar kullanilir',
  `kritik_gun` smallint(5) UNSIGNED DEFAULT NULL COMMENT 'Varliga ozel kritik esik (gun). NULL = genel ayar kullanilir'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `varlik_islemleri`
--

CREATE TABLE `varlik_islemleri` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `varlik_id` int(10) UNSIGNED NOT NULL,
  `tip` enum('alis','satis') NOT NULL,
  `miktar` decimal(24,8) NOT NULL,
  `birim_fiyat` decimal(24,8) NOT NULL COMMENT 'Varlığın kendi para biriminde',
  `tarih` date NOT NULL,
  `karsilik_ana` decimal(24,8) DEFAULT NULL COMMENT 'İşlem tutarının o günkü ana birim karşılığı',
  `karsilik_usd` decimal(24,8) DEFAULT NULL COMMENT 'İşlem tutarının o günkü USD karşılığı',
  `karsilik_altin` decimal(24,8) DEFAULT NULL COMMENT 'İşlem tutarının o günkü gram altın karşılığı',
  `notlar` varchar(600) DEFAULT NULL COMMENT 'ŞİFRELİ',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `varlik_turleri`
--

CREATE TABLE `varlik_turleri` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `ad` varchar(255) NOT NULL COMMENT 'ŞİFRELİ — arama/UNIQUE ad_bi üzerinden',
  `renk` varchar(7) NOT NULL DEFAULT '#0E9384' COMMENT 'Grafiklerde kullanılacak renk',
  `hedef_yuzde` decimal(5,2) DEFAULT NULL COMMENT 'Hedef portföy payı % (opsiyonel)',
  `sira` smallint(5) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `ad_bi` char(64) DEFAULT NULL COMMENT 'Adın kör indeksi'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

-- --------------------------------------------------------

--
-- Table structure for table `yedek_islem_karsilik_20260814`
--

CREATE TABLE `yedek_islem_karsilik_20260814` (
  `id` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `karsilik_ana` decimal(24,8) DEFAULT NULL COMMENT 'İşlem tutarının o günkü ana birim karşılığı',
  `karsilik_usd` decimal(24,8) DEFAULT NULL COMMENT 'İşlem tutarının o günkü USD karşılığı',
  `karsilik_altin` decimal(24,8) DEFAULT NULL COMMENT 'İşlem tutarının o günkü gram altın karşılığı'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_turkish_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `account_attempts`
--
ALTER TABLE `account_attempts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_identifier` (`identifier`),
  ADD KEY `idx_blocked` (`blocked_until`);

--
-- Indexes for table `admin_log`
--
ALTER TABLE `admin_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin` (`admin_id`,`created_at`),
  ADD KEY `idx_target` (`target_id`);

--
-- Indexes for table `enflasyon`
--
ALTER TABLE `enflasyon`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_enf` (`user_id`,`para_birimi_id`,`yil`,`ay`),
  ADD KEY `fk_enf_birim` (`para_birimi_id`);

--
-- Indexes for table `fiyat_gecmisi`
--
ALTER TABLE `fiyat_gecmisi`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_fg_varlik` (`user_id`,`varlik_id`,`tarih`),
  ADD KEY `idx_fg_birim` (`user_id`,`para_birimi_id`,`tarih`),
  ADD KEY `fk_fg_varlik` (`varlik_id`),
  ADD KEY `fk_fg_birim` (`para_birimi_id`);

--
-- Indexes for table `guvenlik_engelleri`
--
ALTER TABLE `guvenlik_engelleri`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_ge_ip` (`ip_adresi`,`bitis`),
  ADD KEY `idx_ge_user` (`user_id`,`bitis`);

--
-- Indexes for table `guvenlik_gunlugu`
--
ALTER TABLE `guvenlik_gunlugu`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_gg_tur` (`olay_turu`,`created_at`),
  ADD KEY `idx_gg_user` (`user_id`);

--
-- Indexes for table `harcama_kategorileri`
--
ALTER TABLE `harcama_kategorileri`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_kat_bi` (`user_id`,`tip`,`ad_bi`),
  ADD KEY `idx_hkat_user` (`user_id`);

--
-- Indexes for table `hesaplar`
--
ALTER TABLE `hesaplar`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_hesap_bi` (`user_id`,`ad_bi`),
  ADD KEY `fk_hesap_birim` (`para_birimi_id`),
  ADD KEY `idx_hesap_user` (`user_id`);

--
-- Indexes for table `hesap_hareketleri`
--
ALTER TABLE `hesap_hareketleri`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_hh_hesap` (`user_id`,`hesap_id`,`tarih`),
  ADD KEY `idx_hh_tarih` (`user_id`,`tarih`),
  ADD KEY `idx_hh_kat` (`user_id`,`kategori_id`),
  ADD KEY `idx_hh_karsi` (`user_id`,`karsi_hesap_id`),
  ADD KEY `fk_hh_hesap` (`hesap_id`),
  ADD KEY `fk_hh_kat` (`kategori_id`),
  ADD KEY `fk_hh_karsi` (`karsi_hesap_id`),
  ADD KEY `idx_hh_taksit` (`user_id`,`taksit_grup`);

--
-- Indexes for table `kullanici_ayarlari`
--
ALTER TABLE `kullanici_ayarlari`
  ADD PRIMARY KEY (`user_id`);

--
-- Indexes for table `login_attempts`
--
ALTER TABLE `login_attempts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_ip` (`ip_address`);

--
-- Indexes for table `para_birimleri`
--
ALTER TABLE `para_birimleri`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_kod` (`user_id`,`kod`);

--
-- Indexes for table `pin_attempts`
--
ALTER TABLE `pin_attempts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_ip` (`ip_address`);

--
-- Indexes for table `referans_kodlari`
--
ALTER TABLE `referans_kodlari`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_kod` (`kod`),
  ADD KEY `idx_durum` (`durum`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_username_bi` (`username_bi`),
  ADD UNIQUE KEY `uq_email_bi` (`email_bi`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_authority` (`authority`),
  ADD KEY `idx_onay` (`onay_durumu`),
  ADD KEY `idx_yetki` (`yetki`);

--
-- Indexes for table `varliklar`
--
ALTER TABLE `varliklar`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_varlik_user` (`user_id`),
  ADD KEY `fk_varlik_tur` (`tur_id`),
  ADD KEY `fk_varlik_birim` (`para_birimi_id`);

--
-- Indexes for table `varlik_islemleri`
--
ALTER TABLE `varlik_islemleri`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_islem_user_varlik` (`user_id`,`varlik_id`,`tarih`),
  ADD KEY `fk_islem_varlik` (`varlik_id`);

--
-- Indexes for table `varlik_turleri`
--
ALTER TABLE `varlik_turleri`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_user_tur_bi` (`user_id`,`ad_bi`),
  ADD KEY `idx_tur_user` (`user_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `account_attempts`
--
ALTER TABLE `account_attempts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_log`
--
ALTER TABLE `admin_log`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `enflasyon`
--
ALTER TABLE `enflasyon`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fiyat_gecmisi`
--
ALTER TABLE `fiyat_gecmisi`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `guvenlik_engelleri`
--
ALTER TABLE `guvenlik_engelleri`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `guvenlik_gunlugu`
--
ALTER TABLE `guvenlik_gunlugu`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `harcama_kategorileri`
--
ALTER TABLE `harcama_kategorileri`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `hesaplar`
--
ALTER TABLE `hesaplar`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `hesap_hareketleri`
--
ALTER TABLE `hesap_hareketleri`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `login_attempts`
--
ALTER TABLE `login_attempts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `para_birimleri`
--
ALTER TABLE `para_birimleri`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `pin_attempts`
--
ALTER TABLE `pin_attempts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `referans_kodlari`
--
ALTER TABLE `referans_kodlari`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `varliklar`
--
ALTER TABLE `varliklar`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `varlik_islemleri`
--
ALTER TABLE `varlik_islemleri`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `varlik_turleri`
--
ALTER TABLE `varlik_turleri`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `enflasyon`
--
ALTER TABLE `enflasyon`
  ADD CONSTRAINT `fk_enf_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_enf_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `fiyat_gecmisi`
--
ALTER TABLE `fiyat_gecmisi`
  ADD CONSTRAINT `fk_fg_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_fg_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_fg_varlik` FOREIGN KEY (`varlik_id`) REFERENCES `varliklar` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `harcama_kategorileri`
--
ALTER TABLE `harcama_kategorileri`
  ADD CONSTRAINT `fk_hkat_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `hesaplar`
--
ALTER TABLE `hesaplar`
  ADD CONSTRAINT `fk_hesap_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri` (`id`),
  ADD CONSTRAINT `fk_hesap_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `hesap_hareketleri`
--
ALTER TABLE `hesap_hareketleri`
  ADD CONSTRAINT `fk_hh_hesap` FOREIGN KEY (`hesap_id`) REFERENCES `hesaplar` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_hh_karsi` FOREIGN KEY (`karsi_hesap_id`) REFERENCES `hesaplar` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_hh_kat` FOREIGN KEY (`kategori_id`) REFERENCES `harcama_kategorileri` (`id`),
  ADD CONSTRAINT `fk_hh_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `kullanici_ayarlari`
--
ALTER TABLE `kullanici_ayarlari`
  ADD CONSTRAINT `fk_ayar_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `para_birimleri`
--
ALTER TABLE `para_birimleri`
  ADD CONSTRAINT `fk_birim_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `varliklar`
--
ALTER TABLE `varliklar`
  ADD CONSTRAINT `fk_varlik_birim` FOREIGN KEY (`para_birimi_id`) REFERENCES `para_birimleri` (`id`),
  ADD CONSTRAINT `fk_varlik_tur` FOREIGN KEY (`tur_id`) REFERENCES `varlik_turleri` (`id`),
  ADD CONSTRAINT `fk_varlik_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `varlik_islemleri`
--
ALTER TABLE `varlik_islemleri`
  ADD CONSTRAINT `fk_islem_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_islem_varlik` FOREIGN KEY (`varlik_id`) REFERENCES `varliklar` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `varlik_turleri`
--
ALTER TABLE `varlik_turleri`
  ADD CONSTRAINT `fk_tur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
