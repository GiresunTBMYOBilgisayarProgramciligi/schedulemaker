<?php

namespace App\Services;

use App\Enums\PermissionType;
use App\Enums\ClassroomType;
use App\Validators\LessonValidator;
use App\Models\Program;
use App\Enums\ExamType;
use App\Enums\LessonType;
use App\Enums\ScheduleItemStatus;
use App\Models\Lesson;
use App\Models\Schedule;
use App\Models\ScheduleItem;
use App\Services\Schedule\ScheduleService;
use App\Services\Schedule\ScheduleSyncService;
use App\Services\Schedule\ExamScheduleService;
use App\Services\Schedule\ConflictService;
use App\Core\Database;
use App\DTOs\CombineLessonDTO;
use App\DTOs\CombineExamLessonDTO;
use App\DTOs\DeleteCombineLessonDTO;

use App\DTOs\ScheduleItemDTO;
use function App\Helpers\getSettingValue;
use function App\Helpers\getSemesterNumbers;
use function App\Helpers\getSuggestedSemesterNo;
use App\Repositories\UserAffiliationRepository;
use App\Repositories\LessonRepository;
use App\Repositories\ScheduleRepository;
use App\Repositories\ScheduleItemRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\LessonAssignmentRepository;
use App\Repositories\LessonCombinationRepository;
use App\Models\LessonCombination;
use App\Core\Gate;
use App\Exceptions\AuthorizationException;
use App\DTOs\LessonDTO;
use App\DTOs\BulkDeleteDTO;
use App\DTOs\BulkUpdateDTO;
use App\DTOs\BulkActionResultDTO;
use App\Enums\OwnerType;
use App\Helpers\TimeHelper;
use App\Exceptions\ScheduleConflictException;
use Exception;


/**
 * Ders yönetimi iş mantığı servisi.
 *
 * Sorumluluklar:
 * - Ders CRUD işlemleri (saveNew, updateLesson)
 * - Child lesson bağlama/kopma işlemleri (combineLesson, deleteParentLesson)
 * - Ders bağlanırken schedule senkronizasyonu
 */
class LessonService extends BaseService
{
    private ScheduleService $scheduleService;

    public function __construct()
    {
        parent::__construct();
        $this->scheduleService = new ScheduleService();
    }
    // ──────────────────────────────────────────
    // CRUD
    // ──────────────────────────────────────────

    /**
     * Yeni ders kaydeder.
     *
     * @param LessonDTO $dto Ders verileri
     * @return int Oluşturulan dersin ID'si
     * @throws Exception Duplicate lesson_code veya kayıt hatası
     */
    public function saveNew(LessonDTO $dto): int
    {
        $this->logger->debug('Yeni ders ekleniyor', $this->logContext(['name' => $dto->name, 'code' => $dto->code ?? null]));

        try {
            return Database::transaction(function () use ($dto) {
                $lesson = new Lesson();
                $lesson->fill($dto->toArray());
                $lesson->create();

                $semester = $dto->semester ?? getSettingValue('semester');
                $academicYear = $dto->academic_year ?? getSettingValue('academic_year');
                if (!empty($dto->lecturer_id) && !empty($semester) && !empty($academicYear)) {
                    (new LessonAssignmentRepository())->upsert(
                        $lesson->id,
                        $dto->lecturer_id,
                        $semester,
                        $academicYear
                    );
                    $this->logger->info('Ders hoca ataması oluşturuldu', $this->logContext([
                        'lesson_id' => $lesson->id,
                        'lecturer_id' => $dto->lecturer_id,
                        'semester' => $semester,
                        'academic_year' => $academicYear
                    ]));
                }

                $this->logger->info('Ders eklendi', $this->logContext([
                    'lesson_id'   => $lesson->id,
                    'lesson_code' => $lesson->code,
                    'lesson_name' => $lesson->name,
                ]));
                return $lesson->id;
            });
        } catch (Exception $e) {
            if ($e->getCode() == '23000') {
                throw new Exception("Bu kodda ders zaten kayıtlı. Lütfen farklı bir kod giriniz.");
            }
            throw new Exception($e->getMessage(), (int) $e->getCode(), $e);
        }

    }

    /**
     * Controller'dan gelen verilerle dersi günceller (Business logic).
     * Hoca sadece kontenjan ve derslik tipi güncelleyebilir.
     *
     * @param int $id Güncellenecek ders ID'si
     * @param LessonDTO $dto Güncelleme verilerini taşıyan DTO
     * @param bool $isLecturerOwnLesson Hoca kendi dersini mi güncelliyor?
     * @return int Güncellenen dersin ID'si
     * @throws Exception
     */
    public function updateLessonData(int $id, LessonDTO $dto, bool $isLecturerOwnLesson): int
    {
        /** @var Lesson $lessonFromDb */
        $lessonFromDb = (new LessonRepository())->findLessonWithDetails($id);
        if (!$lessonFromDb) {
            throw new Exception("Güncellenecek ders bulunamadı.");
        }

        Gate::authorize(PermissionType::UPDATE->value, $lessonFromDb, "Ders güncelleme yetkiniz yok");

        // Güncelleme yetkisi yalnızca dersin hocası olmaktan geliyorsa kısıtlı yol uygulanır
        if (!$isLecturerOwnLesson && !Gate::check('edit_details', $lessonFromDb)) {
            $this->assertOnlyOwnLessonFieldsChanged($lessonFromDb, $dto);
            $isLecturerOwnLesson = true;
        }

        if ($isLecturerOwnLesson) {
            $lessonFromDb->size = (int) ($dto->size ?? $lessonFromDb->size ?? 0);
            if ($dto->classroom_type !== null) {
                $lessonFromDb->classroom_type = (int) $dto->classroom_type;
            }

            return $this->updateLesson($lessonFromDb);
        } else {
            // Bölüm/program değişiyorsa hedefte de yetki aranır (aşağıdaki birleştirme yolu dahil)
            $updated = clone $lessonFromDb;
            $updated->fill($dto->toArray());
            Gate::authorize('relocate', $lessonFromDb, "Dersi seçilen bölüme/programa taşıma yetkiniz yok.", $updated);

            // program_id değişiyorsa, hedef programda aynı code+group_no kombinasyonu var mı kontrol et
            if (!empty($dto->program_id) && $dto->program_id !== $lessonFromDb->program_id) {
                $targetCode    = $dto->code ?? $lessonFromDb->code;
                $targetGroupNo = $dto->group_no ?? $lessonFromDb->group_no;
                /** @var Lesson|null $conflicting */
                $conflicting = (new LessonRepository())->findOneBy([
                    'code'       => $targetCode,
                    'program_id' => $dto->program_id,
                    'group_no'   => $targetGroupNo,
                    'id'         => ['!=' => $lessonFromDb->id],
                ]);
                if ($conflicting) {
                    // Hedef programda çakışan kayıt var: kaynağın verilerini çakışana aktar, kaynağı sil
                    return $this->mergeSourceIntoConflicting($lessonFromDb, $conflicting);
                }
            }

            return $this->transaction(function () use ($lessonFromDb, $dto) {
                $lessonFromDb->fill($dto->toArray());

                if (!empty($dto->lecturer_id)) {
                    $semester = $dto->semester ?? getSettingValue('semester');
                    $academicYear = $dto->academic_year ?? getSettingValue('academic_year');
                    (new LessonAssignmentRepository())->upsert(
                        $lessonFromDb->id,
                        (int) $dto->lecturer_id,
                        $semester,
                        $academicYear
                    );
                    $this->logger->info('Ders hoca ataması güncellendi', $this->logContext([
                        'lesson_id'     => $lessonFromDb->id,
                        'lecturer_id'   => $dto->lecturer_id,
                        'semester'      => $semester,
                        'academic_year' => $academicYear
                    ]));
                } elseif ($dto->unassign_lecturer) {
                    $semester = $dto->semester ?? getSettingValue('semester');
                    $academicYear = $dto->academic_year ?? getSettingValue('academic_year');
                    if (!empty($semester) && !empty($academicYear)) {
                        (new LessonAssignmentRepository())->deleteAssignment(
                            $lessonFromDb->id,
                            $semester,
                            $academicYear
                        );
                        $this->logger->info('Ders hoca ataması kaldırıldı', $this->logContext([
                            'lesson_id'     => $lessonFromDb->id,
                            'semester'      => $semester,
                            'academic_year' => $academicYear
                        ]));
                    }
                }

                return $this->updateLesson($lessonFromDb);
            });
        }
    }



