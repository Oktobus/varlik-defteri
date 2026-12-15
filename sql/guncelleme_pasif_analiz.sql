-- =====================================================================
--  VARLIK DEFTERİ — "PASİF VARLIK + VARLIK BAZLI UYARI EŞİĞİ" GÜNCELLEMESİ
--
--  NE YAPAR?
--   1) varliklar.aktif       → Varlığı SİLMEDEN "arşive" almayı sağlar.
--      0 = pasif: varlık; Varlıklar listesinde, fiyat güncelleme ekranında
--      ve yeni alış/satış seçiminde GÖRÜNMEZ. Buna karşılık tüm geçmiş
--      işlemleri, gerçekleşen kâr/zararı ve fiyat geçmişi OLDUĞU GİBİ
--      korunur; geçmişe dönük tüm rapor ve analizlere katkı vermeye
--      devam eder. (Yalnızca elinizde kalmamış — miktarı 0 olan —
--      varlıklar pasife alınabilir; bu kural PHP tarafında denetlenir.)
--
--   2) varliklar.uyari_gun / varliklar.kritik_gun
--      → "Fiyat kaç gün güncellenmezse uyarı/kritik sayılsın" eşiğinin
--      VARLIĞA ÖZEL karşılığı. Boş (NULL) bırakılırsa, o varlık için
--      Veriler & Ayarlar sekmesindeki GENEL eşikler kullanılır.
--      Örn. nadiren fiyatı değişen bir varlığa 30 gün uyarı / 180 gün
--      kritik verip, diğerlerini genel ayarda bırakabilirsiniz.
--
--  KULLANIM
--    phpMyAdmin > db_varlik veritabanını seç > SQL sekmesi >
--    bu dosyanın tamamını yapıştır > Git
--
--  GÜVENLİDİR: Var olan hiçbir veriyi silmez veya değiştirmez.
--  İstediğiniz kadar tekrar çalıştırabilirsiniz.
-- =====================================================================

USE `db_varlik`;

ALTER TABLE `varliklar`
  ADD COLUMN IF NOT EXISTS `aktif` TINYINT(1) NOT NULL DEFAULT 1
    COMMENT '0 = pasif/arsiv: listelerde gorunmez ama gecmis veriler korunur',
  ADD COLUMN IF NOT EXISTS `uyari_gun` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Varliga ozel uyari esigi (gun). NULL = genel ayar kullanilir',
  ADD COLUMN IF NOT EXISTS `kritik_gun` SMALLINT UNSIGNED DEFAULT NULL
    COMMENT 'Varliga ozel kritik esik (gun). NULL = genel ayar kullanilir';

-- Kontrol:
-- SHOW COLUMNS FROM `varliklar` LIKE 'aktif';
-- SHOW COLUMNS FROM `varliklar` LIKE 'uyari\_gun';
-- SHOW COLUMNS FROM `varliklar` LIKE 'kritik\_gun';
