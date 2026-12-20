<p align="center">
  <img src="assets/img/logo.png" alt="Varlık Defteri logosu" width="96">
</p>

<h1 align="center">Varlık Defteri</h1>

<p align="center">Yatırım portföyü ve gelir-gider takibi için, kendi sunucunuzda çalışan bir PHP ve MariaDB web uygulaması.</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/lisans-AGPL--3.0--or--later-blue" alt="Lisans: AGPL-3.0-or-later"></a>
</p>

<p align="center">
  <img src="docs/tanitim.png" alt="Varlık Defteri portföy ekranı" width="100%">
</p>

## Genel bakış

Varlık Defteri kişisel finans takibi için bir web uygulamasıdır. İki ana bölümü vardır: yatırım portföyü takibi ve gelir-gider (bütçe) takibi. PHP ve MariaDB ile yazılmıştır; bir framework ya da Composer bağımlılığı kullanmaz. Grafikler için depoya eklenmiş Chart.js kullanılır.

Fiyatlar, kurlar ve enflasyon oranları kullanıcı tarafından elle girilir. Sunucu tarafında dış bir servise bağlantı yapılmaz. Tek dış bağlantı, arayüzdeki yazı tiplerinin Google Fonts'tan yüklenmesidir ([Gizlilik](#gizlilik)).

Uygulama çok kullanıcılıdır: her kullanıcı kendi hesabıyla giriş yapar ve yalnızca kendi verisini görür. Yöneticiler için ayrı bir yönetim paneli vardır.

## Özellikler

### Portföy (`portfoy.php`)

Yedi sekme var: Özet, Varlıklar, İşlemler, Fiyatlar, Analiz, Geçmiş Tarih, Veriler & Ayarlar.

- Varlıklar türlere ayrılır. Yeni hesapta şu türler hazır gelir: Kıymetli Madenler, Yatırım Fonları, Hisse Senetleri, Kripto Paralar, Döviz & Nakit, Diğer. Tür eklenebilir, düzenlenebilir, silinebilir. Her tür için hedef portföy payı girilebilir.
- Alış ve satış işlemleri kaydedilir. Gerçekleşen (satılmış) ve gerçekleşmemiş (elde duran) kâr/zarar hesaplanır.
- Her varlık için komisyon (makas) ve stopaj oranı girilebilir. Bunlar düşüldükten sonraki net değer de gösterilir.
- Birden fazla para birimi kullanılabilir. Değerler ana para birimine çevrilir. Altın ve dolar bazında karşılaştırma yapılır.
- Aylık enflasyon oranları girilebilir. Bu verilerle enflasyondan arındırılmış (reel) kâr/zarar hesaplanır.
- Fiyat geçmişi tutulur. Bir fiyat belirli bir süredir güncellenmediyse uyarı çıkar. Bu süre genel olarak ve varlık bazında ayarlanabilir.
- Varlık pasife alınabilir. Pasif varlık listelerde gizlenir, kayıtları silinmez.
- Geçmiş Tarih sekmesinde seçilen bir tarihteki portföy durumu görülebilir.

### Bütçe (`butce.php`)

Beş sekme var: Hesaplar, Hareketler, Analiz, Geçmiş Tarih, Kategoriler.

- Banka, nakit ve kredi kartı hesapları tanımlanır. Kredi kartı için limit, hesap kesim günü, son ödeme günü ve asgari ödeme oranı girilir.
- Gelir, gider ve hesaplar arası transfer kaydedilir. Farklı para birimindeki hesaplar arasındaki transferde karşı hesaba geçen tutar ayrıca girilir.
- Kredi kartıyla yapılan taksitli harcama bir kez girilir. Her taksit kendi ayına ayrı bir gider olarak yazılır (en fazla 36 taksit). Kredi kartı ekstre ödemesi ayrıca işaretlenir.
- Gelir ve gider kategorileri eklenebilir, düzenlenebilir, silinebilir.
- Analiz sekmesinde kategoriye göre dağılım ve son 12 ayın aylık gelir-gider grafiği görülür.
- Bir kategori "yatırım" olarak işaretlenebilir. Yatırım olarak işaretli gider kategorisindeki kayıtlar harcama sayılmaz. Yatırım olarak işaretli gelir kategorisindeki kayıtlar (ör. bozdurulan yatırımın geri dönen anaparası) gelir sayılmaz. Bu kayıtlar analizde ayrı gösterilir.
- Bir kategori "düzeltme" olarak işaretlenebilir. Bu kategorideki kayıtlar analizde ne gelir ne gider sayılır.

