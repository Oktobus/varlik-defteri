<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * DETAYLI ANALİZ — Varlık Defteri
 *
 * Portföy sayfasındaki "Analiz" sekmesinin genişletilmiş hâli. SALT OKUNURDUR:
 * hiçbir POST işlemi yoktur, hiçbir kayıt değiştirilmez; yalnızca mevcut
 * verilerden türetilmiş kıyaslar, dağılımlar ve profil çıkarımları gösterir.
 *
 * İçerik:
 *   1) Serbest kıyas   — portföy, seçtiğiniz HERHANGİ bir varlık/para birimi
 *                        karşısında ne durumda? (altın kıyasının genel hâli)
 *   2) Kategori kıyası — hangi kategori ne kadar kazandırdı/kaybettirdi
 *   3) Kâr kaynağı     — kazancın kategori kırılımı (pasta)
 *   4) Varlık sıralamaları — en çok kazandıran/kaybettiren, en çok kesinti
 *   5) Yatırımcı profili — işlem sıklığı, elde tutma süresi, isabet oranı...
 *   6) Satış geçmişi   — kârdan/zarardan satışlar
 *   7) Yoğunlaşma ve veri sağlığı
 *
 *  NOT: Geçmişe dair bölümler (kâr kaynağı, sıralamalar, yatırımcı profili,
 *  satış geçmişi) HER ZAMAN tüm varlıkları kapsar: elde olan, tamamı satılmış
 *  ve pasife alınmış varlıklar dahil. "Yalnızca açık pozisyonlar" kutusu
 *  sadece GÜNCEL durum bölümlerini (kıyas, kategori tablosu, değer dağılımı) etkiler.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/portfoy_functions.php';

requireLogin();

$stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $_SESSION['user_id']]);
$user = $stmt->fetch();
if (!$user) {
    session_destroy();
    header('Location: login');
    exit;
}
$userId = (int) $user['id'];

pf_ensureSetup($pdo, $userId);

$ayarlar   = pf_getAyarlar($pdo, $userId);
$birimler  = pf_getBirimler($pdo, $userId);
$turler    = pf_getTurler($pdo, $userId);
$varliklar = pf_getVarliklar($pdo, $userId);

$anaId     = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
$anaBirim  = $birimler[$anaId] ?? null;
$anaKod    = $anaBirim['kod'] ?? '?';
$anaSembol = ($anaBirim['sembol'] ?? '') !== '' ? $anaBirim['sembol'] : $anaKod;

$islemlerG = pf_getIslemlerGrouped($pdo, $userId);
$pf   = pf_portfoy($pdo, $userId, $varliklar, $birimler, $turler, $ayarlar, $islemlerG);
$rows = $pf['varliklar'];
$top  = $pf['toplam'];

$usdKur   = pf_usdKur($birimler, $ayarlar);
$altinAna = pf_altinFiyatAna($varliklar, $birimler, $ayarlar);
$usdRefId  = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
$usdRefKod = $birimler[$usdRefId]['kod'] ?? 'USD';

$enfAll     = pf_enflasyonVerisi($pdo, $userId);
$enfAnaSeri = $enfAll[$anaId] ?? [];
$enfUsdSeri = $enfAll[$usdRefId] ?? [];

$flatIslem = [];
foreach ($islemlerG as $liste) foreach ($liste as $t) $flatIslem[] = $t;
$toplamIslem = count($flatIslem);

/* Zaman içinde performans serileri (tarih aralığı seçimi istemci tarafında yapılır) */
$perfVeri = pf_performansVerisi($pdo, $userId, $varliklar, $birimler, $turler, $ayarlar, $islemlerG, $enfAnaSeri, 300, $enfUsdSeri);
if ($perfVeri !== null && count($perfVeri['tarih']) < 2) $perfVeri = null;

/* =========================================================
 *  FİLTRE — hangi alt küme analiz edilecek?
 *  ?kat=<kategoriId>  ve  ?acik=1 (yalnızca elde kalan pozisyonlar)
 *
 *  $tumRows : kategori filtresine uyan TÜM varlıklar (açık + tamamı satılmış + pasif)
 *  $secRows : güncel durum bölümleri için küme (varsayılan = $tumRows,
 *             ?acik=1 ise yalnızca miktarı kalan varlıklar)
 * ========================================================= */
$fKat   = (int) ($_GET['kat'] ?? 0);
if ($fKat && !isset($turler[$fKat])) $fKat = 0;
$fAcik  = isset($_GET['acik']);

$tumRows = [];
$secRows = [];
foreach ($rows as $vid => $r) {
    if ($fKat && (int) $r['tur_id'] !== $fKat) continue;
    $tumRows[$vid] = $r;
    if ($fAcik && $r['miktar'] <= 1e-12) continue;
    $secRows[$vid] = $r;
}
$sec = pf_altToplam($secRows);

/* Pozisyon sayıları — profil motoruna bağlı olmadan, doğrudan satırlardan */
$sayAcik = $sayKapali = $sayPasif = 0;
$pasifDeger = 0.0;
foreach ($tumRows as $r) {
    $acikMi = $r['miktar'] > 1e-12;
    if ($acikMi) $sayAcik++;
    elseif ((int) ($r['islemSayisi'] ?? 0) > 0) $sayKapali++;
    if (array_key_exists('aktifMi', $r) && !$r['aktifMi']) {
        $sayPasif++;
        $pasifDeger += (float) $r['degerAna'];
    }
}

/* Portföy motoruna hiç girmemiş (işlemi olup satırı oluşmamış) varlıklar */
$yetimVarlik = [];
foreach ($islemlerG as $vid => $liste) {
    if (!empty($liste) && !isset($rows[$vid])) $yetimVarlik[] = $varliklar[$vid]['kod'] ?? ('#' . $vid);
}
$secIslem = [];
foreach ($secRows as $vid => $r) foreach ($islemlerG[$vid] ?? [] as $t) $secIslem[] = $t;

$secAd = $fKat ? $turler[$fKat]['ad'] : 'Tüm portföy';

/* =========================================================
 *  1) SERBEST KIYAS ÖLÇÜTÜ
 *  ?olcut=varlik:12  |  birim:3   (varsayılan: altın referans varlığı)
 * ========================================================= */
$olcutSecenek = [];
foreach ($varliklar as $vid => $v) {
    $olcutSecenek['varlik:' . $vid] = [
        'grup' => 'Varlıklar',
        'ad'   => $v['kod'] . ' — ' . $v['ad'] . (pf_aktifMi($v) ? '' : ' (pasif)'),
    ];
}
foreach ($birimler as $bid => $b) {
    if ($bid === $anaId) continue;
    $olcutSecenek['birim:' . $bid] = ['grup' => 'Para Birimleri', 'ad' => $b['kod'] . ' — ' . $b['ad']];
}

$olcutKey = (string) ($_GET['olcut'] ?? '');
if (!isset($olcutSecenek[$olcutKey])) {
    $refAltin = (int) ($ayarlar['ref_altin_varlik_id'] ?? 0);
    if ($refAltin && isset($olcutSecenek['varlik:' . $refAltin])) {
        $olcutKey = 'varlik:' . $refAltin;
    } elseif ($usdRefId && isset($olcutSecenek['birim:' . $usdRefId])) {
        $olcutKey = 'birim:' . $usdRefId;
    } else {
        $olcutKey = (string) (array_key_first($olcutSecenek) ?? '');
    }
}

$olcutSeri = null; $olcutKiyas = null; $olcutVarlikKiyas = [];
if ($olcutKey !== '') {
    [$oTip, $oId] = explode(':', $olcutKey);
    $olcutSeri = pf_olcutSerisi($pdo, $userId, $oTip, (int) $oId, $varliklar, $birimler, $ayarlar);
    $olcutKiyas = pf_olcutKiyas($secIslem, $olcutSeri, $sec['deger']);

    // Varlık bazında da aynı kıyas (tablo + grafik için)
    foreach ($secRows as $vid => $r) {
        if (($r['islemSayisi'] ?? 0) <= 0) continue;
        $olcutVarlikKiyas[$vid] = pf_olcutKiyas($islemlerG[$vid] ?? [], $olcutSeri, (float) $r['degerAna']);
    }
}

/* =========================================================
 *  2) KATEGORİ KIYASI
 * ========================================================= */
$katAnaliz = [];
foreach ($turler as $tid => $t) {
    $katRows = array_filter($rows, fn($r) => (int) $r['tur_id'] === $tid && (!$fAcik || $r['miktar'] > 1e-12));
    if (empty($katRows)) continue;
    $katTop = pf_altToplam($katRows);
    $katIslem = [];
    foreach ($katRows as $vid => $r) foreach ($islemlerG[$vid] ?? [] as $tx) $katIslem[] = $tx;

    $k = pf_kiyas($katTop['deger'], $katIslem, $katTop, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);
    $o = $olcutSeri !== null ? pf_olcutKiyas($katIslem, $olcutSeri, $katTop['deger']) : null;

    $katAnaliz[$tid] = [
        'ad' => $t['ad'], 'renk' => $t['renk'],
        'deger' => $katTop['deger'], 'maliyet' => $katTop['maliyetAna'],
        'netAna' => $katTop['netAna'], 'eleGecen' => $katTop['eleGecen'],
        'kesinti' => $katTop['komisyon'] + $katTop['stopaj'],
        'gerceklesen' => $katTop['gerceklesenAna'],
        'varlikSayisi' => $katTop['varlikSayisi'],
        'pay' => $sec['deger'] > 0 ? $katTop['deger'] / $sec['deger'] * 100 : 0,
        'kiyas' => $k, 'olcut' => $o,
        'hedef' => $t['hedef_yuzde'] !== null ? (float) $t['hedef_yuzde'] : null,
    ];
}
uasort($katAnaliz, fn($a, $b) => $b['deger'] <=> $a['deger']);

/* =========================================================
 *  3-4) KÂR KAYNAĞI, SIRALAMALAR
 * ========================================================= */
$karKaynak = pf_karKaynagi($tumRows, $turler);

