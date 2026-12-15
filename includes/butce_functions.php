<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Bütçe modülü yardımcı fonksiyonları
 * - Kullanıcı bazlı varsayılan kurulum (Cüzdan hesabı + kapsamlı kategori seti)
 * - Hesap bakiyeleri (açılış + hareketlerden türetilir, asla ayrı saklanmaz)
 * - Dönem aralıkları (bu ay / geçen ay / 3 ay / yıl / tümü)
 * - Kategori ve aylık gelir-gider analizleri (ana para birimine çevrilmiş)
 *
 * Tüm fonksiyonlar "bt_" önekiyle isimlendirilmiştir.
 * portfoy_functions.php'nin YÜKLÜ olmasını gerektirir (pf_* yardımcıları).
 */

/* =========================================================
 *  KULLANICI KURULUMU
 * ========================================================= */

/**
 * Kullanıcının bütçe modülünü ilk açışında "Cüzdan" nakit hesabını ve
 * kapsamlı gider/gelir kategorilerini oluşturur. Tekrar çağrılırsa
 * hiçbir şey yapmaz. pf_ensureSetup'tan SONRA çağrılmalıdır
 * (ana para birimi hazır olmalı).
 */
function bt_ensureSetup(PDO $pdo, int $userId, array $ayarlar): void
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM harcama_kategorileri WHERE user_id = :u');
    $stmt->execute(['u' => $userId]);
    if ((int) $stmt->fetchColumn() > 0) {
        return;
    }

    $anaId = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);

    $pdo->beginTransaction();
    try {
        // Varsayılan nakit hesabı (cüzdan)
        $insH = $pdo->prepare(
            'INSERT INTO hesaplar (user_id, ad, tip, para_birimi_id, acilis_bakiye, renk, sira)
             VALUES (:u, :ad, :tip, :pb, 0, :renk, :s)'
        );
        $insH->execute(['u' => $userId, 'ad' => 'Cüzdan (Nakit)', 'tip' => 'nakit', 'pb' => $anaId, 'renk' => '#158A5A', 's' => 0]);

        // Gider kategorileri — yatırımcının/günlük hayatın ihtiyaç duyacağı geniş set
        $gider = [
            ['Gıda & Market',      '🛒', '#158A5A'],
            ['Restoran & Kafe',    '🍽️', '#E8590C'],
            ['Ulaşım & Yakıt',     '🚌', '#2F6FED'],
            ['Konut & Kira',       '🏠', '#7C3AED'],
            ['Faturalar',          '💡', '#B45309'],
            ['İletişim & İnternet','📱', '#0EA5E9'],
            ['Giyim & Ayakkabı',   '👕', '#DB2777'],
            ['Sağlık & İlaç',      '💊', '#C0293B'],
            ['Eğitim & Kurs',      '📚', '#0E9384'],
            ['Eğlence & Hobi',     '🎮', '#65A30D'],
            ['Abonelikler',        '📺', '#6D28D9'],
            ['Kişisel Bakım',      '💇', '#EC4899'],
            ['Ev Eşyası & Tadilat','🛋️', '#92400E'],
            ['Teknoloji',          '💻', '#334155'],
            ['Evcil Hayvan',       '🐾', '#A16207'],
            ['Hediye & Yardım',    '🎁', '#BE185D'],
            ['Tatil & Seyahat',    '✈️', '#0284C7'],
            ['Sigorta',            '🛡️', '#475569'],
            ['Vergi & Harç',       '🏛️', '#7F1D1D'],
            ['Borç & Kredi Ödemesi','🏦', '#991B1B'],
            ['Çocuk & Aile',       '👶', '#F59E0B'],
            ['Diğer Gider',        '📦', '#64748B'],
        ];
        // Gelir kategorileri
        $gelir = [
            ['Maaş',               '💼', '#158A5A'],
            ['Ek İş & Serbest',    '🧰', '#0E9384'],
            ['Kira Geliri',        '🏢', '#7C3AED'],
            ['Yatırım Geliri',     '📈', '#C99700'],
            ['Faiz & Kâr Payı',    '🏦', '#2F6FED'],
            ['Satış Geliri',       '🏷️', '#E8590C'],
            ['Hediye & İkramiye',  '🎉', '#DB2777'],
            ['İade & Geri Ödeme',  '↩️', '#0EA5E9'],
            ['Diğer Gelir',        '💰', '#64748B'],
            ['Yatırım Bozumu / Anapara İadesi', '🔄', '#6D28D9'],
        ];

        $insK = $pdo->prepare(
            'INSERT INTO harcama_kategorileri (user_id, ad, tip, ikon, renk, sira)
             VALUES (:u, :ad, :tip, :ikon, :renk, :s)'
        );
        foreach ($gider as $i => $k) {
            $insK->execute(['u' => $userId, 'ad' => $k[0], 'tip' => 'gider', 'ikon' => $k[1], 'renk' => $k[2], 's' => $i]);
        }
        foreach ($gelir as $i => $k) {
            $insK->execute(['u' => $userId, 'ad' => $k[0], 'tip' => 'gelir', 'ikon' => $k[1], 'renk' => $k[2], 's' => $i]);
        }
        // "Yatırım Bozumu" gelir kategorisi yatırım bayrağıyla açılır (gelir SAYILMAZ).
        // Sütun henüz yoksa (SQL güncellemesi yapılmamışsa) sessizce atlanır.
        if (bt_yatirimSutunuVar($pdo)) {
            $pdo->prepare("UPDATE harcama_kategorileri SET yatirim = 1 WHERE user_id = :u AND tip = 'gelir' AND ad = :ad")
                ->execute(['u' => $userId, 'ad' => 'Yatırım Bozumu / Anapara İadesi']);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* =========================================================
 *  VERİ OKUMA
 * ========================================================= */

/** id => satır biçiminde tüm hesaplar */
function bt_getHesaplar(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM hesaplar WHERE user_id = :u ORDER BY sira, ad');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['id']] = $r;
    }
    return $out;
}

/** id => satır biçiminde tüm gelir/gider kategorileri */
function bt_getKategoriler(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM harcama_kategorileri WHERE user_id = :u ORDER BY tip, sira, ad');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['id']] = $r;
    }
    return $out;
}

