<?php

namespace App\Controllers;

use App\Enums\PermissionType;

use App\Core\Controller;
use App\Core\View;
use App\Services\Schedule\AvailabilityService;
use App\Services\Schedule\ScheduleService;
use Exception;
use function App\Helpers\getMaxSemesterNo;
use function App\Helpers\getSemesterNumbers;
use function App\Helpers\getSettingValue;
use App\Validators\Schedule\ScheduleViewFilterValidator;
use App\DTOs\ScheduleFilterDTO;
use App\DTOs\ScheduleItemDTO;
use App\Repositories\LessonAssignmentRepository;
use App\DTOs\ScheduleExportOptionsDTO;
use App\Services\Schedule\LessonScheduleService;
use App\Services\Schedule\ExamScheduleService;
use App\Services\Schedule\ExamRules\ExamWarningService;
use App\Services\Schedule\GuestScheduleVisibility;
use App\Services\Schedule\ConflictService;
use App\Services\Schedule\SchedulePublishService;
use App\Services\Export\ExporterFactory;
use App\Validators\Schedule\ScheduleAvailabilityFilterValidator;
use App\Validators\Schedule\ScheduleConflictFilterValidator;
use App\Validators\Schedule\ScheduleExportFilterValidator;
use App\Validators\ScheduleItemValidator;
use App\Validators\ToggleLockScheduleItemValidator;
use App\Exceptions\ValidationException;
use App\Repositories\ScheduleRepository;
use App\Models\Schedule;
use App\Models\ScheduleItem;
use App\Helpers\ScheduleViewHelper;
use App\Helpers\ScheduleLogHelper;
use App\Core\Gate;
use App\Middlewares\AuthMiddleware;
use App\Exceptions\AuthorizationException;
use App\Enums\ExamType;
use App\Enums\OwnerType;

class ScheduleController extends Controller
{
    protected string $modelName = "App\Models\Schedule";

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Sadece kullanılabilir dersler listesinin HTML çıktısını hazırlar
     * @param array $requestData
     * @param bool $preference_mode
     * @return string
     * @throws Exception
     */
    public function getAvailableLessonsHTML(array $requestData = [], bool $preference_mode = false): string
    {
        $dto = (new ScheduleViewFilterValidator())->getDTO($requestData, "availableLessons");

        // Hoca, Derslik ve Ders programları dönemden bağımsızdır (semester_no = 0)
        if (in_array($dto->owner_type, [OwnerType::USER->value, OwnerType::CLASSROOM->value, OwnerType::LESSON->value])) {
            $data = $dto->toArray();
            $data['semester_no'] = 0;
            $dto = ScheduleFilterDTO::fromArray($data);
        }

        $scheduleService = new ScheduleService();
        $schedule = $scheduleService->getOrCreateSchedule($dto);
        
        Gate::authorize(PermissionType::UPDATE->value, $schedule);

        $availableLessons = (new AvailabilityService())->availableLessons($schedule, $preference_mode);

        return View::renderPartial('admin', 'schedules', 'availableLessons', [
            'availableLessons' => $availableLessons,
            'schedule' => $schedule,
            'only_table' => false,
            'preference_mode' => $preference_mode,
            'owner_type' => $dto->owner_type
        ]);
    }