$katkiListe = [];
foreach ($tumRows as $vid => $r) {
    $acik   = (float) $r['kzAna'];
    $kapali = (float) $r['gerceklesenKZ'] * (float) $r['kur'];
    $katkiListe[] = [
        'vid' => $vid, 'kod' => $r['kod'], 'ad' => $r['ad'],
        'renk' => $r['renk'] ?: $r['turRenk'], 'turAd' => $r['turAd'],
        'acik' => $acik, 'kapali' => $kapali, 'toplam' => $acik + $kapali,
        'deger' => (float) $r['degerAna'], 'pct' => $r['kzPct'],
        'kesinti' => (float) $r['komisyonAna'] + (float) $r['stopajAna'],
        'komisyonOran' => (float) $r['komisyonOran'], 'stopajOran' => (float) $r['stopajOran'],
        'pasif' => array_key_exists('aktifMi', $r) && !$r['aktifMi'],
        'kapaliPoz' => $r['miktar'] <= 1e-12,
    ];
}
usort($katkiListe, fn($a, $b) => $b['toplam'] <=> $a['toplam']);
$enKazandiran = array_slice(array_filter($katkiListe, fn($x) => $x['toplam'] > 0), 0, 8);
$enKaybettiren = array_slice(array_reverse(array_filter($katkiListe, fn($x) => $x['toplam'] < 0)), 0, 8);

$kesintiListe = array_values(array_filter($katkiListe, fn($x) => $x['kesinti'] > 1e-9));
usort($kesintiListe, fn($a, $b) => $b['kesinti'] <=> $a['kesinti']);
$kesintiListe = array_slice($kesintiListe, 0, 10);

/* =========================================================
 *  5) YATIRIMCI PROFİLİ
 * ========================================================= */
$profilIslemG = [];
foreach ($tumRows as $vid => $r) $profilIslemG[$vid] = $islemlerG[$vid] ?? [];
$profil = pf_yatirimciProfili($profilIslemG, $rows);
$yogun  = pf_yogunlasma($secRows);

/* Elde tutma: satılmış lotlar + HÂLÂ ELDE OLAN lotlar (FIFO, değer ağırlıklı) */
$lot = an_lotAnaliz($tumRows, $islemlerG, time());

/* Toplam kâr/zarar özeti */
$ozAcik = $ozKapali = 0.0;
foreach ($katkiListe as $x) { $ozAcik += $x['acik']; $ozKapali += $x['kapali']; }
$ozToplam = $ozAcik + $ozKapali;
$ozGetiri = $lot['alisToplam'] > 1e-9 ? $ozToplam / $lot['alisToplam'] * 100 : null;

/* Profil rozeti — tamamen tanımlayıcı, tavsiye değil */
$profilRozet = [];
$vadeGun = $lot['tumGun'] ?? $profil['ortTutmaGun'];
if ($vadeGun !== null) {
    $g = (float) $vadeGun;
    $ek = [];
    if ($lot['satilanGun'] !== null) $ek[] = 'satılanlar ort. ' . an_sure($lot['satilanGun']);
    if ($lot['acikGun'] !== null)    $ek[] = 'hâlâ elinizdekiler ort. ' . an_sure($lot['acikGun']);
    $ekMetin = $ek ? ' (' . implode(', ', $ek) . ')' : '';
    if ($g < 30)      $profilRozet[] = ['Kısa vadeli', 'Satılan + elde tutulan tüm pozisyonlar ortalama bir aydan az' . $ekMetin . '.'];
    elseif ($g < 180) $profilRozet[] = ['Orta vadeli', 'Satılan + elde tutulan tüm pozisyonlar ortalama 1-6 ay arası' . $ekMetin . '.'];
    else              $profilRozet[] = ['Uzun vadeli', 'Satılan + elde tutulan tüm pozisyonlar ortalama 6 aydan uzun' . $ekMetin . '.'];
}
if ($profil['aylikIslem'] !== null) {
    $a = $profil['aylikIslem'];
    if ($a >= 8)      $profilRozet[] = ['Yoğun işlem', 'Ayda ortalama ' . pf_num($a, 1) . ' işlem giriyorsunuz.'];
    elseif ($a >= 2)  $profilRozet[] = ['Düzenli işlem', 'Ayda ortalama ' . pf_num($a, 1) . ' işlem giriyorsunuz.'];
    else              $profilRozet[] = ['Seyrek işlem', 'Ayda ortalama ' . pf_num($a, 1) . ' işlem giriyorsunuz.'];
}
if ($yogun['hhi'] !== null) {
    if ($yogun['hhi'] >= 40)      $profilRozet[] = ['Yoğunlaşmış', 'Değerin büyük kısmı az sayıda varlıkta.'];
    elseif ($yogun['hhi'] >= 18)  $profilRozet[] = ['Orta dağılım', 'Birkaç varlık ağır bassa da dağılım var.'];
    else                          $profilRozet[] = ['Geniş dağılım', 'Değer birçok varlığa yayılmış.'];
}
if ($profil['isabetPct'] !== null) {
    $profilRozet[] = [
        'Satış isabeti %' . pf_num($profil['isabetPct'], 0),
        $profil['karliSatis'] . ' satış kârla, ' . $profil['zararliSatis'] . ' satış zararla kapandı.',
    ];
}

/* Veri sağlığı: kaç fiyat bayat, kaç işlemde karşılık eksik */
$bayatSayi = 0;
foreach ($rows as $r) { if (!empty($r['aktifMi']) && (int) $r['bayat'] >= 1) $bayatSayi++; }
$eksikKarsilik = 0;
foreach ($flatIslem as $t) { if ($t['karsilik_ana'] === null || $t['karsilik_altin'] === null) $eksikKarsilik++; }

/* =========================================================
 *  GRAFİK VERİSİ
 * ========================================================= */
$palet = ['#0E9384', '#2F6FED', '#C99700', '#7C3AED', '#E8590C', '#C0293B', '#158A5A', '#B45309', '#0EA5E9', '#DB2777', '#65A30D', '#64748B'];
$pi = 0; $varlikRenk = [];
foreach ($rows as $vid => $r) $varlikRenk[$vid] = $r['renk'] ?: $palet[$pi++ % count($palet)];

/* Kâr kaynağı pastası — yalnızca POZİTİF katkılar (pasta negatif dilim çizemez) */
$kaynakChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($karKaynak as $kk) {
    if ($kk['toplam'] > 0) {
        $kaynakChart['labels'][] = $kk['ad'];
        $kaynakChart['values'][] = round($kk['toplam'], 2);
        $kaynakChart['colors'][] = $kk['renk'];
    }
}
if (empty($kaynakChart['labels'])) $kaynakChart = null;

/* Kategori katkısı (pozitif/negatif) */
$katkiChart = ['labels' => [], 'acik' => [], 'kapali' => []];
foreach ($karKaynak as $kk) {
    $katkiChart['labels'][] = $kk['ad'];
    $katkiChart['acik'][]   = round($kk['acik'], 2);
    $katkiChart['kapali'][] = round($kk['kapali'], 2);
}
if (empty($katkiChart['labels'])) $katkiChart = null;

/* Varlık katkısı — en yüksek 15 mutlak katkı (yatay çubuk, daralmaz) */
$mutlak = $katkiListe;
usort($mutlak, fn($a, $b) => abs($b['toplam']) <=> abs($a['toplam']));
$mutlak = array_slice($mutlak, 0, 15);
usort($mutlak, fn($a, $b) => $b['toplam'] <=> $a['toplam']);
$varlikKatkiChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($mutlak as $m) {
    $varlikKatkiChart['labels'][] = $m['kod'];
    $varlikKatkiChart['values'][] = round($m['toplam'], 2);
    $varlikKatkiChart['colors'][] = $m['toplam'] >= 0 ? '#158A5A' : '#C0293B';
}
if (empty($varlikKatkiChart['labels'])) $varlikKatkiChart = null;

/* Aylık işlem yoğunluğu */
$aylikChart = ['labels' => [], 'alis' => [], 'satis' => []];
foreach ($profil['aylik'] as $ym => $d) {
    $aylikChart['labels'][] = $ym;
    $aylikChart['alis'][]   = $d['alis'];
    $aylikChart['satis'][]  = $d['satis'];
}
if (count($aylikChart['labels']) < 2) $aylikChart = null;

/* Ölçüt karşısında varlık bazında getiri — seçilebilir, en fazla 10 */
$olcutChart = null;
if (!empty($olcutVarlikKiyas)) {
    $olcutChart = ['ids' => [], 'labels' => [], 'adlar' => [], 'deger' => [], 'pct' => [], 'maks' => 10];
    foreach ($olcutVarlikKiyas as $vid => $ok) {
        if ($ok['pct'] === null) continue;
        $olcutChart['ids'][]    = (int) $vid;
        $olcutChart['labels'][] = $secRows[$vid]['kod'];
        $olcutChart['adlar'][]  = $secRows[$vid]['ad'];
        $olcutChart['deger'][]  = round((float) $secRows[$vid]['degerAna'], 2);
        $olcutChart['pct'][]    = round($ok['pct'], 2);
    }
    if (empty($olcutChart['ids'])) {
        $olcutChart = null;
    } else {
        $sirali = $olcutChart['deger'];
        arsort($sirali);
        $olcutChart['varsayilan'] = array_values(array_map(fn($i) => $olcutChart['ids'][$i], array_slice(array_keys($sirali), 0, 10)));
    }
}

/* Kategori değer dağılımı (pasta) */
$katDegerChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($katAnaliz as $ka) {
    if ($ka['deger'] <= 0) continue;
    $katDegerChart['labels'][] = $ka['ad'];
    $katDegerChart['values'][] = round($ka['deger'], 2);
    $katDegerChart['colors'][] = $ka['renk'];
}
if (empty($katDegerChart['labels'])) $katDegerChart = null;

