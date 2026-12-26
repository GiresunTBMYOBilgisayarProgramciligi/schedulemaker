# Program Asistanının Kullanabildiği İşlevler

Yapay zekâ (Claude, Gemini, OpenAI) veritabanına bağlanmaz. Aşağıdaki işlevlerin adı, açıklaması ve parametreleri **her istekte**
servise gönderilir. Yapay zekâ soruya uygun işlevi kendisi seçer, site parametreleri ve yetkiyi denetleyip işlevi çalıştırır ve
sonucu geri gönderir.

Yapay zekânın gördüğü açıklamalar koddadır (`App/Services/Assistant/Tools/`); bu belge onların özetidir.

## Arama ve tanımlar (`RecordTools`)

| İşlev | Ne yapar? | Örnek soru |
|---|---|---|
| `kayit_bul` | Hoca, bölüm, program, ders veya dersliği adıyla bulur | (diğer işlevlerden önce kullanılır) |
| `birim_yapisini_getir` | Birimler, bölümler, bölüm başkanları ve programlar | "Elektrik bölümünün başkanı kim?" |
| `derslikleri_listele` | Derslikler, türleri ve kapasiteleri | "Sınav kapasitesi 40'tan büyük salonlar?" |
| `donem_bilgisini_getir` | Etkin dönem, sınav tarihleri, gün saatleri, günlük sınav sınırı | "Bütünleme ne zaman başlıyor?" |

## Program ve boş zaman (`ScheduleTools`)

| İşlev | Ne yapar? | Örnek soru |
|---|---|---|
| `sinavlari_listele` | Sınavlar: gün, saat, ders, hoca, salon, gözetmen | "Finalin ilk haftası salı günü hangi sınavlar var?" |
| `ders_programini_listele` | Haftalık programa yerleştirilmiş dersler | "Lab-A'da pazartesi hangi dersler var?" |
| `kayit_sayilarini_ozetle` | Güne, saate, programa, hocaya veya dersliğe göre sayar | "Finalin en yoğun günü hangisi?" |
| `bos_olanlari_bul` | Bir saatte boş derslikler veya en uygundan sıralı hocalar | "Çarşamba 10'da Arif hocanın yerine kim girebilir?" |
| `ortak_bos_saatleri_bul` | Hoca, derslik ve sınıfın birlikte boş olduğu saatler | "Bu dersi başka hangi saate alabilirim?" |

## Öğretim elemanları (`LecturerTools`)

| İşlev | Ne yapar? | Örnek soru |
|---|---|---|
| `hocalari_listele` | Hocalar, ders sayıları ve haftalık saatleri ¹ | "En çok derse giren hoca kim?" |
| `hoca_bilgisini_getir` | Bir hocanın dersleri, ders yükü, gözetmenlikleri ve saat tercihleri ¹ | "Samet hocanın kaç saat dersi var?" |
| `gozetmenlik_sayilarini_getir` | Gözetmenlik görevlerinin dağılımı | "Finalde en az görevi olan hocalar?" |
| `saat_tercihlerini_getir` | Tercih edilen ve uygun olmayan saatler ¹ | "Finalde kimler cuma günü uygun değil?" |

¹ Yalnızca kullanıcının sitede profilini görebildiği hocalar (`UserPolicy::view`); örneğin bölüm başkanı kendi bölümüyle ilişkili
hocaları görür. Gözetmenlik sayıları ve boş hoca önerisi, Sınav Analizleri ve sınav düzenleme ekranlarındaki gibi birim genelindedir.

## Program hazırlığı (`PlanningTools`)

| İşlev | Ne yapar? | Örnek soru |
|---|---|---|
| `dersleri_listele` | Dönemin dersleri, saatleri, birleştirmeleri ve programa eksik yerleştirilenler | "Hangi derslerin saati eksik?" |
| `sinav_sorunlarini_bul` | Günlük sınav sınırı, sınıf çakışması, eksik sınavlar | "Bir günde iki finali olan sınıf var mı?" |
| `yayin_durumunu_getir` | Programların yayın durumu | "Hangi final programları yayınlanmadı?" |
| `bekleyen_degisiklikleri_getir` | Hocalara bildirilmemiş değişiklikler | "Bildirilmeyi bekleyen değişiklik var mı?" |

## Listeye bilerek alınmayanlar

- **Kaydeden, değiştiren, silen veya e-posta gönderen bütün işlemler.** Asistan yalnızca okur.
- **Hocaların program notları.** Serbest metindir, sağlık gibi hassas bilgi içerebilir; yurt dışındaki servise aktarılmaz.
- **E-posta adresleri, parolalar, API anahtarları, e-posta kuyruğu, günlük kayıtları ve sistem ayarları.**

## İstem önbelleği

Servisler, isteğin baştan itibaren öncekiyle birebir aynı olan bölümünü önbellekten indirimli okur. Bu yüzden işlev listesi ve
talimatlar (`AssistantService::INSTRUCTIONS`) sabittir; tarih, dönem ve seçili program son mesaja eklenir. İşlev açıklamalarına
kullanıcıya, tarihe veya ayara göre değişen bilgi yazılmamalıdır. Önbellekten okunan miktar, "Asistan sorusu yanıtlandı" günlük
kaydındaki `tokens` alanındadır (`input`: toplam girdi, `cached`: önbellekten okunan).

## Yeni işlev eklemek

Uygun sınıfın `tools()` listesine ad, açıklama, parametreler ve çalıştırılacak metot eklenir; yapay zekâya kendiliğinden gönderilir.
İşlevi hangi soruda kullanacağını açıklamadan anladığı için açıklama, işlevin **ne zaman** kullanılacağını da söylemelidir.
Bu belgeye satır eklenmezse `AssistantTest` hata verir.