    /**
     * Dönem numarasına göre birleştirilmiş yada her bir dönem için Schedule Card oluşturur
     * @param array $requestData
     * @param bool $only_table
     * @return string
     * @throws Exception
     */
    public function getSchedulesHTML(array $requestData = [], bool $only_table = false, bool $preference_mode = false, bool $no_card = false): string
    {
        // Misafir kullanıcılar istekten bağımsız olarak her zaman sadece yayınlanmış programları görür.
        // Bu modda eksik program kaydı oluşturulmaz.
        $is_published_only = (isset($requestData['is_published']) && $requestData['is_published'] === "true")
            || AuthMiddleware::user() === null;
        $dto = (new ScheduleViewFilterValidator())->getDTO($requestData, "getSchedulesHTML");
        
        // Non-program owners (User, Classroom, Lesson) always have semester_no = 0
        if (in_array($dto->owner_type, [OwnerType::USER->value, OwnerType::CLASSROOM->value, OwnerType::LESSON->value])) {
            if ($dto->semester_no !== 0) {
                $data = $dto->toArray();
                $data['semester_no'] = 0;
                $dto = ScheduleFilterDTO::fromArray($data);
            }
        }

        $scheduleService = new ScheduleService();
        
        $schedule = null;
        if ($is_published_only) {
            $shouldCheckEarly = true;
            if ($dto->owner_type === OwnerType::PROGRAM->value && $dto->semester_no === null) {
                $shouldCheckEarly = false;
            }
            
            if ($shouldCheckEarly) {
                $schedule = (new ScheduleRepository())->findByOwnerAndPeriod(
                    $dto->owner_type,
                    $dto->owner_id,
                    $dto->academic_year,
                    $dto->semester,
                    $dto->type,
                    $dto->owner_type === OwnerType::PROGRAM->value ? $dto->semester_no : null
                );
                
                if (!$schedule || !Gate::check(PermissionType::VIEW->value, $schedule)) {
                    return "<div class='alert alert-info m-3'><i class='bi bi-info-circle me-2'></i>Yayınlanmış program bulunamadı.</div>";
                }
            }
        } else {
            // Only get or create schedule here if it is not a multi-semester program request
            if (!($dto->owner_type === OwnerType::PROGRAM->value && $dto->semester_no === null)) {
                $schedule = $scheduleService->getOrCreateSchedule($dto);
            }
        }
        
        if ($schedule !== null) {
            if (!Gate::check(PermissionType::VIEW->value, $schedule)) {
                return "<div class='alert alert-info m-3'><i class='bi bi-info-circle me-2'></i>Program henüz yayınlanmadı.</div>";
            }
        }

        $HTMLOut = "";

        if ($dto->semester_no !== null) {
            // birleştirilmiş dönem veya tek dönem
            // Hoca sınav programında hocanın dersleri ve gözetmenlik görevleri birleştirilir
            $lecturerExamSchedule = ($dto->owner_type === OwnerType::USER->value && ExamType::isExamType($dto->type) && $schedule !== null)
                ? (new ExamScheduleService())->getLecturerExamSchedule($schedule)
                : null;
            $HTMLOut .= ScheduleViewHelper::prepareScheduleCard($dto, $only_table, $preference_mode, $no_card, $lecturerExamSchedule);
        } elseif (in_array($dto->owner_type, [OwnerType::USER->value, OwnerType::CLASSROOM->value, OwnerType::LESSON->value])) {
            // Hoca, Derslik ve Ders programları için tek bir genel program oluşturulur
            $HTMLOut .= ScheduleViewHelper::prepareScheduleCard($dto, $only_table, $preference_mode, $no_card);
        } else {
            $maxSemester = ($dto->owner_type === OwnerType::PROGRAM->value && $dto->owner_id) 
                ? getMaxSemesterNo($dto->owner_id) 
                : null;
            $currentSemesters = getSemesterNumbers($dto->semester, $maxSemester);
            $cardsHTML = "";
            $renderedCount = 0;
            foreach ($currentSemesters as $semester_no) {
                if ($is_published_only) {
                    $sch = (new ScheduleRepository())->findByOwnerAndPeriod(
                        $dto->owner_type,
                        $dto->owner_id,
                        $dto->academic_year,
                        $dto->semester,
                        $dto->type,
                        $semester_no
                    );
                } else {
                    $data = $dto->toArray();
                    $data['semester_no'] = $semester_no;
                    $sch = $scheduleService->getOrCreateSchedule(ScheduleFilterDTO::fromArray($data));
                }
                if (!$sch || !Gate::check(PermissionType::VIEW->value, $sch)) {
                    continue; // Skip this semester if not accessible/published
                }
                
                $data = $dto->toArray();
                $data['semester_no'] = $semester_no;
                $specificDto = ScheduleFilterDTO::fromArray($data);
                $cardsHTML .= ScheduleViewHelper::prepareScheduleCard($specificDto, $only_table, $preference_mode, $no_card);
                $renderedCount++;
            }
            if (empty($cardsHTML)) {
                $HTMLOut = $is_published_only
                    ? "<div class='alert alert-info m-3'><i class='bi bi-info-circle me-2'></i>Yayınlanmış program bulunamadı.</div>"
                    : "<div class='alert alert-info m-3'><i class='bi bi-info-circle me-2'></i>Program henüz yayınlanmadı.</div>";
            } elseif ($renderedCount > 1 && !$no_card && !$preference_mode) {
                $toolbarHTML = '
                <div class="row mb-3">
                    <div class="col-12">
                        <div class="card shadow-sm border-0 rounded-4 bg-body-tertiary">
                            <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div class="d-flex align-items-center gap-2 text-secondary fw-semibold">
                                    <i class="bi bi-layers text-primary fs-5"></i>
                                    <span>Tüm Yarıyıllar / Sınıflar</span>
                                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1">' . $renderedCount . ' Dönem</span>
                                </div>
                                <div class="btn-group btn-group-sm shadow-xs ms-auto schedule-export-btn-group" role="group" aria-label="Tüm Dönemleri Dışa Aktarma">
                                    <button id="singlePageExport" type="button" class="btn btn-success d-inline-flex align-items-center justify-content-center gap-1"
                                        data-owner-type="' . htmlspecialchars((string)$dto->owner_type) . '" 
                                        data-owner-id="' . htmlspecialchars((string)$dto->owner_id) . '" 
                                        data-semester-no="" 
                                        title="Tüm Dönemleri Tek Excel Dosyası Olarak İndir">
                                        <i class="bi bi-file-earmark-excel"></i>
                                        <span>Tüm Dönemleri Excel\'e Aktar</span>
                                    </button>
                                    <button id="singlePageCalendar" type="button" class="btn btn-primary d-inline-flex align-items-center justify-content-center gap-1"
                                        data-owner-type="' . htmlspecialchars((string)$dto->owner_type) . '" 
                                        data-owner-id="' . htmlspecialchars((string)$dto->owner_id) . '" 
                                        data-semester-no="" 
                                        title="Tüm Dönemleri Telefon Takvimine (iCal) Kaydet">
                                        <i class="bi bi-calendar-plus"></i>
                                        <span>Tüm Dönemleri Takvime Kaydet</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>';
                $HTMLOut = $toolbarHTML . $cardsHTML;
            } else {
                $HTMLOut = $cardsHTML;
            }
        }

        return $HTMLOut;
    }