/* =========================================================
 *  YATIRIM KATEGORİLERİ  (giden + geri dönen)
 *
 *  Hem GİDER hem GELİR kategorisi "yatırım" olarak işaretlenebilir (yatirim = 1).
 *
 *   • GİDER tipinde  → "Yatırım": para hesaptan çıkar (portföye gider) ama
 *                      HARCAMA SAYILMAZ.
 *   • GELİR tipinde  → "Yatırım Bozumu": bozdurulan yatırımın/fonun/altının
 *                      hesaba geri dönen anaparası GELİR SAYILMAZ. Çünkü bu
 *                      para kazanılmamıştır, yalnızca portföyden hesaba geri
 *                      yer değiştirmiştir.
 *
 *  Neden iki taraf birden? Aynı ay yatırım yapıp bozdurursanız (ve bunu
 *  tekrarlarsanız) yalnızca giden tarafı ayırmak geliri şişirir: 10 bin TL'lik
 *  fonu bozdurup "gelir" yazmak, ay içinde sanki 10 bin TL daha kazanmışsınız
 *  gibi görünür. İki yön de bayraklıysa yatırım akışı "giden / geri dönen /
 *  net" olarak ayrı gösterilir; gelir ve gider yalnızca gerçek kazanç ve
 *  harcamayı yansıtır.
 *
 *  (Bozdurmadan doğan KÂR gerçek bir kazançtır: onu ayrıca "Yatırım Geliri"
 *  gibi normal bir gelir kategorisine yazın; portföy sayfasındaki gerçekleşen
 *  K/Z de bunu zaten gösterir.)
 *
 *  Hesap bakiyeleri, hareket listeleri ve kredi kartı mantığı DEĞİŞMEZ.
 * ========================================================= */

/**
 * `harcama_kategorileri` tablosunda `yatirim` sütunu var mı?
 * SQL güncellemesi (sql/guncelleme_yatirim_kategori.sql) henüz
 * çalıştırılmamışsa özellik sessizce pasif kalır, sistem eskisi gibi çalışır.
 */
function bt_yatirimSutunuVar(PDO $pdo): bool
{
    static $var = null;
    if ($var === null) {
        try {
            $st = $pdo->query("SHOW COLUMNS FROM harcama_kategorileri LIKE 'yatirim'");
            $var = (bool) $st->fetch();
        } catch (Throwable $e) {
            $var = false;
        }
    }
    return $var;
}

/** Bir kategori satırı yatırım kategorisi mi? */
function bt_katYatirimMi(?array $kat): bool
{
    return $kat !== null && !empty($kat['yatirim']) && empty($kat['duzeltme']);
}

/** Yatırım işaretli bir GELİR kategorisi mi? (bozdurma / anapara iadesi) */
function bt_katYatirimGeriMi(?array $kat): bool
{
    return bt_katYatirimMi($kat) && ($kat['tip'] ?? '') === 'gelir';
}

/* =========================================================
 *  DÜZELTME / EŞİTLEME KATEGORİLERİ
 *
 *  Kasada veya hesapta açık ya da fazla çıktığında, bu kategoriden bir
 *  gelir veya gider kaydı ekleyerek sistemdeki bakiyeyi GERÇEK tutara
 *  eşitlersiniz. Kayıt bakiyeye tam olarak yansır (amacı budur) ama
 *  ANALİZLERDE GELİR/GİDER SAYILMAZ: sayım farkı ne kazançtır ne harcama.
 *
 *  Yatırımdan farkı: düzeltme HEM gelir HEM gider kategorisi olabilir.
 *    • Hesapta eksik çıktı → düzeltme kategorisinden GELİR
 *    • Hesapta fazla çıktı → düzeltme kategorisinden GİDER
 * ========================================================= */

/** `harcama_kategorileri` tablosunda `duzeltme` sütunu var mı? */
function bt_duzeltmeSutunuVar(PDO $pdo): bool
{
    static $var = null;
    if ($var === null) {
        try {
            $st = $pdo->query("SHOW COLUMNS FROM harcama_kategorileri LIKE 'duzeltme'");
            $var = (bool) $st->fetch();
        } catch (Throwable $e) {
            $var = false;
        }
    }
    return $var;
}

/** Bir kategori satırı düzeltme/eşitleme kategorisi mi? */
function bt_katDuzeltmeMi(?array $kat): bool
{
    return $kat !== null && !empty($kat['duzeltme']);
}

/**
 * Düzeltme kategorilerinin id listesi: [kategoriId => true]
 * Sütun yoksa veya işaretli kategori yoksa boş dizi döner.
 */
function bt_duzeltmeKatIdleri(PDO $pdo, int $userId): array
{
    static $onbellek = [];
    if (isset($onbellek[$userId])) {
        return $onbellek[$userId];
    }
    $out = [];
    if (bt_duzeltmeSutunuVar($pdo)) {
        $st = $pdo->prepare('SELECT id FROM harcama_kategorileri WHERE user_id = :u AND duzeltme = 1');
        $st->execute(['u' => $userId]);
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['id']] = true;
        }
    }
    return $onbellek[$userId] = $out;
}

/**
 * Bir hareket satırının analizlerdeki sınıfı:
 *   'gelir' | 'gider' | 'yatirim' | 'yatirimGeri' | 'duzeltme'
 *   yatirim      = yatırım işaretli GİDER kategorisi (portföye giden para)
 *   yatirimGeri  = yatırım işaretli GELİR kategorisi (bozdurulup dönen para)
 * Düzeltme her zaman önceliklidir (gelir de olabilir, gider de).
 */
