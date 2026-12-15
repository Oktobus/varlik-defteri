<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
http_response_code(404);
$kod = 404;
$baslik = 'Sayfa bulunamadı';
$mesaj = 'Aradığınız sayfa taşınmış veya hiç var olmamış olabilir.';
require __DIR__ . '/includes/hata_sayfasi.php';