    /**
     * Gelen verilere göre Program HTML çıktısını oluşturur (Ajax endpoint wrapper)
     * @param array $requestData
     * @return array Response dizisi
     */
    public function getSchedulesHTMLResponse(array $requestData): array
    {
        $only_table = false;
        if (isset($requestData['only_table'])) {
            $only_table = $requestData['only_table'] === "true";
            unset($requestData['only_table']);
        }
        $preference_mode = false;
        if (isset($requestData['preference_mode'])) {
            $preference_mode = $requestData['preference_mode'] === "true";
            unset($requestData['preference_mode']);
        }
        $no_card = false;
        if (isset($requestData['no_card'])) {
            $no_card = $requestData['no_card'] === "true";
            unset($requestData['no_card']);
        }
        
        $schedulesHTML = $this->getSchedulesHTML($requestData, $only_table, $preference_mode, $no_card);
        
        return [
            'status' => "success",
            'HTML' => $schedulesHTML
        ];
    }

    /**
     * Sadece kullanılabilir dersler listesinin HTML çıktısını döndürür (Ajax endpoint wrapper)
     * @param array $requestData
     * @return array Response dizisi
     */
    public function getAvailableLessonsHTMLResponse(array $requestData): array
    {
        $preference_mode = false;
        if (isset($requestData['preference_mode'])) {
            $preference_mode = $requestData['preference_mode'] === "true";
            unset($requestData['preference_mode']);
        }
        
        $html = $this->getAvailableLessonsHTML($requestData, $preference_mode);
        
        return [
            'status' => "success",
            'HTML' => $html
        ];
    }

    /********************************
     * KAYIT VE GÜNCELLEME İŞLEMLERİ
     ********************************/

    /**
     * Itemleri kaydeder, çakışmaları kontrol eder ve 'preferred' çakışmalarını çözer
     *
     * @param array $itemsData JSON decode edilmiş items dizisi
     * @return array
     * @throws Exception
     */

    /**
     * @throws \Exception
     */
    
    /**
     * Gelen DTO'lar için yetki kontrolü yapar. Hoca programıysa ek olarak dersin yetkisini kontrol eder.
     *
     * İstemcinin gönderdiği schedule_id tek başına güvenilir değildir: silme/taşıma öğenin id'siyle yapıldığından,
     * var olan öğelerde öğenin veritabanındaki gerçek programı ve dersleri de denetlenir.
     *
     * @param ScheduleItemDTO[] $dtos
     * @throws AuthorizationException|Exception
     */
    private function authorizeScheduleItemChanges(array $dtos): void
    {
        $schedules = [];
        $lessonIds = [];

        foreach ($dtos as $dto) {
            $item = $dto->id ? (new ScheduleItem())->find($dto->id) : null;
            $rows = array_merge($dto->data ?? [], $item?->data ?? []);

            foreach (array_filter([$dto->scheduleId, $item?->schedule_id], fn($id) => $id !== null) as $scheduleId) {
                $scheduleId = (int) $scheduleId;
                if (!isset($schedules[$scheduleId])) {
                    $schedules[$scheduleId] = (new ScheduleRepository())->find($scheduleId)
                        ?: throw new Exception("Program bulunamadı");
                    Gate::authorize(PermissionType::UPDATE->value, clone $schedules[$scheduleId]);
                }
                foreach ($rows as $row) {
                    if (is_array($row) && !empty($row['lesson_id'])) {
                        $lessonIds[$scheduleId][(int) $row['lesson_id']] = true;
                    }
                }
            }
        }

        foreach ($lessonIds as $scheduleId => $ids) {
            if ($schedules[$scheduleId]->owner_type === OwnerType::USER->value) {
                foreach (array_keys($ids) as $lessonId) {
                    $this->authorizeLessonInUserSchedule($schedules[$scheduleId], $lessonId);
                }
            }
        }
    }

    /**
     * Hoca programındaki bir ders üzerinde değişiklik yetkisi: dersin programını yönetebilenler ya da
     * programın sahibi olup o dönem dersi veren hoca.
     *
     * @throws AuthorizationException
     */
    private function authorizeLessonInUserSchedule(Schedule $schedule, int $lessonId): void
    {
        $userId = (int) AuthMiddleware::user()?->id;
        if ($userId && (int) $schedule->owner_id === $userId) {
            $assignment = (new LessonAssignmentRepository())
                ->findByLessonAndPeriod($lessonId, (string) $schedule->semester, (string) $schedule->academic_year);
            if ($assignment && (int) $assignment->lecturer_id === $userId) {
                return;
            }
        }

        $lessonSchedule = clone $schedule;
        $lessonSchedule->owner_type = OwnerType::LESSON->value;
        $lessonSchedule->owner_id = $lessonId;
        Gate::authorize(PermissionType::UPDATE->value, $lessonSchedule);
    }

