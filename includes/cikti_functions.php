<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * ÇIKTI (yazdırılabilir rapor) sayfası yardımcı fonksiyonları
 * - Basit çizgi grafiği (SVG) üretimi — mürekkep tasarruflu, kağıtta okunaklı
 * - Eksen için "yuvarlak" üst sınır hesabı
 * - Renkten bağımsız ikincil ayrım: gelir = düz çizgi + daire, gider = kesikli
 *   çizgi + kare işaret (siyah/beyaz yazıcıda da seriler birbirinden ayrılsın)
 *
 * pf_num()/e() fonksiyonlarının YÜKLÜ olmasını gerektirir.
 */

/**
 * Bir metni CSS string literali içine güvenle gömmek için kaçışlar
 * (ör. @page kenar boşluğu kutusundaki dinamik "content" değeri).
 * Bu bir HTML kaçışı DEĞİLDİR — e() ile karıştırılmamalı.
 */
function ci_cssStr(string $s): string
{
    return str_replace(['\\', '"'], ['\\\\', '\\"'], $s);
}

/** Türkçe kısa ay adları (grafik eksen etiketleri için) */
function ci_ayKisa(string $ay2): string
{
    static $map = [
        '01' => 'Oca', '02' => 'Şub', '03' => 'Mar', '04' => 'Nis',
        '05' => 'May', '06' => 'Haz', '07' => 'Tem', '08' => 'Ağu',
        '09' => 'Eyl', '10' => 'Eki', '11' => 'Kas', '12' => 'Ara',
    ];
    return $map[$ay2] ?? $ay2;
}

/** Bir değerin üzerinde, eksen için "temiz" bir üst sınır (1/2/5 × 10^n) */
function ci_niceMax(float $v): float
{
    if ($v <= 0) return 1.0;
    $exp = floor(log10($v));
    $frac = $v / (10 ** $exp);
    if ($frac <= 1) $nice = 1;
    elseif ($frac <= 2) $nice = 2;
    elseif ($frac <= 5) $nice = 5;
    else $nice = 10;
    return $nice * (10 ** $exp);
}

/**
 * Dönemin aylık GELİR / GİDER / YATIRIM seyrini SVG çizgi grafiği olarak üretir.
 * $trend: [['ym'=>'YYYY-MM','gelir'=>float,'gider'=>float,'yatirim'=>float], ...]
 *         (bt_aylikTrend çıktısı)
 *
 * Üç seri de aynı eksende, enflasyon endeksi karşılaştırma grafiğindeki gibi
 * yan yana çizilir. Renkten bağımsız ikincil ayrım vardır (siyah/beyaz
 * yazıcıda da seriler ayırt edilsin):
 *   gelir   → düz çizgi + daire
 *   gider   → kesikli çizgi + kare
 *   yatırım → noktalı çizgi + baklava (eşkenar dörtgen)
 *
 * Yatırım serisi, dönemde hiç yatırım yoksa çizilmez.
 * Tamamen sunucu tarafında (PHP) çizilir — JavaScript veya canvas gerektirmez,
 * bu yüzden yazdırmada her zaman keskin ve güvenilir görünür.
 */
