<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * BÜTÇE — Varlık Defteri hesap & gelir-gider modülü
 * Tek dosyada 4 sekme: Hesaplar, Hareketler, Analiz, Kategoriler
 * - Banka (vadesiz) + nakit hesapları, bakiyeler hareketlerden türetilir
 * - Gelir / gider / hesaplar arası transfer kayıtları
 * - Kategori bazlı harcama ve gelir analizi, aylık trend
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/portfoy_functions.php';
require_once __DIR__ . '/includes/butce_functions.php';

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
$ayarlar  = pf_getAyarlar($pdo, $userId);
bt_ensureSetup($pdo, $userId, $ayarlar);

$birimler   = pf_getBirimler($pdo, $userId);
$hesaplar   = bt_getHesaplar($pdo, $userId);
$kategoriler = bt_getKategoriler($pdo, $userId);

$anaId     = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
$anaBirim  = $birimler[$anaId] ?? null;
$anaKod    = $anaBirim['kod'] ?? '?';
$anaSembol = ($anaBirim['sembol'] ?? '') !== '' ? $anaBirim['sembol'] : $anaKod;

function bt_redirect(string $tab, string $extra = ''): void
{
    header('Location: butce?tab=' . $tab . $extra);
    exit;
}

/* =========================================================
 *  POST İŞLEMLERİ
 * ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['flash_error'] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
        bt_redirect('hesaplar');
    }

    /* ---------- Hesap ekle / düzenle ---------- */
    if ($action === 'hesap_ekle' || $action === 'hesap_duzenle') {
        $ad  = trim($_POST['ad'] ?? '');
        $tip = in_array($_POST['tip'] ?? '', ['nakit', 'banka', 'kredi_karti'], true) ? $_POST['tip'] : 'banka';
        $pbId = (int) ($_POST['para_birimi_id'] ?? 0);
        $acilis = pf_parseDecimal($_POST['acilis_bakiye'] ?? '');
        $renk = trim($_POST['renk'] ?? '');
        $sira = (int) ($_POST['sira'] ?? 0);
        $notlar = trim($_POST['notlar'] ?? '');

        // --- Kredi kartına özel alanlar ---
        $limit    = pf_parseDecimal($_POST['kredi_limiti'] ?? '');
        $kesim    = (int) ($_POST['kesim_gunu'] ?? 0);
        $sonOdeme = (int) ($_POST['son_odeme_gunu'] ?? 0);
        $asgari   = pf_parseDecimal($_POST['asgari_oran'] ?? '');
        if ($tip !== 'kredi_karti') {
            $limit = null; $kesim = 0; $sonOdeme = 0; $asgari = null;
        }
        $limit    = ($limit !== null && $limit > 0) ? $limit : null;
        $kesim    = ($kesim >= 1 && $kesim <= 28) ? $kesim : null;
        $sonOdeme = ($sonOdeme >= 1 && $sonOdeme <= 28) ? $sonOdeme : null;
        $asgari   = ($asgari !== null && $asgari > 0 && $asgari <= 100) ? $asgari : 20.00;

        if ($ad === '' || mb_strlen($ad) > 80) {
            $_SESSION['flash_error'] = 'Hesap adı zorunludur (en fazla 80 karakter). Örn: "Garanti Bankası".';
            bt_redirect('hesaplar');
        }
        if (!isset($birimler[$pbId])) {
            $_SESSION['flash_error'] = 'Geçerli bir para birimi seçin.';
            bt_redirect('hesaplar');
        }
        if ($acilis === null) $acilis = 0.0;
        // Kredi kartında açılış bakiyesi = devreden BORÇ (kullanıcı pozitif girer,
        // sistemde negatif saklanır; bakiye motoru borcu eksi olarak taşır).
        if ($tip === 'kredi_karti' && $acilis > 0) $acilis = -$acilis;
        if ($renk !== '' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $renk)) $renk = '';

        try {
            if ($action === 'hesap_ekle') {
                $ins = $pdo->prepare(
                    'INSERT INTO hesaplar (user_id, ad, tip, para_birimi_id, acilis_bakiye, renk, sira, notlar,
                                           kredi_limiti, kesim_gunu, son_odeme_gunu, asgari_oran)
                     VALUES (:u, :ad, :tip, :pb, :ab, :renk, :s, :n, :lim, :kg, :sog, :ao)'
                );
                $ins->execute(['u' => $userId, 'ad' => $ad, 'tip' => $tip, 'pb' => $pbId, 'ab' => $acilis,
                               'renk' => $renk !== '' ? $renk : null, 's' => $sira, 'n' => $notlar !== '' ? $notlar : null,
                               'lim' => $limit, 'kg' => $kesim, 'sog' => $sonOdeme, 'ao' => $asgari]);
                $_SESSION['flash_success'] = '"' . $ad . '" ' . ($tip === 'kredi_karti' ? 'kredi kartı' : 'hesabı') . ' eklendi.';
            } else {
                $hid = (int) ($_POST['hesap_id'] ?? 0);
                if (!isset($hesaplar[$hid])) {
                    $_SESSION['flash_error'] = 'Hesap bulunamadı.';
                    bt_redirect('hesaplar');
                }
                $u = $pdo->prepare(
                    'UPDATE hesaplar SET ad = :ad, tip = :tip, para_birimi_id = :pb, acilis_bakiye = :ab,
                            renk = :renk, sira = :s, notlar = :n,
                            kredi_limiti = :lim, kesim_gunu = :kg, son_odeme_gunu = :sog, asgari_oran = :ao
                     WHERE id = :id AND user_id = :u'
                );
                $u->execute(['ad' => $ad, 'tip' => $tip, 'pb' => $pbId, 'ab' => $acilis,
                             'renk' => $renk !== '' ? $renk : null, 's' => $sira, 'n' => $notlar !== '' ? $notlar : null,
                             'lim' => $limit, 'kg' => $kesim, 'sog' => $sonOdeme, 'ao' => $asgari,
                             'id' => $hid, 'u' => $userId]);
                $_SESSION['flash_success'] = '"' . $ad . '" güncellendi.';
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $_SESSION['flash_error'] = 'Bu ada sahip bir hesabınız zaten var: ' . $ad;
            } else {
                throw $e;
            }
        }
        bt_redirect('hesaplar');
    }

    /* ---------- Hesap sil ---------- */
    if ($action === 'hesap_sil') {
        $hid = (int) ($_POST['hesap_id'] ?? 0);
        if (isset($hesaplar[$hid])) {
            $pdo->prepare('DELETE FROM hesaplar WHERE id = :id AND user_id = :u')->execute(['id' => $hid, 'u' => $userId]);
            $_SESSION['flash_success'] = 'Hesap ve tüm hareketleri silindi.';
        }
        bt_redirect('hesaplar');
    }

    /* ---------- Hareket ekle / düzenle (gelir / gider / transfer) ---------- */
    if ($action === 'hareket_ekle' || $action === 'hareket_duzenle') {
        $hid = (int) ($_POST['hesap_id'] ?? 0);
        $tip = in_array($_POST['tip'] ?? '', ['gelir', 'gider', 'transfer'], true) ? $_POST['tip'] : 'gider';
        $tutar = pf_parseDecimal($_POST['tutar'] ?? '');
        $tarih = $_POST['tarih'] ?? '';
        $aciklama = trim($_POST['aciklama'] ?? '');
        $katId = (int) ($_POST['kategori_id'] ?? 0);
        $karsiId = (int) ($_POST['karsi_hesap_id'] ?? 0);
        $karsiTutar = pf_parseDecimal($_POST['karsi_tutar'] ?? '');

        $d = DateTime::createFromFormat('Y-m-d', $tarih);
        if (!isset($hesaplar[$hid]) || $tutar === null || $tutar <= 0
            || !$d || $d->format('Y-m-d') !== $tarih || $tarih > date('Y-m-d')) {
            $_SESSION['flash_error'] = 'Kayıt için geçerli bir hesap, pozitif tutar ve bugünden ileri olmayan bir tarih gereklidir.';
            bt_redirect('hareketler');
        }

        if ($tip === 'transfer') {
            if (!isset($hesaplar[$karsiId]) || $karsiId === $hid) {
                $_SESSION['flash_error'] = 'Transfer için kaynak hesaptan farklı, geçerli bir hedef hesap seçin.';
                bt_redirect('hareketler');
            }
            $katId = null;
            $ayniBirim = (int) $hesaplar[$hid]['para_birimi_id'] === (int) $hesaplar[$karsiId]['para_birimi_id'];
            if (!$ayniBirim && ($karsiTutar === null || $karsiTutar <= 0)) {
                $_SESSION['flash_error'] = 'Farklı para birimli hesaplar arası transferde, hedef hesaba geçen tutarı da girmelisiniz.';
                bt_redirect('hareketler');
            }
            if ($karsiTutar !== null && $karsiTutar <= 0) $karsiTutar = null;
        } else {
            $karsiId = null;
            $karsiTutar = null;
            $kat = $kategoriler[$katId] ?? null;
            if (!$kat || $kat['tip'] !== $tip) {
                $_SESSION['flash_error'] = ($tip === 'gider' ? 'Gider' : 'Gelir') . ' için uygun bir kategori seçin.';
                bt_redirect('hareketler');
            }
        }

        if ($action === 'hareket_ekle') {
            // --- Taksitli harcama (yalnızca kredi kartı giderlerinde) ---
            // Seçilen karara göre: HER TAKSİT KENDİ AYINA ayrı bir gider satırı
            // olarak yazılır. Böylece aylık trend, kategori dağılımı ve dönem
            // raporları ek bir mantık gerekmeden doğru çalışır.
            $taksit = (int) ($_POST['taksit_adet'] ?? 1);
            $kartMi = ($hesaplar[$hid]['tip'] ?? '') === 'kredi_karti';
            if (!$kartMi || $tip !== 'gider' || $taksit < 2) $taksit = 1;
            if ($taksit > 36) $taksit = 36;

            if ($taksit > 1) {
                $grup = bt_taksitGrupAnahtari();
                $tarihler = bt_taksitTarihleri($tarih, $taksit);
                $tutarlar = bt_taksitTutarlari($tutar, $taksit);
                $ins = $pdo->prepare(
                    'INSERT INTO hesap_hareketleri (user_id, hesap_id, tip, kategori_id, tutar, karsi_hesap_id, karsi_tutar, tarih, aciklama, taksit_grup, taksit_no, taksit_adet)
                     VALUES (:u, :h, :tip, :k, :t, NULL, NULL, :ta, :a, :g, :tn, :tad)'
                );
                $pdo->beginTransaction();
                try {
                    foreach ($tarihler as $i => $tk) {
                        $not = ($aciklama !== '' ? $aciklama : 'Taksitli alışveriş')
                             . ' (' . ($i + 1) . '/' . $taksit . ')';
                        $ins->execute([
                            'u' => $userId, 'h' => $hid, 'tip' => 'gider', 'k' => $katId ?: null,
                            't' => $tutarlar[$i], 'ta' => $tk, 'a' => mb_substr($not, 0, 255),
                            'g' => $grup, 'tn' => $i + 1, 'tad' => $taksit,
                        ]);
                    }
                    $pdo->commit();
                } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
                $_SESSION['flash_success'] = pf_num($tutar) . ' ' . ($birimler[(int) $hesaplar[$hid]['para_birimi_id']]['kod'] ?? '')
                    . ' tutarındaki alışveriş ' . $taksit . ' taksite bölündü (aylık ' . pf_num($tutarlar[1] ?? $tutarlar[0]) . ').';
                bt_redirect('hareketler');
            }

            $ins = $pdo->prepare(
                'INSERT INTO hesap_hareketleri (user_id, hesap_id, tip, kategori_id, tutar, karsi_hesap_id, karsi_tutar, tarih, aciklama)
                 VALUES (:u, :h, :tip, :k, :t, :kh, :kt, :ta, :a)'
            );
            $ins->execute(['u' => $userId, 'h' => $hid, 'tip' => $tip, 'k' => $katId ?: null, 't' => $tutar,
                           'kh' => $karsiId ?: null, 'kt' => $karsiTutar, 'ta' => $tarih, 'a' => $aciklama !== '' ? $aciklama : null]);
            $etiket = ['gelir' => 'Gelir', 'gider' => 'Gider', 'transfer' => 'Transfer'][$tip];
            $_SESSION['flash_success'] = $etiket . ' kaydedildi: ' . pf_num($tutar) . ' ' . ($birimler[(int) $hesaplar[$hid]['para_birimi_id']]['kod'] ?? '');
        } else {
            $iid = (int) ($_POST['hareket_id'] ?? 0);
            $s = $pdo->prepare('SELECT id FROM hesap_hareketleri WHERE id = :id AND user_id = :u LIMIT 1');
            $s->execute(['id' => $iid, 'u' => $userId]);
            if (!$s->fetch()) {
                $_SESSION['flash_error'] = 'Hareket bulunamadı.';
                bt_redirect('hareketler');
            }
            $u = $pdo->prepare(
                'UPDATE hesap_hareketleri SET hesap_id = :h, tip = :tip, kategori_id = :k, tutar = :t,
                        karsi_hesap_id = :kh, karsi_tutar = :kt, tarih = :ta, aciklama = :a
                 WHERE id = :id AND user_id = :u'
            );
            $u->execute(['h' => $hid, 'tip' => $tip, 'k' => $katId ?: null, 't' => $tutar,
                         'kh' => $karsiId ?: null, 'kt' => $karsiTutar, 'ta' => $tarih,
                         'a' => $aciklama !== '' ? $aciklama : null, 'id' => $iid, 'u' => $userId]);
            $_SESSION['flash_success'] = 'Hareket güncellendi.';
        }
        bt_redirect('hareketler');
    }

    /* ---------- Hareket sil ---------- */
    if ($action === 'hareket_sil') {
        $iid = (int) ($_POST['hareket_id'] ?? 0);
        // Taksitli bir alışverişin bir satırı siliniyorsa TÜM grubu sil:
        // tek taksiti silmek, geri kalanı anlamsız bir kalıntı bırakırdı.
        $s = $pdo->prepare('SELECT taksit_grup, taksit_adet FROM hesap_hareketleri WHERE id = :id AND user_id = :u LIMIT 1');
        $s->execute(['id' => $iid, 'u' => $userId]);
        $satir = $s->fetch();
        if ($satir && !empty($satir['taksit_grup'])) {
            $d = $pdo->prepare('DELETE FROM hesap_hareketleri WHERE taksit_grup = :g AND user_id = :u');
            $d->execute(['g' => $satir['taksit_grup'], 'u' => $userId]);
            $_SESSION['flash_success'] = 'Taksitli alışveriş, ' . (int) $satir['taksit_adet'] . ' taksidinin tamamıyla birlikte silindi.';
        } else {
            $pdo->prepare('DELETE FROM hesap_hareketleri WHERE id = :id AND user_id = :u')->execute(['id' => $iid, 'u' => $userId]);
            $_SESSION['flash_success'] = 'Hareket silindi.';
        }
        bt_redirect('hareketler');
    }

    /* ---------- Kredi kartı ekstre ödemesi ---------- */
    /* Ödeme, kaynak hesaptan karta yapılan sıradan bir TRANSFER olarak
       kaydedilir: kaynak hesabın bakiyesi düşer, kartın (negatif) bakiyesi
       sıfıra yaklaşır. Böylece bakiye motoru hiç değişmeden çalışır ve
       ödeme, hareket geçmişinde de görünür. */
    if ($action === 'ekstre_ode') {
        $kartId  = (int) ($_POST['kart_id'] ?? 0);
        $kaynakId = (int) ($_POST['kaynak_hesap_id'] ?? 0);
        $odemeTutar = pf_parseDecimal($_POST['odeme_tutar'] ?? '');
        $odemeTarih = $_POST['odeme_tarih'] ?? date('Y-m-d');

        $kart = $hesaplar[$kartId] ?? null;
        $kaynak = $hesaplar[$kaynakId] ?? null;
        $d = DateTime::createFromFormat('Y-m-d', $odemeTarih);

        if (!$kart || $kart['tip'] !== 'kredi_karti') {
            $_SESSION['flash_error'] = 'Geçerli bir kredi kartı seçin.';
            bt_redirect('hesaplar');
        }
        if (!$kaynak || $kaynakId === $kartId || $kaynak['tip'] === 'kredi_karti') {
            $_SESSION['flash_error'] = 'Ödemenin yapılacağı banka veya nakit hesabını seçin (kredi kartı ile kredi kartı ödenemez).';
            bt_redirect('hesaplar');
        }
        if ($odemeTutar === null || $odemeTutar <= 0) {
            $_SESSION['flash_error'] = 'Ödeme tutarı sıfırdan büyük olmalıdır.';
            bt_redirect('hesaplar');
        }
        if (!$d || $d->format('Y-m-d') !== $odemeTarih || $odemeTarih > date('Y-m-d')) {
            $_SESSION['flash_error'] = 'Ödeme tarihi geçerli ve bugünden ileri olmayan bir tarih olmalıdır.';
            bt_redirect('hesaplar');
        }

        // Farklı para birimi: karta geçen tutarı da isteriz
        $karsiTutar = null;
        if ((int) $kaynak['para_birimi_id'] !== (int) $kart['para_birimi_id']) {
            $karsiTutar = pf_parseDecimal($_POST['odeme_karsi_tutar'] ?? '');
            if ($karsiTutar === null || $karsiTutar <= 0) {
                $_SESSION['flash_error'] = 'Kaynak hesap ile kart farklı para biriminde: karta geçen tutarı da girmelisiniz.';
                bt_redirect('hesaplar');
            }
        }

        $ins = $pdo->prepare(
            'INSERT INTO hesap_hareketleri (user_id, hesap_id, tip, kategori_id, tutar, karsi_hesap_id, karsi_tutar, tarih, aciklama, ekstre_odeme)
             VALUES (:u, :h, \'transfer\', NULL, :t, :kh, :kt, :ta, :a, 1)'
        );
        $ins->execute([
            'u' => $userId, 'h' => $kaynakId, 't' => $odemeTutar, 'kh' => $kartId,
            'kt' => $karsiTutar, 'ta' => $odemeTarih,
            'a' => mb_substr($kart['ad'] . ' ekstre ödemesi', 0, 255),
        ]);
        $kSem = $birimler[(int) $kaynak['para_birimi_id']]['sembol'] ?: ($birimler[(int) $kaynak['para_birimi_id']]['kod'] ?? '');
        $_SESSION['flash_success'] = $kart['ad'] . ' için ' . pf_num($odemeTutar) . ' ' . $kSem
            . ' ödeme yapıldı (' . $kaynak['ad'] . ' hesabından düşüldü).';
        bt_redirect('hesaplar');
    }

    /* ---------- Kategori ekle / düzenle / sil ---------- */
    if ($action === 'kat_ekle' || $action === 'kat_duzenle') {
        $ad = trim($_POST['ad'] ?? '');
        $tip = ($_POST['tip'] ?? '') === 'gelir' ? 'gelir' : 'gider';
        $ikon = trim($_POST['ikon'] ?? '');
        $renk = trim($_POST['renk'] ?? '');
        $sira = (int) ($_POST['sira'] ?? 0);
        // Yatırım kategorisi — iki yönlü:
        //   gider tipinde → portföye giden para, analizlerde GİDER SAYILMAZ
        //   gelir tipinde → bozdurulup dönen para (anapara iadesi), analizlerde GELİR SAYILMAZ
        $yatirim = !empty($_POST['yatirim']) ? 1 : 0;
        $yatirimSutunu = bt_yatirimSutunuVar($pdo);
        // Düzeltme/eşitleme kategorisi: hem gelir hem gider olabilir, analizlerde sayılmaz.
        // Bir kategori aynı anda hem yatırım hem düzeltme olamaz — düzeltme önceliklidir.
        $duzeltme = !empty($_POST['duzeltme']) ? 1 : 0;
        $duzeltmeSutunu = bt_duzeltmeSutunuVar($pdo);
        if ($duzeltme) $yatirim = 0;

        if ($ad === '' || mb_strlen($ad) > 60 || mb_strlen($ikon) > 8) {
            $_SESSION['flash_error'] = 'Kategori adı zorunludur (en fazla 60 karakter); ikon en fazla 8 karakter olabilir.';
            bt_redirect('kategoriler');
        }
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $renk)) $renk = '#0E9384';

        try {
            if ($action === 'kat_ekle') {
                $ins = $pdo->prepare(
                    'INSERT INTO harcama_kategorileri (user_id, ad, tip, ikon, renk, sira'
                    . ($yatirimSutunu ? ', yatirim' : '') . ($duzeltmeSutunu ? ', duzeltme' : '')
                    . ') VALUES (:u, :ad, :tip, :i, :r, :s'
                    . ($yatirimSutunu ? ', :y' : '') . ($duzeltmeSutunu ? ', :d' : '') . ')'
                );
                $par = ['u' => $userId, 'ad' => $ad, 'tip' => $tip, 'i' => $ikon !== '' ? $ikon : null, 'r' => $renk, 's' => $sira];
                if ($yatirimSutunu)  $par['y'] = $yatirim;
                if ($duzeltmeSutunu) $par['d'] = $duzeltme;
                $ins->execute($par);
                $_SESSION['flash_success'] = '"' . $ad . '" kategorisi eklendi.'
                    . ($duzeltme ? ' Bu kategori DÜZELTME/EŞİTLEME olarak işaretlendi: kayıtları bakiyeyi düzeltir ama analizlerde gelir/gider sayılmaz.'
                       : ($yatirim
                          ? ($tip === 'gelir'
                              ? ' Bu kategori YATIRIM BOZUMU olarak işaretlendi: kayıtları hesabınıza girer ama analizlerde gelir sayılmaz.'
                              : ' Bu kategori YATIRIM olarak işaretlendi: kayıtları hesabınızdan düşer ama analizlerde gider sayılmaz.')
                          : ''));
            } else {
                $kid = (int) ($_POST['kategori_id'] ?? 0);
                if (!isset($kategoriler[$kid])) {
                    $_SESSION['flash_error'] = 'Kategori bulunamadı.';
                    bt_redirect('kategoriler');
                }
                $u = $pdo->prepare(
                    'UPDATE harcama_kategorileri SET ad = :ad, tip = :tip, ikon = :i, renk = :r, sira = :s'
                    . ($yatirimSutunu ? ', yatirim = :y' : '') . ($duzeltmeSutunu ? ', duzeltme = :d' : '')
                    . ' WHERE id = :id AND user_id = :u'
                );
                $par = ['ad' => $ad, 'tip' => $tip, 'i' => $ikon !== '' ? $ikon : null, 'r' => $renk, 's' => $sira, 'id' => $kid, 'u' => $userId];
                if ($yatirimSutunu)  $par['y'] = $yatirim;
                if ($duzeltmeSutunu) $par['d'] = $duzeltme;
                $u->execute($par);
                $_SESSION['flash_success'] = 'Kategori güncellendi.'
                    . ($duzeltme ? ' Artık DÜZELTME/EŞİTLEME kategorisi: geçmiş kayıtları dahil, analizlerde gelir/gider sayılmayacak.'
                       : ($yatirimSutunu && $yatirim
                          ? ($tip === 'gelir'
                              ? ' Artık YATIRIM BOZUMU kategorisi: geçmiş kayıtları dahil, analizlerde gelir yerine yatırımdan dönen para olarak sayılacak.'
                              : ' Artık YATIRIM kategorisi: geçmiş kayıtları dahil, analizlerde gider yerine yatırım olarak sayılacak.')
                          : ''));
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $_SESSION['flash_error'] = 'Bu ada sahip bir ' . ($tip === 'gider' ? 'gider' : 'gelir') . ' kategoriniz zaten var: ' . $ad;
            } else {
                throw $e;
            }
        }
        bt_redirect('kategoriler');
    }

    if ($action === 'kat_sil') {
        $kid = (int) ($_POST['kategori_id'] ?? 0);
        if (isset($kategoriler[$kid])) {
            $c = $pdo->prepare('SELECT COUNT(*) FROM hesap_hareketleri WHERE user_id = :u AND kategori_id = :k');
            $c->execute(['u' => $userId, 'k' => $kid]);
            if ((int) $c->fetchColumn() > 0) {
                $_SESSION['flash_error'] = 'Bu kategoride kayıtlı hareketleriniz var; önce onları başka kategoriye taşıyın veya silin.';
            } else {
                $pdo->prepare('DELETE FROM harcama_kategorileri WHERE id = :id AND user_id = :u')->execute(['id' => $kid, 'u' => $userId]);
                $_SESSION['flash_success'] = 'Kategori silindi.';
            }
        }
        bt_redirect('kategoriler');
    }

    $_SESSION['flash_error'] = 'Bilinmeyen işlem.';
    bt_redirect('hesaplar');
}

