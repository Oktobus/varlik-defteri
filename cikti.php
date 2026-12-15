<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * ÇIKTI — Yazdırılabilir / arşivlenebilir Mali Durum Raporu
 * Portföy + Bütçe modüllerindeki mevcut verileri tek sayfalık, resmi
 * görünümlü, mürekkep tasarruflu bir belgede birleştirir.
 * Salt okunurdur (hiçbir POST işlemi yoktur); dönem GET parametresiyle seçilir.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/portfoy_functions.php';
require_once __DIR__ . '/includes/butce_functions.php';
require_once __DIR__ . '/includes/cikti_functions.php';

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
$ayarlar = pf_getAyarlar($pdo, $userId);
bt_ensureSetup($pdo, $userId, $ayarlar);

$birimler  = pf_getBirimler($pdo, $userId);
$turler    = pf_getTurler($pdo, $userId);
$varliklar = pf_getVarliklar($pdo, $userId);
$hesaplar  = bt_getHesaplar($pdo, $userId);
$kategoriler = bt_getKategoriler($pdo, $userId);

$anaId     = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
$anaBirim  = $birimler[$anaId] ?? null;
$anaKod    = $anaBirim['kod'] ?? '?';
$anaSembol = ($anaBirim['sembol'] ?? '') !== '' ? $anaBirim['sembol'] : $anaKod;

/* =========================================================
 *  DÖNEM SEÇİMİ
 * ========================================================= */
$donemSecenekler = ['bu-ay' => 'Bu Ay', 'gecen-ay' => 'Geçen Ay', '3-ay' => 'Son 3 Ay', 'yil' => 'Bu Yıl', 'tum' => 'Tüm Zamanlar'];

/**
 * Dönem, formdaki ÜÇ alandan üretilir:
 *   hazir = bu-ay | gecen-ay | 3-ay | yil | tum | secim
 *   yil   = 2025, 2026...        (yalnızca hazir=secim iken)
 *   ay    = 0 (tüm yıl) | 1..12  (yalnızca hazir=secim iken)
 * "donem" parametresi de (ay:YYYY-MM / yil:YYYY) hâlâ desteklenir —
 * eski yer imleri ve doğrudan paylaşılan bağlantılar çalışmaya devam etsin.
 */
$hazir = (string) ($_GET['hazir'] ?? '');
if ($hazir === 'secim') {
    $gy = (int) ($_GET['yil'] ?? 0);
    $ga = (int) ($_GET['ay'] ?? 0);
    if ($gy >= 1990 && $gy <= 2200) {
        $donemKey = ($ga >= 1 && $ga <= 12) ? sprintf('ay:%04d-%02d', $gy, $ga) : 'yil:' . $gy;
    } else {
        $donemKey = 'bu-ay';
    }
} elseif (isset($donemSecenekler[$hazir])) {
    $donemKey = $hazir;
} else {
    // Geriye dönük uyumluluk: ?donem=... biçimi
    $donemHam = (string) ($_GET['donem'] ?? 'bu-ay');
    $donemKey = (isset($donemSecenekler[$donemHam])
        || preg_match('/^ay:\d{4}-\d{2}$/', $donemHam)
        || preg_match('/^yil:\d{4}$/', $donemHam)) ? $donemHam : 'bu-ay';
}
$donem = bt_donem($donemKey);

/* Yıl seçicisinin aralığı: ilk veri girişinden bugüne.
   Yeni bir kullanıcıda bu tek bir yıl olurdu ve liste bozuk görünürdü;
   bu yüzden her hâlükârda son 5 yıl gösterilir. Seçilen dönemde kayıt
   yoksa rapor boş bölümlerle çıkar — hata vermez. */
$ilkVeri  = bt_ilkVeriTarihi($pdo, $userId);
$sonYil   = (int) date('Y');
$ilkYil   = max(1990, min((int) date('Y', strtotime($ilkVeri)), $sonYil - 4));
$secAy    = strncmp($donemKey, 'ay:', 3) === 0 ? substr($donemKey, 3) : '';
$secYil   = strncmp($donemKey, 'yil:', 4) === 0 ? substr($donemKey, 4) : '';

/* =========================================================
 *  RAPOR KESİT TARİHİ  ($kesit)
 *
 *  BU RAPOR BİR DÖNEM BELGESİDİR: içindeki HER ŞEY seçilen dönemin
 *  SON GÜNÜ itibarıyla hesaplanır — bakiyeler, kur ve fiyatlar, portföy
 *  değeri, kâr/zarar, kredi kartı borcu, trend grafiği... "Bugün" ile
 *  hiçbir ilgisi yoktur.
 *
 *  (Eskiden bakiyeler ve portföy her zaman GÜNCEL değerlerle basılıyordu;
 *   bu yüzden "Geçen Ay" raporunda bu ayın rakamları görünüyordu.)
 *
 *  Dönem sonu gelecekte kalıyorsa (örn. "Bu Ay") kesit bugündür — henüz
 *  yaşanmamış günlerin verisi zaten yoktur.
 *  "Tüm Zamanlar" seçildiğinde kesit yine bugündür.
 * ========================================================= */
$bugun = date('Y-m-d');
$kesit = ($donem['son'] !== null && $donem['son'] < $bugun) ? $donem['son'] : $bugun;
$kesitGuncelMi = ($kesit === $bugun);     // dönem bugünü kapsıyor mu?

/* =========================================================
 *  PORTFÖY VERİLERİ — kesit tarihi itibarıyla
 *  (kurlar da o günkü kurlardır; bütçe çevrimleri de bunu kullanır)
 * ========================================================= */
$pf   = pf_portfoyTarihli($pdo, $userId, $kesit, $varliklar, $birimler, $turler, $ayarlar);
$rows = $pf['varliklar'];
$top  = $pf['toplam'];
$islemlerG  = $pf['islemlerG'];        // yalnızca kesite kadarki işlemler
$kBirimler  = $pf['birimler'];         // kesit tarihindeki kurlarla birim listesi
$usdKur     = $pf['usdKur'];
$altinAna   = $pf['altinFiyat'];
$fiyatTahminiVar = $pf['tahminiVar'];

/* =========================================================
 *  BÜTÇE VERİLERİ — kesit tarihi itibarıyla
 * ========================================================= */
$bakiyeler  = bt_bakiyeler($pdo, $userId, $hesaplar, $kesit);
$bakiyeOzet = bt_bakiyeOzet($hesaplar, $bakiyeler, $kBirimler, $ayarlar);

/* Kredi kartı borç dökümleri (rapor bölümü 2 için) — kesit tarihine göre */
$kartOzetler = [];
foreach ($hesaplar as $hid => $h) {
    if ($h['tip'] === 'kredi_karti') {
        $kartOzetler[$hid] = bt_kartOzet($pdo, $userId, $h + ['id' => $hid], (float) ($bakiyeler[$hid] ?? 0), $kesit);
    }
}
$donemOzet  = bt_donemOzet($pdo, $userId, $hesaplar, $kBirimler, $ayarlar, $donem['bas'], $donem['son']);
$donemNet   = $donemOzet['gelir'] - $donemOzet['gider'];
$giderDagilim = bt_kategoriDagilimi($pdo, $userId, 'gider', $hesaplar, $kBirimler, $ayarlar, $donem['bas'], $donem['son']);
$gelirDagilim = bt_kategoriDagilimi($pdo, $userId, 'gelir', $hesaplar, $kBirimler, $ayarlar, $donem['bas'], $donem['son']);
/* Yatırım kategorileri gider sayılmaz; ayrı raporlanır */
$yatirimDagilim = bt_kategoriDagilimi($pdo, $userId, 'yatirim', $hesaplar, $kBirimler, $ayarlar, $donem['bas'], $donem['son']);
$donemYatirim   = (float) ($donemOzet['yatirim'] ?? 0);
$donemYatirimGeri = (float) ($donemOzet['yatirimGeri'] ?? 0);   // bozdurulup dönen — gelir sayılmaz
$yatirimGeriDagilim = bt_kategoriDagilimi($pdo, $userId, 'yatirimGeri', $hesaplar, $kBirimler, $ayarlar, $donem['bas'], $donem['son']);
/* Düzeltme/eşitleme kayıtları: gelir de gider de sayılmaz, ayrı raporlanır */
$duzeltmeDagilim = bt_kategoriDagilimi($pdo, $userId, 'duzeltme', $hesaplar, $kBirimler, $ayarlar, $donem['bas'], $donem['son']);
$donemDuzeltme   = (float) ($donemOzet['duzeltme'] ?? 0);
$duzeltmeHacim   = (float) ($donemOzet['duzeltmeGelir'] ?? 0) + (float) ($donemOzet['duzeltmeGider'] ?? 0);
/* TREND — yalnızca SEÇİLEN DÖNEMİN ayları.
   Eskiden her zaman "son 6 ay" çiziliyordu; "Geçen Ay" raporunda bu ayın
   çubuğu da görünüyordu. Artık seri, dönemin ilk ayında başlar ve son
   ayında biter. Dönem tek aysa çizilecek bir seyir yoktur; grafik hiç
   gösterilmez (o ayın rakamları zaten yukarıdaki tablolarda). */