    /**
     * Ders programı öğelerini (ScheduleItems) kaydetme isteğini işler.
     * 
     * gelen item verilerine göre ilk olarak çakışan item kontrol edilir checkScheduleCrashAction ile yapılan yeterli olmaz preferred item kontrolü ve düzenlemesi burada yapılmalı
     * çakışan item'in prefered olup olmadığı kontrol edilir. 
     * perefered item saat aralıkları kontrol edilir. eklenecek itemin saat aralıkları ile çakışan kısmı silinir. (silme işlemi start ve end time güncellemesi ile yapılır)
     * çakışan kısım prefered değil ise çakışma hatası verilir.
     * çakışan kısım yoksa item kaydedilir.
     */
    public function saveScheduleItems(array $requestData): array
    {
        $items = json_decode($requestData['items'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                "status" => "error",
                "msg" => "Geçersiz veri formatı"
            ];
        }

        $dtos = (new ScheduleItemValidator())->getBatchDTO($items);

        $this->authorizeScheduleItemChanges($dtos);

        $this->logger()->debug("Using LessonScheduleService::saveScheduleItems", $this->logContext());
        $service = new LessonScheduleService();
        $result = $service->saveScheduleItems($dtos);
        
        if (!$result->success) {
            return [
                "status" => "error",
                "msg" => $result->warnings[0] ?? "Program kaydedilirken bir hata oluştu."
            ];
        }

        foreach ($dtos as $dto) {
            ScheduleLogHelper::logAndRecordChange('save', 'eklendi/güncellendi', $dto, null, false);
        }

        return [
            "status" => "success",
            "createdIds" => $result->createdIds,
        ];
    }

    /**
     * Ders programı öğelerini taşıma isteğini (tek işlemde sil ve ekle) işler
     */
    public function moveScheduleItems(array $requestData): array
    {
        $items = json_decode($requestData['items'] ?? '[]', true);
        $deletedItems = json_decode($requestData['deleted_items'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                "status" => "error",
                "msg" => "Geçersiz veri formatı"
            ];
        }

        $dtos = (new ScheduleItemValidator())->getBatchDTO($items);
        $deletedDtos = (new ScheduleItemValidator())->getBatchDTO($deletedItems);

        // Update yetki kontrolü
        $this->authorizeScheduleItemChanges(array_merge($dtos, $deletedDtos));

        $this->logger()->debug("Using LessonScheduleService::moveScheduleItems", $this->logContext());
        $service = new LessonScheduleService();
        $result = $service->moveScheduleItems($dtos, $deletedDtos);
        
        if (!$result->success) {
            return [
                "status" => "error",
                "msg" => $result->warnings[0] ?? "Program güncellenirken bir hata oluştu."
            ];
        }

        foreach ($dtos as $index => $dto) {
            $oldDto = $deletedDtos[$index] ?? null;
            ScheduleLogHelper::logAndRecordChange('move', 'taşındı', $dto, $oldDto, false);
        }

        return [
            "status" => "success",
            "createdIds" => $result->createdIds,
        ];
    }

    /**
     * @throws \Exception
     */
    public function deleteScheduleItems(array $requestData): array
    {
        $items = json_decode($requestData['items'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                "status" => "error",
                "msg" => "Geçersiz veri formatı"
            ];
        }

        $dtos = (new ScheduleItemValidator())->getBatchDTO($items);

        $this->authorizeScheduleItemChanges($dtos);

        $firstSchedule = !empty($dtos) ? (new Schedule())->find($dtos[0]->scheduleId) : null;
        $isExam = $firstSchedule && ExamType::isExamType($firstSchedule->type);

        if ($isExam) {
            $this->logger()->debug("Using ExamScheduleService::deleteScheduleItems", $this->logContext());
            $service = new ExamScheduleService();
        } else {
            $this->logger()->debug("Using LessonScheduleService::deleteScheduleItems", $this->logContext());
            $service = new LessonScheduleService();
        }

        $result = $service->deleteScheduleItems($dtos);
        
        if (!$result->success) {
            return [
                "status" => "error",
                "msg" => $result->warnings[0] ?? "Program silinirken bir hata oluştu."
            ];
        }

        foreach ($dtos as $dto) {
            ScheduleLogHelper::logAndRecordChange('delete', 'silindi', $dto, null, $isExam);
        }
        
        return [
            "status" => "success",
            "msg" => "Başarıyla silindi.",
        ];
    }

    /**
     * Sınav programı öğelerini kaydeder
     */
    public function saveExamScheduleItems(array $requestData): array
    {
        $items = json_decode($requestData['items'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                "status" => "error",
                "msg" => "Geçersiz veri formatı",
            ];
        }

        $dtos = (new ScheduleItemValidator())->getBatchDTO($items);

        $this->authorizeScheduleItemChanges($dtos);

        $this->logger()->debug("Using ExamScheduleService::saveExamScheduleItems", $this->logContext());
        $service = new ExamScheduleService();
        $createdIds = $service->saveExamScheduleItems($dtos);
        
        $createdItems = [];
        if (!empty($createdIds)) {
            foreach ($createdIds as $groupedIds) {
                foreach ($groupedIds as $ownerType => $ids) {
                    foreach ($ids as $id) {
                        $item = (new ScheduleItem())->find($id);
                        if ($item) {
                            $createdItems[] = $item->getArray();
                        }
                    }
                }
            }
            
            foreach ($dtos as $dto) {
                ScheduleLogHelper::logAndRecordChange('save', 'eklendi/güncellendi', $dto, null, true);
            }
        }

        return [
            "status" => "success",
            "msg" => "Sınav programı başarıyla kaydedildi.",
            "createdIds" => $createdIds,
            "createdItems" => $createdItems,
        ];
    }

