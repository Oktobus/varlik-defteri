-- =====================================================================
--  VARLIK DEFTERİ — "YATIRIM BOZUMU" (ANAPARA İADESİ) GÜNCELLEMESİ
--
--  SORUN
--   Ay içinde bir fona 10.000 TL yatırıp bozdurunca, hesaba dönen 10.000 TL
--   "gelir" olarak girildiğinde o ay gelir şişiyordu (bunu 2 kez yapınca
--   +20.000 TL "sahte gelir"). Giden taraf zaten "yatırım" sayılıp gider
--   dışında tutuluyordu; dönen taraf ise gelir sayılıyordu.
--
--  ÇÖZÜM
--   Artık "yatırım" bayrağı GELİR kategorilerinde de geçerli. Yatırım işaretli
--   bir gelir kategorisine yazılan kayıt:
--     • hesap bakiyesine GİRER (para gerçekten gelmiştir),
--     • ama analizlerde GELİR SAYILMAZ; "Yatırım" kartında
--       giden / dönen / net olarak ayrı gösterilir.
--
--  BU DOSYA NE YAPAR?
--   1) harcama_kategorileri.yatirim sütunu yoksa ekler (zaten varsa dokunmaz).
--   2) Her kullanıcıya "Yatırım Bozumu / Anapara İadesi" adında, yatırım
--      işaretli bir GELİR kategorisi ekler (yoksa). Yeni kayıtları buraya yazın.
--
--  KULLANIM
--    phpMyAdmin > db_varlik veritabanını seç > SQL sekmesi >
--    bu dosyanın tamamını yapıştır > Git
--
--  GÜVENLİDİR: Var olan hiçbir kaydı silmez veya değiştirmez. İstediğiniz
--  kadar tekrar çalıştırabilirsiniz.
--
--  ÖNEMLİ — GEÇMİŞ KAYITLAR
--   Daha önce bozdurma gelirini başka bir kategoriye (örn. "Yatırım Geliri",
--   "Diğer Gelir") yazdıysanız o kayıtlar hâlâ gelir sayılır. İki yol var:
--     a) Bütçe > Hareketler'de ilgili kaydı "Düzenle" ile açıp kategorisini
--        "Yatırım Bozumu / Anapara İadesi" yapın (kayıt başına), ya da
--     b) O kategori YALNIZCA bozdurma paraları için kullanılıyorsa,
--        Bütçe > Kategoriler'den "Düzenle" ile "yatırım" kutusunu işaretleyin;
--        geçmiş kayıtlar da anında düzelir.
--   Bozdurmadan doğan KÂR gerçek kazançtır; onu normal gelir kategorisine yazın.
-- =====================================================================

USE `db_varlik`;

ALTER TABLE `harcama_kategorileri`
  ADD COLUMN IF NOT EXISTS `yatirim` TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = yatirim kategorisi: gider tipinde harcama, gelir tipinde (bozum) gelir sayilmaz';

INSERT INTO `harcama_kategorileri` (`user_id`, `ad`, `tip`, `ikon`, `renk`, `yatirim`, `sira`)
SELECT u.`id`, 'Yatırım Bozumu / Anapara İadesi', 'gelir', '🔄', '#6D28D9', 1, 50
FROM `users` u
WHERE NOT EXISTS (
    SELECT 1 FROM `harcama_kategorileri` k
    WHERE k.`user_id` = u.`id` AND k.`tip` = 'gelir' AND k.`ad` = 'Yatırım Bozumu / Anapara İadesi'
);

-- Kontrol:
-- SELECT user_id, ad, tip, yatirim FROM harcama_kategorileri WHERE yatirim = 1;