$trendSonYm = date('Y-m', strtotime($kesit));
if ($donem['bas'] !== null) {
    $basYm = date('Y-m', strtotime($donem['bas']));
    $trendAy = ((int) substr($trendSonYm, 0, 4) - (int) substr($basYm, 0, 4)) * 12
             + ((int) substr($trendSonYm, 5, 2) - (int) substr($basYm, 5, 2)) + 1;
    $trendAy = max(1, min(24, $trendAy));
} else {
    // Tüm Zamanlar: ilk veri girişinden kesite kadar (en fazla 12 ay gösterilir)
    $ilkYm = date('Y-m', strtotime($ilkVeri));
    $trendAy = ((int) substr($trendSonYm, 0, 4) - (int) substr($ilkYm, 0, 4)) * 12
             + ((int) substr($trendSonYm, 5, 2) - (int) substr($ilkYm, 5, 2)) + 1;
    $trendAy = max(1, min(12, $trendAy));
}
$trend = bt_aylikTrend($pdo, $userId, $hesaplar, $kBirimler, $ayarlar, $trendAy, $trendSonYm);
$trendVarMi = false;
foreach ($trend as $t) { if ($t['gelir'] > 0 || $t['gider'] > 0 || ($t['yatirim'] ?? 0) > 0 || ($t['yatirimGeri'] ?? 0) > 0) { $trendVarMi = true; break; } }

/* Dönem içi hesap hareketleri (gelir/gider/transfer, tümü — arşiv amaçlı) */
$sql = 'SELECT * FROM hesap_hareketleri WHERE user_id = :u';
$p = ['u' => $userId];
if ($donem['bas'] !== null) { $sql .= ' AND tarih >= :bas'; $p['bas'] = $donem['bas']; }
if ($donem['son'] !== null) { $sql .= ' AND tarih <= :son'; $p['son'] = $donem['son']; }
$sql .= ' ORDER BY tarih DESC, id DESC LIMIT 500';
$stmt = $pdo->prepare($sql);
$stmt->execute($p);
$hareketlerDonem = $stmt->fetchAll();

/* =========================================================
 *  PORTFÖY KIYASLARI (veriler yukarıda, kesit tarihine göre hazırlandı)
 * ========================================================= */
$usdRefId  = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
$usdRefKod = $birimler[$usdRefId]['kod'] ?? 'USD';
$altinRefAd = $varliklar[(int) ($ayarlar['ref_altin_varlik_id'] ?? 0)]['ad'] ?? null;

$enfAll = pf_enflasyonVerisi($pdo, $userId);
$enfAnaSeri = $enfAll[$anaId] ?? [];
$enfUsdSeri = $enfAll[$usdRefId] ?? [];

$kesitYm = date('Y-m', strtotime($kesit));   // reel getiri bu aya taşınır
$kiyaslar = [];
foreach ($rows as $vid => $r) {
    if ($r['islemSayisi'] > 0) {
        $kiyaslar[$vid] = pf_kiyas($r['degerAna'], $islemlerG[$vid] ?? [], $r, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri, $kesitYm);
    }
}
$flatIslem = [];
foreach ($islemlerG as $liste) foreach ($liste as $t) $flatIslem[] = $t;
$pfKiyas = pf_kiyas($top['deger'], $flatIslem, $top, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri, $kesitYm);

$nominalKZ = (!$top['eksikAna'] && $top['netAna'] > 0) ? $top['deger'] - $top['netAna'] : null;

/* Varlık türü dağılımı */
$katDeger = [];
foreach ($rows as $r) {
    if ($r['degerAna'] > 0) $katDeger[(int) $r['tur_id']] = ($katDeger[(int) $r['tur_id']] ?? 0) + $r['degerAna'];
}

/* En iyi / en kötü performans (K/Z %) */
$perf = array_filter($rows, fn($r) => $r['kzPct'] !== null && $r['miktar'] > 1e-12);
usort($perf, fn($a, $b) => $b['kzPct'] <=> $a['kzPct']);
$enIyi  = array_slice($perf, 0, 3);
$enKotu = array_slice(array_reverse($perf), 0, 3);
$maxAbsKz = 0.0;
foreach ($perf as $r) $maxAbsKz = max($maxAbsKz, abs($r['kzPct']));

/* Dönem içi portföy işlemleri (arşiv amaçlı) */
$sql = 'SELECT * FROM varlik_islemleri WHERE user_id = :u';
$p = ['u' => $userId];
if ($donem['bas'] !== null) { $sql .= ' AND tarih >= :bas'; $p['bas'] = $donem['bas']; }
if ($donem['son'] !== null) { $sql .= ' AND tarih <= :son'; $p['son'] = $donem['son']; }
$sql .= ' ORDER BY tarih DESC, id DESC LIMIT 500';
$stmt = $pdo->prepare($sql);
$stmt->execute($p);
$islemlerDonem = $stmt->fetchAll();

/* Bayat fiyat/kur uyarıları.
   "Fiyat kaç gündür güncellenmedi" ancak GÜNCEL bir rapor için anlamlıdır;
   geçmiş bir dönem raporunda bunun yerine "o tarihte kayıtlı fiyat yoktu,
   yaklaşık değer kullanıldı" uyarısı verilir. */
$uyariGun  = (int) ($ayarlar['uyari_gun'] ?? 7);
$kritikGun = (int) ($ayarlar['kritik_gun'] ?? 30);
$bayatlar = [];
if ($kesitGuncelMi) {
    foreach ($rows as $r) {
        if ($r['miktar'] <= 1e-12 || empty($r['aktifMi'])) continue;
        $zaman = pf_varlikFiyatZamani($r, $birimler);
        $gun   = pf_daysSince($zaman);
        if (!empty($r['bagli_para_birimi_id']) && (int) $r['bagli_para_birimi_id'] === $anaId) $gun = 0;
        $esik = pf_varlikEsik($r, $ayarlar);
        $sev  = pf_staleLevel($gun, $esik['uyari'], $esik['kritik']);
        if ($sev >= 1) {
            $bayatlar[] = ['tip' => 'Varlık fiyatı', 'ad' => $r['ad'] . ' (' . $r['kod'] . ')', 'gun' => $gun, 'seviye' => $sev];
        }
    }
    foreach ($birimler as $bid => $b) {
        if ($bid === $anaId) continue;
        $gun = pf_daysSince($b['kur_guncelleme']);
        $sev = pf_staleLevel($gun, $uyariGun, $kritikGun);
        if ($sev >= 1) {
            $bayatlar[] = ['tip' => 'Döviz kuru', 'ad' => $b['kod'] . ' — ' . $b['ad'], 'gun' => $gun, 'seviye' => $sev];
        }
    }
    usort($bayatlar, function ($a, $b) {
        if ($a['seviye'] !== $b['seviye']) return $b['seviye'] <=> $a['seviye'];
        return ($b['gun'] ?? PHP_INT_MAX) <=> ($a['gun'] ?? PHP_INT_MAX);
    });
}

