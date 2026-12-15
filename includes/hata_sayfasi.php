<?php
/* SPDX-License-Identifier: AGPL-3.0-or-later
 * Varlık Defteri - Lisans: LICENSE | Telif ve kaynak gösterme şartları: NOTICE */
/**
 * Ortak hata sayfası şablonu.
 * Sunucu yolu, PHP sürümü, veritabanı adı gibi hiçbir teknik ayrıntı
 * göstermez — bilgi sızıntısını önlemek için bilinçli olarak sadedir.
 */
$kod     = $kod     ?? 404;
$baslik  = $baslik  ?? 'Bir şeyler ters gitti';
$mesaj   = $mesaj   ?? 'Lütfen daha sonra tekrar deneyin.';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title><?= (int) $kod ?> · Varlık Defteri</title>
<style>
  body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f5f9;
       font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;color:#0f172a}
  .k{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:40px 34px;text-align:center;
     box-shadow:0 8px 30px rgba(15,23,42,.07);max-width:420px;margin:20px}
  .n{font-size:3.4rem;font-weight:800;line-height:1;color:#1d4ed8;margin:0}
  h1{font-size:1.05rem;margin:12px 0 6px}
  p{font-size:.9rem;color:#64748b;margin:0 0 22px}
  a{display:inline-block;background:#1d4ed8;color:#fff;text-decoration:none;font-weight:600;
    font-size:.86rem;padding:10px 18px;border-radius:9px}
</style>
</head>
<body>
  <div class="k">
    <p class="n"><?= (int) $kod ?></p>
    <h1><?= htmlspecialchars($baslik, ENT_QUOTES, 'UTF-8') ?></h1>
    <p><?= htmlspecialchars($mesaj, ENT_QUOTES, 'UTF-8') ?></p>
    <a href="login">Giriş sayfasına dön</a>
  </div>
</body>
</html>
