<?php

namespace App\Services\Schedule;

use App\Core\Database;
use App\Exceptions\ScheduleConflictException;
use App\Helpers\TimeHelper;
use App\DTOs\DeleteScheduleResult;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Enums\ScheduleItemStatus;
use App\Models\Lesson;
use App\Models\LessonCombination;
use App\Repositories\LessonAssignmentRepository;
use App\Models\Schedule;
use App\Models\ScheduleItem;
use App\DTOs\ScheduleItemDTO;
use Exception;

/**
 * Sınav programına özgü işlemleri yönetir.
 *
 * Yalnızca midterm-exam, final-exam veya makeup-exam tipi
 * schedule'larla çalışan metodları barındırır.
 */
class ExamScheduleService extends ScheduleService
{
    // EXAM_TYPES sabiti yerine ExamType enum kullanılacak

    // ─────────────────────────────────────────────────────────────────────────
    // Hoca Sınav Görünümü
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Filtreye uyan programı itemlarıyla yükler (görüntüleme ve dışa aktarma için ortak giriş noktası).
     *
     * Hoca (user) sınav programı istenirse hocanın dersleri ve gözetmenlik görevleri birleştirilir
     * (bkz. getLecturerExamSchedule); diğer tüm programlar olduğu gibi döner.
     * Hocanın henüz user programı kaydı yoksa kaydedilmemiş geçici bir program üzerinden birleştirilir.
     *
     * @param array $filter owner_type, owner_id, semester, academic_year, type ... alanlı Schedule filtresi
     * @throws Exception
     */
    public function findScheduleWithItems(array $filter): ?Schedule
    {
        $schedule = (new Schedule())->get()->where($filter)->with('items')->first();

        $isLecturerExam = ($filter['owner_type'] ?? null) === OwnerType::USER->value
            && ExamType::isExamType((string)($filter['type'] ?? ''));
        if ($isLecturerExam) {
            if (!$schedule) {
                $schedule = new Schedule();
                $schedule->owner_type = OwnerType::USER->value;
                $schedule->owner_id = (int)$filter['owner_id'];
                $schedule->semester = $filter['semester'] ?? null;
                $schedule->academic_year = $filter['academic_year'] ?? null;
                $schedule->type = $filter['type'];
                $schedule->semester_no = 0;
            }
            $schedule = $this->getLecturerExamSchedule($schedule);
        }

        // Misafir dışa aktarım kuralları (bkz. GuestScheduleVisibility)
        return $schedule ? (new GuestScheduleVisibility())->forExport($schedule) : null;
    }

    /**
     * Hocanın profilinde gösterilecek birleşik sınav programını hazırlar (kaydedilmez).
     *
     * İçerik:
     * - Hocanın o dönem verdiği derslerin sınav kayıtları (gözetmen/salon bilgisiyle, hoca gözetmen olmasa da)
     * - Hocanın gözetmenlik görevleri (kendi user programı)
     *
     * Mükerrer önleme:
     * - Sınav birleştirmesinde child dersler parent'a çevrilir (child bilgisi kartta görünür)
     * - Grup kardeşleri (aynı kod/program/yarıyıl) aynı slotta tek kayıt olur, harfleri detail['group_letters'] alanında taşınır
     * - Aynı slottaki bağlantısız dersler (ör. farklı binadaki programlar) ayrı kayıt kalır
     * - Hoca kendi dersinin (veya grup kardeşinin) gözetmeni ise aynı sınavın gözetmenlik kaydı atlanır
     *
     * @param Schedule $schedule Hocanın (owner_type=user) sınav programı
     * @return Schedule Aynı program; items alanı birleşik kayıtlarla değiştirilmiştir
     * @throws Exception
     */
    public function getLecturerExamSchedule(Schedule $schedule): Schedule
    {
        $semester = $schedule->semester;
        $academicYear = $schedule->academic_year;
        $schedule->items = $schedule->id
            ? (new ScheduleItem())->get()->where(['schedule_id' => $schedule->id])->all()
            : [];

        $assignments = (new LessonAssignmentRepository())->findByLecturer($schedule->owner_id, $semester, $academicYear);
        $taughtIds = array_values(array_unique(array_filter(array_map(fn($a) => (int)$a->lesson_id, $assignments))));
        $observerLessonIds = $this->getItemLessonIds($schedule->items);

        $taughtParentMap = $this->mapToExamParents($taughtIds, $schedule->type, $semester, $academicYear);
        $observerParentMap = $this->mapToExamParents($observerLessonIds, $schedule->type, $semester, $academicYear);
        $lessons = $this->indexLessons(array_merge(array_values($taughtParentMap), array_values($observerParentMap)));

        // Hocanın dersleri: slot başına tek kayıt
        $ownItems = [];
        $ownIdentities = [];
        $itemLessonIds = [];
        foreach ($this->getVisibleLessonExamItems($schedule, array_values(array_unique($taughtParentMap))) as [$lessonId, $item]) {
            $slot = $this->examSlotKey($item);
            $itemLessonIds[$slot . '|' . $this->examIdentity($lessonId, $lessons)][] = [$lessonId, $item];
        }
        foreach ($itemLessonIds as $entries) {
            $slot = $this->examSlotKey($entries[0][1]);
            usort($entries, fn($x, $y) => $x[0] <=> $y[0]);
            [, $item] = $entries[0];
            $letters = [];
            foreach ($entries as [$lessonId]) {
                $ownIdentities[$this->examIdentity($lessonId, $lessons) . '|' . $slot] = true;
                $letter = isset($lessons[$lessonId]) ? $lessons[$lessonId]->getGroupLetter() : null;
                if ($letter !== null) {
                    $letters[$letter] = $letter;
                }
            }
            if (count($letters) > 1) {
                ksort($letters);
                $item->detail = ['group_letters' => array_values($letters)] + ($item->detail ?? []);
            }
            $ownItems[] = $item;
        }

        // Gözetmenlik kayıtları: hocanın kendi dersine ait olanlar zaten ders kaydında görünür
        $observerItems = array_filter($schedule->items, function (ScheduleItem $item) use ($ownIdentities, $observerParentMap, $lessons) {
            $lessonId = (int)($item->data[0]['lesson_id'] ?? 0);
            $resolvedId = $observerParentMap[$lessonId] ?? $lessonId;
            return !isset($ownIdentities[$this->examIdentity($resolvedId, $lessons) . '|' . $this->examSlotKey($item)]);
        });

        $this->attachLessonLecturerNames($observerItems, $semester, $academicYear);

        $schedule->items = array_values(array_merge($ownItems, $observerItems));
        return $schedule;
    }