### Diğer sayfalar

- **Detaylı analiz** (`analiz.php`, `analiz2.php`): Portföy sayfasındaki Analiz sekmesinin daha ayrıntılı hâlleri. Yalnızca okuma yapar, veri değiştirmez.
- **Mali durum raporu** (`cikti.php`): Portföy ve bütçe verilerini tek sayfalık, yazdırılabilir bir rapor olarak gösterir. Tarayıcının yazdırma penceresinden PDF olarak kaydedilebilir.
- **Yönetim paneli** (`admin/`): Kullanıcı listesi ve arama, kullanıcı engelleme ve engeli kaldırma, yönetici yetkisi verme ve alma, kullanıcıyı tüm verileriyle silme, panelde yapılan işlemlerin kaydı.
- Mobil ekranlar için ayrı bir stil dosyası (`assets/css/mobil.css`) var.

### Güvenlik

- Parolalar ve PIN bcrypt (cost 12) ile saklanır.
- Oturum, kullanıcı çıkış yapana kadar açık kalır. 15 dakika işlem yapılmazsa oturum kilitlenir. Kullanıcı 6 haneli bir PIN tanımladıysa kilit PIN ile açılır, tanımlamadıysa yeniden parola ile giriş yapılır.
- Bir hesap aynı anda tek cihazda açık kalabilir. Başka bir cihazdan giriş yapılırsa önceki cihazdaki oturum kapanır.
- Yanlış parola denemeleri IP başına 3, hesap başına 5 ile sınırlıdır. Yanlış PIN denemeleri IP başına 3 ile sınırlıdır. Sınır aşılırsa giriş 40 dakika engellenir.
- Kayıt formu aynı oturumdan 10 dakikada en fazla 5 kez gönderilebilir.
- Veri değiştiren tüm formlarda CSRF koruması var. Kullanıcı girdisi içeren tüm veritabanı sorgularında hazırlanmış ifadeler (prepared statements) kullanılır. Ekrana basılan veriler HTML kaçışından geçer.
- PHP tarafında nonce kullanan bir Content-Security-Policy ve diğer güvenlik başlıkları gönderilir. Apache'de `mod_headers` açıksa `.htaccess` de ek başlıklar ekler.
- Profil fotoğrafları diskte AES-256-GCM ile şifreli durur. Şifreleme anahtarı kullanıcının parolası, PIN'i ve cihaz güven çereziyle ayrı ayrı şifrelenmiş olarak saklanır.
- Son 30 girişin kaydı (IP, tarayıcı, cihaz, tarih) tutulur ve kullanıcının ana sayfasında gösterilir.
- `config/`, `includes/`, `sql/`, `storage/`, `tools/` ve `uploads/` klasörlerine `.htaccess` ile web erişimi kapatılmıştır.

---

## Ekran görüntüleri

Görüntüler bu depodaki kod PHP 8.3 (Apache) ve MariaDB 11 ile çalıştırılarak, 1280×800 tarayıcı penceresinde alınmıştır. Kullanıcı, hesaplar, varlıklar ve tutarlar kurgusaldır; gerçek kişi veya piyasa verisi değildir. "Örnek Sanayi A.Ş." gibi adlar uydurmadır.

### Portföy

<table>
<tr>
<td width="50%" valign="top"><b>Ana sayfa</b><br><img src="docs/ekran/ana-sayfa.png" alt="Ana sayfa" width="100%"><br><sub>Hesaplar, kısayollar ve toplam varlık özeti</sub></td>
<td width="50%" valign="top"><b>Portföy · Özet</b><br><img src="docs/ekran/portfoy-ozet.png" alt="Portföy · Özet" width="100%"><br><sub>Toplam değer, komisyon sonrası net, kâr/zarar ve reel kâr/zarar</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><b>Portföy · Varlıklar</b><br><img src="docs/ekran/portfoy-varliklar.png" alt="Portföy · Varlıklar" width="100%"><br><sub>Türlere ayrılmış varlıklar, ortalama maliyet ve getiri</sub></td>
<td width="50%" valign="top"><b>Portföy · İşlemler</b><br><img src="docs/ekran/portfoy-islemler.png" alt="Portföy · İşlemler" width="100%"><br><sub>Aylara göre gruplanmış alış ve satış kayıtları</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><b>Portföy · Analiz</b><br><img src="docs/ekran/portfoy-analiz.png" alt="Portföy · Analiz" width="100%"><br><sub>TRY, USD ve gram altın bazında nominal ve reel getiri</sub></td>
<td width="50%" valign="top"><b>Portföy · Geçmiş Tarih</b><br><img src="docs/ekran/portfoy-gecmis-tarih.png" alt="Portföy · Geçmiş Tarih" width="100%"><br><sub>Seçilen bir tarihteki portföy ve bütçe durumu</sub></td>
</tr>
</table>

