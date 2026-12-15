-- =====================================================================
--  VARLIK DEFTERİ — "DÜZELTME / EŞİTLEME KATEGORİSİ" GÜNCELLEMESİ
--
--  NE YAPAR?
--   harcama_kategorileri.duzeltme → Bir kategoriyi "düzeltme / eşitleme"
--   kategorisi yapar. Kasada veya hesapta açık ya da fazla çıktığında,
--   bu kategoriden bir gelir veya gider kaydı ekleyerek sistemdeki bakiyeyi
--   GERÇEK tutara eşitlersiniz.
--
--   Bu kayıtlar bakiyeye TAM OLARAK yansır (zaten amacı budur), ancak
--   ANALİZLERDE GELİR VEYA GİDER SAYILMAZ: gelir/gider toplamlarına,
--   kategori pastalarına, aylık gelir-gider çubuklarına ve rapordaki nakit
--   akışına girmez. Ayrı bir "Düzeltme" kalemi olarak gösterilir.
--
--   Neden? Çünkü 40 TL'lik bir kasa farkı ne kazanç ne harcamadır; sadece
--   sayım farkıdır. Gelir/gider tablolarına karışırsa hem "bu ay ne kadar
--   harcadım" sorusunun cevabını hem de kategori dağılımını bozar.
--
--   GELİR ve GİDER kategorilerinin İKİSİNDE de kullanılabilir:
--     • Hesapta eksik çıktı  → düzeltme kategorisinden GELİR ekleyin
--     • Hesapta fazla çıktı  → düzeltme kategorisinden GİDER ekleyin
--
--   Etkilediği yerler: Bütçe > Analiz, Ana Sayfa "bu ay" özeti ve Rapor.
--   Hesap bakiyeleri, hareket listeleri ve kredi kartı hesapları DEĞİŞMEZ.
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
  ADD COLUMN IF NOT EXISTS `duzeltme` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = duzeltme/esitleme kategorisi: analizlerde gelir/gider sayilmaz';

-- Kontrol:
-- SHOW COLUMNS FROM `harcama_kategorileri` LIKE 'duzeltme';