    /**
     * Hocanın kendi dersinde mevcut ve derslik türü dışında bir alanı değiştirmek istemediğini doğrular.
     * İsteği sessizce yok saymak yerine hata verilir; aksi halde kaydedilmeyen değişiklik "başarılı" görünür.
     *
     * @throws AuthorizationException
     */
    private function assertOnlyOwnLessonFieldsChanged(Lesson $lesson, LessonDTO $dto): void
    {
        $changed = false;
        foreach (['code', 'group_no', 'name', 'hours', 'type', 'semester_no', 'department_id', 'program_id', 'building_id'] as $field) {
            $changed = $changed || ($dto->$field !== null && $dto->$field != $lesson->$field);
        }

        if (!$changed && (!empty($dto->lecturer_id) || $dto->unassign_lecturer)) {
            $currentLecturerId = (int) (new LessonAssignmentRepository())->findByLessonAndPeriod(
                (int) $lesson->id,
                $dto->semester ?? getSettingValue('semester'),
                $dto->academic_year ?? getSettingValue('academic_year')
            )?->lecturer_id;
            $changed = (int) $dto->lecturer_id !== $currentLecturerId;
        }

        if ($changed) {
            throw new AuthorizationException("Kendi dersinizde yalnızca mevcut ve derslik türünü değiştirebilirsiniz.");
        }
    }

