<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * =====================================================================
 *  YÖNETİM PANELİ — İŞ MANTIĞI
 * =====================================================================
 *  Kullanıcı listeleme, engelleme (ban), engel kaldırma, yetki verme ve
 *  bir kullanıcıyı TÜM verileriyle birlikte kalıcı olarak silme.
 *
 *  Buradaki tüm sorgular hazır ifade (prepared statement) kullanır ve
 *  hiçbir kullanıcı girdisi doğrudan SQL'e yazılmaz.
 */

/* =====================================================================
 *  DENETİM KAYDI (audit log)
 * ===================================================================== */
function adminLog(PDO $pdo, array $admin, string $action, ?int $targetId, ?string $targetUsername, ?string $detail = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_log (admin_id, admin_username, action, target_id, target_username, detail, ip_address)
             VALUES (:aid, :auser, :act, :tid, :tuser, :det, :ip)'
        );
        $stmt->execute([
            'aid'   => (int) $admin['id'],
            'auser' => (string) $admin['username'],
            'act'   => $action,
            'tid'   => $targetId,
            'tuser' => $targetUsername,
            'det'   => $detail !== null ? mb_substr($detail, 0, 255) : null,
            'ip'    => getClientIp(),
        ]);
    } catch (PDOException $e) {
        error_log('admin_log yazilamadi: ' . $e->getMessage());
    }
}

/* =====================================================================
 *  KULLANICI LİSTESİ (arama + sayfalama)
 * ===================================================================== */
function adminUserCount(PDO $pdo, string $q = '', string $filter = ''): int
{
    [$where, $params] = adminUserFilter($q, $filter);
    $stmt = $pdo->prepare('SELECT COUNT(*) AS c FROM users ' . $where);
    $stmt->execute($params);
    return (int) ($stmt->fetch()['c'] ?? 0);
}

