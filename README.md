# Eğitim ve Okul Yönetim Öğrenci Ödev ve Proje Teslim Portalı

Bu proje, Dicle Üniversitesi Ergani MYO öğrencilerinin derslere katılabildiği, ödevlerini PDF/ZIP olarak teslim edebildiği ve akademisyenlerin not ile geri bildirim girebildiği güvenli bir web portalıdır.

> Bu proje Dicle Üniversitesi Ergani MYO 2026-2027 Güz Dönemi İnternet Programcılığı 2 dersi kapsamında gerçekleştirilmiştir.

## İçindekiler
0. Site : http://127.0.0.1:8000/index.php
1. [Özellikler](#özellikler)
2. [Teknoloji ve veritabanı](#teknoloji-ve-veritabanı)
3. [Kurulum](#kurulum)
4. [Demo hesapları](#demo-hesapları)
5. [Kullanım akışı](#kullanım-akışı)
6. [Güvenlik](#güvenlik)
7. [Ekran görüntüleri](#ekran-görüntüleri)
8. [Dizin yapısı](#dizin-yapısı)
9. [Canlıya alma notları](#canlıya-alma-notları)

## Özellikler

- **Öğrenci:** Hesapla giriş, ders kataloğunu görüntüleme ve derse katılma; ödevleri ve son tarihleri görme; son tarih geçmeden PDF/ZIP dosyası yükleme, değiştirme veya silme; puan ve akademisyen geri bildirimini görüntüleme.
- **Akademisyen:** Ödev oluşturma, listeleme, düzenleme ve silme; öğrenci teslimlerini indirme; puan (ödevin belirlediği üst sınıra kadar) ve yazılı geri bildirim girme.
- **Yönetici:** Dersler, kullanıcı hesapları, ödevler ve teslimler için yönetim ekranları; hesap rolü atama.
- Türkçe, mobil uyumlu arayüz; yaklaşan son tarihler ve son teslim hareketleri gösterge paneli.

## Teknoloji ve veritabanı

- PHP 8.1 veya üzeri; saf PHP, harici Composer paketi gerektirmez.
- PDO ve SQLite: ilişkisel şema `database/schema.sql` içinde dışa aktarılmıştır.
- İlişkili tablolar: `users`, `courses`, `enrollments`, `assignments`, `submissions`.
- PHP uzantıları: `pdo_sqlite`, `fileinfo`, `mbstring`, `session`.

## Kurulum

1. Depoyu klonlayıp proje klasörüne geçin:

   ```bash
   git clone https://github.com/hantek1907-code/ogrenci-odev-ve-proje-teslim-portal-.git
   cd ogrenci-odev-ve-proje-teslim-portal-
   ```

2. SQLite veritabanını ve demo kullanıcı/ders/ödev kayıtlarını hazırlayın:

   ```bash
   php scripts/init.php --demo
   ```

   Yalnızca tabloları oluşturmak için `php scripts/init.php` komutunu kullanabilirsiniz. Veritabanı varsayılan olarak `storage/portal.sqlite` konumuna yazılır. Başka bir konum seçmek için `DB_PATH=/tam/yol/portal.sqlite` ortam değişkenini hem kurulum hem uygulama komutlarında tanımlayın.

3. Geliştirme sunucusunu başlatın:

   ```bash
   php -S 127.0.0.1:8000 -t public
   ```

4. Tarayıcıda <http://127.0.0.1:8000> adresini açıp demo hesaplarından biriyle giriş yapın.

Demo hesaplarının şifreleri örnek amaçlıdır; herkese açık/canlı kurulumda kullanmayın. Güvenli kullanım için demo verileri kaldırıp yeni hesapları yönetici ekranından oluşturun.

## Demo hesapları

| Rol | E-posta | Şifre |
|---|---|---|
| Yönetici | `admin@example.test` | `Admin123!` |
| Akademisyen | `akademisyen@example.test` | `Akademisyen123!` |
| Öğrenci | `ogrenci@example.test` | `Ogrenci123!` |

`--demo` seçeneği bu başlangıç hesaplarını, örnek bir dersi, derse kayıtlı öğrenciyi ve 30 gün sonraki örnek ödevi oluşturur. Komut tekrar çalıştırıldığında demo kullanıcıları, ders ve ödev çoğaltılmaz.

## Kullanım akışı

1. Yönetici giriş yapıp akademisyen/öğrenci hesabı ve ders oluşturur, akademisyeni derse atar.
2. Öğrenci ders kataloğundan derse katılır.
3. Akademisyen ödev açıklamasını, son teslim tarihini ve tam puanı yayımlar.
4. Öğrenci son tarih gelmeden PDF veya ZIP dosyasını yükler. Son tarih geçince sistem yeni teslimi ve değişikliği reddeder.
5. Akademisyen teslim dosyasını indirip not ve geri bildirim kaydeder; öğrenci değerlendirmeyi kendi teslim geçmişinde görür.

## Güvenlik

- PDO prepared statements ile veritabanı sorguları; parola saklama `password_hash()`, giriş doğrulaması `password_verify()` kullanır.
- SESSION tabanlı oturum, başarılı girişte oturum kimliği yenileme, CSRF tokenı ve rol bazlı erişim kontrolleri uygulanır.
- Ekrana basılan kullanıcı/veri girdileri `htmlspecialchars()` üzerinden geçirilir; formlar sunucu tarafında doğrulanır.
- Yüklemeler yalnızca PDF/ZIP uzantısı ve MIME içeriğiyle kabul edilir, 20 MB ile sınırlıdır ve tahmin edilemeyen adlarla `storage/uploads/` altında saklanır. Dosya indirme oturum ve kullanıcı yetkisi kontrolünden geçer.
- Geliştirme sunucusu yalnızca yerel test içindir. Canlı ortamda HTTPS, güncel PHP, uygun dosya/klasör izinleri ve düzenli veritabanı/yükleme yedeklemesi kullanın.
- 20 MB dosya sınırını kullanabilmek için PHP yapılandırmasında `upload_max_filesize=20M` ve `post_max_size=22M` ayarlayın.

## Ekran görüntüleri

### Giriş ekranı

![Türkçe giriş ekranı](docs/screenshots/login.png)

### Akademisyen gösterge paneli

![Gösterge paneli](docs/screenshots/dashboard.png)

## Dizin yapısı

```text
config/database.php        PDO bağlantısı
database/schema.sql        Dışa aktarılmış ilişkisel SQLite şeması
public/index.php           Giriş noktası, sayfalar ve form işlemleri
public/assets/style.css    Duyarlı arayüz stilleri
scripts/init.php           Veritabanı ve demo verisi kurulumu
src/bootstrap.php          Oturum, CSRF, rol ve çıktı yardımcıları
storage/uploads/           Erişim denetimli ödev dosyaları
docs/screenshots/          README ekran görüntüleri
```

## Canlıya alma notları

Bu uygulama sunucu tarafı PHP ve PDO gerektirir; GitHub Pages PHP çalıştırmadığı için kaynak kod deposunu doğrudan çalışan web sitesine dönüştürmez. Uygulamayı PHP ve SQLite destekleyen bir web sunucusunda `public/` dizinini web kökü olarak ayarlayarak yayımlayın. Demo hesaplarını canlıya taşımayın.