    /**
     * Mevcut dersi günceller.
     *
     * @param Lesson $lesson Güncellenmiş Lesson nesnesi
     * @return int Dersin ID'si
     * @throws Exception Duplicate lesson_code veya güncelleme hatası
     */
    public function updateLesson(Lesson $lesson): int
    {
        $this->logger->debug('Ders güncelleniyor', $this->logContext([
            'lesson_id'   => $lesson->id,
            'lesson_code' => $lesson->code,
            'lesson_name' => $lesson->name,
        ]));

        try {
            return Database::transaction(function () use ($lesson) {
                $lesson->update();
                // Dersin bölümü/programı değişmiş olabilir; atanan hocaların bağlantıları yeniden hesaplanır
                (new UserAffiliationRepository())->rebuildForLesson((int) $lesson->id);
                $this->logger->info('Ders güncellendi', $this->logContext([
                    'lesson_id'   => $lesson->id,
                    'lesson_code' => $lesson->code,
                    'lesson_name' => $lesson->name,
                ]));
                return $lesson->id;
            });
        } catch (Exception $e) {
            if ($e->getCode() == '23000') {
                throw new Exception("Güncelleme başarısız: Bu ders (aynı kod ve grup no ile) belirtilen programda zaten mevcut olabilir.");
            }
            throw new Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Çakışma durumunda kaynak dersi hedef (çakışan) derse birleştirir.
     *
     * Yapılan işlemler (tek transaction içinde):
     *  1. Çakışan kaydın scalar alanları kaynaktan güncellenir.
     *  2. Kaynak derse ait lesson_assignment'lar çakışan derse upsert edilir.
     *  3. Kaynak dersin birleşik/gruplu sınavlardaki payı ayrılır (diğer derslerin sınavı korunur).
     *  4. Kaynak dersi referans eden lesson_combination satırları çakışan id'sine taşınır.
     *  5. Kaynak dersin kalan schedule kayıtları silinir, ardından kaynak ders silinir.
     *
     * @param Lesson $source     Taşınmak istenen (kaynak) ders
     * @param Lesson $conflicting Hedef programda zaten var olan (çakışan) ders
     * @return int               Güncellenen çakışan dersin ID'si
     * @throws Exception
     */
    private function mergeSourceIntoConflicting(Lesson $source, Lesson $conflicting): int
    {
        $this->logger->debug('Ders birleştirme başlatıldı: kaynak → çakışan', $this->logContext([
            'source_id'      => $source->id,
            'conflicting_id' => $conflicting->id,
        ]));

        Database::transaction(function () use ($source, $conflicting) {
            // 1. Kaynak dersin scalar alanlarını çakışan derse aktar
            //    Unique key alanları (code, group_no, program_id) değiştirilmez.
            $transferFields = ['name', 'size', 'hours', 'type', 'semester_no', 'department_id', 'classroom_type', 'building_id'];
            foreach ($transferFields as $field) {
                if (!is_null($source->$field)) {
                    $conflicting->$field = $source->$field;
                }
            }
            $conflicting->update();

            // 2. Kaynak derse ait lesson_assignment'ları çakışan derse taşı
            $assignmentRepo = new LessonAssignmentRepository();
            $sourceAssignments = $assignmentRepo->findByLesson($source->id);
            foreach ($sourceAssignments as $assignment) {
                $assignmentRepo->upsert(
                    $conflicting->id,
                    $assignment->lecturer_id,
                    $assignment->semester,
                    $assignment->academic_year
                );
            }

            // 3. Kaynak dersin birleşik/gruplu sınavlardaki payını ayır (diğer derslerin sınavı korunur).
            //    Bağlantılar henüz taşınmadan çağrılmalı: kapsam mevcut bağlantılardan hesaplanır; aksi halde
            //    kaynak tek başına sayılır ve wipe kardeş kayıtlarla birleşik sınavın tamamını siler.
            (new ExamScheduleService())->releaseLessonExamsBeforeDelete($source);

            // 4. lesson_combinations: kaynak dersi referans eden kalan satırları çakışan derse yönlendir
            //    (CASCADE DELETE devreye girmeden önce yapılmalı)
            (new LessonCombinationRepository())->transferCombinations($source->id, $conflicting->id);

            // 5. Kalan schedule kayıtlarını temizle ve kaynağı sil
            $this->scheduleService->wipeResourceSchedules('lesson', $source->id);
            (new ScheduleItemRepository())->purgeLessonReferences([(int) $source->id]);
            $affiliationRepo = new UserAffiliationRepository();
            $sourceLecturerIds = $affiliationRepo->lecturerIdsOfLesson((int) $source->id);
            $source->delete();
            // Kaynağın atamaları silindi (CASCADE); hocaların bağlantıları yeniden hesaplanır
            $affiliationRepo->rebuild($sourceLecturerIds);
        });

        $this->logger->info('Ders birleştirme tamamlandı', $this->logContext([
            'source_id'      => $source->id,
            'conflicting_id' => $conflicting->id,
        ]));

        return $conflicting->id;
    }

    /**
     * Dersi sistemden siler.
     * Silme işleminden önce, derse ait tüm program (schedule) kayıtlarını temizler.
     *
     * @param Lesson $lesson Silinecek ders nesnesi
     * @throws Exception
     */
    public function deleteLesson(Lesson $lesson): void
    {
        $lessonContext = [
            'lesson_id'     => $lesson->id,
            'lesson_code'   => $lesson->code,
            'lesson_name'   => $lesson->name,
            'group_no'      => $lesson->group_no,
            'program_id'    => $lesson->program_id,
            'department_id' => $lesson->department_id,
        ];

        $this->logger->debug('Ders siliniyor', $this->logContext($lessonContext));

        try {
            Database::transaction(function () use ($lesson) {
                // 1. Ders birleşik veya gruplu bir sınavın parçasıysa önce yalnızca kendi payı ayrılır; aksi halde
                //    kardeş kayıt silme birleşik sınavın tamamını (üst ders, diğer gruplar dahil) silerdi (#140)
                (new ExamScheduleService())->releaseLessonExamsBeforeDelete($lesson);

                // 2. Derse ait kalan tüm schedule (program) kayıtlarını temizle
                $this->scheduleService->wipeResourceSchedules('lesson', $lesson->id);
                // 2b. Kardeş aramasıyla bulunamayan kayıtlardan da dersin payı çıkarılır (ders başka programa/yarıyıla
                //     taşınmışsa eski programdaki kaydı, staj düzenlemesi öncesinden kalan program kayıtları)
                (new ScheduleItemRepository())->purgeLessonReferences([(int) $lesson->id]);

                // 3. Dersi sil; atamalar CASCADE ile silindiğinden hocaların bağlantıları yeniden hesaplanır
                $affiliationRepo = new UserAffiliationRepository();
                $lecturerIds = $affiliationRepo->lecturerIdsOfLesson((int) $lesson->id);
                $lesson->delete();
                $affiliationRepo->rebuild($lecturerIds);
            });

            $this->logger->info('Ders başarıyla silindi', $this->logContext($lessonContext));
        } catch (Exception $e) {
            $this->logger->error('Ders silinirken hata oluştu', $this->logContext($lessonContext + [
                'error' => $e->getMessage()
            ]));
            throw new Exception("Ders silinirken bir hata oluştu: " . $e->getMessage());
        }
    }

    // ──────────────────────────────────────────
    // Child Lesson Yönetimi
    // ──────────────────────────────────────────

    /**
     * Çocuk dersi üst derse bağlar ve mevcut schedule'ı senkronize eder.
     *
     * @param CombineLessonDTO $dto
     * @throws Exception
     */
    public function combineLesson(CombineLessonDTO $dto): array
    {
        $warnings = [];
        $parentLessonId = $dto->parentId;
        $childLessonId = $dto->childId;
        $slotsToSkip = $dto->getParsedItemsToRemove();

        $this->logger->debug('Ders birleştirme başlatıldı', $this->logContext([
            'parent_id' => $parentLessonId,
            'child_id' => $childLessonId,
        ]));

        Database::transaction(function () use ($parentLessonId, $childLessonId, $slotsToSkip, $dto, &$warnings) {
            // İlişkiler işlem yapılan dönem için yüklenir (sistem ayarındaki dönem farklı olabilir)
            $termOptions = ['semester' => $dto->semester, 'academic_year' => $dto->academicYear];
            $loadLesson = fn(int $id): ?Lesson => (new Lesson())
                ->where(['id' => $id])
                ->with([
                    'parentLesson' => $termOptions + ['with' => ['program']],
                    'childLessons' => $termOptions,
                    'program',
                    'lecturer' => $termOptions
                ])
                ->first();

            /** @var Lesson $parentLesson */
            $parentLesson = $loadLesson($parentLessonId) ?: throw new Exception("Birleştirilecek üst ders bulunamadı");
            /** @var Lesson $childLesson */
            $childLesson = $loadLesson($childLessonId) ?: throw new Exception("Birleştirilecek ders bulunamadı");

            // Kendine bağlama kontrolü
            if ($parentLessonId === $childLessonId) {
                throw new Exception("Bir ders kendisiyle birleştirilemez.");
            }

            // Child zaten başka bir derse bağlıysa hata
            if ($childLesson->parentLesson) {
                throw new Exception(
                    $childLesson->getFullName(addCode: true, addProgram: true)
                    . " zaten "
                    . $childLesson->parentLesson->getFullName(addCode: true, addProgram: true)
                    . " dersine bağlı"
                );
            }

            // Eğer parent kendisi de bir child'sa gerçek ebeveyni kullan (üst dersin üst dersi olamaz).
            // Kök ders aynı ilişkilerle yeniden yüklenir (alt dersleri, hocası).
            if ($parentLesson->parentLesson) {
                $requestedParent = $parentLesson;
                $parentLesson = $loadLesson((int) $parentLesson->parentLesson->id)
                    ?: throw new Exception("Bağlanmak istenilen dersin üst ebeveyni bulunamadı");
                $warnings[] = $this->rootRedirectWarning($requestedParent, $parentLesson, $childLesson, 'ders');
            }
            if ((int) $parentLesson->id === (int) $childLesson->id) {
                throw new Exception("Bir ders kendisiyle birleştirilemez.");
            }

            // Sınav birleştirmeleri gruplu derslerde her zaman ilk grupta tutulur (bkz. combineExamLesson,
            // Lesson::getExamScope). Ders bağı seçilen gruplar arasında, sınav bağları ilk gruplar arasında kurulur.
            $parentExam = $parentLesson->getExamGroupLessons()[0];
            $childExam = $childLesson->getExamGroupLessons()[0];
            // Aynı dersin iki grubu birleştiriliyorsa sınavları zaten ortaktır; sınav bağı kurulmaz.
            $sameExamGroup = (int) $parentExam->id === (int) $childExam->id;

            // Ders birleştirme her sınav türü için de sınav bağlantısı kurar. Üst ders o türde başka bir
            // derse sınav bağlantısıyla bağlıysa (zincir oluşmaması için) child o türün kök dersine bağlanır.
            $examRoots = [];
            foreach ($sameExamGroup ? [] : ExamType::cases() as $examType) {
                $rootId = $parentExam->getExamRootLessonId($examType->value, $dto->semester, $dto->academicYear);
                if ($rootId === (int) $childExam->id) {
                    throw new Exception(
                        $parentLesson->getFullName(addCode: true, addProgram: true) . " " . $examType->label()
                        . " programında zaten " . $childLesson->getFullName(addCode: true, addProgram: true)
                        . " dersine bağlı. Ders birleştirmeden önce bu sınav bağlantısını kaldırın."
                    );
                }
                if ($rootId !== (int) $parentExam->id) {
                    $root = (new Lesson())->where(['id' => $rootId])->with(['program'])->first();
                    if ($root) {
                        $warnings[] = $examType->label() . ": " . $this->rootRedirectWarning($parentLesson, $root, $childLesson, 'sınav');
                    }
                }
                $examRoots[$examType->value] = $rootId;
            }

            // Child (ilk grubu) bir sınav türünde zaten bir derse bağlıysa: aynı köke bağlıysa o tür atlanır,
            // farklı bir derse bağlıysa önce o bağlantı kaldırılmalıdır (unique kısıtı).
            $existingExamLinks = $sameExamGroup ? [] : (new LessonCombination())->get()->where([
                'child_lesson_id' => $childExam->id,
                'type' => ['in' => ExamType::values()],
                'semester' => $dto->semester,
                'academic_year' => $dto->academicYear,
            ])->all();
            foreach ($existingExamLinks as $existingLink) {
                if ((int) $existingLink->parent_lesson_id === $examRoots[$existingLink->type]) {
                    unset($examRoots[$existingLink->type]);
                    continue;
                }
                throw new Exception(
                    $childExam->getFullName(addCode: true, addProgram: true)
                    . " " . (ExamType::tryFrom($existingLink->type)?->label() ?? 'sınav')
                    . " programında başka bir derse bağlı. Ders birleştirmeden önce sınav bağlantısını kaldırın."
                );
            }

            // Saat kontrolü
            if ($parentLesson->hours < $childLesson->hours) {
                throw new Exception(
                    "Üst dersin ({$parentLesson->hours} saat) ders saati, bağlanacak dersten ({$childLesson->hours} saat) az olamaz."
                );
            }

            // Çakışma kontrolü (Parent'ın kopyalanacak slotları child veya alt child'ların programlarında başka bir dersle çakışıyor mu?)
            $this->validateCombinationSlots($parentLesson, $childLesson, $slotsToSkip, $dto->semester, $dto->academicYear);
            foreach ($childLesson->childLessons as $grandChild) {
                $this->validateCombinationSlots($parentLesson, $grandChild, $slotsToSkip, $dto->semester, $dto->academicYear);
            }

            // Bu dönemin programlarını sil (bağlamadan ÖNCE — parent korunur): child'ın ders programı ve
            // bağlanacak türlerde child'ın (ilk grup) sınav programı. Sınav kayıtları kardeşleriyle (grup ve
            // alt dersler dahil) silinir; hepsi aşağıda kök dersin programından yeniden kopyalanır.
            $termFilters = ['semester' => $dto->semester, 'academic_year' => $dto->academicYear];
            $this->scheduleService->wipeResourceSchedules('lesson', $childLesson->id, $termFilters + ['type' => 'lesson']);
            if ($examRoots) {
                $this->scheduleService->wipeResourceSchedules('lesson', $childExam->id, $termFilters + ['type' => ['in' => array_keys($examRoots)]]);
            }
            foreach ($childLesson->childLessons as $grandChild) {
                $this->scheduleService->wipeResourceSchedules('lesson', $grandChild->id, $termFilters + ['type' => 'lesson']);
            }

            // Bağlantıları kur: ders bağı seçilen derslere, sınav bağları ilk gruptan her türün kök dersine
            $combinationRepo = new LessonCombinationRepository();
            $combinationRepo->createLink((int) $parentLesson->id, (int) $childLesson->id, 'lesson', $dto->semester, $dto->academicYear);
            foreach ($examRoots as $type => $rootId) {
                $combinationRepo->createLink($rootId, (int) $childExam->id, $type, $dto->semester, $dto->academicYear);
            }

            // Child'ın alt bağlantılarını yeni köke taşı (zincir oluşmaması için):
            // ders bağları child'dan, sınav bağları child'ın ilk grubundan
            $moved = $combinationRepo->reparentChildrenOf((int) $childLesson->id, ['lesson' => (int) $parentLesson->id], $dto->semester, $dto->academicYear);
            if ($examRoots) {
                $moved += $combinationRepo->reparentChildrenOf((int) $childExam->id, $examRoots, $dto->semester, $dto->academicYear);
            }
            if (!empty($moved)) {
                $movedIds = array_values(array_unique(array_merge(...array_values($moved))));
                $warnings[] = $this->movedChildrenWarning($childLesson, $movedIds);
            }

            // Parent'ın mevcut programları child ve taşınan alt dersler için kopyalanır
            $syncService = new ScheduleSyncService();
            $syncService->syncChildScheduleFromParent($parentLesson, $childLesson, $dto->semester, $dto->academicYear, $slotsToSkip);
            foreach ($moved['lesson'] ?? [] as $grandChildId) {
                $grandChild = (new Lesson())->find($grandChildId);
                if ($grandChild) {
                    $syncService->syncChildScheduleFromParent($parentLesson, $grandChild, $dto->semester, $dto->academicYear, $slotsToSkip);
                }
            }
            foreach ($examRoots as $type => $rootId) {
                $examRoot = (new Lesson())->find($rootId);
                if ($examRoot) {
                    $this->syncExamFromRoot(
                        $examRoot,
                        array_merge([(int) $childExam->id], $moved[$type] ?? []),
                        ExamType::from($type),
                        $dto->semester,
                        $dto->academicYear
                    );
                }
            }

            $this->logger->info('Ders birleştirildi', $this->logContext([
                'parent_id' => $parentLesson->id,
                'child_id' => $childLesson->id,
                'warnings' => $warnings,
            ]));
        });

        return $warnings;
    }

    /**
     * Bağlanmak istenen ders başka bir derse bağlı olduğu için kök derse yönlendirme uyarısı.
     */
    private function rootRedirectWarning(Lesson $requested, Lesson $root, Lesson $child, string $kind): string
    {
        return $requested->getFullName(addCode: true, addProgram: true)
            . " zaten " . $root->getFullName(addCode: true, addProgram: true)
            . " dersine bağlı olduğu için (üst dersin üst dersi olamaz) "
            . $child->getFullName(addCode: true, addProgram: true)
            . " de {$kind} birleştirmesinde " . $root->getFullName(addCode: true, addProgram: true) . " dersine bağlandı.";
    }

    /**
     * Bağlanan dersin alt derslerinin yeni köke taşındığını bildiren uyarı.
     *
     * @param int[] $movedIds
     */
    private function movedChildrenWarning(Lesson $child, array $movedIds): string
    {
        $names = [];
        foreach ((new Lesson())->get()->where(['id' => ['in' => $movedIds]])->with(['program'])->all() as $moved) {
            $names[] = $moved->getFullName(addCode: true, addProgram: true);
        }
        return $child->getFullName(addCode: true, addProgram: true)
            . " dersine bağlı olan dersler de yeni üst derse taşındı: " . implode(', ', $names) . ".";
    }

    /**
     * Child dersin ders (lesson) bağlantısını kaldırır ve bu dönemdeki ders programı kayıtlarını temizler.
     * Sınav bağlantıları ve sınav programları etkilenmez.
     *
     * @param DeleteCombineLessonDTO $dto
     * @throws Exception
     */
    public function deleteParentLesson(DeleteCombineLessonDTO $dto): void
    {
        $lessonId = $dto->id;
        $this->logger->debug('Ders bağlantısı kaldırılıyor', $this->logContext(['lesson_id' => $lessonId]));

        /** @var Lesson $lesson */
        $lesson = (new Lesson())->find($lessonId)
            ?: throw new Exception("Ebeveyni silinecek ders bulunamadı");

        // Yalnızca bu dönemin ders programı temizlenir; sınav bağlantıları ders bağından bağımsızdır ve
        // korunur, bu nedenle sınav programlarına (ve birleşik sınavın kardeş kayıtlarına) dokunulmaz.
        $this->scheduleService->wipeResourceSchedules('lesson', $lessonId, [
            'type' => 'lesson',
            'semester' => $dto->semester,
            'academic_year' => $dto->academicYear,
        ]);

        (new LessonCombinationRepository())->deleteLessonLink($lessonId, $dto->semester, $dto->academicYear);

        $this->logger->info('Ders bağlantısı kaldırıldı', $this->logContext(['lesson_id' => $lessonId]));
    }

    // ──────────────────────────────────────────
    // Sınav Birleştirme (sınav türüne özel)
    // ──────────────────────────────────────────

    /**
     * Dersin verilen sınav türü ve dönemdeki sınav item'larını siler.
     * Diğer sınav türlerinin programlarına dokunulmaz.
     *
     * @throws Exception
     */
    private function wipeExamSchedules(int $lessonId, ExamType $examType, string $semester, string $academicYear): void
    {
        $examSchedules = (new Schedule())->get()->where([
            'owner_type' => OwnerType::LESSON->value,
            'owner_id' => $lessonId,
            'type' => $examType->value,
            'semester' => $semester,
            'academic_year' => $academicYear,
        ])->all();
        foreach ($examSchedules as $examSchedule) {
            $items = (new ScheduleItem())->get()->where(['schedule_id' => $examSchedule->id])->all();
            foreach ($items as $item) {
                $result = $this->scheduleService->deleteScheduleItems([ScheduleItemDTO::fromArray($item->getArray())], false);
                if (!$result->success) {
                    // Kilitli sınav silinemez; devam edilirse ders hem kendi sınavında hem birleşik sınavda kalır
                    throw new Exception("Bağlanacak dersin " . $examType->label() . " kaydı kaldırılamadı: " . implode(' ', $result->errors));
                }
            }
        }
    }

    /**
     * Dersi, gruplu ise ilk grubuyla (en küçük group_no) değiştirip verilen sınav türündeki
     * sınav ilişkileriyle birlikte yükler.
     */
    private function loadExamFirstGroupLesson(int $lessonId, CombineExamLessonDTO $dto): ?Lesson
    {
        $lesson = (new Lesson())->find($lessonId);
        if (!$lesson) {
            return null;
        }
        $firstId = $lesson->getExamGroupLessons()[0]->id;

        return (new Lesson())
            ->where(['id' => $firstId])
            ->with([
                'examParentLesson' => $this->examRelationOptions($dto),
                'examChildLessons' => $this->examRelationOptions($dto),
                'program'
            ])
            ->first();
    }

    private function examRelationOptions(CombineExamLessonDTO $dto): array
    {
        return ['semester' => $dto->semester, 'academic_year' => $dto->academicYear, 'exam_type' => $dto->examType->value];
    }

    /**
     * Sınavları DTO'daki türde, istenmişse (alsoMakeup) finalle birlikte bütünlemede de birleştirir.
     * Bütünlemedeki bir engel (çakışma, başka derse bağlı olma vb.) final birleştirmesini geri almaz; uyarı olarak döner.
     *
     * @return array{combined: ExamType[], warnings: string[]}
     * @throws Exception
     */
    public function combineExamLessons(CombineExamLessonDTO $dto): array
    {
        $combined = [$dto->examType];
        $warnings = $this->combineExamLesson($dto);

        if ($dto->alsoMakeup && $dto->examType === ExamType::FINAL) {
            $makeup = ExamType::MAKEUP;
            try {
                $makeupWarnings = $this->combineExamLesson(
                    new CombineExamLessonDTO($dto->parentId, $dto->childId, $makeup, $dto->semester, $dto->academicYear)
                );
                $combined[] = $makeup;
                $warnings = array_merge($warnings, array_map(fn(string $w) => $makeup->label() . ': ' . $w, $makeupWarnings));
            } catch (Exception $e) {
                $this->logger->warning('Bütünleme birleştirilemedi: ' . $e->getMessage(), $this->logContext($dto->toArray()));
                $warnings[] = $makeup->label() . ' birleştirilemedi: ' . $e->getMessage();
            }
        }

        return ['combined' => $combined, 'warnings' => $warnings];
    }

    /**
     * Birleştirme sonunda hep üst dersin sınavı kalır; bağlanan dersin kaldırılan sınavı ve yetmeyen salonlar bildirilir.
     *
     * @param array $removedSlots Bağlanan dersin birleştirmeden önceki sınav saatleri (Lesson::examSlotsOf)
     * @return string[]
     * @throws Exception
     */
    private function combinedExamWarnings(Lesson $parentLesson, Lesson $childLesson, array $removedSlots, CombineExamLessonDTO $dto): array
    {
        $type = $dto->examType->value;
        $labels = fn(array $slots) => implode(', ', array_map(fn(array $slot) => TimeHelper::examSlotLabel($type, $slot), $slots));
        /** @var Lesson $root */
        $root = (new Lesson())->find($parentLesson->id);
        $isComplete = $root->IsScheduleComplete($type, $dto->semester, $dto->academicYear);
        $rootName = $parentLesson->getFullName(addCode: true, addProgram: true);
        $childName = $childLesson->getFullName(addCode: true, addProgram: true);

        $warnings = [];
        if ($removedSlots && !$root->exam_slots) {
            $warnings[] = "{$childName} dersinin {$labels($removedSlots)} sınavı kaldırıldı. {$rootName} dersinin sınavı henüz"
                . " programa konmadığı için birleşik sınavı yeniden yerleştirin.";
        } elseif ($removedSlots && $removedSlots !== $root->exam_slots) {
            $warnings[] = "{$childName} dersinin {$labels($removedSlots)} sınavı kaldırıldı; {$rootName} dersinin"
                . " {$labels($root->exam_slots)} sınavı geçerli.";
        }
        if ($root->exam_slots && !$isComplete) {
            $warnings[] = "Salonlar {$root->remaining_size} kişi eksik. Sınav programındaki ders listesinden \"Salon ekle\" ile tamamlayın.";
        }

        return $warnings;
    }

    /**
     * Sınav için dersleri yalnızca DTO'daki sınav türünde birleştirir.
     * Ders programını ve diğer sınav türlerini etkilemez, sadece o sınav türünün programında ortak sınav grubu oluşturur.
     * Hoca kısıtı yoktur — farklı hocaların dersleri birleştirilebilir.
     *
     * @param CombineExamLessonDTO $dto
     * @throws Exception
     */
    public function combineExamLesson(CombineExamLessonDTO $dto): array
    {
        $warnings = [];
        $parentLessonId = $dto->parentId;
        $childLessonId = $dto->childId;

        $this->logger->debug('Sınav birleştirme başlatıldı', $this->logContext([
            'parent_id' => $parentLessonId,
            'child_id' => $childLessonId,
            'exam_type' => $dto->examType->value,
        ]));

        Database::transaction(function () use ($parentLessonId, $childLessonId, $dto, &$warnings) {
            // Gruplu derslerde bağlama her zaman ilk gruba yapılır (alt gruplara bağlanmaz)
            $parentLesson = $this->loadExamFirstGroupLesson($parentLessonId, $dto)
                ?: throw new Exception("Birleştirilecek üst ders bulunamadı");
            $childLesson = $this->loadExamFirstGroupLesson($childLessonId, $dto)
                ?: throw new Exception("Birleştirilecek ders bulunamadı");
            $parentLessonId = $parentLesson->id;
            $childLessonId = $childLesson->id;

            // Kendine bağlama kontrolü
            if ($parentLessonId === $childLessonId) {
                throw new Exception("Bir ders kendisiyle birleştirilemez.");
            }

            // Child zaten bu türde bir sınav ebeveynine bağlıysa hata (bir dersin her türde tek üst dersi olur)
            if ($childLesson->examParentLesson) {
                $childName = $childLesson->getFullName(addCode: true, addProgram: true);
                $currentRoot = (new Lesson())->where(['id' => $childLesson->examParentLesson->id])->with(['program'])->first()
                    ?: $childLesson->examParentLesson;
                $currentRootName = $currentRoot->getFullName(addCode: true, addProgram: true);
                $targetRootId = (int) ($parentLesson->examParentLesson->id ?? $parentLesson->id);
                if ((int) $currentRoot->id === $targetRootId) {
                    throw new Exception(
                        "{$childName} zaten " . $dto->examType->label() . " programında {$currentRootName} ile birleştirilmiş."
                    );
                }
                throw new Exception(
                    "{$childName} " . $dto->examType->label() . " programında {$currentRootName} dersine bağlı."
                    . " Bu sınavları birleştirmek için {$childName} yerine {$currentRootName} dersini bağlayın"
                    . " (bunu {$currentRootName} dersinin sayfasındaki Sınav Birleştir penceresinden de yapabilirsiniz)"
                    . " (ona bağlı dersler de birlikte taşınır) ya da önce {$childName} dersinin bu sınav bağını kaldırın."
                );
            }

            // Üst dersin üst dersi olamaz: parent bu sınav türünde başka bir derse bağlıysa child o kök derse bağlanır
            if ($parentLesson->examParentLesson) {
                $requestedParent = (new Lesson())->where(['id' => $parentLesson->id])->with(['program'])->first() ?: $parentLesson;
                $parentLesson = (new Lesson())->where(['id' => $parentLesson->examParentLesson->id])->with(['program'])->first()
                    ?: throw new Exception("Bağlanmak istenilen dersin sınav üst ebeveyni bulunamadı");
                if ((int) $parentLesson->id === (int) $childLesson->id) {
                    throw new Exception(
                        $requestedParent->getFullName(addCode: true, addProgram: true) . " zaten "
                        . $dto->examType->label() . " programında " . $childLesson->getFullName(addCode: true, addProgram: true)
                        . " dersine bağlı."
                    );
                }
                $warnings[] = $this->rootRedirectWarning($requestedParent, $parentLesson, $childLesson, $dto->examType->label());
            }

            $removedSlots = Lesson::examSlotsOf($childLesson->getExamItems($dto->examType->value, $dto->semester, $dto->academicYear));

            // Child'ın bu sınav türündeki mevcut sınav schedule'larını temizle (alt dersleri ve grup kardeşleri dahil;
            // hepsi aşağıda yeni kök dersin programından yeniden kopyalanır)
            $this->wipeExamSchedules($childLesson->id, $dto->examType, $dto->semester, $dto->academicYear);

            // Sınav birleştirme bağlantısını kur
            $combinationRepo = new LessonCombinationRepository();
            $combinationRepo->createExamLink(
                $parentLesson->id,
                $childLesson->id,
                $dto->examType,
                $dto->semester,
                $dto->academicYear
            );

            // Child'ın bu türdeki alt derslerini de (zincir oluşmaması için) kök derse taşı
            $moved = $combinationRepo->reparentChildrenOf(
                $childLesson->id,
                [$dto->examType->value => (int) $parentLesson->id],
                $dto->semester,
                $dto->academicYear
            );
            $movedIds = $moved[$dto->examType->value] ?? [];
            if ($movedIds) {
                $warnings[] = $this->movedChildrenWarning($childLesson, $movedIds);
            }

            // Kök dersin bu türdeki mevcut programı child, taşınan alt dersler ve grup kardeşleri için kopyalanır
            $this->syncExamFromRoot($parentLesson, array_merge([(int) $childLesson->id], $movedIds), $dto->examType, $dto->semester, $dto->academicYear);
            array_push($warnings, ...$this->combinedExamWarnings($parentLesson, $childLesson, $removedSlots, $dto));

            $this->logger->info(sprintf(
                '%s birleştirildi: "%s" dersi "%s" dersine bağlandı.',
                $dto->examType->label(),
                $childLesson->getFullName(addCode: true, addProgram: true),
                $parentLesson->getFullName(addCode: true, addProgram: true)
            ), $this->logContext([
                'parent_id'     => $parentLesson->id,
                'parent_name'   => $parentLesson->getFullName(addCode: true, addProgram: true),
                'child_id'      => $childLesson->id,
                'child_name'    => $childLesson->getFullName(addCode: true, addProgram: true),
                'exam_type'     => $dto->examType->value,
                'semester'      => $dto->semester,
                'academic_year' => $dto->academicYear,
                'warnings'      => $warnings,
            ]));
        });

        return $warnings;
    }

    /**
     * Kök dersin verilen sınav türündeki programını, bağlanan derslere ve onların grup kardeşlerine kopyalar.
     * (saveExamScheduleItems kapsamı Lesson::getExamScope ile aynı: bağlı derslerin grup kardeşleri de sınavdadır.)
     *
     * @param int[] $lessonIds Köke bağlanan dersler (ilk gruplar)
     * @throws Exception
     */
    private function syncExamFromRoot(Lesson $root, array $lessonIds, ExamType $examType, string $semester, string $academicYear): void
    {
        $syncService = new ScheduleSyncService();
        $synced = [];
        foreach ($lessonIds as $lessonId) {
            $lesson = (new Lesson())->find($lessonId);
            if (!$lesson) {
                continue;
            }
            foreach ($lesson->getExamGroupLessons() as $member) {
                if (isset($synced[(int) $member->id]) || (int) $member->id === (int) $root->id) {
                    continue;
                }
                $synced[(int) $member->id] = true;
                $syncService->syncExamChildFromParent($root, $member, [$examType], $semester, $academicYear);
            }
        }
    }

    /**
     * Sınav birleştirme bağlantısını yalnızca DTO'daki sınav türü için kaldırır.
     * Ders programını ve diğer sınav türlerindeki bağlantı/programları etkilemez; o sınav türünde
     * yalnızca bağı kesilen dersin kendi kayıtları silinir, birleşik sınavın geri kalanı korunur (#140).
     *
     * @param DeleteCombineLessonDTO $dto
     * @throws Exception
     */
    public function deleteExamParentLesson(DeleteCombineLessonDTO $dto): void
    {
        $lessonId = $dto->id;
        $examType = $dto->examType ?? throw new Exception("Bağlantısı kaldırılacak sınav türü belirtilmemiş");
        $this->logger->debug('Sınav birleştirme bağlantısı kaldırılıyor', $this->logContext([
            'lesson_id' => $lessonId,
            'exam_type' => $examType->value,
        ]));

        /** @var Lesson $lesson */
        $lesson = (new Lesson())->find($lessonId)
            ?: throw new Exception("Sınav ebeveyni silinecek ders bulunamadı");
        // Gruplu derslerde sınav bağlantısı ilk grupta tutulur
        $lesson = $lesson->getExamGroupLessons()[0];

        // Ders bu türde gerçekten bir derse bağlı (alt ders) olmalı; aksi halde kök dersin kendi
        // sınavı ayrılır ve birleşik sınav bozulur (eski sayfa / elle gönderilen istek)
        $link = (new LessonCombination())->get()->where([
            'child_lesson_id' => $lesson->id,
            'type' => $examType->value,
            'semester' => $dto->semester,
            'academic_year' => $dto->academicYear,
        ])->first();
        if (!$link) {
            throw new Exception(
                $lesson->getFullName(addCode: true) . " " . $examType->label() . " programında bir derse bağlı değil."
            );
        }

        Database::transaction(function () use ($lesson, $examType, $dto) {
            // Yalnızca ayrılan dersin kendi sınav kayıtları kaldırılır; üst ders ve diğer bağlı derslerin
            // birleşik sınavı (derslik/gözetmen kayıtlarıyla) korunur. Bağlantı silinmeden önce çağrılmalı.
            (new ExamScheduleService())->detachLessonFromCombinedExam($lesson, $examType, $dto->semester, $dto->academicYear);
            (new LessonCombinationRepository())->deleteExamLink($lesson->id, $examType, $dto->semester, $dto->academicYear);
        });

        $parentLesson = (new Lesson())->where(['id' => $link->parent_lesson_id])->with(['program'])->first();
        $childLesson = (new Lesson())->where(['id' => $lesson->id])->with(['program'])->first();
        $this->logger->info(sprintf(
            '%s bağı kaldırıldı: "%s" dersi "%s" dersinden ayrıldı.',
            $examType->label(),
            $childLesson?->getFullName(addCode: true, addProgram: true),
            $parentLesson?->getFullName(addCode: true, addProgram: true)
        ), $this->logContext([
            'lesson_id' => $lessonId,
            'parent_id' => $link->parent_lesson_id,
            'exam_type' => $examType->value,
        ]));
    }

    /**
     * Ders birleştirme önizleme — DB değişikliği yapmaz.
     * Saat farkı varsa parent'ın schedule item'larını bireysel saat dilimleri olarak döner.
     *
     * @param CombineLessonDTO $dto
     * @return array
     * @throws Exception
     */
    public function previewCombineLesson(CombineLessonDTO $dto): array
    {
        if (!$dto->parentId || !$dto->childId) {
            throw new Exception("Birleştirmek için dersler belirtilmemiş");
        }

        $parentLesson = (new Lesson())->find($dto->parentId)
            ?: throw new Exception("Üst ders bulunamadı");
        $childLesson = (new Lesson())->find($dto->childId)
            ?: throw new Exception("Bağlanacak ders bulunamadı");
        $semester = $dto->semester !== '' ? $dto->semester : getSettingValue('semester');
        $academicYear = $dto->academicYear !== '' ? $dto->academicYear : getSettingValue('academic_year');

        // Parent'ın ders programı var mı?
        $parentSchedule = (new ScheduleRepository())->findLessonScheduleWithItems((int) $parentLesson->id, $semester, $academicYear);

        $duration = (int) getSettingValue('duration', 'lesson', 50); // dakika
        $break = (int) getSettingValue('break', 'lesson', 10);    // dakika

        $slots = [];
        if ($parentSchedule && !empty($parentSchedule->items)) {
            foreach ($parentSchedule->items as $item) {
                if (in_array($item->status, [ScheduleItemStatus::UNAVAILABLE->value, ScheduleItemStatus::PREFERRED->value])) {
                    continue;
                }
                $start = \DateTime::createFromFormat('H:i:s', $item->start_time)
                    ?: \DateTime::createFromFormat('H:i', $item->start_time);
                if (!$start)
                    continue;

                // İtem kaç saat içeriyor?
                $slotStart = clone $start;
                $slotIndex = 0;

                // Saatleri tek tek üret: süre+mola adımlarıyla
                while (true) {
                    $slotEnd = clone $slotStart;
                    $slotEnd->modify("+{$duration} minutes");

                    $slots[] = [
                        'id' => "{$item->id}_{$slotIndex}",
                        'item_id' => $item->id,
                        'slot_index' => $slotIndex,
                        'day_name' => Schedule::getdayName("day{$item->day_index}"),
                        'day_index' => $item->day_index,
                        'start_time' => $slotStart->format('H:i'),
                        'end_time' => $slotEnd->format('H:i'),
                    ];

                    // Bir sonraki slot başlangıcı: mola ekle
                    $slotStart = clone $slotEnd;
                    $slotStart->modify("+{$break} minutes");
                    $slotIndex++;

                    // Item'in bitiş saatini geçti mi? (mola süresini tolere et)
                    $itemEnd = \DateTime::createFromFormat('H:i:s', $item->end_time)
                        ?: \DateTime::createFromFormat('H:i', $item->end_time);
                    if (!$itemEnd || $slotStart >= $itemEnd)
                        break;
                }
            }
        }

        // Çakışmaları denetle (child dersin programında bu slotlarda başka ders var mı?)
        $targetSchedule = null;
        if ($childLesson->program_id && $childLesson->semester_no) {
            $targetSchedule = (new Schedule())->get()->where([
                'owner_type'    => OwnerType::PROGRAM->value,
                'owner_id'      => $childLesson->program_id,
                'semester_no'   => $childLesson->semester_no,
                'semester'      => $semester,
                'academic_year' => $academicYear,
                'type'          => 'lesson',
            ])->first();
        }

        $conflictService = new ConflictService();
        $conflictingSlots = [];
        foreach ($slots as &$slot) {
            if (!$targetSchedule) {
                $slot['has_conflict'] = false;
                continue;
            }

            $dto = new ScheduleItemDTO(
                scheduleId: (int)$targetSchedule->id,
                dayIndex: (int)$slot['day_index'],
                weekIndex: 0,
                startTime: $slot['start_time'],
                endTime: $slot['end_time'],
                status: ScheduleItemStatus::SINGLE->value,
                data: [['lesson_id' => $childLesson->id]]
            );

            try {
                $conflictService->checkScheduleCrash([
                    'items' => [$dto->toArray()]
                ]);
                $slot['has_conflict'] = false;
            } catch (Exception $e) {
                $slot['has_conflict'] = true;
                $slot['conflict_reason'] = $e->getMessage();
                $conflictingSlots[] = $slot;
            }
        }
        unset($slot);

        $hoursDiff = $parentLesson->hours - $childLesson->hours;

        // Eğer saat farkı yoksa (tüm slotlar aktarılacaksa) ve en az bir slot çakışıyorsa birleştirmeyi engelle
        if ($hoursDiff <= 0) {
            if (!empty($conflictingSlots)) {
                $c = $conflictingSlots[0];
                throw new ScheduleConflictException(
                    "Ders programında çakışma tespit edildi: " . $c['conflict_reason'] . " Dersler birleştirilemez."
                );
            }
            return ['needs_confirmation' => false];
        }

        // Saat farkı varsa: Kullanıcı $hoursDiff kadar slot seçecek (kopyalanmayacak olanlar).
        // Eğer çakışmayan slot sayısı child dersin saati için yetersizse kaçınılmaz çakışma vardır!
        $nonConflictingCount = count($slots) - count($conflictingSlots);
        if ($nonConflictingCount < $childLesson->hours && !empty($conflictingSlots)) {
            $c = $conflictingSlots[0];
            throw new ScheduleConflictException(
                "Ders programında çakışma tespit edildi: " . $c['conflict_reason'] . " " .
                "Kalan uygun saatler bağlanacak dersin süresini ({$childLesson->hours} saat) karşılamadığından dersler birleştirilemez."
            );
        }

        if (empty($slots)) {
            return ['needs_confirmation' => false];
        }

        // Gün ve saate göre sırala
        usort($slots, fn($a, $b) => $a['day_index'] <=> $b['day_index'] ?: $a['start_time'] <=> $b['start_time']);

        // Sıralanmış slotlara saat numarası ver
        foreach ($slots as $index => &$slot) {
            $slot['slot_number'] = $index + 1;
            $slot['slot_name'] = "{$slot['day_name']} {$slot['start_time']} – {$slot['end_time']}";
            if (!empty($slot['has_conflict'])) {
                $slot['slot_name'] .= " ({$slot['conflict_reason']})";
            }
        }
        unset($slot);

        return [
            'needs_confirmation' => true,
            'hours_diff' => $hoursDiff,
            'parent_hours' => $parentLesson->hours,
            'child_hours' => $childLesson->hours,
            'items' => $slots,
        ];
    }


    /**
     * Parent dersten child derse aktarılacak slotların child programında çakışma yaratıp yaratmadığını doğrular.
     * Çakışma varsa ScheduleConflictException fırlatır.
     *
     * @param Lesson $parentLesson
     * @param Lesson $childLesson
     * @param array $slotsToSkip
     * @param string $semester
     * @param string $academicYear
     * @throws ScheduleConflictException
     */
    public function validateCombinationSlots(
        Lesson $parentLesson,
        Lesson $childLesson,
        array $slotsToSkip,
        string $semester,
        string $academicYear
    ): void {
        $parentSchedule = (new ScheduleRepository())->findLessonScheduleWithItems((int) $parentLesson->id, $semester, $academicYear);
        if (!$parentSchedule || empty($parentSchedule->items)) {
            return;
        }

        $targetSchedule = null;
        if ($childLesson->program_id && $childLesson->semester_no) {
            $targetSchedule = (new Schedule())->get()->where([
                'owner_type'    => OwnerType::PROGRAM->value,
                'owner_id'      => $childLesson->program_id,
                'semester_no'   => $childLesson->semester_no,
                'semester'      => $semester,
                'academic_year' => $academicYear,
                'type'          => 'lesson',
            ])->first();
        }
        $conflictService = new ConflictService();

        $duration = (int) getSettingValue('duration', 'lesson', 50);
        $break = (int) getSettingValue('break', 'lesson', 10);

        foreach ($parentSchedule->items as $item) {
            if (in_array($item->status, [ScheduleItemStatus::UNAVAILABLE->value, ScheduleItemStatus::PREFERRED->value])) {
                continue;
            }

            $skippedSlots = $slotsToSkip[$item->id] ?? [];

            $start = \DateTime::createFromFormat('H:i:s', $item->start_time)
                ?: \DateTime::createFromFormat('H:i', $item->start_time);
            if (!$start) {
                continue;
            }

            $slotStart = clone $start;
            $slotIndex = 0;

            while (true) {
                $slotEnd = clone $slotStart;
                $slotEnd->modify("+{$duration} minutes");

                if (!in_array($slotIndex, $skippedSlots)) {
                    $startTime = $slotStart->format('H:i');
                    $endTime = $slotEnd->format('H:i');

                    if ($targetSchedule) {
                        $dto = new ScheduleItemDTO(
                            scheduleId: (int)$targetSchedule->id,
                            dayIndex: (int)$item->day_index,
                            weekIndex: 0,
                            startTime: $startTime,
                            endTime: $endTime,
                            status: ScheduleItemStatus::SINGLE->value,
                            data: [['lesson_id' => $childLesson->id]]
                        );

                        try {
                            $conflictService->checkScheduleCrash([
                                'items' => [$dto->toArray()]
                            ]);
                        } catch (Exception $e) {
                            throw new ScheduleConflictException(
                                "Ders programında çakışma tespit edildi: " . $e->getMessage() . " Dersler birleştirilemez.",
                                null,
                                $targetSchedule
                            );
                        }
                    }
                }

                $slotStart = clone $slotEnd;
                $slotStart->modify("+{$break} minutes");
                $slotIndex++;

                $itemEnd = \DateTime::createFromFormat('H:i:s', $item->end_time)
                    ?: \DateTime::createFromFormat('H:i', $item->end_time);
                if (!$itemEnd || $slotStart >= $itemEnd) {
                    break;
                }
            }
        }
    }

    // ──────────────────────────────────────────
    // Toplu İşlemler
    // ──────────────────────────────────────────

    /**
     * Birden fazla dersi toplu siler.
     *
     * @param BulkDeleteDTO|array $dtoOrIds
     * @return BulkActionResultDTO
     */
    public function bulkDelete(BulkDeleteDTO|array $dtoOrIds): BulkActionResultDTO
    {
        $dto = $dtoOrIds instanceof BulkDeleteDTO ? $dtoOrIds : new BulkDeleteDTO(ids: array_map('intval', (array)$dtoOrIds));
        $this->logger->debug('Toplu ders silme başlatıldı', $this->logContext(['ids' => $dto->ids]));

        $success = [];
        $failed = [];

        foreach ($dto->ids as $id) {
            try {
                $lesson = (new Lesson())->find($id);
                if (!$lesson) {
                    $failed[$id] = "Ders bulunamadı.";
                    continue;
                }

                if (!Gate::check(PermissionType::DELETE->value, $lesson)) {
                    $failed[$id] = "Silme yetkiniz yok.";
                    continue;
                }

                $this->deleteLesson($lesson);
                $success[] = $id;
            } catch (Exception $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        $this->logger->info('Toplu ders silme tamamlandı', $this->logContext([
            'success_count' => count($success),
            'failed_count'  => count($failed)
        ]));

        return new BulkActionResultDTO(success: $success, failed: $failed);
    }

    /**
     * Birden fazla dersi toplu günceller.
     *
     * @param BulkUpdateDTO|array $dtoOrIds
     * @param array<string, mixed> $fields
     * @return BulkActionResultDTO
     */
    public function bulkUpdate(BulkUpdateDTO|array $dtoOrIds, array $fields = []): BulkActionResultDTO
    {
        $dto = $dtoOrIds instanceof BulkUpdateDTO
            ? $dtoOrIds
            : new BulkUpdateDTO(ids: array_map('intval', (array)$dtoOrIds), fields: $fields);

        $this->logger->debug('Toplu ders güncelleme başlatıldı', $this->logContext(['ids' => $dto->ids, 'fields' => $dto->fields]));

        $success = [];
        $failed = [];

        foreach ($dto->ids as $id) {
            try {
                // Toplu düzenlemede tüm yetki ve ilişkili tablo (LessonAssignment vb) kontrollerini 
                // tekil güncelleme yapan updateLessonData metodu üzerinden yürüt.
                $lessonDto = LessonDTO::fromArray($dto->fields);
                $this->updateLessonData($id, $lessonDto, false);
                $success[] = $id;
            } catch (Exception $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        $this->logger->info('Toplu ders güncelleme tamamlandı', $this->logContext([
            'success_count' => count($success),
            'failed_count'  => count($failed)
        ]));

        return new BulkActionResultDTO(success: $success, failed: $failed);
    }

    /**
     * Seçilen programa, döneme ve akademik yıla ait dersleri hoca atamalarıyla birlikte getirir.
     *
     * @param int $programId
     * @param string $semester
     * @param string $academicYear
     * @return Lesson[]
     * @throws Exception
     */
    public function getLessonsByProgramAndPeriod(int $programId, string $semester, string $academicYear, ?int $totalSemesters = null): array
    {
        $totalSemesters ??= (new ProgramRepository())->getProgramTotalSemesters($programId);
        $validSemesters = getSemesterNumbers($semester, $totalSemesters, (new ProgramRepository())->rotatesSemesters($programId));

        return (new LessonRepository())->getLessonsByProgramAndSemesters($programId, $validSemesters, $semester, $academicYear);
    }

    public static function isActiveTerm(string $semester, string $academicYear): bool
    {
        return $semester === getSettingValue('semester') && $academicYear === getSettingValue('academic_year');
    }

    /**
     * Mevcut, saat, tür, yarıyıl, derslik türü ve bina dersin kendisinde tutulur, yani bütün dönemlerde ortaktır. Etkin
     * olmayan dönemin ataması kaydedilirken yalnızca hoca yazılır; aksi halde sürmekte olan dönemin sınav ve ders
     * programı değişir. Ortak alan değiştirilmek istenmişse sessizce yok sayılmaz, hata verilir.
     *
     * @param array $data Ders atama isteği (id, semester, academic_year ve alanlar)
     * @throws Exception
     */
    public function limitToLecturerForOtherTerm(array $data): array
    {
        $semester = trim((string) ($data['semester'] ?? '')) ?: (string) getSettingValue('semester');
        $academicYear = trim((string) ($data['academic_year'] ?? '')) ?: (string) getSettingValue('academic_year');
        /** @var Lesson|null $lesson */
        $lesson = self::isActiveTerm($semester, $academicYear) ? null : (new LessonRepository())->find((int) ($data['id'] ?? 0));
        if (!$lesson) {
            return $data;
        }

        $shown = getSuggestedSemesterNo((int) $lesson->semester_no, $semester, $lesson->program_id && (new ProgramRepository())->rotatesSemesters((int) $lesson->program_id));
        foreach (['size', 'hours', 'type', 'classroom_type', 'building_id', 'semester_no'] as $field) {
            $value = $data[$field] ?? '';
            $allowed = $field === 'semester_no' ? [(int) $lesson->semester_no, $shown] : [(int) $lesson->$field];
            if ($value !== '' && !in_array((int) $value, $allowed, true)) {
                throw new Exception("{$lesson->getFullName(addCode: true)}: $academicYear $semester etkin dönem olmadığı için yalnızca öğretim elemanı değiştirilebilir. Sayfayı yenileyip tekrar deneyin.");
            }
        }

        // unassign_lecturer hocanın boş gönderilmesinden anlaşılır, bkz. LessonValidator
        return array_intersect_key($data, array_flip(['id', 'lecturer_id', 'unassign_lecturer']))
            + ['size' => (int) $lesson->size, 'semester' => $semester, 'academic_year' => $academicYear];
    }

    /**
     * UBS tablosundan gelen tek bir dersi kaydeder veya günceller.
     *
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function saveUbsLessonItem(array $data): array
    {
        $programId = (int)($data['program_id'] ?? 0);
        if ($programId <= 0) {
            throw new Exception("Geçerli bir program seçilmelidir.");
        }

        /** @var Program|null $program */
        $program = (new ProgramRepository())->find($programId);
        if (!$program) {
            throw new Exception("Program bulunamadı.");
        }

        $lessonId = !empty($data['lesson_id']) ? (int)$data['lesson_id'] : null;
        $semester = trim((string)($data['semester'] ?? getSettingValue('semester')));
        $academicYear = trim((string)($data['academic_year'] ?? getSettingValue('academic_year')));
        $lecturerId = !empty($data['lecturer_id']) ? (int)$data['lecturer_id'] : null;

        if ($lessonId) {
            /** @var Lesson|null $lesson */
            $lesson = (new Lesson())->find($lessonId);
            if (!$lesson) {
                throw new Exception("Güncellenecek ders bulunamadı (ID: {$lessonId}).");
            }

            Gate::authorize(PermissionType::UPDATE->value, $lesson, "Bu dersi güncelleme yetkiniz yok.");

            if (!self::isActiveTerm($semester, $academicYear)) {
                $data = $this->limitToLecturerForOtherTerm(['id' => $lessonId, 'semester' => $semester, 'academic_year' => $academicYear] + $data);
            }

            // Mevcut dersi güncelle
            $lessonData = [
                'id'             => $lesson->id,
                'code'           => strtoupper(trim((string)($data['code'] ?? $lesson->code))),
                'group_no'       => isset($data['group_no']) ? (int)$data['group_no'] : (int)$lesson->group_no,
                'name'           => trim((string)($data['name'] ?? $lesson->name)),
                'size'           => isset($data['size']) ? (int)$data['size'] : (int)$lesson->size,
                'hours'          => isset($data['hours']) ? (int)$data['hours'] : (int)$lesson->hours,
                'type'           => isset($data['type']) ? (int)$data['type'] : (int)$lesson->type,
                'semester_no'    => isset($data['semester_no']) ? (int)$data['semester_no'] : (int)$lesson->semester_no,
                'classroom_type' => isset($data['classroom_type']) ? (int)$data['classroom_type'] : (int)$lesson->classroom_type,
                'building_id'    => !empty($data['building_id']) ? (int)$data['building_id'] : $lesson->building_id,
                'department_id'  => $lesson->department_id,
                'program_id'     => $lesson->program_id,
                'semester'       => $semester,
                'academic_year'  => $academicYear,
                'lecturer_id'    => $lecturerId,
            ];

            $dto = (new LessonValidator(isAssignmentUpdate: false))->getDTO($lessonData);
            $this->updateLessonData($lesson->id, $dto, false);

            return [
                'status'    => 'success',
                'msg'       => "'{$lesson->name}' dersi başarıyla güncellendi.",
                'lesson_id' => $lesson->id,
                'type'      => 'updated',
            ];
        } else {
            $lessonData = [
                'code'           => strtoupper(trim((string)($data['code'] ?? ''))),
                'group_no'       => (int)($data['group_no'] ?? 0),
                'name'           => trim((string)($data['name'] ?? '')),
                'size'           => (int)($data['size'] ?? 0),
                'hours'          => (int)($data['hours'] ?? 0),
                'type'           => (int)($data['type'] ?? LessonType::COMPULSORY->value),
                'semester_no'    => (int)($data['semester_no'] ?? 1),
                'classroom_type' => (int)($data['classroom_type'] ?? ClassroomType::CLASSROOM->value),
                'building_id'    => !empty($data['building_id']) ? (int)$data['building_id'] : null,
                'department_id'  => (int)$program->department_id,
                'program_id'     => (int)$program->id,
                'semester'       => $semester,
                'academic_year'  => $academicYear,
                'lecturer_id'    => $lecturerId,
            ];

            $dto = (new LessonValidator())->getDTO($lessonData);
            // Yetki hedef programın bölüm/programına göre denetlenir (bkz. LessonPolicy::create); aksi halde
            // başka birimin programına UBS ile ders eklenebiliyordu
            Gate::authorize(PermissionType::CREATE->value, Lesson::class, "Yeni ders ekleme yetkiniz yok.", $dto);
            $newLessonId = $this->saveNew($dto);

            return [
                'status'    => 'success',
                'msg'       => "'{$dto->name}' yeni ders olarak başarıyla eklendi.",
                'lesson_id' => $newLessonId,
                'type'      => 'added',
            ];
        }
    }

    /**
     * UBS tablosundaki tüm veya seçili dersleri topluca kaydeder.
     *
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function bulkSaveUbsLessons(array $requestData): array
    {
        $items = $requestData['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            throw new Exception("Kaydedilecek ders verisi bulunamadı.");
        }

        $programId = (int)($requestData['program_id'] ?? 0);
        $semester = trim((string)($requestData['semester'] ?? getSettingValue('semester')));
        $academicYear = trim((string)($requestData['academic_year'] ?? getSettingValue('academic_year')));

        if ($programId <= 0) {
            throw new Exception("Geçerli bir program seçilmelidir.");
        }

        $addedCount = 0;
        $updatedCount = 0;
        $errors = [];

        $this->transaction(function () use ($items, $programId, $semester, $academicYear, &$addedCount, &$updatedCount, &$errors) {
            foreach ($items as $idx => $item) {
                $item['program_id'] = $programId;
                $item['semester'] = $semester;
                $item['academic_year'] = $academicYear;

                try {
                    $res = $this->saveUbsLessonItem($item);
                    if ($res['type'] === 'added') {
                        $addedCount++;
                    } else {
                        $updatedCount++;
                    }
                } catch (Exception $e) {
                    $errors[] = "Ders '" . ($item['code'] ?? '') . " - " . ($item['name'] ?? '') . "': " . $e->getMessage();
                }
            }

            if (!empty($errors) && ($addedCount + $updatedCount) === 0) {
                throw new Exception("İşlemler sırasında hata oluştu:\n" . implode("\n", $errors));
            }
        });

        return [
            'status'       => 'success',
            'added'        => $addedCount,
            'updated'      => $updatedCount,
            'errors'       => $errors,
            'msg'          => "{$updatedCount} ders güncellendi, {$addedCount} yeni ders eklendi." . (!empty($errors) ? " (" . count($errors) . " ders atlandı)" : ""),
        ];
    }
}