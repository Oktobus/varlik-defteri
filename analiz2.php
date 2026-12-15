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

/* =========================================================
 *  FİLTRE — hangi alt küme analiz edilecek?
 *  ?kat=<kategoriId>  ve  ?kapali=1 (kapanmış pozisyonlar dahil)
 * ========================================================= */
$fKat    = (int) ($_GET['kat'] ?? 0);
if ($fKat && !isset($turler[$fKat])) $fKat = 0;
$fKapali = isset($_GET['kapali']);

$secRows = [];
foreach ($rows as $vid => $r) {
    if (!$fKapali && $r['miktar'] <= 1e-12) continue;
    if ($fKat && (int) $r['tur_id'] !== $fKat) continue;
    $secRows[$vid] = $r;
}
$sec = pf_altToplam($secRows);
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
    $katRows = array_filter($rows, fn($r) => (int) $r['tur_id'] === $tid && ($fKapali || $r['miktar'] > 1e-12));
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
$karKaynak = pf_karKaynagi($secRows, $turler);

$katkiListe = [];
foreach ($secRows as $vid => $r) {
    $acik   = (float) $r['kzAna'];
    $kapali = (float) $r['gerceklesenKZ'] * (float) $r['kur'];
    $katkiListe[] = [
        'vid' => $vid, 'kod' => $r['kod'], 'ad' => $r['ad'],
        'renk' => $r['renk'] ?: $r['turRenk'], 'turAd' => $r['turAd'],
        'acik' => $acik, 'kapali' => $kapali, 'toplam' => $acik + $kapali,
        'deger' => (float) $r['degerAna'], 'pct' => $r['kzPct'],
        'kesinti' => (float) $r['komisyonAna'] + (float) $r['stopajAna'],
        'komisyonOran' => (float) $r['komisyonOran'], 'stopajOran' => (float) $r['stopajOran'],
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
$secIslemG = [];
foreach ($secRows as $vid => $r) $secIslemG[$vid] = $islemlerG[$vid] ?? [];
$profil = pf_yatirimciProfili($secIslemG, $rows);
$yogun  = pf_yogunlasma($secRows);

/* Profil rozeti — tamamen tanımlayıcı, tavsiye değil */
$profilRozet = [];
if ($profil['ortTutmaGun'] !== null) {
    $g = $profil['ortTutmaGun'];
    if ($g < 30)      $profilRozet[] = ['Kısa vadeli', 'Satılan pozisyonlar ortalama bir aydan az tutulmuş.'];
    elseif ($g < 180) $profilRozet[] = ['Orta vadeli', 'Satılan pozisyonlar ortalama 1-6 ay arası tutulmuş.'];
    else              $profilRozet[] = ['Uzun vadeli', 'Satılan pozisyonlar ortalama 6 aydan uzun tutulmuş.'];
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
$anUrl = function (array $degis) use ($fKat, $fKapali, $olcutKey) {
    $q = array_merge(['kat' => $fKat ?: null, 'kapali' => $fKapali ? 1 : null, 'olcut' => $olcutKey ?: null], $degis);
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
          <input type="checkbox" name="kapali" value="1" <?= $fKapali ? 'checked' : '' ?>>
          <span>Kapanmış pozisyonlar dahil</span>
        </label>
      </div>
      <div class="f f-btn">
        <button type="submit" class="btn pf-btn-fit">Uygula</button>
        <?php if ($fKat || $fKapali): ?><a href="analiz" class="pf-linkbtn">Sıfırla</a><?php endif; ?>
      </div>
    </form>

    <div class="pf-secim-baslik">
      <span class="ad"><?= e($secAd) ?></span>
      <span class="pf-mini muted"><?= (int) $sec['varlikSayisi'] ?> varlık · <?= count($secIslem) ?> işlem · değer <?= e(pf_num($sec['deger'])) ?> <?= e($anaSembol) ?></span>
    </div>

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
          <th class="r"><?= e($olcutSeri['kod'] ?? '—') ?> karşısında</th><th class="r">Kesinti</th>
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
      <div class="desc">Toplam katkı = elinizdeki pozisyonun kâr/zararı + o varlıktan gerçekleşen kâr/zarar (ana birim).</div>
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
            <span class="pf-mover-ad"><?= e($x['ad']) ?><br><span class="pf-mini muted"><?= e($x['turAd']) ?></span></span>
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
            <span class="pf-mover-ad"><?= e($x['ad']) ?><br><span class="pf-mini muted"><?= e($x['turAd']) ?></span></span>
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
          <?php foreach ($kesintiListe as $x): $r = $secRows[$x['vid']]; ?>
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
        <div class="l">Ortalama elde tutma</div>
        <div class="v"><?= e(an_sure($profil['ortTutmaGun'])) ?></div>
        <div class="pf-mini muted">yalnızca satılmış pozisyonlar</div>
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
        <div class="v"><?= (int) $profil['acikPozisyon'] ?></div>
      </div>
      <div class="card">
        <div class="l">Kapanmış pozisyon</div>
        <div class="v"><?= (int) $profil['kapaliPozisyon'] ?></div>
        <div class="pf-mini muted"><?= $fKapali ? 'tamamı satılmış varlıklar' : 'tamamı satılmış varlıklar üstteki "Kapanmış pozisyonlar dahil" kutusuyla kapsama girer' ?></div>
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
      <strong>Elde tutma süresi</strong> FIFO ile hesaplanır: en eski alış, ilk satışla eşleştirilir; süre miktara göre ağırlıklandırılır.
      <strong>Yoğunlaşma</strong>, payların karelerinin toplamıdır (0-100): tek varlığa bağımlı bir portföyde 100'e, geniş dağılmış bir portföyde sıfıra yaklaşır.
      <strong>Kâr/zarar oranı</strong>, kârla kapanan satışların toplamının, zararla kapananların toplamına bölümüdür; 1'in üstü kârların zararları aştığını gösterir.</p>
    </div>

    <?php endif; /* toplamIslem */ ?>
  </main>
</div>

<script type="application/json" id="an-data"><?= json_encode($anData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
<script src="<?= asset('assets/js/chart.umd.js') ?>"></script>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<script src="<?= asset('assets/js/analiz.js') ?>"></script>
<?php $altMenuAktif = 'portfoy'; require __DIR__ . '/includes/alt_menu.php'; ?>
</body>
</html>
