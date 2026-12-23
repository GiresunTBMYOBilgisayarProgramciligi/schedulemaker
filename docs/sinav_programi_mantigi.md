# Sınav Programı Düzenleme İşlemleri Çalışma Mantığı Özeti

Sistemdeki sınav programı (Vize, Final, Büt) işlemleri, normal ders programından farklı bir veri yapısı ve ilişki mantığı üzerine kuruludur. Aşağıda bu yapının temel taşları özetlenmiştir.

## 1. Sınav Tipleri ve Kapsam
Sistemde üç ana sınav tipi tanımlıdır:
- `midterm-exam` (Vize)
- `final-exam` (Final)
- `makeup-exam` (Bütünleme)

Bu tiplerdeki programlar `ExamScheduleService` üzerinden yönetilir ve normal ders programı (`lesson`) mantığından ayrıştırılır. Ancak, sınav süresi hesaplamaları ve çakışma kontrollerinde `App\Helpers\TimeHelper` ve `App\Services\TimelineService` yardımcı sınıfları ortaklaşa kullanılır.

## 2. Çoklu Atama (Assignments) Yapısı
Normal derslerin aksine, bir sınav aynı anda **birden fazla derslikte** ve büyük salonlarda (amfiler vb.) **aynı derslikte birden fazla gözetmenle** gerçekleştirilebilir. 
- Bir sınav item'ı kaydedilirken `detail.assignments` dizisi içerisinde hangi derslikte hangi gözetmenlerin (`observers: [{id, name}, ...]`) görevli olduğu tutulur.
- Her bir derslik için dersliğin kendi programına tek bir `ScheduleItem` kaydı açılırken, derslikte görevli olan her bir gözetmen için kendi `user` programına bağımsız birer `ScheduleItem` yansıtılır.

## 3. Veri Kayıt ve Referans Mantığı
Sınav item'ları kaydedilirken (`saveExamScheduleItems`) şu hiyerarşi izlenir:

### A. Program ve Ders Kayıtları
- İlgili program (Bölüm/Sınıf) ve dersin kendi programına kayıt atılır.
- Bu kayıtlarda `lecturer_id` ve `classroom_id` sütunları **null** bırakılır (Çünkü tek bir hoca veya derslik yoktur).
- Veri (`data`) kısmında sadece `lesson_id` saklanır. `detail` alanında ise tüm derslikler ve atanmış gözetmenler (`assignments`) JSON formatında tutulur.

### B. Gözetmen ve Derslik Kayıtları
- **Derslik Kayıtları:** Her benzersiz derslik (`classroom_id`) için ilgili derslik takvimine 1 adet kayıt oluşturulur (`unique` kısıt ihlallerini önlemek için).
- **Gözetmen Kayıtları:** Her derslikte görevlendirilen tüm gözetmenlerin (`observers`) kendi kullanıcı takvimlerine (`owner_type = 'user'`) tam veriyle (hoca + derslik + ders) bağımsız kayıtlar atılır.
- **Kritik Detay:** Bu kayıtların `detail` alanında `program_item_id` referansı tutulur. Bu referans, yukarıdaki (A) maddesinde oluşturulan ana program kaydını işaret eder. Böylece ana kayıt silindiğinde veya taşındığında tüm gözetmen ve derslik kayıtları senkronize olarak temizlenir/taşınır.

## 4. Çakışma Kontrolü (ConflictService)
Sınav çakışmaları şu prensiplere göre denetlenir:
- **Öğrenci Çakışması:** Aynı sınıfa/programa ait iki sınav aynı saatte olamaz.
- **Gözetmen Çakışması:** Bir gözetmen aynı saatte birden fazla sınavda görevlendirilemez.
- **Derslik Çakışması:** Bir derslik aynı saatte birden fazla sınava ev sahipliği yapamaz.
- **Ders Çakışması:** Bir dersin sınavı aynı anda iki farklı zaman dilimine konulamaz.

`ConflictService`, gelen veride `assignments` olup olmadığına bakarak sınav çakışma mantığını otomatik olarak devreye sokar.

### Günlük Sınav Sınırı (Esnek Uyarı)
Yönetmeliğe göre bir programda (`program_id` + `semester_no`) bir günde **final sınavında en fazla 1**, **ara sınav ve bütünlemede en fazla 2** sınav yapılabilir (`ExamType::maxExamsPerDay()`; uyarı kuralı `DailyExamLimitRule`, Sınav Analizleri sayfası ve `bin/exam_daily_limit.php` aynı değeri kullanır).
- Kural **engelleyici değildir**: sınav ekleme/taşıma/düzenleme öncesi `ExamScheduleCard.confirmDailyExamLimit()` `/ajax/checkExamDailyLimit` endpoint'ini çağırır; sınır aşılıyorsa uyarı gösterilir ve kullanıcı onaylarsa işlem devam eder.
- Aynı saat diliminde olan sınavlar (gruplar, `exam_parent_lesson_id` ile birleştirilmiş dersler) **tek sınav** sayılır.
- Taşıma/düzenlemede silinecek sınav (ve kardeş kayıtları) sayıma dahil edilmez.
- Uyarı kontrolü hata verirse kayıt engellenmez.