/* =========================================================
 *  SAYFA VERİLERİ (GET)
 * ========================================================= */
$flashSuccess = $_SESSION['flash_success'] ?? null;
$flashError   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$gecerliTablar = ['hesaplar', 'hareketler', 'analiz', 'gecmis', 'kategoriler'];
$aktifTab = in_array($_GET['tab'] ?? '', $gecerliTablar, true) ? $_GET['tab'] : 'hesaplar';

$bakiyeler = bt_bakiyeler($pdo, $userId, $hesaplar);
$bakiyeOzet = bt_bakiyeOzet($hesaplar, $bakiyeler, $birimler, $ayarlar);

/* Kredi kartı borç dökümleri (dönem / sonraki dönem / gelecek taksitler) */
$kartOzetler = [];
$kartlar = [];
$odemeHesaplari = [];
foreach ($hesaplar as $hid => $h) {
    if ($h['tip'] === 'kredi_karti') {
        $kartOzetler[$hid] = bt_kartOzet($pdo, $userId, $h + ['id' => $hid], (float) ($bakiyeler[$hid] ?? 0));
        $kartlar[$hid] = $h;
    } else {
        $odemeHesaplari[$hid] = $h;   // ekstre ödemesi yapılabilecek hesaplar
    }
}

/* Hareket sayıları (hesap kartları için) */
$hareketSayilari = [];
$stmt = $pdo->prepare('SELECT hesap_id, COUNT(*) c FROM hesap_hareketleri WHERE user_id = :u GROUP BY hesap_id');
$stmt->execute(['u' => $userId]);
foreach ($stmt->fetchAll() as $r) $hareketSayilari[(int) $r['hesap_id']] = (int) $r['c'];