    /**
     * Kayıtların slot verisindeki ders ID'lerini tekil olarak döndürür.
     *
     * @param ScheduleItem[] $items
     * @return int[]
     */
    public function getItemLessonIds(array $items): array
    {
        $lessonIds = [];
        foreach ($items as $item) {
            foreach ($item->data ?? [] as $dayData) {
                $lessonIds[] = (int)($dayData['lesson_id'] ?? 0);
            }
        }
        return array_values(array_unique(array_filter($lessonIds)));
    }

    /**
     * Derslerin verilen dönemdeki atanmış hocalarının adlarını döndürür.
     *
     * @param int[] $lessonIds
     * @return array<int,string> ders id => hoca adı (hocası atanmamış dersler dahil edilmez)
     * @throws Exception
     */
    public function getLessonLecturerNames(array $lessonIds, string $semester, string $academicYear): array
    {
        if (empty($lessonIds)) {
            return [];
        }
        $lecturerNames = [];
        $lessonsWithLecturer = (new Lesson())->get()->where(['id' => ['in' => $lessonIds]])
            ->with(['lecturer' => ['semester' => $semester, 'academic_year' => $academicYear]])->all();
        foreach ($lessonsWithLecturer as $lesson) {
            if ($lesson->lecturer) {
                $lecturerNames[(int)$lesson->id] = $lesson->lecturer->getFullName();
            }
        }
        return $lecturerNames;
    }

    /**
     * Sınav kayıtlarına sınavı yapılan dersin hocasını detail['lesson_lecturer'] olarak ekler (kaydedilmez).
     * Gözetmenlik kayıtlarında ve misafir sınav görünümünde (GuestScheduleVisibility) kullanılır.
     *
     * @param ScheduleItem[] $items
     * @throws Exception
     */
    public function attachLessonLecturerNames(array $items, string $semester, string $academicYear): void
    {
        $lessonIds = $this->getItemLessonIds($items);
        if (empty($lessonIds)) {
            return;
        }
        $lecturerNames = $this->getLessonLecturerNames($lessonIds, $semester, $academicYear);
        foreach ($items as $item) {
            $name = $lecturerNames[(int)($item->data[0]['lesson_id'] ?? 0)] ?? null;
            if ($name !== null) {
                $item->detail = ($item->detail ?? []) + ['lesson_lecturer' => $name];
            }
        }
    }

    /**
     * Verilen dersler (parent id'ler) için görüntüleme yetkisi olan lesson sahipli sınav kayıtlarını döner.
     *
     * @param int[] $parentIds
     * @return array<int,array{0:int,1:ScheduleItem}> [[lesson_id, item], ...]
     * @throws Exception
     */
    private function getVisibleLessonExamItems(Schedule $schedule, array $parentIds): array
    {
        if (empty($parentIds)) {
            return [];
        }
        $lessonSchedules = $this->scheduleRepo->findMultipleByOwners(
            array_map(fn($id) => ['owner_type' => 'lesson', 'owner_id' => $id], $parentIds),
            $schedule->semester,
            $schedule->academic_year,
            $schedule->type
        );
        // Görüntüleme yetkisi veya dersin program programının yayın durumu (bkz. GuestScheduleVisibility kural 5)
        $visibleIds = [];
        foreach ((new GuestScheduleVisibility())->filterVisibleLessonSchedules($lessonSchedules) as $lessonSchedule) {
            $visibleIds[$lessonSchedule->id] = (int)$lessonSchedule->owner_id;
        }
        if (empty($visibleIds)) {
            return [];
        }
        $items = (new ScheduleItem())->get()->where(['schedule_id' => ['in' => array_keys($visibleIds)]])->all();
        return array_map(fn(ScheduleItem $item) => [$visibleIds[$item->schedule_id], $item], $items);
    }

    /**
     * @param int[] $lessonIds
     * @return array<int,Lesson> id => Lesson
     * @throws Exception
     */
    private function indexLessons(array $lessonIds): array
    {
        $lessonIds = array_values(array_unique($lessonIds));
        if (empty($lessonIds)) {
            return [];
        }
        $indexed = [];
        foreach ((new Lesson())->get()->where(['id' => ['in' => $lessonIds]])->all() as $lesson) {
            $indexed[(int)$lesson->id] = $lesson;
        }
        return $indexed;
    }

    /**
     * Sınav olarak aynı sayılan dersin kimliği: grup kardeşleri ortak, diğerleri ders id'siyle.
     *
     * @param array<int,Lesson> $lessons
     */
    private function examIdentity(int $lessonId, array $lessons): string
    {
        $lesson = $lessons[$lessonId] ?? null;
        return ($lesson && $lesson->group_no > 0)
            ? "g:{$lesson->code}:{$lesson->program_id}:{$lesson->semester_no}"
            : "l:{$lessonId}";
    }

    /**
     * Ders id'lerini verilen sınav türündeki sınav birleştirmesinin parent id'lerine çevirir
     * (birleştirilmemiş ders kendisine eşlenir).
     *
     * @param int[] $lessonIds
     * @param string $examType Sınav türü (ExamType değeri)
     * @return array<int,int> [lesson_id => exam parent lesson_id]
     * @throws Exception
     */
    private function mapToExamParents(array $lessonIds, string $examType, string $semester, string $academicYear): array
    {
        $map = array_combine($lessonIds, $lessonIds) ?: [];
        if (empty($lessonIds)) {
            return $map;
        }
        $combinations = (new LessonCombination())->get()->where([
            'child_lesson_id' => ['in' => $lessonIds],
            'type' => $examType,
            'semester' => $semester,
            'academic_year' => $academicYear,
        ])->all();
        foreach ($combinations as $combination) {
            $map[(int)$combination->child_lesson_id] = (int)$combination->parent_lesson_id;
        }
        return $map;
    }