function ci_trendSvg(array $trend, string $anaSembol): string
{
    $n = count($trend);
    if ($n < 2) return '';

    // Yatırım serisi yalnızca veri varsa çizilir
    $yatirimVar = false;
    foreach ($trend as $t) { if ((float) ($t['yatirim'] ?? 0) > 0) { $yatirimVar = true; break; } }

    $w = 680; $h = 240;
    $padL = 64; $padR = 86; $padT = 18; $padB = 34;
    $plotW = $w - $padL - $padR;
    $plotH = $h - $padT - $padB;

    $maxVal = 0.0;
    foreach ($trend as $t) {
        $maxVal = max($maxVal, (float) $t['gelir'], (float) $t['gider']);
        if ($yatirimVar) $maxVal = max($maxVal, (float) ($t['yatirim'] ?? 0));
    }
    $niceMax = ci_niceMax($maxVal);

    $stepX = $n > 1 ? $plotW / ($n - 1) : 0;
    $xOf = fn($i) => $padL + $i * $stepX;
    $yOf = fn($v) => $padT + $plotH - (min($v, $niceMax) / $niceMax) * $plotH;

    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="ci-trend-svg" role="img" aria-label="Aylık gelir gider trendi">';

    // Hairline gridlines + y ekseni etiketleri (4 adım)
    $ticks = 4;
    for ($i = 0; $i <= $ticks; $i++) {
        $val = $niceMax * $i / $ticks;
        $y = $yOf($val);
        $svg .= sprintf('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" class="ci-grid"/>', $padL, $y, $w - $padR, $y);
        $svg .= sprintf('<text x="%.1f" y="%.1f" class="ci-axislabel" text-anchor="end">%s</text>', $padL - 8, $y + 3.5, e(pf_num($val, 0)));
    }

    // X ekseni ay etiketleri
    foreach ($trend as $i => $t) {
        [$yy, $mm] = explode('-', $t['ym']);
        $label = ci_ayKisa($mm) . " '" . substr($yy, 2);
        $svg .= sprintf('<text x="%.1f" y="%.1f" class="ci-axislabel" text-anchor="middle">%s</text>', $xOf($i), $h - 8, e($label));
    }

    // Çizgiler
    $gelirPts = []; $giderPts = []; $yatirimPts = [];
    foreach ($trend as $i => $t) {
        $gelirPts[] = round($xOf($i), 1) . ',' . round($yOf((float) $t['gelir']), 1);
        $giderPts[] = round($xOf($i), 1) . ',' . round($yOf((float) $t['gider']), 1);
        if ($yatirimVar) $yatirimPts[] = round($xOf($i), 1) . ',' . round($yOf((float) ($t['yatirim'] ?? 0)), 1);
    }
    if ($yatirimVar) {
        $svg .= '<polyline points="' . implode(' ', $yatirimPts) . '" class="ci-line ci-line-yatirim" fill="none"/>';
    }
    $svg .= '<polyline points="' . implode(' ', $giderPts) . '" class="ci-line ci-line-gider" fill="none"/>';
    $svg .= '<polyline points="' . implode(' ', $gelirPts) . '" class="ci-line ci-line-gelir" fill="none"/>';

    // İşaretler: gelir = daire, gider = kare, yatırım = baklava
    foreach ($trend as $i => $t) {
        $gx = $xOf($i); $gy = $yOf((float) $t['gelir']);
        $dx = $xOf($i); $dy = $yOf((float) $t['gider']);
        if ($yatirimVar) {
            $yx = $xOf($i); $yy = $yOf((float) ($t['yatirim'] ?? 0));
            $svg .= sprintf('<rect x="%.1f" y="%.1f" width="12" height="12" transform="rotate(45 %.1f %.1f)" class="ci-dot-ring"/>', $yx - 6, $yy - 6, $yx, $yy);
            $svg .= sprintf('<rect x="%.1f" y="%.1f" width="7" height="7" transform="rotate(45 %.1f %.1f)" class="ci-dot-yatirim"/>', $yx - 3.5, $yy - 3.5, $yx, $yy);
        }
        $svg .= sprintf('<circle cx="%.1f" cy="%.1f" r="6" class="ci-dot-ring"/>', $gx, $gy);
        $svg .= sprintf('<circle cx="%.1f" cy="%.1f" r="3.5" class="ci-dot-gelir"/>', $gx, $gy);
        $svg .= sprintf('<rect x="%.1f" y="%.1f" width="12" height="12" class="ci-dot-ring"/>', $dx - 6, $dy - 6);
        $svg .= sprintf('<rect x="%.1f" y="%.1f" width="7" height="7" class="ci-dot-gider"/>', $dx - 3.5, $dy - 3.5);
    }

    /* Uç etiketler (yalnızca son nokta). Üç seri üst üste binmesin diye
       etiketler y sırasına göre yerleştirilir ve gerekirse aralanır. */
    $sonI = $n - 1;
    $etiketler = [
        ['y' => $yOf((float) $trend[$sonI]['gelir']), 'cls' => 'ci-endlabel-gelir', 'ad' => 'Gelir', 'v' => (float) $trend[$sonI]['gelir']],
        ['y' => $yOf((float) $trend[$sonI]['gider']), 'cls' => 'ci-endlabel-gider', 'ad' => 'Gider', 'v' => (float) $trend[$sonI]['gider']],
    ];
    if ($yatirimVar) {
        $etiketler[] = ['y' => $yOf((float) ($trend[$sonI]['yatirim'] ?? 0)), 'cls' => 'ci-endlabel-yatirim', 'ad' => 'Yatırım', 'v' => (float) ($trend[$sonI]['yatirim'] ?? 0)];
    }
    usort($etiketler, fn($a, $b) => $a['y'] <=> $b['y']);
    $oncekiY = null;
    foreach ($etiketler as $et) {
        $y = $et['y'] + 3.5;
        if ($oncekiY !== null && $y - $oncekiY < 13) $y = $oncekiY + 13;   // çakışmayı aç
        $oncekiY = $y;
        $svg .= sprintf(
            '<text x="%.1f" y="%.1f" class="ci-endlabel %s">%s: %s %s</text>',
            $xOf($sonI) + 10, $y, $et['cls'], e($et['ad']), e(pf_num($et['v'], 0)), e($anaSembol)
        );
    }

    $svg .= '</svg>';
    return $svg;
}