    /**
     * Sınav eklenmeden/taşınmadan önce esnek sınav kuralları (günlük sınır, ardışık sınıf çakışması vb.) uyarılarını döner.
     * Engelleyici değildir; yalnızca uyarı mesajları üretir.
     */
    public function checkExamDailyLimit(array $requestData): array
    {
        $items = json_decode($requestData['items'] ?? '[]', true);
        $deletedItems = json_decode($requestData['deleted_items'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                "status" => "error",
                "msg" => "Geçersiz veri formatı",
            ];
        }

        $dtos = (new ScheduleItemValidator())->getBatchDTO($items);
        $deletedDtos = (new ScheduleItemValidator())->getBatchDTO($deletedItems);

        $groups = (new ExamWarningService())->checkGrouped($dtos, $deletedDtos);

        return [
            "status" => "success",
            "warnings" => ExamWarningService::flatten($groups),
            "groups" => $groups,
        ];
    }

    /**
     * Sınav programı öğelerini taşıma isteği (tek işlemde sil ve ekle)
     */
    public function moveExamScheduleItems(array $requestData): array
    {
        $items = json_decode($requestData['items'] ?? '[]', true);
        $deletedItems = json_decode($requestData['deleted_items'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                "status" => "error",
                "msg" => "Geçersiz veri formatı",
            ];
        }

        $dtos = (new ScheduleItemValidator())->getBatchDTO($items);
        $deletedDtos = (new ScheduleItemValidator())->getBatchDTO($deletedItems);

        // Taşınan ve silinen tüm öğelerin ait olduğu her takvim yetkilendirilir (yalnızca ilki değil)
        $this->authorizeScheduleItemChanges(array_merge($dtos, $deletedDtos));

        $this->logger()->debug("Using ExamScheduleService::moveExamScheduleItems", $this->logContext());
        $service = new ExamScheduleService();
        $createdIds = $service->moveExamScheduleItems($dtos, $deletedDtos);
        
        $createdItems = [];
        if (!empty($createdIds)) {
            foreach ($createdIds as $groupedIds) {
                foreach ($groupedIds as $ownerType => $ids) {
                    foreach ($ids as $id) {
                        $item = (new ScheduleItem())->find($id);
                        if ($item) {
                            $createdItems[] = $item->getArray();
                        }
                    }
                }
            }
            
            foreach ($dtos as $index => $dto) {
                $oldDto = $deletedDtos[$index] ?? null;
                ScheduleLogHelper::logAndRecordChange('move', 'taşındı', $dto, $oldDto, true);
            }
        }

        return [
            "status" => "success",
            "createdIds" => $createdIds,
            "items" => $createdItems
        ];
    }



    /**
     * Gözetmenlik/derslik ataması (exam_assignment) olan bir sınav öğesinin bağlı olduğu asıl sınav kaydını döner.
     * Asıl kayıt, sınavın program takvimindeki öğesidir (detail.program_item_id); düzenleme bu kayıt üzerinden yapılır.
     * Kullanıcının asıl kaydın programını güncelleme yetkisi yoksa AuthorizationException fırlatılır.
     *
     * @param array $requestData ['id' => sınav öğesi kimliği]
     * @throws Exception
     */
    public function getExamPrimaryItem(array $requestData): array
    {
        $id = (int) ($requestData['id'] ?? 0);
        $item = $id ? (new ScheduleItem())->find($id) : null;
        if (!$item) {
            throw new Exception("Sınav kaydı bulunamadı.");
        }

        $primary = (new ExamScheduleService())->findPrimaryExamItem($item);
        if (!$primary) {
            throw new Exception("Bu görevin bağlı olduğu asıl sınav kaydı bulunamadı. Sınav programdan silinmiş olabilir; görevi silip sınavı yeniden atayın.");
        }

        $schedule = (new ScheduleRepository())->find($primary->schedule_id);
        if (!$schedule || !ExamType::isExamType($schedule->type)) {
            throw new Exception("Asıl sınav kaydının programı bulunamadı.");
        }
        Gate::authorize(PermissionType::UPDATE->value, clone $schedule, "Bu sınavı düzenleme yetkiniz yok. Sınav, dersin programı üzerinden düzenlenebilir.");

        return [
            "status" => "success",
            "item" => [
                'id'          => (int) $primary->id,
                'schedule_id' => (int) $primary->schedule_id,
                'day_index'   => (int) $primary->day_index,
                'week_index'  => (int) $primary->week_index,
                // İstemci bu kaydı silinecek öğe olarak geri gönderir; doğrulama HH:MM bekler (DB'de HH:MM:SS)
                'start_time'  => substr((string) $primary->start_time, 0, 5),
                'end_time'    => substr((string) $primary->end_time, 0, 5),
                'status'      => $primary->status,
                'data'        => $primary->data,
                'detail'      => $primary->detail,
            ],
        ];
    }

    /**
     * Programı bulup güncelleme yetkisini Policy üzerinden kontrol eder.
     * @throws Exception
     */
    private function authorizeScheduleUpdate(int $scheduleId, string $message): void
    {
        $schedule = (new ScheduleRepository())->find($scheduleId)
            ?: throw new Exception("Program bulunamadı");
        Gate::authorize(PermissionType::UPDATE->value, clone $schedule, $message);
    }