    private function examSlotKey(ScheduleItem $item): string
    {
        return "{$item->day_index}|{$item->week_index}|{$item->start_time}";
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Sınav Item Kayıt
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Yeni sınav item'ı eklenmeden önce hedef schedule'daki çakışmaları doğrular.
     * Zaman çakışmasını ConflictResolver kurallarıyla, birebir aynı slot kaydını ise
     * (schedule_items unique kısıtı) açıklayıcı bir hata ile bildirir.
     *
     * @throws ScheduleConflictException
     */
    private function assertNoSlotConflict(
        Schedule $relSchedule,
        Schedule $targetSchedule,
        ScheduleItemDTO $dto,
        int $dayIndex,
        int $weekIndex,
        string $startTime,
        string $endTime,
        ?int $actualLessonId
    ): void {
        $existingItems = (new ScheduleItem())->get()->where([
            'schedule_id' => $relSchedule->id,
            'day_index' => $dayIndex,
            'week_index' => $weekIndex,
        ])->all();

        $resolver = new ConflictResolver();
        $lesson = $actualLessonId ? (new Lesson())->find($actualLessonId) : null;
        $itemData = $dto->toArray();

        foreach ($existingItems as $existing) {
            if (substr($existing->start_time, 0, 5) === substr($startTime, 0, 5)
                && substr($existing->end_time, 0, 5) === substr($endTime, 0, 5)) {
                $exact = true;
            } elseif (TimeHelper::isOverlapping($startTime, $endTime, $existing->start_time, $existing->end_time)) {
                $exact = false;
            } else {
                continue;
            }

            $error = $resolver->resolveConflict($itemData, $existing, $lesson, $relSchedule);
            if ($error === null && $exact) {
                // Çakışma sayılmayan (ör. "tercih edilen") ama aynı slotu dolduran kayıt
                $error = "{$relSchedule->getScheduleScreenName()} ({$existing->start_time} - {$existing->end_time}): "
                    . "Bu saat aralığında zaten bir kayıt ({$existing->status}) var. Lütfen önce mevcut kaydı silin.";
            }
            if ($error !== null) {
                throw new ScheduleConflictException(
                    "Sınav programında çakışma tespit edildi: " . $error,
                    $existing,
                    $relSchedule
                );
            }
        }
    }

    /**
     * Sınav item'larını kaydeder ve kardeş programlara (Program, Ders, Gözetmen, Derslik) yansıtır.
     *
     * Sınava özgü mantık:
     * - Program ve ders kayıtlarında yalnızca lesson_id tutulur (lecturer_id/classroom_id null)
     * - Gözetmen ve derslik kayıtlarında tam veri + primaryProgramItemId referansı eklenir
     * - Birden fazla atama (assignments) desteklenir
     *
     * @param ScheduleItemDTO[] $dtos Ekran üzerinden gelen item DTO verileri
     * @return array Oluşturulan ID'ler (owner_type bazlı gruplu)
     * @throws Exception
     */
    public function saveExamScheduleItems(array $dtos): array
    {
        $this->logger->debug(
            "ExamService::saveExamScheduleItems START. Item Count: " . count($dtos),
            $this->logContext()
        );

        return Database::transaction(function () use ($dtos) {
            $createdIds = [];
            $affectedLessonIds = [];
            $affectedScheduleIds = [];

            foreach ($dtos as $dto) {
                $affectedScheduleIds[] = (int) $dto->scheduleId;
                $dayIndex = $dto->dayIndex;
                $startTime = $dto->startTime;
                $endTime = $dto->endTime;
                $weekIndex = $dto->weekIndex;

                $lessonId = $dto->data[0]['lesson_id'] ?? $dto->data['lesson_id'] ?? null;
                $lesson = $lessonId ? (new Lesson())->find($lessonId) : null;

                if (!$lesson) {
                    throw new Exception("Ders bulunamadı");
                }

                $targetSchedule = (new Schedule())->find($dto->scheduleId);
                if (!$targetSchedule) {
                    throw new Exception("Hedef program bulunamadı");
                }

                if ($weekIndex === 0 && $dayIndex < $targetSchedule->closedExamDays()) {
                    throw new Exception(TimeHelper::examSlotLabel($targetSchedule->type, ['week_index' => 0, 'day_index' => $dayIndex, 'start_time' => $startTime])
                        . ": Sınav dönemi bu tarihte başlamadı, bu güne sınav konamaz.");
                }

                $semester = $targetSchedule->semester;
                $academicYear = $targetSchedule->academic_year;

                // ── 1. Program ve Ders Owner'larını Belirle ──────────────────────
                // Kapsam (kök ders, grup kardeşleri, sınav birleştirmeleri) Lesson::getExamScope'tan gelir
                $examScope = $lesson->getExamScope($targetSchedule->type, $semester, $academicYear);
                $mainLesson = reset($examScope);

                // Aynı program/yarıyıl tek program owner olur; kapsamın ilk dersi (üst ders) adına kaydedilir
                $uniqueProgramOwners = [];
                foreach ($examScope as $scopeLesson) {
                    $uniqueProgramOwners["lesson_{$scopeLesson->id}"] = ['type' => 'lesson', 'id' => $scopeLesson->id, 'actual_lesson_id' => $scopeLesson->id];
                    $uniqueProgramOwners["program_{$scopeLesson->program_id}_{$scopeLesson->semester_no}"] ??= ['type' => 'program', 'id' => $scopeLesson->program_id, 'semester_no' => $scopeLesson->semester_no, 'actual_lesson_id' => $scopeLesson->id];
                }

                // ── 2. Çakışma Kontrolü ───────────────────────────────────────────
                $conflictService = new ConflictService();
                $errors = [];
                $conflictService->checkScheduleCrash(['items' => json_encode([$dto->toArray()])]);

                // ── 3. Program ve Ders Kayıtları (süzülmüş veri) ─────────────────
                $itemGroupedIds = [];
                $primaryProgramItemId = null;
                $firstProgramItemId = null;

                foreach ($uniqueProgramOwners as $owner) {
                    $scheduleFilters = [
                        'owner_type' => $owner['type'],
                        'owner_id' => $owner['id'],
                        'semester' => $semester,
                        'academic_year' => $academicYear,
                        'type' => $targetSchedule->type,
                        'semester_no' => ($owner['type'] === 'program') ? $owner['semester_no'] : null,
                    ];
                    $relSchedule = $this->scheduleRepo->findOrCreate($scheduleFilters);
                    $affectedScheduleIds[] = (int) $relSchedule->id;

                    // Sınav program/ders kaydında yalnızca lesson_id
                    $filteredData = [
                        [
                            'lesson_id' => $owner['actual_lesson_id'] ?? (($owner['type'] === 'lesson') ? $owner['id'] : $mainLesson->id),
                            'lecturer_id' => null,
                            'classroom_id' => null,
                        ]
                    ];

                    // Sınav birleştirme (exam child) ve grup kardeş dersleri ConflictService
                    // kontrolünde yer almadığından, kayıttan önce bu schedule'ı ayrıca doğrula.
                    $this->assertNoSlotConflict($relSchedule, $targetSchedule, $dto, $dayIndex, $weekIndex, $startTime, $endTime, $owner['actual_lesson_id'] ?? null);

                    $newItem = new ScheduleItem();
                    $newItem->schedule_id = $relSchedule->id;
                    $newItem->day_index = $dayIndex;
                    $newItem->week_index = $weekIndex;
                    $newItem->start_time = $startTime;
                    $newItem->end_time = $endTime;
                    $newItem->status = 'single';
                    $newItem->data = $filteredData;
                    // Tercih bilgisi yalnızca gözetmen kaydına aittir; istemciden gelen eski değer taşınmaz
                    $newItem->detail = $dto->detail ? array_diff_key($dto->detail, ['displaced_preferred' => true]) : $dto->detail;
                    $newItem->create();

                    $itemGroupedIds[$owner['type']][] = $newItem->id;

                    if ((int) $relSchedule->id === (int) $targetSchedule->id) {
                        $primaryProgramItemId = $newItem->id;
                    } elseif ($owner['type'] === 'program') {
                        $firstProgramItemId ??= $newItem->id;
                    }
                }

                // Sınav ders/hoca/derslik takviminden eklendiyse hedef bir program takvimi değildir;
                // gözetmen/derslik kayıtları yine de asıl sınav kaydına (program öğesine) bağlanmalı.
                $primaryProgramItemId ??= $firstProgramItemId;

                // ── 4. Gözetmen ve Derslik Kayıtları (tam veri + referans) ───────
                $assignments = $dto->detail['assignments'] ?? [];
                $processedClassroomIds = [];

                foreach ($assignments as $assignment) {
                    $classroomId = (int)($assignment['classroom_id'] ?? 0);

                    // Gözetmenleri topla
                    $observers = [];
                    if (!empty($assignment['observers']) && is_array($assignment['observers'])) {
                        foreach ($assignment['observers'] as $obs) {
                            $obsId = is_array($obs) ? ($obs['id'] ?? null) : $obs;
                            $obsName = is_array($obs) ? ($obs['name'] ?? '') : '';
                            if ($obsId) {
                                $observers[] = ['id' => (int)$obsId, 'name' => $obsName];
                            }
                        }
                    } elseif (!empty($assignment['observer_id'])) {
                        $observers[] = [
                            'id' => (int)$assignment['observer_id'],
                            'name' => $assignment['observer_name'] ?? ''
                        ];
                    }

                    $firstObserverId = !empty($observers) ? $observers[0]['id'] : null;

                    // A) Derslik Kaydı (Her derslik için tek bir ScheduleItem)
                    if ($classroomId && !in_array($classroomId, $processedClassroomIds)) {
                        $processedClassroomIds[] = $classroomId;

                        $scheduleFilters = [
                            'owner_type' => 'classroom',
                            'owner_id' => $classroomId,
                            'semester' => $semester,
                            'academic_year' => $academicYear,
                            'type' => $targetSchedule->type,
                            'semester_no' => null,
                        ];
                        $relSchedule = $this->scheduleRepo->findOrCreate($scheduleFilters);
                        $affectedScheduleIds[] = (int) $relSchedule->id;

                        $fullData = [
                            [
                                'lesson_id' => $lessonId,
                                'lecturer_id' => $firstObserverId,
                                'classroom_id' => $classroomId,
                            ]
                        ];

                        $newItem = new ScheduleItem();
                        $newItem->schedule_id = $relSchedule->id;
                        $newItem->day_index = $dayIndex;
                        $newItem->week_index = $weekIndex;
                        $newItem->start_time = $startTime;
                        $newItem->end_time = $endTime;
                        $newItem->status = 'single';
                        $newItem->data = $fullData;
                        $newItem->detail = [
                            'program_item_id' => $primaryProgramItemId,
                            'reference_type' => 'exam_assignment',
                            'observers' => $observers
                        ];
                        $newItem->create();

                        $itemGroupedIds['classroom'][] = $newItem->id;
                    }

                    // B) Her bir gözetmen için User Kaydı
                    foreach ($observers as $obs) {
                        $observerId = $obs['id'];
                        $scheduleFilters = [
                            'owner_type' => 'user',
                            'owner_id' => $observerId,
                            'semester' => $semester,
                            'academic_year' => $academicYear,
                            'type' => $targetSchedule->type,
                            'semester_no' => null,
                        ];
                        $relSchedule = $this->scheduleRepo->findOrCreate($scheduleFilters);
                        $affectedScheduleIds[] = (int) $relSchedule->id;

                        $fullData = [
                            [
                                'lesson_id' => $lessonId,
                                'lecturer_id' => $observerId,
                                'classroom_id' => $classroomId,
                            ]
                        ];

                        $displaced = $this->displacePreferredSlot((int) $relSchedule->id, $dayIndex, $weekIndex, $startTime, $endTime);

                        $newItem = new ScheduleItem();
                        $newItem->schedule_id = $relSchedule->id;
                        $newItem->day_index = $dayIndex;
                        $newItem->week_index = $weekIndex;
                        $newItem->start_time = $startTime;
                        $newItem->end_time = $endTime;
                        $newItem->status = 'single';
                        $newItem->data = $fullData;
                        $newItem->detail = [
                            'program_item_id' => $primaryProgramItemId,
                            'reference_type' => 'exam_assignment',
                        ] + ($displaced ? ['displaced_preferred' => $displaced] : []);
                        $newItem->create();

                        $itemGroupedIds['user'][] = $newItem->id;
                    }
                }

                $createdIds[] = $itemGroupedIds;
                $affectedLessonIds[] = $mainLesson->id;
            }

            // Etkilenen tüm schedule'ların updated_at zamanını güncelle
            if (!empty($affectedScheduleIds)) {
                $this->touchSchedules($affectedScheduleIds);
            }

            $this->logSaveSuccess(array_map(fn($d) => $d->toArray(), $dtos));
            return $createdIds;
        });
    }

    /**
     * Gözetmenin takviminde sınavla birebir aynı saatteki "tercih edilen" kaydını kaldırır.
     * schedule_items aynı gün/hafta/saatte tek kayda izin verdiğinden görev, tercihin yerine yazılır; tercih
     * görev kaydının detail.displaced_preferred alanında saklanır ve sınav silinince geri yüklenir.
     * Yalnızca kısmen örtüşen tercihler görevle birlikte durabildiği için olduğu gibi kalır.
     *
     * @return array<int, array{start: string, end: string}> Kaldırılan tercih aralığı; yoksa boş dizi
     */
    private function displacePreferredSlot(int $scheduleId, int $dayIndex, int $weekIndex, string $startTime, string $endTime): array
    {
        $preferred = (new ScheduleItem())->get()->where([
            'schedule_id' => $scheduleId,
            'day_index' => $dayIndex,
            'week_index' => $weekIndex,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'status' => ScheduleItemStatus::PREFERRED->value,
        ])->first();
        if (!$preferred) {
            return [];
        }
        $preferred->delete();

        return [['start' => substr($startTime, 0, 5), 'end' => substr($endTime, 0, 5)]];
    }

    /**
     * Silinen gözetmenlik kaydının yerini aldığı tercihi geri yükler (bkz. displacePreferredSlot).
     */
    private function restorePreferredSlot(ScheduleItem $deletedItem): void
    {
        $this->restoreDisplacedPreferred($deletedItem, [[
            'start' => $deletedItem->start_time,
            'end' => $deletedItem->end_time,
        ]]);
    }

    /**
     * Sınav programında taşıma işlemi (silme ve ekleme tek transaction'da)
     */
    public function moveExamScheduleItems(array $dtos, array $deletedDtos): array
    {
        $this->logger->debug("ExamService::moveExamScheduleItems START", $this->logContext());

        return Database::transaction(function () use ($dtos, $deletedDtos) {
            if (!empty($deletedDtos)) {
                $result = $this->deleteScheduleItems($deletedDtos);
                // Silme başarısızsa (ör. kilitli sınav) taşımayı durdur: aksi halde eski kayıt kalır, yeni
                // kayıt eklenir ve sınav iki yerde görünür. İstisna dıştaki transaction'ı geri alır.
                if (!$result->success) {
                    throw new Exception(implode(' ', $result->errors) ?: 'Sınav taşınırken mevcut kayıt silinemedi.');
                }
            }

            return $this->saveExamScheduleItems($dtos);
        });
    }

    /**
     * Sınav programı öğelerini ve ilişkili tüm kardeş kayıtları (gözetmenler, derslikler, program, ders) siler.
     * Sınavlarda parçalı dilim silme veya yeniden segment oluşturma yoktur; sınav bütünüyle kaldırılır.
     *
     * @param ScheduleItemDTO[] $dtos Silinecek sınav item DTO'ları
     * @param bool $expandGroup Sınavlar için geçerli değildir
     * @return DeleteScheduleResult
     */
    public function deleteScheduleItems(array $dtos, bool $expandGroup = true): DeleteScheduleResult
    {
        $this->logger->debug("ExamScheduleService::deleteScheduleItems START", $this->logContext(['count' => count($dtos)]));

        try {
            return Database::transaction(function () use ($dtos) {
                $processedSiblingIds = [];
                $deletedIds = [];
                $affectedScheduleIds = [];

                foreach ($dtos as $dto) {
                    $id = (int) ($dto->id ?? 0);
                    if (!$id || in_array($id, $processedSiblingIds)) {
                        continue;
                    }

                    $scheduleItem = (new ScheduleItem())
                        ->where(['id' => $id])
                        ->with('schedule')
                        ->first();

                    if (!$scheduleItem) {
                        continue;
                    }

                    if ($scheduleItem->schedule_id) {
                        $affectedScheduleIds[] = (int) $scheduleItem->schedule_id;
                    }

                    if (!empty($scheduleItem->detail['is_locked'])) {
                        throw new Exception("Kilitli olan öğeler üzerinde değişiklik yapılamaz.");
                    }

                    // Sınava bağlı tüm kardeş kayıtları (Program, Ders, Derslikler, Gözetmenler) bul
                    $siblings = $this->findExamSiblingItems($scheduleItem);

                    foreach ($siblings as $sibling) {
                        $siblingId = (int) $sibling->id;
                        if (!in_array($siblingId, $deletedIds)) {
                            if ($sibling->schedule_id) {
                                $affectedScheduleIds[] = (int) $sibling->schedule_id;
                            }
                            $sibling->delete();
                            $this->restorePreferredSlot($sibling);
                            $deletedIds[] = $siblingId;
                            $processedSiblingIds[] = $siblingId;
                        }
                    }
                }

                // Etkilenen tüm schedule'ların updated_at zamanını güncelle
                if (!empty($affectedScheduleIds)) {
                    $this->touchSchedules($affectedScheduleIds);
                }

                $this->logger->debug(
                    "ExamScheduleService::deleteScheduleItems SUCCESS. Silinen item sayısı: " . count($deletedIds),
                    $this->logContext(['deletedIds' => $deletedIds, 'affected_schedule_count' => count(array_unique($affectedScheduleIds))])
                );

                return DeleteScheduleResult::success($deletedIds, []);
            });
        } catch (Exception $e) {
            $this->logger->error(
                "ExamScheduleService::deleteScheduleItems ERROR: " . $e->getMessage(),
                $this->logContext(['exception' => $e])
            );
            return DeleteScheduleResult::failure($e->getMessage());
        }
    }
    /**
     * Sınav birleştirmesinden ayrılan dersin (ve grup kardeşlerinin) yalnızca kendi sınav kayıtlarını kaldırır.
     * Birleşik sınavın üst dersi, diğer bağlı dersleri, derslik ve gözetmen kayıtları korunur.
     * Bağlantı (lesson_combinations) silinmeden ÖNCE çağrılmalıdır; kapsam mevcut bağlantıdan hesaplanır.
     *
     * - Ayrılan derslerin ders (lesson) programlarındaki kayıtlar silinir.
     * - Program kayıtları: aynı program/yarıyılda birleşik sınavda kalan başka ders varsa kayıt o derse
     *   devredilir (program sınavı görmeye devam eder), yoksa silinir.
     * - Ayrılan dersi gösteren derslik/gözetmen kayıtları (olağan durumda olmaz) kök derse devredilir.
     *
     * @return int[] Etkilenen schedule ID'leri
     * @throws Exception Kilitli kayıt varsa
     */
    public function detachLessonFromCombinedExam(Lesson $lesson, ExamType $examType, string $semester, string $academicYear): array
    {
        $type = $examType->value;
        $leaving = [];
        foreach ($lesson->getExamGroupLessons() as $member) {
            $leaving[(int) $member->id] = $member;
        }

        $rootId = $lesson->getExamRootLessonId($type, $semester, $academicYear);
        if ($rootId === (int) $lesson->id) {
            // Ders bu türde bir derse bağlı değil (kendisi kök); ayrılacak bir birleşik sınav yok
            throw new Exception($lesson->getFullName(addCode: true) . " " . $examType->label() . " programında bir derse bağlı değil.");
        }
        $root = (new Lesson())->find($rootId);
        $remaining = $root ? array_diff_key($root->getExamScope($type, $semester, $academicYear), $leaving) : [];

        return $this->reassignExamItems($leaving, $remaining, $type, $semester, $academicYear, $remaining ? (int) array_key_first($remaining) : null);
    }

    /**
     * Ders silinmeden önce, dersin yer aldığı birleşik/gruplu sınavlarda yalnızca o dersin payını ayırır.
     * Her sınav türü ve dönem için:
     * - Ders tek başına sınavsa bir şey yapılmaz (kayıtları wipeResourceSchedules ile silinir).
     * - Grupsuz kök dersse birleşik sınav silinir (alt derslerin bağı FK ile kalkar); bir şey yapılmaz.
     * - Ders gruplu ve ilk grupsa (bağlantılar ilk grupta tutulur) sınav bağlantıları sıradaki gruba devredilir.
     * - Dersin kayıtları silinir; program, derslik ve gözetmen kayıtları sınavda kalan bir derse
     *   (önce grup kardeşine) devredilir. Böylece kalan grupların ve bağlı derslerin sınavı korunur.
     *
     * @throws Exception Kilitli kayıt varsa
     */
    public function releaseLessonExamsBeforeDelete(Lesson $lesson): void
    {
        $lessonId = (int) $lesson->id;
        $members = $lesson->getExamGroupLessons();
        $groupOthers = array_values(array_filter($members, fn(Lesson $m) => (int) $m->id !== $lessonId));
        $successor = ($members && (int) $members[0]->id === $lessonId) ? ($groupOthers[0] ?? null) : null;

        foreach ($this->examPeriodsOf($lessonId) as [$type, $semester, $academicYear]) {
            $remaining = array_diff_key($lesson->getExamScope($type, $semester, $academicYear), [$lessonId => true]);
            if (empty($remaining)) {
                continue;
            }
            $isRoot = $lesson->getExamRootLessonId($type, $semester, $academicYear) === $lessonId;
            if ($isRoot && empty($groupOthers)) {
                continue;
            }

            if ($successor) {
                $this->moveExamLinks($lessonId, (int) $successor->id, $type, $semester, $academicYear);
            }

            // Devralacak ders sırası: önce grup kardeşleri, sonra kapsamdaki diğer dersler (kök önce)
            $ordered = [];
            foreach ($groupOthers as $groupMember) {
                if (isset($remaining[(int) $groupMember->id])) {
                    $ordered[(int) $groupMember->id] = $remaining[(int) $groupMember->id];
                }
            }
            $ordered += $remaining;

            $this->reassignExamItems([$lessonId => $lesson], $ordered, $type, $semester, $academicYear, (int) array_key_first($ordered));
        }
    }

    /**
     * Dersin sınav programı veya sınav birleştirmesi bulunan (sınav türü, dönem, akademik yıl) üçlüleri.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private function examPeriodsOf(int $lessonId): array
    {
        $examTypes = ExamType::values();
        $placeholders = implode(',', array_fill(0, count($examTypes), '?'));
        $stmt = Database::getConnection()->prepare(
            "SELECT type, semester, academic_year FROM schedules
              WHERE owner_type = ? AND owner_id = ? AND type IN ($placeholders)
             UNION
             SELECT type, semester, academic_year FROM lesson_combinations
              WHERE (child_lesson_id = ? OR parent_lesson_id = ?) AND type IN ($placeholders)"
        );
        $stmt->execute([OwnerType::LESSON->value, $lessonId, ...$examTypes, $lessonId, $lessonId, ...$examTypes]);

        return array_map(fn(array $row) => [$row['type'], $row['semester'], $row['academic_year']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Bir dersin verilen sınav türü ve dönemdeki sınav bağlantılarını (alt ders ve üst ders olarak) başka derse devreder.
     * Gruplu derslerde bağlantılar ilk grupta tutulduğundan, ilk grup silinirken sıradaki gruba aktarmak için kullanılır.
     *
     * @throws Exception
     */
    private function moveExamLinks(int $fromId, int $toId, string $type, string $semester, string $academicYear): void
    {
        $base = ['type' => $type, 'semester' => $semester, 'academic_year' => $academicYear];

        $toHasParent = (new LessonCombination())->get()->where($base + ['child_lesson_id' => $toId])->first() !== null;
        foreach ((new LessonCombination())->get()->where($base + ['child_lesson_id' => $fromId])->all() as $link) {
            if ($toHasParent || (int) $link->parent_lesson_id === $toId) {
                $link->delete();
                continue;
            }
            $link->child_lesson_id = $toId;
            $link->update();
        }

        foreach ((new LessonCombination())->get()->where($base + ['parent_lesson_id' => $fromId])->all() as $link) {
            if ((int) $link->child_lesson_id === $toId) {
                $link->delete();
                continue;
            }
            $link->parent_lesson_id = $toId;
            $link->update();
        }
    }

    /**
     * Verilen sınav türü/dönemindeki tüm sınav kayıtlarında $leaving derslerini gösterenleri ayırır:
     * - Ayrılan dersin kendi ders (lesson) programındaki kayıtlar silinir.
     * - Program kayıtları aynı program/yarıyıldaki kalan derse devredilir, yoksa silinir.
     * - Diğer kayıtlar (derslik, gözetmen, başka dersin programı) $fallbackHeirId'ye devredilir, yoksa silinir.
     *
     * @param array<int, Lesson> $leaving Ayrılan dersler
     * @param array<int, Lesson> $remaining Sınavda kalan dersler (öncelik sırasıyla)
     * @return int[] Etkilenen schedule ID'leri
     * @throws Exception Kilitli kayıt varsa
     */
    private function reassignExamItems(array $leaving, array $remaining, string $type, string $semester, string $academicYear, ?int $fallbackHeirId): array
    {
        $heirByProgram = [];
        foreach ($remaining as $remainingLesson) {
            $heirByProgram["{$remainingLesson->program_id}|{$remainingLesson->semester_no}"] ??= (int) $remainingLesson->id;
        }

        $affected = [];
        foreach ($this->findExamItemsReferencing(array_keys($leaving), $type, $semester, $academicYear) as $item) {
            $schedule = $item->schedule ?? (new Schedule())->find($item->schedule_id);
            if (!$schedule) {
                continue;
            }
            if (!empty($item->detail['is_locked'])) {
                throw new Exception("Kilitli sınav kaydı bulunduğu için işlem yapılamaz.");
            }

            if ($schedule->owner_type === OwnerType::LESSON->value && isset($leaving[(int) $schedule->owner_id])) {
                $heirId = null;
            } elseif ($schedule->owner_type === OwnerType::PROGRAM->value) {
                $heirId = $heirByProgram["{$schedule->owner_id}|{$schedule->semester_no}"] ?? null;
            } else {
                $heirId = $fallbackHeirId;
            }

            if ($heirId) {
                $data = $item->data;
                foreach ($data as &$entry) {
                    if (isset($leaving[(int) ($entry['lesson_id'] ?? 0)])) {
                        $entry['lesson_id'] = $heirId;
                    }
                }
                unset($entry);
                $item->data = $data;
                $item->update();
            } else {
                $item->delete();
                $this->restorePreferredSlot($item);
            }
            $affected[] = (int) $schedule->id;
        }

        $affected = array_values(array_unique($affected));
        if ($affected) {
            $this->touchSchedules($affected);
        }
        return $affected;
    }

    /**
     * Verilen sınav türü ve dönemdeki, data alanında verilen derslerden birini gösteren tüm kayıtlar.
     * data serialize edilmiş dizi olduğundan önce SQL LIKE ile daraltılır, ardından PHP'de doğrulanır.
     *
     * @param int[] $lessonIds
     * @return ScheduleItem[]
     */
    private function findExamItemsReferencing(array $lessonIds, string $type, string $semester, string $academicYear): array
    {
        if (empty($lessonIds)) {
            return [];
        }
        $likes = [];
        $params = [$type, $semester, $academicYear];
        foreach ($lessonIds as $id) {
            $id = (int) $id;
            $likes[] = 'si.data LIKE ?';
            $params[] = '%"lesson_id";i:' . $id . ';%';
            $likes[] = 'si.data LIKE ?';
            $params[] = '%"lesson_id";s:' . strlen((string) $id) . ':"' . $id . '";%';
        }
        $stmt = Database::getConnection()->prepare(
            "SELECT si.id FROM schedule_items si JOIN schedules s ON s.id = si.schedule_id
              WHERE s.type = ? AND s.semester = ? AND s.academic_year = ? AND (" . implode(' OR ', $likes) . ")"
        );
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        if (empty($ids)) {
            return [];
        }

        $wanted = array_flip(array_map('intval', $lessonIds));
        $items = [];
        foreach ((new ScheduleItem())->get()->where(['id' => ['in' => $ids]])->with('schedule')->all() as $item) {
            foreach ((array) $item->data as $entry) {
                if (isset($wanted[(int) ($entry['lesson_id'] ?? 0)])) {
                    $items[] = $item;
                    break;
                }
            }
        }
        return $items;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Sınav Sibling
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Sınav item'ı için kardeş schedule'lardaki kopyaları bulur.
     *
     * Sınav item'larının referans zinciri:
     * - Program/Ders item'ları: doğrudan gün+hafta+zaman eşleşmesi
     * - Gözetmen/Derslik item'ları: detail.program_item_id = primaryProgramItemId
     *
     * @param ScheduleItem $baseItem Kaynak item
     * @return ScheduleItem[] Kardeş item'lar (baseItem dahil)
     * @throws Exception
     */
    public function findExamSiblingItems(ScheduleItem $baseItem): array
    {
        $schedule = $baseItem->schedule
            ?? (new Schedule())->find($baseItem->schedule_id);

        if (!$schedule || !ExamType::isExamType($schedule->type)) {
            return [$baseItem];
        }

        $baseDetail = $baseItem->detail;
        if (is_string($baseDetail)) {
            $baseDetail = json_decode($baseDetail, true);
        }

        // Bu item bir "atama" item'ı ise (gözetmen/derslik), onun program_item_id'sini kullan
        $programItemId = null;
        if (isset($baseDetail['reference_type']) && $baseDetail['reference_type'] === 'exam_assignment') {
            $programItemId = $baseDetail['program_item_id'] ?? null;
        }

        // Eğer bu bir program/ders item'ı ise, kendisi primaryProgramItemId
        if (!$programItemId) {
            $programItemId = $baseDetail['program_item_id'] ?? $baseItem->id;
        }

        $primaryItem = ($programItemId == $baseItem->id) ? $baseItem : (new ScheduleItem())->find($programItemId);

        // İlgili ders ID'lerini bul (kapsam kuralı Lesson::getExamScope'ta)
        $lessonId = $primaryItem?->data[0]['lesson_id'] ?? $baseItem->data[0]['lesson_id'] ?? null;
        $lesson = $lessonId ? (new Lesson())->find($lessonId) : null;
        $relatedLessonIds = $lesson ? $lesson->getExamAllLinkedLessonIds($schedule->type, $schedule->semester, $schedule->academic_year) : [];

        // 1. Aynı zaman dilimindeki sınav item'larını getir ve filtrele
        $candidates = (new ScheduleItem())
            ->get()
            ->where([
                'day_index' => $baseItem->day_index,
                'week_index' => $baseItem->week_index,
                'start_time' => $baseItem->start_time,
                'end_time' => $baseItem->end_time,
            ])
            ->all();

        $siblings = [];
        $siblingIds = [];
        $scheduleCache = [$schedule->id => $schedule];

        foreach ($candidates as $item) {
            $detail = $item->detail;
            if (is_string($detail)) {
                $detail = json_decode($detail, true);
            }

            $isMatch = false;

            // a) Bu item primary program item'ın kendisi mi?
            if ($item->id == $programItemId) {
                $isMatch = true;
            }
            // b) Atama item'ı mı ve program_item_id eşleşiyor mu?
            elseif (isset($detail['program_item_id']) && $detail['program_item_id'] == $programItemId) {
                $isMatch = true;
            }
            // c) Program/ders item'ı ve ders ID'si bu sınava ait derslerden biri mi?
            else {
                $itemLessonId = (int)($item->data[0]['lesson_id'] ?? 0);
                if ($itemLessonId && in_array($itemLessonId, $relatedLessonIds)) {
                    $isMatch = true;
                }
            }

            if ($isMatch) {
                $schedId = $item->schedule_id;
                if (!isset($scheduleCache[$schedId])) {
                    $scheduleCache[$schedId] = (new Schedule())->find($schedId);
                }
                $itemSchedule = $scheduleCache[$schedId];

                // Yalnızca aynı sınav türü ve dönemdeki kayıtlar kardeştir; başka sınav türündeki
                // (ör. vize/final) aynı saatli kayıtlar silme/taşımada etkilenmemelidir
                if ($itemSchedule
                    && $itemSchedule->type === $schedule->type
                    && $itemSchedule->semester === $schedule->semester
                    && $itemSchedule->academic_year === $schedule->academic_year) {
                    if (!in_array($item->id, $siblingIds)) {
                        $siblings[] = $item;
                        $siblingIds[] = $item->id;
                    }
                }
            }
        }

        return $siblings ?: [$baseItem];
    }

    /**
     * Gözetmen/derslik atama kaydının bağlı olduğu asıl sınav kaydını (program öğesi) bulur.
     *
     * Önce detail.program_item_id kullanılır. Bu referans boşsa (sınavın program dışı bir
     * takvimden eklendiği eski kayıtlar) ya da silinmiş bir kaydı gösteriyorsa, aynı dönem/sınav
     * türü ve aynı zaman dilimindeki, sınavın bağlı derslerinden birine ait program öğesi aranır.
     * Atama kaydı değilse kaydın kendisi döner.
     */
    public function findPrimaryExamItem(ScheduleItem $item): ?ScheduleItem
    {
        $detail = is_string($item->detail) ? (json_decode($item->detail, true) ?: []) : ($item->detail ?: []);
        if (($detail['reference_type'] ?? null) !== 'exam_assignment') {
            return $item;
        }

        $refId = (int) ($detail['program_item_id'] ?? 0);
        if ($refId && ($primary = (new ScheduleItem())->find($refId))) {
            return $primary;
        }

        $schedule = (new Schedule())->find($item->schedule_id);
        $lessonId = $item->data[0]['lesson_id'] ?? null;
        $lesson = $lessonId ? (new Lesson())->find($lessonId) : null;
        if (!$schedule || !$lesson || !ExamType::isExamType($schedule->type)) {
            return null;
        }
        $lessonIds = array_map('intval', $lesson->getExamAllLinkedLessonIds($schedule->type, $schedule->semester, $schedule->academic_year));
        $lessonIds[] = (int) $lesson->id;

        $candidates = (new ScheduleItem())->get()->where([
            'day_index' => $item->day_index,
            'week_index' => $item->week_index,
            'start_time' => $item->start_time,
            'end_time' => $item->end_time,
        ])->all();

        $lessonMatch = null;
        foreach ($candidates as $candidate) {
            if (!in_array((int) ($candidate->data[0]['lesson_id'] ?? 0), $lessonIds, true)) {
                continue;
            }
            $candidateSchedule = (new Schedule())->find($candidate->schedule_id);
            if (!$candidateSchedule
                || $candidateSchedule->type !== $schedule->type
                || $candidateSchedule->semester !== $schedule->semester
                || $candidateSchedule->academic_year !== $schedule->academic_year) {
                continue;
            }
            if ($candidateSchedule->owner_type === 'program') {
                return $candidate;
            }
            if ($candidateSchedule->owner_type === 'lesson') {
                $lessonMatch ??= $candidate;
            }
        }

        return $lessonMatch;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Sınav için owner listesini belirler.
     * (ScheduleService::saveToMultipleSchedules yerine ExamService::saveExamScheduleItems kullanır)
     *
     * @param Lesson $lesson         Sınav dersi
     * @param array  $examAssignments Gözetmen-derslik atamaları
     * @return array Owner listesi
     */
    public function determineExamOwners(Lesson $lesson, array $examAssignments): array
    {
        $owners = [
            ['type' => 'program', 'id' => $lesson->program_id, 'semester_no' => $lesson->semester_no],
            ['type' => 'lesson', 'id' => $lesson->id],
        ];

        foreach ($examAssignments as $assignment) {
            if (!empty($assignment['classroom_id'])) {
                $owners[] = ['type' => 'classroom', 'id' => $assignment['classroom_id']];
            }
            if (!empty($assignment['observers']) && is_array($assignment['observers'])) {
                foreach ($assignment['observers'] as $obs) {
                    $obsId = is_array($obs) ? ($obs['id'] ?? null) : $obs;
                    if ($obsId) {
                        $owners[] = ['type' => 'user', 'id' => (int)$obsId];
                    }
                }
            } elseif (!empty($assignment['observer_id'])) {
                $owners[] = ['type' => 'user', 'id' => (int)$assignment['observer_id']];
            }
        }

        return $owners;
    }

    /**
     * Kayıt başarı logu.
     */
    private function logSaveSuccess(array $itemsData): void
    {
        $scheduleId = $itemsData[0]['schedule_id'] ?? null;
        $schedule = $scheduleId ? (new Schedule())->find($scheduleId) : null;
        $screenName = $schedule ? $schedule->getScheduleScreenName() : "";
        $typeLabel = $schedule ? $schedule->getScheduleTypeName() : "sınav";

        $lessonNames = [];
        foreach ($itemsData as $item) {
            $lId = $item['data'][0]['lesson_id'] ?? null;
            if ($lId) {
                $lessonObj = (new Lesson())->find($lId);
                if ($lessonObj) {
                    $name = $lessonObj->getFullName(addCode: true, addProgram: true,addGroup: true,addClassNumber: true);
                    if (!in_array($name, $lessonNames)) {
                        $lessonNames[] = $name;
                    }
                }
            }
        }

        $lessonName = !empty($lessonNames) ? implode(", ", $lessonNames) : "Bilinmeyen Ders";

        $this->logger->debug(
            "$typeLabel programı düzenlendi: Eklendi/Güncellendi. Program: $screenName, Ders: $lessonName",
            $this->logContext()
        );
    }
}