function bt_analizSinifi(string $tip, ?int $kategoriId, array $yatirimKat, array $duzeltmeKat): string
{
    $kid = $kategoriId ?? 0;
    if (isset($duzeltmeKat[$kid])) return 'duzeltme';
    if (isset($yatirimKat[$kid])) {
        if ($tip === 'gider') return 'yatirim';
        if ($tip === 'gelir') return 'yatirimGeri';
    }
    return $tip;
}

/**
 * Yatırım kategorilerinin id listesi: [kategoriId => true]
 * Sütun yoksa veya işaretli kategori yoksa boş dizi döner.
 */
function bt_yatirimKatIdleri(PDO $pdo, int $userId): array
{
    static $onbellek = [];
    if (isset($onbellek[$userId])) {
        return $onbellek[$userId];
    }
    $out = [];
    if (bt_yatirimSutunuVar($pdo)) {
        $duzeltmeVar = bt_duzeltmeSutunuVar($pdo);
        $st = $pdo->prepare('SELECT id FROM harcama_kategorileri WHERE user_id = :u AND yatirim = 1'
            . ($duzeltmeVar ? ' AND duzeltme = 0' : ''));
        $st->execute(['u' => $userId]);
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['id']] = true;
        }
    }
    return $onbellek[$userId] = $out;
}

/**
 * Her hesabın güncel bakiyesini hesaplar (kendi para biriminde).
 * bakiye = açılış + gelirler − giderler − giden transferler + gelen transferler
 * Dönüş: [hesapId => float]
 */
function bt_bakiyeler(PDO $pdo, int $userId, array $hesaplar, ?string $bugun = null): array
{
    // Bakiye "BUGÜNE KADAR gerçekleşmiş" hareketlerden oluşur. Taksitli
    // alışverişlerde ileri tarihli taksit satırları da yazıldığı için bu
    // sınır şart: aksi halde henüz çekilmemiş taksitler bugünkü borcu
    // şişirirdi. (Diğer tüm giriş yolları zaten ileri tarihi reddediyor,
    // dolayısıyla bu kısıt yalnızca taksitleri etkiler.)
    $bugun = $bugun ?: date('Y-m-d');

    $bakiye = [];
    foreach ($hesaplar as $id => $h) {
        $bakiye[$id] = (float) $h['acilis_bakiye'];
    }

    // Gelir/gider ve giden transferler (hesap_id üzerinden)
    $stmt = $pdo->prepare(
        'SELECT hesap_id, tip, SUM(tutar) AS toplam FROM hesap_hareketleri
         WHERE user_id = :u AND tarih <= :b GROUP BY hesap_id, tip'
    );
    $stmt->execute(['u' => $userId, 'b' => $bugun]);
    foreach ($stmt->fetchAll() as $r) {
        $hid = (int) $r['hesap_id'];
        if (!isset($bakiye[$hid])) continue;
        if ($r['tip'] === 'gelir') {
            $bakiye[$hid] += (float) $r['toplam'];
        } else { // gider ve transfer (giden) hesaptan düşer
            $bakiye[$hid] -= (float) $r['toplam'];
        }
    }

    // Gelen transferler (karsi_hesap_id üzerinden; farklı birimde karsi_tutar geçerlidir)
    $stmt = $pdo->prepare(
        'SELECT karsi_hesap_id AS hid, SUM(COALESCE(karsi_tutar, tutar)) AS toplam
         FROM hesap_hareketleri
         WHERE user_id = :u AND tip = \'transfer\' AND karsi_hesap_id IS NOT NULL AND tarih <= :b
         GROUP BY karsi_hesap_id'
    );
    $stmt->execute(['u' => $userId, 'b' => $bugun]);
    foreach ($stmt->fetchAll() as $r) {
        $hid = (int) $r['hid'];
        if (isset($bakiye[$hid])) {
            $bakiye[$hid] += (float) $r['toplam'];
        }
    }

    return $bakiye;
}

/**
 * Hesap bakiyelerinin ana birim toplamları.
 * Kredi kartları AYRI tutulur: bakiyeleri negatiftir (borç) ve
 * "nakit varlığınız" değil, yükümlülüğünüzdür.
 *   nakitToplam = banka + nakit          (elinizdeki para)
 *   kartBorc    = kredi kartı borcu (pozitif sayı olarak)
 *   toplam      = nakitToplam − kartBorc (net durum)
 * Dönüş: ['toplam','banka','nakit','nakitToplam','kartBorc','kartVar']
 */
function bt_bakiyeOzet(array $hesaplar, array $bakiyeler, array $birimler, array $ayarlar): array
{
    $banka = 0.0; $nakit = 0.0; $kart = 0.0; $kartVar = false;
    foreach ($hesaplar as $id => $h) {
        $kur = pf_kur($birimler, $ayarlar, (int) $h['para_birimi_id']);
        $ana = ($bakiyeler[$id] ?? 0) * $kur;
        if ($h['tip'] === 'kredi_karti') {
            $kart += $ana;          // negatif birikir
            $kartVar = true;
        } elseif ($h['tip'] === 'nakit') {
            $nakit += $ana;
        } else {
            $banka += $ana;
        }
    }
    $nakitToplam = $banka + $nakit;
    return [
        'toplam'      => $nakitToplam + $kart,   // kart negatif olduğu için düşer
        'banka'       => $banka,
        'nakit'       => $nakit,
        'nakitToplam' => $nakitToplam,
        'kartBorc'    => -$kart,                 // pozitif "borç" olarak
        'kartVar'     => $kartVar,
    ];
}

/* =========================================================
 *  KREDİ KARTI
 * =========================================================
 * Kredi kartı, bakiyesi NEGATİF olan bir hesaptır: harcadıkça eksiye
 * gider, ödedikçe sıfıra yaklaşır. Böylece mevcut bakiye motoru
 * (açılış + gelir − gider ± transfer) hiç değişmeden çalışır ve
 * ekstre ödemesi de sıradan bir "transfer" kaydıdır.
 */

