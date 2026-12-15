<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Portföy modülü yardımcı fonksiyonları
 * - Kullanıcı bazlı varsayılan veri kurulumu (para birimleri, kategoriler...)
 * - Portföy hesapları (ağırlıklı ortalama maliyet, gerçekleşen/gerçekleşmeyen K/Z)
 * - Kıyas motoru: nominal / enflasyon sonrası reel / USD bazlı / altın bazlı getiri
 * - Portföy değeri zaman serisi (grafik için)
 *
 * NOT: Tüm fonksiyonlar "pf_" önekiyle isimlendirilmiştir (çakışma önlemi).
 */

/* =========================================================
 *  GENEL YARDIMCILAR
 * ========================================================= */

/**
 * Kullanıcının girdiği sayıyı güvenli şekilde float'a çevirir.
 * Türkçe biçimleri destekler: "1.234,56" → 1234.56, "12,5" → 12.5, "12.5" → 12.5
 * Geçersiz girişte null döner.
 */
function pf_parseDecimal(?string $raw): ?float
{
    if ($raw === null) {
        return null;
    }
    $s = trim(str_replace([' ', "\xc2\xa0"], '', $raw));
    if ($s === '') {
        return null;
    }
    $hasComma = strpos($s, ',') !== false;
    $hasDot   = strpos($s, '.') !== false;

    if ($hasComma && $hasDot) {
        // 1.234,56 biçimi: noktalar binlik, virgül ondalık
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif ($hasComma) {
        $s = str_replace(',', '.', $s);
    } elseif ($hasDot && preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) {
        // Sadece nokta var ve 3'lü gruplar halinde: Türkçe binlik ayracı (3.900 → 3900)
        $s = str_replace('.', '', $s);
    }

    if (!is_numeric($s)) {
        return null;
    }
    return (float) $s;
}

/** Para/miktar biçimlendirme (Türkçe binlik/ondalık) */
function pf_num(float $v, int $decimals = 2): string
{
    return number_format($v, $decimals, ',', '.');
}

/** Fiyat büyüklüğüne göre akıllı ondalık sayısı (kripto gibi küçük fiyatlar için) */
function pf_smartDecimals(float $v): int
{
    $a = abs($v);
    if ($a === 0.0) return 2;
    if ($a >= 100)  return 2;
    if ($a >= 1)    return 4;
    if ($a >= 0.01) return 6;
    return 8;
}

/** Fiyatı akıllı ondalıkla, sondaki gereksiz sıfırları atarak yazar */
function pf_price(float $v): string
{
    $s = number_format($v, pf_smartDecimals($v), ',', '.');
    if (strpos($s, ',') !== false) {
        $s = rtrim($s, '0');
        $s = rtrim($s, ',');
        // en az 2 ondalık göster (tam sayı değilse orijinal 2 hane korunur)
        if (strpos($s, ',') === false && abs($v - round($v)) > 1e-9) {
            $s = number_format($v, 2, ',', '.');
        }
    }
    return $s;
}

/** Miktarı (adet/gram) sondaki sıfırlar olmadan yazar */
function pf_qty(float $v): string
{
    $s = number_format($v, 8, ',', '.');
    $s = rtrim($s, '0');
    return rtrim($s, ',');
}

/** Yüzdeyi işaretli yazar: +12,4 / −3,1 */
function pf_pct(?float $v, int $decimals = 2): string
{
    if ($v === null) return '—';
    $sign = $v > 0 ? '+' : '';
    return $sign . number_format($v, $decimals, ',', '.') . '%';
}

/** Verilen tarihten bugüne geçen tam gün sayısı (null → null) */
function pf_daysSince(?string $datetime): ?int
{
    if (empty($datetime)) return null;
    $t = strtotime($datetime);
    if ($t === false) return null;
    return max(0, (int) floor((time() - $t) / 86400));
}

/** Gün sayısını insan diline çevirir: bugün / dün / 5 gündür / 3 haftadır / 2 aydır */
function pf_humanAgo(?int $days): string
{
    if ($days === null) return 'hiç güncellenmedi';
    if ($days <= 0) return 'bugün güncellendi';
    if ($days === 1) return 'dün güncellendi';
    if ($days < 14) return $days . ' gündür güncellenmedi';
    if ($days < 60) return floor($days / 7) . ' haftadır güncellenmedi';
    if ($days < 365) return floor($days / 30) . ' aydır güncellenmedi';
    return floor($days / 365) . ' yıldır güncellenmedi';
}

/** Bayatlık seviyesi: 0 = taze, 1 = uyarı, 2 = kritik (hiç girilmemişse de 2) */
function pf_staleLevel(?int $days, int $uyariGun, int $kritikGun): int
{
    if ($days === null) return 2;
    if ($days >= $kritikGun) return 2;
    if ($days >= $uyariGun) return 1;
    return 0;
}

/**
 * `varliklar` tablosunda hangi sütunlar var? (bir kez okunur, önbelleklenir)
 *
 * SQL güncellemesi (sql/guncelleme_pasif_analiz.sql) henüz çalıştırılmamış
 * kurulumlarda `aktif`, `uyari_gun`, `kritik_gun` sütunları bulunmaz. Sistem
 * bu durumda hata vermek yerine ilgili özellikleri sessizce devre dışı
 * bırakır — sitenin geri kalanı eskisi gibi çalışmaya devam eder.
 * (guncelleme_revizyon.sql'de kullanılan yaklaşımın aynısı.)
 */
function pf_varlikSutunlari(PDO $pdo): array
{
    static $sutunlar = null;
    if ($sutunlar === null) {
        $sutunlar = [];
        try {
            foreach ($pdo->query('SHOW COLUMNS FROM varliklar')->fetchAll() as $r) {
                $sutunlar[$r['Field']] = true;
            }
        } catch (Throwable $e) {
            $sutunlar = [];
        }
    }
    return $sutunlar;
}

/** Belirli bir varliklar sütunu mevcut mu? */
function pf_varlikSutunVar(PDO $pdo, string $ad): bool
{
    $s = pf_varlikSutunlari($pdo);
    return $s === [] ? true : isset($s[$ad]);   // sütun listesi okunamadıysa engelleme
}

/**
 * Varlık AKTİF mi?
 * `aktif` sütunu henüz eklenmemiş (eski) kurulumlarda sütun hiç gelmez;
 * bu durumda varlık aktif kabul edilir — böylece SQL güncellemesi
 * çalıştırılmasa da sistem eskisi gibi çalışmaya devam eder.
 */
function pf_aktifMi(array $varlik): bool
{
    return !array_key_exists('aktif', $varlik) || (int) $varlik['aktif'] === 1;
}

/** Yalnızca aktif varlıkları döndürür (anahtarlar korunur) */
function pf_aktifVarliklar(array $varliklar): array
{
    return array_filter($varliklar, 'pf_aktifMi');
}

/**
 * Bir varlığın "fiyat bayatladı" eşikleri.
 * Varlığın kendi uyari_gun / kritik_gun değeri doluysa o kullanılır;
 * boşsa kullanıcının Veriler & Ayarlar'daki GENEL eşiği geçerlidir.
 * Dönüş: ['uyari' => int, 'kritik' => int, 'ozel' => bool]
 */
function pf_varlikEsik(array $varlik, array $ayarlar): array
{
    $genelU = (int) ($ayarlar['uyari_gun'] ?? 7);
    $genelK = (int) ($ayarlar['kritik_gun'] ?? 30);

    $u = isset($varlik['uyari_gun'])  && $varlik['uyari_gun']  !== null && (int) $varlik['uyari_gun']  > 0 ? (int) $varlik['uyari_gun']  : null;
    $k = isset($varlik['kritik_gun']) && $varlik['kritik_gun'] !== null && (int) $varlik['kritik_gun'] > 0 ? (int) $varlik['kritik_gun'] : null;

    $ozel = ($u !== null || $k !== null);
    $uyari  = $u ?? $genelU;
    $kritik = $k ?? $genelK;
    if ($kritik <= $uyari) $kritik = $uyari + 1;

    return ['uyari' => $uyari, 'kritik' => $kritik, 'ozel' => $ozel];
}

/* =========================================================
 *  KULLANICI KURULUMU (ilk açılışta varsayılan veriler)
 * ========================================================= */

/**
 * Kullanıcı portföy modülünü ilk kez açtığında varsayılan para birimleri,
 * kategoriler, "Gram Altın" referans varlığı ve ayar kaydını oluşturur.
 * Her şey kullanıcıya özeldir; tekrar çağrılırsa hiçbir şey yapmaz.
 */
function pf_ensureSetup(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare('SELECT user_id FROM kullanici_ayarlari WHERE user_id = :u LIMIT 1');
    $stmt->execute(['u' => $userId]);
    if ($stmt->fetch()) {
        return;
    }

    $pdo->beginTransaction();
    try {
        // Varsayılan para birimleri (kurlar 0 = "henüz girilmedi", TRY ana birim)
        $birimler = [
            ['TRY', 'Türk Lirası', '₺', 1],
            ['USD', 'ABD Doları', '$', 0],
            ['EUR', 'Euro', '€', 0],
            ['GBP', 'İngiliz Sterlini', '£', 0],
        ];
        $ins = $pdo->prepare('INSERT INTO para_birimleri (user_id, kod, ad, sembol, kur, kur_guncelleme) VALUES (:u, :k, :a, :s, :kur, NULL)');
        $ids = [];
        foreach ($birimler as $b) {
            $ins->execute(['u' => $userId, 'k' => $b[0], 'a' => $b[1], 's' => $b[2], 'kur' => $b[3]]);
            $ids[$b[0]] = (int) $pdo->lastInsertId();
        }

        // Varsayılan kategoriler
        $turler = [
            ['Kıymetli Madenler', '#C99700', 1],
            ['Yatırım Fonları',   '#2F6FED', 2],
            ['Hisse Senetleri',   '#7C3AED', 3],
            ['Kripto Paralar',    '#E8590C', 4],
            ['Döviz & Nakit',     '#0E9384', 5],
            ['Diğer',             '#64748B', 6],
        ];
        $insT = $pdo->prepare('INSERT INTO varlik_turleri (user_id, ad, renk, sira) VALUES (:u, :a, :r, :s)');
        $turIds = [];
        foreach ($turler as $t) {
            $insT->execute(['u' => $userId, 'a' => $t[0], 'r' => $t[1], 's' => $t[2]]);
            $turIds[$t[0]] = (int) $pdo->lastInsertId();
        }

        // Kıyas referansı olarak kullanılacak "Gram Altın" varlığı
        $insV = $pdo->prepare(
            'INSERT INTO varliklar (user_id, tur_id, ad, kod, renk, para_birimi_id, guncel_fiyat)
             VALUES (:u, :t, :ad, :kod, :renk, :pb, 0)'
        );
        $insV->execute([
            'u' => $userId, 't' => $turIds['Kıymetli Madenler'],
            'ad' => 'Gram Altın', 'kod' => 'XAU', 'renk' => '#C99700', 'pb' => $ids['TRY'],
        ]);
        $altinId = (int) $pdo->lastInsertId();

        $insA = $pdo->prepare(
            'INSERT INTO kullanici_ayarlari (user_id, ana_para_birimi_id, ref_altin_varlik_id, ref_usd_birim_id, uyari_gun, kritik_gun)
             VALUES (:u, :ana, :altin, :usd, 7, 30)'
        );
        $insA->execute(['u' => $userId, 'ana' => $ids['TRY'], 'altin' => $altinId, 'usd' => $ids['USD']]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/* =========================================================
 *  VERİ OKUMA
 * ========================================================= */

function pf_getAyarlar(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM kullanici_ayarlari WHERE user_id = :u LIMIT 1');
    $stmt->execute(['u' => $userId]);
    return $stmt->fetch() ?: [];
}

/** id => satır biçiminde tüm para birimleri */
function pf_getBirimler(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM para_birimleri WHERE user_id = :u ORDER BY kod');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['id']] = $r;
    }
    return $out;
}

/** id => satır biçiminde tüm kategoriler */
function pf_getTurler(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM varlik_turleri WHERE user_id = :u ORDER BY sira, ad');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['id']] = $r;
    }
    return $out;
}

/** id => satır biçiminde tüm varlıklar */
function pf_getVarliklar(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM varliklar WHERE user_id = :u ORDER BY ad');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['id']] = $r;
    }
    return $out;
}

/** Kullanıcının tüm işlemleri, varlık bazında gruplanmış ve tarih sıralı */
function pf_getIslemlerGrouped(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM varlik_islemleri WHERE user_id = :u ORDER BY tarih, id');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['varlik_id']][] = $r;
    }
    return $out;
}

/** Bir para biriminin kuru (1 birim = X ana birim). Ana birim için daima 1. */
function pf_kur(array $birimler, array $ayarlar, ?int $birimId): float
{
    if ($birimId === null || !isset($birimler[$birimId])) {
        return 0.0;
    }
    if ((int) ($ayarlar['ana_para_birimi_id'] ?? 0) === $birimId) {
        return 1.0;
    }
    return (float) $birimler[$birimId]['kur'];
}

/**
 * Varlığın etkin birim fiyatı (kendi para biriminde).
 * Döviz varlıklarında (bagli_para_birimi_id dolu) fiyat = bağlı birimin kuru
 * ve fiyat para birimi ana birimdir.
 */
function pf_varlikFiyat(array $varlik, array $birimler, array $ayarlar): float
{
    $bagli = $varlik['bagli_para_birimi_id'];
    if (!empty($bagli)) {
        return pf_kur($birimler, $ayarlar, (int) $bagli);
    }
    return (float) $varlik['guncel_fiyat'];
}

/** Varlığın fiyat güncelleme zamanı (döviz varlıklarında bağlı kurun zamanı) */
function pf_varlikFiyatZamani(array $varlik, array $birimler): ?string
{
    $bagli = $varlik['bagli_para_birimi_id'];
    if (!empty($bagli) && isset($birimler[(int) $bagli])) {
        return $birimler[(int) $bagli]['kur_guncelleme'];
    }
    return $varlik['fiyat_guncelleme'];
}

/* =========================================================
 *  PORTFÖY HESAPLARI (ağırlıklı ortalama maliyet)
 * ========================================================= */

/**
 * Bir varlığın işlem listesinden özet istatistik üretir.
 * Dönen alanlar (varlığın KENDİ para biriminde):
 *   miktar, ortMaliyet, toplamMaliyet, gerceklesenKZ
 * Kıyas için (işlem anındaki karşılıklar, net = alış − satış):
 *   netAna, netUsd, netAltin ve eksik veri bayrakları
 * İŞLEM GÜNÜ MALİYETİ (kalan pozisyon, ağırlıklı ortalama; GÜNCEL kurla DEĞİL,
 * her alışın o gün kaydedilen karşılığıyla):
 *   maliyetAnaTarihli / ortMaliyetAnaTarihli : ana birim
 *   maliyetUsd / ortMaliyetUsd               : dolar
 *   ortAlisKuru                              : ana birim / dolar (alış günlerinin ağırlıklı ort. kuru)
 *   usdKapsam / anaKapsam                    : kalan miktarın kaçının karşılığı biliniyor (0..1)
 */