    /**
     * Müsait derslikleri getirir
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function getAvailableClassrooms(array $requestData): array
    {
        $dto = (new ScheduleAvailabilityFilterValidator())->getDTO($requestData, "availableClassrooms");
        $this->authorizeScheduleUpdate($dto->schedule_id, "Uygun derslik listesini almak için yetkiniz yok");
        $service = new AvailabilityService();
        $classrooms = $service->availableClassrooms($dto);
        return [
            'status' => 'success',
            'classrooms' => $classrooms
        ];
    }

    /**
     * Müsait gözetmenleri getirir
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function getAvailableObservers(array $requestData): array
    {
        $dto = (new ScheduleAvailabilityFilterValidator())->getDTO($requestData, "availableObservers");
        $this->authorizeScheduleUpdate($dto->schedule_id, "Uygun gözetmen listesini almak için yetkiniz yok");
        $service = new AvailabilityService();
        $observers = $service->availableObservers($dto);
        return [
            'status' => 'success',
            'observers' => $observers
        ];
    }

    /**
     * Çakışma kontrolü yapar
     * @param array $requestData
     * @return array
     */
    public function checkScheduleCrash(array $requestData): array
    {
        $dto = (new ScheduleConflictFilterValidator())->getDTO($requestData, "checkScheduleCrash");
        $service = new ConflictService();
        $service->checkScheduleCrash($dto);

        return ['status' => 'success'];
    }

    /**
     * ID değerine göre program bilgisini döndürür
     * @param array $requestData
     * @return array
     */
    public function getSchedule(array $requestData): array
    {
        if (key_exists('id', $requestData)) {
            $schedule = (new ScheduleRepository())->find($requestData['id']);
            if ($schedule) {
                Gate::authorize(PermissionType::VIEW->value, $schedule, "Programı görüntüleme yetkiniz yok");
                return [
                    "status" => "success",
                    "schedule" => $schedule->getArray()
                ];
            } else {
                return [
                    "status" => "error",
                    "msg" => "Program bulunamadı"
                ];
            }
        } else {
            return [
                "status" => "error",
                "msg" => "ID belirtilmedi"
            ];
        }
    }

    /**
     * Hoca çakışma durumunu kontrol eder
     * @param array $requestData
     * @return array
     */
    public function checkLecturerSchedule(array $requestData): array
    {
        $dto = (new ScheduleAvailabilityFilterValidator())->getDTO($requestData, "checkLecturerScheduleAction");
        $availability = (new AvailabilityService())->getLecturerAvailability($dto);

        return [
            "status" => "success",
            "msg" => "",
            "unavailableCells" => $availability['unavailableCells'],
            "preferredCells" => $availability['preferredCells']
        ];
    }

    /**
     * Derslik çakışma durumunu kontrol eder
     * @param array $requestData
     * @return array
     */
    public function checkClassroomSchedule(array $requestData): array
    {
        $dto = (new ScheduleAvailabilityFilterValidator())->getDTO($requestData, "checkClassroomScheduleAction");
        $availability = (new AvailabilityService())->getClassroomAvailability($dto);

        return [
            "status" => "success",
            "msg" => "",
            "unavailableCells" => $availability['unavailableCells']
        ];
    }

    /**
     * Program çakışma durumunu kontrol eder
     * @param array $requestData
     * @return array
     */
    public function checkProgramSchedule(array $requestData): array
    {
        $dto = (new ScheduleAvailabilityFilterValidator())->getDTO($requestData, "checkProgramScheduleAction");
        $availability = (new AvailabilityService())->getProgramAvailability($dto);

        return [
            "status" => "success",
            "msg" => "",
            "unavailableCells" => $availability['unavailableCells']
        ];
    }

    /**
     * Excel program dışa aktarma
     * @param array $requestData
     * @throws Exception
     */
    public function exportSchedule(array $requestData): void
    {
        $dto = (new ScheduleExportFilterValidator())->getDTO($requestData, "exportScheduleAction");

        $showOptions = ScheduleExportOptionsDTO::fromArray(array_merge([
            'show_code'       => $dto->show_code ?? true,
            'show_lecturer'   => $dto->show_lecturer ?? true,
            'show_program'    => $dto->show_program ?? true,
            'show_observer'   => $dto->show_observer ?? true,
            'show_internship' => $dto->show_internship ?? true,
        ], GuestScheduleVisibility::exportOptionOverrides($dto->type)));

        $exporter = ExporterFactory::create($dto, 'excel');
        $exporter->export($dto, $showOptions);
    }

    /**
     * ICS program dışa aktarma
     * @param array $requestData
     * @throws Exception
     */
    public function exportScheduleIcs(array $requestData): void
    {
        $dto = (new ScheduleExportFilterValidator())->getDTO($requestData, "exportScheduleIcsAction");

        $showOptions = ScheduleExportOptionsDTO::fromArray(array_merge([
            'show_observer' => $dto->show_observer ?? true,
            'show_program'  => $dto->show_program ?? true,
        ], GuestScheduleVisibility::exportOptionOverrides($dto->type)));

        $exporter = ExporterFactory::create($dto, 'ics');
        $exporter->export($dto, $showOptions);
    }