$anData = [
    'anaKod' => $anaKod, 'anaSembol' => $anaSembol,
    'kaynak' => $kaynakChart, 'katki' => $katkiChart, 'varlikKatki' => $varlikKatkiChart,
    'aylik' => $aylikChart, 'olcut' => $olcutChart, 'katDeger' => $katDegerChart,
    'olcutKod' => $olcutSeri['kod'] ?? '',
];

$csrfToken = generateCsrfToken();
$initials  = mb_strtoupper(mb_substr($user['full_name'], 0, 1, 'UTF-8'), 'UTF-8');
$pctClass  = fn(?float $p) => $p === null ? '' : ($p >= 0 ? 'pos' : 'neg');

/** Filtre adresini kurar (diğer seçimleri korur) */
$anUrl = function (array $degis) use ($fKat, $fAcik, $olcutKey) {
    $q = array_merge(['kat' => $fKat ?: null, 'acik' => $fAcik ? 1 : null, 'olcut' => $olcutKey ?: null], $degis);
    $q = array_filter($q, fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'analiz' . (empty($q) ? '' : '?' . http_build_query($q));
};

/** Gün sayısını okunur süreye çevirir */
function an_sure(?float $gun): string
{
    if ($gun === null) return '—';
    if ($gun < 1)   return 'aynı gün';
    if ($gun < 45)  return pf_num($gun, 0) . ' gün';
    if ($gun < 365) return pf_num($gun / 30.44, 1) . ' ay';
    return pf_num($gun / 365.25, 1) . ' yıl';
}

/** İşlem tipi: 'alis' | 'satis' | null (okunamadı) */
function an_txTip(array $t): ?string
{
    foreach (['tip', 'islem_tipi', 'islem_turu', 'yon', 'islem_tur'] as $k) {
        if (!isset($t[$k]) || !is_string($t[$k])) continue;
        $v = mb_strtolower(trim($t[$k]), 'UTF-8');
        if ($v === '') continue;
        if (preg_match('/^(sat|sell|s$|çık|cik)/u', $v)) return 'satis';
        if (preg_match('/^(al|buy|a$|b$|gir)/u', $v))    return 'alis';
    }
    return null;
}

function an_txTarih(array $t): ?int
{
    foreach (['tarih', 'islem_tarihi', 'tarih_saat'] as $k) {
        if (!empty($t[$k])) {
            $ts = strtotime((string) $t[$k]);
            if ($ts !== false) return $ts;
        }
    }
    return null;
}

function an_txMiktar(array $t): float
{
    foreach (['miktar', 'adet'] as $k) {
        if (isset($t[$k]) && is_numeric($t[$k])) return abs((float) $t[$k]);
    }
    return 0.0;
}

/** İşlemin ana birim tutarı. Snapshot yoksa fiyat × miktar × güncel kur ile tahmin eder (eksik=true). */
function an_txTutarAna(array $t, float $miktar, float $kur): array
{
    if (isset($t['karsilik_ana']) && is_numeric($t['karsilik_ana']) && (float) $t['karsilik_ana'] != 0.0) {
        return ['v' => abs((float) $t['karsilik_ana']), 'eksik' => false];
    }
    if (isset($t['fiyat']) && is_numeric($t['fiyat'])) {
        return ['v' => abs((float) $t['fiyat']) * $miktar * ($kur > 0 ? $kur : 1.0), 'eksik' => true];
    }
    return ['v' => 0.0, 'eksik' => true];
}

/**
 * Lot (FIFO) analizi — varlık açık, kapanmış ya da pasif olsun fark etmez.
 *  - satilanGun : satılmış lotların ortalama elde tutma süresi (satış tutarı ağırlıklı)
 *  - acikGun    : HÂLÂ ELDEKİ lotların ortalama yaşı (güncel değer ağırlıklı)
 *  - tumGun     : ikisinin birleşimi
 *  - dagilim    : elde kalan değerin yaş kovalarına dağılımı
 *  - enEski     : en uzun süredir elde tutulan açık pozisyonlar
 */
function an_lotAnaliz(array $rows, array $islemlerG, int $simdi): array
{
    $out = [
        'satilanGun' => null, 'acikGun' => null, 'tumGun' => null,
        'dagilim' => [], 'enEski' => [], 'uyumsuz' => [],
        'alisSayisi' => 0, 'satisSayisi' => 0, 'tipsiz' => 0,
        'alisToplam' => 0.0, 'alisEksik' => 0,
    ];
    $kovalar = [
        ['ad' => '1 aydan az', 'maks' => 30.0,   'w' => 0.0],
        ['ad' => '1–6 ay',     'maks' => 182.6,  'w' => 0.0],
        ['ad' => '6–12 ay',    'maks' => 365.25, 'w' => 0.0],
        ['ad' => '1–3 yıl',    'maks' => 1095.75, 'w' => 0.0],
        ['ad' => '3 yıldan uzun', 'maks' => INF, 'w' => 0.0],
    ];
    $sK = $wK = $sA = $wA = 0.0;

    foreach ($rows as $vid => $r) {
        $txs = [];
        foreach ($islemlerG[$vid] ?? [] as $t) {
            $tip = an_txTip($t);
            $ts  = an_txTarih($t);
            $q   = an_txMiktar($t);
            if ($tip === null || $ts === null || $q <= 0) { $out['tipsiz']++; continue; }
            $txs[] = ['tip' => $tip, 'ts' => $ts, 'q' => $q, 't' => $t, 'id' => (int) ($t['id'] ?? 0)];
        }
        if (!$txs) continue;
        usort($txs, fn($a, $b) => [$a['ts'], $a['id']] <=> [$b['ts'], $b['id']]);

        $kur  = (float) ($r['kur'] ?? 1);
        $lots = [];
        foreach ($txs as $x) {
            $tu = an_txTutarAna($x['t'], $x['q'], $kur);
            if ($x['tip'] === 'alis') {
                $out['alisSayisi']++;
                $out['alisToplam'] += $tu['v'];
                if ($tu['eksik']) $out['alisEksik']++;
                $lots[] = ['ts' => $x['ts'], 'q' => $x['q'], 'u' => $tu['v'] / $x['q']];
            } else {
                $out['satisSayisi']++;
                $kalan = $x['q'];
                $birim = $tu['v'] / $x['q'];
                while ($kalan > 1e-12 && $lots) {
                    $al  = min($kalan, $lots[0]['q']);
                    $gun = max(0.0, ($x['ts'] - $lots[0]['ts']) / 86400);
                    $w   = $al * $birim;
                    $sK += $gun * $w; $wK += $w;
                    $lots[0]['q'] -= $al;
                    $kalan -= $al;
                    if ($lots[0]['q'] <= 1e-12) array_shift($lots);
                }
            }
        }

        /* Kalan lotlar — portföy motorundaki miktarla tutuyor mu? */
        $acikQ = 0.0;
        foreach ($lots as $l) $acikQ += $l['q'];
        $motorQ = (float) $r['miktar'];
        if (abs($acikQ - max(0.0, $motorQ)) > max(1e-6, abs($motorQ) * 1e-6)) {
            $out['uyumsuz'][] = $r['kod'] ?? ('#' . $vid);
            continue;
        }
        if ($acikQ <= 1e-12) continue;

        $deger = max(0.0, (float) $r['degerAna']);
        $enEskiTs = null; $vSum = 0.0; $vW = 0.0;
        foreach ($lots as $l) {
            $gun = max(0.0, ($simdi - $l['ts']) / 86400);
            $w   = $deger > 0 ? $deger * $l['q'] / $acikQ : $l['q'] * $l['u'];
            $sA += $gun * $w; $wA += $w;
            $vSum += $gun * $w; $vW += $w;
            foreach ($kovalar as $i => $kv) {
                if ($gun < $kv['maks']) { $kovalar[$i]['w'] += $w; break; }
            }
            if ($enEskiTs === null || $l['ts'] < $enEskiTs) $enEskiTs = $l['ts'];
        }
        if ($enEskiTs !== null) {
            $out['enEski'][] = [
                'vid' => $vid, 'kod' => $r['kod'], 'ad' => $r['ad'],
                'tarih' => $enEskiTs, 'gun' => max(0.0, ($simdi - $enEskiTs) / 86400),
                'ortGun' => $vW > 0 ? $vSum / $vW : null,
                'deger' => (float) $r['degerAna'], 'kz' => (float) $r['kzAna'],
                'pasif' => array_key_exists('aktifMi', $r) && !$r['aktifMi'],
            ];
        }
    }

    $out['satilanGun'] = $wK > 0 ? $sK / $wK : null;
    $out['acikGun']    = $wA > 0 ? $sA / $wA : null;
    $out['tumGun']     = ($wK + $wA) > 0 ? ($sK + $sA) / ($wK + $wA) : null;
    if ($wA > 0) {
        foreach ($kovalar as $kv) $out['dagilim'][] = ['ad' => $kv['ad'], 'pay' => $kv['w'] / $wA * 100];
    }
    usort($out['enEski'], fn($a, $b) => $b['gun'] <=> $a['gun']);
    $out['enEski'] = array_slice($out['enEski'], 0, 8);
    return $out;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Detaylı Analiz · Varlık Defteri</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/portfoy.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/mobil.css') ?>">
</head>
<body>
<div class="dash-shell">

  <nav class="dash-nav">
    <div class="dash-brand">
      <img src="assets/img/logo.png" alt="Varlık Defteri">
      <div class="name">Varlık Defteri</div>
    </div>

    <div class="nav-right">
      <a href="dashboard" class="pf-navlink">Ana Sayfa</a>
      <a href="portfoy" class="pf-navlink">Portföy</a>
      <a href="butce" class="pf-navlink">Bütçe</a>
      <a href="analiz" class="pf-navlink active">Detaylı Analiz</a>
      <a href="cikti" class="pf-navlink">Rapor</a>
      <?php if ((int) ($user['yetki'] ?? 0) === 1): ?>
      <a href="admin/" class="pf-navlink" style="color:#b42318;">Yönetim</a>
      <?php endif; ?>
      <div class="nav-desktop-links avatar-dropdown">
        <button type="button" class="avatar-btn" id="avatar-btn" title="<?= e($user['full_name']) ?>">
          <?php if (hasViewableAvatar($user)): ?>
            <img src="<?= e(avatarUrl($user)) ?>" alt="">
          <?php else: ?>
            <?= e($initials) ?>
          <?php endif; ?>
        </button>
        <div class="dropdown-panel" id="dropdown-panel">
          <div style="padding:8px 12px 10px;">
            <div style="font-size:.85rem; font-weight:600;"><?= e($user['full_name']) ?></div>
            <div style="font-size:.72rem; color:var(--text-faint);">@<?= e($user['username']) ?></div>
          </div>
          <div class="dropdown-divider"></div>
          <a href="dashboard?tab=settings" class="dropdown-item" style="display:block; text-decoration:none;">Hesap Ayarları</a>
          <?php if ((int) $user['pin_enabled'] === 1): ?>
          <form method="POST" action="dashboard">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="lock_session">
            <button type="submit" class="dropdown-item">Oturumu Kilitle</button>
          </form>
          <?php endif; ?>
        </div>
      </div>

      <button type="button" class="menu-btn" id="menu-btn" aria-label="Menü">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
      </button>
    </div>
  </nav>

  <div class="mobile-menu-overlay" id="mobile-menu-overlay"></div>
  <aside class="mobile-menu" id="mobile-menu">
    <div class="mobile-menu-head">
      <div class="avatar-btn">
        <?php if (hasViewableAvatar($user)): ?>
          <img src="<?= e(avatarUrl($user)) ?>" alt="">
        <?php else: ?>
          <?= e($initials) ?>
        <?php endif; ?>
      </div>
      <div>
        <div style="font-size:.88rem; font-weight:600;"><?= e($user['full_name']) ?></div>
        <div style="font-size:.72rem; color:var(--text-faint);">@<?= e($user['username']) ?></div>
      </div>
      <button type="button" class="mobile-menu-close" id="mobile-menu-close">&times;</button>
    </div>
    <a href="dashboard" class="mobile-menu-item" style="display:block; text-decoration:none;">Ana Sayfa</a>
    <a href="portfoy" class="mobile-menu-item" style="display:block; text-decoration:none;">Portföy</a>
    <a href="butce" class="mobile-menu-item" style="display:block; text-decoration:none;">Bütçe</a>
    <a href="cikti" class="mobile-menu-item" style="display:block; text-decoration:none;">Rapor</a>
    <?php if ((int) ($user['yetki'] ?? 0) === 1): ?>
    <a href="admin/" class="mobile-menu-item" style="display:block; text-decoration:none; color:#b42318;">Yönetim Paneli</a>
    <?php endif; ?>
    <?php if ((int) $user['pin_enabled'] === 1): ?>
    <form method="POST" action="dashboard">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="lock_session">
      <button type="submit" class="mobile-menu-item">Oturumu Kilitle</button>
    </form>
    <?php endif; ?>
  </aside>

  <main class="dash-main pf-main">

    <div class="section-head" style="margin-top:18px;">
      <h3>Detaylı Analiz</h3>
      <div class="desc">Portföyünüzü farklı ölçütlere karşı tartan, kazancın nereden geldiğini gösteren ve işlem alışkanlıklarınızı özetleyen genişletilmiş analiz sayfası. Bu sayfa hiçbir kaydınızı değiştirmez.
        <a href="portfoy?tab=analiz">← Portföy &gt; Analiz sekmesine dön</a></div>
    </div>

    <?php if ($toplamIslem === 0): ?>
      <div class="pf-empty-hero">
        <h2>Analiz için önce işlem gerekli</h2>
        <p>Portföy sayfasından varlıklarınızı ekleyip alış/satış işlemlerinizi girdikten sonra bu sayfa;
           kıyaslar, kâr kaynağı dağılımı ve yatırımcı profili ile dolacak.</p>
        <div class="btn-row" style="max-width:360px;"><a href="portfoy?tab=varliklar" class="btn" style="text-decoration:none; text-align:center;">Portföye Git</a></div>
      </div>
    <?php else: ?>

    <!-- ===================== FİLTRE ===================== -->
    <form method="GET" action="analiz" class="pf-analiz-filtre" data-an-filtre>
      <div class="f">
        <label for="an-kat">Kapsam</label>
        <select name="kat" id="an-kat" class="pf-select">
          <option value="0">Tüm portföy</option>
          <?php foreach ($turler as $tid => $t): ?>
          <option value="<?= $tid ?>" <?= $fKat === $tid ? 'selected' : '' ?>><?= e($t['ad']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="f">
        <label for="an-olcut">Kıyas ölçütü</label>
        <select name="olcut" id="an-olcut" class="pf-select">
          <?php
            $gruplar = [];
            foreach ($olcutSecenek as $key => $o) $gruplar[$o['grup']][$key] = $o['ad'];
            foreach ($gruplar as $grupAd => $ogeler): ?>
          <optgroup label="<?= e($grupAd) ?>">
            <?php foreach ($ogeler as $key => $ad): ?>
            <option value="<?= e($key) ?>" <?= $olcutKey === $key ? 'selected' : '' ?>><?= e($ad) ?></option>
            <?php endforeach; ?>
          </optgroup>
          <?php endforeach; ?>
        </select>
        <div class="field-hint muted">"Aynı parayla o gün bunu alsaydım?" kıyası bu ölçüte göre yapılır.</div>
      </div>
      <div class="f f-kutu pf-check">
        <label>
          <input type="checkbox" name="acik" value="1" <?= $fAcik ? 'checked' : '' ?>>
          <span>Yalnızca elimdeki (açık) pozisyonlar</span>
        </label>
      </div>
      <div class="f f-btn">
        <button type="submit" class="btn pf-btn-fit">Uygula</button>
        <?php if ($fKat || $fAcik): ?><a href="analiz" class="pf-linkbtn">Sıfırla</a><?php endif; ?>
      </div>
    </form>

    <div class="pf-secim-baslik">
      <span class="ad"><?= e($secAd) ?></span>
      <span class="pf-mini muted"><?= (int) $sec['varlikSayisi'] ?> varlık · <?= count($secIslem) ?> işlem · değer <?= e(pf_num($sec['deger'])) ?> <?= e($anaSembol) ?>
        · <?= (int) $sayAcik ?> açık, <?= (int) $sayKapali ?> tamamı satılmış<?= $sayPasif ? ', ' . (int) $sayPasif . ' pasif' : '' ?></span>
    </div>

    <!-- ===================== GENEL ÖZET ===================== -->
    <div class="section-head">
      <h3>Genel Özet</h3>
      <div class="desc">Elinizdeki, tamamı satılmış ve pasife alınmış tüm varlıklar dahil; satışlardan gerçekleşen kâr/zarar da toplama girer.</div>
    </div>
    <div class="cards pf-cards4">
      <div class="card">
        <div class="l">Güncel değer</div>
        <div class="v"><?= e(pf_num($sec['deger'])) ?> <span class="pf-mini muted"><?= e($anaSembol) ?></span></div>
        <?php if ($sayPasif): ?><div class="pf-mini muted">pasif varlıklar: <?= e(pf_num($pasifDeger)) ?> <?= e($anaSembol) ?></div><?php endif; ?>
      </div>
      <div class="card">
        <div class="l">Açık pozisyon K/Z</div>
        <div class="v <?= $ozAcik >= 0 ? 'ok' : 'bad' ?>"><?= $ozAcik >= 0 ? '+' : '−' ?><?= e(pf_num(abs($ozAcik))) ?></div>
        <div class="pf-mini muted">hâlâ elinizdekiler</div>
      </div>
      <div class="card">
        <div class="l">Gerçekleşen K/Z</div>
        <div class="v <?= $ozKapali >= 0 ? 'ok' : 'bad' ?>"><?= $ozKapali >= 0 ? '+' : '−' ?><?= e(pf_num(abs($ozKapali))) ?></div>
        <div class="pf-mini muted">satışlardan (kapanmış dahil)</div>
      </div>
      <div class="card">
        <div class="l">Toplam K/Z</div>
        <div class="v <?= $ozToplam >= 0 ? 'ok' : 'bad' ?>"><?= $ozToplam >= 0 ? '+' : '−' ?><?= e(pf_num(abs($ozToplam))) ?></div>
        <div class="pf-mini muted"><?= $ozGetiri !== null ? 'toplam alışa göre ' . e(pf_pct($ozGetiri)) : 'alış tutarı hesaplanamadı' ?></div>
      </div>
    </div>

    <!-- ===================== ZAMAN İÇİNDE PERFORMANS ===================== -->
    <div class="section-head">
      <h3>Zaman İçinde Performans</h3>
      <div class="desc">Portföyünüzün seçtiğiniz tarih aralığındaki seyri; dolar, altın, enflasyon veya istediğiniz bir varlıkla yan yana.
        Aralığı değiştirdiğinizde grafikler sayfa yenilenmeden güncellenir. Bu bölüm kapsam filtresinden bağımsızdır: tüm portföyü ve kategorileri gösterir.</div>
    </div>

    <?php if ($perfVeri === null): ?>
      <div class="empty-state">Zaman grafikleri için en az iki farklı güne ait veri gerekir. İşlem girdikçe ve Fiyatlar sekmesinden fiyat güncelledikçe bu bölüm dolar.</div>
    <?php else: ?>
    <div class="pf-panel an-perf" id="an-perf">
      <div class="an-aralik">
        <div class="an-hizli" role="group" aria-label="Hızlı aralık">
          <button type="button" class="pf-mini-btn" data-aralik="1a">1 Ay</button>
          <button type="button" class="pf-mini-btn" data-aralik="3a">3 Ay</button>
          <button type="button" class="pf-mini-btn" data-aralik="6a">6 Ay</button>
          <button type="button" class="pf-mini-btn" data-aralik="yb">Yılbaşından</button>
          <button type="button" class="pf-mini-btn" data-aralik="1y">1 Yıl</button>
          <button type="button" class="pf-mini-btn vurgu" data-aralik="tum">Tümü</button>
        </div>
        <div class="an-tarihler">
          <label>Başlangıç <input type="date" id="an-bas" class="pf-select"></label>
          <label>Bitiş <input type="date" id="an-son" class="pf-select"></label>
        </div>
      </div>

      <div class="an-ozet" id="an-ozet"></div>

      <div class="an-chipler">
        <span class="pf-mini muted">Karşılaştır:</span>
        <span id="an-temel-chip" class="an-chip-grup"></span>
        <span id="an-ekstra-chip" class="an-chip-grup"></span>
        <select id="an-ekstra-sec" class="pf-select an-ekstra-sec" aria-label="Başka bir varlık veya para birimi ekle"></select>
      </div>

      <h4 class="an-grafik-baslik">Getiri karşılaştırması <span class="pf-mini muted">(aralık başı = %0; para ekleme/çıkarma performansı bozmaz)</span></h4>
      <div class="pf-chart-box lg"><canvas id="ch-perf-ana"></canvas></div>
    </div>

    <div class="pf-grid2">
      <div class="pf-panel">
        <h3>Göreli Performans</h3>
        <div class="desc">Portföy, ölçütten ne kadar önde (+) veya geride (−)? Sıfır çizgisinin üstü ölçütü yendiğiniz yerdir.</div>
        <div class="pf-chart-box"><canvas id="ch-perf-goreli"></canvas></div>
      </div>
      <div class="pf-panel">
        <h3>Portföy Değeri ve Net Yatırılan</h3>
        <div class="desc">Alan: portföyün değeri. Çizgi: o güne dek yatırdığınızdan satışları çıkarılmış net tutar. İkisi arasındaki fark kazancınızdır.</div>
        <div class="pf-chart-box"><canvas id="ch-perf-deger"></canvas></div>
      </div>
    </div>

    <div class="pf-grid2">
      <?php if (!empty($perfVeri['enfVar'])): ?>
      <div class="pf-panel">
        <h3>Reel Değer (Enflasyondan Arındırılmış)</h3>
        <div class="desc">Aynı portföy değeri, aralığın bitişindeki paranın alım gücüyle ifade edilir. Makas açılıyorsa değeriniz enflasyonu aşıyor demektir.</div>
        <div class="pf-chart-box"><canvas id="ch-perf-reel"></canvas></div>
      </div>
      <?php endif; ?>
      <div class="pf-panel">
        <h3>Zirveden Düşüş</h3>
        <div class="desc">Portföy getirisinin, aralık içindeki en yüksek noktasından ne kadar aşağıda olduğu. Derin çukurlar dalgalanmayı gösterir.</div>
        <div class="pf-chart-box"><canvas id="ch-perf-dd"></canvas></div>
      </div>
    </div>

    <?php if (!empty($perfVeri['usd'])): ?>
    <div class="pf-panel" id="an-usd" style="margin-top:18px;">
      <h3>Dolar Bazında Performans <span class="pf-mini muted">(<?= e($perfVeri['usdKod']) ?>)</span></h3>
      <div class="desc">Portföyü dolara çevirip bakar: liranın değer kaybı çıkarıldığında gerçekten kazanıyor muyum? Her günün değeri o günün dolar kuruyla çevrilir.
        <?= !empty($perfVeri['enfUsdVar']) ? 'Dolar enflasyonu çizgisi, dolarınızın alım gücünü koruyan getiriyi gösterir; üstündeyseniz dolar bazında da reel kazanç vardır.' : '<strong>Dolar enflasyonu verisi girilmemiş</strong> — Enflasyon sayfasında ' . e($perfVeri['usdKod']) . ' için aylık oranları girerseniz dolar enflasyonu çizgisi de görünür.' ?></div>
      <div class="an-ozet" id="an-usd-ozet"></div>
      <h4 class="an-grafik-baslik">Dolar bazında getiri <span class="pf-mini muted">(aralık başı = %0)</span></h4>
      <div class="pf-chart-box lg"><canvas id="ch-usd-getiri"></canvas></div>
      <div class="pf-grid2" style="margin-top:14px;">
        <div>
          <h4 class="an-grafik-baslik">Portföy değeri ve net yatırılan <span class="pf-mini muted">(<?= e($perfVeri['usdKod']) ?>)</span></h4>
          <div class="pf-chart-box"><canvas id="ch-usd-deger"></canvas></div>
        </div>
        <?php if (!empty($perfVeri['usd']['enf'])): ?>
        <div>
          <h4 class="an-grafik-baslik">Reel dolar değeri <span class="pf-mini muted">(dolar enflasyonundan arındırılmış)</span></h4>
          <div class="pf-chart-box"><canvas id="ch-usd-reel"></canvas></div>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="pf-panel" style="margin-top:18px;">
      <h3>Kategori Performansı</h3>
      <div class="desc">Her kategorinin kendi getirisi (aralık başı = %0). Kategori içine yapılan alış/satışlar getiriyi etkilemez.</div>
      <div class="an-chipler" id="an-kat-chip"></div>
      <div class="pf-chart-box lg"><canvas id="ch-perf-kat"></canvas></div>
    </div>

    <div class="pf-panel" style="margin-top:18px;">
      <h3>Kategori Dağılımı Zamanla</h3>
      <div class="desc">Portföyün hangi kategoride ne kadar durduğu. Değer görünümünde toplam yükseklik portföy değeridir; pay görünümünde her gün %100'e normalize edilir.</div>
      <div class="an-chipler">
        <button type="button" class="pf-mini-btn vurgu" data-alan-mod="deger">Değer</button>
        <button type="button" class="pf-mini-btn" data-alan-mod="pay">Pay %</button>
      </div>
      <div class="pf-chart-box lg"><canvas id="ch-perf-alan"></canvas></div>
    </div>

    <div class="pf-panel" style="margin-top:18px;">
      <h3>Varlık Performansı</h3>
      <div class="desc">Seçtiğiniz varlıkların getirisi, aynı aralıkta ve aynı başlangıçla. En çok işlem hacmi olan 24 varlık listelenir; aynı anda en fazla 8 seçilebilir.</div>
      <div class="pf-secici" id="an-varlik-secici">
        <div class="pf-secici-ust">
          <span class="pf-mini muted"><span id="an-varlik-sayac">0</span> / 8 seçili</span>
          <span class="pf-secici-btnlar"><button type="button" class="pf-mini-btn" data-perf-temizle>Temizle</button></span>
        </div>
        <div class="pf-secici-liste" id="an-varlik-liste"></div>
      </div>
      <div class="pf-chart-box lg"><canvas id="ch-perf-varlik"></canvas></div>
    </div>
    <?php endif; ?>

    <!-- ===================== 1) SERBEST KIYAS ===================== -->
    <?php if ($olcutSeri !== null && $olcutKiyas !== null): ?>
    <div class="section-head">
      <h3><?= e($olcutSeri['kod']) ?> Karşısında Durumunuz</h3>
      <div class="desc">
        "Bu paranın tamamıyla, işlemleri yaptığım günlerde <strong><?= e($olcutSeri['ad']) ?></strong> alsaydım bugün ne kadarım olurdu?"
        Her işlemin ana birim karşılığı, o günkü <?= e($olcutSeri['kod']) ?> fiyatına bölünür; alışlar eklenir, satışlar düşülür.
        <?= $olcutSeri['bugun'] > 0 ? 'Bugünkü ölçüt fiyatı: ' . e(pf_price((float) $olcutSeri['bugun'])) . ' ' . e($anaKod) . '.' : '<strong>Ölçütün güncel fiyatı girilmemiş.</strong>' ?>
      </div>
    </div>

    <div class="kiyas-strip kiyas-strip-4">
      <div class="kiyas-item">
        <div class="l">Yatırdığınızın ölçüt karşılığı</div>
        <div class="v"><?= $olcutKiyas['netBirim'] > 0 ? e(pf_num($olcutKiyas['netBirim'], 4)) : '—' ?></div>
        <div class="s">işlem günlerindeki fiyatlarla <?= e($olcutSeri['kod']) ?></div>
      </div>
      <div class="kiyas-item">
        <div class="l">Bugünkü değerin karşılığı</div>
        <div class="v"><?= $olcutKiyas['bugunBirim'] !== null ? e(pf_num($olcutKiyas['bugunBirim'], 4)) : '—' ?></div>
        <div class="s">bugünkü fiyatla <?= e($olcutSeri['kod']) ?></div>
      </div>
      <div class="kiyas-item">
        <div class="l">Fark</div>
        <div class="v <?= $olcutKiyas['fark'] !== null ? ($olcutKiyas['fark'] >= 0 ? 'pos' : 'neg') : '' ?>">
          <?= $olcutKiyas['fark'] !== null ? ($olcutKiyas['fark'] >= 0 ? '+' : '−') . e(pf_num(abs($olcutKiyas['fark']), 4)) : '—' ?>
        </div>
        <div class="s"><?= e($olcutSeri['kod']) ?> cinsinden net kazanç / kayıp</div>
      </div>
      <div class="kiyas-item">
        <div class="l">Getiri</div>
        <div class="v <?= $pctClass($olcutKiyas['pct']) ?>"><?= e(pf_pct($olcutKiyas['pct'])) ?></div>
        <div class="s">
          <?php if ($olcutKiyas['pct'] === null): ?>
            hesaplanamadı<?= $olcutKiyas['eksik'] ? ' (eksik karşılık verisi)' : '' ?>
          <?php elseif ($olcutKiyas['pct'] >= 0): ?>
            <?= e($olcutSeri['kod']) ?> almış olmaktan daha iyisiniz
          <?php else: ?>
            <?= e($olcutSeri['kod']) ?> almak daha kârlı olurdu
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($olcutKiyas['eksik']): ?>
    <div class="pf-note">Bazı işlemlerde "işlem anı ana birim karşılığı" boş olduğu için kıyasa dahil edilemedi. İşlemler sekmesinden ilgili kayıtları düzenleyip o günkü kuru girerseniz sonuç netleşir.</div>
    <?php endif; ?>

    <?php if ($olcutChart !== null): ?>
    <div class="pf-panel" style="margin-top:18px;">
      <h3>Varlık Bazında — <?= e($olcutSeri['kod']) ?> Karşısında</h3>
      <div class="desc">Her varlık, aynı parayla o gün <?= e($olcutSeri['kod']) ?> alınmış olsaydı elde edilecek sonuca göre yüzde kaç önde/geride?
        Grafik okunabilir kalsın diye aynı anda en fazla <?= (int) $olcutChart['maks'] ?> varlık gösterilir.</div>

      <div class="pf-secici" id="olcut-secici">
        <div class="pf-secici-ust">
          <span class="pf-mini muted"><span id="olcut-sayac">0</span> / <?= (int) $olcutChart['maks'] ?> seçili</span>
          <span class="pf-secici-btnlar">
            <button type="button" class="pf-mini-btn" data-olcut-eylem="buyuk">En büyük <?= (int) $olcutChart['maks'] ?></button>
            <button type="button" class="pf-mini-btn" data-olcut-eylem="temizle">Temizle</button>
          </span>
        </div>
        <div class="pf-secici-liste">
          <?php foreach ($olcutChart['ids'] as $i => $ovid): ?>
          <label class="pf-secici-oge" data-olcut-oge="<?= (int) $ovid ?>">
            <input type="checkbox" value="<?= (int) $ovid ?>" data-olcut-kutu>
            <span class="coin sm" style="--c: <?= e($varlikRenk[$ovid] ?? '#64748B') ?>"><?= e($olcutChart['labels'][$i]) ?></span>
            <span class="ad"><?= e($olcutChart['adlar'][$i]) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="pf-secici-uyari" id="olcut-uyari" hidden>En fazla <?= (int) $olcutChart['maks'] ?> varlık seçebilirsiniz.</div>
      </div>

      <div class="pf-chart-box lg"><canvas id="ch-an-olcut"></canvas></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <!-- ===================== 2) KATEGORİ KARŞILAŞTIRMA ===================== -->
    <div class="section-head">
      <h3>Kategori Karşılaştırma</h3>
      <div class="desc">Her kategori; portföy payı, maliyeti, kâr/zararı, kesintileri ve seçili ölçüt karşısındaki durumuyla yan yana.</div>
    </div>

    <?php if (empty($katAnaliz)): ?>
      <div class="empty-state">Gösterilecek kategori yok.</div>
    <?php else: ?>
    <div class="log-table-wrap">
      <table class="log-table pf-table">
        <thead><tr>
          <th>Kategori</th><th class="r">Varlık</th><th class="r">Değer (<?= e($anaKod) ?>)</th><th class="r">Pay</th>
          <th class="r">Hedef</th><th class="r">Net yatırım</th><th class="r">Nominal</th><th class="r">Reel</th>
          <th class="r"><?= e($usdRefKod) ?></th><th class="r"><?= e($usdRefKod) ?> reel</th><th class="r">Altın</th>
          <th class="r"><?= e($olcutSeri['kod'] ?? '—') ?> karşısında</th><th class="r">Gerçekleşen K/Z</th><th class="r">Kesinti</th>
        </tr></thead>
        <tbody>
          <?php foreach ($katAnaliz as $tid => $ka): ?>
          <tr>
            <td><span class="chip" style="--c: <?= e($ka['renk']) ?>"><?= e($ka['ad']) ?></span></td>
            <td class="r"><?= (int) $ka['varlikSayisi'] ?></td>
            <td class="r"><strong><?= e(pf_num($ka['deger'])) ?></strong></td>
            <td class="r">%<?= e(pf_num($ka['pay'], 1)) ?></td>
            <td class="r"><?= $ka['hedef'] !== null ? '%' . e(pf_num($ka['hedef'], 1)) : '—' ?></td>
            <td class="r"><?= $ka['netAna'] > 0 ? e(pf_num($ka['netAna'])) : '—' ?></td>
            <td class="r"><span class="<?= $pctClass($ka['kiyas']['nominal']['pct']) ?>"><?= e(pf_pct($ka['kiyas']['nominal']['pct'])) ?></span></td>
            <td class="r"><span class="<?= $pctClass($ka['kiyas']['reel']['pct']) ?>"><?= e(pf_pct($ka['kiyas']['reel']['pct'])) ?></span></td>
            <?php foreach (['usd', 'usdReel', 'altin'] as $kk): $kv = $ka['kiyas'][$kk] ?? ['pct' => null, 'not' => null]; ?>
            <td class="r"><span class="<?= $pctClass($kv['pct']) ?>"<?= $kv['pct'] === null && !empty($kv['not']) ? ' title="' . e($kv['not']) . '"' : '' ?>><?= e(pf_pct($kv['pct'])) ?></span></td>
            <?php endforeach; ?>
            <td class="r"><span class="<?= $pctClass($ka['olcut']['pct'] ?? null) ?>"><?= e(pf_pct($ka['olcut']['pct'] ?? null)) ?></span></td>
            <td class="r"><?php $gz = (float) $ka['gerceklesen']; ?><?= abs($gz) > 1e-9 ? '<span class="' . ($gz >= 0 ? 'pos' : 'neg') . '">' . ($gz >= 0 ? '+' : '−') . e(pf_num(abs($gz))) . '</span>' : '<span class="muted">—</span>' ?></td>
            <td class="r"><?= $ka['kesinti'] > 1e-9 ? '<span class="neg">−' . e(pf_num($ka['kesinti'])) . '</span>' : '<span class="muted">—</span>' ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <div class="pf-grid2">
      <?php if ($katDegerChart !== null): ?>
      <div class="pf-panel">
        <h3>Kategori Değer Dağılımı</h3>
        <div class="desc">Seçili kapsamdaki güncel değer payları</div>
        <div class="pf-chart-box"><canvas id="ch-an-katdeger"></canvas></div>
      </div>
      <?php endif; ?>
      <?php if ($kaynakChart !== null): ?>
      <div class="pf-panel">
        <h3>Kazanç Hangi Kategoriden Geldi?</h3>
        <div class="desc">Kâr getiren kategorilerin toplam kazançtaki payı (gerçekleşen + gerçekleşmemiş). Zarardaki kategoriler pastada yer almaz; alttaki çubuk grafikte görünürler.</div>
        <div class="pf-chart-box"><canvas id="ch-an-kaynak"></canvas></div>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($katkiChart !== null): ?>
    <div class="pf-panel" style="margin-top:18px;">
      <h3>Kategori Katkısı — Gerçekleşen ve Gerçekleşmemiş</h3>
      <div class="desc">Koyu çubuk: hâlâ elinizdeki pozisyonların kâr/zararı. Açık çubuk: satışlardan gerçekleşen kâr/zarar. Sıfırın altı zarardır.</div>
      <div class="pf-chart-box lg"><canvas id="ch-an-katki"></canvas></div>
    </div>
    <?php endif; ?>

    <!-- ===================== 3) VARLIK SIRALAMALARI ===================== -->
    <div class="section-head">
      <h3>Varlık Sıralamaları</h3>
      <div class="desc">Toplam katkı = elinizdeki pozisyonun kâr/zararı + o varlıktan gerçekleşen kâr/zarar (ana birim). Tamamı satılmış ve pasife alınmış varlıklar da dahildir.</div>
    </div>

    <div class="pf-grid2" style="margin-top:0;">
      <div class="pf-panel">
        <h3>En Çok Kazandıranlar</h3>
        <div class="pf-mover-list">
          <?php if (empty($enKazandiran)): ?>
            <div class="pf-mini muted" style="padding:10px 0;">Kâr getiren varlık yok.</div>
          <?php endif; ?>
          <?php foreach ($enKazandiran as $x): ?>
          <div class="pf-mover">
            <span class="coin" style="--c: <?= e($varlikRenk[$x['vid']] ?? '#64748B') ?>"><?= e($x['kod']) ?></span>
            <span class="pf-mover-ad"><?= e($x['ad']) ?><br><span class="pf-mini muted"><?= e($x['turAd']) ?><?= $x['pasif'] ? ' · pasif' : '' ?><?= $x['kapaliPoz'] ? ' · tamamı satılmış' : '' ?></span></span>
            <span class="pf-mover-pct pos">+<?= e(pf_num($x['toplam'])) ?> <?= e($anaSembol) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="pf-panel">
        <h3>En Çok Kaybettirenler</h3>
        <div class="pf-mover-list">
          <?php if (empty($enKaybettiren)): ?>
            <div class="pf-mini muted" style="padding:10px 0;">Zarardaki varlık yok.</div>
          <?php endif; ?>
          <?php foreach ($enKaybettiren as $x): ?>
          <div class="pf-mover">
            <span class="coin" style="--c: <?= e($varlikRenk[$x['vid']] ?? '#64748B') ?>"><?= e($x['kod']) ?></span>
            <span class="pf-mover-ad"><?= e($x['ad']) ?><br><span class="pf-mini muted"><?= e($x['turAd']) ?><?= $x['pasif'] ? ' · pasif' : '' ?><?= $x['kapaliPoz'] ? ' · tamamı satılmış' : '' ?></span></span>
            <span class="pf-mover-pct neg">−<?= e(pf_num(abs($x['toplam']))) ?> <?= e($anaSembol) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <?php if ($varlikKatkiChart !== null): ?>
    <div class="pf-panel" style="margin-top:18px;">
      <h3>Varlık Katkı Sıralaması</h3>
      <div class="desc">En yüksek etkiye sahip 15 varlık (yatay çubuk — varlık sayısı artsa da daralmaz).</div>
      <div class="pf-chart-box" style="height:<?= max(220, count($varlikKatkiChart['labels']) * 26 + 60) ?>px;"><canvas id="ch-an-varlik"></canvas></div>
    </div>
    <?php endif; ?>

    <!-- ===================== 4) KESİNTİLER ===================== -->
    <div class="section-head">
      <h3>En Çok Kesinti Yiyen Varlıklar</h3>
      <div class="desc">Bugün tamamını bozdurmanız hâlinde komisyon/makas ve stopaj olarak ödeyeceğiniz tutarlar. Oranları Portföy &gt; Varlıklar &gt; Düzenle ekranından girersiniz.</div>
    </div>
    <?php if (empty($kesintiListe)): ?>
      <div class="empty-state">Hiçbir varlığa komisyon/stopaj oranı girilmemiş — kesinti hesaplanmıyor.</div>
    <?php else: ?>
    <div class="log-table-wrap">
      <table class="log-table pf-table">
        <thead><tr><th>Varlık</th><th>Kategori</th><th class="r">Değer</th><th class="r">Komisyon</th><th class="r">Stopaj</th><th class="r">Toplam kesinti</th><th class="r">Değerin %'si</th></tr></thead>
        <tbody>
          <?php foreach ($kesintiListe as $x): $r = $tumRows[$x['vid']]; ?>
          <tr>
            <td><span class="coin sm" style="--c: <?= e($varlikRenk[$x['vid']] ?? '#64748B') ?>"><?= e($x['kod']) ?></span> <?= e($x['ad']) ?></td>
            <td><span class="chip" style="--c: <?= e($r['turRenk']) ?>"><?= e($x['turAd']) ?></span></td>
            <td class="r"><?= e(pf_num($x['deger'])) ?></td>
            <td class="r"><?= $x['komisyonOran'] > 0 ? '−' . e(pf_num((float) $r['komisyonAna'])) . ' <span class="pf-mini muted">%' . e(pf_price($x['komisyonOran'])) . '</span>' : '—' ?></td>
            <td class="r"><?= $x['stopajOran'] > 0 ? '−' . e(pf_num((float) $r['stopajAna'])) . ' <span class="pf-mini muted">%' . e(pf_price($x['stopajOran'])) . '</span>' : '—' ?></td>
            <td class="r"><strong class="neg">−<?= e(pf_num($x['kesinti'])) ?></strong></td>
            <td class="r"><?= $x['deger'] > 0 ? '%' . e(pf_num($x['kesinti'] / $x['deger'] * 100, 2)) : '—' ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <!-- ===================== 5) YATIRIMCI PROFİLİ ===================== -->
    <div class="section-head">
      <h3>Yatırımcı Profiliniz</h3>
      <div class="desc">Girdiğiniz işlemlerden çıkarılan tanımlayıcı özet — yatırım tavsiyesi değildir, yalnızca kendi alışkanlıklarınızın aynasıdır.</div>
    </div>

    <?php if (!empty($profilRozet)): ?>
    <div class="an-rozetler">
      <?php foreach ($profilRozet as [$baslik, $aciklama]): ?>
      <div class="an-rozet">
        <div class="b"><?= e($baslik) ?></div>
        <div class="a"><?= e($aciklama) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="cards pf-cards4">
      <div class="card">
        <div class="l">Toplam işlem</div>
        <div class="v"><?= (int) $profil['toplamIslem'] ?> <span class="pf-mini muted"><?= (int) $profil['alisAdet'] ?> alış · <?= (int) $profil['satisAdet'] ?> satış</span></div>
      </div>
      <div class="card">
        <div class="l">İşlem sıklığı</div>
        <div class="v"><?= $profil['aylikIslem'] !== null ? e(pf_num($profil['aylikIslem'], 1)) . ' <span class="pf-mini muted">işlem/ay</span>' : '—' ?></div>
      </div>
      <div class="card">
        <div class="l">Elde tutma — satılanlar</div>
        <div class="v"><?= e(an_sure($lot['satilanGun'] ?? $profil['ortTutmaGun'])) ?></div>
        <div class="pf-mini muted">satılmış lotlar (FIFO)</div>
      </div>
      <div class="card">
        <div class="l">Elde tutma — elinizdekiler</div>
        <div class="v"><?= e(an_sure($lot['acikGun'])) ?></div>
        <div class="pf-mini muted">hâlâ tuttuğunuz lotların yaşı</div>
      </div>
      <div class="card">
        <div class="l">Elde tutma — tümü</div>
        <div class="v"><?= e(an_sure($lot['tumGun'])) ?></div>
        <div class="pf-mini muted">satılan + elde olan, değer ağırlıklı</div>
      </div>
      <div class="card">
        <div class="l">En eski açık pozisyon</div>
        <?php $enEski = $lot['enEski'][0] ?? null; ?>
        <div class="v"><?= $enEski ? e(an_sure($enEski['gun'])) : '—' ?></div>
        <div class="pf-mini muted"><?= $enEski ? e($enEski['kod']) . ' · ilk alış ' . e(date('d.m.Y', $enEski['tarih'])) : '' ?></div>
      </div>
      <div class="card">
        <div class="l">Portföy yaşı</div>
        <div class="v"><?= e(an_sure($profil['portfoyYasiGun'] !== null ? (float) $profil['portfoyYasiGun'] : null)) ?></div>
        <div class="pf-mini muted"><?= $profil['ilkTarih'] ? 'ilk işlem ' . e(date('d.m.Y', strtotime($profil['ilkTarih']))) : '' ?></div>
      </div>
      <div class="card">
        <div class="l">Kârla kapanan satış</div>
        <div class="v ok"><?= (int) $profil['karliSatis'] ?> <span class="pf-mini">+<?= e(pf_num($profil['karToplam'])) ?></span></div>
      </div>
      <div class="card">
        <div class="l">Zararla kapanan satış</div>
        <div class="v bad"><?= (int) $profil['zararliSatis'] ?> <span class="pf-mini">−<?= e(pf_num($profil['zararToplam'])) ?></span></div>
      </div>
      <div class="card">
        <div class="l">Ortalama kârlı satış</div>
        <div class="v ok"><?= (int) $profil['karliSatis'] > 0 ? '+' . e(pf_num((float) $profil['karToplam'] / (int) $profil['karliSatis'])) : '—' ?></div>
        <div class="pf-mini muted"><?= e($anaSembol) ?> / satış</div>
      </div>
      <div class="card">
        <div class="l">Ortalama zararlı satış</div>
        <div class="v bad"><?= (int) $profil['zararliSatis'] > 0 ? '−' . e(pf_num(abs((float) $profil['zararToplam']) / (int) $profil['zararliSatis'])) : '—' ?></div>
        <div class="pf-mini muted"><?= e($anaSembol) ?> / satış</div>
      </div>
      <?php $satTop = (int) $profil['karliSatis'] + (int) $profil['zararliSatis']; ?>
      <div class="card">
        <div class="l">Satış başına ortalama K/Z</div>
        <?php $sb = $satTop > 0 ? ((float) $profil['karToplam'] - abs((float) $profil['zararToplam'])) / $satTop : null; ?>
        <div class="v <?= $sb === null ? '' : ($sb >= 0 ? 'ok' : 'bad') ?>"><?= $sb !== null ? ($sb >= 0 ? '+' : '−') . e(pf_num(abs($sb))) : '—' ?></div>
        <div class="pf-mini muted">beklenti (<?= e($anaSembol) ?>)</div>
      </div>
      <div class="card">
        <div class="l">Kâr / zarar oranı</div>
        <div class="v"><?= $profil['karZararOran'] !== null ? e(pf_num($profil['karZararOran'], 2)) . '×' : '—' ?></div>
        <div class="pf-mini muted">kazandığınızın kaybettiğinize oranı</div>
      </div>
      <div class="card">
        <div class="l">Ortalama işlem büyüklüğü</div>
        <div class="v"><?= e(pf_num($profil['ortIslemTutar'])) ?> <?= e($anaSembol) ?></div>
      </div>
      <div class="card">
        <div class="l">Açık pozisyon</div>
        <div class="v"><?= (int) $sayAcik ?></div>
        <?php if ($sayPasif): ?><div class="pf-mini muted"><?= (int) $sayPasif ?> tanesi pasif</div><?php endif; ?>
      </div>
      <div class="card">
        <div class="l">Kapanmış pozisyon</div>
        <div class="v"><?= (int) $sayKapali ?></div>
        <div class="pf-mini muted">tamamı satılmış varlıklar</div>
      </div>
      <div class="card">
        <div class="l">Yoğunlaşma</div>
        <div class="v"><?= $yogun['hhi'] !== null ? e(pf_num($yogun['hhi'], 1)) : '—' ?></div>
        <div class="pf-mini muted"><?= $yogun['enBuyuk'] ? 'en büyük: ' . e($yogun['enBuyuk']['kod']) . ' %' . e(pf_num($yogun['enBuyukPay'], 1)) : '' ?></div>
      </div>
      <div class="card">
        <div class="l">İlk 3 varlığın payı</div>
        <div class="v"><?= $yogun['ilk3Pay'] !== null ? '%' . e(pf_num($yogun['ilk3Pay'], 1)) : '—' ?></div>
      </div>
    </div>

    <?php if (!empty($lot['dagilim'])): ?>
    <div class="pf-grid2">
      <div class="pf-panel">
        <h3>Elinizdeki Değer Ne Kadardır Tutuluyor?</h3>
        <div class="desc">Güncel değerin, alış tarihine göre yaş dağılımı. Yıllardır tuttuklarınız burada görünür.</div>
        <?php foreach ($lot['dagilim'] as $dg): ?>
        <div style="margin:10px 0;">
          <div style="display:flex; justify-content:space-between; font-size:.82rem;">
            <span><?= e($dg['ad']) ?></span><span class="mono">%<?= e(pf_num($dg['pay'], 1)) ?></span>
          </div>
          <div style="height:8px; border-radius:6px; background:var(--border, #e5e7eb); overflow:hidden;">
            <div style="height:100%; width:<?= e(number_format(min(100, max(0, $dg['pay'])), 1, '.', '')) ?>%; background:#0E9384;"></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="pf-panel">
        <h3>En Uzun Süredir Elinizdekiler</h3>
        <div class="desc">En eski açık lotuna göre sıralı.</div>
        <div class="log-table-wrap">
          <table class="log-table pf-table">
            <thead><tr><th>Varlık</th><th class="r">İlk alış</th><th class="r">Süre</th><th class="r">Değer</th><th class="r">Açık K/Z</th></tr></thead>
            <tbody>
              <?php foreach ($lot['enEski'] as $x): ?>
              <tr>
                <td><span class="coin sm" style="--c: <?= e($varlikRenk[$x['vid']] ?? '#64748B') ?>"><?= e($x['kod']) ?></span><?= $x['pasif'] ? ' <span class="pf-mini muted">pasif</span>' : '' ?></td>
                <td class="r"><?= e(date('d.m.Y', $x['tarih'])) ?></td>
                <td class="r"><?= e(an_sure($x['gun'])) ?></td>
                <td class="r"><?= e(pf_num($x['deger'])) ?></td>
                <td class="r"><span class="<?= $x['kz'] >= 0 ? 'pos' : 'neg' ?>"><?= $x['kz'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($x['kz']))) ?></span></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($aylikChart !== null): ?>
    <div class="pf-panel" style="margin-top:18px;">
      <h3>Aylık İşlem Yoğunluğu</h3>
      <div class="desc">Hangi aylarda alım, hangi aylarda satış yaptınız?</div>
      <div class="pf-chart-box"><canvas id="ch-an-aylik"></canvas></div>
    </div>
    <?php endif; ?>

    <!-- ===================== 6) SATIŞ GEÇMİŞİ ===================== -->
    <?php if (!empty($profil['satisDetay'])): ?>
    <div class="section-head">
      <h3>Satış Geçmişi — En İyi ve En Kötü Çıkışlar</h3>
      <div class="desc">Her satışın, o andaki ağırlıklı ortalama maliyete göre kâr/zararı. En kârlı beş ve en zararlı beş satış.</div>
    </div>
    <div class="log-table-wrap">
      <table class="log-table pf-table">
        <thead><tr><th>Tarih</th><th>Varlık</th><th class="r">Miktar</th><th class="r">Satış fiyatı</th><th class="r">Tutar (<?= e($anaKod) ?>)</th><th class="r">Kâr / Zarar</th><th class="r">%</th></tr></thead>
        <tbody>
          <?php
            $enIyiSatis  = array_slice($profil['satisDetay'], 0, 5);
            $enKotuSatis = array_slice(array_reverse($profil['satisDetay']), 0, 5);
            $gosterilen = [];
            foreach (array_merge($enIyiSatis, $enKotuSatis) as $sd) {
                $anahtar = $sd['vid'] . '|' . $sd['tarih'] . '|' . $sd['miktar'] . '|' . $sd['fiyat'];
                if (isset($gosterilen[$anahtar])) continue;
                $gosterilen[$anahtar] = true; ?>
          <tr>
            <td><?= e(date('d.m.Y', strtotime($sd['tarih']))) ?></td>
            <td><span class="coin sm" style="--c: <?= e($varlikRenk[$sd['vid']] ?? '#64748B') ?>"><?= e($sd['kod']) ?></span> <?= e($sd['ad']) ?></td>
            <td class="r"><?= e(pf_qty($sd['miktar'])) ?></td>
            <td class="r"><?= e(pf_price($sd['fiyat'])) ?></td>
            <td class="r"><?= e(pf_num($sd['tutar'])) ?></td>
            <td class="r"><span class="<?= $sd['kz'] >= 0 ? 'pos' : 'neg' ?>"><?= $sd['kz'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($sd['kz']))) ?></span></td>
            <td class="r"><span class="<?= $pctClass($sd['pct']) ?>"><?= e(pf_pct($sd['pct'])) ?></span></td>
          </tr>
          <?php } ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <!-- ===================== 7) VERİ SAĞLIĞI ===================== -->
    <div class="section-head">
      <h3>Veri Sağlığı</h3>
      <div class="desc">Analizlerin isabeti, girdiğiniz verinin tazeliğine bağlıdır.</div>
    </div>
    <div class="pf-kesinti-kutu" style="margin-top:0;">
      <div class="satirlar">
        <div>
          <span>Fiyatı bayatlamış aktif varlık</span>
          <span class="mono <?= $bayatSayi > 0 ? 'neg' : 'pos' ?>"><?= (int) $bayatSayi ?></span>
        </div>
        <div>
          <span>İşlem anı karşılığı eksik kayıt</span>
          <span class="mono <?= $eksikKarsilik > 0 ? 'neg' : 'pos' ?>"><?= (int) $eksikKarsilik ?> / <?= (int) $toplamIslem ?></span>
        </div>
        <div>
          <span>Ana birim (<?= e($anaKod) ?>) enflasyon verisi</span>
          <span class="mono <?= empty($enfAnaSeri) ? 'neg' : 'pos' ?>"><?= count($enfAnaSeri) ?> ay</span>
        </div>
        <div>
          <span><?= e($usdRefKod) ?> enflasyon verisi</span>
          <span class="mono <?= empty($enfUsdSeri) ? 'neg' : 'pos' ?>"><?= count($enfUsdSeri) ?> ay</span>
        </div>
        <div>
          <span>Portföy hesabına girmeyen (işlemi olan) varlık</span>
          <span class="mono <?= $yetimVarlik ? 'neg' : 'pos' ?>"><?= $yetimVarlik ? (int) count($yetimVarlik) . ' (' . e(implode(', ', array_slice($yetimVarlik, 0, 5))) . ')' : '0' ?></span>
        </div>
        <div>
          <span>Alış tutarı tahmine dayanan işlem (karşılık yok)</span>
          <span class="mono <?= $lot['alisEksik'] > 0 ? 'neg' : 'pos' ?>"><?= (int) $lot['alisEksik'] ?> / <?= (int) $lot['alisSayisi'] ?></span>
        </div>
        <div>
          <span>Satış sayısı: profil motoru / işlem kayıtları</span>
          <span class="mono <?= (int) $profil['satisAdet'] === (int) $lot['satisSayisi'] ? 'pos' : 'neg' ?>"><?= (int) $profil['satisAdet'] ?> / <?= (int) $lot['satisSayisi'] ?></span>
        </div>
        <div>
          <span>FIFO miktarı portföyle uyuşmayan varlık</span>
          <span class="mono <?= $lot['uyumsuz'] ? 'neg' : 'pos' ?>"><?= $lot['uyumsuz'] ? (int) count($lot['uyumsuz']) . ' (' . e(implode(', ', array_slice($lot['uyumsuz'], 0, 5))) . ')' : '0' ?></span>
        </div>
        <?php if ($lot['tipsiz'] > 0): ?>
        <div>
          <span>Tipi/tarihi/miktarı okunamayan işlem</span>
          <span class="mono neg"><?= (int) $lot['tipsiz'] ?></span>
        </div>
        <?php endif; ?>
        <div>
          <span>Altın referans fiyatı</span>
          <span class="mono <?= $altinAna > 0 ? 'pos' : 'neg' ?>"><?= $altinAna > 0 ? e(pf_price($altinAna)) . ' ' . e($anaKod) : 'girilmemiş' ?></span>
        </div>
      </div>
      <div class="pf-mini muted" style="margin-top:8px;">
        Eksik kalemler için: fiyat/kur güncellemeleri <strong>Portföy &gt; Fiyatlar</strong>, enflasyon oranları
        <strong>Portföy &gt; Veriler &amp; Ayarlar</strong>, işlem karşılıkları ise <strong>Portföy &gt; İşlemler &gt; Düzenle</strong> ekranından girilir.
      </div>
    </div>

    <div class="pf-panel pf-help" style="margin-top:22px;">
      <h3>Bu sayfadaki sayılar nasıl hesaplanıyor?</h3>
      <p><strong>Ölçüt kıyası:</strong> her işlemin ana birim karşılığı, işlem GÜNÜNDEKİ ölçüt fiyatına bölünerek "kaç birim ölçüt ederdi" bulunur (alışlar artı, satışlar eksi).
      Bugünkü portföy değeri de bugünkü ölçüt fiyatına bölünür; ikisinin farkı, o ölçüt karşısındaki net kazancınızdır. Ölçüt fiyatı, fiyat geçmişinizden okunur;
      bir tarihte kayıt yoksa o güne kadarki son fiyat kullanılır.
      <strong>Toplam katkı:</strong> elinizdeki pozisyonun kâr/zararı ile o varlıktan geçmişte gerçekleşen kâr/zararın toplamıdır — yani "bu varlık bana bugüne dek net ne kazandırdı".
      <strong>Elde tutma süresi</strong> FIFO ile hesaplanır: en eski alış, ilk satışla eşleştirilir. Satılmış lotların süresi satış tutarıyla, hâlâ elinizdeki lotların yaşı güncel değerle ağırlıklandırılır; "tümü" bu ikisinin birleşimidir ve Kısa/Orta/Uzun vadeli rozeti buna göre belirlenir.
      <strong>Geçmiş bölümleri</strong> (kâr kaynağı, sıralamalar, profil, satış geçmişi) tamamı satılmış ve pasife alınmış varlıkları da kapsar.
      <strong>Yoğunlaşma</strong>, payların karelerinin toplamıdır (0-100): tek varlığa bağımlı bir portföyde 100'e, geniş dağılmış bir portföyde sıfıra yaklaşır.
      <strong>Kâr/zarar oranı</strong>, kârla kapanan satışların toplamının, zararla kapananların toplamına bölümüdür; 1'in üstü kârların zararları aştığını gösterir.</p>
    </div>

    <?php endif; /* toplamIslem */ ?>
  </main>
</div>

<script type="application/json" id="an-data"><?= json_encode($anData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
<?php if ($perfVeri !== null): ?>
<script type="application/json" id="an-perf-data"><?= json_encode($perfVeri, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
<?php endif; ?>
<script src="<?= asset('assets/js/chart.umd.js') ?>"></script>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<script src="<?= asset('assets/js/analiz.js') ?>"></script>
<?php $altMenuAktif = 'portfoy'; require __DIR__ . '/includes/alt_menu.php'; ?>
</body>
</html>