### Bütçe ve analiz

<table>
<tr>
<td width="50%" valign="top"><b>Bütçe · Hesaplar</b><br><img src="docs/ekran/butce-hesaplar.png" alt="Bütçe · Hesaplar" width="100%"><br><sub>Banka, nakit ve kredi kartı hesapları; dönem borcu ve gelecek taksitler</sub></td>
<td width="50%" valign="top"><b>Bütçe · Hareketler</b><br><img src="docs/ekran/butce-hareketler.png" alt="Bütçe · Hareketler" width="100%"><br><sub>Gelir, gider, transfer, taksit ve ekstre ödemesi kayıtları</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><b>Bütçe · Analiz</b><br><img src="docs/ekran/butce-analiz.png" alt="Bütçe · Analiz" width="100%"><br><sub>Kategoriye göre gider ve gelir dağılımı</sub></td>
<td width="50%" valign="top"><b>Detaylı analiz</b><br><img src="docs/ekran/detayli-analiz.png" alt="Detaylı analiz" width="100%"><br><sub>Seçilen ölçüte (ör. gram altın) göre kıyas ve dönem performansı</sub></td>
</tr>
</table>

### Mali durum raporu

<img src="docs/ekran/rapor.png" alt="Mali durum raporu" width="100%">

<sub>Portföy ve bütçe verilerinden oluşturulan yazdırılabilir rapor. Tarayıcının yazdırma penceresinden PDF olarak kaydedilebilir.</sub>

<details>
<summary><b>Mobil görünüm</b> (500 piksel genişlik)</summary>
<br>
<img src="docs/ekran/mobil.png" alt="Mobil görünümde ana sayfa, portföy ve bütçe" width="100%">

<sub>Soldan sağa: ana sayfa, portföy özeti, bütçe hesapları. Dar ekranlarda alt menü çıkar.</sub>
</details>

<details>
<summary><b>Portföy grafikleri</b></summary>
<br>
<img src="docs/ekran/portfoy-grafikler.png" alt="Portföy dağılımı ve değer grafikleri" width="100%">

<sub>Kategori dağılımı, zaman içindeki portföy değeri ve kategori içi dağılımlar.</sub>
</details>

Bu sürümde açık/koyu tema seçimi yoktur; arayüz yalnızca açık renklidir.

## Kurulum ve kullanım

### Gereksinimler

| Bileşen | Gereksinim |
|---|---|
| PHP | 8.1 veya üzeri |
| PHP eklentileri | `pdo_mysql`, `openssl`, `gd`, `mbstring` |
| Veritabanı | MariaDB. SQL dosyaları MariaDB'ye özgü `ADD COLUMN IF NOT EXISTS` sözdizimini kullanır, MySQL'de hata verir. |
| Web sunucusu | Apache, `.htaccess` desteği ve `mod_rewrite` açık olmalı. Uzantısız adresler (`/login` gibi) ve HTTPS yönlendirmesi `mod_rewrite` ile yapılır. |
| HTTPS | `.htaccess`, `localhost` ve `127.0.0.1` dışındaki HTTP isteklerini HTTPS'e yönlendirir. Canlı sunucuda SSL sertifikası gerekir. |

### Kurulum

#### 1. Dosyaları alın

```bash
git clone https://github.com/Oktobus/varlik-defteri.git
```

Klasörün içeriğini web sunucunuzun belge köküne ya da bir alt klasörüne koyun.

#### 2. Veritabanını kurun

phpMyAdmin'den veya `mysql` komut satırından `sql/` klasöründeki dosyaları şu sırayla çalıştırın:

| Sıra | Dosya | Ne yapar |
|---|---|---|
| 1 | `sql/kurulum.sql` | `db_varlik` veritabanını ve temel tabloları oluşturur |
| 2 | `sql/guncelleme_guvenlik.sql` | `users` tablosuna yetki, şifreli fotoğraf ve engelleme sütunlarını; `account_attempts` ve `admin_log` tablolarını ekler |
| 3 | `sql/guncelleme_revizyon.sql` | `avatar_key_dev` ve `active_session` sütunlarını ekler. Uygulama bu iki sütunu ilk açılışta kendisi de ekler. |