    /**
     * Liste formatı Excel program dışa aktarma
     * @param array $requestData
     * @throws Exception
     */
    public function exportScheduleList(array $requestData): void
    {
        $dto = (new ScheduleExportFilterValidator())->getDTO($requestData, "exportScheduleAction");

        $showOptions = ScheduleExportOptionsDTO::fromArray(array_merge([
            'show_code'       => $dto->show_code ?? true,
            'show_lecturer'   => $dto->show_lecturer ?? true,
            'show_program'    => $dto->show_program ?? true,
            'show_observer'   => $dto->show_observer ?? true,
            'show_internship' => $dto->show_internship ?? false,
            'hide_titles'     => $dto->hide_titles ?? false,
        ], GuestScheduleVisibility::exportOptionOverrides($dto->type)));

        $exporter = ExporterFactory::create($dto, 'list');
        $exporter->export($dto, $showOptions);
    }

    /**
     * JSON formatı program dışa aktarma
     * @param array $requestData
     * @throws Exception
     */
    public function exportScheduleJson(array $requestData): void
    {
        $dto = (new ScheduleExportFilterValidator())->getDTO($requestData, "exportScheduleAction");

        $showOptions = ScheduleExportOptionsDTO::fromArray(array_merge([
            'show_code'       => $dto->show_code ?? true,
            'show_lecturer'   => $dto->show_lecturer ?? true,
            'show_program'    => $dto->show_program ?? true,
            'show_observer'   => $dto->show_observer ?? true,
            'show_internship' => $dto->show_internship ?? true,
        ], GuestScheduleVisibility::exportOptionOverrides($dto->type)));

        $exporter = ExporterFactory::create($dto, 'json');
        $exporter->export($dto, $showOptions);
    }

    /**
     * Program öğesini kilitler veya kilidini açar.
     */
    public function toggleLockScheduleItem(array $requestData): array
    {
        $this->logger()->info("toggleLockScheduleItem request received", $this->logContext(['request_data' => $requestData]));

        try {
            $dto = (new ToggleLockScheduleItemValidator())->getDTO($requestData);
            
            // Her öğenin ait olduğu program üzerinden yetki kontrolü yap (yalnızca ilki değil)
            $checkedSchedules = [];
            foreach ($dto->ids as $itemId) {
                $item = (new ScheduleItem())->find($itemId);
                if (!$item || in_array($item->schedule_id, $checkedSchedules, true)) {
                    continue;
                }
                $schedule = (new ScheduleRepository())->find($item->schedule_id);
                if ($schedule) {
                    Gate::authorize(PermissionType::MANAGE_LOCK_SCHEDULE_ITEM->value, $schedule);
                }
                $checkedSchedules[] = $item->schedule_id;
            }

            $service = new ScheduleService();
            [$successCount, $finalState] = $service->toggleLockScheduleItems($dto);

            if ($successCount === 0) {
                return ["status" => "error", "msg" => "Öğeler bulunamadı veya güncellenemedi"];
            }

            return [
                "status" => "success",
                "msg" => $successCount > 1 
                    ? "$successCount öğe " . ($finalState ? "kilitlendi" : "kilidi açıldı")
                    : "Öğe " . ($finalState ? "kilitlendi" : "kilidi açıldı"),
                "is_locked" => $finalState
            ];
        } catch (ValidationException $e) {
            $this->logger()->warning("toggleLockScheduleItem validation failed", $this->logContext(['errors' => $e->getValidationErrors()]));
            return ["status" => "error", "msg" => implode(", ", $e->getValidationErrors())];
        } catch (Exception $e) {
            $this->logger()->error("toggleLockScheduleItem failed", $this->logContext(['error' => $e->getMessage()]));
            return ["status" => "error", "msg" => "İşlem sırasında hata oluştu: " . $e->getMessage()];
        }
    }

    /**
     * @throws Exception
     */
    public function togglePublishSchedule(array $requestData): array
    {
        if (!isset($requestData['id'])) {
            return ["status" => "error", "msg" => "Program ID belirtilmedi"];
        }

        $schedule = (new ScheduleRepository())->find($requestData['id']);
        if (!$schedule) {
            return ["status" => "error", "msg" => "Program bulunamadı"];
        }

        Gate::authorize(PermissionType::PUBLISH_SCHEDULE->value, clone $schedule, "Programı yayınlama yetkiniz yok");

        return (new SchedulePublishService())->togglePublish($requestData['id']);
    }

