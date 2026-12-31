# Changelog

## [Yayınlanmadı]

> **Yükseltme sırası (v0.3.8'den geçişte):**
> 1. `update-database.sql` çalıştırılmalıdır (`notifications`, `notification_preferences`, `push_subscriptions`, `push_queue`, `push_follows`, `followed_schedule_states` tabloları). Yeni kod tablolar olmadan yönetim panelini açamaz.
> 2. `composer install --no-dev --optimize-autoloader` çalıştırılmalıdır (yeni bağımlılık: `minishlink/web-push`).
>
> **Yapılandırma:**
> - Telefon/tarayıcı bildirimleri için site **https** ile açılmalı ve `bin/queue_runner.php` cron ile dakikada bir çalışmalıdır (e-posta kuyruğuyla aynı görev).
> - Bildirim anahtarı ilk kullanımda `App/storage/vapid_keys.json` dosyasına üretilir; cron kullanıcısı bu dosyayı okuyabilmelidir. Dosya silinirse cihazlar, kullanıcı siteyi bir sonraki açışında yeniden kaydolur.
> - Sunucudan Google, Mozilla, Apple ve Microsoft bildirim servislerine HTTPS çıkışı açık olmalıdır.
>
> **Veri düzeltmesi:** `php bin/fix_lesson_semesters.php` yarıyılı kaymış dersleri raporlar; ders çıkarsa yedek alıp `--apply` ile düzeltin.

### Added
- `php bin/clear_midterm_changes.php`: ara sınavdan kalan, hocalara bildirilmemiş değişiklik kayıtlarını silen tek seferlik komut. `--apply` verilmezse yalnızca listeler.
- `php bin/shift_makeup_exams.php`: Salı başlayan bütünleme döneminde yanlış güne düşen sınavları gerçek gününe kaydıran tek seferlik komut. `--apply` verilmezse yalnızca listeler.
- `php bin/combine_makeup_exams.php`: finalde birleştirilmiş dersleri bütünlemede de birleştiren tek seferlik komut. `--apply` verilmezse yalnızca listeler.
- Finalde birleştirilen dersler, seçili gelen "Bütünlemede de birleştir" kutusuyla bütünlemede de birleştirilir. Mevcut bağlar değişmez.
- Salonları yetmediği için yarım kalan sınav, ders listesinde ayrı renkte, sınavının saatiyle ve "Salon ekle" düğmesiyle gösterilir; kalan kısım başka bir saate konursa uyarı çıkar.
- Sınav birleştirince bağlanan dersin kaldırılan sınavı ve eksik kalan salon sayısı bildirilir.
- **Bildirim sistemi:** E-postayla gönderilen bilgiler (program yayınlandı, programda değişiklik, program notuna yanıt, şifre sıfırlama isteği) menü çubuğundaki zilde ve Bildirimler sayfasında da görünür. Zil, sayfa açıkken yarım dakikada bir kendiliğinden güncellenir. Bildirimler 90 gün saklanır.
- **Telefon ve tarayıcı bildirimleri:** Kullanıcı profil sayfasından bulunduğu cihazda açar; site kapalıyken de bildirim gelir. Ekranı kapalı telefona gecikmeden ulaşması için yüksek öncelikle gönderilir. Çıkış yapılınca o cihazda kapanır. iPhone'da site önce ana ekrana eklenmelidir.
- **Öğrenci bildirimleri:** Giriş yapmamış öğrenci, ana sayfadaki "Bildirimleri aç" düğmesinden sınıfını seçerek (program henüz yayında olmasa da) o öğretim yılı için bildirim alır. Sınıfın ders veya sınav programı yayınlanınca hemen; yayındaki program değişince, son değişiklikten 30 dakika sonra (08.00–22.00 arası) değişen derslerin adıyla haber verilir. Yalnızca gözetmen değişirse ve geri alınan taşımalarda bildirim gitmez. Kişisel bilgi istenmez.
- **Bildirim tercihleri:** Profil sayfasında her bildirim türü için e-posta, site içi ve telefon/tarayıcı ayrı ayrı açılıp kapatılır. Şifre sıfırlama e-postası kapatılamaz.
- **Profil sayfası:** Bildirim Tercihleri ve Program Asistanı kartları kapalı gelir, başlıktaki düğmeyle açılır.
- **Program notu bildirimi:** Ders veya sınav programı notu eklendiğinde ya da metni değiştiğinde, notu görebilen herkese bildirilir; notu yazana gönderilmez.

### Changed
- Ders Atama sayfasında etkin olmayan dönem seçiliyken yalnızca öğretim elemanı değiştirilebilir; mevcut, saat, tür, yarıyıl, derslik türü ve bina bütün dönemlerde ortak olduğundan kilitlidir. UBS'den içe aktarma da kayıtlı derslerde aynı kuralı uygular.
- Ayarlardan etkin dönem değiştirilince, meslek yüksekokullarının bütün 2. sınıf dersleri, hocası atanmış olsun olmasın, o dönemin yarıyılına kendiliğinden geçer (Bahar 3 -> 4, Güz 4 -> 3); ayrıca komut çalıştırmak gerekmez.
- Yarıyılın dönemle değişmesi (3+1 düzeni) yalnızca meslek yüksekokullarında uygulanır; dört yıllık birimlerde Güz tek, Bahar çift yarıyıllar listelenir.
- Sınav değişikliği günlükleri ve hocalara giden değişiklik bildirimleri sınavın türünü (ara sınav, final, bütünleme) ve tarihini yazar; sınav birleştirme ve bağ kaldırma günlüklerinde tür ve ders adları da yer alır.
- Mobilde sınav programının hafta seçicisi, gün seçicinin hemen üstünde gösterilir; geniş ekranda yeri değişmedi.
- E-postası kayıtlı olmayan hocalar da yayınlama ve değişiklik bildirimlerini site içinden alır.

### Fixed
- Ders düzenleme sayfasında dersin hocası boş geliyordu, dönem de derse ait ilk atamanın dönemiydi. Artık etkin dönem ve o dönemin hocası seçili gelir; dönem değiştirilince o dönemin hocası gösterilir.
- "Değişiklikleri Bildir" penceresi yalnızca sayfada seçili program türünün (ders, ara sınav, final, bütünleme) ve dönemin değişikliklerini listeler ve gönderir; final ekranında ara sınavdan kalan değişiklikler görünmez.
- Sınav dönemi Pazartesi dışında bir gün başlıyorsa gün adı ile tarih uyuşmuyordu ("19.01.2027 Pazartesi"); tablo, Excel, takvim dosyası, uyarılar ve asistan artık aynı tarihi gösterir. Dönemden önceki günler "Sınav yok" olarak kapalıdır.
- Aynı programdaki derslerin birleşik sınavı düzenlenince program tablosunda üst ders yerine bağlanan dersin adı görünüyordu.
- Bağlanan dersin sınavı kilitliyken sınav birleştirmek, dersi iki ayrı sınavda bırakıyordu; artık önce kilidin açılması istenir.
- Telefonda yönetim panelinin sol menüsünde son öğeler ekranın altında kalıyordu; menünün tamamına kaydırarak ulaşılabiliyor.
- Telefonda ana sayfadaki ipucu etiketleri ekrana sığmadığı için sayfa yana kayıyordu.
- Ana sayfaya sınıf (`semester_no`) içeren bağlantıyla gelindiğinde seçili sınıf yerine tüm sınıflar açılıyordu.
- Ders atama sayfasında etkin olmayan bir dönem seçiliyken kaydetmek, 3. yarıyıl derslerini 4. yarıyıla taşıyordu; bu dersler Güz programının uygun ders listesinden kayboluyor, eklenen sınavları program sayfasında görünmüyordu.
- Silinen sınavlar günlüğe ve hocalara giden değişiklik listesine "dersi … silindi" diye yazılıyordu; artık "sınavı … silindi" yazılır.
- Not görme yetkisi denetimi, sorulan kullanıcı yerine kısmen oturumdaki kullanıcının yetkisine bakıyordu.
- Program notunu, hocanın yalnızca başka dönemlerde ders verdiği bölümlerin başkanları da görebiliyordu. Artık notun dönemine bakılır: hocanın kendi bölümünün ve o dönem ders verdiği bölümlerin başkanları, birimin müdür ve müdür yardımcıları ile orada özel yetkisi olanlar görür ve bildirim alır.

## [0.3.8] - 2026-12-26

> **Yükseltme sırası (v0.3.7'den geçişte):**
> 1. `update-database.sql` çalıştırılmalıdır (`user_ai_settings` tablosu). Koddan **önce** çalıştırılmalıdır; tablo yokken program düzenleme sayfaları açılmaz.
> 2. Kod güncellendikten sonra `composer install --no-dev --optimize-autoloader` çalıştırılmalıdır (yeni bağımlılıklar: `anthropic-ai/sdk`, `guzzlehttp/guzzle`).
>
> **Yapılandırma:**
> - Program asistanı için sunucudan `api.anthropic.com`, `generativelanguage.googleapis.com` ve `api.openai.com` adreslerine HTTPS çıkışı açık olmalıdır.
> - Kullanıcıların API anahtarları `App/.env` içindeki `APP_KEY` (yoksa `App/storage/app_key.key`) ile şifrelenir. İkisi de yoksa ve `App/storage` yazılamıyorsa anahtar kaydedilmez. Bu değer değişirse kullanıcılar anahtarlarını yeniden girer.
> - Ayarlar > Genel sayfasındaki **Site Adresi** doldurulmalıdır; e-postalardaki bağlantılar bu adresle oluşturulur.
> - Test (simülasyon) e-postaları artık `Logs/mail_log.html` dosyasına yazılır. Sunucuda önceki sürümden kalan `Public/mail_log.html` varsa silinmelidir; web'den erişilebilir ve şifre bağlantıları içerebilir.

### Added
- **Program asistanı:** Ders ve sınav programı düzenleme sayfalarının sağ altındaki düğmeyle açılan sohbet panelinde programlar hakkında soru sorulabilir ("Finalin ilk haftası salı günü hangi sınavlar var?", "Çarşamba 10'da kim gözetmen olabilir?"). Asistan yalnızca okur, programda değişiklik yapamaz.
  - Program düzenleme yetkisi olanlar kullanabilir. Her kullanıcı profil sayfasından kendi Claude, Gemini veya OpenAI API anahtarını girer ve modelini seçer; kullanım ücreti kendi hesabından düşer. Anahtar şifreli saklanır (AES-256-GCM), istenince silinir.
  - Yapay zekâ veritabanına bağlanmaz: soruya göre 17 salt okunur işlevden uygun olanları seçer, site yetkiyi denetleyip sonucu gönderir (liste: `docs/asistan_islevleri.md`). Hoca ayrıntıları yalnızca sitede o hocanın profilini görebilen kullanıcıya verilir. Hocaların program notları, e-posta adresleri ve parolalar gönderilmez.
  - Gözetmen önerisi, sınav düzenleme ekranındaki adayları ve sıralamayı (`ObserverRanking`) kullanır; istenmeyen bölüm ve hocalar sunucuda elenir.
  - Hata mesajları servisi, nedeni ve hata kodunu gösterir; servis geçici olarak yoğunsa istek yeniden denenir. Bir soru en fazla 110 saniye sürer, kullanıcı dakikada en fazla 10 soru sorabilir.
  - İstem önbelleği üç serviste de kullanılır: işlev listesi ve talimatlar her istekte aynıdır, değişen bilgiler son mesajda gider. Kullanım, uygulama günlüğündeki (`app`) "Asistan sorusu yanıtlandı" kaydının `tokens` alanından izlenir (`cached`: önbellekten okunan).
  - Sohbet kaydedilmez. İlk kullanımda verilerin yurt dışındaki servise aktarılacağı onaylatılır; KVKK Aydınlatma Metni'ne ilgili bölüm eklendi.
- **Site Adresi ayarı** (Ayarlar > Genel, yalnızca admin): E-postalardaki bağlantıların adresi (`general.app_url`).
- **E-posta günlüğü sayfası** (`/admin/maillog`, yalnızca admin): Simülasyon modunda yakalanan e-postalar buradan görülür ve temizlenir.

### Changed
- **Final sınavında günde en fazla 1 sınav kuralı:** Bir sınıfın günlük sınav sınırı artık sınav türüne göre belirlenir: final 1, ara sınav ve bütünleme 2 (`ExamType::maxExamsPerDay`). Sınav eklerken/taşırken çıkan uyarı, Sınav Analizleri sayfasındaki "Günlük Sınav Sınırı" sekmesi ve `bin/exam_daily_limit.php` bu sınırı kullanır. Kural eskisi gibi engelleyici değildir; onaylanırsa kayıt yapılır.
- **Program silmede "Bağlı dersleri de sil" seçeneği:** Toplu program silme onayında işaretlenirse programın dersleri de (birleşik sınavlardan pay ayrılarak, tüm program kayıtlarıyla) silinir; her ders için silme yetkisi kontrol edilir ve işlem tek transaction'da yapılır. Seçenek işaretlenmezse dersi olan program eskisi gibi silinmez; hata mesajında ders listesi özetlenir ("18 ders (İşyeri Uygulaması ×6, …)"). Onay metnindeki "tüm dersler de silinecektir" ifadesi gerçeği yansıtmadığı için düzeltildi.
- **Sınav türü seçimleri tarihe göre seçili gelir:** Sınav programı düzenleme sayfasında ve ders sayfasındaki Sınav Birleştir penceresinde ara sınav döneminin son gününe kadar ara sınav, sonrasında final, final döneminin (iki hafta) bitiminden sonra bütünleme seçili açılır. Tarihler ayarlardaki sınav dönemi başlangıç/bitiş tarihlerinden alınır; bitiş tarihi yoksa başlangıçtan dönem süresi kadar sonrası kullanılır (`ExamType::current`).
- **Gözetmen seçim listesi yeniden düzenlendi:** Tercih edilen saat işareti (`**`) kaldırıldı; bu işaret gözetmenin unvanına ekleniyor ve seçilince sınav kaydındaki gözetmen adına (program kartı, Excel/takvim çıktıları, e-postalar) yazılıyordu, birden çok tercih parçasıyla örtüşen saatlerde de tekrarlanıyordu ("****").
  - Tercih edilen saat, o gün dersi/sınavı olma ve gözetmenlik sayısı tek şablonda, adın sağında hizalı küçük ikonlarla gösterilir (★ tercih, kitap: o gün dersi var, onay: o gün sınavı var, göz: gözetmenlik sayısı); pencerede kısa bir açıklama satırı vardır, ayrıntı satırın ipucunda yazar. Kayda yalnızca ad yazılır.
  - Sıralama tek puanla yapılır (`ObserverRanking`): sınav saatini tercih eden hoca her zaman en üstte; ardından o gün dersi (sonra sınavı) olanlar öne çıkar, görev yükü bu avantajı törpüler (en az görevliden her fazla görev puan düşürür, en fazla 6 görevlik), eşitlikte az görevli önde.
  - Tercih, sınavın haftasına göre değerlendirilir (final sınavının haftaları ayrı).
- **Sınav Analizleri sınav tipi filtresi tüm sekmelere uygulanır:** Gözetmenlik dağılımı (grafik, özet kutuları ve tablo) artık yalnızca seçilen sınav tipindeki görevleri sayar; grafik ve tabloda yalnızca o tipin sütunu gösterilir (`UserRepository::getExamDutyStats` isteğe bağlı `onlyTypes` alır).
  - Filtrede "Tüm Sınavlar" seçeneği eklendi ve varsayılan oldu: sınav tipi seçilmezse tüm sınav tipleri analiz edilir. Sınıf çakışmaları, günlük sınav sınırı ve eksik sınav programı sekmelerinde sonuçlar her sınav tipi için hesaplanıp birleştirilir; program başlıklarında sınav tipi rozeti gösterilir.
  - Komut satırı betikleri (`bin/exam_class_conflicts.php`, `bin/exam_daily_limit.php`) `--type` verilmezse eskisi gibi ara sınavı analiz eder.
- **Mobilde gün gün program görünümü tüm sayfalarda:** Ana sayfa ve panodaki mobil tek gün görünümü (gün seçici, önceki/sonraki gün, kaydırma) profil, ders, derslik, program, bölüm, birim ve program düzenleme sayfalarındaki programlarda da kullanılır. Kod `getSchedule.js`'ten ayrı `scheduleView.js` dosyasına taşındı; program kartı düzenleme sonrası yenilendiğinde seçili gün korunur. Gün kısaltmaları ayırt edilebilir hale getirildi (Pzt/Paz, Cum/Cmt).

### Security
- **Yetki yükseltme kapatıldı:** Kullanıcı kendi yetki seviyesinin üzerinde rol atayamaz, kendisinden üst yetkideki kullanıcıyı düzenleyemez ve kendi yetkisini değiştiremez. Kural tekil, toplu ve Excel ile güncellemenin hepsinde geçerlidir (`UserPolicy::assign_role`, `manage_role`).
- **Yetki yönetimi kapsamı:** Admin dışındakiler yalnızca kendi birimleri içinde yetki verebilir ve görebilir. Birimle sınırlı müdür/müdür yardımcısı, birim alanını boşaltarak tüm birimlerde yetki kazanamaz veya veremez.
- **Taşımada hedef yetkisi:** Program, bölüm, derslik, bina, kullanıcı ve ders başka bir birim/bölüm/programa eklenirken veya taşınırken hedefte de yetki aranır (form, toplu güncelleme ve Excel).
- **Program kayıtları:** Ekleme, silme, taşıma ve kilitlemede işleme giren her kaydın gerçek programı denetlenir; istemcinin gönderdiği program numarasına güvenilmez. Hoca kendi programında yalnızca o dönem verdiği dersi yönetebilir ve dersini başkasına devredemez.
- **Ayarlar yalnızca admin:** Ayar kaydetme ve günlük temizleme uçları admin ile sınırlandı (müdür yardımcısı SMTP sunucusunu değiştirebiliyordu). Yetki kayıtları ayarlar ucundan değiştirilemez.
- **Bildirim kapsamı:** Bekleyen değişiklikler yalnızca yetkili olunan programlar için listelenir ve bildirilir; diğerleri kuyrukta kalır. Kısmi yetkiyle toplu yayında kapsamın tüm hocalarına e-posta gitmez.
- **Depolanmış XSS:** Program notları, düzenleyici geri bildirimi ve isimler ekrana yazılırken HTML olarak yorumlanmaz.
- **E-posta:** Simülasyon e-postaları web'den erişilebilen `Public` klasörü yerine `Logs` klasörüne yazılır. Bağlantı adresi istekteki host başlığı yerine ayarlardan alınır; sahte şifre sıfırlama bağlantısı üretilemez.
- **Nesne enjeksiyonu:** Kullanıcı metinleri seri çözülmez; seri çözme yalnızca dizi tipli sütunlarda ve sınıflar kapalı yapılır (`Model::fill`).
- `vlucas/phpdotenv` 5.6.3 → 5.8.1 (1 orta, 3 düşük seviyeli güvenlik uyarısı). Güncellemeden sonra sunucuda `composer install` çalıştırılmalıdır.

### Fixed
- **Ayarlar Türkçe yerel ayarlı sunucuda kaydedilemiyordu:** `maxDayIndex` anahtarındaki "I" harfi Türkçe yerelde `a-z` aralığına girmediği için bütün form reddediliyordu.
- **Kilitli sınav taşınınca kopyalanmıyor:** Eski kayıt silinemezse taşıma iptal edilir; sınav iki yerde kalmaz.
- **Bağlı dersin fazla saatleri kırpılırken bütün saatleri silinmiyor** (`TimeHelper::getDurationMinutes` saniyeli saat biçimini de okur).
- **Gözetmen veya derslik silinince bağlı sınav korunur:** Yalnızca silinen kaynağın kaydı kaldırılır ve sınav kayıtlarından da çıkarılır; önceden program açılamıyordu.
- **Bölüm başkanı atanınca başkanın şifresi bozulmuyor:** Rol güncellenirken kayıtlı şifre yeniden şifreleniyor, kullanıcı giriş yapamıyordu.
- **Ders birleştirme ve program kaydetme/silme programın kendi dönemini kullanır:** Etkin dönem dışındaki bir program düzenlenirken kayıtlar etkin döneme yazılabiliyordu.
- **Yayın bildirimi yalnızca gerçekten yayınlanan program varken gönderilir.**
- **Sınav eklerken gruplu dersler program ve yarıyıla göre ayrılır:** Aynı kodlu dersler farklı programlardaysa tek ders gibi birleştirilmez.
- **Toplu işlemde kaydedilemeyen ders ataması artık "başarılı" görünmez;** birimi olmayan müdür yetki ekranını kullanabilir.
- **Şifre sıfırlama formunda geçersiz girişte sunucu hatası (500) yerine doğrulama mesajı gösterilir.**
- **Program penceresinde sınav haftası geçişi çalışır;** mobilde sabit tablo başlığı yalnızca seçili günü gösterir. Sınav Analizleri sayfasındaki listelerde yükseklik sınırı kaldırıldı.
- **Tercih ettiği saat sınavla birebir aynı olan gözetmen atanabiliyor:** Gözetmenin takvimindeki tercih kaydı aynı saate görev yazılmasını engellediğinden sınav "Duplicate entry" veritabanı hatasıyla kaydedilemiyordu. Görev artık tercihin yerini alır; tercih görev kaydında (`detail.displaced_preferred`) saklanır ve sınav silinince ya da taşınınca geri yüklenir (`ExamScheduleService::displacePreferredSlot`).
- **Ders programında ders silinince hocanın tercihi geri geliyor:** Tercih edilen saate konan ders tercihin yerini alıyor, silindiğinde ya da taşındığında tercih geri yüklenmiyordu (geri yükleme çağrısı eski bir düzenlemede kaybolmuştu). Ders kısmen silinirse yalnızca boşalan saatin tercihi geri gelir; o saatte gruptaki başka bir ders duruyorsa tercih o ders de silinince döner.
- **Mobilde sınav haftası değişince tarih etiketi güncellenir:** Program düzenleme kartı yenilendikten sonra hafta değiştirildiğinde tablo değişiyor, gün seçicinin tarihi eski haftada kalıyordu.
- **Hoca programında gözetmenlik düzenlemesi kaydedilebiliyor:** Asıl sınav kaydı (`getExamPrimaryItem`) saatleri veritabanındaki gibi saniyeli (`13:00:00`) döndürüyordu; kaydederken bu kayıt silinecek öğe olarak geri gönderildiğinden "start_time geçersiz format (HH:MM olmalı)" doğrulama hatası alınıyordu. Saatler artık `HH:MM` döner.
- **Gözetmenlik görevi "bağlı olduğu asıl sınav kaydı bulunamadı" hatası:** Sınav ders, hoca ya da derslik takviminden eklendiğinde gözetmen/derslik kayıtlarına asıl sınav kaydının numarası (`detail.program_item_id`) yazılmıyordu; artık bu durumda dersin program takvimindeki öğesi bağlanır. Referansı boş olan ya da silinmiş bir kayda işaret eden eski görevler için asıl kayıt aynı dönem, sınav türü, zaman dilimi ve sınavın bağlı derslerinden bulunur (`ExamScheduleService::findPrimaryExamItem`), bu yüzden veritabanında düzeltme gerekmez.
- **Ders silindiğinde program takviminde artık kayıt kalmıyor:** Ders silinirken kardeş kayıtlar dersin *güncel* programında aranıyordu; ders programa yerleştirildikten sonra başka programa/yarıyıla taşındıysa eski programdaki kaydı, staj derslerinde ise staj düzenlemesi öncesinden kalan program kayıtları silinmiyordu. Bu kayıtlar program sayfasında ve program silmede "ders bulunamadı" hatası veriyordu. Ders silme ve ders birleştirme artık dersi içeren tüm program öğelerinden dersin payını çıkarır (`ScheduleItemRepository::purgeLessonReferences`).
  - Mevcut kayıtlar için `bin/clean_orphan_schedule_items.php` eklendi: varsayılan olarak yalnızca raporlar, `--apply` ile silinmiş derslerden kalan öğeleri temizler; var olan derslerin (geçmiş dönemler dahil) kayıtlarına dokunmaz.
- **Kullanıcı profil ve düzenleme sayfalarında kapalı bölüm/programlar da listelenir:** Bölüm ve program listeleri yalnızca aktif kayıtları getirdiğinden kadrosu kapalı (veya aktifliği tanımsız) bir bölümde olan hocanın bölümü "Bölüm Seçiniz" görünüyor, form kaydedilince bölüm/program bilgisi de siliniyordu. Bu iki formda liste uç noktaları `include_inactive` ile çağrılır (yetki kontrolü aynen uygulanır); kapalı birim, bölüm ve programlar "(Kapalı)" etiketiyle gösterilir.
- **Kullanıcı kendi profilini kaydedince üst birim bilgisi silinmiyor:** Profil sayfasında kadro alanları kilitli olan kullanıcıda (hoca, kendi profilini düzenleyen bölüm başkanı) kilitli alanlar formla gönderilmediği için sunucu rol, unvan, bölüm ve programı eski değerleriyle koruyordu ama üst birimi korumuyordu; kayıt sonrası `unit_id` boşalıyordu.
- **Final sınavının 2. haftasına eklenen tercih/müsait değil kayıtları 1. haftaya yazılıyordu:** Profil sayfasında tercih ekleme ve taşıma istekleri hafta bilgisini (`week_index`) göndermiyordu, sunucu da eksik bilgiyi 1. hafta sayıyordu. Uygunluk kontrolü de her zaman 1. haftanın tablosuna bakıyordu. Artık kaydın bırakıldığı hücrenin haftası gönderilir; silmede de kaydın bulunduğu haftanın tablosu esas alınır (`SingleScheduleHandler`). Uygun derslik/gözetmen listeleri ve uygun olmayan hücre boyaması da sürüklenen dersin bırakıldığı (ya da görünen) haftanın tablosundan haftayı alır (`ScheduleCard::activeWeekIndex`).
- **Hoca programında gözetmenlik görevi düzenleme:** Gözetmenlik görevinde "Sınavı Düzenle" seçildiğinde artık boş bir pencere açılmaz; görevin bağlı olduğu asıl sınav kaydı (derslikler, gözetmenler, süre) yüklenir ve düzenleme o kayıt üzerinden yapılır. Kullanıcının dersin programını düzenleme yetkisi yoksa uyarı gösterilir (`/ajax/getExamPrimaryItem`).
- **Şifre sıfırlama bağlantısı "geçersiz veya süresi dolmuş" hatası:** Her "Şifremi unuttum" isteği önceki bağlantıyı geçersiz kılıyordu; e-postalar kuyrukla gecikmeli gittiğinden birden çok istek yapan kullanıcı önce gelen (artık geçersiz) e-postadaki bağlantıya tıklayınca şifresini sıfırlayamıyordu. Yeni istekte artık yalnızca süresi dolmuş bağlantılar silinir; süresi dolmamış tüm bağlantılar çalışır ve şifre sıfırlanınca o e-postanın bütün bağlantıları silinir (`PasswordResetRepository::deleteExpiredByEmail`).

## [0.3.7] - 2026-12-11

> **Sunucu gereksinimi:** PhpSpreadsheet 5 en az PHP 8.2 ister. Güncellemeden sonra sunucuda `composer install --no-dev --optimize-autoloader` çalıştırılmalıdır.
>
> **Veritabanı güncellemesi gerekli (v0.3.6'dan geçişte):** `update-database.sql` çalıştırılmalıdır (`password_resets.expires_at` sütunu). Kod güncellenmeden önce çalıştırılmalıdır; aksi halde şifre sıfırlama bağlantıları doğrulanamaz.

### Changed
- **Yeni kullanıcıda şifre girilmez:** Kullanıcı ekleme formunda şifre alanı kaldırıldı. Hesap kimsenin bilmediği rastgele bir şifreyle açılır ve kullanıcıya kendi şifresini belirleyeceği tek kullanımlık bir bağlantı e-postayla gönderilir (7 gün geçerli, `PasswordResetService::sendAccountSetupLink`). Açık şifre e-postada, kuyrukta veya loglarda tutulmaz; veritabanında yalnızca token'ın hash'i saklanır.
  - Kullanıcı içe aktarmada "Yeni eklenen kullanıcılara şifre belirleme e-postası gönder" seçeneği vardır. İşaretlenirse yalnızca yeni eklenen kullanıcılara e-posta gider; işaretlenmezse kullanıcılar rastgele şifreyle, e-posta gönderilmeden kaydedilir ve şifrelerini "Şifremi unuttum" ile belirleyebilir.
  - Bağlantının süresi artık kayıtta tutulur (`password_resets.expires_at`): şifre sıfırlama 1 saat, hesap kurulumu 7 gün. Bağlantı açıldığında sayfa ve sonuç mesajı "şifre belirleme" metinleriyle gösterilir.
  - E-posta kuyruğa eklenemezse kullanıcı kaydı geri alınmaz; yönetici uyarı mesajıyla bilgilendirilir (içe aktarmada gönderilemeyen e-posta sayısı bildirilir). Göç ile kod güncellemesi arasında oluşturulan, süresi kaydedilmemiş sıfırlama bağlantıları 1 saat geçerli sayılır.

### Security
- Güvenlik açığı bildirilen bağımlılıklar güncellendi: `phpoffice/phpspreadsheet` 4.5.0 → 5.12.0 (`^5.10`; yüklenen dosyayla SSRF/RCE, XXE ve bellek/CPU tüketimi açıkları), `phpmailer/phpmailer` 7.1.1 → 7.5.0 (`^7.4`; başlık/adres enjeksiyonu açıkları). Kullanılmayan `psr/http-*` paketleri bağımlılıklardan çıktı.

### Fixed
- Gözetmen seçim listesinde staj dersleri "o gün dersi var" notuna ve sıralamaya katılmaz; hoca staj dersi için okula gelmediğinden yalnızca staj dersi olan gün boş sayılır (`AvailabilityService::observerDayNote`).

## [0.3.6] - 2026-12-11

> **Veritabanı güncellemesi gerekli (v0.3.5'ten geçişte):** `update-database.sql` dosyasının tamamı çalıştırılmalıdır; dosya yalnızca v0.3.5 sonrası değişiklikleri içerir. Hoca bağlantıları (`user_affiliations`) ders atamalarından dönem bazında yeniden oluşturulur. Mevcut `exam` bağlantıları ara sınava (`midterm-exam`) aktarılır; ders birleştirmesi olan dersler için final ve bütünleme bağlantıları da kurulur, yalnızca sınav birleştirmesi olanlar ara sınavda kalır. Şifre sıfırlama token'ları hash'li saklandığından bekleyen eski sıfırlama bağlantıları temizlenir.
>
> **Yapılandırma:** `App/.env` dosyasına isteğe bağlı `APP_KEY` ve `TRUSTED_PROXIES` ayarları eklendi (`App/.env.example`). `App/storage` klasörü web sunucusu kullanıcısı tarafından yazılabilir olmalıdır.

### Added
- **Sınav Analizleri Sayfası** (`/admin/examanalysis`, Takvim İşlemleri menüsü, yönetici grubu):
  - Gözetmenlik dağılımı, sınıf düzeyi çakışmaları, günlük sınav sınırını aşan sınıflar ve sınav programı tamamlanmamış dersler tek sayfada sekmeler halinde gösterilir; yıl, dönem, sınav tipi, birim ve bölüm filtresi vardır (`AdminPageController::getExamAnalysisPageData`).
  - Kayıtlı sınav programlarını analiz eden `ExamAnalysisService` ve aynı servisi kullanan `bin/exam_class_conflicts.php`, `bin/exam_daily_limit.php` komut satırı betikleri eklendi (text/json çıktı, çıkış kodu ile CI'da kullanılabilir).
- **Sınıf Düzeyi Çakışması Uyarısı**: Sınav ekleme, taşıma ve düzenlemede aynı programın farklı sınıf düzeylerindeki (1-2, 1-3 ...) sınavları aynı saate denk geliyorsa uyarı gösterilir; kullanıcı onaylarsa işlem devam eder. Sınav birleştirmesiyle bağlı dersler aynı sınav sayılır.
- **Gözetmen Görev Sayısı** (#60): Sınav gözetmeni seçim listesinde her hocanın düzenlenen sınav türündeki gözetmenlik görevi sayısı gösterilir ("· 3 görev"); aynı gün dersi/sınavı olma sıralaması korunarak, eşit durumda daha az görevli hoca üstte listelenir. Sayım Sınav Analizleri ile aynı kaynaktan gelir (`UserRepository::getExamDutyStats` artık isteğe bağlı `userIds` filtresi alır).

- **Excel Yazdırma Ayarları**: Excel çıktıları yazıcı ayarları hazır olarak indirilir (A4, dar kenar boşluğu, yatayda ortalı, içeriğe göre yatay/dikey yön — `BaseExcelExporter::applyPrintSetup`).
  - Ders/sınav ızgara çıktısında tek program tek sayfaya sığdırılır; birden çok program veya hafta içeren dosyalarda her biri ayrı sayfaya sığacak şekilde ölçek hesaplanıp aralarına sayfa sonu eklenir (Excel "Sığdır" seçeneğinde elle konan sayfa sonlarını yok saydığı için).
  - Liste çıktıları ve ders görevlendirme listesi sayfa genişliğine sığdırılır, yükseklik gerektiği kadar sayfaya bölünür; görevlendirme listesinde başlık satırı her sayfada tekrarlanır.
- **URL'den Sınav Türü**: Ana sayfada `type`/`schedule_type` parametresi kısa ve Türkçe adları da tanır (`?type=vize`, `final`, `butunleme`, `but` …; büyük/küçük harf ve Türkçe karakter farkı gözetilmez — `ExamType::fromAlias`). Tanınmayan tür ders programına düşer.
- **Panoda Sınav Programları**: Bölüm başkanı ve akademisyen panosunda ders ve sınav programları sekmeli gösterilir (`schedule_tabs_card` partial'ı).

### Changed
- **Ders/sınav birleştirme yetkileri genişletildi** (#134): Bölüm başkanı (ve aynı şekilde alt yönetici ile `MANAGE_LESSONS`/`MANAGE_SCHEDULE` yetkilileri) kendi bölümünün hocalarının başka bölümlerde verdiği derslerle birleştirme yapabilir.
  - Bir ders, kendisi kullanıcının kapsamındaysa ya da hocası kullanıcının hocalarındansa (kadrosu veya o dönem ders verdiği yerler) kapsamdadır (`LessonPolicy::combine`).
  - Ders ve sınav birleştirmede iki dersten birinin kapsamda olması yeterlidir; bağ kaldırma alt dersin veya üst dersin tarafından yapılabilir (`LessonController::authorizeCombineLessons`). Önceden iki dersin de kullanıcının bölümünde olması gerekiyordu.
  - Kullanıcının kapsamı dışındaki bir dersi etkileyen birleştirme ve bağ kaldırma işlemleri loglanır.
  - Ders sayfasında birleştirme yetkisi olmayan kullanıcıya bağlantı rozetleri kaldırma düğmesi olmadan gösterilir.
- **Hoca bağlantıları döneme göre** (`user_affiliations.semester`, `academic_year`): Bağlantılar ders atamalarından türetilir ve atama yapıldığında, hoca değiştiğinde, atama kaldırıldığında, dersin bölümü/programı değiştiğinde, ders silindiğinde ve kullanıcının kadrosu değiştiğinde yeniden hesaplanır (`UserAffiliationRepository::rebuild`). Önceden kayıtlar yalnızca ekleniyor, hiç silinmiyordu; hoca bir kez ders verdiği bölüme kalıcı olarak bağlı kalıyordu.
  - Bölüm başkanı/birim hoca listeleri, kullanıcı ve hoca programı yetkileri aktif dönemin bağlantılarını kullanır; hoca programı yetkisi ve gözetmen havuzu programın kendi dönemine bakar.
- **Sınav birleştirmesi sınav türüne özel**: `lesson_combinations.type` artık `'exam'` yerine sınav türünü (`midterm-exam`, `final-exam`, `makeup-exam`) tutar. Ara sınavda birleştirilen dersler finalde ayrı kalabilir; bir türdeki bağlantıyı kaldırmak diğer türlerin sınav programını bozmaz.
  - Kullanılmayan `/ajax/getExamCombinableLessons` uç noktası (`LessonController::getExamCombinableLessons`, `LessonService::getExamCombinableLessonsForSelect`) kaldırıldı; sınav birleştirme aday listesi ders sayfasında `LessonRepository::getExamCombineLessonList` ile gelir.
  - Ders sayfasındaki "Sınav Birleştir" modalına sınav türü seçimi eklendi; bağlı dersler her sınav türü için ayrı rozetle gösterilir ve rozet yalnızca o türün bağlantısını kaldırır.
  - Bağlantı rozetleri türe göre renklidir (Ders mavi, Ara Sınav yeşil, Final sarı, Bütünleme kırmızı — `ExamType::badgeClass`); "Bağlı Olduğu Ders" ve "Bağlı Dersler" listelerinde en çok bağlantısı olan ders üstte gösterilir.
  - "Sınav Birleştir" modalının ders listesinde, seçilen sınav türünde zaten bir derse bağlı olan dersler o türün renginde "Bağlı" rozetiyle işaretlenir; kime bağlı olduğu ipucunda gösterilir. Gruplu derslerin tüm grupları ilk grubun bağını gösterir (`LessonRepository::getExamParentNames`).
  - Sınav birleştirme ve kaldırma yalnızca seçilen türün ve dönemin sınav kayıtlarını temizler/kopyalar (önceden tüm türlerin ve tüm dönemlerin kayıtları siliniyordu).
  - `examParentLesson`/`examChildLessons` ilişkileri `exam_type` seçeneği gerektirir; `Lesson::getExamRootLessonId`, `getExamLinkedLessonIds`, `getExamScope`, `getExamAllLinkedLessonIds`, `getExamTotalSize` ilk parametre olarak sınav türünü alır.
  - Ders birleştirme üç sınav türü için de sınav bağlantısı kurar; alt ders bir türde farklı bir derse sınav bağlantısıyla bağlıysa açıklayıcı hata verir, aynı köke bağlıysa o tür atlanır.
  - Ders birleştirmede sınav bağları gruplu derslerde ilk gruplar arasında kurulur (ders bağı seçilen gruplar arasında kalır); aynı dersin iki grubu birleştirilince sınav bağı kurulmaz. İlişkiler işlem yapılan dönem için yüklenir.
  - Ders sayfasında gruplu dersin diğer gruplarında da ilk grubun sınav bağları gösterilir ve kaldırılabilir. Bağlı olmayan bir ders için sınav bağı kaldırma isteği reddedilir.
  - Sınav birleştirmede alt ders o türde zaten bir derse bağlıysa hata mesajı mevcut kök dersi programıyla birlikte gösterir ve çözümü söyler (alt ders yerine kök dersi bağlamak ya da önce bağı kaldırmak); aynı sınava zaten bağlıysa "zaten birleştirilmiş" denir.
  - **Üst dersin üst dersi olamaz:** Bağlanmak istenen ders (ders veya sınav birleştirmesinde, sınav türü bazında) başka bir derse bağlıysa yeni ders kök derse bağlanır; bağlanan dersin alt dersleri de türüne göre köke taşınır ve kök dersin programı hepsine kopyalanır. Kullanıcıya başarı mesajında uyarı olarak bildirilir (`LessonCombinationRepository::reparentChildrenOf`; `reparentChild`, `reparentExamChild`, `createLessonAndExamLink` kaldırıldı).
  - Sınav çakışma kontrolünde (`ConflictService`) ve sınav kilitlemede (`toggleLockScheduleItems`) bağlı dersler o sınav türündeki sınav birleştirmesinden alınır; ders birleştirmesi sınav programında dikkate alınmaz.
- Sınav birleştirmesiyle bağlı ders bulma ve tamamlanma hesapları (`Lesson::getExamRootLessonId`, `getExamLinkedLessonIds`, `getExamAllLinkedLessonIds`, `getExamTotalSize`, `IsScheduleComplete`) dönem ve akademik yılı parametre olarak alır; ders programı/uygun ders listesi ve sınav kartları artık işlem yapılan takvimin dönemine göre hesaplanır. Sınav analizleri filtreleri `ExamAnalysisFilterValidator` ile doğrulanır ve varsayılanları atanır.
- Sınav kuralı uyarıları (günlük sınır, sınıf düzeyi çakışması, derslik kapasitesi) tarayıcının `confirm()` penceresi yerine `Modal` ile gösterilir; uyarılar kural bazında gruplanır ve her kuralın başlığı ile açıklaması yer alır (`ExamWarningService::checkGrouped`, `ExamScheduleCard.confirmWarningsModal`).
- Yönetici panosundaki "Sınav Gözetmenlik Görevleri" kartı Sınav Analizleri sayfasına taşındı.
- Esnek sınav kuralları `ExamScheduleService` dışına, `App\Services\Schedule\ExamRules` altında ayrı kural sınıflarına taşındı (`ExamWarningRule`, `DailyExamLimitRule`, `AdjacentClassOverlapRule`, `ExamWarningService`).
- **Program Yayını ve Bildirimleri**: Yayınlama sayfasının Program sekmesi yalnızca program ve derslik programlarını yayınlar; hoca programları Hoca sekmesinden yayınlanır. Program yayınlandığında kapsamdaki kadrolu akademik personele ek içermeyen bilgilendirme e-postası gider (toplu yayında yalnızca gerçekten yayınlanan program varsa).
- **Yayın E-postası Tablosu**: Hocaya giden "programınız yayınlandı" e-postasında ardışık saatlerdeki aynı ders tek hücrede birleştirilir; ekran, Excel ve e-posta aynı birleştirme kodunu kullanır (`ScheduleViewHelper::calculateRowSpan`). Tercih/uygun değil kayıtları e-postada gösterilmez.
- **Misafir Görünümü Kuralları** `GuestScheduleVisibility` altında toplandı: sınavlarda gözetmen isimleri gizlenir, kartlarda dersin hocası ve salonlar gösterilir, sınav çıktılarında gözetmen ve program adı yazılmaz; hoca sınav programında dersin sınavı, dersin program programı yayınlandıysa görünür. Misafir sınav çıktısında yalnızca Ders Kodu ve Hoca Adı seçilebilir.
- **Sınav Kartı Görünümü**: Salon rozeti gözetmen adından önce gelir, unvan soluk, isim belirgin gösterilir; kart içi kaydırma çubukları kaldırıldı. Sınavlarda gruplar birleştirildiği için grup rozeti yalnızca ders programında gösterilir.
- Derslik sınav listesinin tek tablo modunda sütun sırası Tarih, Başlangıç, Bitiş, Derslik oldu.
- Sınav kapsamı (`Lesson::getExamScope`, `getExamGroupLessons`) tek metotta toplandı; kaydetme, silme/taşıma, kural kontrolleri ve analiz aynı kuralı kullanır. Gruplu derse sınav bağlanırken bağ otomatik olarak 1. gruba kurulur.

### Security
- Girişte oturum kimliği yenilenir (session fixation koruması).
- Kaynak koda gömülü ortak `APP_KEY` yerine kuruluma özel, otomatik üretilen anahtar kullanılır (`AppSecret`).
- IP + e-posta bazlı kaba kuvvet koruması eklendi (`LoginThrottle`); başarısız giriş denemeleri `auth` kanalına loglanır.
- İstemci IP'si ve HTTPS tespiti `ClientRequest` ile tek yerde; `X-Forwarded-*` başlıklarına yalnızca `TRUSTED_PROXIES` ile belirtilen proxy'lerden gelindiğinde güvenilir.
- Oturum çerezine `secure` bayrağı eklendi; şifre sıfırlama token'ı veritabanında hash'li saklanır.

### Fixed
- "Beni hatırla" seçeneği işaretlense de çalışmıyordu (checkbox `value` boştu).
- URL'deki akademik yıl ve dönem yalnızca sistem biçiminde eşleşiyordu; "2026-2027", "2026/2027", "guz" gibi değerlerde uyarısız olarak ilk seçenekteki (en eski) yılın programı yükleniyordu. Değerler normalize edilir, tanınmayanlarda aktif döneme düşülür.
- Takvim (ICS) çıktısında `VTIMEZONE` bloğu eksik olduğu için bazı takvim istemcilerinde etkinlikler bir saat kayıyordu. ICS sınav çıktısında dersin hocası hiç yazılmıyordu.
- Yayın e-postasındaki sınav tablosunda öğle arası satırı çizildiği için 12:00'deki sınavlar görünmüyordu; öğle arası yalnızca ders programında gösterilir.
- Firefox'ta birden çok saate yayılan sınav kartları hücreden taşıyordu.
- `only-table` görünümü `#schedule_container` olmayan sayfalarda (pano) çalışmıyordu.
- Bağlı (birleşik) sınav taşınırken kayıtlar eski yerinde de kalıp kopyalanıyordu.
- Geçişte (`update-database.sql`) gruplu derslerin 2., 3. gruplarına kurulmuş sınav bağları ilk gruba taşınır; aksi halde bu bağlar ders sayfasında görünmüyor ve kaldırılamıyordu. Aynı dersin grupları arasındaki bağlar silinir, oluşan zincirler kök derse düzleştirilir. Bölüm tekrar çalıştırılabilir.
- Sınav birleştirmede bağlanan dersin program takviminde aynı saatte başka bir dersin sınavı varsa kayıt sessizce atlanıyordu; artık açıklayıcı hata verilir ve birleştirme geri alınır (`ScheduleSyncService::syncExamChildFromParent`).
- Birleştirme yetkisinde hoca ve hocanın bağlantıları aktif dönem yerine işlemin dönemine göre belirlenir.
- Gruplu derslerde sınav bağı 2. grup üzerinden kaldırılırken yetki kontrolü ilk grubun bağı üzerinden yapılır.
- Ders/sınav birleştirme ve bağ kaldırma istekleri akademik yılı yalnızca "2025-2026" biçiminde kabul ediyordu; veritabanındaki "2025 - 2026" biçimi reddediliyor, boşluksuz biçimle gelen istekte o dönemin hocası bulunamıyordu. Yıl artık sistem biçimine çevrilir (`normalizeAcademicYear`, `HomeRouter` ile ortak). Ders sayfası birleştirme ve bağ kaldırma isteklerinde gösterdiği dönemi (`semester`, `academic_year`) gönderir; önceden dönem gönderilmiyor, istek anındaki aktif dönem kullanılıyordu.
- Ders sayfasında birleştirme aday listeleri ve modallar yalnızca birleştirme yetkisi olan kullanıcı için hazırlanır; yetkisiz kullanıcılar için gereksiz sorgu çalışmıyor.
- Gruplu bir dersin bir grubu silindiğinde (veya içe aktarmada başka derse taşındığında) kardeş kayıt silme nedeniyle diğer grupların ve birleşik sınavın tamamı siliniyordu. Artık yalnızca silinen grubun payı ayrılır: ilk grup silinirse sınav bağlantıları sıradaki gruba devredilir; program, derslik ve gözetmen kayıtları sınavda kalan derse devredilir (`ExamScheduleService::releaseLessonExamsBeforeDelete`).
- `transferCombinations` hedef ders aynı türde başka bir derse bağlıyken unique kısıt hatası veriyordu; bu satırlar artık taşınmaz.
- Ders bağı kaldırıldığında (`deleteParentLesson`) dersin tüm dönem ve sınav türlerindeki programları siliniyor, sınav bağı devam ettiği hâlde birleşik sınavın tamamı da gidiyordu; artık yalnızca o dönemin ders programı temizlenir (`ScheduleService::wipeResourceSchedules` isteğe bağlı filtre alır). Ders birleştirmede de yalnızca o dönemin programları temizlenir.
- Birleşik sınavın alt dersi silindiğinde üst dersin ve diğer bağlı derslerin sınavı da siliniyordu; ders silinmeden önce birleşik sınavlardan ayrılır.
- Sınav birleştirmede bağlanan dersin alt derslerinin ve grup kardeşlerinin sınav kayıtları silinip yeni kök dersten kopyalanmıyordu.
- Aynı program/yarıyıldaki dersler sınav için birleştirilirken üst dersin sınavı yerleşmişse program takviminde mükerrer kayıt hatası (`Duplicate entry`) oluşuyordu (`ScheduleSyncService::syncExamChildFromParent`).
- Birleşik bir sınavdan tek bir dersin sınav bağı kaldırıldığında birleşik sınavın tamamı (üst ders, diğer bağlı dersler, derslik ve gözetmen kayıtları) siliniyordu; artık yalnızca bağı kesilen dersin (ve grup kardeşlerinin) kayıtları kaldırılır, aynı program/yarıyılda kalan başka ders varsa program kaydı ona devredilir (#140, `ExamScheduleService::detachLessonFromCombinedExam`).
- Sınav kaydı silinirken/taşınırken kardeş kayıt araması başka sınav türü veya dönemdeki aynı saatli kayıtları da kapsayabiliyordu; arama aynı sınav türü ve dönemle sınırlandı (`ExamScheduleService::findExamSiblingItems`).
- Log dosyası yazılamadığında (ör. haftalık dosyayı komut satırı kullanıcısı oluşturduğu için web sunucusunun yazma izni yokken) sayfa hata veriyordu; artık kayıt PHP `error_log`'una düşer ve istek düşmez (`Log::createFileHandler`). Log dosyaları grup için yazılabilir (`0664`) oluşturulur.
- `App/storage` klasörü yalnızca sahibine açık (`0700`) oluşturulduğu için web sunucusu ile komut satırı farklı kullanıcıyla çalıştığında `APP_KEY` kalıcı saklanamıyor ve giriş denemesi sınırı kaydedilemiyordu; klasör grup erişimli (`0770`), anahtar dosyası grup okunur (`0640`) oluşturulur. Storage yolu `App\Core\Storage` içinde tek yerde toplandı.

## [0.3.5] - 2026-10-27

> **Veritabanı güncellemesi gerekli:** Mevcut kurulumlarda `update-database.sql` çalıştırılarak kullanılmayan `logs` tablosu kaldırılmalıdır.

### Added
- **Birleşik Hoca Sınav Programı**:
  - Hoca profilinde ve herkese açık hoca sayfasında sınav programı; hocanın o dönem verdiği derslerin sınavları ve gözetmenlik görevleriyle birlikte tek görünümde gösterilir (`ExamScheduleService::getLecturerExamSchedule`). Birleştirme okuma anında yapılır, veritabanına yeni kayıt yazılmaz.
  - Sınav birleştirmesindeki child dersler parent kaydında "Sınav Bağlı Dersler" olarak, aynı slottaki grup kardeşleri tek kartta "Grup A, B" rozetiyle gösterilir; hocanın kendi dersindeki gözetmenlik kaydı mükerrer gösterilmez.
  - Gözetmenlik kartlarında "Gözetmenlik" rozeti, sınavı yapılan dersin hocası ve sınav salonu ayrı satırlarda yer alır; sınav tablosu aynı hücrede birden çok kaydı destekler.
  - Izgara Excel, liste Excel, ICS ve JSON dışa aktarımları da aynı birleşik görünümü kullanır (`ExamScheduleService::findScheduleWithItems`).
- **Günlük En Fazla 2 Sınav Uyarısı**:
  - Sınav ekleme, taşıma ve düzenlemede aynı program/yarıyıl için bir günde 2'den fazla sınav oluşuyorsa yönetmelik uyarısı gösterilir; kullanıcı onaylarsa işlem devam eder. Aynı saat dilimindeki sınavlar (grup, sınav birleştirme) tek sayılır.
- **Yönetici Paneli Gözetmenlik İstatistikleri**:
  - Hocaların sınav türüne göre gözetmenlik görevi sayısı ve toplam süresini gösteren dashboard kartı (özet, yığılmış çubuk grafik ve liste); yıl, dönem, birim ve bölüm filtresi (`UserRepository::getExamDutyStats`).
- **Gözetmen Seçimi İyileştirmeleri**:
  - Uygun gözetmen listesi programın/hocanın/dersin bağlı olduğu birimdeki hocalar ve o birimde ders veren hocalarla sınırlandırıldı.
  - Sınav gününde dersi veya sınavı olan gözetmenler listenin başına alınır ve adlarının yanında "Çarşamba günü dersi var" gibi bilgi notu gösterilir.
- **Excel Liste Çıktısı Seçenekleri**:
  - Liste çıktısında modal seçenekleri (ders kodu, hoca, program, gözetmen, staj) dikkate alınır; sınav listesinde Hoca ve Gözetmen ayrı sütunlardır.
  - Sınav başlangıç tarihi tanımlıysa "Gün" yerine sıralanabilir gerçek tarih yazılır, satırlar tarih/saat sırasıyla dizilir.
  - Derslik sınav listesi için "Derslik başlıklarını gösterme" seçeneği: tüm derslikler filtrelenebilir tek tabloda.
- **Birim Bazlı Hoca Notları**:
  - Hoca notları, hocanın programlarını düzenleme yetkisine bağlandı (`ScheduleNotePolicy::canManageLecturerNotes`); birim seçildiğinde o birimdeki tüm hoca notları tek seferde getirilir.
- **Ana Sayfada Query Parametresiyle Program Yükleme**:
  - `unit_id`, `program_id`, `lecturer_id`, `classroom_id` gibi URL parametreleriyle program, hoca ve derslik programları otomatik yüklenir; eksik birim/bölüm hiyerarşisi otomatik tamamlanır.
- **JSON Dışa Aktarımında Staj Dersleri**:
  - JSON ders programı dışa aktarımına staj dersleri desteği ve UZEM/birim binası konum çözümlemesi eklendi.
- **UBS İçe Aktarmada CSV Desteği**:
  - `UbsLessonParser::loadSpreadsheet()` ile `.csv` dosyaları ayraç (virgül/noktalı virgül) otomatik algılanarak içe aktarılabilir.
- **Otomatik Asset Sürümleme**:
  - `AssetManager::versioned()` ile yerel JS/CSS URL'lerine dosya değiştirilme zamanına dayalı `?v=<mtime>` parametresi eklenerek tarayıcı önbelleği güncellemelerde otomatik geçersiz kılınır.
- **Mail Kuyruğu Log Erişimi**:
  - Mail kuyruğu yönetim kartına kuyruk loglarına doğrudan erişim butonu eklendi.

### Changed
- **Program Görüntüleme Yetkileri**:
  - Hoca ve üstü roller yayınlanmamış olanlar dahil tüm programları görüntüleyebilir.
  - Müsait gözetmen/derslik sorguları ve ders birleştirme yetkileri rol kontrolü yerine kapsam bazlı Policy kontrolüne (`SchedulePolicy::update`, `LessonPolicy::combine`) taşındı.
- **Program Yayınlama Bildirimleri**:
  - Program kartından yayınlama, toplu yayınlama ile aynı bildirim mantığına getirildi (`applyPublishStatus()`); farklı birim hocalarına da bilgilendirme maili gönderilir.
- **Excel Dışa Aktarım Altyapısı**:
  - Izgara ortak kodu `BaseGridExcelExporter`'a, başlık biçimlendirmesi `BaseExcelExporter::renderHeaderRow()`'a taşındı.
  - Liste hücreleri formül enjeksiyonuna karşı metin olarak yazılır; program adları virgül yerine alt alta yazılır.
  - Excel çıktıları ve arayüzdeki logolar yeni kurumsal logolarla (`gru_official_logo`) güncellendi.
- **Loglama**:
  - Veritabanına log yazımı kaldırıldı; loglama tamamen dosya tabanlı rotasyonlu JSON mimarisine geçti.
  - Servis loglarına `logContext()` ile işlemi yapan kullanıcı, sınıf/metod, URL ve IP bilgisi eklendi; ders loglarına ders kodu ve adı eklendi.
  - `DEBUG` kontrolü `isDebug()` helper'ı ile standartlaştırıldı, log seviyesi hiyerarşisi düzenlendi; yeni kurulumlarda varsayılan log seviyesi `INFO` oldu.
  - Mail kuyruğu boşken log kaydı oluşturulmaz.
- **Oturum Süresi**:
  - Uzun süren planlama işlemlerinde oturumun erken düşmemesi için oturum süresi 4 saate çıkarıldı.
- **Mobil Görünüm**:
  - Ders detay sayfası küçük ekranlarda tek sütun olarak gösterilir.

### Fixed
- **Misafir Erişimi ve Yayınlanmamış Programlar**:
  - Misafir kullanıcılar yalnızca yayınlanmış programları görür ve kayıt oluşturamaz; çok dönemli program kartlarına görüntüleme yetkisi kontrolü eklendi.
  - Misafir görünümünde tercih/uygun değil slotları gizlendi.
- **Sınav Birleştirme ve Mevcut Hesaplama**:
  - Alt dersi olan derslerin sınav birleştirmesinde oluşan "ID veya Tablo adı eksik" hatası giderildi.
  - Birleştirilmiş sınav mevcudu yalnızca bir alt dersi sayıyordu; tüm bağlı dersler hesaba katılıyor.
  - Sınav kartı ve düzenleme modalındaki mevcut, birleştirilmiş toplam mevcut olarak hesaplanıyor (`Lesson::getExamTotalSize`).
- **Gözetmen Seçimi**:
  - Başka satırda seçilen gözetmen artık diğer satırların listesinden kalıcı olarak çıkarılıyor.
- **Excel Çıktıları**:
  - Sınav ızgarasında kısa sınavların çıktıdan kaybolmasına yol açan rowspan hatası giderildi.
  - Tercih/uygun değil kayıtlarının ders ızgarası ve liste çıktılarına sızması engellendi.
  - Sınav liste çıktısında Derslik ve Hoca sütunlarının boş gelmesi ve program sütununda yanlış bağlı derslerin gösterilmesi düzeltildi.
  - Boş veya yetkisiz dışa aktarmada boş Excel yerine bilgilendirici hata verilir.
- **Bildirimler**:
  - `ScheduleMailer`'daki eksik import nedeniyle birime bağlı hocalara mail gitmemesi düzeltildi.
- **Ders Güncelleme**:
  - Hocanın kendi dersini güncellemesinde değişikliklerin kaydedilmemesi hatası giderildi.
- **Mail Kuyruğu Cron Komutu**:
  - Crontab komutunda FPM binary yolu yerine `/usr/bin/php` CLI yolu önceliklendirildi, çıktı yönlendirmesi düzenlendi.

### Removed
- `logs` tablosu, `DbLogHandler`, `LogRepository` ve `App\Models\Log` sınıfları.
- Kullanılmayan `bin/clean_empty_schedules.php` betiği (temizlik yayınlama sayfasında otomatik yapılıyor) ve `SchedulePublishService::bulkPublish()`.

## [0.3.4] - 2026-10-03

### Added
- **Monolog Kanal Bazlı Loglama Altyapısı ve Yönetim Paneli**:
  - `app`, `auth`, `schedule`, `security`, `database`, `queue`, `mail` ve `system` olmak üzere 8 bağımsız kanala sahip merkezi Monolog mimarisi (`Logger` servisi).
  - Günlük (`FILE_PER_DAY`), haftalık (`FILE_PER_WEEK = 'Y-\WW'`) ve aylık (`FILE_PER_MONTH`) rotasyon seçenekleri sunan özel `AppRotatingFileHandler` ve dinamik izin (`0666`) yönetimi.
  - JSON formatlı log kayıtlarını bellek dostu (memory-efficient) okuyan, filtreleyen ve sayfalayan `LogReaderService`.
  - AdminLTE uyumlu modern Log Yönetim Arayüzü (`/admin/logs`) ve ayarlar paneli (`/admin/settings#log`).
  - Arka plan kuyruk işleyicisinin (`bin/queue_runner.php`) Monolog `queue` kanalına bağlanması.
- **CSRF Belirteç (Token) Koruma Altyapısı**:
  - Durum değiştiren tüm POST, PUT, DELETE isteklerinde otomatik CSRF kontrolü sağlayan `CsrfMiddleware` ve istisna mekanizması (`#[WithoutCsrf]`).
  - Sayfadaki meta etiketinden CSRF token'ı dinamik okuyan, yenileyen ve tüm Fetch/XHR çağrılarına otomatik başlık ekleyen modüler `csrf.js` interceptor'ı.
- **UBS (Üniversite Bilgi Sistemi) Ders İçe Aktarma Modülü**:
  - Excel/CSV ve harici kaynaktan program bazında toplu ders aktarımı desteği, `LessonService` içinde atomik veritabanı transaction yönetimi (`BaseService::transaction`).
- **Hiyerarşik Sıralama ve Dinamik Seçim Arayüzü**:
  - Birim, bölüm, akademik unvan ve kıdem hiyerarşisine göre öğretim elemanı sıralama servisi (`sortLecturersHierarchically`) ve AdminLTE uyumlu dropdown render altyapısı (`renderLecturerSelectOptions`).
  - Ders atama (`/admin/assignlessons`) sayfasında dinamik, hiyerarşik ve hızlı seçim bileşenleri.
- **Program Değişiklik Bildirimlerinde Hoca Seçimi ve Detay Önizleme**:
  - Program güncellemelerinde bildirim gönderilecek hocaların filtrelenebilmesi ve değişiklik detaylarının önizleme modalında incelenebilmesi desteği.
- **Merkezi E-Posta Kuyruğu (MailQueue)**:
  - Tüm e-posta gönderimlerinin merkezi `MailQueue` üzerine yönlendirilmesi ve geliştirme/test ortamları için simülasyon loglarının iyileştirilmesi.
- **İmzalı Çerez (Signed Cookie) Güvenliği**:
  - Çerez kurcalama (cookie tampering) ve sahteciliği önlemek amacıyla HMAC-SHA256 tabanlı çerez imzalama ve doğrulama mekanizması (`Cookie::sign`, `Cookie::verify`).
- **Veritabanı Performans İndeksleri (v0.3.4)**:
  - `lesson_assignments` tablosunda `idx_la_lecturer_period` (`lecturer_id`, `academic_year`, `semester`).
  - `lessons` tablosunda `idx_lessons_program_semester` (`program_id`, `semester_no`).

### Changed
- **Katmanlı Mimari ve DRY Standartlaştırması (Refactoring Faz 1 - Faz 6)**:
  - **Controller Katmanı:** Tüm dosya yükleme doğrulama mantığı DRY prensibine uygun olarak taban `Controller::validateUploadedFile()` metoduna toplandı.
  - **Repository & Servis Katmanı:** Controller'lardaki doğrudan SQL sorguları ilgili repository sınıflarına devredildi; `SettingsService` katmanı soyutlanarak iş mantığı merkezileştirildi.
  - **Ders & Çakışma Yönetimi:** UBS ders aktarım ve senkronizasyon mantığı `LessonService` katmanına taşındı. Çakışma denetimleri `ConflictService` ve `ScheduleItemDTO` ile tip güvenli hale getirildi.
  - **Rol Ayrımı (UserRole Enum):** Akademik ve idari roller katı `UserRole` enum değerleriyle ayrıştırıldı, sorgularda negatif filtreleme yerine pozitif filtrelemeye geçildi.
  - **Kod Standartları:** Dosya içi inline namespace referansları temizlendi, tüm sınıflar için dosya başı `use` bildirimleri standartlaştırıldı.
  - **View-Controller Ayrımı:** View şablonlarındaki doğrudan model/controller bağımlılıkları temizlenerek veri akışı controller üzerinden `compact`/dizi olarak standartlaştırıldı.
  - **Modüler JavaScript:** `ajax.js` içerisinden CSRF yönetimi bağımsız `csrf.js` modülüne taşınarak sorumluluklar ayrıştırıldı.
- **İstemci Tarafı Bellek Yönetimi ve Yaşam Döngüsü Optimizasyonları (Frontend Faz 7)**:
  - `myHTMLElements.js` içerisinde Bootstrap Modal ve Toast öğelerinin `hidden.bs.modal` ve `hidden.bs.toast` event'lerinde otomatik DOM'dan kaldırılması ve `dispose()` çağrısıyla bellek sızıntılarının (memory leak) önlenmesi.
  - `ScheduleCard.js` içinde `AbortController` kullanılarak sticky table header kaydırma (scroll) ve yeniden boyutlandırma (resize) dinleyicilerinin temizlenmesi, `destroy()` yaşam döngüsü metodu.
  - `ExamScheduleCard.js` içerisinde sınav takvim haftası navigasyonuna mükerrer click olaylarını önleyen guard kontrolü.
  - `getSchedule.js` bileşeninde `matchMedia` dinleyicisinin düzgün kaldırılması ve eski Bootstrap Tooltip/Popover örneklerinin yok edilmesi.
- **Veritabanı N+1 Sorgu ve Toplu İşlem Optimizasyonu**:
  - Program notları ve ders atamalarında N+1 sorgular giderildi; `findByIds` ile toplu yükleme sağlandı.
  - Çoklu not okundu işaretleme işlemi döngüsel `UPDATE` yerine tekil `UPDATE ... WHERE id IN (...)` sorgusuna dönüştürüldü.
  - Birim bazında öğretim elemanı getirme sorgularındaki gereksiz aktif durum filtresi kaldırılarak tutarlılık sağlandı.

### Fixed
- **Form Otomatik Tamamlama (Autofill) Güvenlik ve Parola Düzeltmesi**:
  - Kullanıcı düzenleme ve profil formlarında tarayıcı parola yöneticilerinin yanlışlıkla veya fark edilmeden parola alanını doldurup şifre değiştirmesini engelleyen `autocomplete="new-password"` koruması eklendi.
- **XSS Açıkları ve Görünüm Güvenliği (Blade/View Sanitization)**:
  - 73'ten fazla view dosyasında potansiyel XSS açıklarına karşı `htmlspecialchars` ve güvenli `e()` global helper fonksiyonu uygulandı.
- **PHP 8.5 Uyumluluğu**:
  - PHP 8.5 deprecation ve warning uyarıları çözüldü, katı tip tanımları güncellendi.
- **Toplu İşlemlerde Rol Yetkilendirmesi**:
  - Toplu kullanıcı ve ders işlemlerinde yetkisiz rol atamalarını ve IDOR açıklarını engelleyen sıkı Policy kontrolleri entegre edildi.
- **Yarıyıl Seçimi Kaybı**:
  - Ders düzenleme ve ekleme sayfalarında yarıyıl (`semester_no`) seçiminin belirli koşullarda ezilmesi hatası giderildi.
- **Staj Dersleri Çakışma Düzeltmesi**:
  - Ders birleştirme esnasında staj derslerinin normal derslerle hatalı çakışma üretmesi engellendi.
- **Sekreter Rolü Kısıtlamaları**:
  - Sekreter rolü için yetki kısıtlamaları ve derslik sayısı hesaplama sorgusundaki hatalı sayımlar düzeltildi.
- **Profil Sayfası 500 Hatası**:
  - Eksik helper fonksiyon referansları giderilerek global helper altyapısı (`global_helpers.php`) standartlaştırıldı.

## [0.3.3] - 2026-09-26

### Added
- **Mobil Tek Gün Görünümü (Mobile Day View) Navigasyonu**:
  - Mobil cihazlarda (~768px altı) yatay kaydırma ihtiyacını ortadan kaldıran dinamik tek gün görünümü (`getSchedule.js`, `schedule.css`) eklendi.
  - Günler arası geçiş için şık gün hapları (pills), önceki/sonraki gün navigasyonu ve dokunmatik sağa/sola kaydırma (touch swipe) desteği entegre edildi.
  - Sınav haftası değişimlerinde aktif gün ve tarih etiketlerini senkronize eden `scheduleWeekChanged` event altyapısı kuruldu.
  - Tablo başlıklarına `data-day-index`, `data-day-name` ve `data-day-date` attribute'ları eklendi.
- **Ders Atama Modülü ve Toplu Dışa Aktarma (Assign Lessons)**:
  - Dönemsel ders atamaları için yeni **Ders Atama Sayfası (`/admin/assignlessons`)** geliştirildi: Program seçimi, dönem filtresi, satır içi (inline) öğretim elemanı/derslik/bina ataması, tekli ve toplu kaydetme yetenekleri sunuldu.
  - Program bazlı ders atama listesini Excel olarak indirebilme (`LessonAssignmentExcelExporter`) ve bölüm başkanı ile üst yetkililer için tüm programları tek bir Excel dosyasında ayrı sekmeler halinde toplu indirebilme (`exportMultiple`) özelliği eklendi.
  - 3+1 ve 7+1 staj uygulayan programlar için dönem bazlı otomatik yarıyıl öneri mekanizması (`getSuggestedSemesterNo`) geliştirildi.
- **Staj ve Mesleki Eğitim Dersleri Yönetimi Entegrasyonu (#42)**:
  - Staj ve mesleki uygulama dersleri için derslik seçimi ve derslik çakışma kontrolleri esnetilerek normal derslerle çakışma engeli kaldırıldı.
  - Program takvimlerinde ve Excel çıktılarında staj bilgileri tablonun altında açılır/kapanır (Bootstrap Collapse) özet kartı/tablosu olarak listelendi.
  - Dışa aktarma modalına staj tablosunu dahil etme seçeneği (`show_internship`) eklendi ve misafir kullanıcılardan gizlendi.
- **Büyük Sınıflar ve Amfiler İçin Çoklu Gözetmen Atama Desteği (#68)**:
  - Sınav programı düzenleme modalında (`ExamScheduleCard.js`) her bir derslik için birden fazla gözetmen seçebilme (TomSelect `multiple`) desteği eklendi.
  - Sınav takviminde tek bir salona birden fazla gözetmen atandığında derslik takviminde mükerrer kayıt oluşmasını engelleyen, her bir gözetmenin kendi kullanıcı programına bağımsız atama yansıtan servis altyapısı (`ExamScheduleService::saveExamScheduleItems`) kuruldu.
  - Çakışma kontrol servisi (`ConflictService` / `ConflictResolver`), sınav atamasındaki tüm derslik ve gözetmenleri otomatik olarak çakışma taramasına dahil edecek şekilde genişletildi.
  - Ders kartlarında (`_lessonCard.php`) ve sağ tık menüsünde (`showContextMenu`) bir derslikte görevli tüm gözetmenlerin isimleri ve programlarına hızlı erişim bağlantıları listelendi.
  - Excel (`ExamScheduleExcelExporter`) ve ICS takvim (`ExamScheduleIcsExporter`) dışa aktarma motorlarına çoklu gözetmen formatlaması entegre edildi.
  - Çoklu gözetmen atama, derslik tekilleştirme, sibling eşleme ve sınav silme işlemlerini doğrulayan kapsamlı entegrasyon testleri (`ExamScheduleServiceTest`) yazıldı.
- **Liste ve JSON Formatında Dışa Aktarma (Export)**:
  - Ders ve sınav programları için alternatif liste görünümünde Excel dışa aktarma servisi eklendi (`LessonScheduleListExcelExporter`, `ExamScheduleListExcelExporter`).
  - Harici entegrasyonlar için ders/sınav programı JSON dışa aktarma servisi (`LessonScheduleJsonExporter`, `ExamScheduleJsonExporter`) eklendi ve çıktılara bina (`building`) bilgisi dahil edildi.
- **KVKK ve Gizlilik Politikası Onay Mekanizması (#114)**:
  - Kullanıcıların KVKK Aydınlatma Metni ve Gizlilik Politikasını onaylamalarını zorunlu kılan `user_consents` tablosu, `UserConsent` modeli ve `UserConsentRepository` mimarisi kuruldu.
  - Oturum açan kullanıcılara ilk girişte bilgilendirme modalı, onay AJAX uçları ve yönetim/kamu footer alanlarına yasal metin bağlantıları eklendi.
- **Mutemet (payroll_officer) Rolü**:
  - Birim düzeyinde ders ve sınav programlarını görüntüleme ve dışa aktarma yetkilerine sahip yeni kurumsal rol tanımlandı.
- **Program Seçicide Dönem/Sınıf Filtresi (#115)**:
  - `_programSelector` bileşenine `semester_no` (dönem/sınıf) seçim kutusu eklendi; birim/bölüm/program bazında dinamik azami yarıyıl yükleme ve kaskad filtreleme sağlandı (`formEvents.js`).

### Changed
- **Gruplu Dersler, Derslik ve Hoca Görünümü UI/UX İyileştirmeleri**:
  - Ders adından grup bilgisi ayrılarak belirgin bir rozet (`.lesson-group-badge`) haline getirildi; `Lesson::getGroupLetter()` metodu eklendi ve grup kartları dikey sütun (column) düzenine geçirildi.
  - Derslik programlarında derslik adı yerine ait olduğu program bilgisi meta alanına taşındı; ders adlarının rahat sığması için 2 satıra kadar (`line-clamp: 2`) esneme desteği getirildi.
  - Hoca takvimlerinde ders kartı meta alanına program bilgisi eklendi.
- **Akademisyen Tekil Program Yayınlama Yetkisi**:
  - Öğretim elemanlarının kendi ders programlarını yayınlayabilmesi/yayından kaldırabilmesi için `SchedulePolicy` ve `SchedulePublishService` yetkilendirmesi sağlandı.
- **Dışa Aktarma Arayüzü**:
  - Dışa aktarma ekranında (`exportschedule.php`) butonlar alt satıra ve sağa hizalanarak daha ergonomik bir yerleşim sağlandı; `_programSelector` bileşenine `buttonPosition` desteği eklendi.
- **Çoklu Sahiplikte Güncelleme Tarihi Senkronizasyonu**:
  - Bir derste yapılan güncellemenin bağlı tüm sahip programlarının `updated_at` tarihini otomatik senkronize etmesi sağlandı.
- **Test ve Mailer İyileştirmeleri**:
  - Test ortamında sahte mail desteği, `ScheduleNoteDeletedEvent` bildirim testleri ve yeni modül testleri (staj, ders atama, mobil görünüm vb.) eklendi.

### Fixed
- **Ders Birleştirme ve Çoklu Schedule Bütünlüğü (#124, #100)**:
  - Program dışı (hoca, derslik, ders) schedule kayıtlarında `semester_no` değeri `NULL` yerine `0` olarak standartlaştırıldı ve veri tabanında deterministik tekillik sağlayan `uk_schedules_owner_period` UNIQUE indeksi oluşturuldu.
  - Ders birleştirmede program çakışma kontrolü (`checkProgramScheduleConflict`, `validateCombinationSlots`, `TimeHelper::isOverlapping`) eklendi; child ders birleştirilirken mükerrer hoca/derslik atamaları kaldırıldı.
  - Birleştirme kaynaklı bozuk serileştirilmiş veriler (fazladan süslü parantez) temizlendi.
  - `Lesson` modelinden veritabanında bulunmayan alanlar (`lecturer_id`, `semester`, `academic_year`) temizlendi; parçalı ders eklemelerinde child ders saati limit aşımı giderildi.
- **Grup Derslerinde Ardışık Saatlerin Otomatik Birleştirilmesi**:
  - Grup derslerinde ardışık saatlerin tek blokta birleştirilmesini sağlayan `mergeAdjacentItems` ve timeline veri normalizasyonu yapıldı.
- **ICS Takvim Çıktısında Grup Bilgisi ve Başlangıç Tarihi**:
  - ICS dışa aktarmalarında etkinlik başlığına `(Grup X)` ve açıklamaya grup detayı eklendi; `ExamType::startDateSettingKey` kullanılarak sınav/ders ICS çıktılarındaki yanlış başlangıç tarihi hatası giderildi.

## [0.3.2] - 2026-08-28

### Added
- **Veritabanı Tabanlı E-Posta Kuyruk (Mail Queue) Sistemi (#106)**:
  - Ders programı yayınlama ve görevlendirme bildirimlerinde toplu e-posta gönderimlerini arka planda asenkron işleyen `mail_queue` tablosu, `MailQueue` modeli, `MailQueueRepository` ve `MailQueueService` mimarisi kuruldu.
  - Sunucu crontab otomasyonu için CLI üzerinden çalışan `bin/queue_runner.php` ve parametrik batch kontrolü eklendi.
  - Eşzamanlı cron veya web isteklerinde mükerrer gönderimleri engelleyen atomik kilit (`atomicLockItem`) mekanizması geliştirildi.
- **E-Posta Kuyruğu & Crontab Yönetim Paneli**:
  - `/admin/mailqueue` yönetim sayfası eklenerek canlı istatistik kartları (Bekleyen, İşlenen, Başarılı, Hatalı), filtreli kuyruk tablosu, modal üzerinden hata detayları görüntüleme, tekil silme, toplu başarılı temizleme ve hatalıları yeniden deneme özellikleri sunuldu.
  - Sunucuya özel otomatik crontab komutu oluşturucu ve HTTP/HTTPS uyumlu güvenli panoya kopyalama aracı eklendi.
- **Kapsam Bazlı Hiyerarşik Program Yayınlama Sistemi**:
  - Program yayınlama süreci; Birim, Bölüm, Program, Derslik ve Öğretim Elemanı bazlı hiyerarşik kapsam filtresi ile yayınlama ve yayından kaldırma desteğine kavuşturuldu.
  - Yayınlama esnasında ilgili birim dışından görevlendirilen akademisyenlere otomatik çapraz görevlendirme e-posta bildirimi (`schedule_cross_unit_published`) gönderimi eklendi.
- **Boş Program Kayıtlarını Temizleme Altyapısı**:
  - İçerisinde hiçbir ders/sınav öğesi bulunmayan atıl `schedules` kayıtlarını tespit edip temizleyen servis ve `bin/clean_empty_schedules.php` CLI betiği eklendi; yayınlama ekranına temizleme seçeneği entegre edildi.
- **Birim Yöneticisi / Müdürü Desteği (#113)**:
  - `units` tablosuna `manager_id` alanı eklendi; birim ekleme/düzenleme formlarına birim yöneticisi/müdürü seçimi, unvan çoğul eki desteği ("Yardımcıları") ve admin dashboard'da müdür yardımcıları gösterimi sağlandı.
- **Dışa Aktarma (Export) Geliştirmeleri**:
  - Program kartlarına dönem bazlı hızlı dışa aktarma butonları eklendi. Excel ve ICS çıktılarında başlığa birim ve program adları dinamik olarak entegre edildi.
- **Public Portal & Karşılama Sayfası**:
  - Ziyaretçiler için modern, responsive public ana sayfa tasarımı ve optimize edilmiş logo/tab yapısı geliştirildi.

### Changed
- **DTO & Katı Tip Güvenliği Refactoring**:
  - Schedule dışa aktarma (`ScheduleExportFilterDTO`, `ScheduleExportOptionsDTO`) ve tüm DTO katmanında `readonly class` ve katı tip (`strict types`) standardına geçildi.
- **Rol ve Yetkilendirme Standardizasyonu**:
  - Rol kontrolleri `Gate::hasRole()` ve `Gate::authorizeRole()` ile merkezi hale getirildi.
- **Katmanlı Mimari ve Temiz Kod (Clean Code)**:
  - `MailQueueRepository` katmanı projeye kazandırıldı; veri erişim mantığı servislerden repository'ye devredildi.
  - Proje genelindeki tüm PHP dosyalarında yer alan kullanılmayan `use` import tanımlamaları ve satır içi (inline) namespace referansları temizlendi.
- **Test ve Geliştirici Ortamı İyileştirmeleri**:
  - Test ortamında veritabanı ayarlarının `App/.env` üzerinden izole okunması için PHPUnit bootstrap altyapısı kuruldu; test sırasında veritabanı log kirliliği kapatıldı.

### Fixed
- **Bina ve Derslik Benzersizlik (UNIQUE) Kısıtlamaları (#105)**:
  - `buildings` tablosunda isim kısıtlaması `(unit_id, name)`, `classrooms` tablosunda ise `(building_id, name)` bileşik anahtarına dönüştürülerek farklı birim/binalarda aynı isimli derslik ve bina oluşturulabilmesi sağlandı.
- **Bölüm Başkanı ve Bina Seçimi (#108, #109)**:
  - Bölüm başkanı seçiminde kadrosu farklı birimde olup ilgili bölüme bağlı tüm hocaların listelenmesi sağlandı. Binasız birimlerde ders eklerken tüm binaların seçilebilmesi özelliği getirildi.
- **Gereksiz Schedule Oluşumu**:
  - Kullanıcı profil ve müsaitlik sayfalarında sorgulama yaparken veritabanında boş `schedules` kaydı oluşması engellendi.
- **Misafir Dışa Aktarma & CSS Düzeltmeleri**:
  - Oturum açmamış ziyaretçilerin yayınlanmış programları Excel/ICS olarak indirebilmesi sağlandı. Dark mode, hücre genişlikleri ve AdminLTE `.card-tools` kart başlığı hizalama sorunları giderildi.
- **Simülasyon / Canlı E-Posta Modu**:
  - `mail_driver` ayarının SMTP canlı moduna geçişi ve ayarlar sayfasından yapılandırılması güvenceye alındı.

## [0.3.1] - 2026-08-23

### Added
- **Ders Programı Yayım & Bildirim**: Yayına alınan ders programları için e-posta bildirim sistemi (Excel/ICS ekleri ve HTML tablo desteğiyle) eklendi.
- **Toplu Yayınlama**: Ders programlarında toplu yayınlama ve yayından kaldırma özellikleri geliştirildi.
- **Entegre Düzenleme**: Hoca ve program bazlı ders programı düzenleme entegrasyonu tamamlandı.
- **Loglama Geliştirmeleri**: Loglama mimarisi iyileştirildi, schedule logları sadeleştirildi ve arayüz kodları ayrıştırıldı; Admin dashboard'a son loglar için "Tümünü Gör" butonu eklendi.
- **Filtreleme & Arayüz**: Anasayfada GET parametreleri ile otomatik birim, bölüm ve program seçimi eklendi.
- **Kısıtlamalar & Görsellik**: Program tablosunda bağlı (child) derslerin program çakışmaları vurgulandı; preferred ve unavailable statüsündeki öğelerin Excel ve ICS çıktılarından filtrelenmesi sağlandı.
- **Birim Türleri**: "Rektörlük" birim türü sisteme tanımlandı.
- **Bildirim & Durumlar**: `ScheduleNote` tablolarına "Bilgi Verildi" durumu eklendi.

### Changed
- **Gelişmiş Yetkilendirme & Çapraz Bağlantılar (Cross-Departmental)**: Akademisyenlerin farklı birimlerdeki dersleri için `UserAffiliation` (Görevlendirme/Bağ) altyapısı kuruldu; SchedulePolicy ve ScheduleController'a yetkilendirilmeyen bölümlerin derslerini arayüz manipülasyonu ile değiştirmeyi engelleyen ders bazlı kilit mekanizması getirildi.
- **Vanilla JS Dönüşümü**: jQuery kullanımı projeden tamamen kaldırılarak DataTables vanilla javascript yapısına aktarıldı.
- **Arayüz (UI/UX) İyileştirmeleri**: Program tablosu sütun ve kart genişliklerine max 450px sınırı eklendi; ders içe aktarma işlemlerinde mevcudu başlığı "Kontenjan/Mevcut" olarak değiştirildi; Bina ismi güncellendi.
- **Kod Mimarisi & Refactoring**: Ders saati, ders sayısı, haftalık ders saati hesaplama mantıkları Controller'dan alınıp `User` modeli ve `UserRepository` içerisine taşındı. Birim/Bölüm/Program seçim filtreleri `_programSelector` bileşenine aktarıldı.

### Fixed
- **Yetkilendirme Hataları**: Ders birleştirme yetki kontrolleri, bina detay sayfasındaki bağlı birim ilişkisi, kurumsal yapı listeleme ve ithal (import) yetkilendirme filtreleri sıkılaştırıldı ve düzeltildi. `ScheduleNotePolicy::canManageNotes` kaskad yetki kontrolü onarıldı.
- **Sürükle-Bırak & Kilitler**: `toggleLockScheduleItems` işlemi, gruba bağlı diğer sibling öğeleri de kilitleyecek şekilde güncellendi.
- **Bölüm/Program Eşsizlik Kısıtlamaları**: Bölüm ve program `unique` kısıtlamaları (constraint) birim ve bölüm bazlı olarak güncellenerek mükerrer kayıtlardan kaynaklı hatalar önlendi.
- **Derslik Çakışmaları**: Gruplu derslerde derslik isminin okunmaması sorunu ve derslik çakışmasındaki ders saati mantık hatası düzeltildi.
- **Görünürlük (Visibility)**: Yetkisiz kullanıcıların yayınlanmamış programları görüntüleme hatası düzeltildi; bölüm başkanları ve yöneticiler için unpublished (yayınlanmamış) program görünürlükleri sağlandı.
- **E-posta & Arayüz Düzeltmeleri**: Program istek durum e-posta şablonu metinleri ve rozet/ikon renkleri düzeltildi. Akademisyen panosunda kişisel ders programı yükleme hatası giderildi.
## [0.3.0] - 2026-08-10

### Added
- **Hoca İstekleri ve Program Notları Yönetim Sistemi**: Akademisyenlerin dönemsel kısıt ve notlarını profil sayfasından iletebilmesi, yetkililerin durum güncelleme ('Gereği Yapıldı', 'Reddedildi', 'Bilgi Verildi'), okundu takibi, silme yetkileri ve otomatik e-posta bilgilendirme sistemi eklendi (#75).
- **Liste Sayfaları Toplu İşlem (Bulk Actions) & Ders Birleştirme**: Liste sayfaları için toplu seçim, silme, pasifleştirme, bölüm/program kaskad güncellemesi ve mükerrer ders birleştirme mantığı entegre edildi.
- **Sağ-Tık Arayüz İşlemleri ve Derslik Çakışma Yönetimi**: Ders programı kartlarında sağ tık ile derslik düzenleme ve çakışma durumunda otomatik boş derslik değiştirme önerisi sunan modal eklendi (#14).
- **Birim Bazlı Kademeli Seçim Altyapısı**: Derslik, hoca ve takvim sayfalarında üst birim ve bölümlere göre dinamik kademeli filtreleme altyapısı eklendi.
- **Otomatik Rol Güncelleme**: Bir kullanıcıya bölüm başkanı atandığında kullanıcının rolünün otomatik güncellenmesi sağlandı.

### Changed
- **DataTables 3.0 & Vanilla JS Dönüşümü**: DataTables kütüphanesi v3.0 sürümüne yükseltildi ve jQuery bağımlılığı kaldırılarak Vanilla JS yapısına geçildi.
- **Arayüz ve Mobil Uyumluluk (Responsive)**: Mobil cihazlar için arayüz kullanımı, modal pencereleri, DataTables filtre ikon hizalamaları iyileştirildi; ders listelerinden Dönem/Yıl sütunları sadeleştirildi.
- **Standart Modal & Silme Mekanizması**: Silme ve onay süreçleri projedeki standart `Modal` sınıfı ve `ajaxFormDelete` yapısıyla yeniden yapılandırıldı.

### Fixed
- **Profil Sayfası ve Bağlı Dersler**: Profil sayfasındaki ders akordiyonunun akademik yıl ve döneme göre sıralanması sağlandı, bağlı (child) derslere popover bilgisi eklendi ve haftalık ders saati toplamından bağlı dersler hariç tutuldu.
- **Ders & Sınav Programı Düzeltmeleri**: Grup ders birleştirmelerindeki veri kayıpları, transaction rollback ve DTO pointer hataları ile sınav ögesi düzenleme/çoğaltma sorunları giderildi (#61).
- **404 Hata Yönetimi**: Tanımsız rotalar `NotFoundException` ile yakalanarak veritabanı hata logu kirliliği engellendi.
- **Repository ve Model Hata Düzeltmeleri**: `BaseRepository::find` metodunda null ID kontrolleri eklendi, atanmamış öğretim elemanı durumlarındaki null ID hataları ve pasif durumdaki checkbox kaydetme sorunları çözüldü.

## [0.2.9] - 2026-07-27

### Added
- **Ders Görevlendirmesi Mimarisi (LessonAssignment)**: Ders ve öğretim elemanı atamaları için dönemsel `LessonAssignment` mimarisine geçildi (#85).
- **Otomatik Hücre Birleştirme (Auto-Merge)**: Ders programında aynı derse ait bitişik saat dilimindeki öğeler için otomatik birleştirme ve detaylı loglama altyapısı eklendi.
- **Öğe Kilitleme**: Ders ve sınav programı öğeleri (slotları) için kilitleme (lock) özelliği eklendi.
- **Bina & Derslik Geliştirmeleri**: Bina listesinde bağlı birim adlarının gösterimi, derslik sayfasında bina ilişkisi ve kademeli seçim altyapısı eklendi.

### Changed
- **Listeler ve İkonlar**: Arayüz listelerinde görsel ikon düzenlemeleri ve iyileştirmeler yapıldı (#78).
- **Kod Mimarisi (Clean Code)**: Satır içi (inline) namespace kullanımı kaldırılarak PSR standartlarına uygun `use` bildirimlerine geçildi.

### Fixed
- **Sınav Programı Sürükle-Bırak & Model Düzeltmeleri**: Sınav programında sürükle-bırak taşıma, veritabanı sorgularındaki `semester` sütun hataları ve `Lesson::IsScheduleComplete()` metodundaki çakışmalar giderildi.
- **Program Dışı Takvimler ve Dışa Aktarım**: Program dışı takvimlerde `semester_no` kısıtlamaları kaldırıldı, veritabanı temizlendi ve dışa aktarım eşleşme hataları düzeltildi.
- **Yetkilendirme (Policy & Importer)**: `LessonPolicy::create`, `UserImporter` ve `LessonImporter` sınıflarındaki `Gate::check` yetki doğrulamaları ve kaskad izin kontrolleri düzeltildi.
- **Null-Safe Erişimler**: `stdClass` nesnelerinde öğretim elemanı (lecturer) erişimleri null-safe hale getirilerek tanımsız özellik (undefined property) hataları engellendi.

## [0.2.8] - 2026-07-23

### Added
- **Kaskad & Merkezi Yetkilendirme (Gate & Policy)**: Rol hiyerarşisi genişletildi; `Gate` ve `BasePolicy` ayrımı, `PermissionType` enum yapısı ve otomatik kaskad (hiyerarşik yukarı/aşağı yetki kontrolü) altyapısı entegre edildi (#80).
- **Bina & Birim İlişkisi**: Binaların birimlere (`unit_id`) bağlanması ve yetki mimarisi entegrasyonu sağlandı.
- **Dinamik AJAX Form Seçimleri**: Formlarda birim, bölüm ve program seçimleri için sıralı ve dinamik AJAX listeleme özelliği eklendi (#81).
- **Yetki Tabanlı Arayüz Elemanları**: Liste ve detay sayfalarındaki işlem butonları (Yeni Ekle, Sil vb.) ile sidebar menü öğeleri kullanıcının yetkilerine göre şartlı gösterilecek şekilde güncellendi.
- **Merkezi Hata Sayfası**: Merkezi yetkilendirme istisnaları (Authorization Exception) ve hata görünümleri için birleşik hata sayfası eklendi.

### Changed
- **Dinamik Veritabanı Filtreleme Mimarisi**: Controller katmanındaki manuel yetki filtrelemeleri temizlenerek `BaseRepository::getAuthorized()` metoduna taşındı; veri sorgularının dinamik yetki filtrelemesiyle çalışması sağlandı.
- **Dışa Aktarma (Export)**: Program ve veri dışa aktarma (export) süreçlerinde birim ve yetki entegrasyonu tamamlandı (#84).
- **İçe Aktarma (Import)**: Öğretim elemanı (Hoca) ve ders içe aktarma (Excel) işlemleri düzenlendi, süreçlere yetki kontrolleri dahil edildi (#83).
- **Arayüz ve Tema**: AdminLTE teması için açık/koyu mod seçeneği, ayarlar sayfası tasarımı yenilemesi ve sidebar menü sadeleştirmeleri yapıldı.
- **İlişkisel Mimari Temizliği**: Kullanılmayan `parent_lesson_id` sütunları kaldırılarak modeller arası ilişkisel yapıya geçildi.

### Fixed
- Birim silinirken bağlı bölümlerin pasif duruma getirilmesi ve uygun hata mesajının görüntülenmesi sağlandı.
- `SchedulePolicy` update metodunda oluşan `undefined property lesson_id` hatası çözüldü.
- Manager ve Submanager rollerinin birim kısıtlamaları (`unit_id`) ve `manage_*` yetki kontrolleri düzeltildi.
- Bölüm ekleme formlarında TomSelect sıfırlanma ve doğrulama (validation) kuralları hataları giderildi.
- Derslik ve ders programı düzenleme sayfalarında `AvailabilityService` entegrasyonu yapılarak yalnızca yetkili olunan derslerin listelenmesi sağlandı.
- Policy sınıflarında nullable User kabul eden durumlarda konuk (guest) erişimine izin verecek Gate kontrolü düzeltildi.

## [0.2.7] - 2026-07-16

### Added
- Şifre sıfırlama (Forgot Password) sistemi (Service, Repository, Mailer, Controller, View, DTO) eklendi.
- E-posta işlemleri için `Mailer` çekirdek sınıfı ve `Events` yapısı (Dispatcher, Listeners) oluşturuldu.
- `Settings` (Ayarlar) sayfasına "Mail Ayarları" sekmesi eklendi ve veritabanı ayarları ile entegre edildi.
- `lesson_combinations` tablosu oluşturularak ders ve sınav birleştirmeleri yeni tabloya taşındı.

### Changed
- `UserService` güncellenerek yeni kullanıcı oluşturma işleminde varsayılan "123456" şifresi yerine rastgele güçlü şifre ataması yapıldı.
- Profil güncellemelerinde yetki kontrolü sıkılaştırıldı; Bölüm, Program ve Unvan alanları yalnızca yöneticiler tarafından değiştirilebilir hale getirildi.
- `AjaxRouter` ve yetkilendirme (Auth) denetleyicileri (Controller) iyileştirildi; metotlar merkezi `sendResponse()` mimarisi ile uyumlu olarak `array` döndürecek şekilde refactor edildi.

### Fixed
- Ders programında eksik görünen derslerin listelenmemesi sorunu (AvailabilityService) giderildi.
- Sınav/ders atamalarında aynı saatte aynı dersliğe birden fazla grubun atanmasına neden olan çakışma (conflict) engellendi.
- Ders programı item'larının çoğalması (duplication) hatası çözüldü.
- Belirli durumlarda derslik (slot) silinmesini engelleyen problemler giderildi.
- Uygulama çekirdeğindeki (Router/Application) parametreli (Query string içeren) URL'lerin boş sayfa açmasına neden olan `ParseURL` mantık hatası düzeltildi.
- Rota (route) bulunamadığında uygulamanın beyaz sayfa döndürmesi yerine Exception fırlatması sağlandı.

### Security
- Uygulamadaki varsayılan ve güvensiz olan tüm "123456" şifreleri (admin hariç) iptal edilerek rastgele, bilinmeyen güçlü şifrelerle değiştirildi.

## [0.2.6] - 2026-07-14

### Added
- Yetkilendirme işlemleri için Middleware (`AuthMiddleware`, `GuestMiddleware`) katmanı eklendi.
- Route ve Action koruması için `#[AuthRequired]` ve `#[PublicAction]` attribute'ları eklendi.
- Veri transferi ve doğrulaması için DTO ve Validator katmanları eklendi.
- İş mantığını Controller'dan ayırmak için Service katmanı eklendi.
- Veritabanı işlemleri için Repository katmanı eklendi.
- `UserRole`, `UserTitle` ve `ClassroomType` için Enum yapıları oluşturuldu.

### Changed
- Proje kod mimarisi Clean Architecture/MVC standartlarına (Router -> Middleware -> Controller -> Validator -> DTO -> Service -> Repository -> Model) uygun olarak yeniden yapılandırıldı.
- `User`, `Department` ve `Classroom` modülleri yeni mimariye uygun olarak tamamen refactor edildi.
- Route yapılarındaki spagetti kodlar temizlenerek sadece yönlendirme yapacak şekilde sadeleştirildi.
- Dinamik yetki kontrolleri (Gate) yeni sisteme entegre edildi.
- Model sınıflarındaki `beforeDelete` gibi bağımlılıklar kaldırılarak Service katmanına taşındı.

## [0.2.5] - 2026-06-25

### Added
- Sınav çıktısına tarihler eklendi.
- Sınav programında derslik çıktısında gözetmen isimlerinin yazılması düzenlendi.
- Derslik ve gözetmen bilgisi ayrı sütuna değil tek ders bilgisi ile aynı sütuna yazılacak.
- Ders programında peş peşe olan (tek item) derslerin hücreleri birleştirildi.
- Sınav programında peş peşe olan hücrelerin slotları birleştirildi.
- Sınav atamasında gözetmen seçime tom-select eklendi, arama yapılabiliyor.
- Sınav programında da bağlı dersler gözükecek.
- Bağlı derslerin ders sayfasında gösterimi düzenlendi.
- Sınav programında bağımsız sınav birleştirme (exam_parent_lesson_id) yapısı uygulandı.
- Derslik sayfasına sınav programı eklendi.

### Fixed
- Final programında ders ekleme işlemi sonrasında hafta karışıklığı düzeltildi.
- Sınav başlangıç tarihi hatası düzeltildi.
- Bölüm başkanı olmayan bölümlerde hata vermesi düzenlendi.
- Sınav programında ders mevcudu hesaplaması düzenlendi.
- Program dışa aktarmada id parametresindeki array-int uyumsuzluk hatası (`find()` vs `where()`) düzeltildi.

### Changed
- Excel ve HTML için ayrı satır hazırlama (rows) işlemleri birleştirilerek kod temizliği yapıldı.
- Sınav programında sınıf/gözetmen sütunu kaldırıldı.
- Sınav programı çıktısında hoca ve gözetmen isimleri gösterimi düzenlendi (isimler alt alta yazılacak).
- `ImportExportManager.php` silinerek daha düzenli ve yönetilebilir bir yapıya çevrildi.
- Fazla/kullanılmayan parametreler kaldırıldı.
- Frontend sınav dışa aktarma işlemleri için hazırlandı.
- Program dışa aktarma sayfası düzenlendi.
- npm update gerçekleştirildi.