/**
 * Verilen kesim gününe göre, BUGÜN itibarıyla son hesap kesim tarihini
 * döndürür. Örn. kesim günü 15 ve bugün 8 Ağustos ise → 15 Temmuz.
 * Kesim günü girilmemişse null döner.
 */
function bt_sonKesimTarihi(?int $kesimGunu, ?string $bugun = null): ?string
{
    if (!$kesimGunu || $kesimGunu < 1 || $kesimGunu > 28) return null;
    $bugun = $bugun ?: date('Y-m-d');
    $g = (int) date('j', strtotime($bugun));
    if ($g > $kesimGunu) {
        return date('Y-m-', strtotime($bugun)) . str_pad((string) $kesimGunu, 2, '0', STR_PAD_LEFT);
    }
    $oncekiAy = date('Y-m-01', strtotime($bugun . ' -1 month'));
    return date('Y-m-', strtotime($oncekiAy)) . str_pad((string) $kesimGunu, 2, '0', STR_PAD_LEFT);
}

/**
 * SONRAKİ hesap kesim tarihi (henüz kesilmemiş, devam eden dönemin sonu).
 * Örn. kesim günü 15 ve bugün 8 Ağustos ise → 15 Ağustos.
 */
function bt_sonrakiKesimTarihi(?int $kesimGunu, ?string $bugun = null): ?string
{
    $kesim = bt_sonKesimTarihi($kesimGunu, $bugun);
    if (!$kesim) return null;
    $sonraki = date('Y-m-01', strtotime($kesim . ' +1 month'));
    return date('Y-m-', strtotime($sonraki)) . str_pad((string) $kesimGunu, 2, '0', STR_PAD_LEFT);
}

/**
 * Verilen bir kesim tarihine ait son ödeme tarihi.
 * Ödeme günü kesim gününden sonraysa aynı ay, değilse bir sonraki aydır
 * (bankaların standart uygulaması: ekstre kesilir, ~10 gün sonra ödenir).
 */
function bt_kesimSonOdeme(?string $kesim, ?int $kesimGunu, ?int $odemeGunu): ?string
{
    if (!$kesim || !$kesimGunu || !$odemeGunu || $odemeGunu < 1 || $odemeGunu > 28) return null;
    if ($odemeGunu > $kesimGunu) {
        return date('Y-m-', strtotime($kesim)) . str_pad((string) $odemeGunu, 2, '0', STR_PAD_LEFT);
    }
    $sonraki = date('Y-m-01', strtotime($kesim . ' +1 month'));
    return date('Y-m-', strtotime($sonraki)) . str_pad((string) $odemeGunu, 2, '0', STR_PAD_LEFT);
}

/** Son ödeme tarihi: son kesim tarihinden sonraki ilk "son ödeme günü" */
function bt_sonOdemeTarihi(?int $kesimGunu, ?int $odemeGunu, ?string $bugun = null): ?string
{
    return bt_kesimSonOdeme(bt_sonKesimTarihi($kesimGunu, $bugun), $kesimGunu, $odemeGunu);
}

/**
 * Bir kredi kartının borç dökümü (kartın KENDİ para biriminde).
 *
 *   donemBorcu    : son kesim tarihine kadar oluşmuş, ödenmesi gereken borç
 *                   (ekstreye giren tutar − yapılan ödemeler)
 *   sonrakiDonem  : kesimden SONRA yapılan harcamalar (bir sonraki ekstrede)
 *   gelecekTaksit : bugünden sonraki tarihli taksitler (henüz doğmadı)
 *   toplamBorc    : kartın güncel bakiyesi (tümü, işareti çevrilmiş)
 *   asgari        : dönem borcunun asgari ödeme yüzdesi kadarı
 *   kullanilabilir: limit − toplam borç (limit girilmişse)
 */