### Sınıf Düzeyi Çakışması (Esnek Uyarı)
Aynı programda farklı sınıf düzeylerinin (1-2, 1-3, 2-4 ...) sınavları zaman olarak çakışmamalıdır. Sınıf, `getClassFromSemesterNo()` ile yarıyıl numarasından hesaplanır (yarıyıl 1-2 = 1. sınıf, 3-4 = 2. sınıf). Örn. güz döneminde yarıyıl 1 ile yarıyıl 3 aynı saatte sınava konulamaz.
- Günlük sınır gibi **engelleyici değildir**: uyarı gösterilir, kullanıcı onaylarsa işlem devam eder (MYO'larda katı, fakültelerde esnek bir kural olduğu için).
- Tam aynı saat değil, süre kesişimine bakılır (`TimeHelper::isOverlapping`); peş peşe sınavlar çakışma sayılmaz.
- Yalnızca aynı program içinde geçerlidir; aynı sınıf düzeyi (bunun için günlük sınır var) ve farklı programlar uyarı üretmez.
- Aynı sınav türünde sınav birleştirmesi (`lesson_combinations`, `type` = sınav türü) ile bağlı dersler farklı sınıflarda olsa da aynı sınav sayılır, birbirinin çakışması sayılmaz.
- Taşıma/düzenlemede silinecek sınav sayıma dahil edilmez.

### Esnek Kuralların Yapısı
Uyarı niteliğindeki kurallar `App\Services\Schedule\ExamRules` altında toplanır (`ExamScheduleService` dışında):
- `ExamWarningRule`: her kuralın uyguladığı arayüz (`check(ExamRuleContext): string[]`).
- `ExamRuleContext`: eklenecek sınavlar, etkilenen programlar ve programlardaki mevcut sınavlar gibi ortak veriyi bir kez hazırlar.
- `DailyExamLimitRule`, `AdjacentClassOverlapRule`: mevcut kurallar. Sınıf düzeyi çakışma ölçütü `ClassOverlap::conflicts()` içindedir; kural ve `ExamAnalysisService` (kayıtlı programların analizi) aynı karşılaştırmayı kullanır.
- `ExamWarningService`: kuralları çalıştırır ve uyarıları birleştirir. Yeni kural eklemek için sınıfı yazıp `ExamWarningService::defaultRules()` listesine eklemek yeterlidir.

`/ajax/checkExamDailyLimit` endpoint'i (adı geriye dönük uyumluluk için korunmuştur) bu servisi çağırır; istemci tarafında `ExamScheduleCard.confirmDailyExamLimit()` tüm uyarıları tek onay penceresinde gösterir.

### Kayıtlı Programların Analizi (Sınav Analizleri)
Esnek kurallar sınav eklenirken uyarı üretir; zaten kaydedilmiş programlardaki ihlaller ise `ExamAnalysisService` ile raporlanır (yalnızca okuma):
- **Sayfa:** `/admin/examanalysis` (Takvim İşlemleri > Sınav Analizleri, yönetici grubu). Gözetmenlik dağılımı, sınıf düzeyi çakışmaları, günlük sınav sınırı ve eksik sınav programı sekmeleri; yıl, dönem, sınav tipi, birim ve bölüm filtreli.
- **Eksik sınav programı:** `ExamAnalysisService::incompleteLessons()` dönemde ataması olan (staj hariç) derslerden `Lesson::IsScheduleComplete` ile tamamlanmamış olanları listeler: sınavı programa eklenmemiş ya da derslik sınav kapasitesi toplam mevcudu karşılamayanlar (aynı kodlu gruplar ve sınav birleştirmesiyle bağlı dersler tek sınav sayılır, "kalan mevcudu yok say" tamamlanmış sayılır). Birleşik sınavın alt dersi ayrı satır olmaz, üst dersin altında gösterilir.
- **Dönem bilgisi:** `Lesson::IsScheduleComplete`, `getExamRootLessonId`, `getExamLinkedLessonIds`, `getExamAllLinkedLessonIds` ve `getExamTotalSize` dönem ve akademik yılı parametre olarak alır; verilmezse sistem ayarındaki değer kullanılır. Sayfa filtrelerinde varsayılanlar `ExamAnalysisFilterValidator` tarafından atanır (dönem ve yıl için ayar, sınav tipi için vize); gelen dönem ve yıl hesaplamaya kadar taşınır.
- **Komut satırı:** (ortak iskelet `bin/lib/exam_report.php`; dönem/yıl/tip varsayılanları sayfayla aynı validator'dan gelir) `php bin/exam_class_conflicts.php` ve `php bin/exam_daily_limit.php` (`--type=vize|final|but --semester=Güz --year="2026 - 2027" --program=<id> --format=text|json`, günlük sınır betiğinde ayrıca `--max`). İhlal varsa çıkış kodu 1 olur.

## 5. Müsait Gözetmen Bulma
`AvailabilityService::availableObservers` metodu:
- Tüm hocaları ve yetkili personeli (Gözetmen Havuzu) tarar.
- Belirtilen gün ve saatte halihazırda başka bir sınavda (Vize/Final/Büt) görevli olup olmadıklarını kontrol eder.
- Sadece boşta olanları listeler.

## 6. Gruplu Derslerin Birleştirilmesi ve Child Dersler (YENİ)
Aynı programa (`program_id`) ve döneme (`semester_no`) ait, ders kodu (`code`) aynı olan ancak grup numaraları (`group_no`) farklı olan dersler, sınav programı düzenleme listesinde **tek bir kart** olarak birleştirilir.
- **Öğrenci Sayısı:** Tüm grupların toplam mevcudu otomatik olarak toplanır ve tek bir mevcudiyet olarak gösterilir.
- **Toplu İşlem:** Bu kart programa eklendiğinde, aynı koda sahip tüm gruplar için otomatik olarak sınav kaydı oluşturulur ve çakışma kontrolleri tüm gruplar için eş zamanlı yapılır.
- **İstisna:** `parent_lesson_id` üzerinden birbirine bağlı olan "birleştirilmiş (merged)" dersler bu otomatik gruplamanın dışındadır ve mevcut ilişkisel yapılarını korurlar.
- **Kayıt Mantığı:** Eskiden tüm programlara "ana dersin (`mainLesson`)" `lesson_id`'si kaydediliyordu. Yapılan değişiklikle beraber artık programlar `childLessons` dahil her derse ait olan programa kayıt işlemini kendi (`actual_lesson_id`) gerçek `lesson_id`'si ile yapar. Bu sayede program ara yüzünde her ders "Kendi Grubu" veya "Kendi Bölümü" ile net şekilde görülür.

## 7. Sibling (Kardeş) Item İlişkisi
Bir sınav item'ı silindiğinde veya taşındığında, ona bağlı olan tüm gözetmen ve derslik kayıtları da (`findExamSiblingItems` üzerinden) bulunur. `program_item_id` referans zinciri sayesinde, ana sınav silindiğinde tüm atamalar otomatik olarak temizlenir.

## 8. Kalan Mevcudu Yok Sayma (ignore_remaining)
Sınav programında bir dersin mevcudu ile seçilen derslik kapasitesi arasında küçük farklar olabilir (örn: 36 öğrenci, 35 kişilik derslik). Bu durumda:

- Sınav atama modalında derslik kapasitesi ders mevcudundan az olduğunda "Kalan mevcudu yok say" seçeneği görünür.
- Kullanıcı bu seçeneği işaretlediğinde, kaydedilen schedule item'ın `detail` alanına `ignore_remaining: true` bayrağı eklenir.
- `Lesson::IsScheduleComplete()` metodu, `remaining_size > 0` olduğunda item'ların detail alanında bu bayrağı arar. Bayrak bulunursa `remaining_size` sıfırlanır ve ders tamamlanmış kabul edilir.
- Bu sayede küçük kapasite farkları nedeniyle ders "tamamlanmamış" olarak listede kalmaz.

## 9. Sınav Birleştirme (exam_parent_lesson_id)
Öğrenci sayısı düşük olan derslerin aynı derslikte, aynı gözetmenle, aynı saat diliminde ortak sınava alınması için `exam_parent_lesson_id` mekanizması kullanılır.

### Farklar (parent_lesson_id vs exam_parent_lesson_id)
| Özellik | `parent_lesson_id` | `exam_parent_lesson_id` |
|---------|---------------------|--------------------------|
| **Amaç** | Ders programında ortak ders | Sınav programında ortak sınav |
| **Hoca kısıtı** | Aynı hoca olmalı | Farklı hocalar olabilir |
| **Ders kodu** | Genelde aynı veya benzer | Tamamen farklı olabilir |
| **Ders programı etkisi** | Child bağımsız düzenlenemez | Ders programı etkilenmez |
| **Sınav programı etkisi** | **Etkisiz** (sınav programında dikkate alınmaz) | Child otomatik exam_parent ile aynı slota |

### Temel Prensipler
1. **`parent_lesson_id` sınav programında etkisizdir** — Sınav programında sadece `exam_parent_lesson_id` dikkate alınır. `parent_lesson_id` (ders birleştirme) ile bağlı child dersler sınav programında bağımsız olarak listelenir.
2. **Otomatik bağlantı:** Ders birleştirmede tüm sınav türleri için sınav bağlantısı da otomatik kurulur
3. **Bağımsız koparma:** Sınav birleştirmesi kaldırıldığında ders birleştirmesi etkilenmez
4. **Hoca kısıtı yok** — Farklı hocaların dersleri sınav için birleştirilebilir
5. **Sınav süresi parent'tan** — Modal'da belirlenen süre tüm exam child'lar için geçerli

### Sınav Türüne Özel Birleştirme
Sınav birleştirmesi **sınav türü bazında** tutulur: `lesson_combinations.type` alanı `'lesson'` (ders birleştirme) ya da bir `ExamType` değeridir (`midterm-exam`, `final-exam`, `makeup-exam`). Ara sınavda birleştirilen iki ders final sınavında ayrı kalabilir.
- **Birleştirme** (`combineExamLesson`): Modal'da sınav türü seçilir; bağlantı, child'ın sınav kayıtlarının temizlenmesi ve parent programının child'a kopyalanması yalnızca o türde ve o dönemde yapılır.
- **Kaldırma** (`deleteExamParentLesson`): Ders sayfasında her sınav türü ayrı rozet olarak gösterilir (Ara Sınav / Final Sınavı / Bütünleme Sınavı); rozet yalnızca o türün bağlantısını kaldırır. O türde yalnızca bağı kesilen dersin (ve grup kardeşlerinin) kayıtları silinir (`ExamScheduleService::detachLessonFromCombinedExam`); üst ders, diğer bağlı dersler, derslik ve gözetmen kayıtları korunur. Aynı program/yarıyılda birleşik sınavda kalan ders varsa program kaydı ona devredilir. Diğer sınav türlerinin programı bozulmaz.
- **Ders birleştirme** (`combineLesson`) ders bağlantısıyla birlikte üç sınav türü için de sınav bağlantısı kurar. Child herhangi bir türde başka derse sınav bağlantısıyla bağlıysa ders birleştirme reddedilir.
- **Üst dersin üst dersi olamaz:** Bağlanmak istenen ders o türde başka bir derse bağlıysa yeni ders kök derse bağlanır; bağlanan dersin alt dersleri de köke taşınır. Kullanıcıya başarı mesajında uyarı verilir. Ders birleştirmede bu çözümleme her sınav türü için ayrı yapılır (üst ders vizede X'e bağlıysa yeni ders vizede X'e, finalde doğrudan üst derse bağlanır).
- Ders bağının kaldırılması sınav bağlarını ve sınav programlarını etkilemez. Birleşik sınavın alt dersi silinirken yalnızca kendi kayıtları ayrılır.
- `examParentLesson` / `examChildLessons` ilişkileri `exam_type` seçeneği olmadan yüklenemez; `Lesson::getExamRootLessonId`, `getExamLinkedLessonIds`, `getExamScope`, `getExamAllLinkedLessonIds`, `getExamTotalSize` ilk parametre olarak sınav türünü alır. Sınav programı bağlamında tür, işlem yapılan `Schedule::$type` değeridir.

### Birleştirme Yapılabilecek Yerler
- **Ders detay sayfası:** "Sınav Birleştir" butonu → sınav türü seçimi + TomSelect ile ders arama

### Teknik Detaylar
- `Lesson` modeline `exam_parent_lesson_id` property'si, `examParentLesson` ve `examChildLessons` relation'ları eklendi
- `Lesson::getScheduleCSSClass(isExam)` — Sınav programında `exam_parent_lesson_id` ile child tespiti
- `LessonService::combineExamLesson()` — Sınav birleştirme + parent'ın sınav programını child'a kopyalar (`syncExamChildFromParent`)
- `LessonService::deleteExamParentLesson()` — Sınav birleştirmeyi kaldırma
- `ExamService::saveExamScheduleItems()` — Sadece `exam_parent_lesson_id` üzerinden owner tespiti (`parent_lesson_id` dikkate alınmaz)
- `AvailabilityService::availableLessons()` — Exam child'lar listeden gizlenir, parent mevcuduna eklenir
- `ScheduleViewHelper` — `isDraggable`, `buildAvailableLessonAttributes`, `buildLessonCardAttributes` metotlarında sınav/ders ayrımı
- `_childLessons.php` — Sınav programında `examChildLessons`, ders programında `childLessons` gösterilir
- `_lessonCard.php` + `_availableLessonCard.php` — Popover'da sınav birleştirmesi bilgisi
- `ExamScheduleCard::checkCrash()` — Base lesson mismatch kontrolü yumuşatıldı
- `LessonService::combineLesson()` — `parent_lesson_id` atanırken `exam_parent_lesson_id` de otomatik atanır