/**
 * GELİR / GİDER / YATIRIM DENGESİ ÇUBUĞU
 *
 * "Bu dönemde şu kadar para girdi; bu kadarı harcandı, bu kadarı yatırıma
 * ayrıldı, bu kadarı kaldı" sorusunu tek bakışta yanıtlayan yatay çubuk.
 *
 * Ölçek dürüsttür: harcama + yatırım toplamı gelirden BÜYÜKSE çubuk o toplama
 * göre ölçeklenir ve gelirin bittiği yere bir işaret çizilir — böylece "gelirden
 * fazlası harcandı" durumu gizlenmez.
 *
 * @return array ['gider','yatirim','kalan','acik'] yüzdeleri + ['gelirMarker']
 */
function ci_dengeOranlari(float $gelir, float $gider, float $yatirim): array
{
    $cikis = $gider + $yatirim;
    $taban = max($gelir, $cikis);
    if ($taban <= 0) {
        return ['gider' => 0.0, 'yatirim' => 0.0, 'kalan' => 0.0, 'acik' => 0.0, 'gelirMarker' => null];
    }
    $pct = fn(float $v) => max(0.0, min(100.0, $v / $taban * 100));
    $kalan = $gelir - $cikis;

    return [
        'gider'       => $pct($gider),
        'yatirim'     => $pct($yatirim),
        'kalan'       => $kalan > 0 ? $pct($kalan) : 0.0,
        'acik'        => $kalan < 0 ? $pct(-$kalan) : 0.0,
        // Gelir, çıkıştan azsa çubuk üzerinde nerede bittiğini gösteren işaret
        'gelirMarker' => ($kalan < 0 && $gelir > 0) ? $pct($gelir) : null,
    ];
}

/**
 * Büyüklük kıyası satırı (tek yönlü çubuk): kategori/varlık dağılımı tabloları için.
 * $value ve $max >= 0 olmalı. Salt CSS (div) ile çizilir — yazdırmada güvenilir.
 */
function ci_barGenislik(float $value, float $max): float
{
    if ($max <= 0) return 0.0;
    return max(0.0, min(100.0, ($value / $max) * 100));
}

/**
 * İki yönlü (sıfır merkezli) çubuk için sol/sağ yüzdeleri döndürür — K/Z gibi
 * pozitif/negatif değerleri aynı eksende karşılaştırmak için.
 * Dönüş: ['taraf' => 'pos'|'neg', 'genislik' => float(0-50)]
 */
function ci_divergingBar(float $value, float $maxAbs): array
{
    if ($maxAbs <= 0) return ['taraf' => 'pos', 'genislik' => 0.0];
    $g = max(0.0, min(50.0, (abs($value) / $maxAbs) * 50));
    return ['taraf' => $value >= 0 ? 'pos' : 'neg', 'genislik' => $g];
}