function bt_kartOzet(PDO $pdo, int $userId, array $hesap, float $bakiye, ?string $bugun = null): array
{
    $bugun = $bugun ?: date('Y-m-d');
    $hid   = (int) $hesap['id'];
    $kesim = bt_sonKesimTarihi(isset($hesap['kesim_gunu']) ? (int) $hesap['kesim_gunu'] : null, $bugun);

    $toplamBorc = max(0.0, -$bakiye);   // bakiye negatifse borç

    // Kesim tarihine kadarki harcamalar ve o güne kadar yapılan ödemeler
    $donemBorcu = $toplamBorc;
    $sonrakiDonem = 0.0;
    $gelecekTaksit = 0.0;

    if ($kesim !== null) {
        // Kesimden SONRAKİ harcamalar (bugüne kadar gerçekleşmiş)
        $st = $pdo->prepare(
            "SELECT COALESCE(SUM(tutar),0) FROM hesap_hareketleri
             WHERE user_id = :u AND hesap_id = :h AND tip = 'gider' AND tarih > :k AND tarih <= :b"
        );
        $st->execute(['u' => $userId, 'h' => $hid, 'k' => $kesim, 'b' => $bugun]);
        $sonrakiDonem = (float) $st->fetchColumn();

        // Kesimden sonra yapılan ödemeler dönem borcunu azaltır (zaten bakiyede),
        // bu yüzden dönem borcu = toplam borç − kesim sonrası harcamalar
        $donemBorcu = max(0.0, $toplamBorc - $sonrakiDonem);
    }

    // Bugünden İLERİ tarihli taksitler (henüz bakiyeye girmemiş olanlar da dahil
    // olabilir; kullanıcıya "önümüzdeki yük" olarak gösterilir)
    $st = $pdo->prepare(
        "SELECT COALESCE(SUM(tutar),0), COUNT(*) FROM hesap_hareketleri
         WHERE user_id = :u AND hesap_id = :h AND tip = 'gider' AND tarih > :b"
    );
    $st->execute(['u' => $userId, 'h' => $hid, 'b' => $bugun]);
    $satir = $st->fetch(PDO::FETCH_NUM);
    $gelecekTaksit = (float) ($satir[0] ?? 0);
    $gelecekAdet   = (int) ($satir[1] ?? 0);

    $asgariOran = (float) ($hesap['asgari_oran'] ?? 20);
    $limit = ($hesap['kredi_limiti'] ?? null) !== null ? (float) $hesap['kredi_limiti'] : null;

    // Limit, taksitli alışverişte TAMAMI için bloke edilir (bankaların yaptığı gibi):
    // henüz çekilmemiş taksitler de kullanılabilir limitten düşer.
    $limitYuku = $toplamBorc + $gelecekTaksit;

    /* -----------------------------------------------------------------
     *  ÖDEME DURUMU (kredi kartlarının gerçek çalışma mantığı)
     *
     *  Bir kredi kartında iki ayrı takvim vardır:
     *    • HESAP KESİM TARİHİ — o güne kadarki harcamalar ekstreye girer.
     *    • SON ÖDEME TARİHİ   — kesilen ekstrenin ödenmesi gereken son gün
     *                           (genelde kesimden ~10 gün sonra).
     *  Kesimden SONRA yapılan harcamalar bu ekstrenin borcu DEĞİLDİR;
     *  bir sonraki ekstrede ödenir.
     *
     *  ESKİ HATA: Son ödeme tarihi her zaman GEÇMİŞTEKİ son kesime göre
     *  hesaplanıp, borç olsun olmasın "X gün geçti" (kırmızı) yazılıyordu.
     *  Doğrusu: gecikme yalnızca ÖDENMEMİŞ bir dönem borcu varsa vardır.
     *
     *  Yeni durumlar:
     *    'gecikmis' → dönem borcu var, son ödeme tarihi geçmiş
     *    'odenecek' → dönem borcu var, son ödeme tarihine gün var
     *    'temiz'    → ödenecek dönem borcu yok; sıradaki ekstre kesimine
     *                 kaç gün kaldığı ve o döneme kadar ne harcandığı gösterilir
     * ----------------------------------------------------------------- */
    $kesimGunu  = isset($hesap['kesim_gunu']) ? (int) $hesap['kesim_gunu'] : null;
    $odemeGunu  = isset($hesap['son_odeme_gunu']) ? (int) $hesap['son_odeme_gunu'] : null;
    $sonOdeme   = bt_sonOdemeTarihi($kesimGunu, $odemeGunu, $bugun);
    $sonrakiKesim = bt_sonrakiKesimTarihi($kesimGunu, $bugun);
    $sonrakiSonOdeme = bt_kesimSonOdeme($sonrakiKesim, $kesimGunu, $odemeGunu);

    $bugunTs   = strtotime($bugun);
    $odenmemis = $donemBorcu > 0.005;

    $gecikmeGun    = null;
    $odemeKalanGun = null;
    $kesimKalanGun = $sonrakiKesim !== null
        ? (int) floor((strtotime($sonrakiKesim) - $bugunTs) / 86400) : null;

    if ($odenmemis) {
        if ($sonOdeme !== null) {
            $fark = (int) floor((strtotime($sonOdeme) - $bugunTs) / 86400);
            if ($fark < 0) {
                $durum = 'gecikmis';
                $gecikmeGun = -$fark;
            } else {
                $durum = 'odenecek';
                $odemeKalanGun = $fark;
            }
        } else {
            // Kesim/ödeme günü girilmemiş kart: takvim yok, sadece borç var
            $durum = 'odenecek';
        }
    } else {
        $durum = 'temiz';
    }

    return [
        'kesimTarihi'    => $kesim,
        'sonOdemeTarihi' => $sonOdeme,
        'sonrakiKesim'   => $sonrakiKesim,        // devam eden dönemin kesim tarihi
        'sonrakiSonOdeme' => $sonrakiSonOdeme,    // o ekstrenin son ödeme tarihi
        'durum'          => $durum,               // gecikmis | odenecek | temiz
        'gecikmeGun'     => $gecikmeGun,          // kaç gün gecikti (yalnızca borç varsa)
        'odemeKalanGun'  => $odemeKalanGun,       // son ödemeye kaç gün kaldı
        'kesimKalanGun'  => $kesimKalanGun,       // sonraki ekstre kesimine kaç gün kaldı
        'toplamBorc'     => $toplamBorc,          // bugüne kadar çekilmiş, ödenmemiş
        'donemBorcu'     => $donemBorcu,          // ekstreye giren, ödenmesi gereken
        'sonrakiDonem'   => $sonrakiDonem,        // kesimden sonra yapılan harcamalar
        'gelecekTaksit'  => $gelecekTaksit,       // ileri tarihli taksitler
        'gelecekAdet'    => $gelecekAdet,
        'toplamYuk'      => $limitYuku,           // borç + gelecek taksitler
        'asgari'         => $donemBorcu * ($asgariOran / 100),
        'asgariOran'     => $asgariOran,
        'limit'          => $limit,
        'kullanilabilir' => $limit !== null ? max(0.0, $limit - $limitYuku) : null,
        'kullanimPct'    => ($limit !== null && $limit > 0) ? min(100.0, ($limitYuku / $limit) * 100) : null,
    ];
}

/**
 * Taksit tarihlerini üretir: ilk taksit alış tarihinde, sonrakiler birer ay
 * sonra. Ayın 31'i gibi bir tarihte, kısa aylarda ayın son gününe çekilir
 * (31 Ocak + 1 ay = 28/29 Şubat) — böylece taksit bir sonraki aya kaymaz.
 * Dönüş: ['Y-m-d', ...] (adet kadar)
 */