/* Hareket listesi filtreleri */
$fHesap = (int) ($_GET['f_hesap'] ?? 0);
if ($fHesap && !isset($hesaplar[$fHesap])) $fHesap = 0;
$fTip = in_array($_GET['f_tip'] ?? '', ['gelir', 'gider', 'transfer'], true) ? $_GET['f_tip'] : '';
$fDonemKey = $_GET['f_donem'] ?? 'tum';
$fDonem = bt_donem(in_array($fDonemKey, ['bu-ay', 'gecen-ay', '3-ay', 'yil', 'tum'], true) ? $fDonemKey : 'tum');

$sql = 'SELECT * FROM hesap_hareketleri WHERE user_id = :u';
$p = ['u' => $userId];
if ($fHesap) { $sql .= ' AND (hesap_id = :h OR karsi_hesap_id = :h2)'; $p['h'] = $fHesap; $p['h2'] = $fHesap; }
if ($fTip !== '') { $sql .= ' AND tip = :t'; $p['t'] = $fTip; }
if ($fDonem['bas'] !== null) { $sql .= ' AND tarih >= :bas'; $p['bas'] = $fDonem['bas']; }
if ($fDonem['son'] !== null) { $sql .= ' AND tarih <= :son'; $p['son'] = $fDonem['son']; }
$sql .= ' ORDER BY tarih DESC, id DESC LIMIT 500';
$stmt = $pdo->prepare($sql);
$stmt->execute($p);
$hareketler = $stmt->fetchAll();

/* Analiz dönemi */
$donemKey = in_array($_GET['donem'] ?? '', ['bu-ay', 'gecen-ay', '3-ay', 'yil', 'tum'], true) ? $_GET['donem'] : 'bu-ay';
$donem = bt_donem($donemKey);
$donemOzet = bt_donemOzet($pdo, $userId, $hesaplar, $birimler, $ayarlar, $donem['bas'], $donem['son']);
$giderDagilim = bt_kategoriDagilimi($pdo, $userId, 'gider', $hesaplar, $birimler, $ayarlar, $donem['bas'], $donem['son']);
$gelirDagilim = bt_kategoriDagilimi($pdo, $userId, 'gelir', $hesaplar, $birimler, $ayarlar, $donem['bas'], $donem['son']);
/* Yatırım kategorileri ayrı toplanır — gider dağılımına KARIŞMAZ */
$yatirimDagilim = bt_kategoriDagilimi($pdo, $userId, 'yatirim', $hesaplar, $birimler, $ayarlar, $donem['bas'], $donem['son']);
/* Bozdurulup hesaba dönen yatırım parası (yatırım işaretli GELİR kategorileri) — gelir SAYILMAZ */
$yatirimGeriDagilim = bt_kategoriDagilimi($pdo, $userId, 'yatirimGeri', $hesaplar, $birimler, $ayarlar, $donem['bas'], $donem['son']);
$yatirimKatIdleri = bt_yatirimKatIdleri($pdo, $userId);
$yatirimKatVar = !empty($yatirimKatIdleri);
/* Düzeltme/eşitleme kategorileri: gelir de gider de sayılmaz, ayrı raporlanır */
$duzeltmeDagilim   = bt_kategoriDagilimi($pdo, $userId, 'duzeltme', $hesaplar, $birimler, $ayarlar, $donem['bas'], $donem['son']);
$duzeltmeKatIdleri = bt_duzeltmeKatIdleri($pdo, $userId);
$duzeltmeKatVar    = !empty($duzeltmeKatIdleri);
$aylikTrend = bt_aylikTrend($pdo, $userId, $hesaplar, $birimler, $ayarlar, 12);

/* Kategori kullanım sayıları (silme koruması bilgisi) */
$katKullanim = [];
$stmt = $pdo->prepare('SELECT kategori_id, COUNT(*) c FROM hesap_hareketleri WHERE user_id = :u AND kategori_id IS NOT NULL GROUP BY kategori_id');
$stmt->execute(['u' => $userId]);
foreach ($stmt->fetchAll() as $r) $katKullanim[(int) $r['kategori_id']] = (int) $r['c'];

/* =========================================================
 *  GEÇMİŞ TARİH SEKMESİ — "şu tarihte param ne kadardı?"
 *  Salt okunur: hesap bakiyeleri, açılış bakiyesi + o güne kadarki
 *  hareketlerden yeniden hesaplanır (bt_bakiyeler zaten tarih alır).
 *  Hiçbir kayıt değiştirilmez.
 * ========================================================= */
$gTarih = $_GET['gtarih'] ?? '';
$gd = DateTime::createFromFormat('Y-m-d', (string) $gTarih);
if (!$gd || $gd->format('Y-m-d') !== $gTarih || $gTarih > date('Y-m-d')) {
    $gTarih = date('Y-m-d');
}
$gBakiyeler = null; $gOzet = null; $gAyOzet = null; $gHareketler = [];
if ($aktifTab === 'gecmis') {
    $gBakiyeler = bt_bakiyeler($pdo, $userId, $hesaplar, $gTarih);
    $gOzet      = bt_bakiyeOzet($hesaplar, $gBakiyeler, $birimler, $ayarlar);
    // O tarihin içinde bulunduğu ayın başından o güne kadarki gelir/gider
    $gAyBas  = date('Y-m-01', strtotime($gTarih));
    $gAyOzet = bt_donemOzet($pdo, $userId, $hesaplar, $birimler, $ayarlar, $gAyBas, $gTarih);
    // O gün yapılmış hareketler
    $st = $pdo->prepare('SELECT * FROM hesap_hareketleri WHERE user_id = :u AND tarih = :t ORDER BY id DESC LIMIT 100');
    $st->execute(['u' => $userId, 't' => $gTarih]);
    $gHareketler = $st->fetchAll();
}

/* Otomatik modal açma (ana sayfa hızlı tuşları): ?yeni=gider|gelir|transfer */
$otoYeni = in_array($_GET['yeni'] ?? '', ['gider', 'gelir', 'transfer'], true) ? $_GET['yeni'] : '';

/* =========================================================
 *  GRAFİK VERİSİ (JSON)
 * ========================================================= */
$giderChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($giderDagilim as $kid => $d) {
    $k = $kategoriler[$kid] ?? null;
    if (!$k || $d['toplam'] <= 0) continue;
    $giderChart['labels'][] = ($k['ikon'] ? $k['ikon'] . ' ' : '') . $k['ad'];
    $giderChart['values'][] = round($d['toplam'], 2);
    $giderChart['colors'][] = $k['renk'];
}
$gelirChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($gelirDagilim as $kid => $d) {
    $k = $kategoriler[$kid] ?? null;
    if (!$k || $d['toplam'] <= 0) continue;
    $gelirChart['labels'][] = ($k['ikon'] ? $k['ikon'] . ' ' : '') . $k['ad'];
    $gelirChart['values'][] = round($d['toplam'], 2);
    $gelirChart['colors'][] = $k['renk'];
}
$yatirimChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($yatirimDagilim as $kid => $d) {
    $k = $kategoriler[$kid] ?? null;
    if (!$k || $d['toplam'] <= 0) continue;
    $yatirimChart['labels'][] = ($k['ikon'] ? $k['ikon'] . ' ' : '') . $k['ad'];
    $yatirimChart['values'][] = round($d['toplam'], 2);
    $yatirimChart['colors'][] = $k['renk'];
}
$hesapMeta = [];
foreach ($hesaplar as $hid => $h) {
    $hesapMeta[$hid] = ['ad' => $h['ad'], 'birimId' => (int) $h['para_birimi_id'],
                        'birimKod' => $birimler[(int) $h['para_birimi_id']]['kod'] ?? '?',
                        'tip' => $h['tip'],
                        'kartMi' => $h['tip'] === 'kredi_karti' ? 1 : 0];
}
$katMeta = [];
foreach ($kategoriler as $kid => $k) {
    $katMeta[] = ['id' => $kid, 'ad' => $k['ad'], 'tip' => $k['tip'], 'ikon' => $k['ikon'] ?? '',
                  'yatirim' => bt_katYatirimMi($k) ? 1 : 0,
                  'duzeltme' => bt_katDuzeltmeMi($k) ? 1 : 0];
}
$btData = [
    'anaKod' => $anaKod, 'anaSembol' => $anaSembol,
    'gider' => $giderChart, 'gelir' => $gelirChart, 'trend' => $aylikTrend,
    'yatirim' => (!empty($yatirimChart['labels']) ? $yatirimChart : null),
    'yatirimVar' => $yatirimKatVar ? 1 : 0,
    'hesap' => $hesapMeta, 'kat' => $katMeta,
    'otoYeni' => $otoYeni,
];

$csrfToken = generateCsrfToken();
$initials = mb_strtoupper(mb_substr($user['full_name'], 0, 1, 'UTF-8'), 'UTF-8');
$tipEtiket = ['gelir' => 'Gelir', 'gider' => 'Gider', 'transfer' => 'Transfer'];
$donemSecenekler = ['bu-ay' => 'Bu Ay', 'gecen-ay' => 'Geçen Ay', '3-ay' => 'Son 3 Ay', 'yil' => 'Bu Yıl', 'tum' => 'Tümü'];
/* Net = gelir − gider. Yatırım burada DÜŞÜLMEZ: harcanmış değil, yatırıma
   aktarılmış paradır. Kalan nakdi görmek için ayrıca $netNakit kullanılır. */