/* =========================================================
 *  GENEL ÖZET
 * ========================================================= */
$netVarlik = $top['deger'] + $bakiyeOzet['toplam'];
$toplamIslemSayisi = count($flatIslem);

/* Belge no dönemin kendisine bağlıdır: aynı dönemin raporu her açılışta
   aynı numarayı üretir (eskiden güne bağlıydı, her gün değişiyordu). */
$belgeNo = 'VD-' . strtoupper(substr(md5($userId . '|' . $donemKey . '|' . $kesit), 0, 10));
$olusturmaZamani = date('d.m.Y H:i');
$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Mali Durum Raporu — <?= e($donem['etiket']) ?> — Varlık Defteri</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/cikti.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/mobil.css') ?>">
<style>
/* Her yazdırılan sayfada tekrarlanan kimlik şeridi — kenar boşluğu (margin
   box) içine basılır, akan içerikle ASLA çakışmaz (position:fixed'in aksine).
   Belge no + dönem burada dinamik olarak gömülür. */
@media print {
  @page {
    @bottom-left  { content: "Varlık Defteri — Mali Durum Raporu · <?= ci_cssStr($donem['etiket']) ?>"; font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #8B93A3; }
    @bottom-right { content: "Belge No: <?= ci_cssStr($belgeNo) ?> · Sayfa " counter(page) " / " counter(pages); font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #8B93A3; }
  }
}
</style>
</head>
<body>
<div class="ci-doc">

  <div class="ci-toolbar no-print">
    <a href="dashboard" class="ci-back">← Ana Sayfa</a>

    <form method="GET" action="cikti" class="ci-donem-form" id="ci-donem-form">
      <div class="ci-donem-grup">
        <label for="ci-hazir">Dönem</label>
        <select name="hazir" id="ci-hazir" class="ci-oto-filtre">
          <?php foreach ($donemSecenekler as $dk => $dl): ?>
          <option value="<?= e($dk) ?>" <?= $donemKey === $dk ? 'selected' : '' ?>><?= e($dl) ?></option>
          <?php endforeach; ?>
          <option value="secim" <?= ($secAy !== '' || $secYil !== '') ? 'selected' : '' ?>>Yıl / ay seç…</option>
        </select>
      </div>

      <!-- Yıl ve ay: Enflasyon Verileri ekranındaki gibi iki ayrı kutu -->
      <div class="ci-donem-grup" id="ci-yilay" <?= ($secAy === '' && $secYil === '') ? 'hidden' : '' ?>>
        <select name="yil" id="ci-yil" class="ci-oto-filtre" aria-label="Yıl">
          <?php
          $seciliYil = $secAy !== '' ? (int) substr($secAy, 0, 4) : ($secYil !== '' ? (int) $secYil : $sonYil);
          for ($y = $sonYil; $y >= $ilkYil; $y--): ?>
          <option value="<?= $y ?>" <?= $seciliYil === $y ? 'selected' : '' ?>><?= $y ?></option>
          <?php endfor; ?>
        </select>
        <select name="ay" id="ci-ay" class="ci-oto-filtre" aria-label="Ay">
          <option value="0" <?= $secYil !== '' ? 'selected' : '' ?>>Tüm yıl</option>
          <?php
          $seciliAy = $secAy !== '' ? (int) substr($secAy, 5, 2) : 0;
          for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= $seciliAy === $m ? 'selected' : '' ?>><?= e(bt_ayAdi($m)) ?></option>
          <?php endfor; ?>
        </select>
      </div>
    </form>

    <button type="button" class="ci-btn-print" id="ci-btn-print">🖨 Yazdır / PDF olarak kaydet</button>
    <div class="ci-hint">Geçmiş bir dönem için "Yıl / ay seç…" deyip soldan yılı, sağdan ayı seçin (ay yerine <em>Tüm yıl</em> seçerseniz o yılın tamamı gelir). Yazdırma penceresinde "Arka plan grafikleri" açık kalsın; "Hedef" olarak "PDF olarak kaydet"i seçerek dosya da alabilirsiniz.</div>
  </div>

  <div class="ci-sheet">

    <div class="ci-header">
      <div class="ci-brand">
        <img src="assets/img/logo.png" alt="">
        <div>
          <div class="adi">Varlık Defteri</div>
          <div class="alt">Kişisel finans takip sistemi</div>
        </div>
      </div>
      <div class="ci-doctype">
        <div class="baslik">Mali Durum Raporu</div>
        <div class="no">Belge No: <?= e($belgeNo) ?></div>
      </div>
    </div>

    <div class="ci-meta-grid">
      <div class="ci-meta-cell"><div class="l">Rapor Sahibi</div><div class="v"><?= e($user['full_name']) ?></div></div>
      <div class="ci-meta-cell"><div class="l">Dönem</div><div class="v"><?= e($donem['etiket']) ?><?= $donem['bas'] ? ' (' . e(date('d.m.Y', strtotime($donem['bas']))) . ' – ' . e(date('d.m.Y', strtotime($donem['son']))) . ')' : '' ?></div></div>
      <div class="ci-meta-cell"><div class="l">Veri Kesiti</div><div class="v"><?= e(date('d.m.Y', strtotime($kesit))) ?> itibarıyla<?= $kesitGuncelMi ? '' : ' (dönem sonu)' ?></div></div>
      <div class="ci-meta-cell"><div class="l">Belge Oluşturulma</div><div class="v"><?= e($olusturmaZamani) ?></div></div>
      <div class="ci-meta-cell"><div class="l">Ana Para Birimi</div><div class="v"><?= e($anaKod) ?><?= $anaBirim ? ' (' . e($anaBirim['ad']) . ')' : '' ?></div></div>
      <div class="ci-meta-cell"><div class="l">Kıyas — Dolar (kesit)</div><div class="v"><?= $usdKur > 0 ? '1 ' . e($usdRefKod) . ' = ' . e(pf_price($usdKur)) . ' ' . e($anaKod) : 'girilmedi' ?></div></div>
      <div class="ci-meta-cell"><div class="l">Kıyas — Gram Altın (kesit)</div><div class="v"><?= $altinAna > 0 ? e(pf_price($altinAna)) . ' ' . e($anaKod) : 'girilmedi' ?></div></div>
      <div class="ci-meta-cell"><div class="l">Hesap / Varlık Sayısı</div><div class="v"><?= count($hesaplar) ?> hesap · <?= count($varliklar) ?> varlık</div></div>
      <div class="ci-meta-cell"><div class="l">Toplam İşlem Kaydı</div><div class="v"><?= $toplamIslemSayisi ?> portföy işlemi</div></div>
    </div>

    <!-- ===================== 1. GENEL ÖZET ===================== -->
    <div class="ci-section">
      <div class="ci-section-title"><span class="num">1</span><h2>Genel Özet</h2></div>
      <div class="ci-section-desc">Bu raporun tamamı <strong><?= e(date('d.m.Y', strtotime($kesit))) ?></strong> tarihi itibarıyla hesaplanmıştır<?= $kesitGuncelMi ? '' : ' — seçilen dönemin son günü' ?>. Portföy değeri, bakiyeler ve kurlar o güne aittir; bugünle karıştırılmaz.</div>

      <div class="ci-kpi-row">
        <div class="ci-kpi">
          <div class="l">Toplam Net Değer</div>
          <div class="v"><?= e(pf_num($netVarlik, 0)) ?> <?= e($anaSembol) ?></div>
          <div class="s">Portföy + nakit/banka · <?= e(date('d.m.Y', strtotime($kesit))) ?></div>
        </div>
        <div class="ci-kpi">
          <div class="l">Yatırım Portföyü</div>
          <div class="v"><?= e(pf_num($top['deger'], 0)) ?> <?= e($anaSembol) ?></div>
          <div class="s"><?= $nominalKZ !== null ? ($nominalKZ >= 0 ? '+' : '−') . e(pf_num(abs($nominalKZ), 0)) . ' ' . e($anaSembol) . ' toplam K/Z' : 'K/Z hesaplanamadı' ?></div>
        </div>
        <div class="ci-kpi">
          <div class="l">Nakit + Banka</div>
          <div class="v"><?= e(pf_num($bakiyeOzet['toplam'], 0)) ?> <?= e($anaSembol) ?></div>
          <div class="s"><?= e(pf_num($bakiyeOzet['banka'], 0)) ?> banka · <?= e(pf_num($bakiyeOzet['nakit'], 0)) ?> nakit</div>
        </div>
        <div class="ci-kpi <?= $donemNet >= 0 ? 'pos' : 'neg' ?>">
          <div class="l">Net Nakit Akışı — <?= e($donem['etiket']) ?></div>
          <div class="v <?= $donemNet >= 0 ? 'pos' : 'neg' ?>"><?= $donemNet >= 0 ? '+' : '−' ?><?= e(pf_num(abs($donemNet), 0)) ?> <?= e($anaSembol) ?></div>
          <div class="s">Gelir <?= e(pf_num($donemOzet['gelir'], 0)) ?> − Gider <?= e(pf_num($donemOzet['gider'], 0)) ?><?= $donemYatirim > 0 ? ' · yatırım ' . e(pf_num($donemYatirim, 0)) . ' (gider sayılmaz)' : '' ?><?= $donemYatirimGeri > 0 ? ' · yatırımdan dönen ' . e(pf_num($donemYatirimGeri, 0)) . ' (gelir sayılmaz)' : '' ?><?= $duzeltmeHacim > 0 ? ' · düzeltme hariç' : '' ?></div>
        </div>
      </div>
    </div>

    <!-- ===================== 2. BÜTÇE VE NAKİT AKIŞI ===================== -->
    <div class="ci-section">
      <div class="ci-section-title"><span class="num">2</span><h2>Bütçe ve Nakit Akışı</h2></div>
      <div class="ci-section-desc">Hesap bakiyeleri <strong><?= e(date('d.m.Y', strtotime($kesit))) ?></strong> günü sonu itibarıyladır (o güne kadarki hareketlerden hesaplanır); gelir/gider dağılımı ve trend yalnızca seçili dönemi kapsar. Tutarlar o tarihteki kurla <?= e($anaKod) ?> cinsine çevrilmiştir.</div>

      <?php
        /* ---- GELİR / GİDER / YATIRIM DENGESİ ----
           Dönemde ne kadar para girdi, ne kadarı harcandı, ne kadarı yatırıma
           ayrıldı, geriye ne kaldı. Yüzdeler gelire göredir; gelir yoksa
           yüzde gösterilmez (0'a bölme olmaz). */
        $dGelir   = (float) $donemOzet['gelir'];
        $dGider   = (float) $donemOzet['gider'];
        $dYatirimGeri = $donemYatirimGeri;
        $dYatirim = $donemYatirim;
        // Gerçek nakit değişimi: gelir − gider − (portföye net giden). Bozdurulup dönen
        // anapara gelir sayılmadığı için burada yatırım akışından DÜŞÜLÜR.
        $dYatirimNet = $dYatirim - $dYatirimGeri;
        $dKalan   = $dGelir - $dGider - $dYatirimNet;
        $denge    = ci_dengeOranlari($dGelir, $dGider, max(0.0, $dYatirimNet));
        $pay      = fn(float $v) => $dGelir > 0 ? '%' . pf_num($v / $dGelir * 100, 1) : '—';
      ?>
      <div class="ci-denge">
        <h3 class="ci-denge-baslik">Gelir / Gider / Yatırım Dengesi — <?= e($donem['etiket']) ?></h3>

        <table class="ci-table ci-denge-tablo">
          <thead><tr><th>Kalem</th><th class="r">Tutar (<?= e($anaKod) ?>)</th><th class="r">Gelirin payı</th><th>Açıklama</th></tr></thead>
          <tbody>
            <tr>
              <td>Para girişi (gelir)</td>
              <td class="r pos">+<?= e(pf_num($dGelir, 0)) ?></td>
              <td class="r"><?= $dGelir > 0 ? '%100' : '—' ?></td>
              <td class="muted">Dönem içinde hesaplara giren toplam</td>
            </tr>
            <tr>
              <td>Harcanan (gider)</td>
              <td class="r neg">−<?= e(pf_num($dGider, 0)) ?></td>
              <td class="r"><?= e($pay($dGider)) ?></td>
              <td class="muted">Gerçek harcamalar<?= $dYatirim > 0 ? ' (yatırım hariç)' : '' ?></td>
            </tr>
            <tr>
              <td>Yatırıma ayrılan</td>
              <td class="r yat">→<?= e(pf_num($dYatirim, 0)) ?></td>
              <td class="r"><?= e($pay($dYatirim)) ?></td>
              <td class="muted">Harcanmadı; portföye aktarıldı</td>
            </tr>
            <?php if ($dYatirimGeri > 0): ?>
            <tr>
              <td>Yatırımdan dönen</td>
              <td class="r yat">←<?= e(pf_num($dYatirimGeri, 0)) ?></td>
              <td class="r"><?= e($pay($dYatirimGeri)) ?></td>
              <td class="muted">Bozdurulan anapara; gelir değil, portföyden hesaba dönüş</td>
            </tr>
            <?php endif; ?>
          </tbody>
          <tfoot>
            <tr>
              <td><?= $dKalan >= 0 ? 'Dönem sonunda kalan' : 'Gelirden fazla çıkış (açık)' ?></td>
              <td class="r <?= $dKalan >= 0 ? 'pos' : 'neg' ?>"><?= $dKalan >= 0 ? '+' : '−' ?><?= e(pf_num(abs($dKalan), 0)) ?></td>
              <td class="r"><?= e($pay(abs($dKalan))) ?></td>
              <td class="muted"><?= $dKalan >= 0 ? 'Harcama ve yatırım sonrası elde kalan' : 'Bu dönemde girenden fazlası çıkmış (birikimden karşılanmış)' ?></td>
            </tr>
          </tfoot>
        </table>

        <?php if (($dGelir + $dGider + $dYatirim) > 0): ?>
        <?php /* İşaret etiketi çubuğun dışında durur; çubuk overflow:hidden olduğu
                 için etiket içeride kalsa kırpılırdı. */ ?>
        <div class="ci-denge-sarmal">
          <?php if ($denge['gelirMarker'] !== null): ?>
          <span class="gelir-isaret" style="left:<?= round($denge['gelirMarker'], 2) ?>%"><span class="et">gelir burada bitiyor</span></span>
          <?php endif; ?>
          <div class="ci-denge-cubuk" role="img"
               aria-label="Dönem dengesi: gider <?= e($pay($dGider)) ?>, yatırım <?= e($pay($dYatirim)) ?>, kalan <?= e($pay(max(0, $dKalan))) ?>">
            <?php if ($denge['gider'] > 0): ?><span class="seg gider" style="width:<?= round($denge['gider'], 2) ?>%"></span><?php endif; ?>
            <?php if ($denge['yatirim'] > 0): ?><span class="seg yatirim" style="width:<?= round($denge['yatirim'], 2) ?>%"></span><?php endif; ?>
            <?php if ($denge['kalan'] > 0): ?><span class="seg kalan" style="width:<?= round($denge['kalan'], 2) ?>%"></span><?php endif; ?>
          </div>
        </div>
        <div class="ci-denge-legend">
          <span class="it"><span class="kutu gider"></span> Harcanan <?= e(pf_num($dGider, 0)) ?></span>
          <span class="it"><span class="kutu yatirim"></span> Yatırım <?= e(pf_num($dYatirimNet >= 0 ? $dYatirimNet : 0, 0)) ?><?= $dYatirimGeri > 0 ? ' <span class="muted">(net)</span>' : '' ?></span>
          <?php if ($dKalan >= 0): ?>
          <span class="it"><span class="kutu kalan"></span> Kalan <?= e(pf_num($dKalan, 0)) ?></span>
          <?php else: ?>
          <span class="it"><span class="kutu acik"></span> Açık <?= e(pf_num(abs($dKalan), 0)) ?> <span class="muted">(gelir çizgisinin ötesi)</span></span>
          <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="ci-empty">Bu dönemde gelir, gider veya yatırım hareketi yok.</div>
        <?php endif; ?>

        <?php if ($duzeltmeHacim > 0): ?>
        <div class="ci-notebox" style="margin-top:10px;">
          Bu tabloya <strong>düzeltme / eşitleme</strong> kayıtları dahil değildir
          (<?= e(pf_num($duzeltmeHacim, 0)) ?> <?= e($anaSembol) ?>, net <?= $donemDuzeltme >= 0 ? '+' : '−' ?><?= e(pf_num(abs($donemDuzeltme), 0)) ?>).
          Bunlar kasa/hesap farkını gerçek tutara eşitleyen kayıtlardır; ne gelir ne gider sayılırlar.
        </div>
        <?php endif; ?>
      </div>

      <h3 style="font-size:.82rem; color:var(--navy); margin:18px 0 8px;">Hesap Bakiyeleri</h3>
      <table class="ci-table">
        <thead><tr><th>Hesap</th><th>Tip</th><th>Para Birimi</th><th class="r">Bakiye (kendi birimi)</th><th class="r">Bakiye (<?= e($anaKod) ?>)</th></tr></thead>
        <caption class="ci-caption"><?= e(date('d.m.Y', strtotime($kesit))) ?> günü sonu itibarıyla</caption>
        <tbody>
        <?php if (empty($hesaplar)): ?>
          <tr><td colspan="5" class="ci-empty">Kayıtlı hesap yok.</td></tr>
        <?php else: foreach ($hesaplar as $hid => $h):
          $hb = $birimler[(int) $h['para_birimi_id']] ?? null;
          $kur = pf_kur($birimler, $ayarlar, (int) $h['para_birimi_id']);
          $hBakiye = (float) ($bakiyeler[$hid] ?? 0);
          $negCls = $hBakiye < 0 ? 'neg' : ''; ?>
          <tr>
            <td><?= e($h['ad']) ?></td>
            <td><?= ['nakit' => 'Nakit', 'kredi_karti' => 'Kredi Kartı'][$h['tip']] ?? 'Banka' ?></td>
            <td><?= e($hb['kod'] ?? '—') ?></td>
            <td class="r <?= $negCls ?>"><?= e(pf_num($hBakiye)) ?><?= $hBakiye < 0 ? ' ⚠' : '' ?></td>
            <td class="r <?= $negCls ?>"><?= e(pf_num($hBakiye * $kur, 0)) ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
        <?php if (!empty($hesaplar)): ?>
        <tfoot><tr><td colspan="4">Toplam</td><td class="r <?= $bakiyeOzet['toplam'] < 0 ? 'neg' : '' ?>"><?= e(pf_num($bakiyeOzet['toplam'], 0)) ?> <?= e($anaSembol) ?></td></tr></tfoot>
        <?php endif; ?>
      </table>

      <?php if (!empty($kartOzetler)): ?>
      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Kredi Kartları</h3>
        <table class="ci-table">
          <thead><tr>
            <th>Kart</th><th class="r">Dönem Borcu</th><th class="r">Toplam Borç</th>
            <th class="r">Gelecek Taksitler</th><th>Son Ödeme</th><th class="r">Kullanılabilir Limit</th>
          </tr></thead>
          <tbody>
          <?php foreach ($kartOzetler as $hid => $ko):
            $kh = $hesaplar[$hid]; $ks = $birimler[(int) $kh['para_birimi_id']]['sembol'] ?: ($birimler[(int) $kh['para_birimi_id']]['kod'] ?? ''); ?>
            <tr>
              <td><?= e($kh['ad']) ?></td>
              <td class="r <?= $ko['donemBorcu'] > 0 ? 'neg' : '' ?>"><?= e(pf_num($ko['donemBorcu'], 0)) ?> <?= e($ks) ?></td>
              <td class="r"><?= e(pf_num($ko['toplamBorc'], 0)) ?></td>
              <td class="r"><?= $ko['gelecekTaksit'] > 0 ? e(pf_num($ko['gelecekTaksit'], 0)) . ' <span class="muted">(' . (int) $ko['gelecekAdet'] . ')</span>' : '—' ?></td>
              <td><?= $ko['sonOdemeTarihi'] ? e(date('d.m.Y', strtotime($ko['sonOdemeTarihi']))) : '—' ?></td>
              <td class="r"><?= $ko['kullanilabilir'] !== null ? e(pf_num($ko['kullanilabilir'], 0)) . ' / ' . e(pf_num($ko['limit'], 0)) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="ci-notebox" style="margin-top:8px;">
          <strong>Dönem borcu</strong>, son hesap kesim tarihine kadar oluşmuş ve ödenmesi gereken tutardır.
          <strong>Gelecek taksitler</strong> henüz çekilmemiştir; her taksit kendi ayında gider olarak kaydedilir ve
          kullanılabilir limitten şimdiden düşülür.
        </div>
      </div>
      <?php endif; ?>

      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Gider Kategorileri — <?= e($donem['etiket']) ?><?= $donemYatirim > 0 ? ' (yatırım hariç)' : '' ?></h3>
        <?php if (empty($giderDagilim)): ?>
          <div class="ci-empty">Bu dönemde gider kaydı yok.</div>
        <?php else:
          $maxGider = max(array_column($giderDagilim, 'toplam'));
          foreach (array_slice($giderDagilim, 0, 12, true) as $kid => $d):
            $kat = $kategoriler[$kid] ?? null;
            $pay = $donemOzet['gider'] > 0 ? $d['toplam'] / $donemOzet['gider'] * 100 : 0; ?>
          <div class="ci-kbar-row">
            <div class="lbl"><?= e($kat['ikon'] ?? '') ?> <?= e($kat['ad'] ?? 'Diğer') ?></div>
            <div class="ci-kbar-track"><div class="ci-kbar-fill" style="width:<?= round(ci_barGenislik($d['toplam'], $maxGider), 1) ?>%"></div></div>
            <div class="val"><?= e(pf_num($d['toplam'], 0)) ?> <?= e($anaSembol) ?> <span class="pct">(%<?= e(pf_num($pay, 0)) ?>)</span></div>
          </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <?php if (!empty($yatirimDagilim)): ?>
      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Yatırım Kategorileri — <?= e($donem['etiket']) ?></h3>
        <div class="ci-section-desc" style="margin-bottom:8px;">Bu tutarlar hesaptan çıkmıştır ancak harcama değildir; yukarıdaki gider toplamına dahil edilmemiştir.</div>
        <?php
          $maxYat = max(array_column($yatirimDagilim, 'toplam'));
          foreach (array_slice($yatirimDagilim, 0, 12, true) as $kid => $d):
            $kat = $kategoriler[$kid] ?? null;
            $pay = $donemYatirim > 0 ? $d['toplam'] / $donemYatirim * 100 : 0; ?>
        <div class="ci-kbar-row">
          <div class="lbl"><?= e($kat['ikon'] ?? '') ?> <?= e($kat['ad'] ?? 'Diğer') ?></div>
          <div class="ci-kbar-track"><div class="ci-kbar-fill" style="width:<?= round(ci_barGenislik($d['toplam'], $maxYat), 1) ?>%"></div></div>
          <div class="val"><?= e(pf_num($d['toplam'], 0)) ?> <?= e($anaSembol) ?> <span class="pct">(%<?= e(pf_num($pay, 0)) ?>)</span></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if (!empty($yatirimGeriDagilim)): ?>
      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Yatırım Bozumu (Dönen Anapara) — <?= e($donem['etiket']) ?></h3>
        <div class="ci-section-desc" style="margin-bottom:8px;">Bozdurulup hesaba dönen yatırım parası. Hesap bakiyelerine yansır ancak kazanç olmadığından gelir toplamına dahil edilmemiştir.</div>
        <?php
          $maxGeri = max(array_column($yatirimGeriDagilim, 'toplam'));
          foreach (array_slice($yatirimGeriDagilim, 0, 12, true) as $kid => $d):
            $kat = $kategoriler[$kid] ?? null;
            $pay2 = $donemYatirimGeri > 0 ? $d['toplam'] / $donemYatirimGeri * 100 : 0; ?>
        <div class="ci-kbar-row">
          <div class="lbl"><?= e($kat['ikon'] ?? '') ?> <?= e($kat['ad'] ?? 'Diğer') ?></div>
          <div class="ci-kbar-track"><div class="ci-kbar-fill" style="width:<?= round(ci_barGenislik($d['toplam'], $maxGeri), 1) ?>%"></div></div>
          <div class="val"><?= e(pf_num($d['toplam'], 0)) ?> <?= e($anaSembol) ?> <span class="pct">(%<?= e(pf_num($pay2, 0)) ?>)</span></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if (!empty($duzeltmeDagilim)): ?>
      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Düzeltme / Eşitleme — <?= e($donem['etiket']) ?></h3>
        <div class="ci-section-desc" style="margin-bottom:8px;">Kasa/hesap farkını gerçek tutara eşitlemek için girilen kayıtlar. Bakiyelere yansırlar; gelir ve gider toplamlarına dahil DEĞİLDİR.</div>
        <table class="ci-table">
          <thead><tr><th>Kategori</th><th class="r">Eksik çıkan (gelir)</th><th class="r">Fazla çıkan (gider)</th><th class="r">Net etki</th><th class="r">Kayıt</th></tr></thead>
          <tbody>
          <?php foreach ($duzeltmeDagilim as $kid => $d):
            $kat = $kategoriler[$kid] ?? null;
            $dNet = (float) ($d['gelir'] ?? 0) - (float) ($d['gider'] ?? 0); ?>
            <tr>
              <td><?= e($kat['ikon'] ?? '') ?> <?= e($kat['ad'] ?? 'Diğer') ?></td>
              <td class="r"><?= ($d['gelir'] ?? 0) > 0 ? '+' . e(pf_num((float) $d['gelir'], 0)) : '—' ?></td>
              <td class="r"><?= ($d['gider'] ?? 0) > 0 ? '−' . e(pf_num((float) $d['gider'], 0)) : '—' ?></td>
              <td class="r <?= $dNet >= 0 ? 'pos' : 'neg' ?>"><?= $dNet >= 0 ? '+' : '−' ?><?= e(pf_num(abs($dNet), 0)) ?></td>
              <td class="r"><?= (int) $d['adet'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot><tr><td colspan="3">Net düzeltme etkisi</td><td class="r <?= $donemDuzeltme >= 0 ? 'pos' : 'neg' ?>"><?= $donemDuzeltme >= 0 ? '+' : '−' ?><?= e(pf_num(abs($donemDuzeltme), 0)) ?> <?= e($anaSembol) ?></td><td></td></tr></tfoot>
        </table>
      </div>
      <?php endif; ?>

      <?php if (!empty($gelirDagilim)): ?>
      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Gelir Kategorileri — <?= e($donem['etiket']) ?><?= $duzeltmeHacim > 0 ? ' (düzeltme hariç)' : '' ?></h3>
        <?php $maxGelir = max(array_column($gelirDagilim, 'toplam'));
          foreach (array_slice($gelirDagilim, 0, 8, true) as $kid => $d):
            $kat = $kategoriler[$kid] ?? null;
            $pay = $donemOzet['gelir'] > 0 ? $d['toplam'] / $donemOzet['gelir'] * 100 : 0; ?>
          <div class="ci-kbar-row">
            <div class="lbl"><?= e($kat['ikon'] ?? '') ?> <?= e($kat['ad'] ?? 'Diğer') ?></div>
            <div class="ci-kbar-track"><div class="ci-kbar-fill" style="width:<?= round(ci_barGenislik($d['toplam'], $maxGelir), 1) ?>%"></div></div>
            <div class="val"><?= e(pf_num($d['toplam'], 0)) ?> <?= e($anaSembol) ?> <span class="pct">(%<?= e(pf_num($pay, 0)) ?>)</span></div>
          </div>
          <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if (count($trend) >= 2 && $trendVarMi): ?>
      <div class="ci-chart-block" style="margin-top:20px;">
        <?php $trendYatirimVar = false; foreach ($trend as $t) { if ((float) ($t['yatirim'] ?? 0) > 0) { $trendYatirimVar = true; break; } } ?>
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Aylık Seyir — Gelir / Gider<?= $trendYatirimVar ? ' / Yatırım' : '' ?> · <?= e($donem['etiket']) ?> (<?= count($trend) ?> ay)</h3>
        <div class="ci-legend">
          <div class="it"><span class="sw"></span> Gelir</div>
          <div class="it"><span class="sw dash"></span> Gider</div>
          <?php if ($trendYatirimVar): ?>
          <div class="it"><span class="sw dot"></span> Yatırım</div>
          <?php endif; ?>
        </div>
        <?= ci_trendSvg($trend, $anaSembol) ?>
      </div>
      <?php elseif (count($trend) >= 2): ?>
      <div class="ci-empty" style="margin-top:14px;">Bu dönemde gelir/gider hareketi yok.</div>
      <?php endif; ?>
    </div>

    <!-- ===================== 3. YATIRIM PORTFÖYÜ ===================== -->
    <div class="ci-section">
      <div class="ci-section-title"><span class="num">3</span><h2>Yatırım Portföyü</h2></div>
      <div class="ci-section-desc"><strong><?= e(date('d.m.Y', strtotime($kesit))) ?></strong> günü itibarıyla durum: o güne kadar yapılmış alış/satışlar ve o güne kadar kaydedilmiş son fiyat/kurlar kullanılır. Kıyaslar, işlem anındaki dolar kuru / gram altın fiyatı karşılıklarına göre hesaplanır.</div>

      <div class="ci-kpi-row">
        <div class="ci-kpi">
          <div class="l">Toplam Değer</div>
          <div class="v"><?= e(pf_num($top['deger'], 0)) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="ci-kpi">
          <div class="l">Net Yatırılan (<?= e($anaKod) ?>)</div>
          <div class="v"><?= e(pf_num($top['netAna'], 0)) ?> <?= e($anaSembol) ?><?= $top['eksikAna'] ? ' *' : '' ?></div>
        </div>
        <div class="ci-kpi <?= $nominalKZ !== null ? ($nominalKZ >= 0 ? 'pos' : 'neg') : '' ?>">
          <div class="l">Nominal K/Z</div>
          <div class="v <?= $nominalKZ !== null ? ($nominalKZ >= 0 ? 'pos' : 'neg') : '' ?>"><?= $nominalKZ !== null ? ($nominalKZ >= 0 ? '+' : '−') . e(pf_num(abs($nominalKZ), 0)) . ' ' . e($anaSembol) : '—' ?></div>
          <div class="s"><?= $pfKiyas['nominal']['pct'] !== null ? e(pf_pct($pfKiyas['nominal']['pct'])) : ($pfKiyas['nominal']['not'] ?? '') ?></div>
        </div>
        <div class="ci-kpi">
          <div class="l">Gerçekleşen K/Z</div>
          <div class="v <?= $top['gerceklesenAna'] >= 0 ? 'pos' : 'neg' ?>"><?= $top['gerceklesenAna'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($top['gerceklesenAna']), 0)) ?> <?= e($anaSembol) ?></div>
          <div class="s">Satışlardan realize edilen</div>
        </div>
      </div>

      <?php if ($top['kesintiVar']): ?>
      <div style="margin-top:16px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Komisyon ve Vergi Sonrası Net Değer</h3>
        <table class="ci-table">
          <tbody>
            <tr><td>Brüt portföy değeri</td><td class="r"><?= e(pf_num($top['deger'], 0)) ?> <?= e($anaSembol) ?></td></tr>
            <?php if ($top['komisyon'] > 1e-9): ?>
            <tr><td>− Komisyon / alış-satış makası</td><td class="r neg">−<?= e(pf_num($top['komisyon'], 0)) ?></td></tr>
            <?php endif; ?>
            <?php if ($top['stopaj'] > 1e-9): ?>
            <tr><td>− Stopaj (yalnızca kârdan)</td><td class="r neg">−<?= e(pf_num($top['stopaj'], 0)) ?></td></tr>
            <?php endif; ?>
          </tbody>
          <tfoot>
            <tr><td>O gün bozdurulsaydı elinize geçecek</td><td class="r"><?= e(pf_num($top['eleGecen'], 0)) ?> <?= e($anaSembol) ?></td></tr>
            <?php $netKZrapor = (!$top['eksikAna'] && $top['netAna'] > 0) ? $top['eleGecen'] - $top['netAna'] : null; ?>
            <?php if ($netKZrapor !== null): ?>
            <tr><td>Net kâr / zarar (tüm kesintiler sonrası)</td>
                <td class="r <?= $netKZrapor >= 0 ? 'pos' : 'neg' ?>"><?= $netKZrapor >= 0 ? '+' : '−' ?><?= e(pf_num(abs($netKZrapor), 0)) ?> <?= e($anaSembol) ?></td></tr>
            <?php endif; ?>
          </tfoot>
        </table>
        <div class="ci-notebox" style="margin-top:8px;">
          Oranlar her varlık için ayrı tanımlanır. <strong>Komisyon</strong>, referans fiyat ile bozdurma fiyatı arasındaki makastır
          (alış maliyetine ayrıca eklenmez, çünkü alışlar zaten ödenen gerçek fiyattan kaydedilir).
          <strong>Stopaj</strong> yalnızca kâr varsa hesaplanır; zararda kesinti yoktur.
        </div>
      </div>
      <?php endif; ?>

      <?php if (!empty($katDeger)): ?>
      <div style="margin-top:14px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Varlık Türü Dağılımı</h3>
        <?php $maxKat = max($katDeger);
          arsort($katDeger);
          foreach ($katDeger as $tid => $deger):
            $t = $turler[$tid] ?? null;
            $pay = $top['deger'] > 0 ? $deger / $top['deger'] * 100 : 0; ?>
          <div class="ci-kbar-row">
            <div class="lbl"><?= e($t['ad'] ?? 'Diğer') ?></div>
            <div class="ci-kbar-track"><div class="ci-kbar-fill" style="width:<?= round(ci_barGenislik($deger, $maxKat), 1) ?>%"></div></div>
            <div class="val"><?= e(pf_num($deger, 0)) ?> <?= e($anaSembol) ?> <span class="pct">(%<?= e(pf_num($pay, 0)) ?>)</span></div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Varlık Detayları</h3>
        <table class="ci-table">
          <thead><tr>
            <th>Varlık</th><th class="r">Miktar</th><th class="r">Fiyat (kesit)</th>
            <th class="r">Değer (<?= e($anaKod) ?>)</th><th class="r">Maliyet (<?= e($anaKod) ?>)</th><th class="r">K/Z</th><th class="r">K/Z %</th>
          </tr></thead>
          <tbody>
          <?php
          $aktifVarliklar = array_filter($rows, fn($r) => $r['miktar'] > 1e-12);
          usort($aktifVarliklar, fn($a, $b) => $b['degerAna'] <=> $a['degerAna']);
          if (empty($aktifVarliklar)): ?>
            <tr><td colspan="7" class="ci-empty">Elde tutulan varlık yok.</td></tr>
          <?php else: foreach ($aktifVarliklar as $r): ?>
            <tr>
              <td><?= e($r['kod']) ?> — <?= e($r['ad']) ?></td>
              <td class="r"><?= e(pf_qty((float) $r['miktar'])) ?></td>
              <td class="r"><?= e(pf_price((float) $r['fiyat'])) ?> <?= e($r['birimKod']) ?></td>
              <td class="r"><?= e(pf_num($r['degerAna'], 0)) ?></td>
              <td class="r"><?= e(pf_num($r['maliyetAna'], 0)) ?></td>
              <td class="r <?= $r['kzAna'] >= 0 ? 'pos' : 'neg' ?>"><?= $r['kzAna'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($r['kzAna']), 0)) ?></td>
              <td class="r <?= $r['kzAna'] >= 0 ? 'pos' : 'neg' ?>"><?= $r['kzPct'] !== null ? e(pf_pct($r['kzPct'])) : '—' ?></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
          <?php if (!empty($aktifVarliklar)): ?>
          <tfoot><tr><td colspan="3">Toplam</td><td class="r"><?= e(pf_num($top['deger'], 0)) ?></td><td class="r"><?= e(pf_num(array_sum(array_column($aktifVarliklar, 'maliyetAna')), 0)) ?></td><td colspan="2"></td></tr></tfoot>
          <?php endif; ?>
        </table>
      </div>

      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Kıyaslamalı Getiri — Portföy Toplamı</h3>
        <table class="ci-table">
          <thead><tr><th>Kıyas</th><th class="r">Getiri</th><th>Not</th></tr></thead>
          <tbody>
            <tr><td>Nominal (<?= e($anaKod) ?>)</td><td class="r <?= ($pfKiyas['nominal']['pct'] ?? 0) >= 0 ? 'pos' : 'neg' ?>"><?= $pfKiyas['nominal']['pct'] !== null ? e(pf_pct($pfKiyas['nominal']['pct'])) : '—' ?></td><td class="muted"><?= e($pfKiyas['nominal']['not'] ?? '') ?></td></tr>
            <tr><td>Reel (<?= e($anaKod) ?> enflasyonu)</td><td class="r <?= ($pfKiyas['reel']['pct'] ?? 0) >= 0 ? 'pos' : 'neg' ?>"><?= $pfKiyas['reel']['pct'] !== null ? e(pf_pct($pfKiyas['reel']['pct'])) : '—' ?></td><td class="muted"><?= e($pfKiyas['reel']['not'] ?? '') ?></td></tr>
            <tr><td><?= e($usdRefKod) ?> Bazında</td><td class="r <?= ($pfKiyas['usd']['pct'] ?? 0) >= 0 ? 'pos' : 'neg' ?>"><?= $pfKiyas['usd']['pct'] !== null ? e(pf_pct($pfKiyas['usd']['pct'])) : '—' ?></td><td class="muted"><?= e($pfKiyas['usd']['not'] ?? '') ?></td></tr>
            <tr><td>Altın Bazında<?= $altinRefAd ? ' (' . e($altinRefAd) . ')' : '' ?></td><td class="r <?= ($pfKiyas['altin']['pct'] ?? 0) >= 0 ? 'pos' : 'neg' ?>"><?= $pfKiyas['altin']['pct'] !== null ? e(pf_pct($pfKiyas['altin']['pct'])) : '—' ?></td><td class="muted"><?= e($pfKiyas['altin']['not'] ?? '') ?></td></tr>
          </tbody>
        </table>
      </div>

      <?php
      // en iyi ve en kötü listeleri, toplam varlık sayısı azsa (≤6) çakışabilir —
      // aynı varlığı iki kez göstermemek için id bazında tekilleştir.
      $perfGoster = []; $perfGosterId = [];
      foreach (array_merge($enIyi, array_reverse($enKotu)) as $r) {
          if (isset($perfGosterId[$r['id']])) continue;
          $perfGosterId[$r['id']] = true;
          $perfGoster[] = $r;
      }
      ?>
      <?php if (!empty($perfGoster)): ?>
      <div style="margin-top:18px;">
        <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">En İyi / En Kötü Performans (K/Z %)</h3>
        <?php foreach ($perfGoster as $r):
          $d = ci_divergingBar((float) $r['kzPct'], $maxAbsKz); ?>
          <div class="ci-dbar-row">
            <div class="lbl"><?= e($r['kod']) ?> — <?= e($r['ad']) ?></div>
            <div class="ci-dbar-track">
              <div class="ci-dbar-zero"></div>
              <div class="ci-dbar-fill <?= $d['taraf'] ?>" style="width:<?= round($d['genislik'], 1) ?>%"></div>
            </div>
            <div class="val <?= $d['taraf'] ?>"><?= e(pf_pct((float) $r['kzPct'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- ===================== 4. DÖNEM İÇİ HAREKETLER ===================== -->
    <div class="ci-section">
      <div class="ci-section-title"><span class="num">4</span><h2>Dönem İçi Hareketler — <?= e($donem['etiket']) ?></h2></div>
      <div class="ci-section-desc">Arşiv amaçlı tam döküm. En fazla 500 kayıt gösterilir.</div>

      <h3 style="font-size:.82rem; color:var(--navy); margin-bottom:8px;">Bütçe Hareketleri (<?= count($hareketlerDonem) ?><?= count($hareketlerDonem) === 500 ? '+' : '' ?> kayıt)</h3>
      <table class="ci-table">
        <thead><tr><th>Tarih</th><th>Tip</th><th>Kategori / Açıklama</th><th>Hesap</th><th class="r">Tutar</th></tr></thead>
        <tbody>
        <?php if (empty($hareketlerDonem)): ?>
          <tr><td colspan="5" class="ci-empty">Bu dönemde hareket kaydı yok.</td></tr>
        <?php else: foreach ($hareketlerDonem as $h):
          $hesap = $hesaplar[(int) $h['hesap_id']] ?? null;
          $kat = $h['kategori_id'] ? ($kategoriler[(int) $h['kategori_id']] ?? null) : null;
          $karsi = $h['karsi_hesap_id'] ? ($hesaplar[(int) $h['karsi_hesap_id']] ?? null) : null;
          $bSem = $hesap ? ($birimler[(int) $hesap['para_birimi_id']]['sembol'] ?: $birimler[(int) $hesap['para_birimi_id']]['kod']) : '';
          $tipEtiket = ['gelir' => 'Gelir', 'gider' => 'Gider', 'transfer' => 'Transfer'][$h['tip']] ?? $h['tip'];
          $aciklama = $h['tip'] === 'transfer' ? ('→ ' . ($karsi['ad'] ?? 'silinmiş hesap')) : ($kat['ad'] ?? '—');
          if ($h['aciklama']) $aciklama .= ' · ' . $h['aciklama']; ?>
          <tr>
            <td><?= e(date('d.m.Y', strtotime($h['tarih']))) ?></td>
            <td><?= e($tipEtiket) ?></td>
            <td><?= e($aciklama) ?></td>
            <td><?= e($hesap['ad'] ?? 'silinmiş hesap') ?></td>
            <td class="r <?= $h['tip'] === 'gider' ? 'neg' : ($h['tip'] === 'gelir' ? 'pos' : '') ?>"><?= $h['tip'] === 'gider' ? '−' : ($h['tip'] === 'gelir' ? '+' : '') ?><?= e(pf_num((float) $h['tutar'])) ?> <?= e($bSem) ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>

      <h3 style="font-size:.82rem; color:var(--navy); margin:16px 0 8px;">Portföy İşlemleri (<?= count($islemlerDonem) ?><?= count($islemlerDonem) === 500 ? '+' : '' ?> kayıt)</h3>
      <table class="ci-table">
        <thead><tr><th>Tarih</th><th>Varlık</th><th>İşlem</th><th class="r">Miktar</th><th class="r">Birim Fiyat</th><th class="r">Tutar (<?= e($anaKod) ?>)</th></tr></thead>
        <tbody>
        <?php if (empty($islemlerDonem)): ?>
          <tr><td colspan="6" class="ci-empty">Bu dönemde portföy işlemi yok.</td></tr>
        <?php else: foreach ($islemlerDonem as $t):
          $v = $varliklar[(int) $t['varlik_id']] ?? null;
          $vBirim = $v ? ($birimler[(int) $v['para_birimi_id']]['kod'] ?? '') : ''; ?>
          <tr>
            <td><?= e(date('d.m.Y', strtotime($t['tarih']))) ?></td>
            <td><?= e($v['kod'] ?? '—') ?> — <?= e($v['ad'] ?? 'silinmiş varlık') ?></td>
            <td><?= $t['tip'] === 'alis' ? 'Alış' : 'Satış' ?></td>
            <td class="r"><?= e(pf_qty((float) $t['miktar'])) ?></td>
            <td class="r"><?= e(pf_price((float) $t['birim_fiyat'])) ?> <?= e($vBirim) ?></td>
            <td class="r"><?= $t['karsilik_ana'] !== null ? e(pf_num((float) $t['karsilik_ana'], 0)) : '—' ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>

    <!-- ===================== 5. UYARILAR VE NOTLAR ===================== -->
    <div class="ci-section">
      <div class="ci-section-title"><span class="num">5</span><h2>Uyarılar ve Notlar</h2></div>
      <?php if (empty($bayatlar) && !$fiyatTahminiVar && !$top['eksikAna'] && !$top['eksikUsd'] && !$top['eksikAltin']): ?>
        <div class="ci-notebox">Bu dönem için fiyat, kur ve karşılık verilerinin tamamı mevcut; rapordaki hiçbir rakam tahmine dayanmıyor.</div>
      <?php else: ?>
        <div class="ci-notebox warn">
          <?php if (!$kesitGuncelMi && $fiyatTahminiVar): ?>
          <div><strong>Geçmiş dönem fiyatları:</strong> bazı varlık veya kurlar için <?= e(date('d.m.Y', strtotime($kesit))) ?> tarihine kadar kayıtlı bir fiyat bulunamadı; bilinen en yakın fiyat kullanıldı. O dönemde Fiyatlar sekmesinden ne kadar sık güncelleme yaptıysanız bu rapor o kadar isabetlidir.</div>
          <?php elseif ($fiyatTahminiVar): ?>
          <div><strong>Bazı fiyatlar tahminidir:</strong> ilgili varlık veya kur için hiç fiyat geçmişi kaydı yok.</div>
          <?php endif; ?>
          <?php if (!empty($bayatlar)): ?>
          <div><strong>Güncelliğini yitirmiş fiyat/kur kayıtları:</strong></div>
          <ul>
            <?php foreach ($bayatlar as $b): ?>
            <li><?= e($b['tip']) ?> — <?= e($b['ad']) ?>: <?= $b['gun'] !== null ? e($b['gun']) . ' gündür güncellenmedi' : 'hiç güncellenmedi' ?><?= $b['seviye'] >= 2 ? ' (kritik)' : '' ?></li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <?php if ($top['eksikAna'] || $top['eksikUsd'] || $top['eksikAltin']): ?>
          <div style="margin-top:6px;">Bazı geçmiş işlemlerde işlem anı karşılıkları eksik; ilgili kıyas yüzdeleri bu nedenle hesaplanamamış olabilir. Portföy → İşlemler sekmesinden "Gelişmiş" alanları tamamlayabilirsiniz.</div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="ci-disclaimer">
      Bu belge, Varlık Defteri sistemine kullanıcı tarafından girilen verilerden <?= e($olusturmaZamani) ?> tarihinde otomatik olarak oluşturulmuştur.
      Fiyatlar, döviz kurları ve enflasyon oranları kullanıcı tarafından elle girilir/güncellenir; resmi bir muhasebe, vergi veya yatırım danışmanlığı belgesi değildir,
      yalnızca kişisel kayıt ve arşiv amaçlıdır. Kıyas yüzdeleri, işlem anındaki karşılık verilerine dayanır ve geçmişe dönük düzeltmelerden etkilenebilir.
    </div>

    <div class="ci-footer">
      <div>Varlık Defteri — Mali Durum Raporu · <?= e($user['full_name']) ?> · <?= e($donem['etiket']) ?></div>
      <div>Belge No: <?= e($belgeNo) ?> · Oluşturulma: <?= e($olusturmaZamani) ?></div>
    </div>

  </div>
</div>
<script src="<?= asset('assets/js/cikti.js') ?>"></script>
</body>
</html>