function bt_taksitTarihleri(string $ilkTarih, int $adet): array
{
    $out = [];
    $bas = new DateTimeImmutable($ilkTarih);
    $gun = (int) $bas->format('j');
    for ($i = 0; $i < $adet; $i++) {
        $hedef = $bas->modify('first day of this month')->modify("+{$i} month");
        $sonGun = (int) $hedef->format('t');
        $out[] = $hedef->setDate((int) $hedef->format('Y'), (int) $hedef->format('n'), min($gun, $sonGun))->format('Y-m-d');
    }
    return $out;
}

/**
 * Taksit tutarlarını kuruş farkı bırakmadan böler.
 * Örn. 1.000 TL / 3 taksit → 333,34 + 333,33 + 333,33 (toplam tam 1.000).
 * Fark ilk taksite eklenir (bankaların yaygın uygulaması).
 */
function bt_taksitTutarlari(float $toplam, int $adet): array
{
    if ($adet < 1) $adet = 1;
    $birim = round($toplam / $adet, 2);
    $out = array_fill(0, $adet, $birim);
    $fark = round($toplam - ($birim * $adet), 2);
    $out[0] = round($out[0] + $fark, 2);
    return $out;
}

/** Kısa, çakışmayan bir taksit grup anahtarı üretir */
function bt_taksitGrupAnahtari(): string
{
    return substr(bin2hex(random_bytes(8)), 0, 16);
}

/* =========================================================
 *  DÖNEM ARALIKLARI
 * ========================================================= */

/** Türkçe ay adı (1-12) */
function bt_ayAdi(int $ay): string
{
    static $adlar = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran',
                     'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
    return $adlar[$ay] ?? (string) $ay;
}

/**
 * Kullanıcının veri girdiği EN ESKİ tarihi bulur (ay/yıl seçicisinin alt
 * sınırını belirlemek için). Hiç veri yoksa bugünün yılı döner.
 */
function bt_ilkVeriTarihi(PDO $pdo, int $userId): string
{
    $sql = 'SELECT MIN(t) FROM (
              SELECT MIN(tarih) t FROM hesap_hareketleri WHERE user_id = :u1
              UNION ALL
              SELECT MIN(tarih) t FROM varlik_islemleri  WHERE user_id = :u2
            ) x';
    $st = $pdo->prepare($sql);
    $st->execute(['u1' => $userId, 'u2' => $userId]);
    $ilk = $st->fetchColumn();
    return $ilk ?: date('Y-m-d');
}

/**
 * Dönem anahtarını tarih aralığına ve okunur etikete çevirir.
 * Desteklenenler: bu-ay | gecen-ay | 3-ay | yil | tum
 *                 ay:YYYY-MM (belirli ay)  |  yil:YYYY (belirli yıl)
 * Dönüş: ['bas' => ?Y-m-d, 'son' => ?Y-m-d, 'etiket' => str]
 */
function bt_donem(string $anahtar): array
{
    // Belirli bir AY: "ay:2026-07"  → 01.07.2026 – 31.07.2026
    if (strncmp($anahtar, 'ay:', 3) === 0) {
        $ym = substr($anahtar, 3);
        if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)
            && (int) $m[2] >= 1 && (int) $m[2] <= 12
            && (int) $m[1] >= 1990 && (int) $m[1] <= 2200) {
            $bas = $ym . '-01';
            $son = date('Y-m-t', strtotime($bas));
            return ['bas' => $bas, 'son' => $son, 'etiket' => bt_ayAdi((int) $m[2]) . ' ' . $m[1]];
        }
    }
    // Belirli bir YIL: "yil:2025" → 01.01.2025 – 31.12.2025
    if (strncmp($anahtar, 'yil:', 4) === 0) {
        $y = substr($anahtar, 4);
        if (preg_match('/^\d{4}$/', $y) && (int) $y >= 1990 && (int) $y <= 2200) {
            return ['bas' => $y . '-01-01', 'son' => $y . '-12-31', 'etiket' => $y . ' Yılı'];
        }
    }

    switch ($anahtar) {
        case 'gecen-ay':
            $bas = date('Y-m-01', strtotime('first day of last month'));
            $son = date('Y-m-t', strtotime('last day of last month'));
            return ['bas' => $bas, 'son' => $son, 'etiket' => 'Geçen Ay'];
        case '3-ay':
            return ['bas' => date('Y-m-d', strtotime('-3 months +1 day')), 'son' => date('Y-m-d'), 'etiket' => 'Son 3 Ay'];
        case 'yil':
            return ['bas' => date('Y-01-01'), 'son' => date('Y-m-d'), 'etiket' => 'Bu Yıl'];
        case 'tum':
            return ['bas' => null, 'son' => null, 'etiket' => 'Tüm Zamanlar'];
        case 'bu-ay':
        default:
            return ['bas' => date('Y-m-01'), 'son' => date('Y-m-d'), 'etiket' => 'Bu Ay'];
    }
}

/* =========================================================
 *  ANALİZLER (tutarlar ana para birimine çevrilir)
 *  Not: çevrimde hesabın para biriminin GÜNCEL kuru kullanılır.
 *  Transferler gelir/gider analizlerine dahil edilmez (iç aktarım).
 * ========================================================= */

/**
 * Dönem içi gelir, gider ve YATIRIM toplamları (ana birim).
 *
 * ÖNEMLİ: 'gider' ve 'gelir' anahtarları yalnızca GERÇEK harcama/kazançları
 * içerir. Düzeltme/eşitleme kategorileri hiçbirine dahil edilmez; net etkileri
 * 'duzeltme' (+ fazla / − eksik) anahtarında ayrıca döner.
 *
 * 'gider' anahtarı artık yalnızca GERÇEK HARCAMALARI içerir.
 * Yatırım kategorilerine yazılan tutarlar 'gider'den DÜŞÜLÜR ve ayrı bir
 * 'yatirim' anahtarında toplanır — yatırıma ayrılan para harcanmamış,
 * yalnızca yer değiştirmiştir. ('yatirim' işaretli kategori yoksa veya SQL
 * güncellemesi yapılmamışsa bu değer 0'dır ve davranış eskisiyle aynıdır.)
 *
 * 'yatirimGeri': bozdurulup hesaba dönen yatırım parası (yatırım işaretli GELİR
 * kategorileri) — 'gelir'e GİRMEZ. 'yatirimNet' = yatirim − yatirimGeri.
 *
 * Dönüş: ['gelir','gider','yatirim','yatirimGeri','yatirimNet','duzeltme*' => float]
 */