$net = $donemOzet['gelir'] - $donemOzet['gider'];
$yatirimTutar    = (float) ($donemOzet['yatirim'] ?? 0);       // portföye giden
$yatirimGeriTutar = (float) ($donemOzet['yatirimGeri'] ?? 0);  // bozdurulup dönen
$yatirimNetTutar = $yatirimTutar - $yatirimGeriTutar;          // + net giden, − net dönen
$yatirimHareketVar = ($yatirimTutar > 0 || $yatirimGeriTutar > 0);
$netNakit = $net - $yatirimNetTutar;
/* Düzeltmelerin net etkisi: + hesapta fazla çıkmış, − eksik çıkmış */
$duzeltmeNet   = (float) ($donemOzet['duzeltme'] ?? 0);
$duzeltmeGelir = (float) ($donemOzet['duzeltmeGelir'] ?? 0);
$duzeltmeGider = (float) ($donemOzet['duzeltmeGider'] ?? 0);
$duzeltmeVarMi = ($duzeltmeGelir + $duzeltmeGider) > 1e-9;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Bütçe · Varlık Defteri</title>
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
      <a href="butce" class="pf-navlink active">Bütçe</a>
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

    <div class="tab-bar pf-tab-bar">
      <button type="button" data-tab-target="hesaplar" class="<?= $aktifTab === 'hesaplar' ? 'active' : '' ?>">Hesaplar</button>
      <button type="button" data-tab-target="hareketler" class="<?= $aktifTab === 'hareketler' ? 'active' : '' ?>">Hareketler</button>
      <button type="button" data-tab-target="analiz" class="<?= $aktifTab === 'analiz' ? 'active' : '' ?>">Analiz</button>
      <button type="button" data-tab-target="gecmis" class="<?= $aktifTab === 'gecmis' ? 'active' : '' ?>">Geçmiş Tarih</button>
      <button type="button" data-tab-target="kategoriler" class="<?= $aktifTab === 'kategoriler' ? 'active' : '' ?>">Kategoriler</button>
    </div>

    <?php if ($flashSuccess): ?><div class="alert success" style="margin-top:16px;"><div><?= e($flashSuccess) ?></div></div><?php endif; ?>
    <?php if ($flashError): ?><div class="alert error" style="margin-top:16px;"><div><?= e($flashError) ?></div></div><?php endif; ?>

    <!-- ===================== HESAPLAR ===================== -->
    <div data-tab-panel="hesaplar" class="<?= $aktifTab === 'hesaplar' ? 'active' : '' ?>">

      <div class="balance-card" style="margin-top:18px;">
        <div class="l"><?= $bakiyeOzet['kartVar'] ? 'Net Durum' : 'Hesaplar Toplamı' ?> (<?= e($anaKod) ?>)</div>
        <div class="v mono"><?= e(pf_num($bakiyeOzet['toplam'])) ?> <?= e($anaSembol) ?></div>
        <div class="pf-sub">Banka: <span class="mono"><?= e(pf_num($bakiyeOzet['banka'])) ?> <?= e($anaSembol) ?></span> · Nakit: <span class="mono"><?= e(pf_num($bakiyeOzet['nakit'])) ?> <?= e($anaSembol) ?></span></div>
        <?php if ($bakiyeOzet['kartVar']): ?>
        <div class="pf-net-satir">
          <span>Elinizdeki para <span class="mono"><?= e(pf_num($bakiyeOzet['nakitToplam'])) ?></span> − kredi kartı borcu <span class="mono"><?= e(pf_num($bakiyeOzet['kartBorc'])) ?></span></span>
        </div>
        <?php endif; ?>
      </div>

      <div class="pf-toolbar">
        <div class="section-head" style="margin:0;">
          <h3>Hesaplarım</h3>
          <div class="desc">Vadesiz banka hesaplarınız ve nakit. Bakiyeler; açılış bakiyesi + gelirler − giderler ± transferlerden otomatik hesaplanır.</div>
        </div>
        <div class="bt-toolbar-btns">
          <button type="button" class="btn btn-secondary pf-btn-fit" data-hareket-yeni="transfer">⇄ Transfer</button>
          <button type="button" class="btn pf-btn-fit" data-modal-open="modal-hesap" id="btn-yeni-hesap">+ Yeni Hesap</button>
        </div>
      </div>

      <?php if (empty($hesaplar)): ?>
        <div class="empty-state" style="padding:30px;">Henüz hesap eklemediniz. "+ Yeni Hesap" ile banka hesabınızı veya cüzdanınızı ekleyin.</div>
      <?php else: ?>
      <div class="bt-hesap-grid">
        <?php foreach ($hesaplar as $hid => $h):
          $bKod = $birimler[(int) $h['para_birimi_id']]['kod'] ?? '?';
          $bSem = $birimler[(int) $h['para_birimi_id']]['sembol'] ?: $bKod;
          $kur = pf_kur($birimler, $ayarlar, (int) $h['para_birimi_id']);
          $bak = $bakiyeler[$hid] ?? 0;
          $renk = $h['renk'] ?: ($h['tip'] === 'nakit' ? '#158A5A' : '#10192B');
        ?>
        <?php $kartMi = $h['tip'] === 'kredi_karti'; $ko = $kartMi ? ($kartOzetler[$hid] ?? null) : null; ?>
        <div class="bt-hesap-kart <?= $kartMi ? 'kredi' : '' ?>" style="--c: <?= e($renk) ?>">
          <div class="bt-hesap-ust">
            <div>
              <div class="bt-hesap-ad"><?= e($h['ad']) ?></div>
              <span class="chip" style="--c: <?= e($renk) ?>"><?php
                echo $kartMi ? '💳 Kredi Kartı' : ($h['tip'] === 'nakit' ? '💵 Nakit' : '🏦 Banka');
              ?> · <?= e($bKod) ?></span>
            </div>
          </div>

          <?php if ($kartMi && $ko): ?>
            <div class="bt-kart-borc-l">Dönem borcu</div>
            <div class="bt-hesap-bakiye <?= $ko['donemBorcu'] > 0 ? 'neg' : '' ?>"><?= e(pf_num($ko['donemBorcu'])) ?> <?= e($bSem) ?></div>
            <?php /* Ödeme durumu — gecikme yalnızca ÖDENMEMİŞ dönem borcu varsa gösterilir */ ?>
            <?php if ($ko['durum'] === 'gecikmis'): ?>
              <div class="bt-kart-vade gecti">
                Son ödeme <strong><?= e(date('d.m.Y', strtotime($ko['sonOdemeTarihi']))) ?></strong> idi ·
                <strong><?= (int) $ko['gecikmeGun'] ?> gün gecikti</strong> —
                <strong><?= e(pf_num($ko['donemBorcu'])) ?> <?= e($bSem) ?></strong> ödenmedi
              </div>
            <?php elseif ($ko['durum'] === 'odenecek'): ?>
              <div class="bt-kart-vade <?= ($ko['odemeKalanGun'] !== null && $ko['odemeKalanGun'] <= 3) ? 'yakin' : '' ?>">
                <?php if ($ko['sonOdemeTarihi']): ?>
                  Son ödeme <strong><?= e(date('d.m.Y', strtotime($ko['sonOdemeTarihi']))) ?></strong>
                  · <?= $ko['odemeKalanGun'] === 0 ? '<strong>bugün son gün</strong>' : (int) $ko['odemeKalanGun'] . ' gün kaldı' ?> —
                <?php endif; ?>
                <strong><?= e(pf_num($ko['donemBorcu'])) ?> <?= e($bSem) ?></strong> ödenmesi gerekiyor
              </div>
            <?php else: ?>
              <div class="bt-kart-vade temiz">
                Ödenmemiş ekstre borcu yok
                <?php if ($ko['sonrakiKesim']): ?>
                  · ekstre kesimine <strong><?= max(0, (int) $ko['kesimKalanGun']) ?> gün</strong>
                  (<?= e(date('d.m.Y', strtotime($ko['sonrakiKesim']))) ?>)
                  <?php if ($ko['sonrakiSonOdeme']): ?>, ödeme <?= e(date('d.m.Y', strtotime($ko['sonrakiSonOdeme']))) ?><?php endif; ?>
                  — bu dönemde <strong><?= e(pf_num($ko['sonrakiDonem'])) ?> <?= e($bSem) ?></strong> harcandı
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <div class="bt-kart-satirlar">
              <?php if ($ko['sonrakiDonem'] > 0): ?>
                <div><span>Sonraki ekstreye giden</span><span class="mono"><?= e(pf_num($ko['sonrakiDonem'])) ?></span></div>
              <?php endif; ?>
              <?php if ($ko['gelecekTaksit'] > 0): ?>
                <div><span>Gelecek taksitler (<?= (int) $ko['gelecekAdet'] ?>)</span><span class="mono"><?= e(pf_num($ko['gelecekTaksit'])) ?></span></div>
              <?php endif; ?>
              <div class="ayrac"><span>Toplam borç</span><span class="mono"><?= e(pf_num($ko['toplamBorc'])) ?> <?= e($bSem) ?></span></div>
            </div>
            <?php if ($ko['limit'] !== null): ?>
              <div class="bt-limit-cubuk" title="Limit kullanımı">
                <div class="dolgu <?= $ko['kullanimPct'] >= 90 ? 'kritik' : ($ko['kullanimPct'] >= 70 ? 'uyari' : '') ?>" style="width:<?= round($ko['kullanimPct'], 1) ?>%"></div>
              </div>
              <div class="pf-mini muted">Kullanılabilir: <strong><?= e(pf_num($ko['kullanilabilir'])) ?> <?= e($bSem) ?></strong> / <?= e(pf_num($ko['limit'])) ?> limit</div>
            <?php endif; ?>
          <?php else: ?>
            <div class="bt-hesap-bakiye <?= $bak < 0 ? 'neg' : '' ?>"><?= e(pf_num($bak)) ?> <?= e($bSem) ?></div>
            <?php if ((int) $h['para_birimi_id'] !== $anaId): ?>
              <div class="pf-mini muted">≈ <?= e(pf_num($bak * $kur)) ?> <?= e($anaSembol) ?></div>
            <?php endif; ?>
          <?php endif; ?>

          <div class="bt-hesap-alt">
            <span class="pf-mini muted"><?= (int) ($hareketSayilari[$hid] ?? 0) ?> hareket<?php
              if (!$kartMi) echo ' · açılış ' . e(pf_num((float) $h['acilis_bakiye']));
              elseif ($ko && $ko['kesimTarihi']) echo ' · kesim ' . e(date('d.m.Y', strtotime($ko['kesimTarihi'])));
            ?></span>
            <span class="pf-actions">
              <?php if ($kartMi): ?>
                <button type="button" class="pf-mini-btn vurgu" data-ekstre-ode
                  data-id="<?= $hid ?>" data-ad="<?= e($h['ad']) ?>"
                  data-donem="<?= e($ko ? (string) round($ko['donemBorcu'], 2) : '0') ?>"
                  data-toplam="<?= e($ko ? (string) round($ko['toplamBorc'], 2) : '0') ?>"
                  data-asgari="<?= e($ko ? (string) round($ko['asgari'], 2) : '0') ?>"
                  data-birim="<?= (int) $h['para_birimi_id'] ?>">₺ Ekstre Öde</button>
                <button type="button" class="pf-mini-btn" data-hareket-yeni="gider" data-hesap="<?= $hid ?>">+ Harcama</button>
              <?php else: ?>
                <button type="button" class="pf-mini-btn" data-hareket-yeni="gider" data-hesap="<?= $hid ?>">− Gider</button>
                <button type="button" class="pf-mini-btn" data-hareket-yeni="gelir" data-hesap="<?= $hid ?>">+ Gelir</button>
              <?php endif; ?>
              <button type="button" class="pf-mini-btn" data-hesap-duzenle
                data-id="<?= $hid ?>" data-ad="<?= e($h['ad']) ?>" data-tip="<?= e($h['tip']) ?>"
                data-birim="<?= (int) $h['para_birimi_id'] ?>" data-acilis="<?= e($kartMi ? abs((float) $h['acilis_bakiye']) : $h['acilis_bakiye']) ?>"
                data-renk="<?= e($h['renk'] ?? '') ?>" data-sira="<?= (int) $h['sira'] ?>" data-notlar="<?= e($h['notlar'] ?? '') ?>"
                data-limit="<?= e($h['kredi_limiti'] ?? '') ?>" data-kesim="<?= e($h['kesim_gunu'] ?? '') ?>"
                data-sonodeme="<?= e($h['son_odeme_gunu'] ?? '') ?>" data-asgarioran="<?= e($h['asgari_oran'] ?? '20') ?>">Düzenle</button>
              <form method="POST" action="butce" class="pf-inline" data-confirm="'<?= e($h['ad']) ?>' hesabı ve TÜM hareketleri silinecek. Bu hesaptan diğer hesaplara yapılmış transferler, karşı hesabın geçmişinden de düşer. Emin misiniz?">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="hesap_sil">
                <input type="hidden" name="hesap_id" value="<?= $hid ?>">
                <button type="submit" class="pf-mini-btn danger">Sil</button>
              </form>
            </span>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="pf-note">İpucu: Takibe başlarken her hesabın <strong>açılış bakiyesine</strong> o günkü gerçek bakiyeyi yazın; sonrasında sadece gelir/gider/transfer girmeniz yeterli. Farklı para birimli hesaplar da (örn. dolar hesabı) desteklenir — kurunu Portföy &gt; Fiyatlar'dan güncel tutun.</div>
    </div>

    <!-- ===================== HAREKETLER ===================== -->
    <div data-tab-panel="hareketler" class="<?= $aktifTab === 'hareketler' ? 'active' : '' ?>">
      <div class="pf-toolbar">
        <div class="section-head" style="margin:0;">
          <h3>Gelir / Gider / Transfer Hareketleri</h3>
          <div class="desc">Tüm para hareketleriniz. Harcamalarınızı yazın, kategorilere göre kontrol edin.</div>
        </div>
        <div class="bt-toolbar-btns">
          <button type="button" class="btn bt-btn-gider pf-btn-fit" data-hareket-yeni="gider">− Gider Ekle</button>
          <button type="button" class="btn bt-btn-gelir pf-btn-fit" data-hareket-yeni="gelir">+ Gelir Ekle</button>
          <button type="button" class="btn btn-secondary pf-btn-fit" data-hareket-yeni="transfer">⇄ Transfer</button>
        </div>
      </div>

      <form method="GET" action="butce" class="pf-filter" id="hareket-filtre">
        <input type="hidden" name="tab" value="hareketler">
        <select name="f_hesap" class="pf-select bt-oto-filtre" aria-label="Hesap filtresi">
          <option value="0">Tüm hesaplar</option>
          <?php foreach ($hesaplar as $hid => $h): ?>
          <option value="<?= $hid ?>" <?= $fHesap === $hid ? 'selected' : '' ?>><?= e($h['ad']) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="f_tip" class="pf-select bt-oto-filtre" aria-label="Tip filtresi">
          <option value="">Tüm tipler</option>
          <?php foreach ($tipEtiket as $tk => $tl): ?>
          <option value="<?= $tk ?>" <?= $fTip === $tk ? 'selected' : '' ?>><?= e($tl) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="f_donem" class="pf-select bt-oto-filtre" aria-label="Dönem filtresi">
          <?php foreach ($donemSecenekler as $dk => $dl): ?>
          <option value="<?= $dk ?>" <?= $fDonemKey === $dk ? 'selected' : '' ?>><?= e($dl) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="pf-mini muted" style="margin-left:auto;"><?= count($hareketler) ?> kayıt<?= count($hareketler) === 500 ? ' (son 500)' : '' ?></span>
      </form>

      <?php if (empty($hareketler)): ?>
        <div class="empty-state" style="padding:30px;">Bu filtrelerle kayıt bulunamadı. "− Gider Ekle" ile ilk harcamanızı yazın.</div>
      <?php else: ?>
      <div class="bt-hareket-liste">
        <?php $oncekiTarih = null; foreach ($hareketler as $h):
          $hesap = $hesaplar[(int) $h['hesap_id']] ?? null;
          $kat = $h['kategori_id'] ? ($kategoriler[(int) $h['kategori_id']] ?? null) : null;
          $karsi = $h['karsi_hesap_id'] ? ($hesaplar[(int) $h['karsi_hesap_id']] ?? null) : null;
          $bKod = $hesap ? ($birimler[(int) $hesap['para_birimi_id']]['sembol'] ?: $birimler[(int) $hesap['para_birimi_id']]['kod']) : '';
          if ($h['tip'] === 'transfer') {
            $ikon = '⇄'; $renk = '#2F6FED';
            $baslik = 'Transfer → ' . ($karsi ? $karsi['ad'] : 'silinmiş hesap');
          } else {
            $ikon = $kat['ikon'] ?? ($h['tip'] === 'gider' ? '💸' : '💰');
            $renk = $kat['renk'] ?? '#64748B';
            $baslik = $kat['ad'] ?? '—';
          }
          if ($h['tarih'] !== $oncekiTarih): $oncekiTarih = $h['tarih']; ?>
          <div class="bt-tarih-ayrac"><?= e(date('d.m.Y', strtotime($h['tarih']))) ?></div>
        <?php endif; ?>
        <div class="bt-hareket">
          <span class="bt-h-ikon" style="--c: <?= e($renk) ?>"><?= e($ikon) ?></span>
          <div class="bt-h-orta">
            <?php $hYatirim = bt_katYatirimMi($kat); $hDuzeltme = bt_katDuzeltmeMi($kat); ?>
            <div class="bt-h-baslik"><?= e($baslik) ?><?php
              if ($hDuzeltme): ?><span class="bt-duzeltme-rozet">düzeltme</span><?php endif;
              if ($hYatirim): ?><span class="bt-yatirim-rozet"><?= bt_katYatirimGeriMi($kat) ? 'yatırım bozumu' : 'yatırım' ?></span><?php endif;
              if (!empty($h['taksit_adet']) && (int) $h['taksit_adet'] > 1): ?>
                <span class="bt-taksit-rozet"><?= (int) $h['taksit_no'] ?>/<?= (int) $h['taksit_adet'] ?> taksit</span>
              <?php elseif (!empty($h['ekstre_odeme'])): ?>
                <span class="bt-taksit-rozet odeme">ekstre ödemesi</span>
              <?php endif; ?>
            </div>
            <div class="bt-h-alt"><?= e($hesap['ad'] ?? 'silinmiş hesap') ?><?= $h['aciklama'] ? ' · ' . e($h['aciklama']) : '' ?><?php
              if ($h['tip'] === 'transfer' && $h['karsi_tutar'] !== null && $karsi):
                $kSem = $birimler[(int) $karsi['para_birimi_id']]['sembol'] ?: ($birimler[(int) $karsi['para_birimi_id']]['kod'] ?? '');
                echo ' · karşı: ' . e(pf_num((float) $h['karsi_tutar'])) . ' ' . e($kSem);
              endif; ?></div>
          </div>
          <div class="bt-h-sag">
            <div class="bt-h-tutar <?= $hDuzeltme ? 'duz' : ($hYatirim ? 'yat' : ($h['tip'] === 'gider' ? 'neg' : ($h['tip'] === 'gelir' ? 'pos' : ''))) ?>">
              <?= $h['tip'] === 'gider' ? '−' : ($h['tip'] === 'gelir' ? '+' : '') ?><?= e(pf_num((float) $h['tutar'])) ?> <?= e($bKod) ?>
            </div>
            <div class="bt-h-btnlar">
              <button type="button" class="pf-mini-btn" data-hareket-duzenle
                data-id="<?= (int) $h['id'] ?>" data-hesap="<?= (int) $h['hesap_id'] ?>" data-tip="<?= e($h['tip']) ?>"
                data-kategori="<?= (int) ($h['kategori_id'] ?? 0) ?>" data-tutar="<?= e($h['tutar']) ?>"
                data-karsi="<?= (int) ($h['karsi_hesap_id'] ?? 0) ?>" data-karsitutar="<?= e($h['karsi_tutar'] ?? '') ?>"
                data-tarih="<?= e($h['tarih']) ?>" data-aciklama="<?= e($h['aciklama'] ?? '') ?>">Düzenle</button>
              <form method="POST" action="butce" class="pf-inline" data-confirm="Bu hareket silinecek. Emin misiniz?">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="hareket_sil">
                <input type="hidden" name="hareket_id" value="<?= (int) $h['id'] ?>">
                <button type="submit" class="pf-mini-btn danger">Sil</button>
              </form>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- ===================== ANALİZ ===================== -->
    <div data-tab-panel="analiz" class="<?= $aktifTab === 'analiz' ? 'active' : '' ?>">

      <div class="pf-toolbar">
        <div class="section-head" style="margin:0;">
          <h3>Gelir / Gider Analizi — <?= e($donem['etiket']) ?></h3>
          <div class="desc">Kategori bazlı dağılım ve aylık seyir. Tutarlar güncel kurlarla <?= e($anaKod) ?> cinsine çevrilir; transferler dahil edilmez.</div>
        </div>
        <form method="GET" action="butce" class="pf-inline">
          <input type="hidden" name="tab" value="analiz">
          <select name="donem" class="pf-select bt-oto-filtre" aria-label="Dönem">
            <?php foreach ($donemSecenekler as $dk => $dl): ?>
            <option value="<?= $dk ?>" <?= $donemKey === $dk ? 'selected' : '' ?>><?= e($dl) ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <div class="cards<?= $yatirimKatVar ? ' pf-cards4' : '' ?>" style="margin-top:6px;">
        <div class="card">
          <div class="l">Gelir (<?= e($donem['etiket']) ?>)</div>
          <div class="v ok">+<?= e(pf_num($donemOzet['gelir'])) ?> <?= e($anaSembol) ?></div>
          <?php if ($yatirimGeriTutar > 0): ?><div class="pf-mini muted">yatırım bozumu hariç (<?= e(pf_num($yatirimGeriTutar)) ?>) — gerçek kazanç</div><?php endif; ?>
          <?php if ($duzeltmeVarMi): ?><div class="pf-mini muted">düzeltme kayıtları hariç</div><?php endif; ?>
        </div>
        <div class="card">
          <div class="l">Gider (<?= e($donem['etiket']) ?>)</div>
          <div class="v bad">−<?= e(pf_num($donemOzet['gider'])) ?> <?= e($anaSembol) ?></div>
          <?php if ($yatirimKatVar): ?><div class="pf-mini muted">yatırım hariç, gerçek harcama</div><?php endif; ?>
        </div>
        <?php if ($yatirimKatVar): ?>
        <div class="card bt-kart-yatirim">
          <div class="l">Yatırım (<?= e($donem['etiket']) ?>)</div>
          <div class="v yat">→<?= e(pf_num($yatirimTutar)) ?> <?= e($anaSembol) ?></div>
          <div class="pf-mini muted">harcama değil, portföye aktarım</div>
          <?php if ($yatirimGeriTutar > 0): ?>
          <div class="pf-mini muted">← <?= e(pf_num($yatirimGeriTutar)) ?> geri döndü · net
            <span class="mono"><?= $yatirimNetTutar >= 0 ? '→' : '←' ?><?= e(pf_num(abs($yatirimNetTutar))) ?></span></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="card">
          <div class="l">Net (gelir − gider)</div>
          <div class="v <?= $net >= 0 ? 'ok' : 'bad' ?>"><?= $net >= 0 ? '+' : '' ?><?= e(pf_num($net)) ?> <?= e($anaSembol) ?></div>
          <?php if ($yatirimKatVar && $yatirimHareketVar): ?>
          <div class="pf-mini muted"><?= $yatirimGeriTutar > 0 ? 'net yatırım akışı düşülünce:' : 'yatırım da düşülünce:' ?> <span class="mono <?= $netNakit >= 0 ? 'pos' : 'neg' ?>"><?= $netNakit >= 0 ? '+' : '' ?><?= e(pf_num($netNakit)) ?></span></div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($duzeltmeVarMi): ?>
      <div class="bt-duzeltme-serit">
        <span class="ikon">⚖️</span>
        <span>
          Bu dönemde <strong><?= e(pf_num($duzeltmeGelir + $duzeltmeGider)) ?> <?= e($anaSembol) ?></strong> tutarında
          düzeltme/eşitleme kaydı var (net <strong class="<?= $duzeltmeNet >= 0 ? 'pos' : 'neg' ?>"><?= $duzeltmeNet >= 0 ? '+' : '−' ?><?= e(pf_num(abs($duzeltmeNet))) ?></strong>).
          Bu kayıtlar hesap bakiyenizi gerçek tutara eşitler; <strong>gelir ya da gider sayılmazlar</strong> —
          yukarıdaki toplamlara, kategori dağılımlarına ve aylık seyre dahil edilmemişlerdir.
        </span>
      </div>
      <?php endif; ?>

      <?php if ($yatirimKatVar && $yatirimHareketVar): ?>
      <div class="bt-yatirim-serit">
        <span class="ikon">📈</span>
        <span>
          <?php if ($yatirimTutar > 0): ?>
          Bu dönem <strong><?= e(pf_num($yatirimTutar)) ?> <?= e($anaSembol) ?></strong> yatırıma ayrıldı.
          <?php endif; ?>
          <?php if ($yatirimGeriTutar > 0): ?>
          <strong><?= e(pf_num($yatirimGeriTutar)) ?> <?= e($anaSembol) ?></strong> da bozdurulup hesaba geri döndü.
          <?php endif; ?>
          Bu hareketler paranın <strong>yer değiştirmesidir</strong>: yatırıma giden tutar harcama, geri dönen anapara ise
          <strong>gelir değildir</strong> — gelir/gider toplamlarına, dağılımlarına ve aylık gelir-gider çubuklarına girmezler.
          <?php if ($yatirimGeriTutar > 0): ?>
          Aynı fonu ay içinde birkaç kez alıp bozdursanız bile geliriniz şişmez.
          <?php endif; ?>
          <?= ($yatirimTutar > 0 && $donemOzet['gelir'] > 0) ? 'Gerçek gelirinizin %' . e(pf_num($yatirimTutar / $donemOzet['gelir'] * 100, 1)) . '\'ini yatırıma ayırdınız.' : '' ?>
        </span>
      </div>
      <?php endif; ?>

      <div class="pf-grid2">
        <?php if (!empty($giderChart['labels'])): ?>
        <div class="pf-panel">
          <h3>Gider Dağılımı</h3>
          <div class="desc">Hangi kategoriye ne kadar harcadınız<?= $yatirimKatVar ? ' (yatırım kategorileri bu dağılımda yer almaz)' : '' ?></div>
          <div class="pf-chart-box"><canvas id="ch-bt-gider"></canvas></div>
        </div>
        <?php endif; ?>
        <?php if (!empty($gelirChart['labels'])): ?>
        <div class="pf-panel">
          <h3>Gelir Dağılımı</h3>
          <div class="desc">Gelirlerinizin kaynakları</div>
          <div class="pf-chart-box"><canvas id="ch-bt-gelir"></canvas></div>
        </div>
        <?php endif; ?>
      </div>

      <?php if (!empty($yatirimDagilim) || !empty($yatirimGeriDagilim)): ?>
      <div class="pf-grid2">
        <?php if (!empty($yatirimChart['labels'])): ?>
        <div class="pf-panel">
          <h3>Yatırım Dağılımı</h3>
          <div class="desc">Yatırıma ayırdığınız paranın kategori kırılımı — gider sayılmaz</div>
          <div class="pf-chart-box"><canvas id="ch-bt-yatirim"></canvas></div>
        </div>
        <?php endif; ?>
        <div class="pf-panel">
          <h3>Yatırım Akışı</h3>
          <div class="desc">Portföye giden ve bozdurulup hesaba dönen tutarlar — ikisi de gelir/gider sayılmaz</div>
          <div class="log-table-wrap" style="margin-top:8px;">
            <table class="log-table pf-table">
              <thead><tr><th>Kategori</th><th>Yön</th><th class="r">Tutar (<?= e($anaKod) ?>)</th><th class="r">İşlem</th></tr></thead>
              <tbody>
                <?php foreach ($yatirimDagilim as $kid => $d): $k = $kategoriler[$kid] ?? null; if (!$k) continue; ?>
                <tr>
                  <td><span class="bt-h-ikon sm" style="--c: <?= e($k['renk']) ?>"><?= e($k['ikon'] ?? '•') ?></span> <?= e($k['ad']) ?></td>
                  <td><span class="bt-yatirim-rozet">→ giden</span></td>
                  <td class="r"><?= e(pf_num($d['toplam'])) ?></td>
                  <td class="r"><?= (int) $d['adet'] ?></td>
                </tr>
                <?php endforeach; ?>
                <?php foreach ($yatirimGeriDagilim as $kid => $d): $k = $kategoriler[$kid] ?? null; if (!$k) continue; ?>
                <tr>
                  <td><span class="bt-h-ikon sm" style="--c: <?= e($k['renk']) ?>"><?= e($k['ikon'] ?? '•') ?></span> <?= e($k['ad']) ?></td>
                  <td><span class="bt-yatirim-rozet">← dönen</span></td>
                  <td class="r"><?= e(pf_num($d['toplam'])) ?></td>
                  <td class="r"><?= (int) $d['adet'] ?></td>
                </tr>
                <?php endforeach; ?>
                <tr>
                  <td colspan="2"><strong>Net akış</strong> <span class="pf-mini muted"><?= $yatirimNetTutar >= 0 ? '(portföye net giden)' : '(portföyden net çıkan)' ?></span></td>
                  <td class="r"><strong><?= e(pf_num(abs($yatirimNetTutar))) ?></strong></td>
                  <td></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <?php if (!empty($duzeltmeDagilim)): ?>
      <div class="section-head">
        <h3>Düzeltme / Eşitleme Kayıtları</h3>
        <div class="desc">Kasa veya hesap farkını gerçek tutara eşitlemek için girilen kayıtlar. Bakiyeye yansırlar ama gelir/gider analizlerine girmezler.</div>
      </div>
      <div class="log-table-wrap">
        <table class="log-table pf-table">
          <thead><tr><th>Kategori</th><th class="r">Eksik çıkan (gelir)</th><th class="r">Fazla çıkan (gider)</th><th class="r">Net etki</th><th class="r">İşlem</th></tr></thead>
          <tbody>
            <?php foreach ($duzeltmeDagilim as $kid => $d): $k = $kategoriler[$kid] ?? null; if (!$k) continue;
              $dNet = (float) ($d['gelir'] ?? 0) - (float) ($d['gider'] ?? 0); ?>
            <tr>
              <td><span class="bt-h-ikon sm" style="--c: <?= e($k['renk']) ?>"><?= e($k['ikon'] ?? '•') ?></span> <?= e($k['ad']) ?> <span class="bt-duzeltme-rozet">düzeltme</span></td>
              <td class="r"><?= ($d['gelir'] ?? 0) > 0 ? '+' . e(pf_num((float) $d['gelir'])) : '—' ?></td>
              <td class="r"><?= ($d['gider'] ?? 0) > 0 ? '−' . e(pf_num((float) $d['gider'])) : '—' ?></td>
              <td class="r"><strong class="<?= $dNet >= 0 ? 'pos' : 'neg' ?>"><?= $dNet >= 0 ? '+' : '−' ?><?= e(pf_num(abs($dNet))) ?></strong></td>
              <td class="r"><?= (int) $d['adet'] ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <?php if (!empty($giderDagilim)): ?>
      <div class="section-head">
        <h3>Kategori Detayı (Gider)</h3>
        <div class="desc">Payı en yüksekten düşüğe<?= $yatirimKatVar ? ' — yatırım kategorileri bu tabloda yer almaz' : '' ?></div>
      </div>
      <div class="log-table-wrap">
        <table class="log-table pf-table">
          <thead><tr><th>Kategori</th><th class="r">Tutar (<?= e($anaKod) ?>)</th><th class="r">Pay</th><th class="r">İşlem</th><th class="bt-pay-col"></th></tr></thead>
          <tbody>
            <?php foreach ($giderDagilim as $kid => $d): $k = $kategoriler[$kid] ?? null; if (!$k) continue;
              $pay = $donemOzet['gider'] > 0 ? $d['toplam'] / $donemOzet['gider'] * 100 : 0; ?>
            <tr>
              <td><span class="bt-h-ikon sm" style="--c: <?= e($k['renk']) ?>"><?= e($k['ikon'] ?? '•') ?></span> <?= e($k['ad']) ?></td>
              <td class="r"><?= e(pf_num($d['toplam'])) ?></td>
              <td class="r">%<?= e(pf_num($pay, 1)) ?></td>
              <td class="r"><?= (int) $d['adet'] ?></td>
              <td class="bt-pay-col"><div class="bt-pay-bar"><span style="width:<?= min(100, round($pay)) ?>%; background:<?= e($k['renk']) ?>;"></span></div></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <?php if (count($aylikTrend) >= 2): ?>
      <div class="pf-panel" style="margin-top:22px;">
        <h3>Aylık Gelir / Gider<?= $yatirimKatVar ? ' / Yatırım' : '' ?> Seyri</h3>
        <div class="desc">Son 12 ay (transferler hariç)<?= $yatirimKatVar ? ' — yatırım ayrı çubukta, gidere eklenmez' : '' ?></div>
        <div class="pf-chart-box"><canvas id="ch-bt-trend"></canvas></div>
      </div>
      <?php endif; ?>

      <?php if (empty($giderDagilim) && empty($gelirDagilim) && empty($yatirimDagilim) && empty($duzeltmeDagilim)): ?>
        <div class="empty-state" style="padding:30px; margin-top:16px;">Seçili dönemde kayıt yok. Hareketler sekmesinden gelir/gider girmeye başlayın.</div>
      <?php endif; ?>
    </div>

    <!-- ===================== GEÇMİŞ TARİH ===================== -->
    <!--
      "Şu tarihte hesaplarım ne durumdaydı?" — seçilen gün itibarıyla salt
      okunur bir anlık görüntü. Bakiye motoru aynen kullanılır, yalnızca
      "bugün" yerine seçilen tarih verilir; hiçbir kayıt değişmez.
    -->
    <div data-tab-panel="gecmis" class="<?= $aktifTab === 'gecmis' ? 'active' : '' ?>">

      <div class="section-head">
        <h3>Şu Tarihte Param Ne Kadardı?</h3>
        <div class="desc">Bir gün seçin: o gün hangi hesabınızda ne kadar vardı, kart borcunuz neydi, o güne kadar ay içinde ne kazanıp ne harcamıştınız. Yatırımlarınızın o günkü durumu için <a href="portfoy?tab=gecmis&amp;gtarih=<?= e($gTarih) ?>">Portföy &gt; Geçmiş Tarih</a> sekmesine bakın.</div>
      </div>

      <form method="GET" action="butce" class="pf-tarih-form">
        <input type="hidden" name="tab" value="gecmis">
        <div class="f">
          <label for="bt-g-tarih">Tarih</label>
          <input type="date" name="gtarih" id="bt-g-tarih" max="<?= date('Y-m-d') ?>" value="<?= e($gTarih) ?>" required>
        </div>
        <div class="f f-btn">
          <button type="submit" class="btn pf-btn-fit">Göster</button>
        </div>
        <div class="pf-hizli-tarih">
          <?php
            $btHizli = [
              '1 ay önce'  => date('Y-m-d', strtotime('-1 month')),
              '3 ay önce'  => date('Y-m-d', strtotime('-3 months')),
              '6 ay önce'  => date('Y-m-d', strtotime('-6 months')),
              'Yıl başı'   => date('Y-01-01'),
              '1 yıl önce' => date('Y-m-d', strtotime('-1 year')),
            ];
            foreach ($btHizli as $etiket => $t): ?>
            <a href="butce?tab=gecmis&amp;gtarih=<?= e($t) ?>" class="pf-mini-btn<?= $gTarih === $t ? ' vurgu' : '' ?>"><?= e($etiket) ?></a>
          <?php endforeach; ?>
        </div>
      </form>

      <?php if ($gOzet === null): ?>
        <?php /* Sekmeye tıklanınca sayfa yeniden yüklenmediği için veri henüz yok;
                 butce.js bu bloğu görürse adresi otomatik yükler. */ ?>
        <div class="empty-state" style="margin-top:16px;" id="gecmis-bos"
             data-url="butce?tab=gecmis&amp;gtarih=<?= e($gTarih) ?>">Tarihe göre görünüm yükleniyor — yüklenmezse yukarıdan bir tarih seçip "Göster"e basın.</div>
      <?php elseif (empty($hesaplar)): ?>
        <div class="empty-state" style="margin-top:16px;">Henüz hesap eklemediniz.</div>
      <?php else: ?>

      <div class="balance-card" style="margin-top:18px;">
        <div class="l"><?= e(date('d.m.Y', strtotime($gTarih))) ?> · <?= $gOzet['kartVar'] ? 'Net Durum' : 'Hesaplar Toplamı' ?> (<?= e($anaKod) ?>)</div>
        <div class="v mono"><?= e(pf_num($gOzet['toplam'])) ?> <?= e($anaSembol) ?></div>
        <div class="pf-sub">Banka: <span class="mono"><?= e(pf_num($gOzet['banka'])) ?></span> · Nakit: <span class="mono"><?= e(pf_num($gOzet['nakit'])) ?></span></div>
        <?php $btFark = $bakiyeOzet['toplam'] - $gOzet['toplam']; ?>
        <div class="pf-net-satir">
          <span>Bugün <span class="mono"><?= e(pf_num($bakiyeOzet['toplam'])) ?></span> ·
            o günden bu yana
            <strong class="<?= $btFark >= 0 ? 'pos' : 'neg' ?>"><?= $btFark >= 0 ? '+' : '−' ?><?= e(pf_num(abs($btFark))) ?> <?= e($anaSembol) ?></strong>
          </span>
        </div>
      </div>

      <div class="cards" style="margin-top:14px;">
        <div class="card">
          <div class="l">Ay başından o güne gelir</div>
          <div class="v ok">+<?= e(pf_num($gAyOzet['gelir'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">Ay başından o güne gider</div>
          <div class="v bad">−<?= e(pf_num($gAyOzet['gider'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">Kredi kartı borcu</div>
          <div class="v <?= $gOzet['kartBorc'] > 0 ? 'bad' : '' ?>"><?= $gOzet['kartVar'] ? e(pf_num($gOzet['kartBorc'])) . ' ' . e($anaSembol) : '—' ?></div>
        </div>
      </div>

      <div class="section-head">
        <h3>Hesap Bakiyeleri — <?= e(date('d.m.Y', strtotime($gTarih))) ?></h3>
        <div class="desc">Açılış bakiyesi + o güne kadarki gelir − gider ± transferler. Ana birim çevriminde güncel kurlar kullanılır.</div>
      </div>
      <div class="log-table-wrap">
        <table class="log-table pf-table">
          <thead><tr>
            <th>Hesap</th><th>Tür</th><th class="r">O günkü bakiye</th><th class="r">Ana birim (<?= e($anaKod) ?>)</th><th class="r">Bugünkü bakiye</th>
          </tr></thead>
          <tbody>
            <?php foreach ($hesaplar as $ghid => $gh):
              $gbKod = $birimler[(int) $gh['para_birimi_id']]['kod'] ?? '?';
              $gkur  = pf_kur($birimler, $ayarlar, (int) $gh['para_birimi_id']);
              $gbak  = (float) ($gBakiyeler[$ghid] ?? 0);
              $sbak  = (float) ($bakiyeler[$ghid] ?? 0); ?>
            <tr>
              <td><?= e($gh['ad']) ?></td>
              <td><span class="chip" style="--c: <?= e($gh['renk'] ?: '#10192B') ?>"><?= e($gh['tip'] === 'kredi_karti' ? '💳 Kredi Kartı' : ($gh['tip'] === 'nakit' ? '💵 Nakit' : '🏦 Banka')) ?></span></td>
              <td class="r"><span class="mono <?= $gbak < 0 ? 'neg' : '' ?>"><?= e(pf_num($gbak)) ?> <span class="pf-mini muted"><?= e($gbKod) ?></span></span></td>
              <td class="r"><span class="mono"><?= e(pf_num($gbak * $gkur)) ?></span></td>
              <td class="r"><span class="mono muted"><?= e(pf_num($sbak)) ?> <span class="pf-mini"><?= e($gbKod) ?></span></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="section-head">
        <h3>O Gün Yapılan Hareketler</h3>
        <div class="desc"><?= e(date('d.m.Y', strtotime($gTarih))) ?> tarihli gelir, gider ve transfer kayıtları.</div>
      </div>
      <?php if (empty($gHareketler)): ?>
        <div class="empty-state">Bu tarihte kayıtlı hareket yok.</div>
      <?php else: ?>
      <div class="bt-hareket-liste">
        <?php foreach ($gHareketler as $gh):
          $ghesap = $hesaplar[(int) $gh['hesap_id']] ?? null;
          $gkat   = $gh['kategori_id'] ? ($kategoriler[(int) $gh['kategori_id']] ?? null) : null;
          $gbKod  = $ghesap ? ($birimler[(int) $ghesap['para_birimi_id']]['kod'] ?? '?') : '?';
          $grenk  = $gkat['renk'] ?? ($gh['tip'] === 'transfer' ? '#2F6FED' : '#64748B'); ?>
        <div class="bt-hareket">
          <span class="bt-h-ikon" style="--c: <?= e($grenk) ?>"><?= e($gkat['ikon'] ?? ($gh['tip'] === 'transfer' ? '⇄' : '•')) ?></span>
          <div class="bt-h-orta">
            <div class="bt-h-baslik"><?= e($gkat['ad'] ?? ($gh['tip'] === 'transfer' ? 'Transfer' : 'Kategorisiz')) ?><?php
              if (bt_katDuzeltmeMi($gkat)): ?><span class="bt-duzeltme-rozet">düzeltme</span><?php endif;
              if (bt_katYatirimMi($gkat)): ?><span class="bt-yatirim-rozet"><?= bt_katYatirimGeriMi($gkat) ? 'yatırım bozumu' : 'yatırım' ?></span><?php endif; ?></div>
            <div class="bt-h-alt"><?= e($ghesap['ad'] ?? 'silinmiş hesap') ?><?= $gh['aciklama'] ? ' · ' . e($gh['aciklama']) : '' ?></div>
          </div>
          <div class="bt-h-sag">
            <div class="bt-h-tutar <?= bt_katDuzeltmeMi($gkat) ? 'duz' : (bt_katYatirimMi($gkat) ? 'yat' : ($gh['tip'] === 'gelir' ? 'pos' : ($gh['tip'] === 'gider' ? 'neg' : ''))) ?>">
              <?= $gh['tip'] === 'gelir' ? '+' : ($gh['tip'] === 'gider' ? '−' : '') ?><?= e(pf_num((float) $gh['tutar'])) ?> <?= e($gbKod) ?>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="pf-note">Bu ekran hiçbir kaydı değiştirmez; yalnızca seçtiğiniz güne kadar girilmiş hareketleri toplayarak o günkü bakiyeyi yeniden hesaplar. Sonradan girdiğiniz geçmiş tarihli kayıtlar da bu tabloya yansır.</div>

      <?php endif; ?>
    </div>

    <!-- ===================== KATEGORİLER ===================== -->
    <div data-tab-panel="kategoriler" class="<?= $aktifTab === 'kategoriler' ? 'active' : '' ?>">
      <div class="pf-toolbar">
        <div class="section-head" style="margin:0;">
          <h3>Harcama &amp; Gelir Kategorileri</h3>
          <div class="desc">Kategoriler size özeldir; ekleyip düzenleyebilirsiniz. İçinde kayıt olan kategori silinemez.</div>
        </div>
        <button type="button" class="btn pf-btn-fit" data-modal-open="modal-kat" id="btn-yeni-kat">+ Yeni Kategori</button>
      </div>

      <?php
        /* Üç grup: normal giderler, YATIRIM kategorileri ve gelirler.
           Yatırım kategorileri veritabanında yine 'gider' tipindedir; ayrımı
           `yatirim` bayrağı yapar (analizlerde gider sayılmazlar). */
        $katGruplar = [
          'gider'    => ['Gider Kategorileri', 'Gerçek harcamalar — analizlerde gider olarak sayılır.'],
          'yatirim'  => ['Yatırım Kategorileri', 'Para hesabınızdan çıkar ama HARCAMA sayılmaz; analizlerde gider yerine ayrı bir "Yatırım" kalemi olarak görünür.'],
          'gelir'    => ['Gelir Kategorileri', 'Hesabınıza giren tutarlar.'],
          'yatirimGeri' => ['Yatırım Bozumu Kategorileri', 'Bozdurduğunuz fon/altın/hisse anaparasının hesaba dönüşü. Hesabınıza girer ama GELİR sayılmaz — böylece aynı ay yatırım yapıp bozdurmak gelirinizi şişirmez.'],
          'duzeltme' => ['Düzeltme / Eşitleme Kategorileri', 'Kasada veya hesapta açık ya da fazla çıktığında bakiyeyi GERÇEK tutara eşitlemek içindir. Eksik çıktıysa bu kategoriden gelir, fazla çıktıysa gider eklersiniz. Bakiyeye tam yansır ama analizlerde ne gelir ne gider sayılır.'],
        ];
        if (!bt_yatirimSutunuVar($pdo)) {
            $katGruplar['yatirim'][1] .= ' Bu özellik için veritabanı güncellemesi gerekiyor: sql/guncelleme_yatirim_kategori.sql dosyasını phpMyAdmin üzerinden bir kez çalıştırın (hiçbir veriyi silmez).';
            $katGruplar['yatirimGeri'][1] .= ' (Aynı SQL dosyası bu özelliği de açar.)';
        } elseif (!$yatirimKatVar) {
            $katGruplar['yatirim'][1] .= ' Henüz yatırım kategoriniz yok: bir gider kategorisini "Düzenle" ile açıp "Bu bir yatırım kategorisidir" kutusunu işaretlemeniz yeterli — geçmiş kayıtları da anında yatırım olarak sayılmaya başlar.';
        }
        $yatirimGeriKatVar = false;
        foreach ($kategoriler as $kk) { if (bt_katYatirimGeriMi($kk)) { $yatirimGeriKatVar = true; break; } }
        if (bt_yatirimSutunuVar($pdo) && !$yatirimGeriKatVar) {
            $katGruplar['yatirimGeri'][1] .= ' Henüz yatırım bozumu kategoriniz yok: "+ Yeni Kategori" ile gelir tipinde bir kategori açıp "yatırım" kutusunu işaretleyin (ya da bozdurma gelirlerini yazdığınız kategoriyi "Düzenle" ile işaretleyin; geçmiş kayıtlar da anında düzelir).';
        }
        if (!bt_duzeltmeSutunuVar($pdo)) {
            $katGruplar['duzeltme'][1] .= ' Bu özellik için veritabanı güncellemesi gerekiyor: sql/guncelleme_duzeltme_kategori.sql dosyasını phpMyAdmin üzerinden bir kez çalıştırın (hiçbir veriyi silmez).';
        } elseif (!$duzeltmeKatVar) {
            $katGruplar['duzeltme'][1] .= ' Henüz düzeltme kategoriniz yok: "+ Yeni Kategori" ile örneğin "Kasa Düzeltme" adında bir kategori açıp "Bu bir düzeltme / eşitleme kategorisidir" kutusunu işaretleyin.';
        }
      ?>
      <?php foreach ($katGruplar as $ktip => [$kbaslik, $kaciklama]): ?>
      <div class="section-head" style="margin-top:20px;">
        <h3><?= e($kbaslik) ?></h3>
        <div class="desc"><?= e($kaciklama) ?></div>
      </div>
      <div class="bt-kat-grid">
        <?php
          $grupBos = true;
          foreach ($kategoriler as $kid => $k):
            $kYatirim  = bt_katYatirimMi($k);
            $kDuzeltme = bt_katDuzeltmeMi($k);
            if ($ktip === 'duzeltme')     { if (!$kDuzeltme) continue; }
            elseif ($ktip === 'yatirim')  { if (!$kYatirim || $kDuzeltme || $k['tip'] !== 'gider') continue; }
            elseif ($ktip === 'yatirimGeri') { if (!$kYatirim || $kDuzeltme || $k['tip'] !== 'gelir') continue; }
            elseif ($k['tip'] !== $ktip || $kYatirim || $kDuzeltme) continue;
            $grupBos = false;
        ?>
        <div class="bt-kat-kart<?= $kYatirim ? ' yatirim' : '' ?><?= $kDuzeltme ? ' duzeltme' : '' ?>">
          <span class="bt-h-ikon" style="--c: <?= e($k['renk']) ?>"><?= e($k['ikon'] ?? '•') ?></span>
          <div class="bt-kat-orta">
            <div class="bt-h-baslik"><?= e($k['ad']) ?><?= $kYatirim ? ' <span class="bt-yatirim-rozet">' . ($k['tip'] === 'gelir' ? 'yatırım bozumu' : 'yatırım') . '</span>' : '' ?><?= $kDuzeltme ? ' <span class="bt-duzeltme-rozet">düzeltme</span>' : '' ?></div>
            <div class="pf-mini muted"><?= (int) ($katKullanim[$kid] ?? 0) ?> kayıt<?= $kDuzeltme ? ' · ' . e($k['tip'] === 'gelir' ? 'gelir tipi' : 'gider tipi') : '' ?></div>
          </div>
          <span class="pf-actions">
            <button type="button" class="pf-mini-btn" data-kat-duzenle
              data-id="<?= $kid ?>" data-ad="<?= e($k['ad']) ?>" data-tip="<?= e($k['tip']) ?>"
              data-yatirim="<?= $kYatirim ? 1 : 0 ?>" data-duzeltme="<?= $kDuzeltme ? 1 : 0 ?>"
              data-ikon="<?= e($k['ikon'] ?? '') ?>" data-renk="<?= e($k['renk']) ?>" data-sira="<?= (int) $k['sira'] ?>">Düzenle</button>
            <?php if (empty($katKullanim[$kid])): ?>
            <form method="POST" action="butce" class="pf-inline" data-confirm="'<?= e($k['ad']) ?>' kategorisi silinecek. Emin misiniz?">
              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
              <input type="hidden" name="action" value="kat_sil">
              <input type="hidden" name="kategori_id" value="<?= $kid ?>">
              <button type="submit" class="pf-mini-btn danger">Sil</button>
            </form>
            <?php endif; ?>
          </span>
        </div>
        <?php endforeach; ?>
        <?php if ($grupBos): ?>
        <div class="pf-mini muted" style="padding:6px 2px;">Bu grupta kategori yok.</div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>

  </main>
</div>

<!-- ===================== MODAL: HESAP ===================== -->
<div class="pf-modal" id="modal-hesap">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-hesap-baslik">Yeni Hesap</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="butce" id="form-hesap">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="hesap_ekle" id="hesap-action">
      <input type="hidden" name="hesap_id" value="" id="hesap-id">
      <div class="field">
        <label for="hesap-ad">Hesap adı</label>
        <input type="text" name="ad" id="hesap-ad" maxlength="80" placeholder="örn. Garanti Bankası, Ziraat Vadesiz, Cüzdan" required>
      </div>
      <div class="field">
        <label>Hesap tipi</label>
        <div class="pf-radio-row">
          <label class="pf-radio"><input type="radio" name="tip" value="banka" checked> 🏦 Banka</label>
          <label class="pf-radio"><input type="radio" name="tip" value="nakit"> 💵 Nakit</label>
          <label class="pf-radio"><input type="radio" name="tip" value="kredi_karti"> 💳 Kredi Kartı</label>
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="hesap-birim">Para birimi</label>
          <select name="para_birimi_id" id="hesap-birim" class="pf-select">
            <?php foreach ($birimler as $bid => $b): ?>
            <option value="<?= $bid ?>" <?= $bid === $anaId ? 'selected' : '' ?>><?= e($b['kod'] . ' — ' . $b['ad']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="hesap-acilis"><span id="hesap-acilis-etiket">Açılış bakiyesi</span></label>
          <input type="text" inputmode="decimal" name="acilis_bakiye" id="hesap-acilis" placeholder="örn. 12.500,00" autocomplete="off">
        </div>
      </div>

      <!-- Kredi kartına özel alanlar (tip = kredi_karti seçilince görünür) -->
      <div id="kart-alanlari" hidden>
        <div class="pf-note" style="margin-top:0;">
          Kredi kartı bir <strong>borç hesabı</strong>dır: harcadıkça borç artar, ekstre ödedikçe azalır.
          <strong>Açılış bakiyesine</strong> takibe başlarken kartta duran mevcut borcunuzu <em>pozitif</em> yazın (örn. 4.500).
        </div>
        <div class="pf-3col">
          <div class="field">
            <label for="hesap-limit">Kart limiti <span class="pf-mini muted">(opsiyonel)</span></label>
            <input type="text" inputmode="decimal" name="kredi_limiti" id="hesap-limit" placeholder="örn. 50.000" autocomplete="off">
          </div>
          <div class="field">
            <label for="hesap-kesim">Hesap kesim günü</label>
            <input type="number" name="kesim_gunu" id="hesap-kesim" min="1" max="28" placeholder="1-28">
          </div>
          <div class="field">
            <label for="hesap-sonodeme">Son ödeme günü</label>
            <input type="number" name="son_odeme_gunu" id="hesap-sonodeme" min="1" max="28" placeholder="1-28">
          </div>
        </div>
        <div class="field">
          <label for="hesap-asgarioran">Asgari ödeme oranı (%)</label>
          <input type="text" inputmode="decimal" name="asgari_oran" id="hesap-asgarioran" placeholder="20" autocomplete="off">
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="hesap-renk">Renk (boş = otomatik)</label>
          <input type="text" name="renk" id="hesap-renk" maxlength="7" placeholder="#10192B">
        </div>
        <div class="field">
          <label for="hesap-sira">Sıra</label>
          <input type="number" name="sira" id="hesap-sira" min="0" max="999" value="0">
        </div>
      </div>
      <div class="field">
        <label for="hesap-notlar">Not (opsiyonel)</label>
        <input type="text" name="notlar" id="hesap-notlar" maxlength="255">
      </div>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn">Kaydet</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== MODAL: HAREKET ===================== -->
<div class="pf-modal" id="modal-hareket">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-hareket-baslik">Yeni Hareket</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="butce" id="form-hareket">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="hareket_ekle" id="hareket-action">
      <input type="hidden" name="hareket_id" value="" id="hareket-id">
      <div class="field">
        <label>İşlem tipi</label>
        <div class="pf-radio-row">
          <label class="pf-radio"><input type="radio" name="tip" value="gider" checked> − Gider</label>
          <label class="pf-radio"><input type="radio" name="tip" value="gelir"> + Gelir</label>
          <label class="pf-radio"><input type="radio" name="tip" value="transfer"> ⇄ Transfer</label>
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="hareket-hesap" id="hareket-hesap-etiket">Hesap</label>
          <select name="hesap_id" id="hareket-hesap" class="pf-select" <?= empty($hesaplar) ? 'disabled' : '' ?>>
            <?php foreach ($hesaplar as $hid => $h): ?>
            <option value="<?= $hid ?>"><?= e($h['ad']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="hareket-tutar">Tutar <span class="pf-mini muted" id="hareket-tutar-birim"></span></label>
          <input type="text" inputmode="decimal" name="tutar" id="hareket-tutar" placeholder="örn. 450,75" autocomplete="off" required>
        </div>
      </div>
      <div class="field" id="alan-kategori">
        <label for="hareket-kategori">Kategori</label>
        <select name="kategori_id" id="hareket-kategori" class="pf-select"></select>
      </div>
      <div class="pf-2col" id="alan-transfer" hidden>
        <div class="field">
          <label for="hareket-karsi">Hedef hesap</label>
          <select name="karsi_hesap_id" id="hareket-karsi" class="pf-select">
            <?php foreach ($hesaplar as $hid => $h): ?>
            <option value="<?= $hid ?>"><?= e($h['ad']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" id="alan-karsi-tutar" hidden>
          <label for="hareket-karsitutar">Hedefe geçen tutar <span class="pf-mini muted" id="hareket-karsi-birim"></span></label>
          <input type="text" inputmode="decimal" name="karsi_tutar" id="hareket-karsitutar" placeholder="farklı birim için" autocomplete="off">
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="hareket-tarih">Tarih</label>
          <input type="date" name="tarih" id="hareket-tarih" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="field">
          <label for="hareket-aciklama">Açıklama (opsiyonel)</label>
          <input type="text" name="aciklama" id="hareket-aciklama" maxlength="255" placeholder="örn. haftalık market">
        </div>
      </div>

      <!-- Taksit (yalnızca kredi kartı + gider seçiliyken görünür) -->
      <div id="alan-taksit" hidden>
        <div class="field">
          <label for="hareket-taksit">Taksit sayısı</label>
          <select name="taksit_adet" id="hareket-taksit" class="pf-select">
            <option value="1">Tek çekim</option>
            <?php foreach ([2,3,4,5,6,7,8,9,10,11,12,15,18,24,36] as $t): ?>
            <option value="<?= $t ?>"><?= $t ?> taksit</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="pf-preview" id="taksit-onizleme" hidden></div>
      </div>

      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn" <?= empty($hesaplar) ? 'disabled' : '' ?>>Kaydet</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== MODAL: KATEGORİ ===================== -->
<div class="pf-modal" id="modal-kat">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-kat-baslik">Yeni Kategori</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="butce" id="form-kat">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="kat_ekle" id="kat-action">
      <input type="hidden" name="kategori_id" value="" id="kat-id">
      <div class="field">
        <label for="kat-ad">Kategori adı</label>
        <input type="text" name="ad" id="kat-ad" maxlength="60" required>
      </div>
      <div class="field">
        <label>Tip</label>
        <div class="pf-radio-row">
          <label class="pf-radio"><input type="radio" name="tip" value="gider" checked id="kat-tip-gider"> − Gider</label>
          <label class="pf-radio"><input type="radio" name="tip" value="gelir" id="kat-tip-gelir"> + Gelir</label>
        </div>
      </div>
      <?php if (bt_duzeltmeSutunuVar($pdo)): ?>
      <div class="field pf-check" id="kat-duzeltme-alan">
        <label>
          <input type="checkbox" name="duzeltme" value="1" id="kat-duzeltme">
          <span>Bu bir <strong>düzeltme / eşitleme</strong> kategorisidir</span>
        </label>
        <div class="pf-note" style="margin-top:8px;">
          Kasada veya hesapta <strong>açık ya da fazla</strong> çıktığında kullanılır: bu kategoriden bir kayıt ekleyerek
          sistemdeki bakiyeyi <strong>gerçek tutara eşitlersiniz</strong>. Kayıt bakiyeye tam olarak yansır ama
          <strong>analizlerde ne gelir ne gider sayılır</strong> — sayım farkı ne kazançtır ne harcama.
          <br>Hesapta <em>eksik</em> çıktıysa <strong>gelir</strong> tipinde, <em>fazla</em> çıktıysa <strong>gider</strong>
          tipinde bir düzeltme kategorisi kullanın (ikisini birden açabilirsiniz).
        </div>
      </div>
      <?php endif; ?>
      <?php if (bt_yatirimSutunuVar($pdo)): ?>
      <div class="field pf-check" id="kat-yatirim-alan">
        <label>
          <input type="checkbox" name="yatirim" value="1" id="kat-yatirim">
          <span id="kat-yatirim-metin">Bu bir <strong>yatırım</strong> kategorisidir (harcama değil)</span>
        </label>
        <div class="pf-note" style="margin-top:8px;" id="kat-yatirim-not-gider">
          İşaretlerseniz bu kategoriye yazdığınız kayıtlar hesabınızdan yine düşer — para gerçekten çıkmıştır —
          ama <strong>analizlerde gider sayılmaz</strong>: gider toplamına, gider pastasına ve aylık gider çubuğuna girmez;
          ayrı bir <strong>“Yatırım”</strong> kalemi olarak gösterilir. Portföye para aktarımı, altın alımı, fon alımı gibi
          kalemler için kullanın.
        </div>
        <div class="pf-note" style="margin-top:8px;" id="kat-yatirim-not-gelir" hidden>
          Fon, altın, hisse gibi bir yatırımı <strong>bozdurduğunuzda</strong> hesaba dönen para kazanç değildir; yalnızca
          portföyden hesaba geri yer değiştirmiştir. Bu kutuyu işaretlerseniz kayıtlar hesabınıza <strong>girer</strong> ama
          <strong>analizlerde gelir sayılmaz</strong>; “Yatırım” kartında giden/dönen/net olarak görünür. Böylece aynı ay
          yatırım yapıp bozdurmanız gelirinizi şişirmez. <em>Bozdurmadan doğan kâr</em> ise gerçek kazançtır:
          onu “Yatırım Geliri” gibi normal bir gelir kategorisine ayrıca yazın.
        </div>
      </div>
      <?php endif; ?>
      <div class="pf-2col">
        <div class="field">
          <label for="kat-ikon">İkon (emoji)</label>
          <input type="text" name="ikon" id="kat-ikon" maxlength="8" placeholder="🛒">
        </div>
        <div class="field">
          <label for="kat-renk">Renk</label>
          <input type="color" name="renk" id="kat-renk" value="#0E9384">
        </div>
      </div>
      <div class="field">
        <label for="kat-sira">Sıra</label>
        <input type="number" name="sira" id="kat-sira" min="0" max="999" value="0">
      </div>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn">Kaydet</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== MODAL: EKSTRE ÖDEME ===================== -->
<div class="pf-modal" id="modal-ekstre">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-ekstre-baslik">Ekstre Öde</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="butce" id="form-ekstre">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="ekstre_ode">
      <input type="hidden" name="kart_id" value="" id="ekstre-kart-id">

      <div class="bt-ekstre-ozet" id="ekstre-ozet"></div>

      <div class="field">
        <label>Ne kadar ödeyeceksiniz?</label>
        <div class="bt-odeme-secim">
          <button type="button" class="bt-odeme-btn" data-odeme-tipi="donem">Dönem borcunun tamamı</button>
          <button type="button" class="bt-odeme-btn" data-odeme-tipi="toplam">Toplam borç</button>
          <button type="button" class="bt-odeme-btn" data-odeme-tipi="asgari">Asgari tutar</button>
          <button type="button" class="bt-odeme-btn" data-odeme-tipi="elle">Başka tutar</button>
        </div>
      </div>

      <div class="pf-2col">
        <div class="field">
          <label for="ekstre-tutar">Ödeme tutarı <span class="pf-mini muted" id="ekstre-tutar-birim"></span></label>
          <input type="text" inputmode="decimal" name="odeme_tutar" id="ekstre-tutar" autocomplete="off" required>
        </div>
        <div class="field">
          <label for="ekstre-tarih">Ödeme tarihi</label>
          <input type="date" name="odeme_tarih" id="ekstre-tarih" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
        </div>
      </div>

      <div class="field">
        <label for="ekstre-kaynak">Hangi hesaptan ödenecek?</label>
        <select name="kaynak_hesap_id" id="ekstre-kaynak" class="pf-select" <?= empty($odemeHesaplari) ? 'disabled' : '' ?>>
          <?php foreach ($odemeHesaplari as $hid => $h):
            $bk = $birimler[(int) $h['para_birimi_id']]['kod'] ?? '';
            $bs = $birimler[(int) $h['para_birimi_id']]['sembol'] ?: $bk; ?>
          <option value="<?= $hid ?>" data-birim="<?= (int) $h['para_birimi_id'] ?>">
            <?= e($h['ad']) ?> — <?= e(pf_num((float) ($bakiyeler[$hid] ?? 0))) ?> <?= e($bs) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field" id="alan-ekstre-karsi" hidden>
        <label for="ekstre-karsitutar">Karta geçen tutar <span class="pf-mini muted" id="ekstre-karsi-birim"></span></label>
        <input type="text" inputmode="decimal" name="odeme_karsi_tutar" id="ekstre-karsitutar" placeholder="farklı para birimi için" autocomplete="off">
      </div>

      <?php if (empty($odemeHesaplari)): ?>
        <div class="pf-note">Ödeme yapabilmek için önce bir <strong>banka</strong> veya <strong>nakit</strong> hesabı eklemelisiniz.</div>
      <?php else: ?>
        <div class="pf-note">Ödeme, seçtiğiniz hesaptan karta yapılan bir <strong>transfer</strong> olarak kaydedilir: hesabınızın bakiyesi düşer, kart borcunuz azalır. Gider olarak sayılmaz (para sizde kalmadı ama harcama zaten alışverişte kaydedilmişti).</div>
      <?php endif; ?>

      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn" <?= empty($odemeHesaplari) ? 'disabled' : '' ?>>Ödemeyi Kaydet</button>
      </div>
    </form>
  </div>
</div>

<script type="application/json" id="bt-data"><?= json_encode($btData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
<script src="<?= asset('assets/js/chart.umd.js') ?>"></script>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<script src="<?= asset('assets/js/butce.js') ?>"></script>
<?php $altMenuAktif = 'butce'; require __DIR__ . '/includes/alt_menu.php'; ?>
</body>
</html>