function pf_hesaplaVarlik(array $islemler): array
{
    $qty = 0.0; $avg = 0.0; $cost = 0.0; $realized = 0.0;
    $netAna = 0.0; $netUsd = 0.0; $netAltin = 0.0;
    $eksikAna = false; $eksikUsd = false; $eksikAltin = false;
    $ilkTarih = null;
    // Kalan pozisyonun işlem günü maliyeti: tutar + o tutarın kapsadığı miktar
    $dA = 0.0; $dAq = 0.0;            // ana birim karşılığı olan alışlar
    $dU = 0.0; $dUq = 0.0;            // dolar karşılığı olan alışlar
    $dBa = 0.0; $dBu = 0.0;           // ikisi birden olan alışlar (ortalama kur için)

    foreach ($islemler as $t) {
        $m = (float) $t['miktar'];
        $f = (float) $t['birim_fiyat'];
        if ($ilkTarih === null) $ilkTarih = $t['tarih'];

        if ($t['tip'] === 'alis') {
            $cost += $m * $f;
            $qty  += $m;
            $avg = $qty > 0 ? $cost / $qty : 0.0;
            $hA = $t['karsilik_ana'] !== null && (float) $t['karsilik_ana'] > 0;
            $hU = $t['karsilik_usd'] !== null && (float) $t['karsilik_usd'] > 0;
            if ($hA) { $dA += (float) $t['karsilik_ana']; $dAq += $m; }
            if ($hU) { $dU += (float) $t['karsilik_usd']; $dUq += $m; }
            if ($hA && $hU) { $dBa += (float) $t['karsilik_ana']; $dBu += (float) $t['karsilik_usd']; }
        } else {
            // Satılan oran kadar işlem günü maliyetini düş (ağırlıklı ortalama yöntemi)
            if ($qty > 1e-12) {
                $kalan = 1 - min(1.0, $m / $qty);
                $dA *= $kalan; $dAq *= $kalan; $dU *= $kalan; $dUq *= $kalan; $dBa *= $kalan; $dBu *= $kalan;
            }
            $realized += $m * ($f - $avg);
            $qty -= $m;
            $cost = $qty > 0 ? $qty * $avg : 0.0;
            if ($qty <= 0) { $avg = $qty < -1e-9 ? $avg : 0.0; }
        }

        $sign = $t['tip'] === 'alis' ? 1 : -1;
        if ($t['karsilik_ana']   !== null) $netAna   += $sign * (float) $t['karsilik_ana'];   else $eksikAna = true;
        if ($t['karsilik_usd']   !== null) $netUsd   += $sign * (float) $t['karsilik_usd'];   else $eksikUsd = true;
        if ($t['karsilik_altin'] !== null) $netAltin += $sign * (float) $t['karsilik_altin']; else $eksikAltin = true;
    }

    return [
        'miktar'        => $qty,
        'ortMaliyet'    => $avg,
        'toplamMaliyet' => $cost,
        'gerceklesenKZ' => $realized,
        'netAna'        => $netAna,
        'netUsd'        => $netUsd,
        'netAltin'      => $netAltin,
        'eksikAna'      => $eksikAna,
        'eksikUsd'      => $eksikUsd,
        'eksikAltin'    => $eksikAltin,
        'ilkTarih'      => $ilkTarih,
        'islemSayisi'   => count($islemler),
        // İşlem günü maliyeti (kalan pozisyon)
        'maliyetAnaTarihli'    => $qty > 1e-9 ? $dA : 0.0,
        'ortMaliyetAnaTarihli' => ($qty > 1e-9 && $dAq > 1e-12) ? $dA / $dAq : null,
        'anaKapsam'            => ($qty > 1e-9) ? min(1.0, $dAq / $qty) : 1.0,
        'maliyetUsd'           => $qty > 1e-9 ? $dU : 0.0,
        'ortMaliyetUsd'        => ($qty > 1e-9 && $dUq > 1e-12) ? $dU / $dUq : null,
        'usdKapsam'            => ($qty > 1e-9) ? min(1.0, $dUq / $qty) : 1.0,
        'ortAlisKuru'          => ($qty > 1e-9 && $dBu > 1e-12) ? $dBa / $dBu : null,
    ];
}

/**
 * Tüm portföyü hesaplar: her varlık için değer, maliyet, K/Z ve kıyas verileri.
 * Dönüş: ['varliklar' => [id => satır+hesap], 'toplam' => [...]]
 */
