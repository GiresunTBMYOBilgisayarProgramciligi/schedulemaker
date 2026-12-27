# Bildirim Sistemi

Her bildirim, kullanıcının tercihine göre üç yolla ulaşır: **e-posta**, **site içi** (zil ve Bildirimler sayfası) ve **telefon/tarayıcı** (Web Push).

## Ne zaman, kime?

| Tür | Olay | Alıcı |
|---|---|---|
| `schedule_published` | Hoca programı yayınlandı | Hoca |
| `schedule_published` | Birim/bölüm/program programı yayınlandı | Kadrodaki hocalar ve orada ders veren diğer hocalar |
| `schedule_changed` | Yayınlanmış programdaki değişiklikler bildirildi | İlgili hoca |
| `note_added` | Program notu eklendi veya metni değişti | Notu görebilen herkes: hocanın kendi bölümünün ve **notun döneminde** ders verdiği bölümlerin başkanları, birimin müdür ve müdür yardımcıları, orada özel yetkisi olanlar (`ScheduleNotePolicy::manageNote`), hoca adına yazıldıysa hoca; yazan hariç |
| `note_answered` | Not yanıtlandı veya silindi | Notun sahibi hoca |
| `account_security` | Şifre sıfırlama istendi | Hesap sahibi (e-posta kapatılamaz; bağlantı yalnızca e-postadadır) |

Yeni hesap e-postası yalnızca e-postayla gider; kullanıcı henüz giriş yapamadığı için diğer yollar anlamsızdır.

## Akış

1. Bir olay (`App/Events`) dinleyicisini (`App/Listeners/Notify*`) çalıştırır veya `SchedulePublishService` doğrudan bildirim gönderir.
2. `App/Notifications` içindeki sınıf başlığı, metni, adresi ve e-postayı tanımlar.
3. `NotificationService::notify()` tercihlere bakar; site içi kaydı ekler, e-postayı ve push'u kuyruğa yazar. Bir yoldaki hata diğerlerini durdurmaz.
4. `bin/queue_runner.php` (cron, dakikada bir) iki kuyruğu da gönderir. Geçersiz abonelik (404/410) silinir, diğer hatalar en çok 3 kez denenir, 24 saati geçen push atılır.

## Yeni bildirim eklemek

`App/Notifications` altında `Notification` sınıfından türetin ve `(new NotificationService())->notify($user, new …)` çağırın. Kullanıcının ayrıca kapatabilmesi gerekiyorsa `NotificationType`'a yeni tür ekleyin; profil sayfasındaki tablo kendiliğinden güncellenir. Metin kilit ekranında görünebilir: gizli bilgi yazmayın.

## Telefon/tarayıcı bildirimleri

- `Public/sw.js` bildirimi gösterir, `Public/assets/js/notifications.js` aboneliği yönetir. Tarayıcılar yalnızca https (veya localhost) üzerinde izin verir.
- iPhone/iPad'de site Safari'den ana ekrana eklenip oradan açılmalıdır (`Public/manifest.webmanifest`).
- Sunucunun anahtarı `App/storage/vapid_keys.json` içindedir. Veritabanı başka bir kuruluma kopyalanırsa anahtar farklı olacağından gerçek kullanıcıların cihazlarına bildirim gitmez.
- Abonelik adresine sunucu istek gönderdiği için yalnızca bilinen push servisleri kabul edilir (`PushSubscriptionValidator`).
- E-postaların test (simülasyon) modu telefon/tarayıcı ve site içi bildirimleri kapsamaz; onlar yine gerçek kullanıcılara ulaşır.