function bt_donemOzet(PDO $pdo, int $userId, array $hesaplar, array $birimler, array $ayarlar, ?string $bas, ?string $son): array
{
    $yatirimKat  = bt_yatirimKatIdleri($pdo, $userId);
    $duzeltmeKat = bt_duzeltmeKatIdleri($pdo, $userId);

    $sql = 'SELECT hesap_id, tip, kategori_id, SUM(tutar) AS toplam FROM hesap_hareketleri
            WHERE user_id = :u AND tip IN (\'gelir\',\'gider\')';
    $p = ['u' => $userId];
    if ($bas !== null) { $sql .= ' AND tarih >= :bas'; $p['bas'] = $bas; }
    if ($son !== null) { $sql .= ' AND tarih <= :son'; $p['son'] = $son; }
    $sql .= ' GROUP BY hesap_id, tip, kategori_id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($p);

    $out = ['gelir' => 0.0, 'gider' => 0.0, 'yatirim' => 0.0, 'yatirimGeri' => 0.0,
            'duzeltmeGelir' => 0.0, 'duzeltmeGider' => 0.0, 'duzeltme' => 0.0];
    foreach ($stmt->fetchAll() as $r) {
        $h = $hesaplar[(int) $r['hesap_id']] ?? null;
        if (!$h) continue;
        $kur = pf_kur($birimler, $ayarlar, (int) $h['para_birimi_id']);
        $tutar = (float) $r['toplam'] * $kur;
        $kid = $r['kategori_id'] !== null ? (int) $r['kategori_id'] : null;
        $sinif = bt_analizSinifi($r['tip'], $kid, $yatirimKat, $duzeltmeKat);
        if ($sinif === 'duzeltme') {
            // Düzeltmeler gelir/gider sayılmaz; net etkisi ayrıca tutulur
            if ($r['tip'] === 'gelir') $out['duzeltmeGelir'] += $tutar;
            else                       $out['duzeltmeGider'] += $tutar;
        } else {
            $out[$sinif] += $tutar;
        }
    }
    $out['duzeltme'] = $out['duzeltmeGelir'] - $out['duzeltmeGider'];   // net (+ fazla / − eksik)
    // Net yatırım akışı: + portföye net para gitti, − portföyden net para çıktı
    $out['yatirimNet'] = $out['yatirim'] - $out['yatirimGeri'];
    return $out;
}

/**
 * Dönem içi kategori dağılımı (ana birim).
 *
 * @param string $tip 'gider'   → yalnızca gerçek harcama kategorileri
 *                               (yatırım işaretli olanlar HARİÇ)
 *                    'gelir'   → gelir kategorileri
 *                    'yatirim' → yalnızca yatırım işaretli gider kategorileri
 *                    'yatirimGeri' → yalnızca yatırım işaretli GELİR kategorileri
 *                                (bozdurma / anapara iadesi — gelir sayılmaz)
 *                    'duzeltme'→ yalnızca düzeltme/eşitleme kategorileri
 *                                (gelir ve gider kayıtları birlikte)
 * Dönüş: [kategoriId => ['toplam' => float, 'adet' => int]] (toplam DESC sıralı)
 */
function bt_kategoriDagilimi(PDO $pdo, int $userId, string $tip, array $hesaplar, array $birimler, array $ayarlar, ?string $bas, ?string $son): array
{
    // 'yatirim' ve 'duzeltme' veritabanında ayrı birer tip değildir;
    // gelir/gider kayıtları içinden kategori bayrağına göre süzülürler.
    $yatirimIstendi  = ($tip === 'yatirim');
    $yatirimGeriIst  = ($tip === 'yatirimGeri');
    $duzeltmeIstendi = ($tip === 'duzeltme');
    $sorguTip = $yatirimIstendi ? 'gider' : ($yatirimGeriIst ? 'gelir' : $tip);
    $yatirimKat  = bt_yatirimKatIdleri($pdo, $userId);
    $duzeltmeKat = bt_duzeltmeKatIdleri($pdo, $userId);

    $sql = 'SELECT hesap_id, kategori_id, tip, SUM(tutar) AS toplam, COUNT(*) AS adet
            FROM hesap_hareketleri WHERE user_id = :u AND kategori_id IS NOT NULL'
            . ($duzeltmeIstendi ? " AND tip IN ('gelir','gider')" : ' AND tip = :tip');
    $p = ['u' => $userId];
    if (!$duzeltmeIstendi) $p['tip'] = $sorguTip;
    if ($bas !== null) { $sql .= ' AND tarih >= :bas'; $p['bas'] = $bas; }
    if ($son !== null) { $sql .= ' AND tarih <= :son'; $p['son'] = $son; }
    $sql .= ' GROUP BY hesap_id, kategori_id, tip';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($p);

    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $h = $hesaplar[(int) $r['hesap_id']] ?? null;
        if (!$h) continue;
        $kid = (int) $r['kategori_id'];
        $sinif = bt_analizSinifi((string) $r['tip'], $kid, $yatirimKat, $duzeltmeKat);

        // Her dağılım yalnızca kendi sınıfındaki kayıtları alır:
        //  gider   → düzeltme ve yatırım hariç gerçek harcamalar
        //  gelir   → düzeltme hariç gerçek gelirler
        //  yatirim → yalnızca yatırım kategorileri
        //  duzeltme→ yalnızca düzeltme kategorileri (gelir + gider birlikte)
        $istenen = $duzeltmeIstendi ? 'duzeltme' : ($yatirimIstendi ? 'yatirim' : ($yatirimGeriIst ? 'yatirimGeri' : $tip));
        if ($sinif !== $istenen) continue;

        $kur = pf_kur($birimler, $ayarlar, (int) $h['para_birimi_id']);
        if (!isset($out[$kid])) $out[$kid] = ['toplam' => 0.0, 'adet' => 0, 'gelir' => 0.0, 'gider' => 0.0];
        $tutar = (float) $r['toplam'] * $kur;
        $out[$kid]['toplam'] += $tutar;
        $out[$kid]['adet']   += (int) $r['adet'];
        if ($r['tip'] === 'gelir') $out[$kid]['gelir'] += $tutar;
        else                       $out[$kid]['gider'] += $tutar;
    }
    uasort($out, fn($a, $b) => $b['toplam'] <=> $a['toplam']);
    return $out;
}