function adminUserList(PDO $pdo, string $q = '', string $filter = '', int $page = 1, int $perPage = 20): array
{
    [$where, $params] = adminUserFilter($q, $filter);

    // LIMIT/OFFSET parametre olarak bağlanamadığı için tam sayıya zorlanır
    $perPage = max(5, min(100, $perPage));
    $page    = max(1, $page);
    $offset  = ($page - 1) * $perPage;

    $sql = 'SELECT id, username, email, full_name, yetki, status, pin_enabled, avatar_file,
                   banned_at, ban_reason, created_at, updated_log, last_login_log
            FROM users ' . $where . '
            ORDER BY id DESC
            LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Arama ve filtre koşulunu güvenli biçimde üretir */
function adminUserFilter(string $q, string $filter): array
{
    $conds = [];
    $params = [];

    $q = trim($q);
    if ($q !== '') {
        $conds[] = '(username LIKE :q1 OR email LIKE :q2 OR full_name LIKE :q3)';
        // LIKE joker karakterlerini etkisizleştir
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $params['q1'] = $like;
        $params['q2'] = $like;
        $params['q3'] = $like;
    }

    switch ($filter) {
        case 'banned':
            $conds[] = "status = 'banned'";
            break;
        case 'active':
            $conds[] = "status = 'active'";
            break;
        case 'admin':
            $conds[] = 'yetki = 1';
            break;
    }

    return [$conds ? 'WHERE ' . implode(' AND ', $conds) : '', $params];
}

/** Tek kullanıcıyı getirir */
function adminGetUser(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Kullanıcının verilerinin sayısal özeti (silmeden önce ne kaybedileceğini göstermek için) */
function adminUserStats(PDO $pdo, int $userId): array
{
    $tables = [
        'varliklar'            => 'Varlık',
        'varlik_islemleri'     => 'Varlık işlemi',
        'hesaplar'             => 'Hesap / kart',
        'hesap_hareketleri'    => 'Gelir-gider hareketi',
        'harcama_kategorileri' => 'Kategori',
        'para_birimleri'       => 'Para birimi',
        'fiyat_gecmisi'        => 'Fiyat geçmişi kaydı',
        'enflasyon'            => 'Enflasyon kaydı',
    ];
    $out = [];
    foreach ($tables as $table => $label) {
        try {
            // Tablo adı sabit bir beyaz listeden gelir, kullanıcı girdisi değildir
            $stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM `$table` WHERE user_id = :u");
            $stmt->execute(['u' => $userId]);
            $out[$label] = (int) ($stmt->fetch()['c'] ?? 0);
        } catch (PDOException $e) {
            $out[$label] = 0;
        }
    }
    return $out;
}

/* =====================================================================
 *  BAN / ENGEL KALDIRMA
 *  Banlanan kullanıcının VERİLERİ SİLİNMEZ; yalnızca sisteme girişi
 *  engellenir. Açık oturumu da ilk istekte otomatik düşer
 *  (bkz. auth_check.php > sessionStillValid).
 * ===================================================================== */
function adminBanUser(PDO $pdo, array $admin, int $targetId, string $reason = ''): array
{
    if ($targetId === (int) $admin['id']) {
        return ['ok' => false, 'msg' => 'Kendi hesabınızı engelleyemezsiniz.'];
    }

    $target = adminGetUser($pdo, $targetId);
    if (!$target) {
        return ['ok' => false, 'msg' => 'Kullanıcı bulunamadı.'];
    }
    if ($target['status'] === 'banned') {
        return ['ok' => false, 'msg' => 'Bu kullanıcı zaten engelli.'];
    }

    $reason = mb_substr(trim($reason), 0, 255);

    $stmt = $pdo->prepare(
        "UPDATE users
            SET status = 'banned',
                banned_at = NOW(),
                ban_reason = :r,
                banned_by = :by,
                remember_token = NULL   -- güvenilir cihaz kaydı da iptal edilir
          WHERE id = :id"
    );
    $stmt->execute(['r' => $reason !== '' ? $reason : null, 'by' => (int) $admin['id'], 'id' => $targetId]);

    adminLog($pdo, $admin, 'ban', $targetId, $target['username'], $reason);

    return ['ok' => true, 'msg' => '"' . $target['username'] . '" engellendi. Verileri sistemde duruyor, ancak giriş yapamayacak.'];
}

function adminUnbanUser(PDO $pdo, array $admin, int $targetId): array
{
    $target = adminGetUser($pdo, $targetId);
    if (!$target) {
        return ['ok' => false, 'msg' => 'Kullanıcı bulunamadı.'];
    }
    if ($target['status'] !== 'banned') {
        return ['ok' => false, 'msg' => 'Bu kullanıcı zaten engelli değil.'];
    }

    $stmt = $pdo->prepare(
        "UPDATE users SET status = 'active', banned_at = NULL, ban_reason = NULL, banned_by = NULL WHERE id = :id"
    );
    $stmt->execute(['id' => $targetId]);

    adminLog($pdo, $admin, 'unban', $targetId, $target['username'], null);

    return ['ok' => true, 'msg' => '"' . $target['username'] . '" hesabının engeli kaldırıldı.'];
}

/* =====================================================================
 *  YETKİ VERME / ALMA
 * ===================================================================== */
function adminSetYetki(PDO $pdo, array $admin, int $targetId, int $yetki): array
{
    $yetki = $yetki === 1 ? 1 : 0;

    if ($targetId === (int) $admin['id'] && $yetki === 0) {
        return ['ok' => false, 'msg' => 'Kendi yönetici yetkinizi kaldıramazsınız.'];
    }

    $target = adminGetUser($pdo, $targetId);
    if (!$target) {
        return ['ok' => false, 'msg' => 'Kullanıcı bulunamadı.'];
    }

    // Sistemde en az bir yönetici kalmalı
    if ($yetki === 0) {
        $c = (int) ($pdo->query("SELECT COUNT(*) AS c FROM users WHERE yetki = 1 AND status = 'active'")->fetch()['c'] ?? 0);
        if ($c <= 1) {
            return ['ok' => false, 'msg' => 'Sistemde en az bir aktif yönetici kalmalıdır.'];
        }
    }

    $pdo->prepare('UPDATE users SET yetki = :y WHERE id = :id')->execute(['y' => $yetki, 'id' => $targetId]);
    adminLog($pdo, $admin, $yetki === 1 ? 'grant_admin' : 'revoke_admin', $targetId, $target['username'], null);

    return ['ok' => true, 'msg' => '"' . $target['username'] . '" için yönetici yetkisi ' . ($yetki === 1 ? 'verildi' : 'kaldırıldı') . '.'];
}

/* =====================================================================
 *  KULLANICIYI TÜM VERİLERİYLE SİLME
 *
 *  Yabancı anahtarların bir kısmı RESTRICT olduğu için silme işlemi
 *  BAĞIMLILIK SIRASINA GÖRE ve tek bir işlem (transaction) içinde
 *  yapılır: ya hepsi silinir ya da hiçbiri. Şifreli profil fotoğrafı
 *  dosyası da diskten kaldırılır.
 * ===================================================================== */
function adminDeleteUser(PDO $pdo, array $admin, int $targetId): array
{
    if ($targetId === (int) $admin['id']) {
        return ['ok' => false, 'msg' => 'Kendi hesabınızı bu panelden silemezsiniz.'];
    }

    $target = adminGetUser($pdo, $targetId);
    if (!$target) {
        return ['ok' => false, 'msg' => 'Kullanıcı bulunamadı.'];
    }

    // Son aktif yönetici silinemesin
    if ((int) $target['yetki'] === 1) {
        $c = (int) ($pdo->query("SELECT COUNT(*) AS c FROM users WHERE yetki = 1 AND status = 'active'")->fetch()['c'] ?? 0);
        if ($c <= 1) {
            return ['ok' => false, 'msg' => 'Sistemdeki son yöneticiyi silemezsiniz.'];
        }
    }

    // Silinecek tablolar — bağımlılık sırasına göre (çocuktan ebeveyne)
    $order = [
        'hesap_hareketleri',
        'hesaplar',
        'harcama_kategorileri',
        'varlik_islemleri',
        'fiyat_gecmisi',
        'varliklar',
        'varlik_turleri',
        'enflasyon',
        'para_birimleri',
        'kullanici_ayarlari',
    ];

    try {
        $pdo->beginTransaction();

        foreach ($order as $table) {
            // Tablo adları yukarıdaki sabit listeden gelir (kullanıcı girdisi değil)
            $pdo->prepare("DELETE FROM `$table` WHERE user_id = :u")->execute(['u' => $targetId]);
        }

        // Bu kullanıcıya ait giriş denemesi kayıtları
        $pdo->prepare('DELETE FROM account_attempts WHERE identifier = :u1 OR identifier = :u2')
            ->execute(['u1' => mb_strtolower($target['username']), 'u2' => mb_strtolower($target['email'])]);

        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $targetId]);

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Kullanici silme hatasi (id=' . $targetId . '): ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'Kullanıcı silinemedi. Veritabanı bir bağlantı kaydını engelledi; ayrıntı sunucu günlüğüne yazıldı.'];
    }

    // Şifreli profil fotoğrafı dosyasını diskten sil
    avatarDeleteFile($target['avatar_file'] ?? null);

    // Eski sürümden kalmış olabilecek şifresiz fotoğrafı da temizle
    if (!empty($target['profile_photo'])) {
        $legacy = LEGACY_PHOTO_DIR . basename((string) $target['profile_photo']);
        if (is_file($legacy)) {
            @unlink($legacy);
        }
    }

    adminLog($pdo, $admin, 'delete', $targetId, $target['username'], 'Tüm verileriyle birlikte silindi');

    return ['ok' => true, 'msg' => '"' . $target['username'] . '" ve bu kullanıcıya ait tüm veriler kalıcı olarak silindi.'];
}

