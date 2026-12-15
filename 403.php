<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
http_response_code(403);
$kod = 403;
$baslik = 'Erişim engellendi';
$mesaj = 'Bu içeriği görüntüleme yetkiniz yok.';
require __DIR__ . '/includes/hata_sayfasi.php';