/**
 * Son N ayın aylık gelir/gider/yatırım toplamları (ana birim), eski → yeni sıralı.
 * 'gider' yatırımları İÇERMEZ; yatırımlar ayrı 'yatirim' anahtarındadır.
 *
 * @param ?string $sonAy 'YYYY-MM' — serinin BİTECEĞİ ay. Boş bırakılırsa
 *        içinde bulunulan ay kullanılır (eski davranış). Rapor gibi dönemsel
 *        çıktılarda, seçilen dönemin son ayı verilir; böylece "Geçen Ay"
 *        raporunda bu ayın çubuğu görünmez.
 * Dönüş: [['ym' => '2026-08', 'gelir' => float, 'gider' => float, 'yatirim' => float], ...]
 */
function bt_aylikTrend(PDO $pdo, int $userId, array $hesaplar, array $birimler, array $ayarlar, int $aySayisi = 12, ?string $sonAy = null): array
{
    $yatirimKat  = bt_yatirimKatIdleri($pdo, $userId);
    $duzeltmeKat = bt_duzeltmeKatIdleri($pdo, $userId);

    // Serinin son ayı: verilmezse bu ay
    $bitis = (is_string($sonAy) && preg_match('/^\d{4}-\d{2}$/', $sonAy)) ? $sonAy . '-01' : date('Y-m-01');
    $bas = date('Y-m-01', strtotime($bitis . ' -' . ($aySayisi - 1) . ' months'));
    $son = date('Y-m-t', strtotime($bitis));

    $stmt = $pdo->prepare(
        'SELECT hesap_id, tip, kategori_id, DATE_FORMAT(tarih, \'%Y-%m\') AS ym, SUM(tutar) AS toplam
         FROM hesap_hareketleri
         WHERE user_id = :u AND tip IN (\'gelir\',\'gider\') AND tarih >= :bas AND tarih <= :son
         GROUP BY hesap_id, tip, kategori_id, ym'
    );
    $stmt->execute(['u' => $userId, 'bas' => $bas, 'son' => $son]);

    $veri = [];
    foreach ($stmt->fetchAll() as $r) {
        $h = $hesaplar[(int) $r['hesap_id']] ?? null;
        if (!$h) continue;
        $kur = pf_kur($birimler, $ayarlar, (int) $h['para_birimi_id']);
        $ym = $r['ym'];
        if (!isset($veri[$ym])) $veri[$ym] = ['gelir' => 0.0, 'gider' => 0.0, 'yatirim' => 0.0, 'yatirimGeri' => 0.0];
        $kid = $r['kategori_id'] !== null ? (int) $r['kategori_id'] : null;
        $anahtar = bt_analizSinifi((string) $r['tip'], $kid, $yatirimKat, $duzeltmeKat);
        if ($anahtar === 'duzeltme') continue;   // düzeltmeler seyre girmez
        $veri[$ym][$anahtar] += (float) $r['toplam'] * $kur;
    }

    $out = [];
    for ($i = $aySayisi - 1; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime($bitis . " -{$i} months"));
        $out[] = [
            'ym'      => $ym,
            'gelir'   => round($veri[$ym]['gelir'] ?? 0, 2),
            'gider'   => round($veri[$ym]['gider'] ?? 0, 2),
            'yatirim' => round($veri[$ym]['yatirim'] ?? 0, 2),
            'yatirimGeri' => round($veri[$ym]['yatirimGeri'] ?? 0, 2),
        ];
    }
    // Baştaki tamamen boş ayları at (yeni kullanıcıda grafik sıkışmasın)
    while (count($out) > 2 && $out[0]['gelir'] == 0 && $out[0]['gider'] == 0 && $out[0]['yatirim'] == 0 && $out[0]['yatirimGeri'] == 0) {
        array_shift($out);
    }
    return $out;
}

/** Son hareketler (kategori/hesap adlarıyla), ana sayfa ve listeler için */
function bt_sonHareketler(PDO $pdo, int $userId, int $limit = 8): array
{
    $stmt = $pdo->prepare('SELECT * FROM hesap_hareketleri WHERE user_id = :u ORDER BY tarih DESC, id DESC LIMIT ' . (int) $limit);
    $stmt->execute(['u' => $userId]);
    return $stmt->fetchAll();
}

/** Hareket satırının ana birim karşılığı (+gelir/−gider işaretli, transfer 0 kabul) */
function bt_hareketAna(array $h, array $hesaplar, array $birimler, array $ayarlar): float
{
    $hesap = $hesaplar[(int) $h['hesap_id']] ?? null;
    if (!$hesap) return 0.0;
    $kur = pf_kur($birimler, $ayarlar, (int) $hesap['para_birimi_id']);
    $ana = (float) $h['tutar'] * $kur;
    if ($h['tip'] === 'gider') return -$ana;
    if ($h['tip'] === 'gelir') return $ana;
    return 0.0;
}