/* =====================================================================
 *  PANEL ÖZET İSTATİSTİKLERİ
 * ===================================================================== */
function adminDashboardStats(PDO $pdo): array
{
    $one = static function (PDO $pdo, string $sql): int {
        try {
            return (int) ($pdo->query($sql)->fetch()['c'] ?? 0);
        } catch (PDOException $e) {
            return 0;
        }
    };

    return [
        'toplam'  => $one($pdo, 'SELECT COUNT(*) AS c FROM users'),
        'aktif'   => $one($pdo, "SELECT COUNT(*) AS c FROM users WHERE status = 'active'"),
        'engelli' => $one($pdo, "SELECT COUNT(*) AS c FROM users WHERE status = 'banned'"),
        'yonetici' => $one($pdo, 'SELECT COUNT(*) AS c FROM users WHERE yetki = 1'),
        'bugun'   => $one($pdo, 'SELECT COUNT(*) AS c FROM users WHERE DATE(created_at) = CURDATE()'),
    ];
}

/** Kullanıcının son giriş kaydını (JSON log içinden) okur */
function adminSonGiris(?string $loginLogJson): ?array
{
    if (!$loginLogJson) {
        return null;
    }
    $decoded = json_decode($loginLogJson, true);
    if (!is_array($decoded) || !$decoded) {
        return null;
    }
    return end($decoded) ?: null;
}