Bu dosyalar birden fazla kez çalıştırılabilir, mevcut veriyi silmez.

Eski bir sürümden güncelliyorsanız `sql/` klasöründeki diğer `guncelleme_*.sql` dosyalarını da çalıştırın (`yatirim_kategori`, `yatirim_bozum`, `duzeltme_kategori`, `pasif_analiz`). Sıfırdan kurulumda bu sütunlar `kurulum.sql` içinde zaten var.

SQL dosyaları `db_varlik` adında bir veritabanı kullanır. Hosting sağlayıcınız veritabanı adını kendisi belirliyorsa (ör. `hesap_db_varlik`), dosyalardaki `db_varlik` adını buna göre değiştirin ya da veritabanını panelden oluşturup `CREATE DATABASE` ve `USE` satırlarını çıkarın.

#### 3. Bağlantı bilgilerini girin

Veritabanı şifresini kod dosyalarına yazmayın. Örnek dosyayı kopyalayın:

```bash
cp config/config.local.example.php config/config.local.php
```

Sonra `config/config.local.php` dosyasını kendi bilgilerinizle düzenleyin:

```php
<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'db_varlik');
define('DB_USER', 'BURAYA_KULLANICI_ADINIZI_GIRIN');
define('DB_PASS', 'BURAYA_SIFRENIZI_GIRIN');
```

`config/config.local.php` dosyası `.gitignore` içindedir, Git'e eklenmez.

#### 4. Klasör izinleri

Web sunucusunun şu klasörlere yazabilmesi gerekir:

- `storage/` (veritabanı sütun kontrolünün işaret dosyası)
- `storage/sessions/` (oturum dosyaları)
- `storage/avatars/` (şifreli profil fotoğrafları)

Örnek: `chmod 750 storage storage/sessions storage/avatars`. Hosting yapınıza göre `755` ya da `775` gerekebilir.

#### 5. `.htaccess` ayarları

- Uygulamayı alt klasörde çalıştırıyorsanız (ör. `site.com/finance`), kök `.htaccess` dosyasındaki `# RewriteBase /` satırının başındaki `#` işaretini kaldırıp yolu yazın (ör. `RewriteBase /finance/`). Aynı dosyanın sonundaki `ErrorDocument 403 /403.php` ve `ErrorDocument 404 /404.php` satırlarındaki yolları da alt klasöre göre değiştirin (ör. `/finance/403.php`).
- Sitenizde henüz SSL sertifikası yoksa `.htaccess` içindeki HTTPS yönlendirme bloğunu geçici olarak yorum satırına alabilirsiniz. Sertifika kurulunca geri açın.

#### 6. İlk kullanıcı ve yönetici

1. Tarayıcıdan `/register` sayfasını açıp hesabınızı oluşturun.
2. phpMyAdmin'de şu sorguyu çalıştırarak hesabınıza yönetici yetkisi verin:

   ```sql
   UPDATE `users` SET `yetki` = 1 WHERE `username` = 'kullanici_adiniz';
   ```

3. Yönetim paneli `/admin/` adresindedir. Paneli yalnızca kendi IP adresinize açmak isterseniz `admin/.htaccess` içindeki `<RequireAll>`, `Require ip 1.2.3.4` ve `</RequireAll>` satırlarının başındaki `#` işaretlerini kaldırıp `1.2.3.4` yerine kendi IP adresinizi yazın.

---

### Kullanım

1. `/register` sayfasından hesap oluşturun ve giriş yapın. Girişten sonra cihazı güvenilir olarak işaretlemek isteyip istemediğiniz sorulur. Onaylarsanız ve hesabınızda PIN yoksa 6 haneli PIN belirleme sayfası açılır; onaylamazsanız doğrudan ana sayfaya geçilir.
2. Portföy sayfasının **Veriler & Ayarlar** sekmesinden ana para birimini, kurları ve isterseniz aylık enflasyon oranlarını girin. Yeni hesapta TRY, USD, EUR ve GBP tanımlı gelir; kurları siz girersiniz.
3. **Varlıklar** sekmesinden varlık ekleyin, **İşlemler** sekmesinden alış ve satışları girin.
4. Fiyatları **Fiyatlar** sekmesinden elle güncelleyin. Fiyat geçmişi bu güncellemelerden oluşur.
5. Bütçe sayfasında hesaplarınızı tanımlayın; gelir, gider ve transferleri girin.
6. **Rapor** sayfasından dönem seçip mali durum raporunu yazdırabilirsiniz.