function pf_portfoy(PDO $pdo, int $userId, array $varliklar, array $birimler, array $turler, array $ayarlar, ?array $islemler = null): array
{
    if ($islemler === null) {
        $islemler = pf_getIslemlerGrouped($pdo, $userId);
    }
    $uyariGun  = (int) ($ayarlar['uyari_gun'] ?? 7);
    $kritikGun = (int) ($ayarlar['kritik_gun'] ?? 30);

    $usdRefIdP = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    $usdKurP   = pf_usdKur($birimler, $ayarlar);   // güncel: 1 dolar = X ana birim

    $rows = [];
    $topDeger = 0.0; $topNetAna = 0.0; $topGerceklesenAna = 0.0;
    $topNetUsd = 0.0; $topNetAltin = 0.0;
    $topEksikAna = false; $topEksikUsd = false; $topEksikAltin = false;
    $topKomisyon = 0.0; $topStopaj = 0.0;

    foreach ($varliklar as $id => $v) {
        $stats = pf_hesaplaVarlik($islemler[$id] ?? []);
        $fiyat = pf_varlikFiyat($v, $birimler, $ayarlar);
        $kur   = !empty($v['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $v['para_birimi_id']);

        $degerKendi = $stats['miktar'] * $fiyat;              // kendi biriminde
        $degerAna   = $degerKendi * $kur;                     // ana birimde (BRÜT)
        $maliyetAna = $stats['toplamMaliyet'] * $kur;         // güncel kurla (yaklaşık)
        $kzKendi    = $stats['miktar'] * ($fiyat - $stats['ortMaliyet']);
        $kzAna      = $kzKendi * $kur;
        $kzPct      = $stats['toplamMaliyet'] > 0 ? ($kzKendi / $stats['toplamMaliyet']) * 100 : null;

        // --- Komisyon (alış-satış makası) ve stopaj (kâr vergisi) ---
        // Girdiğiniz güncel fiyat REFERANS/piyasa fiyatıdır; bugün bozdursanız
        // komisyon kadar altında bir fiyata alınırsınız. Alış işlemlerini zaten
        // ödediğiniz gerçek fiyattan girdiğiniz için komisyon MALİYETE eklenmez.
        $net = pf_netDeger($degerAna, $maliyetAna, $v);

        // --- Dolar cinsinden maliyet / değer / K/Z ---
        // Maliyet: her alışın O GÜN kaydedilen dolar karşılığı (güncel kurla değil).
        // Varlık zaten dolar cinsindense (örn. BTC/USD) maliyet doğrudan kendi fiyatıdır.
        $usdBirimli = $usdRefIdP > 0 && empty($v['bagli_para_birimi_id']) && (int) $v['para_birimi_id'] === $usdRefIdP;
        if ($usdBirimli) {
            $stats['maliyetUsd']    = $stats['toplamMaliyet'];
            $stats['ortMaliyetUsd'] = $stats['miktar'] > 1e-9 ? $stats['ortMaliyet'] : null;
            $stats['usdKapsam']     = 1.0;
        }
        $degerUsd = $usdKurP > 0 ? $degerAna / $usdKurP : null;
        $usdTam   = $stats['miktar'] > 1e-9 && $stats['usdKapsam'] >= 0.999 && $stats['maliyetUsd'] > 0;
        $kzUsd    = ($usdTam && $degerUsd !== null) ? $degerUsd - $stats['maliyetUsd'] : null;
        $kzUsdPct = ($kzUsd !== null) ? $kzUsd / $stats['maliyetUsd'] * 100 : null;
        // 1 adetin ŞİMDİKİ dolar fiyatı ve ortalama dolar maliyete göre farkı
        $guncelUsdBirim = ($usdKurP > 0 && $fiyat > 0) ? ($fiyat * $kur) / $usdKurP : null;
        $usdFarkPct = ($guncelUsdBirim !== null && $stats['miktar'] > 1e-9 && $stats['ortMaliyetUsd'] !== null && $stats['ortMaliyetUsd'] > 0)
            ? ($guncelUsdBirim / $stats['ortMaliyetUsd'] - 1) * 100 : null;
        // Referans (gram) altın varlığı: dolar değerleri ons olarak da gösterilir
        $onsCarpan = ($id === (int) ($ayarlar['ref_altin_varlik_id'] ?? 0)) ? 31.1034768 : null;

        $topKomisyon += $net['komisyon'];
        $topStopaj   += $net['stopaj'];

        $zaman = pf_varlikFiyatZamani($v, $birimler);
        $gun   = pf_daysSince($zaman);
        // Ana para birimine bağlı nakit varlıkların "fiyatı" tanım gereği 1'dir; asla bayatlamaz
        if (!empty($v['bagli_para_birimi_id']) && (int) $v['bagli_para_birimi_id'] === (int) ($ayarlar['ana_para_birimi_id'] ?? 0)) {
            $gun = 0;
        }
        // Bayatlık eşiği: varlığa özel değer varsa o, yoksa genel ayar
        $esik = pf_varlikEsik($v, $ayarlar);

        $rows[$id] = array_merge($v, $stats, [
            'fiyat'        => $fiyat,
            'kur'          => $kur,
            'degerKendi'   => $degerKendi,
            'degerAna'     => $degerAna,
            'degerUsd'     => $degerUsd,
            'guncelUsdBirim' => $guncelUsdBirim,
            'usdFarkPct'   => $usdFarkPct,
            'onsCarpan'    => $onsCarpan,
            'kzUsd'        => $kzUsd,
            'kzUsdPct'     => $kzUsdPct,
            'usdBirimli'   => $usdBirimli,
            'maliyetAna'   => $maliyetAna,
            'kzKendi'      => $kzKendi,
            'kzAna'        => $kzAna,
            'kzPct'        => $kzPct,
            'fiyatZamani'  => $zaman,
            'fiyatGun'     => $gun,
            'bayat'        => pf_staleLevel($gun, $esik['uyari'], $esik['kritik']),
            'esikUyari'    => $esik['uyari'],
            'esikKritik'   => $esik['kritik'],
            'esikOzel'     => $esik['ozel'],
            'aktifMi'      => pf_aktifMi($v),
            'turAd'        => $turler[(int) $v['tur_id']]['ad'] ?? '—',
            'turRenk'      => $turler[(int) $v['tur_id']]['renk'] ?? '#64748B',
            'birimKod'     => $birimler[(int) $v['para_birimi_id']]['kod'] ?? '?',
            // Komisyon / stopaj sonrası (bugün bozdurma senaryosu)
            'komisyonOran' => $net['komisyonOran'],
            'stopajOran'   => $net['stopajOran'],
            'komisyonAna'  => $net['komisyon'],
            'stopajAna'    => $net['stopaj'],
            'degerNetAna'  => $net['net'],        // komisyon düşülmüş değer
            'eleGecenAna'  => $net['eleGecen'],   // komisyon + stopaj düşülmüş
            'kzNetAna'     => $net['kzNet'],      // net K/Z (tüm kesintiler sonrası)
            'kzNetPct'     => $net['kzNetPct'],
        ]);

        $topDeger += $degerAna;
        $topNetAna += $stats['netAna'];
        $topNetUsd += $stats['netUsd'];
        $topNetAltin += $stats['netAltin'];
        $topGerceklesenAna += $stats['gerceklesenKZ'] * $kur;
        if ($stats['eksikAna'])   $topEksikAna = true;
        if ($stats['eksikUsd'])   $topEksikUsd = true;
        if ($stats['eksikAltin']) $topEksikAltin = true;
    }

    return [
        'varliklar' => $rows,
        'toplam' => [
            'deger'          => $topDeger,
            'netAna'         => $topNetAna,
            'netUsd'         => $topNetUsd,
            'netAltin'       => $topNetAltin,
            'gerceklesenAna' => $topGerceklesenAna,
            'eksikAna'       => $topEksikAna,
            'eksikUsd'       => $topEksikUsd,
            'eksikAltin'     => $topEksikAltin,
            // Kesintiler (bugün tamamını bozdurma senaryosu)
            'komisyon'       => $topKomisyon,
            'stopaj'         => $topStopaj,
            'degerNet'       => $topDeger - $topKomisyon,
            'eleGecen'       => $topDeger - $topKomisyon - $topStopaj,
            'kesintiVar'     => ($topKomisyon + $topStopaj) > 1e-9,
        ],
    ];
}

/**
 * KOMİSYON + STOPAJ SONRASI NET DEĞER
 *
 * Mantık (kullanıcı senaryosu: kuyumcu örneği):
 *   - Sisteme girdiğiniz "güncel fiyat" REFERANS/piyasa fiyatıdır
 *     (örn. gram altın 6.000 TL).
 *   - Bugün bozdurmak isterseniz alıcı, komisyon oranı kadar ALTINDA bir
 *     fiyat verir (%3 → 5.820 TL). Net değer bu fiyattan hesaplanır.
 *   - Alış işlemlerini zaten ödediğiniz GERÇEK fiyattan (kuyumcunun satış
 *     fiyatı) girdiğiniz için komisyon maliyete AYRICA eklenmez —
 *     iki kez saymamak için.
 *   - Stopaj yalnızca KÂRDAN kesilir; ana parayı etkilemez, zararda 0'dır.
 *     Kâr, komisyon düşüldükten SONRAKİ kâra göre hesaplanır (gerçek
 *     durumda da vergi, elinize geçen tutar üzerinden doğar).
 *
 * @param float $degerAnaBrut Varlığın ana birim cinsinden brüt değeri
 * @param float $maliyetAna   Ana birim cinsinden maliyet
 * @param array $varlik       varliklar satırı (komisyon_oran / stopaj_oran)
 */
function pf_netDeger(float $degerAnaBrut, float $maliyetAna, array $varlik): array
{
    $kOran = max(0.0, (float) ($varlik['komisyon_oran'] ?? 0));
    $sOran = max(0.0, (float) ($varlik['stopaj_oran'] ?? 0));

    $komisyon = $degerAnaBrut > 0 ? $degerAnaBrut * ($kOran / 100) : 0.0;
    $net      = $degerAnaBrut - $komisyon;          // bozdurunca eline geçen brüt
    $kzNet    = $net - $maliyetAna;                 // komisyon sonrası kâr/zarar
    $stopaj   = $kzNet > 0 ? $kzNet * ($sOran / 100) : 0.0;
    $eleGecen = $net - $stopaj;                     // tüm kesintiler sonrası

    return [
        'komisyonOran' => $kOran,
        'stopajOran'   => $sOran,
        'komisyon'     => $komisyon,
        'stopaj'       => $stopaj,
        'net'          => $net,
        'eleGecen'     => $eleGecen,
        'kzNet'        => $eleGecen - $maliyetAna,
        'kzNetPct'     => $maliyetAna > 0 ? (($eleGecen - $maliyetAna) / $maliyetAna) * 100 : null,
    ];
}

/* =========================================================
 *  ENFLASYON
 * ========================================================= */

/** [birimId]['YYYY-MM'] => aylık oran % biçiminde tüm enflasyon verisi */
function pf_enflasyonVerisi(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT para_birimi_id, yil, ay, oran FROM enflasyon WHERE user_id = :u ORDER BY yil, ay');
    $stmt->execute(['u' => $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $key = sprintf('%04d-%02d', $r['yil'], $r['ay']);
        $out[(int) $r['para_birimi_id']][$key] = (float) $r['oran'];
    }
    return $out;
}

/**
 * fromYm ("YYYY-MM") ayından SONRAKİ aydan toYm dahil olmak üzere bileşik
 * enflasyon katsayısı: ∏(1 + oran/100). Girilmeyen aylar %0 kabul edilir.
 */
function pf_enfKatsayi(array $seri, string $fromYm, string $toYm): float
{
    if ($fromYm >= $toYm) return 1.0;
    [$y, $m] = array_map('intval', explode('-', $fromYm));
    $katsayi = 1.0;
    while (true) {
        $m++;
        if ($m > 12) { $m = 1; $y++; }
        $ym = sprintf('%04d-%02d', $y, $m);
        if ($ym > $toYm) break;
        if (isset($seri[$ym])) {
            $katsayi *= 1 + $seri[$ym] / 100;
        }
        if ($y > 2200) break; // güvenlik
    }
    return $katsayi;
}

/**
 * İşlemlerin karşılıklarını (ana/USD) enflasyona göre bugüne taşıyıp
 * net reel yatırılan tutarı döndürür. karsilikAlan: 'karsilik_ana' | 'karsilik_usd'
 */
function pf_reelNetYatirim(array $islemler, array $seri, string $karsilikAlan, ?string $hedefYm = null): array
{
    $net = 0.0; $eksik = false;
    // Maliyetler hangi aya taşınacak? Boşsa bu ay (normal kullanım);
    // dönemsel raporlarda o dönemin son ayı verilir.
    $nowYm = ($hedefYm !== null && preg_match('/^\d{4}-\d{2}$/', $hedefYm)) ? $hedefYm : date('Y-m');
    foreach ($islemler as $t) {
        if ($t[$karsilikAlan] === null) { $eksik = true; continue; }
        $txYm = substr($t['tarih'], 0, 7);
        $katsayi = pf_enfKatsayi($seri, $txYm, $nowYm);
        $sign = $t['tip'] === 'alis' ? 1 : -1;
        $net += $sign * (float) $t[$karsilikAlan] * $katsayi;
    }
    return ['net' => $net, 'eksik' => $eksik];
}

/**
 * SEÇİM (ALT KÜME) TOPLAMI
 *
 * pf_portfoy'un ürettiği satırlardan istenen bir alt küme için — örneğin
 * yalnızca "Yatırım Fonları" kategorisi — portföy toplamıyla AYNI yapıda
 * bir toplam üretir. Böylece pf_kiyas gibi mevcut motorlar, hiç
 * değiştirilmeden alt küme üzerinde de çalıştırılabilir.
 *
 * @param array $rows pf_portfoy()['varliklar'] içinden seçilmiş satırlar
 */
function pf_altToplam(array $rows): array
{
    $t = [
        'deger' => 0.0, 'netAna' => 0.0, 'netUsd' => 0.0, 'netAltin' => 0.0,
        'gerceklesenAna' => 0.0, 'maliyetAna' => 0.0,
        'eksikAna' => false, 'eksikUsd' => false, 'eksikAltin' => false,
        'komisyon' => 0.0, 'stopaj' => 0.0, 'varlikSayisi' => 0,
    ];

    foreach ($rows as $r) {
        $t['deger']          += (float) $r['degerAna'];
        $t['netAna']         += (float) $r['netAna'];
        $t['netUsd']         += (float) $r['netUsd'];
        $t['netAltin']       += (float) $r['netAltin'];
        $t['maliyetAna']     += (float) $r['maliyetAna'];
        $t['gerceklesenAna'] += (float) $r['gerceklesenKZ'] * (float) $r['kur'];
        $t['komisyon']       += (float) $r['komisyonAna'];
        $t['stopaj']         += (float) $r['stopajAna'];
        if (!empty($r['eksikAna']))   $t['eksikAna']   = true;
        if (!empty($r['eksikUsd']))   $t['eksikUsd']   = true;
        if (!empty($r['eksikAltin'])) $t['eksikAltin'] = true;
        if ((float) $r['miktar'] > 1e-12) $t['varlikSayisi']++;
    }

    $t['degerNet']   = $t['deger'] - $t['komisyon'];
    $t['eleGecen']   = $t['degerNet'] - $t['stopaj'];
    $t['kesintiVar'] = ($t['komisyon'] + $t['stopaj']) > 1e-9;

    return $t;
}

/**
 * BAŞABAŞ FİYAT (break-even)
 *
 * "Bu varlıkta zarar etmeden çıkabilmem için birim fiyatın kaç olması
 * gerekir?" sorusunun cevabı. Satarken komisyon/makas kadar altında bir
 * fiyat aldığınız için başabaş noktası ortalama maliyetin biraz ÜSTÜNDEDİR.
 * Başabaşta kâr sıfır olduğundan stopaj doğmaz; bu yüzden hesaba girmez.
 *
 *   ortalama maliyet / (1 − komisyon%)
 */
function pf_basabasFiyat(array $r): ?float
{
    $ort = (float) ($r['ortMaliyet'] ?? 0);
    if ($ort <= 0 || (float) ($r['miktar'] ?? 0) <= 1e-12) {
        return null;
    }
    $k = max(0.0, min(99.9, (float) ($r['komisyonOran'] ?? 0)));
    return $ort / (1 - $k / 100);
}

/* =========================================================
 *  KIYAS MOTORU
 *  Bir varlığın (veya portföyün) getirisini 5 farklı pencereden hesaplar:
 *  1) Nominal (ana birim)          4) USD bazında reel (USD enflasyonu)
 *  2) Reel (ana birim enflasyonu)  5) Altın bazında (gram altın)
 *  3) USD bazında (nominal)
 *  Her metrik: bugünkü değer vs. işlem anındaki karşılıklar üzerinden.
 * ========================================================= */

/**
 * @param float $degerAna     Bugünkü toplam değer (ana birim)
 * @param array $islemler     Varlığın (veya tüm portföyün) işlem listesi
 * @param array $stats        pf_hesaplaVarlik çıktısı ya da toplamlar
 *                            (netAna/netUsd/netAltin + eksik bayrakları)
 * @param float $usdKur       Güncel USD kuru (ana birim), 0 = yok
 * @param float $altinFiyatAna Güncel gram altın fiyatı (ana birim), 0 = yok
 * @param array $enfAna       Ana birimin aylık enflasyon serisi
 * @param array $enfUsd       USD'nin aylık enflasyon serisi
 * Dönüş: her metrik için ['pct' => ?float, 'not' => ?string]
 */
function pf_kiyas(float $degerAna, array $islemler, array $stats, float $usdKur, float $altinFiyatAna, array $enfAna, array $enfUsd, ?string $hedefYm = null): array
{
    $out = [];

    // 1) Nominal
    if ($stats['netAna'] > 0 && !$stats['eksikAna']) {
        $out['nominal'] = ['pct' => ($degerAna - $stats['netAna']) / $stats['netAna'] * 100, 'not' => null];
    } else {
        $out['nominal'] = ['pct' => null, 'not' => $stats['eksikAna'] ? 'eksik karşılık verisi' : 'net yatırım yok'];
    }

    // 2) Reel (ana birim enflasyonu)
    if (!$stats['eksikAna']) {
        $reel = pf_reelNetYatirim($islemler, $enfAna, 'karsilik_ana', $hedefYm);
        if ($reel['net'] > 0 && !$reel['eksik']) {
            $out['reel'] = ['pct' => ($degerAna - $reel['net']) / $reel['net'] * 100,
                            'not' => empty($enfAna) ? 'enflasyon verisi girilmemiş' : null];
        } else {
            $out['reel'] = ['pct' => null, 'not' => 'net yatırım yok'];
        }
    } else {
        $out['reel'] = ['pct' => null, 'not' => 'eksik karşılık verisi'];
    }

    // 3) USD bazında nominal
    if ($usdKur > 0 && $stats['netUsd'] > 0 && !$stats['eksikUsd']) {
        $degerUsd = $degerAna / $usdKur;
        $out['usd'] = ['pct' => ($degerUsd - $stats['netUsd']) / $stats['netUsd'] * 100, 'not' => null];
    } else {
        $not = $usdKur <= 0 ? 'USD kuru girilmemiş' : ($stats['eksikUsd'] ? 'eksik karşılık verisi' : 'net yatırım yok');
        $out['usd'] = ['pct' => null, 'not' => $not];
    }

    // 4) USD bazında reel (USD enflasyonu)
    if ($usdKur > 0 && !$stats['eksikUsd']) {
        $reelUsd = pf_reelNetYatirim($islemler, $enfUsd, 'karsilik_usd', $hedefYm);
        if ($reelUsd['net'] > 0 && !$reelUsd['eksik']) {
            $degerUsd = $degerAna / $usdKur;
            $out['usdReel'] = ['pct' => ($degerUsd - $reelUsd['net']) / $reelUsd['net'] * 100,
                               'not' => empty($enfUsd) ? 'USD enflasyonu girilmemiş' : null];
        } else {
            $out['usdReel'] = ['pct' => null, 'not' => 'net yatırım yok'];
        }
    } else {
        $out['usdReel'] = ['pct' => null, 'not' => $usdKur <= 0 ? 'USD kuru girilmemiş' : 'eksik karşılık verisi'];
    }

    // 5) Altın bazında
    if ($altinFiyatAna > 0 && $stats['netAltin'] > 0 && !$stats['eksikAltin']) {
        $degerAltin = $degerAna / $altinFiyatAna;
        $out['altin'] = ['pct' => ($degerAltin - $stats['netAltin']) / $stats['netAltin'] * 100, 'not' => null];
    } else {
        $not = $altinFiyatAna <= 0 ? 'altın referans fiyatı girilmemiş' : ($stats['eksikAltin'] ? 'eksik karşılık verisi' : 'net yatırım yok');
        $out['altin'] = ['pct' => null, 'not' => $not];
    }

    return $out;
}

/* =========================================================
 *  FİYAT GEÇMİŞİ + ZAMAN SERİSİ
 * ========================================================= */

/** Fiyat/kur güncellemesini geçmiş tablosuna işler */
function pf_logFiyat(PDO $pdo, int $userId, ?int $varlikId, ?int $birimId, float $fiyat, ?string $tarih = null): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO fiyat_gecmisi (user_id, varlik_id, para_birimi_id, fiyat, tarih)
         VALUES (:u, :v, :b, :f, :t)'
    );
    $stmt->execute([
        'u' => $userId, 'v' => $varlikId, 'b' => $birimId,
        'f' => $fiyat, 't' => $tarih ?: date('Y-m-d H:i:s'),
    ]);
}

/**
 * Portföyün ana birim cinsinden değer zaman serisini üretir.
 * Fiyat geçmişi + işlem tarihlerinin birleşiminden gün gün ilerler;
 * her günde o güne kadar bilinen son fiyat/kur ve o günkü miktar kullanılır.
 * Dönüş: [['t' => 'Y-m-d', 'v' => float], ...] (en fazla ~200 nokta)
 */
function pf_zamanSerisi(PDO $pdo, int $userId, array $varliklar, array $birimler, array $ayarlar): array
{
    $anaId = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);

    // Fiyat geçmişi (gün bazında son değer)
    $stmt = $pdo->prepare('SELECT varlik_id, para_birimi_id, fiyat, DATE(tarih) AS gun FROM fiyat_gecmisi WHERE user_id = :u ORDER BY tarih');
    $stmt->execute(['u' => $userId]);
    $vFiyat = []; // [varlikId][gun] = fiyat
    $bKur   = []; // [birimId][gun] = kur
    $gunler = [];
    foreach ($stmt->fetchAll() as $r) {
        $g = $r['gun'];
        if ($r['varlik_id'] !== null) {
            $vFiyat[(int) $r['varlik_id']][$g] = (float) $r['fiyat'];
        } elseif ($r['para_birimi_id'] !== null) {
            $bKur[(int) $r['para_birimi_id']][$g] = (float) $r['fiyat'];
        }
        $gunler[$g] = true;
    }

    // İşlemler
    $stmt = $pdo->prepare('SELECT varlik_id, tip, miktar, tarih FROM varlik_islemleri WHERE user_id = :u ORDER BY tarih, id');
    $stmt->execute(['u' => $userId]);
    $txByVarlik = [];
    foreach ($stmt->fetchAll() as $r) {
        $txByVarlik[(int) $r['varlik_id']][] = $r;
        $gunler[$r['tarih']] = true;
    }

    if (empty($txByVarlik)) {
        return [];
    }

    $gunler[date('Y-m-d')] = true;
    $gunler = array_keys($gunler);
    sort($gunler);

    // Nokta sayısını sınırla (ilk ve son gün korunur)
    $max = 200;
    if (count($gunler) > $max) {
        $adim = count($gunler) / $max;
        $sec = [];
        for ($i = 0; $i < $max; $i++) {
            $sec[] = $gunler[(int) floor($i * $adim)];
        }
        $sec[] = end($gunler);
        $gunler = array_values(array_unique($sec));
    }

    // Fiyat/kur/miktar imleçleri
    $seri = [];
    $qty = []; $txIdx = []; $lastFiyat = []; $lastKur = [];
    foreach ($txByVarlik as $vid => $_) { $qty[$vid] = 0.0; $txIdx[$vid] = 0; }

    foreach ($gunler as $g) {
        // miktarları ilerlet
        foreach ($txByVarlik as $vid => $txs) {
            while ($txIdx[$vid] < count($txs) && $txs[$txIdx[$vid]]['tarih'] <= $g) {
                $t = $txs[$txIdx[$vid]];
                $qty[$vid] += ($t['tip'] === 'alis' ? 1 : -1) * (float) $t['miktar'];
                $txIdx[$vid]++;
            }
        }
        // fiyat/kur güncelle
        foreach ($vFiyat as $vid => $noktalar) {
            if (isset($noktalar[$g])) $lastFiyat[$vid] = $noktalar[$g];
        }
        foreach ($bKur as $bid => $noktalar) {
            if (isset($noktalar[$g])) $lastKur[$bid] = $noktalar[$g];
        }

        $toplam = 0.0;
        foreach ($txByVarlik as $vid => $_) {
            if ($qty[$vid] <= 1e-12 || !isset($varliklar[$vid])) continue;
            $v = $varliklar[$vid];
            $bagli = $v['bagli_para_birimi_id'];
            if (!empty($bagli)) {
                $bagli = (int) $bagli;
                $fiyat = $lastKur[$bagli] ?? (float) ($birimler[$bagli]['kur'] ?? 0);
                $kur = 1.0;
            } else {
                $fiyat = $lastFiyat[$vid] ?? null;
                if ($fiyat === null) continue;
                $pbId = (int) $v['para_birimi_id'];
                $kur = $pbId === $anaId ? 1.0 : ($lastKur[$pbId] ?? (float) ($birimler[$pbId]['kur'] ?? 0));
            }
            $toplam += $qty[$vid] * $fiyat * $kur;
        }
        $seri[] = ['t' => $g, 'v' => round($toplam, 2)];
    }

    // Değersiz baş noktaları at
    while (!empty($seri) && $seri[0]['v'] <= 0) {
        array_shift($seri);
    }
    return $seri;
}

