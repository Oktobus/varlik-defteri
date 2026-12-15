<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * PORTFÖY — Varlık Defteri finansal takip modülü
 * Tek dosyada 6 sekme: Özet, Varlıklar, İşlemler, Fiyatlar, Analiz, Veriler & Ayarlar
 * Tüm veriler kullanıcı bazlıdır; fiyatlar/kurlar/enflasyon elle güncellenir.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/portfoy_functions.php';
// "Geçmiş Tarih" sekmesinde o tarihteki hesap bakiyelerini de gösterebilmek için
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
$birimler = pf_getBirimler($pdo, $userId);
$turler   = pf_getTurler($pdo, $userId);
$varliklar = pf_getVarliklar($pdo, $userId);

$anaId     = (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
$anaBirim  = $birimler[$anaId] ?? null;
$anaKod    = $anaBirim['kod'] ?? '?';
$anaSembol = ($anaBirim['sembol'] ?? '') !== '' ? $anaBirim['sembol'] : $anaKod;

function pf_redirect(string $tab, string $extra = ''): void
{
    header('Location: portfoy?tab=' . $tab . $extra);
    exit;
}

/* =========================================================
 *  POST İŞLEMLERİ
 * ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['flash_error'] = 'Güvenlik doğrulaması başarısız oldu. Lütfen tekrar deneyin.';
        pf_redirect('ozet');
    }

    $simdi = date('Y-m-d H:i:s');

    /* ---------- Toplu fiyat / kur güncelleme ---------- */
    if ($action === 'fiyat_toplu') {
        $adet = 0;
        foreach ((array) ($_POST['kur'] ?? []) as $bid => $raw) {
            $bid = (int) $bid;
            if (!isset($birimler[$bid]) || $bid === $anaId || !is_string($raw)) continue;
            $v = pf_parseDecimal($raw);
            if ($v === null || $v <= 0) continue;
            $u = $pdo->prepare('UPDATE para_birimleri SET kur = :k, kur_guncelleme = :t WHERE id = :id AND user_id = :u');
            $u->execute(['k' => $v, 't' => $simdi, 'id' => $bid, 'u' => $userId]);
            pf_logFiyat($pdo, $userId, null, $bid, $v, $simdi);
            $adet++;
        }
        foreach ((array) ($_POST['fiyat'] ?? []) as $vid => $raw) {
            $vid = (int) $vid;
            if (!isset($varliklar[$vid]) || !empty($varliklar[$vid]['bagli_para_birimi_id']) || !is_string($raw)) continue;
            $v = pf_parseDecimal($raw);
            if ($v === null || $v <= 0) continue;
            $u = $pdo->prepare('UPDATE varliklar SET guncel_fiyat = :f, fiyat_guncelleme = :t WHERE id = :id AND user_id = :u');
            $u->execute(['f' => $v, 't' => $simdi, 'id' => $vid, 'u' => $userId]);
            pf_logFiyat($pdo, $userId, $vid, null, $v, $simdi);
            $adet++;
        }
        if ($adet > 0) {
            $_SESSION['flash_success'] = $adet . ' fiyat/kur güncellendi.';
        } else {
            $_SESSION['flash_error'] = 'Güncellenecek geçerli bir değer girilmedi. Sadece değişen (veya bugünü doğrulamak istediğiniz) satırları doldurun.';
        }
        pf_redirect('fiyatlar');
    }

    /* ---------- Varlık ekle / düzenle ---------- */
    if ($action === 'varlik_ekle' || $action === 'varlik_duzenle') {
        $ad   = trim($_POST['ad'] ?? '');
        $kod  = mb_strtoupper(trim($_POST['kod'] ?? ''), 'UTF-8');
        $turId = (int) ($_POST['tur_id'] ?? 0);
        $pbId  = (int) ($_POST['para_birimi_id'] ?? 0);
        $doviz = !empty($_POST['doviz_varligi']);
        $bagliId = $doviz ? (int) ($_POST['bagli_para_birimi_id'] ?? 0) : null;
        $renk = trim($_POST['renk'] ?? '');
        $notlar = trim($_POST['notlar'] ?? '');
        $fiyatRaw = trim($_POST['guncel_fiyat'] ?? '');
        $fiyat = pf_parseDecimal($fiyatRaw);
        // Komisyon (satışta düşülen makas) ve stopaj (kârdan kesilen vergi) —
        // boş bırakılırsa 0, yani "yok" sayılır.
        $komisyon = pf_parseDecimal($_POST['komisyon_oran'] ?? '');
        $stopaj   = pf_parseDecimal($_POST['stopaj_oran'] ?? '');
        $komisyon = ($komisyon !== null && $komisyon > 0) ? min($komisyon, 100) : 0.0;
        $stopaj   = ($stopaj   !== null && $stopaj   > 0) ? min($stopaj, 100)   : 0.0;
        // Varlığa ÖZEL bayatlık eşikleri — boş bırakılırsa genel ayar geçerlidir (NULL)
        $vUyariRaw  = trim($_POST['v_uyari_gun'] ?? '');
        $vKritikRaw = trim($_POST['v_kritik_gun'] ?? '');
        $vUyari  = ($vUyariRaw  !== '' && (int) $vUyariRaw  > 0) ? min(3650, (int) $vUyariRaw)  : null;
        $vKritik = ($vKritikRaw !== '' && (int) $vKritikRaw > 0) ? min(3650, (int) $vKritikRaw) : null;
        if ($vUyari !== null && $vKritik !== null && $vKritik <= $vUyari) $vKritik = min(3650, $vUyari + 1);

        if ($ad === '' || mb_strlen($ad) > 100 || $kod === '' || mb_strlen($kod) > 16) {
            $_SESSION['flash_error'] = 'Varlık adı (en fazla 100) ve rozet kodu (en fazla 16 karakter) zorunludur.';
            pf_redirect('varliklar');
        }
        if (!isset($turler[$turId])) {
            $_SESSION['flash_error'] = 'Geçerli bir kategori seçin.';
            pf_redirect('varliklar');
        }
        if ($doviz) {
            if (!isset($birimler[$bagliId])) {
                $_SESSION['flash_error'] = 'Döviz varlığı için geçerli bir para birimi seçin.';
                pf_redirect('varliklar');
            }
            $pbId = $anaId; // döviz varlığının fiyatı daima ana birim cinsinden kurdur
        } elseif (!isset($birimler[$pbId])) {
            $_SESSION['flash_error'] = 'Fiyatın kote edildiği para birimini seçin.';
            pf_redirect('varliklar');
        }
        if ($renk !== '' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $renk)) {
            $renk = '';
        }

        if ($action === 'varlik_ekle') {
            // Eşik sütunları yalnızca SQL güncellemesi yapılmış kurulumlarda vardır
            $esikVar = pf_varlikSutunVar($pdo, 'uyari_gun');
            $ins = $pdo->prepare(
                'INSERT INTO varliklar (user_id, tur_id, ad, kod, renk, para_birimi_id, bagli_para_birimi_id, guncel_fiyat, komisyon_oran, stopaj_oran'
                . ($esikVar ? ', uyari_gun, kritik_gun' : '') . ', fiyat_guncelleme, notlar)
                 VALUES (:u, :t, :ad, :kod, :renk, :pb, :bagli, :f, :ko, :so'
                . ($esikVar ? ', :ug, :kg' : '') . ', :fz, :n)'
            );
            $yeniFiyat = (!$doviz && $fiyat !== null && $fiyat > 0) ? $fiyat : 0;
            $params = [
                'u' => $userId, 't' => $turId, 'ad' => $ad, 'kod' => $kod,
                'renk' => $renk !== '' ? $renk : null, 'pb' => $pbId, 'bagli' => $bagliId,
                'f' => $yeniFiyat, 'ko' => $komisyon, 'so' => $stopaj,
                'fz' => $yeniFiyat > 0 ? $simdi : null, 'n' => $notlar !== '' ? $notlar : null,
            ];
            if ($esikVar) { $params['ug'] = $vUyari; $params['kg'] = $vKritik; }
            $ins->execute($params);
            if ($yeniFiyat > 0) {
                pf_logFiyat($pdo, $userId, (int) $pdo->lastInsertId(), null, $yeniFiyat, $simdi);
            }
            $_SESSION['flash_success'] = '"' . $ad . '" varlığı eklendi.';
        } else {
            $vid = (int) ($_POST['varlik_id'] ?? 0);
            if (!isset($varliklar[$vid])) {
                $_SESSION['flash_error'] = 'Varlık bulunamadı.';
                pf_redirect('varliklar');
            }
            $eski = $varliklar[$vid];
            $yeniFiyat = (float) $eski['guncel_fiyat'];
            $yeniZaman = $eski['fiyat_guncelleme'];
            $fiyatDegisti = false;
            if ($doviz) {
                $yeniFiyat = 0; $yeniZaman = null;
            } elseif ($fiyatRaw !== '' && $fiyat !== null && $fiyat > 0) {
                if (!empty($eski['bagli_para_birimi_id']) || abs($fiyat - (float) $eski['guncel_fiyat']) > 1e-12) {
                    $yeniFiyat = $fiyat; $yeniZaman = $simdi; $fiyatDegisti = true;
                }
            }
            $esikVar = pf_varlikSutunVar($pdo, 'uyari_gun');
            $u = $pdo->prepare(
                'UPDATE varliklar SET tur_id = :t, ad = :ad, kod = :kod, renk = :renk, para_birimi_id = :pb,
                        bagli_para_birimi_id = :bagli, guncel_fiyat = :f, komisyon_oran = :ko, stopaj_oran = :so, '
                . ($esikVar ? 'uyari_gun = :ug, kritik_gun = :kg, ' : '') . 'fiyat_guncelleme = :fz, notlar = :n
                 WHERE id = :id AND user_id = :u'
            );
            $params = [
                't' => $turId, 'ad' => $ad, 'kod' => $kod, 'renk' => $renk !== '' ? $renk : null,
                'pb' => $pbId, 'bagli' => $bagliId, 'f' => $yeniFiyat, 'ko' => $komisyon, 'so' => $stopaj,
                'fz' => $yeniZaman, 'n' => $notlar !== '' ? $notlar : null, 'id' => $vid, 'u' => $userId,
            ];
            if ($esikVar) { $params['ug'] = $vUyari; $params['kg'] = $vKritik; }
            $u->execute($params);
            if ($fiyatDegisti) {
                pf_logFiyat($pdo, $userId, $vid, null, $yeniFiyat, $simdi);
            }
            $_SESSION['flash_success'] = '"' . $ad . '" varlığı güncellendi.';
        }
        pf_redirect('varliklar');
    }

    /* ---------- Varlık sil ---------- */
    if ($action === 'varlik_sil') {
        $vid = (int) ($_POST['varlik_id'] ?? 0);
        if (isset($varliklar[$vid])) {
            if ((int) ($ayarlar['ref_altin_varlik_id'] ?? 0) === $vid) {
                $pdo->prepare('UPDATE kullanici_ayarlari SET ref_altin_varlik_id = NULL WHERE user_id = :u')->execute(['u' => $userId]);
            }
            $pdo->prepare('DELETE FROM varliklar WHERE id = :id AND user_id = :u')->execute(['id' => $vid, 'u' => $userId]);
            $_SESSION['flash_success'] = 'Varlık, tüm işlemleri ve fiyat geçmişiyle birlikte silindi.';
        }
        pf_redirect('varliklar');
    }

    /* ---------- Varlığı pasife al / yeniden aktif et ----------
     *
     *  SİLMEKTEN FARKI: hiçbir veri silinmez. Pasif varlık; Varlıklar
     *  listesinde, fiyat güncelleme ekranında ve yeni işlem seçiminde
     *  görünmez — ama geçmiş işlemleri, gerçekleşen kâr/zararı ve fiyat
     *  geçmişi olduğu gibi durur, tüm geçmişe dönük raporlara katkı verir.
     *
     *  KURAL: Yalnızca elinizde HİÇ KALMAMIŞ (miktarı 0) varlıklar pasife
     *  alınabilir. Hâlâ pozisyonunuz varsa varlık takipte kalmalıdır,
     *  aksi hâlde portföy değeriniz görünmeyen bir kalem içerirdi.
     */
    if ($action === 'varlik_durum') {
        $vid  = (int) ($_POST['varlik_id'] ?? 0);
        $yeni = !empty($_POST['aktif']) ? 1 : 0;
        if (!isset($varliklar[$vid])) {
            $_SESSION['flash_error'] = 'Varlık bulunamadı.';
            pf_redirect('varliklar');
        }
        $ad = $varliklar[$vid]['ad'];

        if (!pf_varlikSutunVar($pdo, 'aktif')) {
            $_SESSION['flash_error'] = 'Pasife alma özelliği için veritabanı güncellemesi gerekiyor: '
                . 'sql/guncelleme_pasif_analiz.sql dosyasını phpMyAdmin üzerinden bir kez çalıştırın. '
                . 'Bu güncelleme hiçbir veriyi silmez.';
            pf_redirect('varliklar');
        }

        if ($yeni === 0) {
            // Elde kalan miktar kontrolü
            $st = $pdo->prepare('SELECT * FROM varlik_islemleri WHERE user_id = :u AND varlik_id = :v ORDER BY tarih, id');
            $st->execute(['u' => $userId, 'v' => $vid]);
            $hesap = pf_hesaplaVarlik($st->fetchAll());
            if ($hesap['miktar'] > 1e-9) {
                $_SESSION['flash_error'] = '"' . $ad . '" pasife alınamaz: elinizde hâlâ '
                    . pf_qty($hesap['miktar']) . ' adet/gram duruyor. Yalnızca tamamı satılmış (miktarı sıfırlanmış) '
                    . 'varlıklar pasife alınabilir — aksi hâlde portföy değeriniz görünmeyen bir kalem içerirdi.';
                pf_redirect('varliklar');
            }
            if ((int) ($ayarlar['ref_altin_varlik_id'] ?? 0) === $vid) {
                $_SESSION['flash_error'] = '"' . $ad . '" altın kıyas referansı olarak seçili olduğu için pasife alınamaz. '
                    . 'Önce Veriler & Ayarlar sekmesinden başka bir referans varlık seçin.';
                pf_redirect('varliklar');
            }
        }

        $u = $pdo->prepare('UPDATE varliklar SET aktif = :a WHERE id = :id AND user_id = :u');
        $u->execute(['a' => $yeni, 'id' => $vid, 'u' => $userId]);
        $_SESSION['flash_success'] = $yeni
            ? '"' . $ad . '" yeniden aktif edildi; listelerde ve fiyat güncellemede tekrar görünecek.'
            : '"' . $ad . '" pasife alındı. Hiçbir kaydı silinmedi — geçmiş işlemleri, gerçekleşen kâr/zararı ve tüm raporlara katkısı aynen duruyor.';
        pf_redirect('varliklar', $yeni ? '' : '&pasif=1');
    }

    /* ---------- İşlem ekle / düzenle ---------- */
    if ($action === 'islem_ekle' || $action === 'islem_duzenle') {
        $vid = (int) ($_POST['varlik_id'] ?? 0);
        $tip = ($_POST['tip'] ?? '') === 'satis' ? 'satis' : 'alis';
        $miktar = pf_parseDecimal($_POST['miktar'] ?? '');
        $fiyat  = pf_parseDecimal($_POST['birim_fiyat'] ?? '');
        $tarih  = $_POST['tarih'] ?? '';
        $notlar = trim($_POST['notlar'] ?? '');

        $d = DateTime::createFromFormat('Y-m-d', $tarih);
        if (!isset($varliklar[$vid]) || $miktar === null || $miktar <= 0 || $fiyat === null || $fiyat <= 0
            || !$d || $d->format('Y-m-d') !== $tarih || $tarih > date('Y-m-d')) {
            $_SESSION['flash_error'] = 'İşlem kaydedilemedi: varlık, pozitif miktar, pozitif birim fiyat ve bugünden ileri olmayan geçerli bir tarih gereklidir.';
            pf_redirect('islemler');
        }

        $varlik = $varliklar[$vid];
        // Geçmiş tarihli işlemler: kullanıcı "karşılık" değil, İŞLEM GÜNÜNDEKİ dolar kuru /
        // gram altın fiyatını girer; karşılıkları sistem bunlardan otomatik hesaplar.
        $tUsd   = pf_parseDecimal($_POST['t_usd'] ?? '');
        $tAltin = pf_parseDecimal($_POST['t_altin'] ?? '');
        $tKur   = pf_parseDecimal($_POST['t_kur'] ?? '');
        $oto    = pf_karsilikTarihli($miktar, $fiyat, $varlik, $varliklar, $birimler, $ayarlar, $tUsd, $tAltin, $tKur);
        $kAna   = $oto['ana'];
        $kUsd   = $oto['usd'];
        $kAltin = $oto['altin'];

        $bagliId = !empty($varlik['bagli_para_birimi_id']) ? (int) $varlik['bagli_para_birimi_id'] : null;

        if ($action === 'islem_ekle') {
            $ins = $pdo->prepare(
                'INSERT INTO varlik_islemleri (user_id, varlik_id, tip, miktar, birim_fiyat, tarih, karsilik_ana, karsilik_usd, karsilik_altin, notlar)
                 VALUES (:u, :v, :tip, :m, :f, :t, :ka, :ku, :kal, :n)'
            );
            $ins->execute([
                'u' => $userId, 'v' => $vid, 'tip' => $tip, 'm' => $miktar, 'f' => $fiyat, 't' => $tarih,
                'ka' => $kAna, 'ku' => $kUsd, 'kal' => $kAltin, 'n' => $notlar !== '' ? $notlar : null,
            ]);
            // İşlem fiyatı, o günün fiyat noktası olarak geçmişe işlenir (grafikleri besler)
            if ($bagliId !== null) {
                if ($bagliId !== $anaId) pf_logFiyat($pdo, $userId, null, $bagliId, $fiyat, $tarih . ' 12:00:00');
            } else {
                pf_logFiyat($pdo, $userId, $vid, null, $fiyat, $tarih . ' 12:00:00');
            }
            $_SESSION['flash_success'] = ($tip === 'alis' ? 'Alış' : 'Satış') . ' işlemi kaydedildi.';
        } else {
            $iid = (int) ($_POST['islem_id'] ?? 0);
            $s = $pdo->prepare('SELECT * FROM varlik_islemleri WHERE id = :id AND user_id = :u LIMIT 1');
            $s->execute(['id' => $iid, 'u' => $userId]);
            $eski = $s->fetch();
            if (!$eski) {
                $_SESSION['flash_error'] = 'İşlem bulunamadı.';
                pf_redirect('islemler');
            }
            $u = $pdo->prepare(
                'UPDATE varlik_islemleri SET varlik_id = :v, tip = :tip, miktar = :m, birim_fiyat = :f, tarih = :t,
                        karsilik_ana = :ka, karsilik_usd = :ku, karsilik_altin = :kal, notlar = :n
                 WHERE id = :id AND user_id = :u'
            );
            $u->execute([
                'v' => $vid, 'tip' => $tip, 'm' => $miktar, 'f' => $fiyat, 't' => $tarih,
                'ka' => $kAna, 'ku' => $kUsd, 'kal' => $kAltin, 'n' => $notlar !== '' ? $notlar : null,
                'id' => $iid, 'u' => $userId,
            ]);
            // Eski işlemin eklediği fiyat noktasını temizle, yenisini işle
            $eskiVarlik = $varliklar[(int) $eski['varlik_id']] ?? null;
            if ($eskiVarlik) {
                $eskiBagli = !empty($eskiVarlik['bagli_para_birimi_id']) ? (int) $eskiVarlik['bagli_para_birimi_id'] : null;
                if ($eskiBagli !== null) {
                    $pdo->prepare('DELETE FROM fiyat_gecmisi WHERE user_id = :u AND para_birimi_id = :b AND DATE(tarih) = :t AND fiyat = :f LIMIT 1')
                        ->execute(['u' => $userId, 'b' => $eskiBagli, 't' => $eski['tarih'], 'f' => $eski['birim_fiyat']]);
                } else {
                    $pdo->prepare('DELETE FROM fiyat_gecmisi WHERE user_id = :u AND varlik_id = :v AND DATE(tarih) = :t AND fiyat = :f LIMIT 1')
                        ->execute(['u' => $userId, 'v' => (int) $eski['varlik_id'], 't' => $eski['tarih'], 'f' => $eski['birim_fiyat']]);
                }
            }
            if ($bagliId !== null) {
                if ($bagliId !== $anaId) pf_logFiyat($pdo, $userId, null, $bagliId, $fiyat, $tarih . ' 12:00:00');
            } else {
                pf_logFiyat($pdo, $userId, $vid, null, $fiyat, $tarih . ' 12:00:00');
            }
            $_SESSION['flash_success'] = 'İşlem güncellendi.';
        }
        pf_redirect('islemler');
    }

    /* ---------- İşlem sil ---------- */
    if ($action === 'islem_sil') {
        $iid = (int) ($_POST['islem_id'] ?? 0);
        $s = $pdo->prepare('SELECT * FROM varlik_islemleri WHERE id = :id AND user_id = :u LIMIT 1');
        $s->execute(['id' => $iid, 'u' => $userId]);
        $eski = $s->fetch();
        if ($eski) {
            $pdo->prepare('DELETE FROM varlik_islemleri WHERE id = :id AND user_id = :u')->execute(['id' => $iid, 'u' => $userId]);
            $eskiVarlik = $varliklar[(int) $eski['varlik_id']] ?? null;
            if ($eskiVarlik) {
                $eskiBagli = !empty($eskiVarlik['bagli_para_birimi_id']) ? (int) $eskiVarlik['bagli_para_birimi_id'] : null;
                if ($eskiBagli !== null) {
                    $pdo->prepare('DELETE FROM fiyat_gecmisi WHERE user_id = :u AND para_birimi_id = :b AND DATE(tarih) = :t AND fiyat = :f LIMIT 1')
                        ->execute(['u' => $userId, 'b' => $eskiBagli, 't' => $eski['tarih'], 'f' => $eski['birim_fiyat']]);
                } else {
                    $pdo->prepare('DELETE FROM fiyat_gecmisi WHERE user_id = :u AND varlik_id = :v AND DATE(tarih) = :t AND fiyat = :f LIMIT 1')
                        ->execute(['u' => $userId, 'v' => (int) $eski['varlik_id'], 't' => $eski['tarih'], 'f' => $eski['birim_fiyat']]);
                }
            }
            $_SESSION['flash_success'] = 'İşlem silindi.';
        }
        pf_redirect('islemler');
    }

    /* ---------- Para birimi ekle / düzenle / sil ---------- */
    if ($action === 'birim_ekle' || $action === 'birim_duzenle') {
        $kod = mb_strtoupper(trim($_POST['kod'] ?? ''), 'UTF-8');
        $ad  = trim($_POST['ad'] ?? '');
        $sembol = trim($_POST['sembol'] ?? '');
        $kurRaw = trim($_POST['kur'] ?? '');
        $kur = pf_parseDecimal($kurRaw);

        if (!preg_match('/^[A-Z0-9]{1,10}$/', $kod) || $ad === '' || mb_strlen($ad) > 60 || mb_strlen($sembol) > 8) {
            $_SESSION['flash_error'] = 'Para birimi için geçerli bir kod (1-10 büyük harf/rakam) ve ad girin.';
            pf_redirect('veriler');
        }
        try {
            if ($action === 'birim_ekle') {
                $ins = $pdo->prepare('INSERT INTO para_birimleri (user_id, kod, ad, sembol, kur, kur_guncelleme) VALUES (:u, :k, :a, :s, :kur, :t)');
                $kurVal = ($kur !== null && $kur > 0) ? $kur : 0;
                $ins->execute(['u' => $userId, 'k' => $kod, 'a' => $ad, 's' => $sembol !== '' ? $sembol : null, 'kur' => $kurVal, 't' => $kurVal > 0 ? $simdi : null]);
                if ($kurVal > 0) pf_logFiyat($pdo, $userId, null, (int) $pdo->lastInsertId(), $kurVal, $simdi);
                $_SESSION['flash_success'] = $kod . ' para birimi eklendi.';
            } else {
                $bid = (int) ($_POST['birim_id'] ?? 0);
                if (!isset($birimler[$bid])) {
                    $_SESSION['flash_error'] = 'Para birimi bulunamadı.';
                    pf_redirect('veriler');
                }
                $eski = $birimler[$bid];
                $yeniKur = (float) $eski['kur'];
                $yeniZaman = $eski['kur_guncelleme'];
                $degisti = false;
                if ($bid === $anaId) {
                    $yeniKur = 1; // ana birimin kuru daima 1
                } elseif ($kurRaw !== '' && $kur !== null && $kur > 0 && abs($kur - (float) $eski['kur']) > 1e-12) {
                    $yeniKur = $kur; $yeniZaman = $simdi; $degisti = true;
                }
                $u = $pdo->prepare('UPDATE para_birimleri SET kod = :k, ad = :a, sembol = :s, kur = :kur, kur_guncelleme = :t WHERE id = :id AND user_id = :u');
                $u->execute(['k' => $kod, 'a' => $ad, 's' => $sembol !== '' ? $sembol : null, 'kur' => $yeniKur, 't' => $yeniZaman, 'id' => $bid, 'u' => $userId]);
                if ($degisti) pf_logFiyat($pdo, $userId, null, $bid, $yeniKur, $simdi);
                $_SESSION['flash_success'] = $kod . ' para birimi güncellendi.';
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $_SESSION['flash_error'] = 'Bu koda sahip bir para biriminiz zaten var: ' . $kod;
            } else {
                throw $e;
            }
        }
        pf_redirect('veriler');
    }

    if ($action === 'birim_sil') {
        $bid = (int) ($_POST['birim_id'] ?? 0);
        if (isset($birimler[$bid])) {
            if ($bid === $anaId) {
                $_SESSION['flash_error'] = 'Ana para biriminiz silinemez. Önce başka bir birimi ana birim yapın.';
                pf_redirect('veriler');
            }
            if ($bid === (int) ($ayarlar['ref_usd_birim_id'] ?? 0)) {
                $_SESSION['flash_error'] = 'Bu birim dolar kıyas referansı olarak seçili. Önce Veriler sekmesinden referansı değiştirin.';
                pf_redirect('veriler');
            }
            $c = $pdo->prepare('SELECT COUNT(*) FROM varliklar WHERE user_id = :u AND (para_birimi_id = :b OR bagli_para_birimi_id = :b2)');
            $c->execute(['u' => $userId, 'b' => $bid, 'b2' => $bid]);
            if ((int) $c->fetchColumn() > 0) {
                $_SESSION['flash_error'] = 'Bu para birimini kullanan varlıklarınız var; önce onları düzenleyin veya silin.';
                pf_redirect('veriler');
            }
            $c = $pdo->prepare('SELECT COUNT(*) FROM hesaplar WHERE user_id = :u AND para_birimi_id = :b');
            $c->execute(['u' => $userId, 'b' => $bid]);
            if ((int) $c->fetchColumn() > 0) {
                $_SESSION['flash_error'] = 'Bu para birimini kullanan hesaplarınız var (Bütçe > Hesaplar); önce onları düzenleyin veya silin.';
                pf_redirect('veriler');
            }
            $pdo->prepare('DELETE FROM para_birimleri WHERE id = :id AND user_id = :u')->execute(['id' => $bid, 'u' => $userId]);
            $_SESSION['flash_success'] = 'Para birimi silindi.';
        }
        pf_redirect('veriler');
    }

    /* ---------- Ana para birimini değiştir ---------- */
    if ($action === 'ana_degistir') {
        $yeni = (int) ($_POST['birim_id'] ?? 0);
        if (!isset($birimler[$yeni]) || $yeni === $anaId) {
            $_SESSION['flash_error'] = 'Geçerli bir para birimi seçin.';
            pf_redirect('veriler');
        }
        $k = (float) $birimler[$yeni]['kur'];
        if ($k <= 0) {
            $_SESSION['flash_error'] = 'Önce yeni ana birimin kurunu girin (1 ' . $birimler[$yeni]['kod'] . ' = ? ' . $anaKod . ').';
            pf_redirect('veriler');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE para_birimleri SET kur = kur / :k WHERE user_id = :u')->execute(['k' => $k, 'u' => $userId]);
            $pdo->prepare('UPDATE para_birimleri SET kur = 1, kur_guncelleme = :t WHERE id = :id AND user_id = :u')->execute(['t' => $simdi, 'id' => $yeni, 'u' => $userId]);
            $pdo->prepare('UPDATE varlik_islemleri SET karsilik_ana = karsilik_ana / :k WHERE user_id = :u AND karsilik_ana IS NOT NULL')->execute(['k' => $k, 'u' => $userId]);
            $pdo->prepare('UPDATE fiyat_gecmisi SET fiyat = fiyat / :k WHERE user_id = :u AND para_birimi_id IS NOT NULL')->execute(['k' => $k, 'u' => $userId]);
            $pdo->prepare('UPDATE varliklar SET para_birimi_id = :yeni WHERE user_id = :u AND bagli_para_birimi_id IS NOT NULL')->execute(['yeni' => $yeni, 'u' => $userId]);
            $pdo->prepare('UPDATE kullanici_ayarlari SET ana_para_birimi_id = :yeni WHERE user_id = :u')->execute(['yeni' => $yeni, 'u' => $userId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $_SESSION['flash_success'] = 'Ana para birimi ' . $birimler[$yeni]['kod'] . ' olarak değiştirildi. Tüm kurlar ve geçmiş ana birim karşılıkları güncel çapraz kur üzerinden dönüştürüldü.';
        pf_redirect('veriler');
    }

    /* ---------- Kategori ekle / düzenle / sil ---------- */
    if ($action === 'tur_ekle' || $action === 'tur_duzenle') {
        $ad = trim($_POST['ad'] ?? '');
        $renk = trim($_POST['renk'] ?? '');
        $hedefRaw = trim($_POST['hedef_yuzde'] ?? '');
        $hedef = pf_parseDecimal($hedefRaw);
        $sira = (int) ($_POST['sira'] ?? 0);

        if ($ad === '' || mb_strlen($ad) > 60) {
            $_SESSION['flash_error'] = 'Kategori adı zorunludur (en fazla 60 karakter).';
            pf_redirect('veriler');
        }
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $renk)) $renk = '#0E9384';
        if ($hedef !== null && ($hedef < 0 || $hedef > 100)) $hedef = null;

        try {
            if ($action === 'tur_ekle') {
                $ins = $pdo->prepare('INSERT INTO varlik_turleri (user_id, ad, renk, hedef_yuzde, sira) VALUES (:u, :a, :r, :h, :s)');
                $ins->execute(['u' => $userId, 'a' => $ad, 'r' => $renk, 'h' => $hedef, 's' => $sira]);
                $_SESSION['flash_success'] = '"' . $ad . '" kategorisi eklendi.';
            } else {
                $tid = (int) ($_POST['tur_id'] ?? 0);
                if (!isset($turler[$tid])) {
                    $_SESSION['flash_error'] = 'Kategori bulunamadı.';
                    pf_redirect('veriler');
                }
                $u = $pdo->prepare('UPDATE varlik_turleri SET ad = :a, renk = :r, hedef_yuzde = :h, sira = :s WHERE id = :id AND user_id = :u');
                $u->execute(['a' => $ad, 'r' => $renk, 'h' => $hedef, 's' => $sira, 'id' => $tid, 'u' => $userId]);
                $_SESSION['flash_success'] = 'Kategori güncellendi.';
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $_SESSION['flash_error'] = 'Bu ada sahip bir kategoriniz zaten var: ' . $ad;
            } else {
                throw $e;
            }
        }
        pf_redirect('veriler');
    }

    if ($action === 'tur_sil') {
        $tid = (int) ($_POST['tur_id'] ?? 0);
        if (isset($turler[$tid])) {
            $c = $pdo->prepare('SELECT COUNT(*) FROM varliklar WHERE user_id = :u AND tur_id = :t');
            $c->execute(['u' => $userId, 't' => $tid]);
            if ((int) $c->fetchColumn() > 0) {
                $_SESSION['flash_error'] = 'Bu kategoride varlıklarınız var; önce onları başka bir kategoriye taşıyın veya silin.';
            } else {
                $pdo->prepare('DELETE FROM varlik_turleri WHERE id = :id AND user_id = :u')->execute(['id' => $tid, 'u' => $userId]);
                $_SESSION['flash_success'] = 'Kategori silindi.';
            }
        }
        pf_redirect('veriler');
    }

    /* ---------- Enflasyon verisi ---------- */
    if ($action === 'enf_ekle') {
        $bid = (int) ($_POST['para_birimi_id'] ?? 0);
        $yil = (int) ($_POST['yil'] ?? 0);
        $ay  = (int) ($_POST['ay'] ?? 0);
        $oran = pf_parseDecimal($_POST['oran'] ?? '');
        if (!isset($birimler[$bid]) || $yil < 2000 || $yil > 2100 || $ay < 1 || $ay > 12 || $oran === null || $oran < -99 || $oran > 1000) {
            $_SESSION['flash_error'] = 'Enflasyon kaydı için geçerli birim, yıl (2000-2100), ay ve oran girin.';
            pf_redirect('veriler');
        }
        $ins = $pdo->prepare(
            'INSERT INTO enflasyon (user_id, para_birimi_id, yil, ay, oran) VALUES (:u, :b, :y, :a, :o)
             ON DUPLICATE KEY UPDATE oran = VALUES(oran)'
        );
        $ins->execute(['u' => $userId, 'b' => $bid, 'y' => $yil, 'a' => $ay, 'o' => $oran]);
        $_SESSION['flash_success'] = sprintf('%s için %04d-%02d aylık enflasyonu %%%s olarak kaydedildi.', $birimler[$bid]['kod'], $yil, $ay, pf_num($oran, 2));
        pf_redirect('veriler');
    }

    /* ---------- Enflasyon: bir yılın 12 ayını tek seferde kaydet ----------
     *  Yeni enflasyon ekranı, seçilen para birimi ve yıl için 12 aylık bir
     *  ızgara sunar. Yalnızca DOLU bırakılan kutular kaydedilir; boş kutular
     *  hiç dokunulmadan bırakılır (var olan kayıt da silinmez).
     *  Bir kutuyu temizlemek için satırdaki "Sil" düğmesi kullanılır. */
    if ($action === 'enf_toplu') {
        $bid = (int) ($_POST['para_birimi_id'] ?? 0);
        $yil = (int) ($_POST['yil'] ?? 0);
        if (!isset($birimler[$bid]) || $yil < 2000 || $yil > 2100) {
            $_SESSION['flash_error'] = 'Enflasyon kaydı için geçerli bir para birimi ve yıl seçin.';
            pf_redirect('veriler');
        }
        $ins = $pdo->prepare(
            'INSERT INTO enflasyon (user_id, para_birimi_id, yil, ay, oran) VALUES (:u, :b, :y, :a, :o)
             ON DUPLICATE KEY UPDATE oran = VALUES(oran)'
        );
        $adet = 0; $hatali = 0;
        foreach ((array) ($_POST['oran'] ?? []) as $ay => $raw) {
            $ay = (int) $ay;
            if ($ay < 1 || $ay > 12 || !is_string($raw) || trim($raw) === '') continue;
            $oran = pf_parseDecimal($raw);
            if ($oran === null || $oran < -99 || $oran > 1000) { $hatali++; continue; }
            $ins->execute(['u' => $userId, 'b' => $bid, 'y' => $yil, 'a' => $ay, 'o' => $oran]);
            $adet++;
        }
        if ($adet > 0) {
            $_SESSION['flash_success'] = sprintf('%s · %d yılı için %d aylık oran kaydedildi.', $birimler[$bid]['kod'], $yil, $adet)
                . ($hatali > 0 ? ' (' . $hatali . ' geçersiz değer atlandı.)' : '');
        } else {
            $_SESSION['flash_error'] = 'Kaydedilecek geçerli bir oran girilmedi. Yalnızca doldurduğunuz aylar kaydedilir.';
        }
        pf_redirect('veriler', '&enfb=' . $bid . '&enfy=' . $yil);
    }

    if ($action === 'enf_sil') {
        $eid = (int) ($_POST['enf_id'] ?? 0);
        $pdo->prepare('DELETE FROM enflasyon WHERE id = :id AND user_id = :u')->execute(['id' => $eid, 'u' => $userId]);
        $_SESSION['flash_success'] = 'Enflasyon kaydı silindi.';
        // Silme sonrası kullanıcı aynı birim/yıl ızgarasında kalsın
        $gb = (int) ($_POST['geri_birim'] ?? 0);
        $gy = (int) ($_POST['geri_yil'] ?? 0);
        pf_redirect('veriler', ($gb && $gy) ? '&enfb=' . $gb . '&enfy=' . $gy : '');
    }

    /* ---------- Referanslar ve uyarı eşikleri ---------- */
    if ($action === 'referans_kaydet') {
        $altinVid = (int) ($_POST['ref_altin_varlik_id'] ?? 0);
        $usdBid   = (int) ($_POST['ref_usd_birim_id'] ?? 0);
        $uyari  = max(1, min(3650, (int) ($_POST['uyari_gun'] ?? 7)));
        $kritik = max(1, min(3650, (int) ($_POST['kritik_gun'] ?? 30)));
        if ($kritik <= $uyari) $kritik = $uyari + 1;
        $altinVid = isset($varliklar[$altinVid]) ? $altinVid : null;
        $usdBid   = isset($birimler[$usdBid]) ? $usdBid : null;
        $u = $pdo->prepare(
            'UPDATE kullanici_ayarlari SET ref_altin_varlik_id = :a, ref_usd_birim_id = :d, uyari_gun = :ug, kritik_gun = :kg WHERE user_id = :u'
        );
        $u->execute(['a' => $altinVid, 'd' => $usdBid, 'ug' => $uyari, 'kg' => $kritik, 'u' => $userId]);
        $_SESSION['flash_success'] = 'Kıyas referansları ve uyarı eşikleri kaydedildi.';
        pf_redirect('veriler');
    }

    $_SESSION['flash_error'] = 'Bilinmeyen işlem.';
    pf_redirect('ozet');
}

/* =========================================================
 *  SAYFA VERİLERİ (GET)
 * ========================================================= */
$flashSuccess = $_SESSION['flash_success'] ?? null;
$flashError   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$gecerliTablar = ['ozet', 'varliklar', 'islemler', 'fiyatlar', 'analiz', 'gecmis', 'veriler'];
$aktifTab = in_array($_GET['tab'] ?? '', $gecerliTablar, true) ? $_GET['tab'] : 'ozet';

/* Aktif / pasif varlık ayrımı.
   Pasif varlıklar hesaplardan ÇIKARILMAZ (geçmişe dönük katkıları sürer);
   yalnızca listelerde ve seçim kutularında gizlenirler. */
$aktifVarliklar = pf_aktifVarliklar($varliklar);
$pasifVarliklar = array_diff_key($varliklar, $aktifVarliklar);
$pasifGoster = !empty($_GET['pasif']);      // Varlıklar sekmesinde arşivi göster

$islemlerG = pf_getIslemlerGrouped($pdo, $userId);
$pf   = pf_portfoy($pdo, $userId, $varliklar, $birimler, $turler, $ayarlar, $islemlerG);
$rows = $pf['varliklar'];
$top  = $pf['toplam'];

$usdKur   = pf_usdKur($birimler, $ayarlar);
$altinAna = pf_altinFiyatAna($varliklar, $birimler, $ayarlar);
$usdRefId = (int) ($ayarlar['ref_usd_birim_id'] ?? 0);
$usdRefKod = $birimler[$usdRefId]['kod'] ?? 'USD';
$usdGoster = $usdRefId > 0 && $usdRefId !== (int) ($ayarlar['ana_para_birimi_id'] ?? 0);
$altinRefAd = $varliklar[(int) ($ayarlar['ref_altin_varlik_id'] ?? 0)]['ad'] ?? null;

$enfAll = pf_enflasyonVerisi($pdo, $userId);
$enfAnaSeri = $enfAll[$anaId] ?? [];
$enfUsdSeri = $enfAll[$usdRefId] ?? [];

/* Kıyas: varlık bazında ve portföy toplamı */
$kiyaslar = [];
foreach ($rows as $vid => $r) {
    if ($r['islemSayisi'] > 0) {
        $kiyaslar[$vid] = pf_kiyas($r['degerAna'], $islemlerG[$vid] ?? [], $r, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);
    }
}
$flatIslem = [];
foreach ($islemlerG as $liste) foreach ($liste as $t) $flatIslem[] = $t;
$pfKiyas = pf_kiyas($top['deger'], $flatIslem, $top, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);

/* KESİNTİLER SONRASI (komisyon + stopaj) KIYAS
 * Aynı kıyas motoru, brüt değer yerine "bugün bozdurunca elinize geçecek"
 * net tutarla çalıştırılır. Böylece altın/dolar/enflasyon karşısındaki
 * getiri, komisyon ve stopaj düşüldükten SONRAKİ gerçek durumu gösterir. */
$netKiyaslar = [];
foreach ($rows as $vid => $r) {
    if ($r['islemSayisi'] > 0) {
        $netKiyaslar[$vid] = pf_kiyas($r['eleGecenAna'], $islemlerG[$vid] ?? [], $r, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);
    }
}
$pfNetKiyas = pf_kiyas($top['eleGecen'], $flatIslem, $top, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);

/* Net kâr/zarar (ana birim) ve gram altın cinsinden karşılığı */
$netKZana = (!$top['eksikAna'] && $top['netAna'] > 0) ? $top['eleGecen'] - $top['netAna'] : null;
$netAltinGram = $altinAna > 0 ? $top['eleGecen'] / $altinAna : null;                 // elinize geçecek net kaç gram altın
$netAltinFark = ($netAltinGram !== null && !$top['eksikAltin'] && $top['netAltin'] > 0)
    ? $netAltinGram - $top['netAltin'] : null;                                       // yatırılanın altın karşılığına göre fark

$reelPf = pf_reelNetYatirim($flatIslem, $enfAnaSeri, 'karsilik_ana');
$reelKZ = (!$top['eksikAna'] && !$reelPf['eksik'] && $reelPf['net'] > 0) ? $top['deger'] - $reelPf['net'] : null;
$nominalKZ = (!$top['eksikAna'] && $top['netAna'] > 0) ? $top['deger'] - $top['netAna'] : null;

/* =========================================================
 *  ANALİZ SEKMESİ — FİLTRELER
 *
 *  Kullanıcı kategori / varlık / durum seçerek yalnızca o alt kümenin
 *  istatistiklerini görebilir (örn. "sadece Yatırım Fonları"). Filtreler
 *  adres satırında taşınır (?tab=analiz&akat=3), böylece seçim yer imine
 *  eklenebilir ve sayfa yenilense de kaybolmaz.
 *
 *  NOT: Filtre YALNIZCA Analiz sekmesindeki seçim bloklarını ve varlık
 *  tablosunu etkiler. Diğer sekmeler, grafikler ve portföy toplamı
 *  olduğu gibi kalır.
 * ========================================================= */
$aKat    = (int) ($_GET['akat'] ?? 0);
$aVarlik = (int) ($_GET['avarlik'] ?? 0);
$aDurum  = in_array($_GET['adurum'] ?? '', ['kar', 'zarar', 'bayat'], true) ? $_GET['adurum'] : '';
$aKapali = isset($_GET['akapali']);   // kapanmış (miktarı 0) pozisyonlar da dahil

if ($aKat && !isset($turler[$aKat]))       $aKat = 0;
if ($aVarlik && !isset($varliklar[$aVarlik])) $aVarlik = 0;
if ($aVarlik) $aKat = 0;                  // tek varlık seçiliyse kategori yok sayılır

$filtreAktif = ($aKat || $aVarlik || $aDurum !== '' || $aKapali);

$secRows = [];
foreach ($rows as $vid => $r) {
    if (!$aKapali && $r['miktar'] <= 1e-12) continue;               // kapanmış pozisyon
    if ($aVarlik && $vid !== $aVarlik) continue;
    if ($aKat && (int) $r['tur_id'] !== $aKat) continue;
    if ($aDurum === 'kar'   && !($r['kzAna'] > 0)) continue;
    if ($aDurum === 'zarar' && !($r['kzAna'] < 0)) continue;
    if ($aDurum === 'bayat' && (int) $r['bayat'] < 1) continue;
    $secRows[$vid] = $r;
}

/* Seçimin toplamı — portföy toplamıyla aynı yapıda, aynı motorlarla işlenir */
$sec = pf_altToplam($secRows);

$secIslem = [];
foreach ($secRows as $vid => $r) {
    foreach ($islemlerG[$vid] ?? [] as $t) $secIslem[] = $t;
}

$secKiyas    = pf_kiyas($sec['deger'],    $secIslem, $sec, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);
$secNetKiyas = pf_kiyas($sec['eleGecen'], $secIslem, $sec, $usdKur, $altinAna, $enfAnaSeri, $enfUsdSeri);

/* Seçim için türetilmiş istatistikler */
$secPay      = $top['deger'] > 0 ? $sec['deger'] / $top['deger'] * 100 : null;   // portföy içindeki ağırlık
$secKZ       = (!$sec['eksikAna'] && $sec['netAna'] > 0) ? $sec['deger'] - $sec['netAna'] : null;
$secNetKZ    = (!$sec['eksikAna'] && $sec['netAna'] > 0) ? $sec['eleGecen'] - $sec['netAna'] : null;
$secUsd      = $usdKur > 0 ? $sec['deger'] / $usdKur : null;
$secGram     = $altinAna > 0 ? $sec['deger'] / $altinAna : null;
$secNetGram  = $altinAna > 0 ? $sec['eleGecen'] / $altinAna : null;
$secGramFark = ($secNetGram !== null && !$sec['eksikAltin'] && $sec['netAltin'] > 0)
    ? $secNetGram - $sec['netAltin'] : null;

/* Seçim içinde en iyi / en kötü varlık */
$secPerf = array_filter($secRows, fn($r) => $r['kzPct'] !== null && $r['miktar'] > 1e-12);
usort($secPerf, fn($a, $b) => $b['kzPct'] <=> $a['kzPct']);
$secEnIyi  = $secPerf[0] ?? null;
$secEnKotu = count($secPerf) > 1 ? end($secPerf) : null;

/* Seçimin kategori dağılımı (kategori seçilmediyse anlamlı) */
$secKatDagilim = [];
foreach ($secRows as $r) {
    if ($r['degerAna'] > 0) {
        $tid = (int) $r['tur_id'];
        $secKatDagilim[$tid] = ($secKatDagilim[$tid] ?? 0) + $r['degerAna'];
    }
}
arsort($secKatDagilim);

/* Filtre adresini kurmak için yardımcı (diğer GET parametrelerini korur) */
$analizUrl = function (array $degis) use ($aKat, $aVarlik, $aDurum, $aKapali) {
    $q = array_merge([
        'tab'     => 'analiz',
        'akat'    => $aKat ?: null,
        'avarlik' => $aVarlik ?: null,
        'adurum'  => $aDurum ?: null,
        'akapali' => $aKapali ? 1 : null,
    ], $degis);
    $q = array_filter($q, fn($v) => $v !== null && $v !== '' && $v !== 0);
    return 'portfoy?' . http_build_query($q);
};

/* Kategori dağılımı ve alt dağılımlar */
$katDeger = [];
foreach ($rows as $r) {
    if ($r['degerAna'] > 0) $katDeger[(int) $r['tur_id']] = ($katDeger[(int) $r['tur_id']] ?? 0) + $r['degerAna'];
}
$altDagilim = [];
foreach ($turler as $tid => $t) {
    if (empty($katDeger[$tid])) continue;
    $items = [];
    foreach ($rows as $r) {
        if ((int) $r['tur_id'] === $tid && $r['degerAna'] > 0) $items[] = $r;
    }
    if ($items) $altDagilim[] = ['tur' => $t, 'items' => $items];
}

/* Zaman serisi */
$zamanSerisi = pf_zamanSerisi($pdo, $userId, $varliklar, $birimler, $ayarlar);

/* Bayat fiyat listesi (varlıklar + kurlar) */
$uyariGun  = (int) ($ayarlar['uyari_gun'] ?? 7);
$kritikGun = (int) ($ayarlar['kritik_gun'] ?? 30);
$bayatlar = [];
foreach ($rows as $r) {
    if (empty($r['aktifMi'])) continue;   // pasif varlık için fiyat uyarısı üretilmez
    if ((int) $r['bayat'] >= 1) {
        $bayatlar[] = ['tip' => 'Varlık fiyatı', 'kod' => $r['kod'], 'ad' => $r['ad'], 'renk' => $r['renk'] ?: $r['turRenk'],
                       'deger' => pf_price($r['fiyat']) . ' ' . $r['birimKod'], 'gun' => $r['fiyatGun'], 'seviye' => $r['bayat']];
    }
}
foreach ($birimler as $bid => $b) {
    if ($bid === $anaId) continue;
    $gun = pf_daysSince($b['kur_guncelleme']);
    $sev = pf_staleLevel($gun, $uyariGun, $kritikGun);
    if ($sev >= 1) {
        $bayatlar[] = ['tip' => 'Döviz kuru', 'kod' => $b['kod'], 'ad' => $b['ad'], 'renk' => '#0E9384',
                       'deger' => ((float) $b['kur'] > 0 ? pf_price((float) $b['kur']) . ' ' . $anaKod : 'kur girilmedi'), 'gun' => $gun, 'seviye' => $sev];
    }
}
usort($bayatlar, function ($a, $b) {
    if ($a['seviye'] !== $b['seviye']) return $b['seviye'] <=> $a['seviye'];
    return ($b['gun'] ?? PHP_INT_MAX) <=> ($a['gun'] ?? PHP_INT_MAX);
});

/* En iyi / en kötü performans */
$perf = array_filter($rows, fn($r) => $r['kzPct'] !== null && $r['miktar'] > 1e-12);
usort($perf, fn($a, $b) => $b['kzPct'] <=> $a['kzPct']);
$enIyi  = array_slice($perf, 0, 3);
$enKotu = array_slice(array_reverse($perf), 0, 3);

/* İşlem listesi (filtreli) */
$filtreVarlik = (int) ($_GET['varlik'] ?? 0);
if ($filtreVarlik && !isset($varliklar[$filtreVarlik])) $filtreVarlik = 0;
$filtreTip = in_array($_GET['itip'] ?? '', ['alis', 'satis'], true) ? $_GET['itip'] : '';
$sql = 'SELECT * FROM varlik_islemleri WHERE user_id = :u' . ($filtreVarlik ? ' AND varlik_id = :v' : '')
     . ($filtreTip !== '' ? ' AND tip = :t' : '') . ' ORDER BY tarih DESC, id DESC LIMIT 500';
$stmt = $pdo->prepare($sql);
$params = ['u' => $userId];
if ($filtreVarlik) $params['v'] = $filtreVarlik;
if ($filtreTip !== '') $params['t'] = $filtreTip;
$stmt->execute($params);
$islemListesi = $stmt->fetchAll();

/* Her işlem için pozisyon sonrası durum; satışlarda gerçekleşen K/Z + enflasyon/dolar/altın kıyası.
   Hesap, varlığın TÜM işlem geçmişi üzerinden yapılır (filtre yalnızca gösterimi daraltır). */
$islemDetay = pf_islemDetaylari($islemlerG, $varliklar, $birimler, $ayarlar, $enfAnaSeri);
$ayAdlari = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
$kisaAy   = [1 => 'Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];

/* Enflasyon listesi */
$stmt = $pdo->prepare('SELECT e.*, p.kod FROM enflasyon e JOIN para_birimleri p ON p.id = e.para_birimi_id WHERE e.user_id = :u ORDER BY e.yil DESC, e.ay DESC, p.kod LIMIT 300');
$stmt->execute(['u' => $userId]);
$enfListe = $stmt->fetchAll();

/* =========================================================
 *  ENFLASYON GİRİŞ IZGARASI (Veriler sekmesi)
 *  Seçili para birimi + yıl için 12 aylık kutu ızgarası ve o birimin
 *  yıl bazında özeti. Seçim adres satırında taşınır (?enfb=..&enfy=..).
 * ========================================================= */
$enfBirimId = (int) ($_GET['enfb'] ?? 0);
if (!isset($birimler[$enfBirimId])) $enfBirimId = $anaId ?: (int) (array_key_first($birimler) ?? 0);
$enfYil = (int) ($_GET['enfy'] ?? 0);
if ($enfYil < 2000 || $enfYil > 2100) $enfYil = (int) date('Y');

$enfSeciliSeri = $enfAll[$enfBirimId] ?? [];
$enfIzgara = [];                       // [ay => ['oran'=>?float,'id'=>?int]]
for ($ay = 1; $ay <= 12; $ay++) {
    $enfIzgara[$ay] = ['oran' => $enfSeciliSeri[sprintf('%04d-%02d', $enfYil, $ay)] ?? null, 'id' => null];
}
foreach ($enfListe as $ei) {
    if ((int) $ei['para_birimi_id'] === $enfBirimId && (int) $ei['yil'] === $enfYil) {
        $enfIzgara[(int) $ei['ay']]['id'] = (int) $ei['id'];
    }
}
$enfYilOzet = pf_yillikEnflasyon($enfSeciliSeri, $enfYil);

/* Her para birimi için: kaç kayıt var, hangi yıllar girilmiş (sekme rozetleri) */
$enfBirimOzet = [];
foreach ($birimler as $bid => $b) {
    $seri = $enfAll[$bid] ?? [];
    $yillar = [];
    foreach (array_keys($seri) as $ym) $yillar[(int) substr($ym, 0, 4)] = true;
    krsort($yillar);
    $enfBirimOzet[$bid] = ['adet' => count($seri), 'yillar' => array_keys($yillar)];
}
/* Izgarada seçilebilecek yıllar: girilmiş yıllar + son 6 yıl + seçili yıl */
$enfYilSecenek = [];
for ($y = (int) date('Y'); $y >= (int) date('Y') - 6; $y--) $enfYilSecenek[$y] = true;
foreach ($enfBirimOzet as $o) foreach ($o['yillar'] as $y) $enfYilSecenek[$y] = true;
$enfYilSecenek[$enfYil] = true;
$enfYilSecenek = array_keys($enfYilSecenek);
rsort($enfYilSecenek);

/* =========================================================
 *  GEÇMİŞ TARİH SEKMESİ — "şu tarihte portföyüm nasıldı?"
 *  Salt okunur bir anlık görüntü: o gün elimde neyden ne kadar vardı,
 *  o günkü fiyatıyla değeri neydi, nakit/banka/kart durumu neydi.
 * ========================================================= */
$gTarih = $_GET['gtarih'] ?? '';
$gd = DateTime::createFromFormat('Y-m-d', (string) $gTarih);
if (!$gd || $gd->format('Y-m-d') !== $gTarih || $gTarih > date('Y-m-d')) {
    $gTarih = date('Y-m-d');
}
$gecmis = null; $gecmisNakit = null;
if ($aktifTab === 'gecmis') {
    $gecmis = pf_tariheGoreDurum($pdo, $userId, $gTarih, $varliklar, $birimler, $turler, $ayarlar);

    // O tarihteki hesap bakiyeleri (bütçe tarafı) — mevcut motor tarih parametresi alıyor
    $gHesaplar   = bt_getHesaplar($pdo, $userId);
    $gBakiyeler  = bt_bakiyeler($pdo, $userId, $gHesaplar, $gTarih);
    // Çevrimde O TARİHTEKİ kurlar kullanılsın diye geçici bir birim listesi kurulur
    $gBirimler = $birimler;
    foreach ($gBirimler as $bid => $b) {
        if (isset($gecmis['kurlar'][$bid])) $gBirimler[$bid]['kur'] = $gecmis['kurlar'][$bid];
    }
    $gecmisNakit = [
        'hesaplar'  => $gHesaplar,
        'bakiyeler' => $gBakiyeler,
        'ozet'      => bt_bakiyeOzet($gHesaplar, $gBakiyeler, $gBirimler, $ayarlar),
        'birimler'  => $gBirimler,
    ];
}

/* =========================================================
 *  GRAFİK VERİSİ (JSON — CSP uyumlu data bloğu)
 * ========================================================= */
$palet = ['#0E9384', '#2F6FED', '#C99700', '#7C3AED', '#E8590C', '#C0293B', '#158A5A', '#B45309', '#0EA5E9', '#DB2777', '#65A30D', '#64748B'];
$pi = 0;
$varlikRenk = [];
foreach ($rows as $vid => $r) {
    $varlikRenk[$vid] = $r['renk'] ?: $palet[$pi++ % count($palet)];
}

$katChart = ['labels' => [], 'values' => [], 'colors' => []];
foreach ($turler as $tid => $t) {
    if (!empty($katDeger[$tid])) {
        $katChart['labels'][] = $t['ad'];
        $katChart['values'][] = round($katDeger[$tid], 2);
        $katChart['colors'][] = $t['renk'];
    }
}
$altChart = [];
foreach ($altDagilim as $g) {
    $c = ['ad' => $g['tur']['ad'], 'labels' => [], 'values' => [], 'colors' => []];
    foreach ($g['items'] as $r) {
        $c['labels'][] = $r['kod'];
        $c['values'][] = round($r['degerAna'], 2);
        $c['colors'][] = $varlikRenk[(int) $r['id']];
    }
    $altChart[] = $c;
}
$hedefChart = null;
$hedefVar = false;
foreach ($turler as $t) if ($t['hedef_yuzde'] !== null) { $hedefVar = true; break; }
if ($hedefVar && $top['deger'] > 0) {
    $hedefChart = ['labels' => [], 'hedef' => [], 'gercek' => []];
    foreach ($turler as $tid => $t) {
        if ($t['hedef_yuzde'] === null && empty($katDeger[$tid])) continue;
        $hedefChart['labels'][] = $t['ad'];
        $hedefChart['hedef'][]  = $t['hedef_yuzde'] !== null ? round((float) $t['hedef_yuzde'], 2) : 0;
        $hedefChart['gercek'][] = round(($katDeger[$tid] ?? 0) / $top['deger'] * 100, 2);
    }
}
/* Getiri karşılaştırma grafiği verisi.
   NOT: Grafik artık TÜM varlıkları birden çizmez — çok varlık eklendiğinde
   çubuklar okunamayacak kadar daralıyordu. Aşağıdaki liste ham veridir;
   hangi varlıkların çizileceğini kullanıcı seçer (en fazla 10), varsayılan
   olarak portföydeki en büyük 10 varlık işaretli gelir. */
$kiyasChart = ['ids' => [], 'labels' => [], 'adlar' => [], 'deger' => [], 'nominal' => [], 'reel' => [], 'usd' => [], 'altin' => []];
foreach ($kiyaslar as $vid => $k) {
    if (($rows[$vid]['miktar'] ?? 0) <= 1e-12) continue;
    $kiyasChart['ids'][]     = (int) $vid;
    $kiyasChart['labels'][]  = $rows[$vid]['kod'];
    $kiyasChart['adlar'][]   = $rows[$vid]['ad'];
    $kiyasChart['deger'][]   = round((float) $rows[$vid]['degerAna'], 2);
    $kiyasChart['nominal'][] = $k['nominal']['pct'] !== null ? round($k['nominal']['pct'], 2) : null;
    $kiyasChart['reel'][]    = $k['reel']['pct'] !== null ? round($k['reel']['pct'], 2) : null;
    $kiyasChart['usd'][]     = $k['usd']['pct'] !== null ? round($k['usd']['pct'], 2) : null;
    $kiyasChart['altin'][]   = $k['altin']['pct'] !== null ? round($k['altin']['pct'], 2) : null;
}
/* Varsayılan seçim: değere göre en büyük 10 varlık */
$kiyasVars = [];
foreach ($kiyasChart['ids'] as $i => $vid) $kiyasVars[$i] = $kiyasChart['deger'][$i];
arsort($kiyasVars);
$kiyasChart['varsayilan'] = array_values(array_map(fn($i) => $kiyasChart['ids'][$i], array_slice(array_keys($kiyasVars), 0, 10)));
$kiyasChart['maks'] = 10;
$enfChart = [];
foreach ($enfAll as $bid => $seri) {
    if (!isset($birimler[$bid]) || empty($seri)) continue;
    ksort($seri);
    $endeks = 100.0;
    $points = [];
    foreach ($seri as $ym => $oran) {
        $endeks *= 1 + $oran / 100;
        $points[] = ['ym' => $ym, 'v' => round($endeks, 2)];
    }
    $enfChart[] = ['kod' => $birimler[$bid]['kod'], 'points' => $points];
}
$varlikMeta = [];
foreach ($rows as $vid => $r) {
    $bagliMi = !empty($r['bagli_para_birimi_id']) ? 1 : 0;
    $koteId  = $bagliMi ? $anaId : (int) $r['para_birimi_id'];
    $varlikMeta[$vid] = [
        'ad' => $r['ad'], 'kod' => $r['kod'], 'fiyat' => (float) $r['fiyat'],
        'kurAna' => (float) $r['kur'], 'bagli' => $bagliMi,
        'birimKod' => $r['birimKod'],
        // Karşılık hesabı için: fiyat hangi birimde kote edilmiş?
        'koteKod'  => $bagliMi ? $anaKod : $r['birimKod'],
        'anaKote'  => ($koteId === $anaId) ? 1 : 0,   // fiyat zaten ana birimde
        'usdKote'  => ($koteId === $usdRefId) ? 1 : 0, // fiyat dolar cinsinden
    ];
}
/* Geçmiş tarih sekmesinin dağılım pastası */
$gecmisChart = null;
if ($gecmis !== null && !empty($gecmis['varliklar'])) {
    $gecmisChart = ['labels' => [], 'values' => [], 'colors' => []];
    foreach ($gecmis['varliklar'] as $gr) {
        if ($gr['degerAna'] <= 0) continue;
        $gecmisChart['labels'][] = $gr['kod'];
        $gecmisChart['values'][] = round($gr['degerAna'], 2);
        $gecmisChart['colors'][] = $gr['renk'];
    }
    if (empty($gecmisChart['labels'])) $gecmisChart = null;
}

$pfData = [
    'anaKod' => $anaKod, 'anaSembol' => $anaSembol,
    'kat' => $katChart, 'alt' => $altChart, 'hedef' => $hedefChart,
    'zaman' => $zamanSerisi, 'kiyas' => $kiyasChart, 'enf' => $enfChart,
    'varlik' => $varlikMeta, 'usdKur' => $usdKur, 'altinAna' => $altinAna,
    'usdKod' => $usdRefKod, 'gecmis' => $gecmisChart,
];

$csrfToken = generateCsrfToken();
$initials = mb_strtoupper(mb_substr($user['full_name'], 0, 1, 'UTF-8'), 'UTF-8');
$pctClass = fn(?float $p) => $p === null ? '' : ($p >= 0 ? 'pos' : 'neg');

/** Gün sayısını okunur süreye çevirir (işlem detayı için) */
function an_sure_kisa(?float $gun): string
{
    if ($gun === null) return '—';
    if ($gun < 1)   return 'aynı gün';
    if ($gun < 45)  return pf_num($gun, 0) . ' gün';
    if ($gun < 365) return pf_num($gun / 30.44, 1) . ' ay';
    return pf_num($gun / 365.25, 1) . ' yıl';
}
$toplamIslem = count($flatIslem);
$aylar = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no, viewport-fit=cover">
<title>Portföy · Varlık Defteri</title>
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
      <a href="portfoy" class="pf-navlink active">Portföy</a>
      <a href="butce" class="pf-navlink">Bütçe</a>
      <a href="analiz" class="pf-navlink">Detaylı Analiz</a>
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
    <a href="butce" class="mobile-menu-item" style="display:block; text-decoration:none;">Bütçe</a>
    <a href="analiz" class="mobile-menu-item" style="display:block; text-decoration:none;">Detaylı Analiz</a>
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
      <button type="button" data-tab-target="ozet" class="<?= $aktifTab === 'ozet' ? 'active' : '' ?>">Özet</button>
      <button type="button" data-tab-target="varliklar" class="<?= $aktifTab === 'varliklar' ? 'active' : '' ?>">Varlıklar</button>
      <button type="button" data-tab-target="islemler" class="<?= $aktifTab === 'islemler' ? 'active' : '' ?>">İşlemler</button>
      <button type="button" data-tab-target="fiyatlar" class="<?= $aktifTab === 'fiyatlar' ? 'active' : '' ?>">Fiyatlar<?php if (count($bayatlar)): ?><span class="tab-dot"><?= count($bayatlar) ?></span><?php endif; ?></button>
      <button type="button" data-tab-target="analiz" class="<?= $aktifTab === 'analiz' ? 'active' : '' ?>">Analiz</button>
      <button type="button" data-tab-target="gecmis" class="<?= $aktifTab === 'gecmis' ? 'active' : '' ?>">Geçmiş Tarih</button>
      <button type="button" data-tab-target="veriler" class="<?= $aktifTab === 'veriler' ? 'active' : '' ?>">Veriler &amp; Ayarlar</button>
      <a href="analiz" class="pf-tab-link">Detaylı Analiz ↗</a>
    </div>

    <?php if ($flashSuccess): ?><div class="alert success" style="margin-top:16px;"><div><?= e($flashSuccess) ?></div></div><?php endif; ?>
    <?php if ($flashError): ?><div class="alert error" style="margin-top:16px;"><div><?= e($flashError) ?></div></div><?php endif; ?>

    <!-- ===================== ÖZET ===================== -->
    <div data-tab-panel="ozet" class="<?= $aktifTab === 'ozet' ? 'active' : '' ?>">

      <?php if ($toplamIslem === 0): ?>
        <div class="pf-empty-hero">
          <h2>Portföyünüz henüz boş</h2>
          <p>Önce <strong>Varlıklar</strong> sekmesinden takip etmek istediğiniz varlıkları (altın, fon, hisse, kripto, döviz...) ekleyin,
             ardından alış işlemlerinizi girin. Fiyatları ve kurları <strong>Fiyatlar</strong> sekmesinden elle güncelledikçe
             kâr/zarar, dağılım grafikleri ve altın&nbsp;/&nbsp;dolar&nbsp;/&nbsp;enflasyon kıyasları burada canlanacak.</p>
          <div class="btn-row" style="max-width:420px;">
            <button type="button" class="btn" data-tab-target="varliklar">Varlık Ekle</button>
            <button type="button" class="btn btn-secondary" data-tab-target="veriler">Kur &amp; Enflasyon Gir</button>
          </div>
        </div>
      <?php else: ?>

      <div class="balance-card" style="margin-top:18px;">
        <div class="l">Toplam Portföy Değeri (<?= e($anaKod) ?>)</div>
        <div class="v mono"><?= e(pf_num($top['deger'])) ?> <?= e($anaSembol) ?></div>
        <div class="pf-sub"><?= count(array_filter($rows, fn($r) => $r['miktar'] > 1e-12)) ?> varlık · <?= $toplamIslem ?> işlem</div>
        <?php if ($top['kesintiVar']): ?>
               <?php endif; ?>
      </div>

      <?php if ($top['kesintiVar']): ?>
      <div class="pf-kesinti-kutu">
        <div class="baslik">Komisyon ve vergi sonrası</div>
        <div class="satirlar">
          <div><span>Brüt portföy değeri</span><span class="mono"><?= e(pf_num($top['deger'])) ?></span></div>
          <?php if ($top['komisyon'] > 1e-9): ?>
          <div><span>− Komisyon / makas</span><span class="mono neg">−<?= e(pf_num($top['komisyon'])) ?></span></div>
          <?php endif; ?>
          <?php if ($top['stopaj'] > 1e-9): ?>
          <div><span>− Stopaj (yalnızca kârdan)</span><span class="mono neg">−<?= e(pf_num($top['stopaj'])) ?></span></div>
          <?php endif; ?>
          <div class="toplam"><span>Elinize geçecek net</span><span class="mono"><?= e(pf_num($top['eleGecen'])) ?> <?= e($anaSembol) ?></span></div>
          <?php $netKZ = (!$top['eksikAna'] && $top['netAna'] > 0) ? $top['eleGecen'] - $top['netAna'] : null; ?>
          <?php if ($netKZ !== null): ?>
          <div class="toplam alt"><span>Net kâr / zarar</span><span class="mono <?= $netKZ >= 0 ? 'pos' : 'neg' ?>"><?= $netKZ >= 0 ? '+' : '−' ?><?= e(pf_num(abs($netKZ))) ?> <?= e($anaSembol) ?></span></div>
          <?php endif; ?>
        </div>
        <div class="pf-mini muted" style="margin-top:8px;">Oranları her varlığın kendi kartından (Varlıklar &gt; Düzenle) girersiniz; girilmeyen varlık için kesinti yoktur.</div>
      </div>
      <?php endif; ?>

      <?php if (count($bayatlar)): ?>
      <div class="alert warn" style="margin-top:14px;">
        <div><strong><?= count($bayatlar) ?> fiyat/kur</strong> uzun süredir güncellenmedi — hesaplar eski verilerle yapılıyor olabilir.
        <button type="button" class="pf-linkbtn" data-tab-target="fiyatlar">Fiyatlar sekmesine git →</button></div>
      </div>
      <?php endif; ?>

      <div class="cards pf-cards4">
        <div class="card">
          <div class="l">Net Yatırım (işlem anı)</div>
          <div class="v"><?= $top['netAna'] > 0 ? e(pf_num($top['netAna'])) . ' ' . e($anaSembol) : '—' ?></div>
        </div>
        <div class="card">
          <div class="l">Toplam Kâr / Zarar</div>
          <div class="v <?= $nominalKZ !== null ? ($nominalKZ >= 0 ? 'ok' : 'bad') : '' ?>">
            <?= $nominalKZ !== null ? e(pf_num($nominalKZ)) . ' ' . e($anaSembol) . ' <span class="pf-mini">(' . e(pf_pct($pfKiyas['nominal']['pct'])) . ')</span>' : '—' ?>
          </div>
        </div>
        <div class="card">
          <div class="l">Reel K/Z (<?= e($anaKod) ?> enflasyonu)</div>
          <div class="v <?= $reelKZ !== null ? ($reelKZ >= 0 ? 'ok' : 'bad') : '' ?>">
            <?= $reelKZ !== null ? e(pf_num($reelKZ)) . ' ' . e($anaSembol) . ' <span class="pf-mini">(' . e(pf_pct($pfKiyas['reel']['pct'])) . ')</span>' : '—' ?>
          </div>
          <?php if ($reelKZ === null): ?><div class="pf-mini muted"><?= empty($enfAnaSeri) ? 'Enflasyon verisi girilmemiş' : 'Hesaplanamadı' ?></div><?php endif; ?>
        </div>
        <div class="card">
          <div class="l">Gerçekleşen K/Z (satışlar)</div>
          <div class="v <?= $top['gerceklesenAna'] >= 0 ? 'ok' : 'bad' ?>"><?= e(pf_num($top['gerceklesenAna'])) ?> <?= e($anaSembol) ?></div>
        </div>
      </div>

      <div class="pf-grid2">
        <?php if (!empty($katChart['labels'])): ?>
        <div class="pf-panel">
          <h3>Portföy Dağılımı</h3>
          <div class="desc">Kategorilere göre güncel değer payları</div>
          <div class="pf-chart-box"><canvas id="ch-kat"></canvas></div>
        </div>
        <?php endif; ?>
        <?php if (count($zamanSerisi) >= 2): ?>
        <div class="pf-panel">
          <h3>Portföy Değeri (<?= e($anaKod) ?>)</h3>
          <div class="desc">Elle girilen fiyat/kur güncellemelerine göre zaman içindeki değer</div>
          <div class="pf-chart-box"><canvas id="ch-zaman"></canvas></div>
        </div>
        <?php endif; ?>
      </div>

      <?php if (count($altChart) > 0): ?>
      <div class="section-head">
        <h3>Kategori İçi Dağılımlar</h3>
        <div class="desc">Her kategorinin kendi içindeki varlık payları (örn. kıymetli madenlerin %50'si altın, %25'i gümüş...)</div>
      </div>
      <div class="pf-alt-grid">
        <?php foreach ($altChart as $i => $c): ?>
        <div class="pf-panel pf-alt-panel">
          <h4><?= e($c['ad']) ?></h4>
          <div class="pf-chart-box sm"><canvas class="ch-alt" data-alt="<?= $i ?>"></canvas></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if ($hedefChart !== null): ?>
      <div class="pf-panel" style="margin-top:22px;">
        <h3>Hedef vs Gerçekleşen Dağılım</h3>
        <div class="desc">Kategoriler için belirlediğiniz hedef portföy payları ile mevcut durumun kıyası</div>
        <div class="pf-chart-box"><canvas id="ch-hedef"></canvas></div>
      </div>
      <?php endif; ?>

      <?php if (count($enIyi) > 0): ?>
      <div class="pf-grid2">
        <div class="pf-panel">
          <h3>En İyi Performans</h3>
          <div class="pf-mover-list">
            <?php foreach ($enIyi as $r): ?>
            <div class="pf-mover">
              <span class="coin" style="--c: <?= e($varlikRenk[(int) $r['id']]) ?>"><?= e($r['kod']) ?></span>
              <span class="pf-mover-ad"><?= e($r['ad']) ?></span>
              <span class="pf-mover-pct <?= $pctClass($r['kzPct']) ?>"><?= e(pf_pct($r['kzPct'])) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="pf-panel">
          <h3>En Kötü Performans</h3>
          <div class="pf-mover-list">
            <?php foreach ($enKotu as $r): ?>
            <div class="pf-mover">
              <span class="coin" style="--c: <?= e($varlikRenk[(int) $r['id']]) ?>"><?= e($r['kod']) ?></span>
              <span class="pf-mover-ad"><?= e($r['ad']) ?></span>
              <span class="pf-mover-pct <?= $pctClass($r['kzPct']) ?>"><?= e(pf_pct($r['kzPct'])) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <?php endif; /* toplamIslem */ ?>
    </div>

    <!-- ===================== VARLIKLAR ===================== -->
    <div data-tab-panel="varliklar" class="<?= $aktifTab === 'varliklar' ? 'active' : '' ?>">
      <div class="pf-toolbar">
        <div class="section-head" style="margin:0;">
          <h3>Varlıklarım</h3>
          <div class="desc">Kıymetli madenler, fonlar, hisseler, kripto ve döviz varlıklarınız. Rozet kodu (BTC, XAU, TUPRS...) grafiklerde ve listelerde ikon olarak kullanılır.</div>
        </div>
        <button type="button" class="btn pf-btn-fit" data-modal-open="modal-varlik" id="btn-yeni-varlik">+ Yeni Varlık</button>
      </div>

      <?php
        /* Aktif ve pasif (arşivlenmiş) satırlar ayrıştırılır. Pasif varlıklar
           bu listede varsayılan olarak GİZLİDİR; "Arşivi göster" ile açılır.
           Hesaplardan çıkarılmazlar — geçmişe dönük katkıları sürer. */
        $aktifRows = array_filter($rows, fn($r) => !empty($r['aktifMi']));
        $pasifRows = array_filter($rows, fn($r) => empty($r['aktifMi']));
        $listeRows = $aktifRows;
      ?>

      <?php if (count($pasifRows)): ?>
      <div class="pf-arsiv-bar">
        <span><strong><?= count($pasifRows) ?></strong> pasif (arşivlenmiş) varlık — kayıtları duruyor, geçmiş rapor ve analizlere katkı vermeye devam ediyor.</span>
        <?php if ($pasifGoster): ?>
          <a href="portfoy?tab=varliklar" class="pf-mini-btn">Arşivi gizle</a>
        <?php else: ?>
          <a href="portfoy?tab=varliklar&amp;pasif=1" class="pf-mini-btn">Arşivi göster</a>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if (empty($listeRows)): ?>
        <div class="empty-state"><?= empty($rows) ? 'Henüz varlık eklemediniz. "+ Yeni Varlık" ile başlayın.' : 'Aktif varlığınız yok — takip ettiğiniz her şey arşivde. Yukarıdan arşivi açıp istediğinizi yeniden aktif edebilirsiniz.' ?></div>
      <?php else: ?>
      <?php
        /* Kategori kategori gruplama: kategori sırası ayarlardaki sıradır; grup içinde
           değeri en yüksek varlık üstte, pozisyonu kalmamış (miktar 0) varlıklar en altta. */
        $vlGruplar = [];
        foreach ($listeRows as $vid => $r) $vlGruplar[(int) $r['tur_id']][$vid] = $r;
        $vlSirali = [];
        foreach ($turler as $tid => $t) if (isset($vlGruplar[$tid])) $vlSirali[$tid] = $vlGruplar[$tid];
        foreach ($vlGruplar as $tid => $g) if (!isset($vlSirali[$tid])) $vlSirali[$tid] = $g;
        $vlToplamDeger = max(1e-9, (float) $top['deger']);
      ?>
      <div class="pf-vl-ara">
        <input type="search" id="vl-ara" class="pf-select" placeholder="Varlık ara (ad veya kod)…" autocomplete="off" data-vl-ara>
        <button type="button" class="pf-mini-btn" data-vl-hepsi="ac">Tümünü aç</button>
        <button type="button" class="pf-mini-btn" data-vl-hepsi="kapat">Tümünü kapat</button>
      </div>
      <div class="pf-vl-bos" id="vl-bos" hidden>Aramanıza uyan varlık yok.</div>

      <?php foreach ($vlSirali as $tid => $grup):
        uasort($grup, function ($a, $b) {
          $ak = $a['miktar'] > 1e-12 ? 0 : 1; $bk = $b['miktar'] > 1e-12 ? 0 : 1;
          return $ak <=> $bk ?: ($b['degerAna'] <=> $a['degerAna']);
        });
        $gDeger = 0.0; $gMaliyet = 0.0; $gKz = 0.0; $gAcik = 0;
        foreach ($grup as $r) {
          if ($r['miktar'] > 1e-12) { $gDeger += $r['degerAna']; $gMaliyet += $r['maliyetAna']; $gKz += $r['kzAna']; $gAcik++; }
        }
        $gPct = $gMaliyet > 1e-9 ? $gKz / $gMaliyet * 100 : null;
        $gTur = $turler[$tid] ?? null;
      ?>
      <details class="pf-grup" open data-vl-grup>
        <summary>
          <span class="pf-grup-nokta" style="--c: <?= e($gTur['renk'] ?? '#64748B') ?>"></span>
          <span class="pf-grup-ad"><?= e($gTur['ad'] ?? 'Diğer') ?>
            <span class="pf-mini muted"><?= (int) $gAcik ?> varlık<?= count($grup) > $gAcik ? ' · ' . (count($grup) - $gAcik) . ' pozisyonsuz' : '' ?></span></span>
          <span class="pf-grup-sag">
            <strong class="mono"><?= e(pf_num($gDeger)) ?> <?= e($anaSembol) ?></strong>
            <span class="pf-mini muted">portföyün %<?= e(pf_num($gDeger / $vlToplamDeger * 100, 1)) ?>'i</span>
            <?php if ($gPct !== null): ?><span class="pf-mini <?= $pctClass($gPct) ?>"><?= $gKz >= 0 ? '+' : '−' ?><?= e(pf_num(abs($gKz))) ?> · <?= e(pf_pct($gPct)) ?></span><?php endif; ?>
          </span>
          <span class="pf-ok" aria-hidden="true">▾</span>
        </summary>
        <div class="pf-vl-liste">
          <?php foreach ($grup as $vid => $r):
            $acikPoz = $r['miktar'] > 1e-12;
            $kes = $r['komisyonAna'] + $r['stopajAna'];
            $bas = pf_basabasFiyat($r);
          ?>
          <details class="pf-vl<?= $acikPoz ? '' : ' kapali' ?>" data-vl data-ara="<?= e(mb_strtolower($r['ad'] . ' ' . $r['kod'], 'UTF-8')) ?>">
            <summary class="pf-vl-satir">
              <span class="coin" style="--c: <?= e($varlikRenk[$vid]) ?>"><?= e($r['kod']) ?></span>
              <span class="pf-vl-kimlik">
                <strong><?= e($r['ad']) ?></strong>
                <span class="pf-mini muted"><?php
                  if ($acikPoz) {
                    echo e(pf_qty($r['miktar'])) . ' adet';
                    if ($r['ortMaliyet'] > 0) echo ' · ort. ' . e(pf_price($r['ortMaliyet'])) . ' ' . e($r['birimKod']);
                    if (!$r['usdBirimli'] && $usdGoster && $r['ortMaliyetUsd'] !== null) {
                      echo ' · ' . ($r['onsCarpan'] ? e(pf_num($r['ortMaliyetUsd'] * $r['onsCarpan'])) . ' ' . e($usdRefKod) . '/ons' : e(pf_price($r['ortMaliyetUsd'])) . ' ' . e($usdRefKod));
                    }
                  } else { echo 'pozisyon yok'; }
                ?></span>
              </span>
              <span class="pf-vl-fiyat">
                <?= $r['fiyat'] > 0 ? e(pf_price($r['fiyat'])) . ' <small>' . e($r['birimKod']) . '</small>' : '—' ?>
                <span class="stale s<?= (int) $r['bayat'] ?>"><?= e(pf_humanAgo($r['fiyatGun'])) ?></span>
              </span>
              <span class="pf-vl-deger">
                <?php if ($acikPoz): ?><strong><?= e(pf_num($r['degerAna'])) ?></strong><small><?= e($anaSembol) ?></small>
                <?php else: ?><strong class="muted">—</strong><small>&nbsp;</small><?php endif; ?>
              </span>
              <span class="pf-vl-kz">
                <?php if ($acikPoz && $r['kzPct'] !== null): ?>
                  <strong class="<?= $pctClass($r['kzPct']) ?>"><?= e(pf_pct($r['kzPct'])) ?></strong>
                  <small class="<?= $pctClass($r['kzPct']) ?>"><?= $r['kzAna'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($r['kzAna']))) ?></small>
                <?php elseif (!$acikPoz && abs($r['gerceklesenKZ']) > 1e-9): ?>
                  <strong class="<?= $r['gerceklesenKZ'] >= 0 ? 'pos' : 'neg' ?>"><?= $r['gerceklesenKZ'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($r['gerceklesenKZ'] * $r['kur']))) ?></strong><small>gerçekleşen</small>
                <?php else: ?><strong class="muted">—</strong><small>&nbsp;</small><?php endif; ?>
              </span>
              <span class="pf-ok" aria-hidden="true">▾</span>
            </summary>

            <div class="pf-vl-panel">
              <div class="pf-vl-izgara">
                <div><span class="l">Miktar</span><span class="v"><?= e(pf_qty($r['miktar'])) ?></span></div>
                <div><span class="l">Ort. maliyet</span><span class="v"><?= $r['ortMaliyet'] > 0 ? e(pf_price($r['ortMaliyet'])) . ' ' . e($r['birimKod']) : '—' ?></span></div>
                <?php if ($acikPoz && $usdGoster): ?>
                <div><span class="l">Ort. maliyet (<?= e($usdRefKod) ?>)</span>
                  <span class="v"><?= $r['ortMaliyetUsd'] !== null ? e(pf_price($r['ortMaliyetUsd'])) . ' ' . e($usdRefKod) : '—' ?></span>
                  <span class="pf-mini muted"><?php
                    if ($r['usdBirimli']) echo 'varlık zaten ' . e($usdRefKod) . ' cinsinden';
                    elseif ($r['ortMaliyetUsd'] === null) echo 'alışların dolar karşılığı girilmemiş';
                    elseif ($r['usdKapsam'] < 0.999) echo 'işlem günü kuru; kalan miktarın %' . e(pf_num($r['usdKapsam'] * 100, 0)) . '\'i için';
                    else echo 'alış günlerindeki kurlarla'; ?></span></div>
                <?php if ($r['guncelUsdBirim'] !== null): ?>
                <div><span class="l">Güncel (<?= e($usdRefKod) ?>/adet)</span>
                  <span class="v"><?= e(pf_price($r['guncelUsdBirim'])) ?> <?= e($usdRefKod) ?></span>
                  <?php if ($r['usdFarkPct'] !== null): ?><span class="pf-mini <?= $pctClass($r['usdFarkPct']) ?>">dolar maliyetine göre <?= e(pf_pct($r['usdFarkPct'])) ?></span><?php endif; ?></div>
                <?php endif; ?>
                <?php if ($r['onsCarpan']): ?>
                <div><span class="l">Ort. maliyet (<?= e($usdRefKod) ?>/ons)</span>
                  <span class="v"><?= $r['ortMaliyetUsd'] !== null ? e(pf_num($r['ortMaliyetUsd'] * $r['onsCarpan'])) . ' ' . e($usdRefKod) : '—' ?></span>
                  <span class="pf-mini muted">1 ons = 31,1035 gr · alış günlerindeki ons fiyatı ort.</span></div>
                <div><span class="l">Güncel ons (<?= e($usdRefKod) ?>)</span>
                  <span class="v"><?= $r['guncelUsdBirim'] !== null ? e(pf_num($r['guncelUsdBirim'] * $r['onsCarpan'])) . ' ' . e($usdRefKod) : '—' ?></span>
                  <?php if ($r['usdFarkPct'] !== null): ?><span class="pf-mini <?= $pctClass($r['usdFarkPct']) ?>">ort. alış onsuna göre <?= e(pf_pct($r['usdFarkPct'])) ?></span><?php endif; ?></div>
                <?php endif; ?>
                <div><span class="l">Toplam maliyet (<?= e($usdRefKod) ?>)</span>
                  <span class="v"><?= $r['maliyetUsd'] > 0 ? e(pf_num($r['maliyetUsd'])) . ' ' . e($usdRefKod) : '—' ?></span></div>
                <?php if ($r['degerUsd'] !== null && $r['degerAna'] > 0): ?>
                <div><span class="l">Değer (<?= e($usdRefKod) ?>)</span>
                  <span class="v"><?= e(pf_num($r['degerUsd'])) ?> <?= e($usdRefKod) ?></span>
                  <span class="pf-mini muted">güncel dolar kuruyla</span></div>
                <?php endif; ?>
                <?php if ($r['kzUsd'] !== null): ?>
                <div><span class="l"><?= e($usdRefKod) ?> bazında K/Z</span>
                  <span class="v <?= $pctClass($r['kzUsdPct']) ?>"><?= $r['kzUsd'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($r['kzUsd']))) ?> <small><?= e(pf_pct($r['kzUsdPct'])) ?></small></span></div>
                <?php endif; ?>
                <?php if (!$r['usdBirimli'] && $r['ortAlisKuru'] !== null): ?>
                <div><span class="l">Ort. alış kuru</span>
                  <span class="v"><?= e(pf_price($r['ortAlisKuru'])) ?> <?= e($anaSembol) ?>/<?= e($usdRefKod) ?></span>
                  <span class="pf-mini muted">şimdi <?= e(pf_price($usdKur)) ?></span></div>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($acikPoz && (int) $r['para_birimi_id'] !== $anaId && $r['ortMaliyetAnaTarihli'] !== null): ?>
                <div><span class="l">Ort. maliyet (<?= e($anaKod) ?>, işlem günü)</span>
                  <span class="v"><?= e(pf_price($r['ortMaliyetAnaTarihli'])) ?> <?= e($anaSembol) ?></span>
                  <span class="pf-mini muted">güncel kurla değil, alış günü kuruyla</span></div>
                <?php endif; ?>
                <div><span class="l">Güncel fiyat</span><span class="v"><?= $r['fiyat'] > 0 ? e(pf_price($r['fiyat'])) . ' ' . e($r['birimKod']) : '—' ?></span>
                  <span class="stale s<?= (int) $r['bayat'] ?>"><?= e(pf_humanAgo($r['fiyatGun'])) ?></span>
                  <?php if (!empty($r['esikOzel'])): ?><span class="pf-mini muted">eşik: <?= (int) $r['esikUyari'] ?>/<?= (int) $r['esikKritik'] ?> gün</span><?php endif; ?></div>
                <div><span class="l">Değer (<?= e($anaKod) ?>)</span><span class="v"><?= $r['degerAna'] > 0 ? e(pf_num($r['degerAna'])) : '—' ?></span>
                  <?php if (!empty($r['bagli_para_birimi_id'])): ?><span class="pf-mini muted"><?= e($birimler[(int) $r['bagli_para_birimi_id']]['kod'] ?? '?') ?> kuruna bağlı</span><?php endif; ?></div>
                <div><span class="l">Açık K/Z</span><span class="v <?= $pctClass($r['kzPct']) ?>"><?= $r['kzPct'] !== null ? ($r['kzAna'] >= 0 ? '+' : '−') . e(pf_num(abs($r['kzAna']))) . ' <small>' . e(pf_pct($r['kzPct'])) . '</small>' : '—' ?></span></div>
                <div><span class="l">Gerçekleşen K/Z</span><span class="v <?= $r['gerceklesenKZ'] >= 0 ? 'pos' : 'neg' ?>"><?= abs($r['gerceklesenKZ']) > 1e-9 ? ($r['gerceklesenKZ'] >= 0 ? '+' : '−') . e(pf_num(abs($r['gerceklesenKZ'] * $r['kur']))) : '—' ?></span></div>
                <?php if ($kes > 1e-9): ?>
                <div><span class="l">Kesinti (bozdurunca)</span><span class="v neg">−<?= e(pf_num($kes)) ?></span>
                  <span class="pf-mini muted"><?php
                    $par = [];
                    if ($r['komisyonOran'] > 0) $par[] = 'kom. %' . e(pf_price((float) $r['komisyonOran']));
                    if ($r['stopajOran'] > 0)   $par[] = 'stopaj %' . e(pf_price((float) $r['stopajOran']));
                    echo implode(' · ', $par); ?></span></div>
                <div><span class="l">Net (elinize geçen)</span><span class="v"><strong><?= e(pf_num($r['eleGecenAna'])) ?></strong></span>
                  <?php if ($r['kzNetPct'] !== null): ?><span class="pf-mini <?= $pctClass($r['kzNetPct']) ?>">net <?= e(pf_pct($r['kzNetPct'])) ?></span><?php endif; ?></div>
                <?php if ($bas !== null): ?>
                <div><span class="l">Başabaş fiyatı</span><span class="v"><?= e(pf_price($bas)) ?> <?= e($r['birimKod']) ?></span></div>
                <?php endif; ?>
                <?php endif; ?>
                <div><span class="l">İşlem sayısı</span><span class="v"><?= (int) $r['islemSayisi'] ?></span></div>
              </div>
              <div class="pf-vl-btnlar">
                <button type="button" class="pf-mini-btn vurgu" data-islem-yeni="<?= $vid ?>">+ İşlem</button>
                <a class="pf-mini-btn" href="portfoy?tab=islemler&amp;varlik=<?= $vid ?>">İşlem geçmişi</a>
                <button type="button" class="pf-mini-btn" data-varlik-duzenle
                  data-id="<?= $vid ?>" data-ad="<?= e($r['ad']) ?>" data-kod="<?= e($r['kod']) ?>"
                  data-tur="<?= (int) $r['tur_id'] ?>" data-birim="<?= (int) $r['para_birimi_id'] ?>"
                  data-bagli="<?= (int) ($r['bagli_para_birimi_id'] ?? 0) ?>" data-renk="<?= e($r['renk'] ?? '') ?>"
                  data-fiyat="<?= e($r['guncel_fiyat']) ?>" data-notlar="<?= e($r['notlar'] ?? '') ?>"
                  data-komisyon="<?= e($r['komisyon_oran'] ?? '') ?>" data-stopaj="<?= e($r['stopaj_oran'] ?? '') ?>"
                  data-uyari="<?= e((string) ($r['uyari_gun'] ?? '')) ?>" data-kritik="<?= e((string) ($r['kritik_gun'] ?? '')) ?>">Düzenle</button>
                <?php if ($r['miktar'] <= 1e-9): ?>
                <form method="POST" action="portfoy" class="pf-inline" data-confirm="'<?= e($r['ad']) ?>' pasife alınacak (ARŞİV). Hiçbir kaydı silinmez: geçmiş işlemleri, gerçekleşen kâr/zararı ve raporlara katkısı aynen kalır. Yalnızca listelerde, fiyat güncellemede ve yeni işlem seçiminde görünmez olur. Devam edilsin mi?">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="varlik_durum">
                  <input type="hidden" name="aktif" value="0">
                  <input type="hidden" name="varlik_id" value="<?= $vid ?>">
                  <button type="submit" class="pf-mini-btn">Pasife Al</button>
                </form>
                <?php else: ?>
                <button type="button" class="pf-mini-btn" disabled title="Elinizde hâlâ pozisyon var; yalnızca tamamı satılmış varlıklar pasife alınabilir.">Pasife Al</button>
                <?php endif; ?>
                <form method="POST" action="portfoy" class="pf-inline" data-confirm="'<?= e($r['ad']) ?>' varlığı, TÜM işlemleri ve fiyat geçmişiyle birlikte KALICI olarak silinecek. Geçmiş verilerinizi korumak istiyorsanız bunun yerine 'Pasife Al' düğmesini kullanın. Emin misiniz?">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="varlik_sil">
                  <input type="hidden" name="varlik_id" value="<?= $vid ?>">
                  <button type="submit" class="pf-mini-btn danger">Sil</button>
                </form>
              </div>
            </div>
          </details>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
      <?php endif; ?>

      <?php if ($pasifGoster && count($pasifRows)): ?>
      <div class="section-head">
        <h3>Arşiv — Pasif Varlıklar</h3>
        <div class="desc">Artık takip etmediğiniz ama geçmişini sakladığınız varlıklar. Bu varlıklar fiyat güncelleme ekranında ve yeni işlem seçiminde çıkmaz; buna karşılık gerçekleşen kâr/zararları, işlem geçmişleri ve geçmiş tarih raporlarındaki payları olduğu gibi korunur.</div>
      </div>
      <div class="log-table-wrap">
        <table class="log-table pf-table">
          <thead><tr>
            <th>Varlık</th><th>Kategori</th><th class="r">İşlem</th><th class="r">Gerçekleşen K/Z (<?= e($anaKod) ?>)</th><th>Son işlem</th><th></th>
          </tr></thead>
          <tbody>
            <?php foreach ($pasifRows as $vid => $r):
              $sonTx = !empty($islemlerG[$vid]) ? end($islemlerG[$vid])['tarih'] : null; ?>
            <tr class="pf-pasif-satir">
              <td>
                <span class="coin" style="--c: <?= e($varlikRenk[$vid]) ?>"><?= e($r['kod']) ?></span>
                <span class="pf-varlik-ad"><?= e($r['ad']) ?></span>
                <span class="badge">pasif</span>
              </td>
              <td><span class="chip" style="--c: <?= e($r['turRenk']) ?>"><?= e($r['turAd']) ?></span></td>
              <td class="r"><?= (int) $r['islemSayisi'] ?></td>
              <td class="r"><span class="<?= $r['gerceklesenKZ'] >= 0 ? 'pos' : 'neg' ?>"><?= e(pf_num($r['gerceklesenKZ'] * $r['kur'])) ?></span></td>
              <td><?= $sonTx ? e(date('d.m.Y', strtotime($sonTx))) : '—' ?></td>
              <td class="r pf-actions">
                <form method="POST" action="portfoy" class="pf-inline">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="varlik_durum">
                  <input type="hidden" name="aktif" value="1">
                  <input type="hidden" name="varlik_id" value="<?= $vid ?>">
                  <button type="submit" class="pf-mini-btn vurgu">Yeniden Aktif Et</button>
                </form>
                <form method="POST" action="portfoy" class="pf-inline" data-confirm="'<?= e($r['ad']) ?>' varlığı, TÜM işlemleri ve fiyat geçmişiyle birlikte KALICI olarak silinecek. Emin misiniz?">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="varlik_sil">
                  <input type="hidden" name="varlik_id" value="<?= $vid ?>">
                  <button type="submit" class="pf-mini-btn danger">Sil</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <div class="pf-note">Döviz/nakit varlıkları (dolar, euro...) eklerken "fiyatı döviz kuruna bağla" seçeneğini kullanın: kuru Fiyatlar sekmesinden güncellediğinizde varlık değeri de otomatik güncellenir.
      <br><strong>Silmek yerine pasife alın:</strong> bir varlığı sildiğinizde ona ait tüm işlemler ve fiyat geçmişi de gider. Artık tutmadığınız ama geçmişini kaybetmek istemediğiniz varlıklar için <em>Pasife Al</em> düğmesini kullanın — varlık listelerden kalkar, geçmiş verileriniz yerinde kalır. (Yalnızca elinizde kalmamış, tamamı satılmış varlıklar pasife alınabilir.)</div>
    </div>

    <!-- ===================== İŞLEMLER ===================== -->
    <div data-tab-panel="islemler" class="<?= $aktifTab === 'islemler' ? 'active' : '' ?>">
      <div class="pf-toolbar">
        <div class="section-head" style="margin:0;">
          <h3>Alış / Satış İşlemleri</h3>
          <div class="desc">Kâr/zarar, ağırlıklı ortalama maliyet ve kıyas hesapları bu kayıtlardan türetilir.</div>
        </div>
        <button type="button" class="btn pf-btn-fit" data-modal-open="modal-islem" id="btn-yeni-islem">+ Yeni İşlem</button>
      </div>

      <form method="GET" action="portfoy" class="pf-filter pf-tx-filtre">
        <input type="hidden" name="tab" value="islemler">
        <label for="filtre-varlik">Varlık:</label>
        <select name="varlik" id="filtre-varlik">
          <option value="0">Tümü</option>
          <?php foreach ($varliklar as $vid => $v): ?>
            <option value="<?= $vid ?>" <?= $filtreVarlik === $vid ? 'selected' : '' ?>><?= e($v['kod'] . ' — ' . $v['ad'] . (pf_aktifMi($v) ? '' : ' (pasif)')) ?></option>
          <?php endforeach; ?>
        </select>
        <label for="filtre-itip">Tür:</label>
        <select name="itip" id="filtre-itip" data-otomatik-gonder>
          <option value="">Alış + Satış</option>
          <option value="alis" <?= $filtreTip === 'alis' ? 'selected' : '' ?>>Yalnız alışlar</option>
          <option value="satis" <?= $filtreTip === 'satis' ? 'selected' : '' ?>>Yalnız satışlar</option>
        </select>
        <span class="pf-mini muted pf-tx-toplam">Gerçekleşen K/Z toplamı:
          <strong class="<?= $top['gerceklesenAna'] >= 0 ? 'pos' : 'neg' ?>"><?= e(pf_num($top['gerceklesenAna'])) ?> <?= e($anaSembol) ?></strong>
        </span>
      </form>

      <?php if (empty($islemListesi)): ?>
        <div class="empty-state">Henüz işlem kaydı yok. "+ Yeni İşlem" ile ilk alışınızı girin.</div>
      <?php else: ?>
      <?php
        /* Ay ay gruplama (en yeni üstte). Ay başlığında: alış / satış toplamı ve o aydaki gerçekleşen K/Z. */
        $txAylar = [];
        foreach ($islemListesi as $t) {
          $tv = $varliklar[(int) $t['varlik_id']] ?? null;
          $kurT = ($tv === null) ? 1.0 : (!empty($tv['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $tv['para_birimi_id']));
          $anaT = $t['karsilik_ana'] !== null ? (float) $t['karsilik_ana'] : (float) $t['miktar'] * (float) $t['birim_fiyat'] * $kurT;
          $ym = substr($t['tarih'], 0, 7);
          if (!isset($txAylar[$ym])) $txAylar[$ym] = ['liste' => [], 'alis' => 0.0, 'satis' => 0.0, 'kz' => 0.0, 'adet' => 0];
          $txAylar[$ym]['liste'][] = $t;
          $txAylar[$ym]['adet']++;
          if ($t['tip'] === 'alis') $txAylar[$ym]['alis'] += $anaT;
          else {
            $txAylar[$ym]['satis'] += $anaT;
            $dd = $islemDetay[(int) $t['id']] ?? null;
            if ($dd) $txAylar[$ym]['kz'] += $dd['kzAna'] ?? ($dd['kzKendi'] * $kurT);
          }
        }
      ?>
      <?php foreach ($txAylar as $ym => $ay): [$yy, $mm] = explode('-', $ym); ?>
      <div class="pf-tx-ay">
        <div class="pf-tx-ay-baslik">
          <strong><?= e($ayAdlari[(int) $mm]) ?> <?= e($yy) ?></strong>
          <span class="pf-mini muted"><?= (int) $ay['adet'] ?> işlem</span>
          <span class="pf-tx-ay-ozet">
            <?php if ($ay['alis'] > 0): ?><span class="pf-mini muted">alış <b><?= e(pf_num($ay['alis'], 0)) ?></b></span><?php endif; ?>
            <?php if ($ay['satis'] > 0): ?><span class="pf-mini muted">satış <b><?= e(pf_num($ay['satis'], 0)) ?></b></span>
              <span class="pf-mini <?= $ay['kz'] >= 0 ? 'pos' : 'neg' ?>">gerçekleşen <b><?= $ay['kz'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($ay['kz']), 0)) ?></b></span><?php endif; ?>
          </span>
        </div>

        <?php foreach ($ay['liste'] as $t):
          $tv = $varliklar[(int) $t['varlik_id']] ?? null;
          $vidT = (int) $t['varlik_id'];
          $dd = $islemDetay[(int) $t['id']] ?? null;
          $satis = $t['tip'] === 'satis';
          $tutar = (float) $t['miktar'] * (float) $t['birim_fiyat'];
          $birimKodT = $tv ? ($birimler[(int) $tv['para_birimi_id']]['kod'] ?? '') : '';
          $kurT = ($tv === null) ? 1.0 : (!empty($tv['bagli_para_birimi_id']) ? 1.0 : pf_kur($birimler, $ayarlar, (int) $tv['para_birimi_id']));
          $farkliBirim = $tv && empty($tv['bagli_para_birimi_id']) && (int) $tv['para_birimi_id'] !== $anaId;
          // Satırdaki sonuç: ana birim K/Z (karşılık varsa) yoksa kendi birimi
          $kzGoster = null; $kzPctGoster = null; $kzBirim = $anaSembol; $kzYaklasik = false;
          if ($satis && $dd) {
            if ($dd['kzAna'] !== null) { $kzGoster = $dd['kzAna']; $kzPctGoster = $dd['kzAnaPct']; $kzYaklasik = (bool) $dd['maliyetTahmini'] || (bool) $dd['gelirTahmini']; }
            else { $kzGoster = $dd['kzKendi']; $kzPctGoster = $dd['kzKendiPct']; $kzBirim = $birimKodT; }
          }
          $kzSinif = $kzGoster === null ? '' : ($kzGoster >= 0 ? 'kar' : 'zarar');
        ?>
        <details class="pf-tx pf-tx-<?= e($t['tip']) ?> <?= $kzSinif ?>" id="islem-<?= (int) $t['id'] ?>">
          <summary class="pf-tx-satir">
            <span class="pf-tx-tarih"><b><?= e(date('d', strtotime($t['tarih']))) ?></b><small><?= e($kisaAy[(int) date('n', strtotime($t['tarih']))]) ?></small></span>
            <span class="pf-tx-kimlik">
              <span class="coin sm" style="--c: <?= e($varlikRenk[$vidT] ?? '#64748B') ?>"><?= e($tv['kod'] ?? '?') ?></span>
              <span class="pf-tx-ad"><?= e($tv['ad'] ?? '—') ?>
                <span class="pf-mini muted"><?= e(pf_qty((float) $t['miktar'])) ?> × <?= e(pf_price((float) $t['birim_fiyat'])) ?> <?= e($birimKodT) ?></span></span>
            </span>
            <span class="badge <?= $satis ? 'pf-tip-satis' : 'gold pf-tip-alis' ?>"><?= $satis ? 'Satış' : 'Alış' ?></span>
            <span class="pf-tx-tutar">
              <strong class="mono"><?= e(pf_num($tutar)) ?></strong><small><?= e($birimKodT) ?></small>
              <?php if ($farkliBirim && $t['karsilik_ana'] !== null): ?><small class="muted">≈ <?= e(pf_num((float) $t['karsilik_ana'])) ?> <?= e($anaSembol) ?></small><?php endif; ?>
            </span>
            <span class="pf-tx-sonuc-chip">
              <?php if ($kzGoster !== null): ?>
                <span class="pf-kz-chip <?= $kzSinif ?>">
                  <b><?= $kzGoster >= 0 ? '▲ +' : '▼ −' ?><?= e(pf_num(abs($kzGoster))) ?> <?= e($kzBirim) ?></b>
                  <?php if ($kzPctGoster !== null): ?><small><?= e(pf_pct($kzPctGoster)) ?><?= $kzYaklasik ? ' ~' : '' ?></small><?php endif; ?>
                </span>
              <?php else: ?><span class="pf-mini muted"><?= $satis ? '' : 'maliyet' ?></span><?php endif; ?>
            </span>
            <span class="pf-tx-detay-dugme"><span class="y">Detay</span><span class="pf-ok" aria-hidden="true">▾</span></span>
          </summary>

          <div class="pf-tx-panel">
          <?php if ($satis && $dd): ?>
            <?php
              $kapandiYazi = $dd['kapandi'] ? 'Pozisyon tamamen kapandı' : 'Kısmi satış — elde ' . pf_qty($dd['miktarSonra']) . ' adet kaldı';
            ?>
            <div class="pf-tx-sonuc <?= $kzSinif ?>">
              <div class="b">
                <?php if ($kzGoster === null): ?>Sonuç hesaplanamadı
                <?php else: ?><?= $kzGoster >= 0 ? 'Bu satış KÂRLA kapandı' : 'Bu satış ZARARLA kapandı' ?><?php endif; ?>
              </div>
              <?php if ($kzGoster !== null): ?>
              <div class="v mono"><?= $kzGoster >= 0 ? '+' : '−' ?><?= e(pf_num(abs($kzGoster))) ?> <?= e($kzBirim) ?>
                <?php if ($kzPctGoster !== null): ?><span class="p"><?= e(pf_pct($kzPctGoster)) ?></span><?php endif; ?></div>
              <?php endif; ?>
              <div class="pf-mini"><?= e($kapandiYazi) ?><?= $kzYaklasik ? ' · bazı karşılıklar güncel kurla tahmin edildi' : '' ?></div>
            </div>
            <?php if ($dd['uyari']): ?><div class="pf-note" style="margin-top:8px;"><?= e($dd['uyari']) ?></div><?php endif; ?>

            <div class="pf-tx-izgara">
              <div><span class="l">Ortalama maliyet</span><span class="v"><?= $dd['ortMaliyet'] > 0 ? e(pf_price($dd['ortMaliyet'])) . ' ' . e($birimKodT) : '—' ?></span></div>
              <div><span class="l">Satış fiyatı</span><span class="v"><?= e(pf_price((float) $t['birim_fiyat'])) ?> <?= e($birimKodT) ?></span></div>
              <div><span class="l">Fiyat getirisi<?= $farkliBirim ? ' (' . e($birimKodT) . ')' : '' ?></span>
                <span class="v <?= $pctClass($dd['kzKendiPct']) ?>"><?= e(pf_pct($dd['kzKendiPct'])) ?></span></div>
              <?php if ($farkliBirim && $dd['kzAnaPct'] !== null): ?>
              <div><span class="l"><?= e($anaKod) ?> getirisi (kur dahil)</span><span class="v <?= $pctClass($dd['kzAnaPct']) ?>"><?= e(pf_pct($dd['kzAnaPct'])) ?></span></div>
              <?php endif; ?>
              <div><span class="l">Satış geliri (<?= e($anaKod) ?>)</span><span class="v"><?= e(pf_num($dd['gelirAna'])) ?></span></div>
              <div><span class="l">Satılanın maliyeti (<?= e($anaKod) ?>)</span><span class="v"><?= $dd['maliyetAna'] !== null ? e(pf_num($dd['maliyetAna'])) : '—' ?></span></div>
              <div><span class="l">Elde tutma süresi</span><span class="v"><?= $dd['gun'] !== null ? e(an_sure_kisa($dd['gun'])) : '—' ?></span>
                <?php if ($dd['ortAlisTs']): ?><span class="pf-mini muted">ort. alış <?= e(date('d.m.Y', (int) $dd['ortAlisTs'])) ?></span><?php endif; ?></div>
              <?php if ($dd['yillik'] !== null): ?>
              <div><span class="l">Yıllıklandırılmış</span><span class="v <?= $pctClass($dd['yillik']) ?>"><?= e(pf_pct($dd['yillik'])) ?></span><span class="pf-mini muted">bileşik, tahmini</span></div>
              <?php endif; ?>
            </div>

            <h4 class="pf-tx-h">Neye karşı nasıl durumdasınız?</h4>
            <div class="pf-tx-kiyaslar">
              <?php
                $kiyasKartlar = [
                  'enf'   => ['Enflasyona karşı', 'Enflasyon', 'enflasyonu geçtiniz', 'enflasyonun gerisinde kaldınız'],
                  'usd'   => ['Dolara karşı', 'Dolar', 'dolardan daha kazançlı oldunuz', 'dolar almak daha kârlı olurdu'],
                  'altin' => ['Altına karşı', 'Altın', 'altından daha kazançlı oldunuz', 'altın almak daha kârlı olurdu'],
                ];
                foreach ($kiyasKartlar as $kk => [$kBaslik, $kAd, $iyiYazi, $kotuYazi]):
                  $kv = $dd['kiyas'][$kk] ?? null;
              ?>
              <div class="pf-kiyas-kart<?= ($kv && isset($kv['fark'])) ? ($kv['fark'] >= 0 ? ' iyi' : ' kotu') : ' yok' ?>">
                <div class="h"><?= e($kBaslik) ?></div>
                <?php if ($kv && isset($kv['fark'])): ?>
                  <div class="b mono"><?= $kv['farkPct'] !== null ? e(pf_pct($kv['farkPct'])) : '—' ?></div>
                  <div class="s"><?= $kv['fark'] >= 0 ? '✓ ' . e($iyiYazi) : '✗ ' . e($kotuYazi) ?></div>
                  <div class="d">
                    <?= e($kAd) ?> aynı sürede <b><?= e(pf_pct($kv['degisim'])) ?></b>
                    <?php if (isset($kv['kurAl'])): ?>(<?= e(pf_price($kv['kurAl'])) ?> → <?= e(pf_price($kv['kurSat'])) ?> <?= e($anaSembol) ?>)<?php endif; ?>.
                    Aynı parayla <?= $kk === 'enf' ? 'alım gücünü korumak için gereken' : 'o gün ' . mb_strtolower($kAd, 'UTF-8') . ' alsaydınız' ?>:
                    <b><?= e(pf_num($kv['alt'])) ?> <?= e($anaSembol) ?></b>; gerçekte <b><?= e(pf_num($dd['gelirAna'])) ?></b>
                    (<span class="<?= $kv['fark'] >= 0 ? 'pos' : 'neg' ?>"><?= $kv['fark'] >= 0 ? '+' : '−' ?><?= e(pf_num(abs($kv['fark']))) ?></span>).
                    <?php if (isset($kv['birimAl'])): ?><br><?= $kk === 'usd' ? e(pf_num($kv['birimAl'])) . ' $ → ' . e(pf_num($kv['birimSat'])) . ' $' : e(pf_num($kv['birimAl'], 3)) . ' gr → ' . e(pf_num($kv['birimSat'], 3)) . ' gr' ?><?php endif; ?>
                  </div>
                <?php else: ?>
                  <div class="b mono">—</div>
                  <div class="d"><?= $kv && isset($kv['yok']) ? e($kv['yok']) : 'Hesaplanamadı: bu işlemin veya alışlarının işlem anı karşılıkları eksik ya da tahmini. İşlemi "Düzenle" ile açıp o günkü dolar kuru / altın fiyatını girin.' ?></div>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div class="pf-tx-izgara">
              <div><span class="l">İşlem tutarı</span><span class="v"><?= e(pf_num($tutar)) ?> <?= e($birimKodT) ?></span></div>
              <div><span class="l">Karşılık (<?= e($anaKod) ?>)</span><span class="v"><?= $t['karsilik_ana'] !== null ? e(pf_num((float) $t['karsilik_ana'])) : '—' ?></span></div>
              <div><span class="l">Karşılık (<?= e($usdRefKod) ?>)</span><span class="v"><?= $t['karsilik_usd'] !== null ? e(pf_num((float) $t['karsilik_usd'])) : '—' ?></span></div>
              <div><span class="l">Karşılık (gr altın)</span><span class="v"><?= $t['karsilik_altin'] !== null ? e(pf_num((float) $t['karsilik_altin'], 4)) : '—' ?></span></div>
              <?php if ($dd): ?>
              <div><span class="l">İşlem sonrası elde</span><span class="v"><?= e(pf_qty($dd['miktarSonra'])) ?></span></div>
              <div><span class="l">Ort. maliyet (sonrası)</span><span class="v"><?= e(pf_price($dd['ortSonra'])) ?> <?= e($birimKodT) ?></span></div>
              <?php endif; ?>
              <?php if ($tv && ($rows[$vidT]['fiyat'] ?? 0) > 0 && (float) $t['birim_fiyat'] > 0):
                $buPct = ($rows[$vidT]['fiyat'] / (float) $t['birim_fiyat'] - 1) * 100; ?>
              <div><span class="l">Güncel fiyata göre</span><span class="v <?= $pctClass($buPct) ?>"><?= e(pf_pct($buPct)) ?></span>
                <span class="pf-mini muted">alış fiyatından bugüne</span></div>
              <?php endif; ?>
            </div>
          <?php endif; ?>

            <?php $ig = pf_islemGunuOzet($t); if ($usdGoster && ($ig['usd'] !== null || $ig['kur'] !== null)): ?>
            <h4 class="pf-tx-h">İşlem günü değerleri</h4>
            <div class="pf-tx-izgara">
              <?php if ($ig['usd'] !== null): ?>
              <div><span class="l">Dolar karşılığı</span><span class="v"><?= e(pf_num($ig['usd'])) ?> <?= e($usdRefKod) ?></span></div>
              <div><span class="l">1 adet (<?= e($usdRefKod) ?>)</span><span class="v"><?= e(pf_price($ig['birimUsd'])) ?> <?= e($usdRefKod) ?></span></div>
              <?php endif; ?>
              <?php if ($ig['kur'] !== null): ?>
              <div><span class="l">Dolar kuru (o gün)</span><span class="v"><?= e(pf_price($ig['kur'])) ?> <?= e($anaSembol) ?></span></div>
              <?php endif; ?>
              <?php if ($ig['gramTl'] !== null): ?>
              <div><span class="l">Gram altın (o gün)</span><span class="v"><?= e(pf_price($ig['gramTl'])) ?> <?= e($anaSembol) ?></span>
                <?php if ($ig['gramUsd'] !== null): ?><span class="pf-mini muted"><?= e(pf_price($ig['gramUsd'])) ?> <?= e($usdRefKod) ?>/gr</span><?php endif; ?></div>
              <?php endif; ?>
              <?php if ($ig['ons'] !== null): ?>
              <div><span class="l">Ons altın (o gün)</span><span class="v"><?= e(pf_num($ig['ons'])) ?> <?= e($usdRefKod) ?></span>
                <span class="pf-mini muted">1 ons = 31,1035 gr</span></div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($t['notlar'])): ?><div class="pf-mini muted" style="margin-top:8px;">Not: <?= e($t['notlar']) ?></div><?php endif; ?>
            <div class="pf-tx-btnlar">
              <button type="button" class="pf-mini-btn" data-islem-duzenle
                data-id="<?= (int) $t['id'] ?>" data-varlik="<?= (int) $t['varlik_id'] ?>" data-tip="<?= e($t['tip']) ?>"
                data-miktar="<?= e($t['miktar']) ?>" data-fiyat="<?= e($t['birim_fiyat']) ?>" data-tarih="<?= e($t['tarih']) ?>"
                data-kana="<?= e($t['karsilik_ana'] ?? '') ?>" data-kusd="<?= e($t['karsilik_usd'] ?? '') ?>"
                data-kaltin="<?= e($t['karsilik_altin'] ?? '') ?>" data-notlar="<?= e($t['notlar'] ?? '') ?>">Düzenle</button>
              <form method="POST" action="portfoy" class="pf-inline" data-confirm="Bu işlem kaydı silinecek. Emin misiniz?">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="islem_sil">
                <input type="hidden" name="islem_id" value="<?= (int) $t['id'] ?>">
                <button type="submit" class="pf-mini-btn danger">Sil</button>
              </form>
            </div>
          </div>
        </details>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
      <?php if (count($islemListesi) >= 500): ?><div class="pf-mini muted" style="margin:8px 2px;">En yeni 500 işlem gösteriliyor; daha eskilere ulaşmak için varlık filtresini kullanın.</div><?php endif; ?>
      <?php endif; ?>
      <div class="pf-note">Karşılık sütunu, işlem tutarının <em>işlem anındaki</em> ana para birimi / dolar / gram altın karşılığıdır; altına ve dolara karşı kıyasların temelini oluşturur. Geçmiş tarihli işlem girerken, işlem formundaki "Gelişmiş" bölümüne yalnızca <em>o tarihteki</em> dolar kurunu ve gram altın fiyatını yazmanız yeterlidir; karşılıkları sistem otomatik hesaplar.</div>
    </div>

    <!-- ===================== FİYATLAR ===================== -->
    <div data-tab-panel="fiyatlar" class="<?= $aktifTab === 'fiyatlar' ? 'active' : '' ?>">

      <div class="section-head">
        <h3>Uzun Süredir Güncellenmeyenler</h3>
        <div class="desc"><?= $uyariGun ?> günden eski fiyat/kurlar uyarı, <?= $kritikGun ?> günden eskiler kritik olarak işaretlenir (genel eşikler Veriler &amp; Ayarlar sekmesinden değiştirilebilir). Nadiren fiyatı değişen varlıklar için <strong>Varlıklar &gt; Düzenle</strong> ekranından o varlığa özel bir hatırlatma süresi (örn. 30 gün uyarı / 180 gün kritik) verebilirsiniz; boş bırakılan varlıklar genel eşiğe bağlı kalır.</div>
      </div>
      <div class="log-table-wrap">
        <?php if (empty($bayatlar)): ?>
          <div class="empty-state">Harika — tüm fiyatlar ve kurlar güncel görünüyor.</div>
        <?php else: ?>
        <table class="log-table pf-table">
          <thead><tr><th>Tür</th><th>Kalem</th><th class="r">Mevcut Değer</th><th>Durum</th></tr></thead>
          <tbody>
            <?php foreach ($bayatlar as $b): ?>
            <tr>
              <td><?= e($b['tip']) ?></td>
              <td><span class="coin sm" style="--c: <?= e($b['renk']) ?>"><?= e($b['kod']) ?></span> <?= e($b['ad']) ?></td>
              <td class="r"><?= e($b['deger']) ?></td>
              <td><span class="stale s<?= (int) $b['seviye'] ?>"><?= e(pf_humanAgo($b['gun'])) ?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>

      <form method="POST" action="portfoy">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="fiyat_toplu">

        <div class="section-head">
          <h3>Döviz Kurlarını Güncelle</h3>
          <div class="desc">1 birimin <?= e($anaKod) ?> karşılığını girin. Değişmeyenleri boş bırakın; fiyat aynı kalsa bile "bugün kontrol ettim" demek için aynı değeri yazabilirsiniz.</div>
        </div>
        <div class="log-table-wrap">
          <table class="log-table pf-table">
            <thead><tr><th>Birim</th><th class="r">Mevcut Kur (<?= e($anaKod) ?>)</th><th>Son Güncelleme</th><th class="r">Yeni Kur</th></tr></thead>
            <tbody>
              <?php $kurSatir = 0; foreach ($birimler as $bid => $b): if ($bid === $anaId) continue; $kurSatir++;
                $gun = pf_daysSince($b['kur_guncelleme']); $sev = pf_staleLevel($gun, $uyariGun, $kritikGun); ?>
              <tr>
                <td><span class="coin sm" style="--c:#0E9384"><?= e($b['kod']) ?></span> <?= e($b['ad']) ?></td>
                <td class="r"><?= (float) $b['kur'] > 0 ? e(pf_price((float) $b['kur'])) : '<span class="neg">girilmedi</span>' ?></td>
                <td><span class="stale s<?= $sev ?>"><?= e(pf_humanAgo($gun)) ?></span></td>
                <td class="r"><input type="text" inputmode="decimal" class="cell-input" name="kur[<?= $bid ?>]" placeholder="<?= (float) $b['kur'] > 0 ? e(pf_price((float) $b['kur'])) : 'örn. 41,25' ?>" autocomplete="off"></td>
              </tr>
              <?php endforeach; if ($kurSatir === 0): ?>
              <tr><td colspan="4" class="empty-state">Ana birim dışında para birimi yok. Veriler &amp; Ayarlar sekmesinden ekleyebilirsiniz.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div class="section-head">
          <h3>Varlık Fiyatlarını Güncelle</h3>
          <div class="desc">Her varlığın birim fiyatını kendi para biriminde girin. Döviz kuruna bağlı varlıklar bu listede yer almaz — onlar yukarıdaki kurlarla birlikte güncellenir.</div>
        </div>
        <div class="log-table-wrap">
          <table class="log-table pf-table">
            <thead><tr><th>Varlık</th><th class="r">Mevcut Fiyat</th><th>Son Güncelleme</th><th class="r">Yeni Fiyat</th></tr></thead>
            <tbody>
              <?php $fSatir = 0; foreach ($rows as $vid => $r):
                if (!empty($r['bagli_para_birimi_id'])) continue;
                if (empty($r['aktifMi'])) continue;   /* pasif varlık fiyat güncellemede çıkmaz */
                $fSatir++; ?>
              <tr>
                <td><span class="coin sm" style="--c: <?= e($varlikRenk[$vid]) ?>"><?= e($r['kod']) ?></span> <?= e($r['ad']) ?></td>
                <td class="r"><?= $r['fiyat'] > 0 ? e(pf_price($r['fiyat'])) . ' <span class="pf-mini muted">' . e($r['birimKod']) . '</span>' : '<span class="neg">girilmedi</span>' ?></td>
                <td><span class="stale s<?= (int) $r['bayat'] ?>"><?= e(pf_humanAgo($r['fiyatGun'])) ?></span></td>
                <td class="r"><input type="text" inputmode="decimal" class="cell-input" name="fiyat[<?= $vid ?>]" placeholder="<?= $r['fiyat'] > 0 ? e(pf_price($r['fiyat'])) : e($r['birimKod']) ?>" autocomplete="off"></td>
              </tr>
              <?php endforeach; if ($fSatir === 0): ?>
              <tr><td colspan="4" class="empty-state">Fiyatı elle girilen aktif varlık yok.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div style="margin-top:16px;"><button type="submit" class="btn pf-btn-fit">Girilen Fiyatları Kaydet</button></div>
      </form>
    </div>

    <!-- ===================== ANALİZ ===================== -->
    <div data-tab-panel="analiz" class="<?= $aktifTab === 'analiz' ? 'active' : '' ?>">

      <div class="section-head">
        <h3>Kıyas Mekanizması — Portföy Toplamı</h3>
        <div class="desc">
          Yatırımlarınız altına ya da dolara karşı / enflasyon karşısında ne durumda?<?= $altinRefAd ? ' Altın referansı: ' . e($altinRefAd) . '.' : '' ?>
          Güncel referanslar: <?= $usdKur > 0 ? '1 ' . e($usdRefKod) . ' = ' . e(pf_price($usdKur)) . ' ' . e($anaKod) : e($usdRefKod) . ' kuru girilmemiş' ?> ·
          <?= $altinAna > 0 ? 'gram altın = ' . e(pf_price($altinAna)) . ' ' . e($anaKod) : 'altın referans fiyatı girilmemiş' ?>
        </div>
      </div>

      <div class="kiyas-strip">
        <?php
        $kiyasTanim = [
            'nominal' => ['Nominal Getiri', $anaKod . ' cinsinden, işlem anı karşılığına göre'],
            'reel'    => ['Reel Getiri', $anaKod . ' enflasyonundan arındırılmış'],
            'usd'     => [$usdRefKod . ' Bazında', 'Dolara karşı kazanç / kayıp'],
            'usdReel' => [$usdRefKod . ' Reel', $usdRefKod . ' enflasyonundan arındırılmış'],
            'altin'   => ['Altın Bazında', 'Gram altına karşı kazanç / kayıp'],
        ];
        foreach ($kiyasTanim as $key => $tanim): $k = $pfKiyas[$key]; ?>
        <div class="kiyas-item">
          <div class="l"><?= e($tanim[0]) ?></div>
          <div class="v <?= $pctClass($k['pct']) ?>"><?= e(pf_pct($k['pct'])) ?></div>
          <div class="s"><?= $k['pct'] === null ? e($k['not'] ?? '') : e($tanim[1]) ?></div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- ==================== FİLTRELER ==================== -->
      <div class="section-head" style="margin-top:26px;">
        <h3>Seçim Analizi</h3>
        <div class="desc">Kategori veya tek bir varlık seçerek yalnızca onun istatistiklerini görün — kâr/zarar, dolar bazında, altın bazında. Aşağıdaki tüm bloklar ve varlık tablosu seçime göre yeniden hesaplanır.</div>
      </div>

      <form method="GET" action="portfoy" class="pf-analiz-filtre" data-analiz-filtre>
        <input type="hidden" name="tab" value="analiz">

        <div class="f">
          <label for="a-kat">Kategori</label>
          <select name="akat" id="a-kat" class="pf-select">
            <option value="0">Tüm kategoriler</option>
            <?php foreach ($turler as $tid => $t): ?>
            <option value="<?= $tid ?>" <?= $aKat === $tid ? 'selected' : '' ?>><?= e($t['ad']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="f">
          <label for="a-varlik">Varlık</label>
          <select name="avarlik" id="a-varlik" class="pf-select">
            <option value="0">Tüm varlıklar</option>
            <?php foreach ($turler as $tid => $t): ?>
              <?php $grup = array_filter($varliklar, fn($v) => (int) $v['tur_id'] === $tid); ?>
              <?php if (empty($grup)) continue; ?>
              <optgroup label="<?= e($t['ad']) ?>">
                <?php foreach ($grup as $vid => $v): ?>
                <option value="<?= $vid ?>" <?= $aVarlik === $vid ? 'selected' : '' ?>><?= e($v['kod'] . ' — ' . $v['ad'] . (pf_aktifMi($v) ? '' : ' (pasif)')) ?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
          <div class="field-hint muted">Varlık seçilirse kategori yok sayılır.</div>
        </div>

        <div class="f">
          <label for="a-durum">Durum</label>
          <select name="adurum" id="a-durum" class="pf-select">
            <option value="">Hepsi</option>
            <option value="kar"   <?= $aDurum === 'kar'   ? 'selected' : '' ?>>Yalnızca kârdakiler</option>
            <option value="zarar" <?= $aDurum === 'zarar' ? 'selected' : '' ?>>Yalnızca zarardakiler</option>
            <option value="bayat" <?= $aDurum === 'bayat' ? 'selected' : '' ?>>Fiyatı bayat olanlar</option>
          </select>
        </div>

        <div class="f f-kutu pf-check">
          <label>
            <input type="checkbox" name="akapali" value="1" <?= $aKapali ? 'checked' : '' ?>>
            <span>Kapanmış pozisyonlar da dahil</span>
          </label>
        </div>

        <div class="f f-btn">
          <button type="submit" class="btn pf-btn-fit">Uygula</button>
          <?php if ($filtreAktif): ?>
          <a href="portfoy?tab=analiz" class="pf-linkbtn">Filtreyi temizle</a>
          <?php endif; ?>
        </div>
      </form>

      <?php
        // Seçimin başlığı (kartların üstünde ne baktığımızı net göstersin)
        $secAd = $aVarlik ? ($varliklar[$aVarlik]['kod'] . ' — ' . $varliklar[$aVarlik]['ad'])
               : ($aKat ? $turler[$aKat]['ad'] : 'Tüm portföy');
        $durumEk = ['kar' => ' · kârdakiler', 'zarar' => ' · zarardakiler', 'bayat' => ' · fiyatı bayat olanlar'][$aDurum] ?? '';
      ?>

      <?php if (empty($secRows)): ?>
        <div class="empty-state" style="margin-top:16px;">Bu filtreye uyan varlık yok. <a href="portfoy?tab=analiz">Filtreyi temizleyin</a> ya da başka bir kategori seçin.</div>
      <?php else: ?>

      <div class="pf-secim-baslik">
        <span class="ad"><?= e($secAd) ?><?= e($durumEk) ?></span>
        <span class="pf-mini muted"><?= (int) $sec['varlikSayisi'] ?> varlık<?= $secPay !== null ? ' · portföyün %' . e(pf_num($secPay)) . '\'i' : '' ?></span>
      </div>

      <div class="cards pf-cards4" style="margin-top:12px;">
        <div class="card">
          <div class="l">Değer (<?= e($anaKod) ?>)</div>
          <div class="v"><?= e(pf_num($sec['deger'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">Net Yatırım (işlem anı)</div>
          <div class="v"><?= $sec['netAna'] > 0 ? e(pf_num($sec['netAna'])) . ' ' . e($anaSembol) : '—' ?></div>
        </div>
        <div class="card">
          <div class="l">Kâr / Zarar (brüt)</div>
          <div class="v <?= $secKZ !== null ? ($secKZ >= 0 ? 'ok' : 'bad') : '' ?>">
            <?= $secKZ !== null ? ($secKZ >= 0 ? '+' : '') . e(pf_num($secKZ)) . ' ' . e($anaSembol)
                . ' <span class="pf-mini">(' . e(pf_pct($secKiyas['nominal']['pct'])) . ')</span>' : '—' ?>
          </div>
        </div>
        <div class="card">
          <div class="l">Kâr / Zarar (kesinti sonrası)</div>
          <div class="v <?= $secNetKZ !== null ? ($secNetKZ >= 0 ? 'ok' : 'bad') : '' ?>">
            <?= $secNetKZ !== null ? ($secNetKZ >= 0 ? '+' : '') . e(pf_num($secNetKZ)) . ' ' . e($anaSembol)
                . ' <span class="pf-mini">(' . e(pf_pct($secNetKiyas['nominal']['pct'])) . ')</span>' : '—' ?>
          </div>
        </div>
        <div class="card">
          <div class="l"><?= e($usdRefKod) ?> Karşılığı</div>
          <div class="v"><?= $secUsd !== null ? e(pf_num($secUsd)) . ' ' . e($usdRefKod) : '— <span class="pf-mini">kur girilmemiş</span>' ?></div>
        </div>
        <div class="card">
          <div class="l">Altın Karşılığı</div>
          <div class="v"><?= $secGram !== null ? e(pf_num($secGram, 4)) . ' gr' : '— <span class="pf-mini">altın fiyatı girilmemiş</span>' ?></div>
        </div>
        <div class="card">
          <div class="l">Gerçekleşen K/Z (satışlar)</div>
          <div class="v <?= $sec['gerceklesenAna'] >= 0 ? 'ok' : 'bad' ?>">
            <?= $sec['gerceklesenAna'] >= 0 ? '+' : '' ?><?= e(pf_num($sec['gerceklesenAna'])) ?> <?= e($anaSembol) ?>
          </div>
        </div>
        <div class="card">
          <div class="l">Bugün Bozdursam Elime Geçecek</div>
          <div class="v"><?= e(pf_num($sec['eleGecen'])) ?> <?= e($anaSembol) ?></div>
        </div>
      </div>

      <!-- Seçimin kıyasları: brüt ve kesinti sonrası net, yan yana -->
      <div class="kiyas-strip" style="margin-top:14px;">
        <?php foreach ($kiyasTanim as $key => $tanim): $k = $secKiyas[$key]; $kn = $secNetKiyas[$key]; ?>
        <div class="kiyas-item">
          <div class="l"><?= e($tanim[0]) ?></div>
          <div class="v <?= $pctClass($k['pct']) ?>"><?= e(pf_pct($k['pct'])) ?></div>
          <div class="s">
            <?php if ($k['pct'] === null): ?>
              <?= e($k['not'] ?? '') ?>
            <?php else: ?>
              net: <span class="<?= $pctClass($kn['pct']) ?>"><?= e(pf_pct($kn['pct'])) ?></span>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="pf-2col" style="margin-top:14px;">
        <!-- Altın karşısında seçim -->
        <div class="pf-kesinti-kutu" style="margin-top:0;">
          <div class="baslik">Altın karşısında<?= $altinRefAd ? ' — ' . e($altinRefAd) : '' ?></div>
          <?php if ($altinAna <= 0): ?>
            <div class="pf-mini muted">Altın referans fiyatı girilmemiş. <strong>Fiyatlar</strong> sekmesinden gram altın fiyatını güncelleyin.</div>
          <?php else: ?>
          <div class="satirlar">
            <div><span>Yatırdığınızın o günkü karşılığı</span><span class="mono"><?= ($sec['eksikAltin'] || $sec['netAltin'] <= 0) ? '—' : e(pf_num($sec['netAltin'], 4)) . ' gr' ?></span></div>
            <div><span>Bugünkü değeri</span><span class="mono"><?= e(pf_num($secGram, 4)) ?> gr</span></div>
            <div><span>Kesintiler sonrası</span><span class="mono"><?= e(pf_num($secNetGram, 4)) ?> gr</span></div>
            <?php if ($secGramFark !== null): ?>
            <div class="toplam">
              <span>Altın cinsinden net kazanç</span>
              <span class="mono <?= $secGramFark >= 0 ? 'pos' : 'neg' ?>">
                <?= $secGramFark >= 0 ? '+' : '−' ?><?= e(pf_num(abs($secGramFark), 4)) ?> gr
                <span class="pf-mini">(<?= e(pf_pct($secNetKiyas['altin']['pct'])) ?>)</span>
              </span>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>

        <!-- Seçim içi kırılım -->
        <div class="pf-kesinti-kutu" style="margin-top:0;">
          <div class="baslik">Seçimin kırılımı</div>
          <div class="satirlar">
            <?php if ($secEnIyi): ?>
            <div><span>En iyi: <strong><?= e($secEnIyi['kod']) ?></strong></span><span class="mono pos"><?= e(pf_pct($secEnIyi['kzPct'])) ?></span></div>
            <?php endif; ?>
            <?php if ($secEnKotu && $secEnKotu['id'] !== ($secEnIyi['id'] ?? null)): ?>
            <div><span>En kötü: <strong><?= e($secEnKotu['kod']) ?></strong></span><span class="mono <?= $pctClass($secEnKotu['kzPct']) ?>"><?= e(pf_pct($secEnKotu['kzPct'])) ?></span></div>
            <?php endif; ?>
            <?php foreach (array_slice($secKatDagilim, 0, 4, true) as $tid => $deger): ?>
            <div>
              <span><?= e($turler[$tid]['ad'] ?? '—') ?></span>
              <span class="mono"><?= e(pf_num($deger)) ?> <span class="pf-mini">(%<?= e(pf_num($sec['deger'] > 0 ? $deger / $sec['deger'] * 100 : 0, 1)) ?>)</span></span>
            </div>
            <?php endforeach; ?>
            <?php if ($sec['kesintiVar']): ?>
            <div class="ayrac"><span>Toplam kesinti (komisyon + stopaj)</span><span class="mono neg">−<?= e(pf_num($sec['komisyon'] + $sec['stopaj'])) ?></span></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <?php endif; ?>

      <!-- ===== KESİNTİLER SONRASI NET KÂR (komisyon + stopaj) ===== -->
      <div class="section-head" style="margin-top:26px;">
        <h3>Kesintiler Sonrası Net Kâr</h3>
        <div class="desc">
          Yukarıdaki oranlar <strong>brüt</strong> (piyasa/referans fiyatı) değere göredir. Burada ise portföyün tamamını
          <strong>bugün bozdurduğunuzu</strong> varsayarız: komisyon/makas ve stopaj düşülür, geriye kalan gerçek kâr
          ve bu kârın <strong>altın karşısındaki</strong> durumu gösterilir.
          <?= $top['kesintiVar'] ? '' : ' Şu an hiçbir varlığa komisyon/stopaj oranı girilmediği için net değerler brüt ile aynıdır (oranları Varlıklar &gt; Düzenle\'den girebilirsiniz).' ?>
        </div>
      </div>

      <div class="pf-kesinti-kutu">
        <div class="baslik">Bugün bozdurma senaryosu</div>
        <div class="satirlar">
          <div><span>Brüt portföy değeri</span><span class="mono"><?= e(pf_num($top['deger'])) ?> <?= e($anaSembol) ?></span></div>
          <div><span>− Komisyon / makas</span><span class="mono neg">−<?= e(pf_num($top['komisyon'])) ?></span></div>
          <div><span>− Stopaj (yalnızca kârdan)</span><span class="mono neg">−<?= e(pf_num($top['stopaj'])) ?></span></div>
          <div class="toplam"><span>Elinize geçecek net</span><span class="mono"><?= e(pf_num($top['eleGecen'])) ?> <?= e($anaSembol) ?></span></div>
          <?php if ($netKZana !== null): ?>
          <div class="toplam alt">
            <span>Net kâr / zarar</span>
            <span class="mono <?= $netKZana >= 0 ? 'pos' : 'neg' ?>">
              <?= $netKZana >= 0 ? '+' : '−' ?><?= e(pf_num(abs($netKZana))) ?> <?= e($anaSembol) ?>
              <span class="pf-mini">(<?= e(pf_pct($pfNetKiyas['nominal']['pct'])) ?>)</span>
            </span>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="kiyas-strip" style="margin-top:14px;">
        <?php
        // Aynı beş pencere, bu kez kesintiler düşülmüş net değer üzerinden
        foreach ($kiyasTanim as $key => $tanim): $k = $pfNetKiyas[$key]; ?>
        <div class="kiyas-item">
          <div class="l"><?= e($tanim[0]) ?> <span class="pf-mini">(net)</span></div>
          <div class="v <?= $pctClass($k['pct']) ?>"><?= e(pf_pct($k['pct'])) ?></div>
          <div class="s"><?= $k['pct'] === null ? e($k['not'] ?? '') : 'kesintiler düşüldükten sonra' ?></div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Altın karşılığı: net tutarın kaç grama denk geldiği -->
      <div class="pf-kesinti-kutu" style="margin-top:14px;">
        <div class="baslik">Altın karşısında net durum<?= $altinRefAd ? ' — ' . e($altinRefAd) : '' ?></div>
        <?php if ($altinAna <= 0): ?>
          <div class="pf-mini muted">Altın referans fiyatı girilmediği için hesaplanamıyor. <strong>Fiyatlar</strong> sekmesinden gram altın fiyatını güncelleyin.</div>
        <?php else: ?>
        <div class="satirlar">
          <div><span>Yatırdığınızın o günkü altın karşılığı</span><span class="mono"><?= $top['eksikAltin'] || $top['netAltin'] <= 0 ? '—' : e(pf_num($top['netAltin'], 4)) . ' gr' ?></span></div>
          <div><span>Bugün bozdurunca alabileceğiniz altın</span><span class="mono"><?= e(pf_num($netAltinGram, 4)) ?> gr</span></div>
          <?php if ($netAltinFark !== null): ?>
          <div class="toplam">
            <span>Altın cinsinden net kazanç / kayıp</span>
            <span class="mono <?= $netAltinFark >= 0 ? 'pos' : 'neg' ?>">
              <?= $netAltinFark >= 0 ? '+' : '−' ?><?= e(pf_num(abs($netAltinFark), 4)) ?> gr
              <span class="pf-mini">(<?= e(pf_pct($pfNetKiyas['altin']['pct'])) ?>)</span>
            </span>
          </div>
          <div class="pf-mini muted" style="margin-top:8px;">
            Pozitifse: komisyon ve stopaj ödedikten sonra bile, aynı parayla o gün altın almış olmaktan
            <strong>daha iyi</strong> durumdasınız. Negatifse altın daha kârlı olurdu.
          </div>
          <?php else: ?>
          <div class="pf-mini muted" style="margin-top:8px;"><?= e($pfNetKiyas['altin']['not'] ?? 'Hesaplanamadı') ?></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>

      <div class="section-head">
        <h3>Varlık Bazında Kıyas<?= $filtreAktif ? ' — ' . e($secAd) : '' ?></h3>
        <div class="desc">Her varlığın bugünkü değeri, işlem anındaki karşılıklarla kıyaslanır. Örn. "Altın Bazında +%8" = bu varlık, aynı paranın alacağı altına göre %8 daha değerli. <strong>Başabaş</strong>, komisyon da ödendikten sonra zarar etmeden çıkabilmeniz için gereken birim fiyattır.</div>
      </div>
      <div class="log-table-wrap">
        <?php $tabloRows = array_intersect_key($secRows, $kiyaslar); ?>
        <?php if (empty($tabloRows)): ?>
          <div class="empty-state"><?= $filtreAktif ? 'Bu filtreye uyan, işlem girilmiş varlık yok.' : 'Kıyas için önce işlem girmeniz gerekir.' ?></div>
        <?php else: ?>
        <table class="log-table pf-table">
          <thead><tr>
            <th>Varlık</th><th class="r">Değer (<?= e($anaKod) ?>)</th><th class="r">Başabaş</th><th class="r">Nominal</th>
            <th class="r">Reel (<?= e($anaKod) ?> enf.)</th><th class="r"><?= e($usdRefKod) ?> Bazında</th>
            <th class="r"><?= e($usdRefKod) ?> Reel</th><th class="r">Altın Bazında</th>
            <th class="r">Altın (net)</th>
          </tr></thead>
          <tbody>
            <?php foreach ($tabloRows as $vid => $r): $k = $kiyaslar[$vid]; ?>
            <tr>
              <td><span class="coin sm" style="--c: <?= e($varlikRenk[$vid]) ?>"><?= e($r['kod']) ?></span> <?= e($r['ad']) ?></td>
              <td class="r"><?= e(pf_num($r['degerAna'])) ?></td>
              <?php $bb = pf_basabasFiyat($r); ?>
              <td class="r">
                <?php if ($bb !== null): ?>
                  <span class="mono" title="Güncel fiyat: <?= e(pf_price($r['fiyat'])) ?>"><?= e(pf_price($bb)) ?></span>
                  <?php if ($r['fiyat'] > 0): ?>
                    <span class="pf-mini <?= $r['fiyat'] >= $bb ? 'pos' : 'neg' ?>"><?= $r['fiyat'] >= $bb ? '✓' : e(pf_pct(($bb - $r['fiyat']) / $r['fiyat'] * 100)) ?></span>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="pf-mini muted">—</span>
                <?php endif; ?>
              </td>
              <?php foreach (['nominal', 'reel', 'usd', 'usdReel', 'altin'] as $key): $m = $k[$key]; ?>
              <td class="r">
                <?php if ($m['pct'] !== null): ?>
                  <span class="<?= $pctClass($m['pct']) ?>"><?= e(pf_pct($m['pct'])) ?></span>
                <?php else: ?>
                  <span class="pf-mini muted" title="<?= e($m['not'] ?? '') ?>">—</span>
                <?php endif; ?>
              </td>
              <?php endforeach; ?>
              <?php /* Komisyon + stopaj düşüldükten sonraki altın bazlı getiri */ ?>
              <?php $mn = $netKiyaslar[$vid]['altin'] ?? ['pct' => null, 'not' => null]; ?>
              <td class="r">
                <?php if ($mn['pct'] !== null): ?>
                  <span class="<?= $pctClass($mn['pct']) ?>"><?= e(pf_pct($mn['pct'])) ?></span>
                <?php else: ?>
                  <span class="pf-mini muted" title="<?= e($mn['not'] ?? '') ?>">—</span>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>

      <?php if (!empty($kiyasChart['labels'])): ?>
      <div class="pf-panel" style="margin-top:22px;">
        <h3>Getiri Karşılaştırması</h3>
        <div class="desc">Varlıkların nominal, reel, <?= e($usdRefKod) ?> bazlı ve altın bazlı getirileri yan yana.
          Çubukların okunabilir kalması için grafikte aynı anda <strong>en fazla <?= (int) $kiyasChart['maks'] ?> varlık</strong> gösterilir —
          aşağıdan istediklerinizi seçin (varsayılan: portföydeki en büyük <?= (int) $kiyasChart['maks'] ?> varlık).</div>

        <div class="pf-secici" id="kiyas-secici">
          <div class="pf-secici-ust">
            <span class="pf-mini muted"><span id="kiyas-sayac">0</span> / <?= (int) $kiyasChart['maks'] ?> seçili</span>
            <span class="pf-secici-btnlar">
              <button type="button" class="pf-mini-btn" data-kiyas-eylem="buyuk">En büyük <?= (int) $kiyasChart['maks'] ?></button>
              <button type="button" class="pf-mini-btn" data-kiyas-eylem="temizle">Temizle</button>
            </span>
          </div>
          <div class="pf-secici-liste">
            <?php foreach ($kiyasChart['ids'] as $i => $kvid): ?>
            <label class="pf-secici-oge" data-kiyas-oge="<?= (int) $kvid ?>">
              <input type="checkbox" value="<?= (int) $kvid ?>" data-kiyas-kutu>
              <span class="coin sm" style="--c: <?= e($varlikRenk[$kvid] ?? '#64748B') ?>"><?= e($kiyasChart['labels'][$i]) ?></span>
              <span class="ad"><?= e($kiyasChart['adlar'][$i]) ?></span>
            </label>
            <?php endforeach; ?>
          </div>
          <div class="pf-secici-uyari" id="kiyas-uyari" hidden>En fazla <?= (int) $kiyasChart['maks'] ?> varlık seçebilirsiniz. Başka bir varlık eklemek için önce birinin işaretini kaldırın.</div>
        </div>

        <div class="pf-chart-box lg"><canvas id="ch-kiyas"></canvas></div>
      </div>
      <?php endif; ?>

      <?php if (!empty($enfChart)): ?>
      <div class="pf-panel" style="margin-top:22px;">
        <h3>Enflasyon Endeksi</h3>
        <div class="desc">Girdiğiniz aylık oranlardan üretilen bileşik endeks (ilk ay = 100). Girilmeyen aylar %0 kabul edilir.</div>
        <div class="pf-chart-box"><canvas id="ch-enf"></canvas></div>
      </div>
      <?php endif; ?>

      <div class="pf-panel pf-help" style="margin-top:22px;">
        <h3>Bu sayılar nasıl hesaplanıyor?</h3>
        <p>Her işlem kaydedilirken tutarın o günkü <strong>ana birim</strong>, <strong><?= e($usdRefKod) ?></strong> ve <strong>gram altın</strong> karşılıkları saklanır
        (güncel kur ve referans altın fiyatından otomatik hesaplanır; geçmiş tarihli işlemlerde formun "Gelişmiş" bölümüne o tarihteki dolar kuru ve gram altın fiyatı yazılırsa karşılıklar bu değerlerden hesaplanır).
        <strong>Nominal getiri</strong>, bugünkü değerin bu ana birim karşılıkları toplamına oranıdır.
        <strong>Reel getiri</strong>, işlem tarihinden bugüne girdiğiniz aylık enflasyon oranlarının bileşik çarpımıyla maliyeti bugüne taşır — kalan fark gerçek kazancınızdır.
        <strong><?= e($usdRefKod) ?> ve altın bazlı getiriler</strong>, "aynı parayla o gün dolar/altın alsaydım bugün ne kadarım olurdu?" sorusunun cevabıdır:
        bugünkü değerin dolar/altın karşılığı, işlem günündeki karşılıklarla kıyaslanır. Pozitifse yatırımınız o kıyas varlığını yenmiştir.</p>
      </div>
    </div>

    <!-- ===================== GEÇMİŞ TARİH ===================== -->
    <!--
      "Şu tarihte portföyüm nasıldı?" — seçilen GÜN itibarıyla salt okunur bir
      anlık görüntü. Hiçbir veri değiştirilmez; o güne kadar kaydedilmiş son
      fiyat/kur değerleri ile o günkü miktarlar kullanılır.
    -->
    <div data-tab-panel="gecmis" class="<?= $aktifTab === 'gecmis' ? 'active' : '' ?>">

      <div class="section-head">
        <h3>Şu Tarihte Portföyüm Nasıldı?</h3>
        <div class="desc">Bir gün seçin: o gün elinizde hangi varlıktan ne kadar vardı, o günkü fiyatıyla ne ediyordu, ne kadar nakitiniz vardı — hepsi tek ekranda. Bu sayfa yalnızca okur, hiçbir kaydınıza dokunmaz.</div>
      </div>

      <form method="GET" action="portfoy" class="pf-tarih-form">
        <input type="hidden" name="tab" value="gecmis">
        <div class="f">
          <label for="g-tarih">Tarih</label>
          <input type="date" name="gtarih" id="g-tarih" max="<?= date('Y-m-d') ?>" value="<?= e($gTarih) ?>" required>
        </div>
        <div class="f f-btn">
          <button type="submit" class="btn pf-btn-fit">Göster</button>
        </div>
        <div class="pf-hizli-tarih">
          <?php
            $hizli = [
              '1 ay önce'  => date('Y-m-d', strtotime('-1 month')),
              '3 ay önce'  => date('Y-m-d', strtotime('-3 months')),
              '6 ay önce'  => date('Y-m-d', strtotime('-6 months')),
              'Yıl başı'   => date('Y-01-01'),
              '1 yıl önce' => date('Y-m-d', strtotime('-1 year')),
            ];
            foreach ($hizli as $etiket => $t): ?>
            <a href="portfoy?tab=gecmis&amp;gtarih=<?= e($t) ?>" class="pf-mini-btn<?= $gTarih === $t ? ' vurgu' : '' ?>"><?= e($etiket) ?></a>
          <?php endforeach; ?>
        </div>
      </form>

      <?php if ($gecmis === null): ?>
        <?php /* Sekmeye tıklanınca sayfa yeniden yüklenmediği için veri henüz yok;
                 portfoy.js bu bloğu görürse adresi otomatik yükler (JS kapalıysa
                 kullanıcı "Göster"e basar). */ ?>
        <div class="empty-state" style="margin-top:16px;" id="gecmis-bos"
             data-url="portfoy?tab=gecmis&amp;gtarih=<?= e($gTarih) ?>">Tarihe göre görünüm yükleniyor — yüklenmezse yukarıdan bir tarih seçip "Göster"e basın.</div>
      <?php else: ?>

      <?php $gGun = (int) floor((time() - strtotime($gTarih)) / 86400); ?>
      <div class="balance-card" style="margin-top:18px;">
        <div class="l"><?= e(date('d.m.Y', strtotime($gTarih))) ?> tarihindeki portföy değeri (<?= e($anaKod) ?>)</div>
        <div class="v mono"><?= e(pf_num($gecmis['toplam'])) ?> <?= e($anaSembol) ?></div>
        <div class="pf-sub">
          <?= count($gecmis['varliklar']) ?> varlık · o güne kadar <?= (int) $gecmis['islemSayisi'] ?> işlem ·
          <?= $gGun <= 0 ? 'bugün' : $gGun . ' gün önce' ?>
        </div>
        <?php $fark = $top['deger'] - $gecmis['toplam']; ?>
        <div class="pf-net-satir">
          <span>Bugünkü değer <span class="mono"><?= e(pf_num($top['deger'])) ?></span> ·
            o günden bu yana
            <strong class="<?= $fark >= 0 ? 'pos' : 'neg' ?>"><?= $fark >= 0 ? '+' : '−' ?><?= e(pf_num(abs($fark))) ?> <?= e($anaSembol) ?></strong>
            <?php if ($gecmis['toplam'] > 0): ?>
            <span class="pf-mini <?= $fark >= 0 ? 'pos' : 'neg' ?>">(<?= e(pf_pct($fark / $gecmis['toplam'] * 100)) ?>)</span>
            <?php endif; ?>
          </span>
        </div>
      </div>

      <?php if ($gecmis['tahminiVar']): ?>
      <div class="alert warn" style="margin-top:14px;">
        <div>Bazı kalemler için o tarihte kayıtlı fiyat/kur bulunamadı; bilinen <strong>en eski</strong> fiyat kullanıldı ve satırlar
        <em>tahmini</em> olarak işaretlendi. Fiyat geçmişiniz derinleştikçe (Fiyatlar sekmesinden düzenli güncelleme yaptıkça) bu tablo daha da doğrulaşır.</div>
      </div>
      <?php endif; ?>

      <div class="cards pf-cards4" style="margin-top:14px;">
        <div class="card">
          <div class="l">O günkü maliyet</div>
          <div class="v"><?= e(pf_num($gecmis['maliyet'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">O günkü kâr / zarar</div>
          <?php $gkz = $gecmis['toplam'] - $gecmis['maliyet']; ?>
          <div class="v <?= $gkz >= 0 ? 'ok' : 'bad' ?>">
            <?= $gkz >= 0 ? '+' : '−' ?><?= e(pf_num(abs($gkz))) ?> <?= e($anaSembol) ?>
            <?php if ($gecmis['maliyet'] > 0): ?><span class="pf-mini">(<?= e(pf_pct($gkz / $gecmis['maliyet'] * 100)) ?>)</span><?php endif; ?>
          </div>
        </div>
        <div class="card">
          <div class="l"><?= e($usdRefKod) ?> karşılığı</div>
          <div class="v"><?= $gecmis['usdKur'] > 0 ? e(pf_num($gecmis['toplam'] / $gecmis['usdKur'])) . ' ' . e($usdRefKod) : '—' ?></div>
          <?php if ($gecmis['usdKur'] > 0): ?><div class="pf-mini muted">o günkü kur: <?= e(pf_price($gecmis['usdKur'])) ?></div><?php endif; ?>
        </div>
        <div class="card">
          <div class="l">Altın karşılığı</div>
          <div class="v"><?= $gecmis['altinFiyat'] > 0 ? e(pf_num($gecmis['toplam'] / $gecmis['altinFiyat'], 4)) . ' gr' : '—' ?></div>
          <?php if ($gecmis['altinFiyat'] > 0): ?><div class="pf-mini muted">o günkü gram altın: <?= e(pf_price($gecmis['altinFiyat'])) ?></div><?php endif; ?>
        </div>
      </div>

      <!-- ---- BÜTÇE TARAFI: o tarihteki nakit / banka / kart durumu ---- -->
      <?php if ($gecmisNakit !== null && !empty($gecmisNakit['hesaplar'])): ?>
      <div class="section-head">
        <h3>O Tarihteki Para Durumu (Bütçe)</h3>
        <div class="desc">Hesap bakiyeleri, açılış bakiyesi + o güne kadarki gelir/gider/transfer hareketlerinden yeniden hesaplanır. Ana birime çevrimde o günkü kurlar kullanılır.</div>
      </div>
      <?php $go = $gecmisNakit['ozet']; ?>
      <div class="cards pf-cards4">
        <div class="card">
          <div class="l"><?= $go['kartVar'] ? 'Net durum' : 'Hesaplar toplamı' ?></div>
          <div class="v"><?= e(pf_num($go['toplam'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">Banka</div>
          <div class="v"><?= e(pf_num($go['banka'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">Nakit</div>
          <div class="v"><?= e(pf_num($go['nakit'])) ?> <?= e($anaSembol) ?></div>
        </div>
        <div class="card">
          <div class="l">Kredi kartı borcu</div>
          <div class="v <?= $go['kartBorc'] > 0 ? 'bad' : '' ?>"><?= $go['kartVar'] ? e(pf_num($go['kartBorc'])) . ' ' . e($anaSembol) : '—' ?></div>
        </div>
      </div>

      <div class="log-table-wrap" style="margin-top:12px;">
        <table class="log-table pf-table">
          <thead><tr><th>Hesap</th><th>Tür</th><th class="r">O günkü bakiye</th><th class="r">Ana birim (<?= e($anaKod) ?>)</th></tr></thead>
          <tbody>
            <?php foreach ($gecmisNakit['hesaplar'] as $ghid => $gh):
              $gbKod = $birimler[(int) $gh['para_birimi_id']]['kod'] ?? '?';
              $gbak  = (float) ($gecmisNakit['bakiyeler'][$ghid] ?? 0);
              $gkur  = pf_kur($gecmisNakit['birimler'], $ayarlar, (int) $gh['para_birimi_id']); ?>
            <tr>
              <td><?= e($gh['ad']) ?></td>
              <td><span class="chip" style="--c: <?= e($gh['renk'] ?: '#10192B') ?>"><?= e($gh['tip'] === 'kredi_karti' ? 'Kredi Kartı' : ($gh['tip'] === 'nakit' ? 'Nakit' : 'Banka')) ?></span></td>
              <td class="r"><span class="mono <?= $gbak < 0 ? 'neg' : '' ?>"><?= e(pf_num($gbak)) ?> <span class="pf-mini muted"><?= e($gbKod) ?></span></span></td>
              <td class="r"><span class="mono"><?= e(pf_num($gbak * $gkur)) ?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php $gToplamServet = $gecmis['toplam'] + $go['toplam']; ?>
      <div class="pf-kesinti-kutu">
        <div class="baslik"><?= e(date('d.m.Y', strtotime($gTarih))) ?> — toplam mal varlığı</div>
        <div class="satirlar">
          <div><span>Portföy (yatırımlar)</span><span class="mono"><?= e(pf_num($gecmis['toplam'])) ?></span></div>
          <div><span>Nakit + banka</span><span class="mono"><?= e(pf_num($go['nakitToplam'])) ?></span></div>
          <?php if ($go['kartVar']): ?>
          <div><span>− Kredi kartı borcu</span><span class="mono neg">−<?= e(pf_num($go['kartBorc'])) ?></span></div>
          <?php endif; ?>
          <div class="toplam"><span>Net toplam</span><span class="mono"><?= e(pf_num($gToplamServet)) ?> <?= e($anaSembol) ?></span></div>
        </div>
      </div>
      <?php endif; ?>

      <!-- ---- O tarihteki varlık dökümü ---- -->
      <div class="section-head">
        <h3>O Tarihteki Varlık Dökümü</h3>
        <div class="desc">Miktarlar o güne kadarki alış/satışlardan, fiyatlar o güne kadar kaydedilmiş son fiyat/kurdan gelir.</div>
      </div>

      <?php if (empty($gecmis['varliklar'])): ?>
        <div class="empty-state">Bu tarihte elinizde varlık görünmüyor — ilk alışınız bu tarihten sonra yapılmış olabilir.</div>
      <?php else: ?>
      <div class="pf-grid2" style="margin-top:0;">
        <div class="pf-panel">
          <h3>Dağılım</h3>
          <div class="desc"><?= e(date('d.m.Y', strtotime($gTarih))) ?> itibarıyla varlık payları</div>
          <div class="pf-chart-box"><canvas id="ch-gecmis"></canvas></div>
        </div>
        <div class="pf-panel">
          <h3>Kategori payları</h3>
          <div class="pf-mover-list">
            <?php
              $gKat = [];
              foreach ($gecmis['varliklar'] as $gr) {
                  $gKat[$gr['turId']] = ($gKat[$gr['turId']] ?? 0) + $gr['degerAna'];
              }
              arsort($gKat);
              foreach ($gKat as $gtid => $gdeger): ?>
            <div class="pf-mover">
              <span class="chip" style="--c: <?= e($turler[$gtid]['renk'] ?? '#64748B') ?>"><?= e($turler[$gtid]['ad'] ?? '—') ?></span>
              <span class="pf-mover-pct"><?= e(pf_num($gdeger)) ?> <span class="pf-mini muted">(%<?= e(pf_num($gecmis['toplam'] > 0 ? $gdeger / $gecmis['toplam'] * 100 : 0, 1)) ?>)</span></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="log-table-wrap" style="margin-top:16px;">
        <table class="log-table pf-table">
          <thead><tr>
            <th>Varlık</th><th>Kategori</th><th class="r">Miktar</th><th class="r">O günkü fiyat</th>
            <th class="r">Ort. maliyet</th><th class="r">Değer (<?= e($anaKod) ?>)</th><th class="r">Pay</th><th class="r">O günkü K/Z</th>
          </tr></thead>
          <tbody>
            <?php foreach ($gecmis['varliklar'] as $gvid => $gr): ?>
            <tr>
              <td>
                <span class="coin" style="--c: <?= e($gr['renk']) ?>"><?= e($gr['kod']) ?></span>
                <span class="pf-varlik-ad"><?= e($gr['ad']) ?></span>
                <?php if (empty($gr['aktifMi'])): ?><span class="badge">pasif</span><?php endif; ?>
              </td>
              <td><span class="chip" style="--c: <?= e($gr['turRenk']) ?>"><?= e($gr['turAd']) ?></span></td>
              <td class="r"><?= e(pf_qty($gr['miktar'])) ?></td>
              <td class="r">
                <?= e(pf_price($gr['fiyat'])) ?> <span class="pf-mini muted"><?= e($gr['birimKod']) ?></span>
                <?php if ($gr['tahmini']): ?>
                  <div class="pf-mini" style="color:var(--warn);">tahmini</div>
                <?php elseif (!empty($gr['fiyatTarihi'])): ?>
                  <div class="pf-mini muted"><?= e(date('d.m.Y', strtotime($gr['fiyatTarihi']))) ?> fiyatı</div>
                <?php endif; ?>
              </td>
              <td class="r"><?= $gr['ortMaliyet'] > 0 ? e(pf_price($gr['ortMaliyet'])) : '—' ?></td>
              <td class="r"><strong><?= e(pf_num($gr['degerAna'])) ?></strong></td>
              <td class="r">%<?= e(pf_num($gecmis['toplam'] > 0 ? $gr['degerAna'] / $gecmis['toplam'] * 100 : 0, 1)) ?></td>
              <td class="r">
                <?php if ($gr['kzPct'] !== null): ?>
                  <span class="<?= $pctClass($gr['kzPct']) ?>"><?= e(pf_num($gr['kzAna'])) ?> <span class="pf-mini"><?= e(pf_pct($gr['kzPct'])) ?></span></span>
                <?php else: ?>—<?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <div class="pf-note">Bu ekran <strong>fiyat geçmişi</strong> tablosunu kullanır: Fiyatlar sekmesinden yaptığınız her güncelleme ve girdiğiniz her işlem, o günün fiyat noktası olarak kaydedilir. Geçmişe dönük sonuçların isabeti, o dönemde ne sıklıkta fiyat girdiğinize bağlıdır.</div>

      <?php endif; ?>
    </div>

    <!-- ===================== VERİLER & AYARLAR ===================== -->
    <div data-tab-panel="veriler" class="<?= $aktifTab === 'veriler' ? 'active' : '' ?>">
      <div class="settings-grid" style="margin-top:18px;">

        <div class="settings-panel">
          <h3>Ana Para Birimi</h3>
          <div class="desc">Tüm değerler, grafikler ve kıyaslar bu birim cinsinden raporlanır. Şu an: <strong><?= e($anaKod) ?> (<?= e($anaBirim['ad'] ?? '') ?>)</strong></div>
          <form method="POST" action="portfoy">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="ana_degistir">
            <div class="field">
              <label for="ana-birim-sec">Yeni ana birim</label>
              <select name="birim_id" id="ana-birim-sec" class="pf-select">
                <?php foreach ($birimler as $bid => $b): if ($bid === $anaId) continue; ?>
                <option value="<?= $bid ?>"><?= e($b['kod'] . ' — ' . $b['ad']) ?><?= (float) $b['kur'] <= 0 ? ' (kur girilmemiş)' : '' ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="pf-note" style="margin:0 0 12px;">Değişiklikte tüm kurlar ve geçmiş işlemlerin ana birim karşılıkları, <em>güncel çapraz kur</em> üzerinden yeni birime dönüştürülür (yaklaşık bir dönüşümdür). Yeni ana birimin kurunun girili olması gerekir.</div>
            <button type="submit" class="btn btn-secondary" data-confirm-btn="Ana para birimi değiştirilecek ve tüm veriler dönüştürülecek. Devam edilsin mi?">Ana Birimi Değiştir</button>
          </form>
        </div>

        <div class="settings-panel">
          <h3>Kıyas Referansları ve Uyarı Eşikleri</h3>
          <div class="desc">Altın/dolar kıyaslarında hangi varlık ve birim referans alınsın; fiyatlar kaç gün sonra "bayat" sayılsın.</div>
          <form method="POST" action="portfoy">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="referans_kaydet">
            <div class="field">
              <label for="ref-altin">Altın referans varlığı</label>
              <select name="ref_altin_varlik_id" id="ref-altin" class="pf-select">
                <option value="0">— seçilmedi —</option>
                <?php foreach ($varliklar as $vid => $v): ?>
                <option value="<?= $vid ?>" <?= (int) ($ayarlar['ref_altin_varlik_id'] ?? 0) === $vid ? 'selected' : '' ?>><?= e($v['kod'] . ' — ' . $v['ad']) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="field-hint muted">Genellikle "Gram Altın". Fiyatını güncel tuttuğunuz sürece tüm altın kıyasları bu varlığa göre yapılır.</div>
            </div>
            <div class="field">
              <label for="ref-usd">Dolar referans birimi</label>
              <select name="ref_usd_birim_id" id="ref-usd" class="pf-select">
                <option value="0">— seçilmedi —</option>
                <?php foreach ($birimler as $bid => $b): ?>
                <option value="<?= $bid ?>" <?= (int) ($ayarlar['ref_usd_birim_id'] ?? 0) === $bid ? 'selected' : '' ?>><?= e($b['kod'] . ' — ' . $b['ad']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="pf-2col">
              <div class="field">
                <label for="uyari-gun">Uyarı eşiği (gün)</label>
                <input type="number" min="1" max="3650" name="uyari_gun" id="uyari-gun" value="<?= (int) $uyariGun ?>">
              </div>
              <div class="field">
                <label for="kritik-gun">Kritik eşik (gün)</label>
                <input type="number" min="2" max="3650" name="kritik_gun" id="kritik-gun" value="<?= (int) $kritikGun ?>">
              </div>
            </div>
            <button type="submit" class="btn">Kaydet</button>
          </form>
        </div>

        <div class="settings-panel pf-panel-wide">
          <div class="pf-toolbar" style="margin:0 0 10px;">
            <h3 style="margin:0;">Para Birimleri</h3>
            <button type="button" class="btn btn-secondary pf-btn-fit" data-modal-open="modal-birim" id="btn-yeni-birim">+ Yeni Birim</button>
          </div>
          <div class="log-table-wrap">
            <table class="log-table pf-table">
              <thead><tr><th>Kod</th><th>Ad</th><th>Sembol</th><th class="r">Kur (<?= e($anaKod) ?>)</th><th>Son Güncelleme</th><th></th></tr></thead>
              <tbody>
                <?php foreach ($birimler as $bid => $b): $gun = pf_daysSince($b['kur_guncelleme']); ?>
                <tr>
                  <td><strong><?= e($b['kod']) ?></strong><?= $bid === $anaId ? ' <span class="badge gold">ana birim</span>' : '' ?></td>
                  <td><?= e($b['ad']) ?></td>
                  <td><?= e($b['sembol'] ?? '') ?></td>
                  <td class="r"><?= $bid === $anaId ? '1' : ((float) $b['kur'] > 0 ? e(pf_price((float) $b['kur'])) : '<span class="neg">girilmedi</span>') ?></td>
                  <td><?= $bid === $anaId ? '—' : '<span class="stale s' . pf_staleLevel($gun, $uyariGun, $kritikGun) . '">' . e(pf_humanAgo($gun)) . '</span>' ?></td>
                  <td class="r pf-actions">
                    <button type="button" class="pf-mini-btn" data-birim-duzenle
                      data-id="<?= $bid ?>" data-kod="<?= e($b['kod']) ?>" data-ad="<?= e($b['ad']) ?>"
                      data-sembol="<?= e($b['sembol'] ?? '') ?>" data-kur="<?= e($b['kur']) ?>" data-ana="<?= $bid === $anaId ? 1 : 0 ?>">Düzenle</button>
                    <?php if ($bid !== $anaId): ?>
                    <form method="POST" action="portfoy" class="pf-inline" data-confirm="'<?= e($b['kod']) ?>' birimi ve ona ait enflasyon/kur geçmişi silinecek. Emin misiniz?">
                      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                      <input type="hidden" name="action" value="birim_sil">
                      <input type="hidden" name="birim_id" value="<?= $bid ?>">
                      <button type="submit" class="pf-mini-btn danger">Sil</button>
                    </form>
                    <?php endif; ?>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="settings-panel pf-panel-wide">
          <div class="pf-toolbar" style="margin:0 0 10px;">
            <h3 style="margin:0;">Kategoriler</h3>
            <button type="button" class="btn btn-secondary pf-btn-fit" data-modal-open="modal-tur" id="btn-yeni-tur">+ Yeni Kategori</button>
          </div>
          <div class="log-table-wrap">
            <table class="log-table pf-table">
              <thead><tr><th>Kategori</th><th class="r">Hedef Pay</th><th class="r">Varlık Sayısı</th><th class="r">Sıra</th><th></th></tr></thead>
              <tbody>
                <?php foreach ($turler as $tid => $t):
                  $vs = 0; foreach ($varliklar as $v) if ((int) $v['tur_id'] === $tid) $vs++; ?>
                <tr>
                  <td><span class="chip" style="--c: <?= e($t['renk']) ?>"><?= e($t['ad']) ?></span></td>
                  <td class="r"><?= $t['hedef_yuzde'] !== null ? '%' . e(pf_num((float) $t['hedef_yuzde'])) : '—' ?></td>
                  <td class="r"><?= $vs ?></td>
                  <td class="r"><?= (int) $t['sira'] ?></td>
                  <td class="r pf-actions">
                    <button type="button" class="pf-mini-btn" data-tur-duzenle
                      data-id="<?= $tid ?>" data-ad="<?= e($t['ad']) ?>" data-renk="<?= e($t['renk']) ?>"
                      data-hedef="<?= e($t['hedef_yuzde'] ?? '') ?>" data-sira="<?= (int) $t['sira'] ?>">Düzenle</button>
                    <form method="POST" action="portfoy" class="pf-inline" data-confirm="'<?= e($t['ad']) ?>' kategorisi silinecek. Emin misiniz?">
                      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                      <input type="hidden" name="action" value="tur_sil">
                      <input type="hidden" name="tur_id" value="<?= $tid ?>">
                      <button type="submit" class="pf-mini-btn danger">Sil</button>
                    </form>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="settings-panel pf-panel-wide">
          <h3>Enflasyon Verileri</h3>
          <div class="desc">
            Reel (enflasyondan arındırılmış) getiri hesapları bu verilerle yapılır.
            Önce <strong>hangi para birimi</strong> için giriş yapacağınızı, sonra <strong>yılı</strong> seçin;
            aşağıdaki 12 aylık ızgaraya o yılın aylık oranlarını (örn. TÜİK aylık TÜFE, ABD aylık CPI) yazıp
            tek seferde kaydedin. Boş bıraktığınız aylar %0 kabul edilir ve kaydedilmez.
          </div>

          <!-- 1. ADIM: PARA BİRİMİ — her birim kendi sekmesinde, karışmaz -->
          <div class="enf-adim">
            <span class="enf-adim-no">1</span>
            <span class="enf-adim-ad">Para birimi seçin</span>
          </div>
          <div class="enf-birim-secim">
            <?php foreach ($birimler as $bid => $b): $ozet = $enfBirimOzet[$bid] ?? ['adet' => 0, 'yillar' => []]; ?>
            <a href="portfoy?tab=veriler&amp;enfb=<?= $bid ?>&amp;enfy=<?= (int) $enfYil ?>"
               class="enf-birim-kart<?= $bid === $enfBirimId ? ' aktif' : '' ?>">
              <span class="kod"><?= e($b['kod']) ?><?= $bid === $anaId ? ' <span class="badge gold">ana</span>' : '' ?></span>
              <span class="ad"><?= e($b['ad']) ?></span>
              <span class="adet"><?= $ozet['adet'] > 0 ? $ozet['adet'] . ' ay kayıtlı' : 'veri yok' ?></span>
            </a>
            <?php endforeach; ?>
          </div>

          <!-- 2. ADIM: YIL -->
          <div class="enf-adim">
            <span class="enf-adim-no">2</span>
            <span class="enf-adim-ad">Yıl seçin — <strong><?= e($birimler[$enfBirimId]['kod'] ?? '') ?></strong></span>
          </div>
          <div class="enf-yil-secim">
            <?php foreach ($enfYilSecenek as $y):
              $doluAy = 0;
              for ($a = 1; $a <= 12; $a++) if (isset($enfSeciliSeri[sprintf('%04d-%02d', $y, $a)])) $doluAy++;
            ?>
            <a href="portfoy?tab=veriler&amp;enfb=<?= (int) $enfBirimId ?>&amp;enfy=<?= (int) $y ?>"
               class="enf-yil<?= $y === $enfYil ? ' aktif' : '' ?><?= $doluAy > 0 ? ' dolu' : '' ?>">
              <span class="y"><?= (int) $y ?></span>
              <span class="d"><?= $doluAy ?>/12</span>
            </a>
            <?php endforeach; ?>
          </div>

          <!-- 3. ADIM: 12 AYLIK IZGARA -->
          <div class="enf-adim">
            <span class="enf-adim-no">3</span>
            <span class="enf-adim-ad">Aylık oranları girin — <strong><?= e($birimler[$enfBirimId]['kod'] ?? '') ?> · <?= (int) $enfYil ?></strong></span>
          </div>

          <form method="POST" action="portfoy">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="enf_toplu">
            <input type="hidden" name="para_birimi_id" value="<?= (int) $enfBirimId ?>">
            <input type="hidden" name="yil" value="<?= (int) $enfYil ?>">

            <div class="enf-izgara">
              <?php $buYil = (int) date('Y'); $buAy = (int) date('n');
              foreach ($aylar as $ayNo => $ayAd):
                $hucre = $enfIzgara[$ayNo];
                $gelecek = ($enfYil > $buYil) || ($enfYil === $buYil && $ayNo > $buAy);
              ?>
              <div class="enf-ay<?= $hucre['oran'] !== null ? ' dolu' : '' ?><?= $gelecek ? ' gelecek' : '' ?>">
                <label for="enf-<?= $ayNo ?>"><?= e($ayAd) ?></label>
                <div class="enf-giris">
                  <input type="text" inputmode="decimal" id="enf-<?= $ayNo ?>" name="oran[<?= $ayNo ?>]"
                         value="<?= $hucre['oran'] !== null ? e(rtrim(rtrim(number_format($hucre['oran'], 2, ',', ''), '0'), ',')) : '' ?>"
                         placeholder="<?= $gelecek ? '—' : '0,00' ?>" autocomplete="off" <?= $gelecek ? 'disabled' : '' ?>>
                  <span class="birim">%</span>
                </div>
                <?php if ($hucre['id'] !== null): ?>
                <button type="submit" form="enf-sil-<?= (int) $hucre['id'] ?>" class="enf-sil" title="Bu ayın kaydını sil">temizle</button>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>

            <div class="enf-alt">
              <div class="enf-ozet">
                <?php if ($enfYilOzet['oran'] !== null): ?>
                  <strong><?= (int) $enfYil ?> yılı bileşik enflasyonu:</strong>
                  <span class="mono"><?= e(pf_pct($enfYilOzet['oran'])) ?></span>
                  <span class="pf-mini muted">(<?= (int) $enfYilOzet['ayAdet'] ?>/12 ay girildi)</span>
                <?php else: ?>
                  <span class="pf-mini muted">Bu yıl için henüz oran girilmemiş.</span>
                <?php endif; ?>
              </div>
              <button type="submit" class="btn pf-btn-fit">Bu Yılı Kaydet</button>
            </div>
          </form>

          <?php /* Her ay hücresinin "temizle" düğmesi için gizli tekil silme formları */ ?>
          <?php foreach ($enfIzgara as $ayNo => $hucre): if ($hucre['id'] === null) continue; ?>
          <form method="POST" action="portfoy" id="enf-sil-<?= (int) $hucre['id'] ?>" class="pf-gizli-form"
                data-confirm="<?= e($aylar[$ayNo] . ' ' . $enfYil) ?> enflasyon kaydı silinecek. Emin misiniz?">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="enf_sil">
            <input type="hidden" name="enf_id" value="<?= (int) $hucre['id'] ?>">
            <input type="hidden" name="geri_birim" value="<?= (int) $enfBirimId ?>">
            <input type="hidden" name="geri_yil" value="<?= (int) $enfYil ?>">
          </form>
          <?php endforeach; ?>

          <div class="pf-note">
            <strong>Aylık</strong> oran girilir, yıllık değil — sistem aylık oranların bileşik çarpımıyla istediğiniz iki tarih arasını kendisi hesaplar.
            Aynı ayı tekrar kaydederseniz üzerine yazılır. Deflasyon için negatif değer (örn. <em>-0,4</em>) yazabilirsiniz.
            Ana para biriminizin (<?= e($anaKod) ?>) oranları "Reel Getiri", dolar referans biriminin (<?= e($usdRefKod) ?>) oranları ise "<?= e($usdRefKod) ?> Reel" hesabında kullanılır.
          </div>

          <!-- Girilen tüm kayıtların özeti: para birimine göre ayrı ayrı -->
          <?php if (!empty($enfListe)): ?>
          <div class="section-head" style="margin-top:22px;">
            <h3 style="font-size:.92rem;">Girilmiş Tüm Veriler</h3>
            <div class="desc">Para birimi ve yıl bazında özet — bileşik yıllık oran ve kaç ayın girildiği.</div>
          </div>
          <div class="enf-ozet-grid">
            <?php foreach ($birimler as $bid => $b):
              $seri = $enfAll[$bid] ?? [];
              if (empty($seri)) continue;
              $yillar = $enfBirimOzet[$bid]['yillar']; ?>
            <div class="enf-ozet-kart">
              <div class="ust"><strong><?= e($b['kod']) ?></strong> <span class="pf-mini muted"><?= e($b['ad']) ?></span></div>
              <?php foreach ($yillar as $y): $yo = pf_yillikEnflasyon($seri, $y); ?>
              <a href="portfoy?tab=veriler&amp;enfb=<?= $bid ?>&amp;enfy=<?= (int) $y ?>" class="satir">
                <span><?= (int) $y ?></span>
                <span class="mono <?= ($yo['oran'] ?? 0) >= 0 ? '' : 'pos' ?>"><?= $yo['oran'] !== null ? e(pf_pct($yo['oran'])) : '—' ?></span>
                <span class="pf-mini muted"><?= (int) $yo['ayAdet'] ?>/12</span>
              </a>
              <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>

        </div>

      </div>
    </div>

  </main>
</div>

<!-- ===================== MODAL: VARLIK ===================== -->
<div class="pf-modal" id="modal-varlik">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-varlik-baslik">Yeni Varlık</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="portfoy" id="form-varlik">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="varlik_ekle" id="varlik-action">
      <input type="hidden" name="varlik_id" value="" id="varlik-id">
      <div class="pf-2col">
        <div class="field">
          <label for="varlik-ad">Varlık adı</label>
          <input type="text" name="ad" id="varlik-ad" maxlength="100" placeholder="örn. Gram Altın, Tüpraş, Bitcoin" required>
        </div>
        <div class="field">
          <label for="varlik-kod">Rozet kodu</label>
          <input type="text" name="kod" id="varlik-kod" maxlength="16" placeholder="örn. XAU, TUPRS, BTC" required>
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="varlik-tur">Kategori</label>
          <select name="tur_id" id="varlik-tur" class="pf-select">
            <?php foreach ($turler as $tid => $t): ?>
            <option value="<?= $tid ?>"><?= e($t['ad']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="varlik-renk">Renk (boş = otomatik)</label>
          <input type="text" name="renk" id="varlik-renk" maxlength="7" placeholder="#C99700">
        </div>
      </div>
      <div class="field pf-check">
        <label><input type="checkbox" name="doviz_varligi" value="1" id="varlik-doviz"> Bu bir döviz/nakit varlığı — fiyatı döviz kuruna bağla</label>
      </div>
      <div class="pf-2col">
        <div class="field" id="alan-birim">
          <label for="varlik-birim">Fiyatın para birimi</label>
          <select name="para_birimi_id" id="varlik-birim" class="pf-select">
            <?php foreach ($birimler as $bid => $b): ?>
            <option value="<?= $bid ?>" <?= $bid === $anaId ? 'selected' : '' ?>><?= e($b['kod']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" id="alan-bagli" hidden>
          <label for="varlik-bagli">Bağlanacak döviz kuru</label>
          <select name="bagli_para_birimi_id" id="varlik-bagli" class="pf-select">
            <?php foreach ($birimler as $bid => $b): ?>
            <option value="<?= $bid ?>"><?= e($b['kod'] . ' — ' . $b['ad']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" id="alan-fiyat">
          <label for="varlik-fiyat">Güncel birim fiyat (opsiyonel)</label>
          <input type="text" inputmode="decimal" name="guncel_fiyat" id="varlik-fiyat" placeholder="örn. 4.250,75" autocomplete="off">
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="varlik-komisyon">Komisyon / makas <span class="pf-mini muted">(%, boş = yok)</span></label>
          <input type="text" inputmode="decimal" name="komisyon_oran" id="varlik-komisyon" placeholder="örn. 3" autocomplete="off">
        </div>
        <div class="field">
          <label for="varlik-stopaj">Stopaj <span class="pf-mini muted">(%, boş = yok)</span></label>
          <input type="text" inputmode="decimal" name="stopaj_oran" id="varlik-stopaj" placeholder="örn. 10" autocomplete="off">
        </div>
      </div>
      <div class="pf-note" style="margin:-6px 0 14px;">
        <strong>Komisyon</strong>, bugün bozdurursanız kaybedeceğiniz makastır: gram altın referans fiyatı 6.000 TL ve komisyon %3 ise,
        kuyumcu sizden <strong>5.820 TL</strong>'ye alır — portföy değeri bu fiyattan hesaplanır. Alış işlemlerini zaten ödediğiniz gerçek
        fiyattan girdiğiniz için komisyon maliyete <em>ayrıca</em> eklenmez.
        <strong>Stopaj</strong> yalnızca <em>kârdan</em> kesilir; zarardaysanız hesaplanmaz, ana paranıza dokunmaz.
      </div>
      <?php if (pf_varlikSutunVar($pdo, 'uyari_gun')): ?>
      <div class="pf-2col">
        <div class="field">
          <label for="varlik-uyari">Uyarı eşiği <span class="pf-mini muted">(gün, boş = genel ayar)</span></label>
          <input type="number" min="1" max="3650" name="v_uyari_gun" id="varlik-uyari" placeholder="genel: <?= (int) $uyariGun ?>">
        </div>
        <div class="field">
          <label for="varlik-kritik">Kritik eşik <span class="pf-mini muted">(gün, boş = genel ayar)</span></label>
          <input type="number" min="1" max="3650" name="v_kritik_gun" id="varlik-kritik" placeholder="genel: <?= (int) $kritikGun ?>">
        </div>
      </div>
      <div class="pf-note" style="margin:-6px 0 14px;">
        <strong>Hatırlatma süresi:</strong> bu varlığın fiyatı kaç gün güncellenmezse "uyarı", kaç gün sonra "kritik" sayılsın?
        Nadiren fiyatı değişen bir varlık için örneğin <em>30 gün / 180 gün</em> yazabilirsiniz. Boş bırakırsanız
        Veriler &amp; Ayarlar'daki genel eşikler (<?= (int) $uyariGun ?> / <?= (int) $kritikGun ?> gün) geçerli olur.
      </div>
      <?php endif; ?>
      <div class="field">
        <label for="varlik-notlar">Not (opsiyonel)</label>
        <input type="text" name="notlar" id="varlik-notlar" maxlength="255">
      </div>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn" id="varlik-kaydet">Kaydet</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== MODAL: İŞLEM ===================== -->
<div class="pf-modal" id="modal-islem">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-islem-baslik">Yeni İşlem</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="portfoy" id="form-islem">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="islem_ekle" id="islem-action">
      <input type="hidden" name="islem_id" value="" id="islem-id">
      <div class="field">
        <label for="islem-varlik">Varlık</label>
        <select name="varlik_id" id="islem-varlik" class="pf-select" <?= empty($varliklar) ? 'disabled' : '' ?>>
          <?php foreach ($aktifVarliklar as $vid => $v): ?>
          <option value="<?= $vid ?>"><?= e($v['kod'] . ' — ' . $v['ad']) ?></option>
          <?php endforeach; ?>
          <?php if (!empty($pasifVarliklar)): ?>
          <?php /* Pasif varlıklar YENİ işlemde listelenmez; bu grup yalnızca eski bir
                    işlemi düzenlerken JS tarafından geri eklenir (portfoy.js). */ ?>
          <optgroup label="Pasif (arşiv)" data-pasif-grup="1">
            <?php foreach ($pasifVarliklar as $vid => $v): ?>
            <option value="<?= $vid ?>"><?= e($v['kod'] . ' — ' . $v['ad']) ?></option>
            <?php endforeach; ?>
          </optgroup>
          <?php endif; ?>
        </select>
      </div>
      <div class="field">
        <label>İşlem tipi</label>
        <div class="pf-radio-row">
          <label class="pf-radio"><input type="radio" name="tip" value="alis" checked> Alış</label>
          <label class="pf-radio"><input type="radio" name="tip" value="satis"> Satış</label>
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="islem-miktar">Miktar</label>
          <input type="text" inputmode="decimal" name="miktar" id="islem-miktar" placeholder="örn. 2,5" autocomplete="off" required>
        </div>
        <div class="field">
          <label for="islem-fiyat">Birim fiyat <span class="pf-mini muted" id="islem-fiyat-birim"></span></label>
          <input type="text" inputmode="decimal" name="birim_fiyat" id="islem-fiyat" placeholder="işlem günü fiyatı" autocomplete="off" required>
        </div>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="islem-tarih">Tarih</label>
          <input type="date" name="tarih" id="islem-tarih" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="field">
          <label for="islem-notlar">Not (opsiyonel)</label>
          <input type="text" name="notlar" id="islem-notlar" maxlength="255">
        </div>
      </div>
      <div class="pf-preview" id="islem-preview" hidden></div>
      <details class="pf-adv">
        <summary>Gelişmiş: o tarihteki kur ve fiyatlar (geçmiş tarihli işlemler için)</summary>
        <div class="pf-note" style="margin-top:8px;">Geçmiş tarihli bir işlem giriyorsanız, <strong>işlem günündeki</strong> dolar kurunu ve gram altın fiyatını yazmanız yeterli — karşılıkları (kaç dolar / kaç gram altın ettiğini) sistem kendisi hesaplar. Boş bırakırsanız <em>güncel</em> kur ve fiyatlar kullanılır.</div>
        <div class="pf-3col">
          <div class="field">
            <label for="islem-tusd">O tarihte 1 <?= e($usdRefKod) ?> kaç <?= e($anaKod) ?>?</label>
            <input type="text" inputmode="decimal" name="t_usd" id="islem-tusd" autocomplete="off"
                   placeholder="<?= $usdKur > 0 ? 'bugün: ' . e(pf_price($usdKur)) : 'örn. 41,25' ?>">
          </div>
          <div class="field">
            <label for="islem-taltin">O tarihte 1 gr altın kaç <?= e($anaKod) ?>?</label>
            <input type="text" inputmode="decimal" name="t_altin" id="islem-taltin" autocomplete="off"
                   placeholder="<?= $altinAna > 0 ? 'bugün: ' . e(pf_price($altinAna)) : 'örn. 4.150' ?>">
          </div>
          <div class="field" id="islem-tkur-wrap" hidden>
            <label for="islem-tkur">O tarihte 1 <span id="islem-tkur-kod">—</span> kaç <?= e($anaKod) ?>?</label>
            <input type="text" inputmode="decimal" name="t_kur" id="islem-tkur" autocomplete="off" placeholder="varlığın kote edildiği birim">
          </div>
        </div>
        <div class="pf-preview" id="islem-karsilik-onizleme" hidden></div>
      </details>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn" <?= empty($varliklar) ? 'disabled' : '' ?>>Kaydet</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== MODAL: PARA BİRİMİ ===================== -->
<div class="pf-modal" id="modal-birim">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-birim-baslik">Yeni Para Birimi</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="portfoy" id="form-birim">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="birim_ekle" id="birim-action">
      <input type="hidden" name="birim_id" value="" id="birim-id">
      <div class="pf-2col">
        <div class="field">
          <label for="birim-kod">Kod</label>
          <input type="text" name="kod" id="birim-kod" maxlength="10" placeholder="örn. CHF" required>
        </div>
        <div class="field">
          <label for="birim-sembol">Sembol (opsiyonel)</label>
          <input type="text" name="sembol" id="birim-sembol" maxlength="8" placeholder="₣">
        </div>
      </div>
      <div class="field">
        <label for="birim-ad">Ad</label>
        <input type="text" name="ad" id="birim-ad" maxlength="60" placeholder="örn. İsviçre Frangı" required>
      </div>
      <div class="field" id="alan-birim-kur">
        <label for="birim-kur">Kur — 1 birim = ? <?= e($anaKod) ?></label>
        <input type="text" inputmode="decimal" name="kur" id="birim-kur" placeholder="örn. 46,80" autocomplete="off">
        <div class="field-hint muted" id="birim-kur-hint">Boş bırakılırsa sonra Fiyatlar sekmesinden girebilirsiniz.</div>
      </div>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn">Kaydet</button>
      </div>
    </form>
  </div>
</div>

<!-- ===================== MODAL: KATEGORİ ===================== -->
<div class="pf-modal" id="modal-tur">
  <div class="pf-modal-backdrop" data-modal-close></div>
  <div class="pf-modal-card">
    <div class="pf-modal-head">
      <h3 id="modal-tur-baslik">Yeni Kategori</h3>
      <button type="button" class="pf-modal-x" data-modal-close aria-label="Kapat">&times;</button>
    </div>
    <form method="POST" action="portfoy" id="form-tur">
      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
      <input type="hidden" name="action" value="tur_ekle" id="tur-action">
      <input type="hidden" name="tur_id" value="" id="tur-id">
      <div class="field">
        <label for="tur-ad">Kategori adı</label>
        <input type="text" name="ad" id="tur-ad" maxlength="60" required>
      </div>
      <div class="pf-2col">
        <div class="field">
          <label for="tur-renk">Renk</label>
          <input type="color" name="renk" id="tur-renk" value="#0E9384">
        </div>
        <div class="field">
          <label for="tur-sira">Sıra</label>
          <input type="number" name="sira" id="tur-sira" min="0" max="999" value="0">
        </div>
      </div>
      <div class="field">
        <label for="tur-hedef">Hedef portföy payı % (opsiyonel)</label>
        <input type="text" inputmode="decimal" name="hedef_yuzde" id="tur-hedef" placeholder="örn. 25">
        <div class="field-hint muted">Girerseniz Özet sekmesinde "Hedef vs Gerçekleşen" grafiği oluşur.</div>
      </div>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary" data-modal-close>Vazgeç</button>
        <button type="submit" class="btn">Kaydet</button>
      </div>
    </form>
  </div>
</div>

<script type="application/json" id="pf-data"><?= json_encode($pfData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
<script src="<?= asset('assets/js/chart.umd.js') ?>"></script>
<script src="<?= asset('assets/js/auth.js') ?>"></script>
<script src="<?= asset('assets/js/portfoy.js') ?>"></script>
<?php $altMenuAktif = 'portfoy'; require __DIR__ . '/includes/alt_menu.php'; ?>
</body>
</html>