## Nasıl çalışır

Her sayfa kendi PHP dosyasıdır. Sayfalar önce `config/config.php` (ayarlar, güvenlik başlıkları, oturum ayarları) ve `includes/auth_check.php` (oturum, kilit ve tek cihaz kontrolü) dosyalarını yükler, sonra veritabanına PDO ile bağlanır ve HTML üretir. Hesaplamalar sunucuda, `includes/portfoy_functions.php` ve `includes/butce_functions.php` içinde yapılır. Tarayıcı tarafındaki JavaScript arayüz etkileşimleri ve Chart.js grafikleri içindir.

```mermaid
flowchart LR
    T[Tarayıcı] -->|HTTPS| A["Apache<br/>.htaccess: yönlendirme,<br/>klasör erişim kısıtı"]
    A --> S["Sayfa<br/>portfoy.php, butce.php, ..."]
    S --> C["config/config.php<br/>CSP, oturum ayarları"]
    S --> K["includes/auth_check.php<br/>oturum, kilit, tek cihaz"]
    S --> F["includes/*_functions.php<br/>hesaplamalar"]
    F --> DB[("MariaDB<br/>db_varlik")]
    K --> DB
    S --> D["storage/<br/>oturumlar, şifreli fotoğraflar"]
```

Portföy hesapları şu verilerden türetilir:

```mermaid
flowchart TB
    I[Alış/satış işlemleri] --> M[Ağırlıklı ortalama maliyet]
    FG["Elle girilen fiyatlar<br/>ve fiyat geçmişi"] --> D[Güncel değer]
    KR[Elle girilen kurlar] --> D
    M --> KZ[Gerçekleşen ve gerçekleşmemiş K/Z]
    D --> KZ
    KZ --> R[Reel K/Z]
    EN[Aylık enflasyon oranları] --> R
    KZ --> KY[USD ve gram altın bazında kıyas]
```

- Her işlem kaydedilirken o günkü ana para birimi, USD ve gram altın karşılığı da saklanır. Altın ve dolar kıyasları bu değerlere dayanır.
- Hesap bakiyeleri saklanmaz; açılış bakiyesi ve hareketlerden her seferinde yeniden hesaplanır.
- Kredi kartında taksitli bir harcamanın her taksiti kendi ayına ayrı bir gider satırı olarak yazılır.

## Proje yapısı

```
├── index.php                           Açılış ekranı, bridge.php'ye yönlendirir
├── bridge.php                          Oturum durumuna göre doğru sayfaya yönlendirir
├── login.php, register.php, logout.php Giriş, kayıt, çıkış
├── pin_login.php, set_pin.php          PIN ile giriş, PIN belirleme
├── unlock.php                          Kilitli oturumu PIN ile açma
├── confirm_identity.php                Giriş sonrası cihaz onayı
├── dashboard.php                       Ana sayfa, profil ve güvenlik ayarları
├── portfoy.php                         Portföy
├── butce.php                           Bütçe
├── analiz.php, analiz2.php             Detaylı analiz
├── cikti.php                           Mali durum raporu
├── avatar.php                          Şifreli profil fotoğrafını çözüp gösterir
├── 403.php, 404.php                    Hata sayfaları
├── admin/                              Yönetim paneli
├── ajax/                               Kayıt formu için kullanıcı adı kontrolü
├── includes/                           Ortak fonksiyonlar, kimlik doğrulama, şifreleme
├── config/                             Yapılandırma
├── sql/                                Kurulum ve güncelleme SQL dosyaları
├── storage/                            Oturumlar ve şifreli fotoğraflar
├── uploads/                            Eski sürümden kalan şifresiz fotoğraflar
├── tools/                              Eski ve sahipsiz fotoğraf dosyalarını temizleyen komut satırı aracı
└── assets/                             CSS, JS (Chart.js dahil), görseller
```

---

## Geliştirme ve test

Projede otomatik test yoktur. Değişiklikten sonra en azından tüm PHP dosyalarının sözdizimini denetleyin:

```bash
find . -name '*.php' -print0 | xargs -0 -n1 php -l
```

Bu belge hazırlanırken 41 PHP dosyasının tamamı PHP 8.3.37 ile bu denetimden hatasız geçti. Uygulama PHP 8.3 + Apache + MariaDB 11 ortamında kurgusal verilerle çalıştırıldı ve yukarıdaki ekranlar tek tek açıldı. Başka PHP sürümleri ve web sunucuları denenmedi.