    /**
     * Scope (Birim/Bölüm/Program) bazlı toplu program yayınlama/kaldırma işlemi
     *
     * @throws Exception
     */
    public function bulkPublishByScope(array $requestData): array
    {
        $user = AuthMiddleware::user();
        if (!$user || !Gate::hasAnyPermission($user, PermissionType::PUBLISH_SCHEDULE->value)) {
            throw new AuthorizationException("Ders programı yayınlama yetkiniz yok.");
        }

        $scope = $requestData['scope'] ?? null;
        $scopeId = isset($requestData['scope_id']) ? (int)$requestData['scope_id'] : null;
        
        if (!$scope || !$scopeId) {
            return ["status" => "error", "msg" => "Geçersiz birim/bölüm/program seçimi."];
        }

        $action = isset($requestData['action']) && $requestData['action'] === 'unpublish' ? false : true;

        $result = (new SchedulePublishService())->bulkPublishByScope(
            $scope,
            $scopeId,
            $requestData['semester'] ?? getSettingValue('semester'),
            $requestData['academic_year'] ?? getSettingValue('academic_year'),
            $requestData['type'] ?? '',
            $action,
            $requestData['owner_type_tab'] ?? null
        );

        $count = $result['count'];
        $notifiedCount = $result['notified_users'];
        $crossUnitCount = $result['cross_unit_notified'];
        
        $msg = $action ? "$count adet program başarıyla yayınlandı." : "$count adet program yayından kaldırıldı.";
        if ($action && $notifiedCount > 0) {
            $msg .= " ($notifiedCount hocaya bildirim gönderildi)";
        }
        if ($action && $crossUnitCount > 0) {
            $msg .= " (Farklı birimden $crossUnitCount hocaya bildirim gönderildi)";
        }
        if ($action && ($result['staff_notified'] ?? 0) > 0) {
            $msg .= " (Kadrodaki {$result['staff_notified']} hocaya bildirim gönderildi)";
        }

        $mailDriver = getSettingValue('mail_driver', 'mail', 'log');

        return [
            "status" => "success",
            "msg" => $msg,
            "action" => $action ? 'publish' : 'unpublish',
            "is_test_mode" => ($mailDriver !== 'smtp')
        ];
    }

    /**
     * Değişiklik bildirimi penceresinin kapsamı: sayfada seçili program türü ve dönem.
     *
     * @return array{type?: string, semester?: string, academic_year?: string}
     */
    private function changeScope(array $requestData): array
    {
        $scope = [];
        foreach (['schedule_type' => 'type', 'semester' => 'semester', 'academic_year' => 'academic_year'] as $key => $field) {
            if (is_string($requestData[$key] ?? null) && $requestData[$key] !== '') {
                $scope[$field] = $requestData[$key];
            }
        }
        return $scope;
    }

    /**
     * Bekleyen program değişikliklerini ve etkilenecek öğretim elemanlarını listeler.
     *
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function getPendingScheduleChanges(array $requestData = []): array
    {
        $user = AuthMiddleware::user();
        if (!$user || (!Gate::hasRole($user, 'admin') && !Gate::hasRole($user, 'department_head') && !Gate::hasAnyPermission($user, PermissionType::PUBLISH_SCHEDULE->value))) {
            throw new AuthorizationException("Değişiklik bildirimlerini görüntüleme yetkiniz yok.");
        }

        $lecturers = (new SchedulePublishService())->getPendingChangesGroupedByLecturer($this->changeScope($requestData));
        $totalChanges = array_sum(array_column($lecturers, 'change_count'));

        return [
            "status"          => "success",
            "total_lecturers" => count($lecturers),
            "total_changes"   => $totalChanges,
            "lecturers"       => $lecturers
        ];
    }

    /**
     * @throws Exception
     */
    public function notifyScheduleChanges(array $requestData): array
    {
        $user = AuthMiddleware::user();
        if (!$user || (!Gate::hasRole($user, 'admin') && !Gate::hasRole($user, 'department_head') && !Gate::hasAnyPermission($user, PermissionType::PUBLISH_SCHEDULE->value))) {
            throw new AuthorizationException("Değişiklik bildirimlerini gönderme yetkiniz yok.");
        }

        $lecturerIds = null;
        if (isset($requestData['lecturer_ids']) && is_array($requestData['lecturer_ids'])) {
            $lecturerIds = array_values(array_filter(array_map('intval', $requestData['lecturer_ids'])));
            if (empty($lecturerIds)) {
                return ["status" => "info", "msg" => "Bildirim gönderilecek öğretim elemanı seçilmedi."];
            }
        }

        $notifiedCount = (new SchedulePublishService())->notifyChanges($lecturerIds, $this->changeScope($requestData));
        
        if ($notifiedCount === 0) {
            return ["status" => "info", "msg" => "Bildirilecek değişiklik bulunamadı."];
        }

        return [
            "status" => "success",
            "msg"    => "$notifiedCount hocaya değişiklik bildirimi gönderildi."
        ];
    }

    /**
     * Seçilen kapsam için yayın istatistiklerini getirir
     */
    public function getPublishStatusByScope(array $requestData): array
    {
        $user = AuthMiddleware::user();
        if (!$user || !Gate::hasAnyPermission($user, PermissionType::PUBLISH_SCHEDULE->value)) {
            throw new AuthorizationException("Ders programı durumunu görüntüleme yetkiniz yok.");
        }

        $scope = $requestData['scope'] ?? null;
        $scopeId = isset($requestData['scope_id']) ? (int)$requestData['scope_id'] : null;
        
        if (!$scope || !$scopeId) {
            return ["status" => "error", "msg" => "Geçersiz seçim."];
        }

        $stats = (new SchedulePublishService())->getPublishStatsByScope(
            $scope,
            $scopeId,
            $requestData['semester'] ?? getSettingValue('semester'),
            $requestData['academic_year'] ?? getSettingValue('academic_year'),
            $requestData['type'] ?? '',
            $requestData['owner_type_tab'] ?? null
        );

        return [
            "status" => "success",
            "all_published" => $stats['all_published'],
            "total_count" => $stats['total_count'],
            "published_count" => $stats['published_count'],
            "unpublished_count" => $stats['unpublished_count'],
            "details" => $stats['details'] ?? []
        ];
    }
}