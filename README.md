# Ders Programı Hazırlama Projesi

## Gereksinimler

- PHP 8.0+
## Kod Dökümantasyonu

### Kurulum
Apache yapılandırmasını yaptıktan sonra apache rewrite modu aktif edilmeli
```bash

a2enmod rewrite

```
Composer ve nmp paketleri yüklenmeli
```bash

composer install
cd Public/assets/
npm install
```
.env dosyası oluşturulup düzenlenmeli 
```bash

cd App
cp .env.example .env
```
Veri tabanı oluşturulup setup.sql bu veritabanında çalıştırılmalı
```mysql
Create database schedule CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'kullanici_adi'@'localhost' IDENTIFIED BY 'parola';
GRANT ALL PRIVILEGES ON schedule.* TO 'kullanici_adi'@'localhost';
```
Dosya izinleri: Web sunucusu (`www-data`) ile komut satırı betikleri (`bin/`, testler) farklı kullanıcıyla çalışıyorsa
`Logs/` ve `App/storage/` klasörleri ortak grupta olmalı. Klasörlerdeki `setgid` biti yeni dosyaların grubunu korur;
uygulama log dosyalarını `0664`, storage klasörünü `0770` izinle oluşturur.
```bash
sudo usermod -aG www-data $USER          # oturumu kapatıp açınca geçerli olur
sudo chgrp -R www-data Logs App/storage
sudo chmod 2775 Logs && sudo chmod 2770 App/storage
sudo chmod g+rw Logs/*.log App/storage/*
```
## Notlar

- Bildirim sistemi (e-posta, site içi, telefon/tarayıcı) ve gereksinimleri: [docs/bildirimler.md](docs/bildirimler.md)

Hata mesajları Router sınıflarında toplanır. Daha alt katmanlarda hata mesajı gösterilmez. 