### Yerelde çalıştırma (XAMPP, Laragon)

1. Projeyi `htdocs` klasörüne koyun ve MariaDB'yi başlatın.
2. Kurulum bölümündeki 2. ve 3. adımları uygulayın.
3. Hataları ekranda görmek isterseniz yalnızca yerelde `config/config.php` içindeki `define('APP_ENV', 'production');` satırını `'development'` yapın. Canlı sunucuda `'production'` kalmalı.
4. `http://localhost/PROJE_KLASORU/` adresinden açın. HTTPS yönlendirmesi `localhost` için çalışmaz.

---

## Sınırlamalar

- Fiyat, kur ve enflasyon verisi otomatik çekilmez; hepsi elle girilir. Güncellenmeyen fiyatlar için uyarı gösterilir, ancak hesaplar son girilen değerle yapılır.
- Yalnızca MariaDB desteklenir; SQL dosyaları MySQL'de hata verir.
- Klasör erişim kısıtları `.htaccess` ile yapıldığı için yalnızca Apache'de geçerlidir. Nginx gibi başka bir sunucu kullanıyorsanız `config/`, `includes/`, `sql/`, `storage/`, `tools/` ve `uploads/` klasörlerini sunucu ayarlarında ayrıca kapatmanız gerekir.
- Parola sıfırlama sayfası yoktur. Profil fotoğrafının anahtarı kullanıcının parolasına bağlı olduğu için, ileride bir parola sıfırlama özelliği eklenirse sıfırlanan hesapların fotoğrafları geri alınamaz.
- Bir hesap aynı anda yalnızca tek cihazda açık kalabilir.
- Arayüz yalnızca Türkçedir ve yalnızca açık temalıdır.

### Güvenlik notları

- `storage/sessions/` içindeki oturum dosyaları hassastır. Depoya eklemeyin. `.gitignore` bunları dışarıda tutar, ancak dosyaları GitHub'ın web arayüzünden elle yüklerseniz `.gitignore` uygulanmaz. Bu klasörlerin boş olduğundan emin olun.
- Bir güvenlik açığı bulursanız herkese açık issue yerine depo sahibine doğrudan bildirin.

### Gizlilik

Uygulama sunucu tarafında dışarıya istek yapmaz. Ancak sayfalar yazı tiplerini Google Fonts'tan (`fonts.googleapis.com`, `fonts.gstatic.com`) yükler. Yani sayfayı açan kişinin tarayıcısı Google'a istek gönderir. Bunu istemiyorsanız yazı tiplerini kendi sunucunuza alıp sayfalardaki bağlantıları ve `config/config.php` içindeki Content-Security-Policy ayarını buna göre değiştirmeniz gerekir.

---

## Katkı

Hata bildirimi ve öneriler için issue açabilirsiniz. Pull request göndermeden önce değişikliği kısaca bir issue'da yazmanız iyi olur.

## Lisans

Proje [GNU AGPL v3](LICENSE) lisansıyla yayınlanmıştır. Kısaca:

- Kişisel veya ticari amaçla kullanabilir, değiştirebilir ve dağıtabilirsiniz.
- Kaynak göstermeniz gerekir: telif bildirimini ve [`NOTICE`](NOTICE) dosyasını koruyun, özgün yazara ve bu depoya atıf yapın.
- Değiştirdiğiniz sürümü dağıtıyorsanız ya da web hizmeti olarak sunuyorsanız, değiştirilmiş hâlin tam kaynak kodunu aynı lisansla (AGPL-3.0) herkese açık yayınlamanız gerekir.
- Yazılımı değiştirmeden, yalnızca kendi kullanımınız için çalıştırıyorsanız bir şey yayınlamanız gerekmez.

Ek şartlar ve üçüncü taraf bileşenler (`assets/js/chart.umd.js`, [Chart.js](https://www.chartjs.org) v4.4.9, MIT lisanslı) için [`NOTICE`](NOTICE) dosyasına bakın.

Atıf örneği: *"Varlık Defteri tabanlıdır, © Oktobus, https://github.com/Oktobus/varlik-defteri (AGPL-3.0)"*

Bu bölüm yalnızca bir özettir. Bağlayıcı metin, [`LICENSE`](LICENSE) dosyasındaki GNU AGPL v3 metni ve [`NOTICE`](NOTICE) dosyasındaki ek şartlardır.
