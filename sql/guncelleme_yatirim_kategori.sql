-- =====================================================================
--  VARLIK DEFTERİ — "YATIRIM KATEGORİSİ" GÜNCELLEMESİ
--
--  NE YAPAR?
--   harcama_kategorileri.yatirim → Bir GİDER kategorisini "yatırım" olarak
--   işaretler. Bu kategoriye yazdığınız kayıtlar hesabınızdan yine düşer
--   (para gerçekten çıkmıştır), ancak ANALİZLERDE GİDER SAYILMAZ; ayrı bir
--   "Yatırım" kalemi olarak gösterilir.
--
--   Neden? Çünkü yatırıma ayrılan para harcanmış değildir, yalnızca yer
--   değiştirmiştir (banka hesabından portföye). Gider grafiklerinde
--   "Yatırım İşlemi" kaleminin market/kira gibi kalemlerle yan yana durması
--   hem dağılımı hem de "bu ay ne kadar harcadım" sorusunun cevabını bozar.
--
--   Etkilediği yerler: Bütçe > Analiz (kartlar, gider pastası, aylık trend),
--   Ana Sayfa "bu ay" özeti ve Rapor sayfası. Hesap bakiyeleri, hareket
--   listeleri ve kredi kartı hesapları DEĞİŞMEZ — para çıkışı aynen işlenir.
--
--  KULLANIM
--    phpMyAdmin > db_varlik veritabanını seç > SQL sekmesi >
--    bu dosyanın tamamını yapıştır > Git
--
--  GÜVENLİDİR: Var olan hiçbir veriyi silmez veya değiştirmez; yalnızca
--  eksik sütunu ekler. İstediğiniz kadar tekrar çalıştırabilirsiniz.
--  (Çalıştırılmazsa sistem eskisi gibi çalışır; özellik sessizce pasif kalır.)
-- =====================================================================

USE `db_varlik`;

ALTER TABLE `harcama_kategorileri`
  ADD COLUMN IF NOT EXISTS `yatirim` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = yatirim kategorisi: analizlerde gider sayilmaz, ayri gosterilir';

-- Kontrol:
-- SHOW COLUMNS FROM `harcama_kategorileri` LIKE 'yatirim';