/* =========================================================
 *  İŞLEM KARŞILIK HESAPLARI (kayıt anında otomatik doldurma)
 * ========================================================= */

/**
 * İşlem tutarının ana birim / USD / gram altın karşılıklarını GÜNCEL
 * verilerle hesaplar.
 * NOT: İşlem kaydında artık pf_karsilikTarihli() kullanılır (geçmiş tarihli
 * işlemlerde o günkü kur/fiyatları da dikkate alır). Bu fonksiyon, yalnızca
 * güncel değerler istendiğinde kullanılabilir.
 * Dönüş: ['ana' => ?float, 'usd' => ?float, 'altin' => ?float]
 */
function pf_karsilikHesapla(float $miktar, float $birimFiyat, array $varlik, array $varliklar, array $birimler, array $ayarlar): array
{
    $tutarKendi = $miktar * $birimFiyat;
    $kur = !empty($varlik['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $varlik['para_birimi_id']);
    $ana = $kur > 0 ? $tutarKendi * $kur : null;

    $usd = null;
    $usdId = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    if ($ana !== null && $usdId) {
        $usdKur = pf_kur($birimler, $ayarlar, $usdId);
        if ($usdKur > 0) $usd = $ana / $usdKur;
    }

    $altin = null;
    $altinVid = (int) ($ayarlar['ref_altin_varlik_id'] ?? 0);
    if ($ana !== null && $altinVid && isset($varliklar[$altinVid])) {
        $av = $varliklar[$altinVid];
        $aFiyat = pf_varlikFiyat($av, $birimler, $ayarlar);
        $aKur = !empty($av['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $av['para_birimi_id']);
        $aFiyatAna = $aFiyat * $aKur;
        if ($aFiyatAna > 0) $altin = $ana / $aFiyatAna;
    }

    return ['ana' => $ana, 'usd' => $usd, 'altin' => $altin];
}

/**
 * GEÇMİŞ TARİHLİ işlem için karşılıkları hesaplar.
 * Kullanıcı "karşılık"ları değil, işlem GÜNÜNDEKİ fiyatları girer:
 *   $tUsd   : o tarihte 1 USD (referans birim) kaç ANA birim idi
 *   $tAltin : o tarihte 1 gram altın (referans varlık) kaç ANA birim idi
 *   $tKur   : o tarihte varlığın kote edildiği birim kaç ANA birim idi
 *             (varlık zaten ana birimde fiyatlanıyorsa gerekmez)
 * Girilmeyen her değer için GÜNCEL kur/fiyat kullanılır.
 * Dönüş: pf_karsilikHesapla ile aynı biçim + kullanılan kurlar.
 */
function pf_karsilikTarihli(
    float $miktar,
    float $birimFiyat,
    array $varlik,
    array $varliklar,
    array $birimler,
    array $ayarlar,
    ?float $tUsd = null,
    ?float $tAltin = null,
    ?float $tKur = null
): array {
    $tutarKendi = $miktar * $birimFiyat;

    $anaId  = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
    $usdId  = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    // Döviz/nakit varlıklarında fiyat zaten ana birim cinsindendir
    $koteId = !empty($varlik['bagli_para_birimi_id']) ? $anaId : (int) ($varlik['para_birimi_id'] ?? 0);

    // 1) Varlığın kote birimi -> ana birim kuru (işlem günü)
    if ($tKur !== null && $tKur > 0) {
        $kur = $tKur;                                   // kullanıcı elle girdi
    } elseif ($anaId && $koteId === $anaId) {
        $kur = 1.0;                                     // zaten ana birim
    } elseif ($usdId && $koteId === $usdId && $tUsd !== null && $tUsd > 0) {
        $kur = $tUsd;                                   // varlık USD kote: o günkü dolar kuru
    } else {
        $kur = !empty($varlik['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, $koteId);
    }
    $ana = $kur > 0 ? $tutarKendi * $kur : null;

    // 2) O günkü dolar kuru (yoksa güncel)
    $usdKur = ($tUsd !== null && $tUsd > 0) ? $tUsd : pf_usdKur($birimler, $ayarlar);
    $usd = ($ana !== null && $usdKur > 0) ? $ana / $usdKur : null;

    // 3) O günkü gram altın fiyatı (yoksa güncel referans altın fiyatı)
    $altinFiyat = ($tAltin !== null && $tAltin > 0) ? $tAltin : pf_altinFiyatAna($varliklar, $birimler, $ayarlar);
    $altin = ($ana !== null && $altinFiyat > 0) ? $ana / $altinFiyat : null;

    return [
        'ana' => $ana, 'usd' => $usd, 'altin' => $altin,
        'kurKullanilan' => $kur, 'usdKullanilan' => $usdKur, 'altinKullanilan' => $altinFiyat,
    ];
}

/** Referans altın varlığının güncel ana birim fiyatı (yoksa 0) */
function pf_altinFiyatAna(array $varliklar, array $birimler, array $ayarlar): float
{
    $vid = (int) ($ayarlar['ref_altin_varlik_id'] ?? 0);
    if (!$vid || !isset($varliklar[$vid])) return 0.0;
    $v = $varliklar[$vid];
    $kur = !empty($v['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $v['para_birimi_id']);
    return pf_varlikFiyat($v, $birimler, $ayarlar) * $kur;
}

/** Referans USD biriminin güncel kuru (yoksa 0) */
function pf_usdKur(array $birimler, array $ayarlar): float
{
    $usdId = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    return $usdId ? pf_kur($birimler, $ayarlar, $usdId) : 0.0;
}

/* =========================================================
 *  GEÇMİŞ TARİH ANLIK GÖRÜNTÜSÜ ("şu tarihte portföyüm nasıldı?")
 *
 *  Belirli bir GÜN itibarıyla: hangi varlıktan ne kadar vardı, o günkü
 *  birim fiyatı neydi, ana para birimi cinsinden değeri neydi.
 *  Fiyat/kur olarak, o güne kadar KAYDEDİLMİŞ son değer kullanılır
 *  (fiyat_gecmisi tablosu — hem elle güncellemeler hem işlem fiyatları).
 *  O tarihten önce hiç fiyat kaydı yoksa, bilinen EN ESKİ fiyat
 *  "tahmini" olarak kullanılır ve satır işaretlenir.
 *
 *  Bu fonksiyon hiçbir veriyi değiştirmez; yalnızca okur.
 * ========================================================= */

/**
 * @param string $tarih 'Y-m-d'
 * @return array [
 *   'tarih','varliklar'=>[vid=>satır], 'toplam'=>float, 'maliyet'=>float,
 *   'usdKur'=>float,'altinFiyat'=>float,'kurlar'=>[bid=>float],
 *   'tahminiVar'=>bool, 'islemSayisi'=>int
 * ]
 */
function pf_tariheGoreDurum(PDO $pdo, int $userId, string $tarih, array $varliklar, array $birimler, array $turler, array $ayarlar): array
{
    $anaId = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);

    /* --- 1) O güne kadarki son fiyat/kur değerleri --- */
    $stmt = $pdo->prepare(
        'SELECT varlik_id, para_birimi_id, fiyat, tarih FROM fiyat_gecmisi
         WHERE user_id = :u AND DATE(tarih) <= :t ORDER BY tarih, id'
    );
    $stmt->execute(['u' => $userId, 't' => $tarih]);
    $sonFiyat = []; $sonKur = []; $fiyatTarih = []; $kurTarih = [];
    foreach ($stmt->fetchAll() as $r) {
        if ($r['varlik_id'] !== null) {
            $sonFiyat[(int) $r['varlik_id']]   = (float) $r['fiyat'];
            $fiyatTarih[(int) $r['varlik_id']] = $r['tarih'];
        } elseif ($r['para_birimi_id'] !== null) {
            $sonKur[(int) $r['para_birimi_id']]   = (float) $r['fiyat'];
            $kurTarih[(int) $r['para_birimi_id']] = $r['tarih'];
        }
    }

    /* --- 2) O tarihte hiç kaydı olmayanlar için bilinen EN ESKİ değer --- */
    $stmt = $pdo->prepare(
        'SELECT varlik_id, para_birimi_id, fiyat FROM fiyat_gecmisi
         WHERE user_id = :u AND DATE(tarih) > :t ORDER BY tarih DESC, id DESC'
    );
    $stmt->execute(['u' => $userId, 't' => $tarih]);
    $ilkFiyat = []; $ilkKur = [];
    foreach ($stmt->fetchAll() as $r) {   // ters sıralı: son atanan = en eski
        if ($r['varlik_id'] !== null)          $ilkFiyat[(int) $r['varlik_id']] = (float) $r['fiyat'];
        elseif ($r['para_birimi_id'] !== null) $ilkKur[(int) $r['para_birimi_id']] = (float) $r['fiyat'];
    }

    /* --- 3) Kurlar (o tarihte 1 birim = kaç ana birim) --- */
    $kurlar = []; $kurTahmini = [];
    foreach ($birimler as $bid => $b) {
        if ($bid === $anaId) { $kurlar[$bid] = 1.0; $kurTahmini[$bid] = false; continue; }
        if (isset($sonKur[$bid]))      { $kurlar[$bid] = $sonKur[$bid];  $kurTahmini[$bid] = false; }
        elseif (isset($ilkKur[$bid]))  { $kurlar[$bid] = $ilkKur[$bid];  $kurTahmini[$bid] = true; }
        else                           { $kurlar[$bid] = (float) $b['kur']; $kurTahmini[$bid] = true; }
    }

    /* --- 4) O tarihe kadarki işlemler --- */
    $stmt = $pdo->prepare('SELECT * FROM varlik_islemleri WHERE user_id = :u AND tarih <= :t ORDER BY tarih, id');
    $stmt->execute(['u' => $userId, 't' => $tarih]);
    $grup = []; $islemSayisi = 0;
    foreach ($stmt->fetchAll() as $r) { $grup[(int) $r['varlik_id']][] = $r; $islemSayisi++; }

    /* --- 5) Varlık satırları --- */
    $rows = []; $toplam = 0.0; $maliyet = 0.0; $tahminiVar = false;
    foreach ($varliklar as $vid => $v) {
        if (empty($grup[$vid])) continue;                  // o tarihte hiç işlem görmemiş
        $st = pf_hesaplaVarlik($grup[$vid]);
        if ($st['miktar'] <= 1e-12) continue;              // o gün elde kalmamış

        $bagli = !empty($v['bagli_para_birimi_id']) ? (int) $v['bagli_para_birimi_id'] : null;
        $tahmini = false;
        if ($bagli !== null) {
            $fiyat = $kurlar[$bagli] ?? 0.0;
            $tahmini = $kurTahmini[$bagli] ?? true;
            $kur = 1.0;
            $birimKod = $birimler[$anaId]['kod'] ?? '?';
        } else {
            if (isset($sonFiyat[$vid]))      { $fiyat = $sonFiyat[$vid]; }
            elseif (isset($ilkFiyat[$vid]))  { $fiyat = $ilkFiyat[$vid]; $tahmini = true; }
            else                             { $fiyat = (float) $v['guncel_fiyat']; $tahmini = true; }
            $pbId = (int) $v['para_birimi_id'];
            $kur  = $kurlar[$pbId] ?? 0.0;
            if (!empty($kurTahmini[$pbId])) $tahmini = true;
            $birimKod = $birimler[$pbId]['kod'] ?? '?';
        }
        if ($tahmini) $tahminiVar = true;

        $degerAna   = $st['miktar'] * $fiyat * $kur;
        $maliyetAna = $st['toplamMaliyet'] * $kur;
        $toplam  += $degerAna;
        $maliyet += $maliyetAna;

        $rows[$vid] = [
            'id' => $vid,
            'ad' => $v['ad'], 'kod' => $v['kod'],
            'renk' => $v['renk'] ?: ($turler[(int) $v['tur_id']]['renk'] ?? '#64748B'),
            'turAd' => $turler[(int) $v['tur_id']]['ad'] ?? '—',
            'turRenk' => $turler[(int) $v['tur_id']]['renk'] ?? '#64748B',
            'turId' => (int) $v['tur_id'],
            'birimKod' => $birimKod,
            'miktar' => $st['miktar'],
            'ortMaliyet' => $st['ortMaliyet'],
            'fiyat' => $fiyat,
            'kur' => $kur,
            'degerAna' => $degerAna,
            'maliyetAna' => $maliyetAna,
            'kzAna' => $degerAna - $maliyetAna,
            'kzPct' => $maliyetAna > 0 ? (($degerAna - $maliyetAna) / $maliyetAna) * 100 : null,
            'tahmini' => $tahmini,
            'fiyatTarihi' => $bagli !== null ? ($kurTarih[$bagli] ?? null) : ($fiyatTarih[$vid] ?? null),
            'aktifMi' => pf_aktifMi($v),
        ];
    }
    uasort($rows, fn($a, $b) => $b['degerAna'] <=> $a['degerAna']);

    /* --- 6) O tarihteki dolar kuru ve gram altın fiyatı --- */
    $usdId = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    $usdKur = $usdId ? ($kurlar[$usdId] ?? 0.0) : 0.0;

    $altinFiyat = 0.0;
    $altinVid = (int) ($ayarlar['ref_altin_varlik_id'] ?? 0);
    if ($altinVid && isset($varliklar[$altinVid])) {
        $av = $varliklar[$altinVid];
        $aBagli = !empty($av['bagli_para_birimi_id']) ? (int) $av['bagli_para_birimi_id'] : null;
        if ($aBagli !== null) {
            $altinFiyat = $kurlar[$aBagli] ?? 0.0;
        } else {
            $af = $sonFiyat[$altinVid] ?? ($ilkFiyat[$altinVid] ?? (float) $av['guncel_fiyat']);
            $altinFiyat = $af * ($kurlar[(int) $av['para_birimi_id']] ?? 0.0);
        }
    }

    return [
        'tarih' => $tarih,
        'varliklar' => $rows,
        'toplam' => $toplam,
        'maliyet' => $maliyet,
        'usdKur' => $usdKur,
        'altinFiyat' => $altinFiyat,
        'kurlar' => $kurlar,
        'kurTahmini' => $kurTahmini,
        'tahminiVar' => $tahminiVar,
        'islemSayisi' => $islemSayisi,
    ];
}

/* =========================================================
 *  YATIRIMCI PROFİLİ / İŞLEM İSTATİSTİKLERİ (Detaylı Analiz)
 *
 *  Kâr/zarar hesabı, sistemin geri kalanıyla aynı yöntemi kullanır
 *  (ağırlıklı ortalama maliyet). Elde tutma süresi ise FIFO eşleşmesiyle
 *  bulunur: en eski alış, ilk satışla eşleştirilir.
 * ========================================================= */

/**
 * @param array $islemlerG pf_getIslemlerGrouped çıktısı
 * @param array $rows      pf_portfoy()['varliklar']
 * @return array Geniş bir istatistik paketi (aşağıdaki anahtarlar)
 */
function pf_yatirimciProfili(array $islemlerG, array $rows): array
{
    $alisAdet = 0; $satisAdet = 0;
    $alisTutar = 0.0; $satisTutar = 0.0;          // ana birim
    $karliSatis = 0; $zararliSatis = 0;
    $karToplam = 0.0; $zararToplam = 0.0;         // ana birim
    $tutmaAgirlik = 0.0; $tutmaMiktar = 0.0;      // gün × miktar
    $enUzunTutma = null; $enKisaTutma = null;
    $ilkTarih = null; $sonTarih = null;
    $aylik = [];                                   // ['YYYY-MM' => ['alis'=>n,'satis'=>n]]
    $varlikIslem = [];                             // [vid => adet]
    $satisDetay = [];                              // en kârlı/zararlı satışlar
    $acikPozisyon = 0; $kapaliPozisyon = 0;

    foreach ($islemlerG as $vid => $liste) {
        $r = $rows[$vid] ?? null;
        $kur = $r ? (float) $r['kur'] : 1.0;
        $ad  = $r['ad'] ?? '—';
        $kod = $r['kod'] ?? '?';

        $qty = 0.0; $avg = 0.0; $cost = 0.0;
        $fifo = [];    // [['m'=>miktar,'t'=>tarih], ...]

        foreach ($liste as $t) {
            $m = (float) $t['miktar'];
            $f = (float) $t['birim_fiyat'];
            $tutarAna = ($t['karsilik_ana'] !== null) ? (float) $t['karsilik_ana'] : $m * $f * $kur;
            $ym = substr($t['tarih'], 0, 7);
            if (!isset($aylik[$ym])) $aylik[$ym] = ['alis' => 0, 'satis' => 0];
            $varlikIslem[$vid] = ($varlikIslem[$vid] ?? 0) + 1;
            if ($ilkTarih === null || $t['tarih'] < $ilkTarih) $ilkTarih = $t['tarih'];
            if ($sonTarih === null || $t['tarih'] > $sonTarih) $sonTarih = $t['tarih'];

            if ($t['tip'] === 'alis') {
                $alisAdet++; $alisTutar += $tutarAna; $aylik[$ym]['alis']++;
                $cost += $m * $f; $qty += $m; $avg = $qty > 0 ? $cost / $qty : 0.0;
                $fifo[] = ['m' => $m, 't' => $t['tarih']];
            } else {
                $satisAdet++; $satisTutar += $tutarAna; $aylik[$ym]['satis']++;
                $kzAna = $m * ($f - $avg) * $kur;
                if ($kzAna >= 0) { $karliSatis++;   $karToplam   += $kzAna; }
                else             { $zararliSatis++; $zararToplam += -$kzAna; }
                $satisDetay[] = [
                    'vid' => $vid, 'ad' => $ad, 'kod' => $kod, 'tarih' => $t['tarih'],
                    'miktar' => $m, 'fiyat' => $f, 'kz' => $kzAna, 'tutar' => $tutarAna,
                    'pct' => $avg > 0 ? (($f - $avg) / $avg) * 100 : null,
                ];

                // FIFO ile elde tutma süresi
                $kalan = $m;
                while ($kalan > 1e-12 && !empty($fifo)) {
                    $lot = &$fifo[0];
                    $al = min($kalan, $lot['m']);
                    $gun = max(0, (int) floor((strtotime($t['tarih']) - strtotime($lot['t'])) / 86400));
                    $tutmaAgirlik += $gun * $al;
                    $tutmaMiktar  += $al;
                    if ($enUzunTutma === null || $gun > $enUzunTutma) $enUzunTutma = $gun;
                    if ($enKisaTutma === null || $gun < $enKisaTutma) $enKisaTutma = $gun;
                    $lot['m'] -= $al; $kalan -= $al;
                    if ($lot['m'] <= 1e-12) array_shift($fifo);
                    unset($lot);
                }

                $qty -= $m;
                $cost = $qty > 0 ? $qty * $avg : 0.0;
                if ($qty <= 0) { $avg = $qty < -1e-9 ? $avg : 0.0; }
            }
        }
        if ($qty > 1e-12) $acikPozisyon++; else $kapaliPozisyon++;
    }

    ksort($aylik);
    arsort($varlikIslem);
    usort($satisDetay, fn($a, $b) => $b['kz'] <=> $a['kz']);

    $toplamIslem = $alisAdet + $satisAdet;
    $gunFarki = ($ilkTarih && $sonTarih) ? max(1, (int) floor((time() - strtotime($ilkTarih)) / 86400)) : null;
    $ayFarki  = $gunFarki !== null ? max(1.0, $gunFarki / 30.44) : null;

    return [
        'alisAdet' => $alisAdet, 'satisAdet' => $satisAdet, 'toplamIslem' => $toplamIslem,
        'alisTutar' => $alisTutar, 'satisTutar' => $satisTutar,
        'ortIslemTutar' => $toplamIslem > 0 ? ($alisTutar + $satisTutar) / $toplamIslem : 0.0,
        'karliSatis' => $karliSatis, 'zararliSatis' => $zararliSatis,
        'isabetPct' => ($karliSatis + $zararliSatis) > 0 ? $karliSatis / ($karliSatis + $zararliSatis) * 100 : null,
        'karToplam' => $karToplam, 'zararToplam' => $zararToplam,
        'karZararOran' => $zararToplam > 1e-9 ? $karToplam / $zararToplam : null,
        'ortTutmaGun' => $tutmaMiktar > 1e-12 ? $tutmaAgirlik / $tutmaMiktar : null,
        'enUzunTutma' => $enUzunTutma, 'enKisaTutma' => $enKisaTutma,
        'ilkTarih' => $ilkTarih, 'sonTarih' => $sonTarih,
        'portfoyYasiGun' => $gunFarki,
        'aylikIslem' => $ayFarki !== null ? $toplamIslem / $ayFarki : null,
        'aylik' => $aylik,
        'varlikIslem' => $varlikIslem,
        'satisDetay' => $satisDetay,
        'acikPozisyon' => $acikPozisyon, 'kapaliPozisyon' => $kapaliPozisyon,
    ];
}

/**
 * KÂR KAYNAĞI — portföyün kazancının hangi kategoriden geldiği.
 * Her kategori için gerçekleşmemiş (elde duran) + gerçekleşen (satılmış)
 * kâr/zarar, ana para birimi cinsinden toplanır.
 * Dönüş: [turId => ['ad','renk','acik','kapali','toplam','deger','maliyet']]
 */
function pf_karKaynagi(array $rows, array $turler): array
{
    $out = [];
    foreach ($rows as $r) {
        $tid = (int) $r['tur_id'];
        if (!isset($out[$tid])) {
            $out[$tid] = [
                'ad'   => $turler[$tid]['ad'] ?? '—',
                'renk' => $turler[$tid]['renk'] ?? '#64748B',
                'acik' => 0.0, 'kapali' => 0.0, 'toplam' => 0.0,
                'deger' => 0.0, 'maliyet' => 0.0, 'kesinti' => 0.0, 'adet' => 0,
            ];
        }
        $acik   = (float) $r['kzAna'];
        $kapali = (float) $r['gerceklesenKZ'] * (float) $r['kur'];
        $out[$tid]['acik']    += $acik;
        $out[$tid]['kapali']  += $kapali;
        $out[$tid]['toplam']  += $acik + $kapali;
        $out[$tid]['deger']   += (float) $r['degerAna'];
        $out[$tid]['maliyet'] += (float) $r['maliyetAna'];
        $out[$tid]['kesinti'] += (float) $r['komisyonAna'] + (float) $r['stopajAna'];
        $out[$tid]['adet']++;
    }
    uasort($out, fn($a, $b) => $b['toplam'] <=> $a['toplam']);
    return $out;
}

/**
 * YOĞUNLAŞMA (Herfindahl-Hirschman Endeksi, 0-100 ölçeğinde)
 * 100'e yaklaştıkça portföy tek bir varlığa bağımlıdır; küçüldükçe dağılım
 * dengelidir. En büyük varlığın payı da ayrıca döner.
 */
function pf_yogunlasma(array $rows): array
{
    $toplam = 0.0; $paylar = [];
    foreach ($rows as $r) {
        $d = (float) $r['degerAna'];
        if ($d > 0) { $toplam += $d; $paylar[] = ['kod' => $r['kod'], 'ad' => $r['ad'], 'deger' => $d]; }
    }
    if ($toplam <= 0) return ['hhi' => null, 'enBuyukPay' => null, 'enBuyuk' => null, 'ilk3Pay' => null];

    usort($paylar, fn($a, $b) => $b['deger'] <=> $a['deger']);
    $hhi = 0.0;
    foreach ($paylar as $p) { $pay = $p['deger'] / $toplam; $hhi += $pay * $pay; }
    $ilk3 = 0.0;
    foreach (array_slice($paylar, 0, 3) as $p) $ilk3 += $p['deger'] / $toplam * 100;

    return [
        'hhi' => $hhi * 100,
        'enBuyukPay' => $paylar[0]['deger'] / $toplam * 100,
        'enBuyuk' => $paylar[0],
        'ilk3Pay' => $ilk3,
        'varlikSayisi' => count($paylar),
    ];
}

/**
 * Bir yılın 12 aylık enflasyon oranından BİLEŞİK yıllık oranı üretir.
 * Girilmemiş aylar hesaba katılmaz (yalnızca girilen aylar çarpılır);
 * kaç ayın girildiği de döner ki arayüz "8/12 ay girildi" diyebilsin.
 */
function pf_yillikEnflasyon(array $seri, int $yil): array
{
    $katsayi = 1.0; $adet = 0;
    for ($ay = 1; $ay <= 12; $ay++) {
        $key = sprintf('%04d-%02d', $yil, $ay);
        if (isset($seri[$key])) { $katsayi *= 1 + $seri[$key] / 100; $adet++; }
    }
    return ['oran' => $adet > 0 ? ($katsayi - 1) * 100 : null, 'ayAdet' => $adet];
}

/* =========================================================
 *  SERBEST KIYAS MOTORU ("X varlığına karşı ne durumdayım?")
 *
 *  Mevcut kıyas motoru yalnızca üç sabit pencereyi (ana birim / USD /
 *  gram altın) biliyordu. Buradaki fonksiyonlar ise HERHANGİ bir varlığı
 *  veya para birimini kıyas ölçütü yapabilir: "aynı parayla o gün BTC
 *  alsaydım bugün ne kadarım olurdu?" sorusunun cevabını verir.
 *
 *  Yöntem, sistemin geri kalanıyla birebir aynıdır: her işlemin ANA BİRİM
 *  karşılığı, işlem GÜNÜNDEKİ ölçüt fiyatına bölünerek "kaç birim ölçüt"
 *  ettiği bulunur; alışlar artı, satışlar eksi işaretlidir. Bugünkü değer
 *  de bugünkü ölçüt fiyatına bölünür ve ikisi kıyaslanır.
 * ========================================================= */

/**
 * Bir varlığın veya para biriminin, ANA BİRİM cinsinden gün gün fiyat serisi.
 * @param string $tip 'varlik' | 'birim'
 * @return array ['gunler' => ['Y-m-d' => float, ...] (sıralı), 'bugun' => float, 'ad' => string, 'kod' => string]
 */
function pf_olcutSerisi(PDO $pdo, int $userId, string $tip, int $id, array $varliklar, array $birimler, array $ayarlar): array
{
    $anaId = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);

    // Ölçüt bir varlık ama döviz kuruna bağlıysa, aslında o para birimidir
    if ($tip === 'varlik' && isset($varliklar[$id]) && !empty($varliklar[$id]['bagli_para_birimi_id'])) {
        $ad  = $varliklar[$id]['ad'];
        $kod = $varliklar[$id]['kod'];
        $alt = pf_olcutSerisi($pdo, $userId, 'birim', (int) $varliklar[$id]['bagli_para_birimi_id'], $varliklar, $birimler, $ayarlar);
        return ['gunler' => $alt['gunler'], 'bugun' => $alt['bugun'], 'ad' => $ad, 'kod' => $kod];
    }

    if ($tip === 'birim') {
        if (!isset($birimler[$id])) return ['gunler' => [], 'bugun' => 0.0, 'ad' => '—', 'kod' => '?'];
        $b = $birimler[$id];
        if ($id === $anaId) {
            return ['gunler' => [], 'bugun' => 1.0, 'ad' => $b['ad'], 'kod' => $b['kod']];  // ana birim = 1
        }
        $st = $pdo->prepare('SELECT DATE(tarih) g, fiyat FROM fiyat_gecmisi WHERE user_id = :u AND para_birimi_id = :b ORDER BY tarih, id');
        $st->execute(['u' => $userId, 'b' => $id]);
        $gunler = [];
        foreach ($st->fetchAll() as $r) $gunler[$r['g']] = (float) $r['fiyat'];
        return ['gunler' => $gunler, 'bugun' => (float) $b['kur'], 'ad' => $b['ad'], 'kod' => $b['kod']];
    }

    // Normal varlık: kendi para birimindeki fiyatı × o günkü kur
    if (!isset($varliklar[$id])) return ['gunler' => [], 'bugun' => 0.0, 'ad' => '—', 'kod' => '?'];
    $v = $varliklar[$id];
    $pbId = (int) $v['para_birimi_id'];

    $st = $pdo->prepare('SELECT DATE(tarih) g, fiyat FROM fiyat_gecmisi WHERE user_id = :u AND varlik_id = :v ORDER BY tarih, id');
    $st->execute(['u' => $userId, 'v' => $id]);
    $fiyatlar = [];
    foreach ($st->fetchAll() as $r) $fiyatlar[$r['g']] = (float) $r['fiyat'];

    $kurlar = [];
    if ($pbId !== $anaId) {
        $st = $pdo->prepare('SELECT DATE(tarih) g, fiyat FROM fiyat_gecmisi WHERE user_id = :u AND para_birimi_id = :b ORDER BY tarih, id');
        $st->execute(['u' => $userId, 'b' => $pbId]);
        foreach ($st->fetchAll() as $r) $kurlar[$r['g']] = (float) $r['fiyat'];
    }

    // İki seriyi tarih ekseninde birleştir
    $tumGun = array_keys($fiyatlar + $kurlar);
    sort($tumGun);
    $gunler = [];
    $sonF = null;
    $sonK = ($pbId === $anaId) ? 1.0 : null;
    foreach ($tumGun as $g) {
        if (isset($fiyatlar[$g])) $sonF = $fiyatlar[$g];
        if (isset($kurlar[$g]))   $sonK = $kurlar[$g];
        if ($sonF !== null && $sonK !== null && $sonK > 0) $gunler[$g] = $sonF * $sonK;
    }

    $bugunKur = $pbId === $anaId ? 1.0 : pf_kur($birimler, $ayarlar, $pbId);
    return [
        'gunler' => $gunler,
        'bugun'  => pf_varlikFiyat($v, $birimler, $ayarlar) * $bugunKur,
        'ad'     => $v['ad'],
        'kod'    => $v['kod'],
    ];
}

/**
 * Seriden belirli bir günün fiyatını okur: o güne kadarki SON değer.
 * O tarihten önce kayıt yoksa bilinen en eski değer kullanılır (yaklaşık).
 * Hiç kayıt yoksa $bugun değeri döner.
 */
function pf_olcutFiyat(array $seri, string $tarih): float
{
    if (empty($seri['gunler'])) return (float) $seri['bugun'];
    $son = null;
    foreach ($seri['gunler'] as $g => $f) {
        if ($g <= $tarih) $son = $f; else break;
    }
    if ($son !== null) return (float) $son;
    return (float) reset($seri['gunler']);   // en eski bilinen fiyat
}

/**
 * "Aynı parayla o gün bu ölçütü alsaydım" kıyası.
 * @param array $islemler Düz işlem listesi (karsilik_ana dolu olmalı)
 * @param array $seri     pf_olcutSerisi çıktısı
 * @param float $degerAna Bugünkü değer (ana birim)
 * @return array ['netBirim','bugunBirim','fark','pct','eksik','olcutBugun']
 */
function pf_olcutKiyas(array $islemler, array $seri, float $degerAna): array
{
    $bugunFiyat = (float) $seri['bugun'];
    $net = 0.0; $eksik = false;
    foreach ($islemler as $t) {
        if ($t['karsilik_ana'] === null) { $eksik = true; continue; }
        $f = pf_olcutFiyat($seri, $t['tarih']);
        if ($f <= 0) { $eksik = true; continue; }
        $net += ($t['tip'] === 'alis' ? 1 : -1) * ((float) $t['karsilik_ana'] / $f);
    }
    $bugunBirim = $bugunFiyat > 0 ? $degerAna / $bugunFiyat : null;
    $pct = ($bugunBirim !== null && $net > 1e-12) ? (($bugunBirim - $net) / $net) * 100 : null;

    return [
        'netBirim'   => $net,
        'bugunBirim' => $bugunBirim,
        'fark'       => ($bugunBirim !== null) ? $bugunBirim - $net : null,
        'pct'        => $pct,
        'eksik'      => $eksik,
        'olcutBugun' => $bugunFiyat,
    ];
}

/* =========================================================
 *  BELİRLİ BİR TARİH İTİBARIYLA TAM PORTFÖY
 *
 *  pf_portfoy() "bugünü" anlatır: güncel fiyatlar, güncel kurlar, tüm
 *  işlemler. Rapor gibi DÖNEMSEL çıktılarda ise bu yanlıştır — "Geçen Ay"
 *  raporunda bugünkü fiyatların görünmesi, belgeyi her açılışta değiştirir
 *  ve dönemle ilgisi olmayan bir tablo üretir.
 *
 *  Aşağıdaki fonksiyonlar aynı hesap motorunu, verilen GÜN itibarıyla
 *  çalıştırır: o güne kadarki işlemler, o güne kadar kaydedilmiş son
 *  fiyat/kurlar. Dönüş yapısı pf_portfoy() ile BİREBİR aynıdır; böylece
 *  pf_kiyas, pf_altToplam gibi mevcut motorlar hiç değiştirilmeden
 *  geçmiş bir tarih üzerinde de çalışabilir.
 * ========================================================= */

/**
 * Verilen güne kadar kaydedilmiş son fiyat ve kurları toplar.
 * O tarihten önce hiç kaydı olmayan kalemler için bilinen EN ESKİ değer
 * kullanılır ve "tahmini" olarak işaretlenir.
 *
 * @return array ['kurlar'=>[bid=>float], 'kurTahmini'=>[bid=>bool],
 *                'fiyat'=>[vid=>float], 'fiyatTahmini'=>[vid=>bool],
 *                'fiyatTarih'=>[vid=>?string], 'kurTarih'=>[bid=>?string]]
 */
function pf_tarihKurFiyat(PDO $pdo, int $userId, string $tarih, array $varliklar, array $birimler, array $ayarlar): array
{
    $anaId = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);

    // 1) O güne kadarki SON değerler
    $stmt = $pdo->prepare(
        'SELECT varlik_id, para_birimi_id, fiyat, tarih FROM fiyat_gecmisi
         WHERE user_id = :u AND DATE(tarih) <= :t ORDER BY tarih, id'
    );
    $stmt->execute(['u' => $userId, 't' => $tarih]);
    $sonFiyat = []; $sonKur = []; $fiyatTarih = []; $kurTarih = [];
    foreach ($stmt->fetchAll() as $r) {
        if ($r['varlik_id'] !== null) {
            $sonFiyat[(int) $r['varlik_id']]   = (float) $r['fiyat'];
            $fiyatTarih[(int) $r['varlik_id']] = $r['tarih'];
        } elseif ($r['para_birimi_id'] !== null) {
            $sonKur[(int) $r['para_birimi_id']]   = (float) $r['fiyat'];
            $kurTarih[(int) $r['para_birimi_id']] = $r['tarih'];
        }
    }

    // 2) O tarihte kaydı olmayanlar için bilinen EN ESKİ değer (yaklaşık)
    $stmt = $pdo->prepare(
        'SELECT varlik_id, para_birimi_id, fiyat FROM fiyat_gecmisi
         WHERE user_id = :u AND DATE(tarih) > :t ORDER BY tarih DESC, id DESC'
    );
    $stmt->execute(['u' => $userId, 't' => $tarih]);
    $ilkFiyat = []; $ilkKur = [];
    foreach ($stmt->fetchAll() as $r) {   // ters sıralı: son atanan = en eski
        if ($r['varlik_id'] !== null)          $ilkFiyat[(int) $r['varlik_id']] = (float) $r['fiyat'];
        elseif ($r['para_birimi_id'] !== null) $ilkKur[(int) $r['para_birimi_id']] = (float) $r['fiyat'];
    }

    // 3) Kurlar
    $kurlar = []; $kurTahmini = [];
    foreach ($birimler as $bid => $b) {
        if ($bid === $anaId)          { $kurlar[$bid] = 1.0;            $kurTahmini[$bid] = false; }
        elseif (isset($sonKur[$bid])) { $kurlar[$bid] = $sonKur[$bid];  $kurTahmini[$bid] = false; }
        elseif (isset($ilkKur[$bid])) { $kurlar[$bid] = $ilkKur[$bid];  $kurTahmini[$bid] = true; }
        else                          { $kurlar[$bid] = (float) $b['kur']; $kurTahmini[$bid] = true; }
    }

    // 4) Varlık fiyatları (kendi para biriminde)
    $fiyat = []; $fiyatTahmini = [];
    foreach ($varliklar as $vid => $v) {
        if (!empty($v['bagli_para_birimi_id'])) {
            // Döviz/nakit varlığı: fiyatı bağlı olduğu birimin o günkü kurudur
            $bagli = (int) $v['bagli_para_birimi_id'];
            $fiyat[$vid] = $kurlar[$bagli] ?? 0.0;
            $fiyatTahmini[$vid] = $kurTahmini[$bagli] ?? true;
            $fiyatTarih[$vid] = $kurTarih[$bagli] ?? null;
            continue;
        }
        if (isset($sonFiyat[$vid]))     { $fiyat[$vid] = $sonFiyat[$vid]; $fiyatTahmini[$vid] = false; }
        elseif (isset($ilkFiyat[$vid])) { $fiyat[$vid] = $ilkFiyat[$vid]; $fiyatTahmini[$vid] = true; }
        else                            { $fiyat[$vid] = (float) $v['guncel_fiyat']; $fiyatTahmini[$vid] = true; }
        if (!empty($kurTahmini[(int) $v['para_birimi_id']])) $fiyatTahmini[$vid] = true;
    }

    return [
        'kurlar' => $kurlar, 'kurTahmini' => $kurTahmini, 'kurTarih' => $kurTarih,
        'fiyat' => $fiyat, 'fiyatTahmini' => $fiyatTahmini, 'fiyatTarih' => $fiyatTarih,
    ];
}

/**
 * Verilen günün SONU itibarıyla tam portföy tablosu.
 * Yapısı pf_portfoy() ile aynıdır; ek olarak şunları da döndürür:
 *   'tarih', 'kurlar', 'birimler' (o günkü kurlarla), 'usdKur', 'altinFiyat',
 *   'islemlerG' (yalnızca o güne kadarki işlemler), 'tahminiVar'
 */
function pf_portfoyTarihli(PDO $pdo, int $userId, string $tarih, array $varliklar, array $birimler, array $turler, array $ayarlar): array
{
    $kf    = pf_tarihKurFiyat($pdo, $userId, $tarih, $varliklar, $birimler, $ayarlar);
    $anaId = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);

    // O güne kadarki işlemler (varlık bazında gruplu)
    $stmt = $pdo->prepare('SELECT * FROM varlik_islemleri WHERE user_id = :u AND tarih <= :t ORDER BY tarih, id');
    $stmt->execute(['u' => $userId, 't' => $tarih]);
    $islemlerG = [];
    foreach ($stmt->fetchAll() as $r) {
        $islemlerG[(int) $r['varlik_id']][] = $r;
    }

    // Kurları o günkü değerlerle değiştirilmiş birim listesi (bütçe tarafı da kullanır)
    $tBirimler = $birimler;
    foreach ($tBirimler as $bid => $b) {
        if (isset($kf['kurlar'][$bid])) $tBirimler[$bid]['kur'] = $kf['kurlar'][$bid];
    }

    $rows = [];
    $topDeger = 0.0; $topNetAna = 0.0; $topGerceklesenAna = 0.0;
    $topNetUsd = 0.0; $topNetAltin = 0.0;
    $topEksikAna = false; $topEksikUsd = false; $topEksikAltin = false;
    $topKomisyon = 0.0; $topStopaj = 0.0;
    $tahminiVar = false;

    foreach ($varliklar as $id => $v) {
        $stats = pf_hesaplaVarlik($islemlerG[$id] ?? []);
        $fiyat = $kf['fiyat'][$id] ?? 0.0;
        $kur   = !empty($v['bagli_para_birimi_id']) ? 1.0 : ($kf['kurlar'][(int) $v['para_birimi_id']] ?? 0.0);

        $degerKendi = $stats['miktar'] * $fiyat;
        $degerAna   = $degerKendi * $kur;
        $maliyetAna = $stats['toplamMaliyet'] * $kur;
        $kzKendi    = $stats['miktar'] * ($fiyat - $stats['ortMaliyet']);
        $kzAna      = $kzKendi * $kur;
        $kzPct      = $stats['toplamMaliyet'] > 0 ? ($kzKendi / $stats['toplamMaliyet']) * 100 : null;

        $net = pf_netDeger($degerAna, $maliyetAna, $v);
        $topKomisyon += $net['komisyon'];
        $topStopaj   += $net['stopaj'];

        $tahmini = ($stats['miktar'] > 1e-12) && !empty($kf['fiyatTahmini'][$id]);
        if ($tahmini) $tahminiVar = true;

        $rows[$id] = array_merge($v, $stats, [
            'fiyat'        => $fiyat,
            'kur'          => $kur,
            'degerKendi'   => $degerKendi,
            'degerAna'     => $degerAna,
            'maliyetAna'   => $maliyetAna,
            'kzKendi'      => $kzKendi,
            'kzAna'        => $kzAna,
            'kzPct'        => $kzPct,
            'fiyatZamani'  => $kf['fiyatTarih'][$id] ?? null,
            'fiyatGun'     => null,
            'bayat'        => 0,          // geçmiş kesitte "bayatlık" kavramı yoktur
            'esikUyari'    => null,
            'esikKritik'   => null,
            'esikOzel'     => false,
            'aktifMi'      => pf_aktifMi($v),
            'tahmini'      => $tahmini,
            'turAd'        => $turler[(int) $v['tur_id']]['ad'] ?? '—',
            'turRenk'      => $turler[(int) $v['tur_id']]['renk'] ?? '#64748B',
            'birimKod'     => !empty($v['bagli_para_birimi_id'])
                                ? ($birimler[$anaId]['kod'] ?? '?')
                                : ($birimler[(int) $v['para_birimi_id']]['kod'] ?? '?'),
            'komisyonOran' => $net['komisyonOran'],
            'stopajOran'   => $net['stopajOran'],
            'komisyonAna'  => $net['komisyon'],
            'stopajAna'    => $net['stopaj'],
            'degerNetAna'  => $net['net'],
            'eleGecenAna'  => $net['eleGecen'],
            'kzNetAna'     => $net['kzNet'],
            'kzNetPct'     => $net['kzNetPct'],
        ]);

        $topDeger    += $degerAna;
        $topNetAna   += $stats['netAna'];
        $topNetUsd   += $stats['netUsd'];
        $topNetAltin += $stats['netAltin'];
        $topGerceklesenAna += $stats['gerceklesenKZ'] * $kur;
        if ($stats['eksikAna'])   $topEksikAna = true;
        if ($stats['eksikUsd'])   $topEksikUsd = true;
        if ($stats['eksikAltin']) $topEksikAltin = true;
    }

    // O günkü dolar kuru ve gram altın fiyatı (kıyas motorları için)
    $usdId  = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    $usdKur = $usdId ? ($kf['kurlar'][$usdId] ?? 0.0) : 0.0;

    $altinFiyat = 0.0;
    $altinVid = (int) ($ayarlar['ref_altin_varlik_id'] ?? 0);
    if ($altinVid && isset($varliklar[$altinVid])) {
        $av = $varliklar[$altinVid];
        $aKur = !empty($av['bagli_para_birimi_id']) ? 1.0 : ($kf['kurlar'][(int) $av['para_birimi_id']] ?? 0.0);
        $altinFiyat = ($kf['fiyat'][$altinVid] ?? 0.0) * $aKur;
    }

    return [
        'tarih'     => $tarih,
        'varliklar' => $rows,
        'toplam' => [
            'deger'          => $topDeger,
            'netAna'         => $topNetAna,
            'netUsd'         => $topNetUsd,
            'netAltin'       => $topNetAltin,
            'gerceklesenAna' => $topGerceklesenAna,
            'eksikAna'       => $topEksikAna,
            'eksikUsd'       => $topEksikUsd,
            'eksikAltin'     => $topEksikAltin,
            'komisyon'       => $topKomisyon,
            'stopaj'         => $topStopaj,
            'degerNet'       => $topDeger - $topKomisyon,
            'eleGecen'       => $topDeger - $topKomisyon - $topStopaj,
            'kesintiVar'     => ($topKomisyon + $topStopaj) > 1e-9,
        ],
        'islemlerG'  => $islemlerG,
        'kurlar'     => $kf['kurlar'],
        'birimler'   => $tBirimler,
        'usdKur'     => $usdKur,
        'altinFiyat' => $altinFiyat,
        'tahminiVar' => $tahminiVar,
    ];
}


/* =========================================================
 *  İŞLEM DETAYLARI — her işlem için pozisyon sonrası durum;
 *  SATIŞLARDA gerçekleşen kâr/zarar ve enflasyon / dolar / altın kıyası
 *
 *  Yöntem (sistemin geri kalanıyla aynı):
 *   • Maliyet ağırlıklı ortalamadır; satılan kısmın maliyeti, o anki
 *     pozisyon maliyetinin satılan oranı kadarıdır.
 *   • Ana birim / USD / gram altın maliyetleri, ALIŞ işlemlerinin işlem anı
 *     karşılıklarından (karsilik_*) türetilir; satışın geliri de satış
 *     işleminin kendi karşılıklarıdır. Böylece "aynı parayla o gün dolar /
 *     altın alsaydım" kıyası o günlerin kurlarıyla yapılır.
 *   • Enflasyon: ortalama alış ayından satış ayına bileşik katsayı
 *     (pf_enfKatsayi ile aynı kural).
 *   • Elde tutma süresi: kalan pozisyonun ağırlıklı ortalama alış tarihinden
 *     satış gününe.
 *  Hiçbir veriyi değiştirmez; yalnızca okur.
 *
 *  @param array $islemlerG [varlikId => [işlem satırları]] (tarih, id sıralı)
 *  @return array [islemId => detay dizisi]
 * ========================================================= */
function pf_islemDetaylari(array $islemlerG, array $varliklar, array $birimler, array $ayarlar, array $enfAna): array
{
    $out = [];

    foreach ($islemlerG as $vid => $liste) {
        $v = $varliklar[$vid] ?? null;
        $kurSimdi = ($v === null) ? 1.0
            : (!empty($v['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $v['para_birimi_id']));

        $qty = 0.0; $avg = 0.0; $cost = 0.0;
        $cA = 0.0; $cU = 0.0; $cG = 0.0;       // işlem anı karşılık maliyetleri (ana / usd / gram altın)
        $mA = false; $mU = false; $mG = false; // kalan pozisyonda eksik karşılık var mı
        $avgTs = null;                          // ağırlıklı ortalama alış zamanı

        foreach ($liste as $t) {
            $m  = (float) $t['miktar'];
            $f  = (float) $t['birim_fiyat'];
            $ts = strtotime($t['tarih'] . ' 12:00:00') ?: time();
            $id = (int) $t['id'];

            /* ---------- ALIŞ ---------- */
            if ($t['tip'] === 'alis') {
                $avgTs = ($qty > 1e-12 && $avgTs !== null) ? (($avgTs * $qty + $ts * $m) / ($qty + $m)) : (float) $ts;
                $qty  += $m;
                $cost += $m * $f;
                $avg   = $qty > 0 ? $cost / $qty : 0.0;
                if ($t['karsilik_ana']   !== null) $cA += (float) $t['karsilik_ana'];   else $mA = true;
                if ($t['karsilik_usd']   !== null) $cU += (float) $t['karsilik_usd'];   else $mU = true;
                if ($t['karsilik_altin'] !== null) $cG += (float) $t['karsilik_altin']; else $mG = true;
                $out[$id] = ['tip' => 'alis', 'miktarSonra' => $qty, 'ortSonra' => $avg];
                continue;
            }

            /* ---------- SATIŞ ---------- */
            $d = ['tip' => 'satis', 'uyari' => null];
            $qtyOnce = $qty;
            $frac = $qtyOnce > 1e-12 ? min(1.0, $m / $qtyOnce) : 0.0;
            if ($qtyOnce <= 1e-12) $d['uyari'] = 'Satıştan önce elde pozisyon görünmüyor (eksik alış kaydı olabilir).';
            elseif ($m > $qtyOnce + 1e-9) $d['uyari'] = 'Satılan miktar, eldeki miktardan fazla (eksik alış kaydı olabilir).';

            $gelirAna = $t['karsilik_ana'] !== null ? (float) $t['karsilik_ana'] : $m * $f * $kurSimdi;
            $gelirTahmini = ($t['karsilik_ana'] === null);
            $bA = $cA * $frac; $bU = $cU * $frac; $bG = $cG * $frac;     // satılan kısmın maliyeti
            $maliyetAna = (!$mA && $bA > 0) ? $bA : null;
            $maliyetTahmini = false;
            if ($maliyetAna === null && $avg > 0 && $qtyOnce > 1e-12) {   // karşılık yoksa güncel kurla yaklaşık
                $maliyetAna = min($m, $qtyOnce) * $avg * $kurSimdi;
                $maliyetTahmini = true;
            }

            $kzKendi    = $m * ($f - $avg);
            $kzKendiPct = $avg > 0 ? ($f - $avg) / $avg * 100 : null;
            $kzAna      = ($maliyetAna !== null) ? $gelirAna - $maliyetAna : null;
            $kzAnaPct   = ($maliyetAna !== null && $maliyetAna > 0) ? $kzAna / $maliyetAna * 100 : null;

            $gun = ($avgTs !== null) ? max(0.0, ($ts - $avgTs) / 86400) : null;
            $yillik = null;
            if ($gun !== null && $gun >= 30 && $maliyetAna !== null && $maliyetAna > 0 && $gelirAna > 0) {
                $yillik = (pow($gelirAna / $maliyetAna, 365 / $gun) - 1) * 100;
            }

            // Kıyaslar: "aynı parayla o gün X alsaydım"
            $kiyas = [];
            $kesin = ($maliyetAna !== null && !$maliyetTahmini && !$gelirTahmini);

            if ($kesin && $avgTs !== null) {
                if (!empty($enfAna)) {
                    $k = pf_enfKatsayi($enfAna, date('Y-m', (int) $avgTs), substr($t['tarih'], 0, 7));
                    $kiyas['enf'] = ['ad' => 'Enflasyon', 'degisim' => ($k - 1) * 100, 'alt' => $maliyetAna * $k];
                } else {
                    $kiyas['enf'] = ['ad' => 'Enflasyon', 'yok' => 'enflasyon verisi girilmemiş'];
                }
            }
            if ($kesin && !$mU && $bU > 0 && $t['karsilik_usd'] !== null && (float) $t['karsilik_usd'] > 0) {
                $kurAl = $bA / $bU;
                $kurSat = $gelirAna / (float) $t['karsilik_usd'];
                $oran = $kurAl > 0 ? $kurSat / $kurAl : null;
                if ($oran !== null) {
                    $kiyas['usd'] = ['ad' => 'Dolar', 'degisim' => ($oran - 1) * 100, 'alt' => $maliyetAna * $oran,
                                     'birimAl' => $bU, 'birimSat' => (float) $t['karsilik_usd'], 'kurAl' => $kurAl, 'kurSat' => $kurSat];
                }
            }
            if ($kesin && !$mG && $bG > 0 && $t['karsilik_altin'] !== null && (float) $t['karsilik_altin'] > 0) {
                $fAl = $bA / $bG;
                $fSat = $gelirAna / (float) $t['karsilik_altin'];
                $oran = $fAl > 0 ? $fSat / $fAl : null;
                if ($oran !== null) {
                    $kiyas['altin'] = ['ad' => 'Altın', 'degisim' => ($oran - 1) * 100, 'alt' => $maliyetAna * $oran,
                                       'birimAl' => $bG, 'birimSat' => (float) $t['karsilik_altin'], 'kurAl' => $fAl, 'kurSat' => $fSat];
                }
            }
            foreach ($kiyas as $kk => &$kv) {
                if (isset($kv['alt'])) {
                    $kv['fark'] = $gelirAna - $kv['alt'];
                    $kv['farkPct'] = $kv['alt'] > 0 ? ($gelirAna / $kv['alt'] - 1) * 100 : null;
                }
            }
            unset($kv);

            // Pozisyonu güncellemeden önce, bu satışın kullandığı değerleri sakla
            $avgOnce = $avg; $avgTsOnce = $avgTs;

            $qty -= $m;
            if ($qty <= 1e-9) {
                $qty = 0.0; $avg = 0.0; $cost = 0.0; $cA = $cU = $cG = 0.0;
                $mA = $mU = $mG = false; $avgTs = null;
            } else {
                $cost = $qty * $avg;
                $cA -= $bA; $cU -= $bU; $cG -= $bG;
            }

            $out[$id] = $d + [
                'miktarOnce'  => $qtyOnce, 'miktarSonra' => $qty, 'kapandi' => ($qty <= 1e-9),
                'ortMaliyet'  => $avgOnce,
                'kzKendi'     => $kzKendi, 'kzKendiPct' => $kzKendiPct,
                'gelirAna'    => $gelirAna, 'gelirTahmini' => $gelirTahmini,
                'maliyetAna'  => $maliyetAna, 'maliyetTahmini' => $maliyetTahmini,
                'kzAna'       => $kzAna, 'kzAnaPct' => $kzAnaPct,
                'gun'         => $gun, 'yillik' => $yillik,
                'ortAlisTs'   => $avgTsOnce,
                'kiyas'       => $kiyas,
            ];
        }
    }
    return $out;
}


/* =========================================================
 *  PERFORMANS SERİLERİ (Detaylı Analiz — zaman içinde grafikler)
 *
 *  Portföyün, kategorilerin ve varlıkların gün gün değer + GETİRİ ENDEKSİ
 *  serisini üretir; ayrıca kıyas ölçütlerinin (dolar, altın, enflasyon,
 *  istenen herhangi bir varlık/para birimi) ana birim fiyat serilerini.
 *
 *  GETİRİ ENDEKSİ (zaman ağırlıklı getiri, TWR):
 *   Para ekleyip çıkarmak performansı bozmasın diye, her gün
 *      getiri = (gün sonu değer − o günkü net para girişi) / önceki gün değeri
 *   ile hesaplanır ve endekse çarpılır (başlangıç = 100). Tarih aralığı seçimi
 *   bu endekslerin yeniden tabanlanmasıdır (istemci tarafında).
 *
 *  Değerler, fiyat geçmişindeki (fiyat_gecmisi) son bilinen fiyat/kurla
 *  ileri doldurularak bulunur. Hiçbir veriyi değiştirmez; yalnızca okur.
 *
 *  @return array|null  Veri yoksa null. Tüm diziler 'tarih' dizisiyle hizalıdır.
 * ========================================================= */
function pf_performansVerisi(PDO $pdo, int $userId, array $varliklar, array $birimler, array $turler, array $ayarlar, array $islemlerG, array $enfAnaSeri, int $maxNokta = 300, array $enfUsdSeri = []): ?array
{
    $anaId  = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
    $usdId  = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
    $altinV = (int) ($ayarlar['ref_altin_varlik_id'] ?? 0);
    $bugun  = date('Y-m-d');

    /* 1) İşlemler: gün bazında */
    $txGun = []; $ilkGun = null;
    foreach ($islemlerG as $liste) {
        foreach ($liste as $t) {
            if ($t['tarih'] > $bugun) continue;
            $txGun[$t['tarih']][] = $t;
            if ($ilkGun === null || $t['tarih'] < $ilkGun) $ilkGun = $t['tarih'];
        }
    }
    if ($ilkGun === null) return null;

    /* 2) Fiyat geçmişi: tek sorguda */
    $st = $pdo->prepare('SELECT varlik_id, para_birimi_id, fiyat, DATE(tarih) AS gun FROM fiyat_gecmisi WHERE user_id = :u ORDER BY tarih, id');
    $st->execute(['u' => $userId]);
    $vF = []; $bK = []; $gunSet = [];
    foreach ($st->fetchAll() as $r) {
        if ($r['gun'] > $bugun) continue;
        if ($r['varlik_id'] !== null)          $vF[(int) $r['varlik_id']][$r['gun']] = (float) $r['fiyat'];
        elseif ($r['para_birimi_id'] !== null) $bK[(int) $r['para_birimi_id']][$r['gun']] = (float) $r['fiyat'];
        $gunSet[$r['gun']] = true;
    }
    foreach ($txGun as $g => $_) $gunSet[$g] = true;
    $gunSet[$bugun] = true;
    $gunler = array_keys($gunSet);
    sort($gunler);

    /* 3) İleri doldurma durumu — ilk bilinen fiyatla başlatılır */
    $sonF = []; foreach ($vF as $vid => $pts) $sonF[$vid] = reset($pts);
    $sonK = []; foreach ($bK as $bid => $pts) $sonK[$bid] = reset($pts);

    $kurAna = function (int $bid) use (&$sonK, $birimler, $anaId): float {
        if ($bid === $anaId) return 1.0;
        return $sonK[$bid] ?? (float) ($birimler[$bid]['kur'] ?? 0);
    };
    $fiyatAna = function (int $vid) use (&$sonF, $varliklar, $kurAna, $anaId): float {
        $v = $varliklar[$vid] ?? null;
        if ($v === null) return 0.0;
        if (!empty($v['bagli_para_birimi_id'])) return $kurAna((int) $v['bagli_para_birimi_id']);
        $p = $sonF[$vid] ?? (float) $v['guncel_fiyat'];
        return $p * $kurAna((int) $v['para_birimi_id']);
    };

    /* Kıyas adayları: yeterli fiyat geçmişi olan varlıklar ve para birimleri */
    $aday = [];
    foreach ($varliklar as $vid => $v) {
        if ($vid === $altinV) continue;
        if (!empty($v['bagli_para_birimi_id'])) {
            $bid = (int) $v['bagli_para_birimi_id'];
            if ($bid === $anaId || $bid === $usdId || count($bK[$bid] ?? []) < 2) continue;
            $aday['v' . $vid] = ['ad' => $v['kod'] . ' — ' . $v['ad'], 'grup' => 'Varlıklar', 'tip' => 'v', 'id' => $vid];
            continue;
        }
        if (count($vF[$vid] ?? []) < 2) continue;
        $aday['v' . $vid] = ['ad' => $v['kod'] . ' — ' . $v['ad'], 'grup' => 'Varlıklar', 'tip' => 'v', 'id' => $vid];
    }
    foreach ($birimler as $bid => $b) {
        if ($bid === $anaId || $bid === $usdId || count($bK[$bid] ?? []) < 2) continue;
        $aday['b' . $bid] = ['ad' => $b['kod'] . ' — ' . $b['ad'], 'grup' => 'Para Birimleri', 'tip' => 'b', 'id' => $bid];
    }
    if (count($aday) > 36) $aday = array_slice($aday, 0, 36, true);

    /* Enflasyon endeksi: aylık oranlar ay içine doğrusal dağıtılır (TL ve USD serileri için ortak) */
    $enfYap = function (array $seri) use ($ilkGun, $bugun): ?callable {
        if (empty($seri)) return null;
        $kum = [];
        [$yy, $mm] = array_map('intval', explode('-', substr($ilkGun, 0, 7)));
        $sonYm = substr($bugun, 0, 7);
        $k = 1.0;
        while (true) {
            $ym = sprintf('%04d-%02d', $yy, $mm);
            $kum[$ym] = $k;
            if ($ym >= $sonYm) break;
            $k *= 1 + ($seri[$ym] ?? 0.0) / 100;
            $mm++; if ($mm > 12) { $mm = 1; $yy++; }
        }
        return function (string $g) use ($kum, $seri): ?float {
            $ym = substr($g, 0, 7);
            if (!isset($kum[$ym])) return null;
            $gunSay = (int) date('t', strtotime($g));
            $gn = (int) substr($g, 8, 2);
            return $kum[$ym] * (1 + ($seri[$ym] ?? 0.0) / 100 * (($gn - 1) / max(1, $gunSay)));
        };
    };
    $enfEndeks    = $enfYap($enfAnaSeri);
    $enfUsdEndeks = $enfYap($enfUsdSeri);
    $enfVar    = $enfEndeks !== null;
    $enfUsdVar = $enfUsdEndeks !== null;
    $usdVar    = $usdId > 0 && $usdId !== $anaId;

    /* 4) Gün gün ilerle */
    $qty = []; $durum = [];
    $dur = function (string $key) use (&$durum) {
        if (!isset($durum[$key])) $durum[$key] = ['idx' => 100.0, 'prev' => 0.0];
    };
    $adim = function (string $key, float $V, float $F) use (&$durum, $dur): ?float {
        $dur($key);
        $s = &$durum[$key];
        $onceki = $s['prev'];
        if ($onceki > 1e-9) {
            $r = ($V - $F) / $onceki;
            if ($r > 0) $s['idx'] *= $r;
        }
        $s['prev'] = $V;
        return ($V > 1e-9 || $onceki > 1e-9) ? round($s['idx'], 3) : null;
    };

    $tarih = []; $pDeger = []; $pIdx = []; $pYatirilan = [];
    $kDeger = []; $kIdx = []; $vIdx = []; $vDeger = [];
    $olcUsd = []; $olcAltin = []; $olcEnf = []; $olcAday = []; $olcUsdEnf = [];
    $uDeger = []; $uIdx = []; $uYat = []; $uOns = []; $uEnf = [];
    $netYat = 0.0; $netYatU = 0.0; $vAkis = [];

    foreach ($gunler as $g) {
        foreach ($vF as $vid => $pts) if (isset($pts[$g])) $sonF[$vid] = $pts[$g];
        foreach ($bK as $bid => $pts) if (isset($pts[$g])) $sonK[$bid] = $pts[$g];
        if ($g < $ilkGun) continue;

        $akisA = []; $akisYat = 0.0; $akisYatU = 0.0;
        $ukG = $usdVar ? $kurAna($usdId) : 0.0;
        foreach ($txGun[$g] ?? [] as $t) {
            $vid = (int) $t['varlik_id'];
            if (!isset($varliklar[$vid])) continue;
            $isr = $t['tip'] === 'alis' ? 1 : -1;
            $mq  = (float) $t['miktar'];
            $qty[$vid] = ($qty[$vid] ?? 0.0) + $isr * $mq;
            $val = $isr * $mq * $fiyatAna($vid);
            $akisA[$vid] = ($akisA[$vid] ?? 0.0) + $val;
            $akisYat += ($t['karsilik_ana'] !== null) ? $isr * (float) $t['karsilik_ana'] : $val;
            if ($t['karsilik_usd'] !== null)  $akisYatU += $isr * (float) $t['karsilik_usd'];
            elseif ($ukG > 0)                 $akisYatU += (($t['karsilik_ana'] !== null) ? $isr * (float) $t['karsilik_ana'] : $val) / $ukG;
            $vAkis[$vid] = ($vAkis[$vid] ?? 0.0) + abs($val);
        }
        $netYat += $akisYat;
        $netYatU += $akisYatU;

        $vDegerG = []; $kD = []; $kA = []; $V = 0.0; $F = 0.0;
        foreach ($qty as $vid => $q) {
            $d = max(0.0, $q) * $fiyatAna($vid);
            $vDegerG[$vid] = $d;
            $tid = (int) $varliklar[$vid]['tur_id'];
            $kD[$tid] = ($kD[$tid] ?? 0.0) + $d;
            $kA[$tid] = ($kA[$tid] ?? 0.0) + ($akisA[$vid] ?? 0.0);
            $V += $d; $F += ($akisA[$vid] ?? 0.0);
        }

        $tarih[]      = $g;
        $pDeger[]     = round($V, 2);
        $pIdx[]       = $adim('p', $V, $F);
        $pYatirilan[] = round($netYat, 2);
        foreach ($kD as $tid => $d) {
            $kDeger[$tid][count($tarih) - 1] = round($d, 2);
            $kIdx[$tid][count($tarih) - 1]   = $adim('k' . $tid, $d, $kA[$tid] ?? 0.0);
        }
        foreach (array_keys($durum) as $key) {
            if ($key[0] === 'k') {
                $tid = (int) substr($key, 1);
                if (!isset($kD[$tid])) { $kIdx[$tid][count($tarih) - 1] = $adim($key, 0.0, 0.0); $kDeger[$tid][count($tarih) - 1] = 0.0; }
            }
        }
        foreach ($qty as $vid => $_q) {
            $vIdx[$vid][count($tarih) - 1]   = $adim('v' . $vid, $vDegerG[$vid] ?? 0.0, $akisA[$vid] ?? 0.0);
            $vDeger[$vid][count($tarih) - 1] = round($vDegerG[$vid] ?? 0.0, 2);
        }

        /* dolar bazında seriler: değer, TWR endeksi, net yatırılan, ons altın, dolar enflasyonu */
        if ($usdVar && $ukG > 0) {
            $uDeger[] = round($V / $ukG, 2);
            $uIdx[]   = $adim('u', $V / $ukG, $F / $ukG);
            $uYat[]   = round($netYatU, 2);
            $uOns[]   = $altinV ? round($fiyatAna($altinV) / $ukG * PF_TROY_GRAM, 4) : null;
        } else {
            $uDeger[] = null; $uIdx[] = null; $uYat[] = round($netYatU, 2); $uOns[] = null;
        }
        $ueV = $enfUsdVar ? $enfUsdEndeks($g) : null;
        $uEnf[] = $ueV !== null ? round($ueV, 6) : null;
        $olcUsdEnf[] = ($usdVar && $ukG > 0 && $ueV !== null) ? round($ukG * $ueV, 6) : null;
        $olcUsd[]   = $usdId ? round($kurAna($usdId), 6) : null;
        $olcAltin[] = $altinV ? round($fiyatAna($altinV), 6) : null;
        $olcEnf[]   = $enfVar ? ($enfEndeks($g) !== null ? round($enfEndeks($g), 6) : null) : null;
        foreach ($aday as $key => $a) {
            $fy = $a['tip'] === 'v' ? $fiyatAna($a['id']) : $kurAna($a['id']);
            $olcAday[$key][] = $fy > 0 ? round($fy, 6) : null;
        }
    }

    $n = count($tarih);
    if ($n < 1) return null;

    /* 5) Nokta sayısını sınırla (ilk ve son gün korunur) */
    $secim = range(0, $n - 1);
    if ($n > $maxNokta) {
        $adimBoy = ($n - 1) / ($maxNokta - 1);
        $secim = [];
        for ($i = 0; $i < $maxNokta; $i++) $secim[] = (int) round($i * $adimBoy);
        $secim = array_values(array_unique($secim));
    }
    $al = function (array $dizi) use ($secim): array {
        $r = [];
        foreach ($secim as $i) $r[] = $dizi[$i] ?? null;
        return $r;
    };
    $ac = function (array $seyrek) use ($n): array {
        $r = array_fill(0, $n, null);
        foreach ($seyrek as $i => $x) $r[$i] = $x;
        return $r;
    };

    $katlar = [];
    foreach ($kIdx as $tid => $idxSeyrek) {
        $dgr = $ac($kDeger[$tid] ?? []);
        $katlar[] = [
            'id' => $tid, 'ad' => $turler[$tid]['ad'] ?? ('#' . $tid), 'renk' => $turler[$tid]['renk'] ?? '#64748B',
            'deger' => $al($dgr), 'idx' => $al($ac($idxSeyrek)),
        ];
    }
    arsort($vAkis);
    $secVarlik = array_slice(array_keys($vAkis), 0, 24);
    $palet = ['#0E9384', '#2F6FED', '#C99700', '#7C3AED', '#E8590C', '#C0293B', '#158A5A', '#B45309', '#0EA5E9', '#DB2777', '#65A30D', '#64748B'];
    $varlikSer = []; $pi = 0;
    foreach ($secVarlik as $vid) {
        if (!isset($vIdx[$vid])) continue;
        $v = $varliklar[$vid];
        $varlikSer[] = [
            'id' => $vid, 'kod' => $v['kod'], 'ad' => $v['ad'], 'tur' => (int) $v['tur_id'],
            'renk' => !empty($v['renk']) ? $v['renk'] : $palet[$pi++ % count($palet)],
            'idx' => $al($ac($vIdx[$vid])),
        ];
    }
    $olcutler = [];
    $usdAd = $usdId ? ($birimler[$usdId]['kod'] ?? 'USD') : 'USD';
    if ($usdId && $usdId !== $anaId) $olcutler[] = ['key' => 'usd',   'ad' => $usdAd, 'grup' => 'Temel', 'fiyat' => $al($olcUsd)];
    if ($altinV && isset($varliklar[$altinV])) $olcutler[] = ['key' => 'altin', 'ad' => 'Altın (' . $varliklar[$altinV]['kod'] . ')', 'grup' => 'Temel', 'fiyat' => $al($olcAltin)];
    if ($enfVar) $olcutler[] = ['key' => 'enf', 'ad' => 'Enflasyon', 'grup' => 'Temel', 'fiyat' => $al($olcEnf)];
    if ($usdVar && $enfUsdVar) $olcutler[] = ['key' => 'usdenf', 'ad' => $usdAd . ' enflasyonu (TL karşılığı)', 'grup' => 'Temel', 'fiyat' => $al($olcUsdEnf)];
    foreach ($aday as $key => $a) {
        $olcutler[] = ['key' => $key, 'ad' => $a['ad'], 'grup' => $a['grup'], 'fiyat' => $al($olcAday[$key] ?? [])];
    }

    return [
        'tarih'      => $al($tarih),
        'deger'      => $al($pDeger),
        'idx'        => $al($pIdx),
        'yatirilan'  => $al($pYatirilan),
        'kategoriler' => $katlar,
        'varliklar'  => $varlikSer,
        'olcutler'   => $olcutler,
        'enfVar'     => $enfVar,
        'enfUsdVar'  => $enfUsdVar,
        'usdKod'     => $usdAd,
        'usd'        => ($usdVar && count(array_filter($uDeger, fn($x) => $x !== null)) >= 2) ? [
            'deger'     => $al($uDeger),
            'idx'       => $al($uIdx),
            'yatirilan' => $al($uYat),
            'ons'       => $altinV ? $al($uOns) : null,
            'enf'       => $enfUsdVar ? $al($uEnf) : null,
        ] : null,
    ];
}


/* =========================================================
 *  DOLAR / ONS GÖSTERİMLERİ
 *
 *  1 troy ons = 31,1034768 gram. Gram altının dolar fiyatı bu sabitle ons'a çevrilir:
 *     ons (USD) = gram fiyatı (USD) × 31,1034768
 *  Örn. 2 gram = 239,73 USD → gram 119,865 USD → ons ≈ 3.728,2 USD.
 * ========================================================= */
if (!defined('PF_TROY_GRAM')) define('PF_TROY_GRAM', 31.1034768);

/**
 * Bir işlemin KAYDEDİLEN karşılıklarından, işlem GÜNÜNE ait değerleri türetir
 * (hiçbir şey saklanmaz; karsilik_ana / karsilik_usd / karsilik_altin yeterlidir):
 *   usd      : işlem tutarının dolar karşılığı
 *   birimUsd : 1 adetin o günkü dolar fiyatı
 *   kur      : o günkü dolar kuru (ana birim / dolar)
 *   gramTl   : o günkü gram altın fiyatı (ana birim)
 *   gramUsd  : o günkü gram altın fiyatı (dolar)
 *   ons      : o günkü ons altın fiyatı (dolar)
 */
function pf_islemGunuOzet(array $t): array
{
    $ana = $t['karsilik_ana']   !== null ? (float) $t['karsilik_ana']   : 0.0;
    $usd = $t['karsilik_usd']   !== null ? (float) $t['karsilik_usd']   : 0.0;
    $alt = $t['karsilik_altin'] !== null ? (float) $t['karsilik_altin'] : 0.0;
    $m   = (float) $t['miktar'];
    $o = ['usd' => null, 'birimUsd' => null, 'kur' => null, 'gramTl' => null, 'gramUsd' => null, 'ons' => null];
    if ($usd > 0) {
        $o['usd'] = $usd;
        if ($m > 0) $o['birimUsd'] = $usd / $m;
    }
    if ($ana > 0 && $usd > 0) $o['kur'] = $ana / $usd;
    if ($ana > 0 && $alt > 0) $o['gramTl'] = $ana / $alt;
    if ($usd > 0 && $alt > 0) {
        $o['gramUsd'] = $usd / $alt;
        $o['ons']     = $o['gramUsd'] * PF_TROY_GRAM;
    }
    return $o;
}
