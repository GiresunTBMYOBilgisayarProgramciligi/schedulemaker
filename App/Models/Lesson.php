<?php

namespace App\Models;

use App\Core\Model;
use App\Enums\ClassroomType;
use App\Enums\ExamType;
use App\Enums\LessonType;
use App\Enums\OwnerType;
use App\Enums\ScheduleItemStatus;
use function App\Helpers\getClassFromSemesterNo;
use function App\Helpers\getSettingValue;

class Lesson extends Model
{
    public ?int $id = null;
    public ?string $code = null;
    public ?int $group_no = null;
    public ?string $name = null;
    public ?int $size = null;
    public ?int $hours = null;
    /**
     * @var int|null
     * @see LessonType
     */
    public ?int $type = null;
    public ?int $semester_no = null;
    public ?int $department_id = null;
    public ?int $program_id = null;
    /**
     *
     * @var int|null
     * @see ClassroomType
     */
    public ?int $classroom_type = null;
    public ?int $building_id = null;
    /**
     * Ders programına eklemeye uygun olmayan saat miktarı. Bu saatler zaten programa eklenmiş
     * @var int|null
     */
    public ?int $placed_hours = 0;
    /**
     * Sınav programına eklemeye uygun olmayan mevcut. Bu mevcut zaten programa eklenmiş
     * @var int|null
     */
    public ?int $placed_size = 0;
    public ?int $remaining_size = 0;
    /**
     * Sınavın yerleştirildiği saatler; IsScheduleComplete doldurur
     * @var array<int, array{week_index: int, day_index: int, start_time: string}>
     */
    public array $exam_slots = [];

    public ?User $lecturer = null;
    public ?Department $department = null;
    public ?Program $program = null;
    public ?Building $building = null;
    public ?Lesson $parentLesson = null;

    public array $childLessons = [];
    public ?Lesson $examParentLesson = null;
    public array $examChildLessons = [];
    public array $schedules = [];
    public array $assignments = [];
    protected string $table_name = "lessons";
    protected array $excludeFromDb = ['lecturer', 'department', 'program', 'building', 'parentLesson', 'childLessons', 'examParentLesson', 'examChildLessons', 'schedules', 'assignments', 'placed_hours', 'placed_size', 'remaining_size', 'exam_slots'];



    public function getLabel(): string
    {
        return "ders";
    }



    public function getLogDetail(): string
    {
        return $this->getFullName(true);
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getSchedulesRelation(array $results, array $options = []): array
    {
        $ids = array_column($results, 'id');
        if (empty($ids))
            return $results;

        $query = (new Schedule())->get()
            ->where([
                'owner_type' => OwnerType::LESSON->value,
                'owner_id'   => ['in' => $ids]
            ]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $schedules = $query->all();

        $schedulesGrouped = [];
        foreach ($schedules as $schedule) {
            $schedulesGrouped[$schedule->owner_id][] = $schedule;
        }

        foreach ($results as &$row) {
            $row['schedules'] = $schedulesGrouped[$row['id']] ?? [];
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getBuildingRelation(array $results, array $options = []): array
    {
        $buildingIds = array_unique(array_column($results, 'building_id'));
        $buildingIds = array_filter($buildingIds);
        if (empty($buildingIds))
            return $results;

        $query = (new Building())->get()->where(['id' => ['in' => $buildingIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $buildings = $query->all();
        $buildingsKeyed = [];
        foreach ($buildings as $building) {
            $buildingsKeyed[$building->id] = $building;
        }

        foreach ($results as &$row) {
            $row['building'] = isset($row['building_id']) && isset($buildingsKeyed[$row['building_id']])
                ? $buildingsKeyed[$row['building_id']]
                : null;
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws \Exception
     */
    public function getLecturerRelation(array $results, array $options = []): array
    {
        $lessonIds = array_column($results, 'id');
        if (empty($lessonIds))
            return $results;

        $semester = $options['semester'] ?? getSettingValue('semester');
        $academicYear = $options['academic_year'] ?? getSettingValue('academic_year');

        $assignments = (new LessonAssignment())->get()->where([
            'lesson_id' => ['in' => $lessonIds],
            'semester' => $semester,
            'academic_year' => $academicYear
        ])->all();

        $assignmentByLesson = [];
        $userIds = [];
        foreach ($assignments as $assignment) {
            $assignmentByLesson[$assignment->lesson_id] = $assignment;
            $userIds[] = $assignment->lecturer_id;
        }

        $userIds = array_unique(array_filter($userIds));
        $usersKeyed = [];
        if (!empty($userIds)) {
            $query = (new User())->get()->where(['id' => ['in' => $userIds]]);
            if (isset($options['with'])) {
                $query->with($options['with']);
            }
            foreach ($query->all() as $user) {
                $usersKeyed[$user->id] = $user;
            }
        }

        foreach ($results as &$row) {
            $assignment = $assignmentByLesson[$row['id']] ?? null;
            if ($assignment && isset($usersKeyed[$assignment->lecturer_id])) {
                $row['lecturer'] = $usersKeyed[$assignment->lecturer_id];
            } else {
                $row['lecturer'] = null;
            }
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws \Exception
     */
    public function getAssignmentsRelation(array $results, array $options = []): array
    {
        $lessonIds = array_column($results, 'id');
        if (empty($lessonIds))
            return $results;

        $query = (new LessonAssignment())->get()->where([
            'lesson_id' => ['in' => $lessonIds]
        ]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $assignments = $query->all();
        $grouped = [];
        foreach ($assignments as $asgn) {
            $grouped[$asgn->lesson_id][] = $asgn;
        }

        foreach ($results as &$row) {
            $row['assignments'] = $grouped[$row['id']] ?? [];
        }
        return $results;
    }


    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getDepartmentRelation(array $results, array $options = []): array
    {
        $deptIds = array_unique(array_column($results, 'department_id'));
        if (empty($deptIds))
            return $results;

        $query = (new Department())->get()->where(['id' => ['in' => $deptIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $departments = $query->all();
        $departmentsKeyed = [];
        foreach ($departments as $dept) {
            $departmentsKeyed[$dept->id] = $dept;
        }

        foreach ($results as &$row) {
            if (isset($row['department_id']) && isset($departmentsKeyed[$row['department_id']])) {
                $row['department'] = $departmentsKeyed[$row['department_id']];
            } else {
                $row['department'] = null;
            }
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getProgramRelation(array $results, array $options = []): array
    {
        $progIds = array_unique(array_column($results, 'program_id'));
        if (empty($progIds))
            return $results;

        $query = (new Program())->get()->where(['id' => ['in' => $progIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $programs = $query->all();
        $programsKeyed = [];
        foreach ($programs as $prog) {
            $programsKeyed[$prog->id] = $prog;
        }

        foreach ($results as &$row) {
            if (isset($row['program_id']) && isset($programsKeyed[$row['program_id']])) {
                $row['program'] = $programsKeyed[$row['program_id']];
            } else {
                $row['program'] = null;
            }
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getParentLessonRelation(array $results, array $options = []): array
    {
        $childIds = array_column($results, 'id');
        if (empty($childIds)) return $results;

        $semester = $options['semester'] ?? getSettingValue('semester');
        $academicYear = $options['academic_year'] ?? getSettingValue('academic_year');

        $combinations = (new LessonCombination())->get()->where([
            'child_lesson_id' => ['in' => $childIds],
            'type' => 'lesson',
            'semester' => $semester,
            'academic_year' => $academicYear
        ])->all();

        $parentIds = array_unique(array_column($combinations, 'parent_lesson_id'));
        if (empty($parentIds)) {
            foreach ($results as &$row) $row['parentLesson'] = null;
            return $results;
        }

        $query = (new Lesson())->get()->where(['id' => ['in' => $parentIds]]);
        if (isset($options['with'])) $query->with($options['with']);
        
        $lessonsKeyed = [];
        foreach ($query->all() as $lesson) $lessonsKeyed[$lesson->id] = $lesson;

        $combinationKeyedByChild = [];
        foreach ($combinations as $comb) $combinationKeyedByChild[$comb->child_lesson_id] = $comb->parent_lesson_id;

        foreach ($results as &$row) {
            $parentId = $combinationKeyedByChild[$row['id']] ?? null;
            $row['parentLesson'] = $parentId && isset($lessonsKeyed[$parentId]) ? $lessonsKeyed[$parentId] : null;
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getChildLessonsRelation(array $results, array $options = []): array
    {
        $parentIds = array_column($results, 'id');
        if (empty($parentIds)) return $results;

        $semester = $options['semester'] ?? getSettingValue('semester');
        $academicYear = $options['academic_year'] ?? getSettingValue('academic_year');

        $combinations = (new LessonCombination())->get()->where([
            'parent_lesson_id' => ['in' => $parentIds],
            'type' => 'lesson',
            'semester' => $semester,
            'academic_year' => $academicYear
        ])->all();

        $childIds = array_unique(array_column($combinations, 'child_lesson_id'));
        
        
        if (empty($childIds)) {
            foreach ($results as &$row) $row['childLessons'] = [];
            return $results;
        }

        $query = (new Lesson())->get()->where(['id' => ['in' => $childIds]]);
        if (isset($options['with'])) $query->with($options['with']);
        
        $lessonsKeyed = [];
        foreach ($query->all() as $lesson) $lessonsKeyed[$lesson->id] = $lesson;

        $childrenKeyedByParent = [];
        foreach ($combinations as $comb) {
            if (isset($lessonsKeyed[$comb->child_lesson_id])) {
                $childrenKeyedByParent[$comb->parent_lesson_id][] = $lessonsKeyed[$comb->child_lesson_id];
            }
        }

        foreach ($results as &$row) {
            $row['childLessons'] = $childrenKeyedByParent[$row['id']] ?? [];
        }
        return $results;
    }

    /**
     * Sınav birleştirme ilişkileri sınav türüne özeldir; ilişki seçeneklerindeki 'exam_type' zorunludur.
     *
     * @param array $options İlişki seçenekleri (exam_type: ExamType değeri)
     * @return string Geçerli ExamType değeri
     */
    private static function examTypeOption(array $options): string
    {
        $examType = $options['exam_type'] ?? null;
        if ($examType instanceof ExamType) {
            return $examType->value;
        }
        if (!is_string($examType) || !ExamType::isExamType($examType)) {
            throw new \InvalidArgumentException("Sınav birleştirme ilişkisi için geçerli bir 'exam_type' seçeneği gerekli.");
        }
        return $examType;
    }

    /**
     * Sınav birleştirme: Üst ders ilişkisi (verilen sınav türünde)
     *
     * @param array $results
     * @param array $options semester, academic_year, exam_type (zorunlu), with
     * @return array
     * @throws Exception
     */
    public function getExamParentLessonRelation(array $results, array $options = []): array
    {
        $childIds = array_column($results, 'id');
        if (empty($childIds)) return $results;

        $semester = $options['semester'] ?? getSettingValue('semester');
        $academicYear = $options['academic_year'] ?? getSettingValue('academic_year');

        $combinations = (new LessonCombination())->get()->where([
            'child_lesson_id' => ['in' => $childIds],
            'type' => self::examTypeOption($options),
            'semester' => $semester,
            'academic_year' => $academicYear
        ])->all();

        $parentIds = array_unique(array_column($combinations, 'parent_lesson_id'));
        if (empty($parentIds)) {
            foreach ($results as &$row) $row['examParentLesson'] = null;
            return $results;
        }

        $query = (new Lesson())->get()->where(['id' => ['in' => $parentIds]]);
        if (isset($options['with'])) $query->with($options['with']);
        
        $lessonsKeyed = [];
        foreach ($query->all() as $lesson) $lessonsKeyed[$lesson->id] = $lesson;

        $combinationKeyedByChild = [];
        foreach ($combinations as $comb) $combinationKeyedByChild[$comb->child_lesson_id] = $comb->parent_lesson_id;

        foreach ($results as &$row) {
            $parentId = $combinationKeyedByChild[$row['id']] ?? null;
            $row['examParentLesson'] = $parentId && isset($lessonsKeyed[$parentId]) ? $lessonsKeyed[$parentId] : null;
        }
        return $results;
    }

    /**
     * Sınav birleştirme: Alt dersler ilişkisi (verilen sınav türünde bu derse bağlı dersler)
     *
     * @param array $results
     * @param array $options semester, academic_year, exam_type (zorunlu), with
     * @return array
     * @throws Exception
     */
    public function getExamChildLessonsRelation(array $results, array $options = []): array
    {
        $parentIds = array_column($results, 'id');
        if (empty($parentIds)) return $results;

        $semester = $options['semester'] ?? getSettingValue('semester');
        $academicYear = $options['academic_year'] ?? getSettingValue('academic_year');

        $combinations = (new LessonCombination())->get()->where([
            'parent_lesson_id' => ['in' => $parentIds],
            'type' => self::examTypeOption($options),
            'semester' => $semester,
            'academic_year' => $academicYear
        ])->all();

        $childIds = array_unique(array_column($combinations, 'child_lesson_id'));
        if (empty($childIds)) {
            foreach ($results as &$row) $row['examChildLessons'] = [];
            return $results;
        }

        $query = (new Lesson())->get()->where(['id' => ['in' => $childIds]]);
        if (isset($options['with'])) $query->with($options['with']);
        
        $lessonsKeyed = [];
        foreach ($query->all() as $lesson) $lessonsKeyed[$lesson->id] = $lesson;

        $childrenKeyedByParent = [];
        foreach ($combinations as $comb) {
            if (isset($lessonsKeyed[$comb->child_lesson_id])) {
                $childrenKeyedByParent[$comb->parent_lesson_id][] = $lessonsKeyed[$comb->child_lesson_id];
            }
        }

        foreach ($results as &$row) {
            $row['examChildLessons'] = $childrenKeyedByParent[$row['id']] ?? [];
        }
        return $results;
    }

    /**
     * @return string
     */
    public function getFullName(bool $addCode = false, bool $addGroup = false, bool $addProgram = false, bool $addClassNumber = false, bool $addSize = false): string
    {
        $name = $this->name;
        if ($addCode) {
            $name .= " (" . $this->code . ")";
        }
        if ($addGroup) {
            $groupLetter = $this->getGroupLetter();
            $name .= ($groupLetter !== null ? " (" . $groupLetter . ")" : '');
        }
        if ($addProgram) {
            $programName = $this->program->name ?? null;
            if ($programName) {
                $name .= " (" . $programName . ($addClassNumber ? " - ". getClassFromSemesterNo($this->semester_no) : "") . ")";
            }
        }
        if ($addSize) {
            $name .= " (" . $this->size . " öğrenci)";
        }
        return trim($name);
    }

    /**
     * Dersin grup harfini döner (örn: 1 => 'A', 2 => 'B', ...).
     * Grup tanımlı değilse null döner.
     *
     * @return string|null
     */
    public function getGroupLetter(): ?string
    {
        if ($this->group_no !== null && $this->group_no > 0 && $this->group_no <= 26) {
            return chr(64 + $this->group_no);
        }
        return null;
    }

    /**
     * Sınav birleştirmesinde bu dersin bağlı olduğu kök (üst) dersin ID'sini döner.
     * Ders verilen sınav türünde başka bir dersin sınavına bağlı değilse kendi ID'si döner.
     *
     * @param string $examType Sınav türü (ExamType değeri)
     * @param string|null $semester Dönem; verilmezse sistem ayarındaki dönem
     * @param string|null $academicYear Akademik yıl; verilmezse sistem ayarındaki yıl
     * @return int
     */
    public function getExamRootLessonId(string $examType, ?string $semester = null, ?string $academicYear = null): int
    {
        $comb = (new LessonCombination())->get()->where([
            'child_lesson_id' => $this->id,
            'type' => self::examTypeOption(['exam_type' => $examType]),
            'semester' => $semester ?? getSettingValue('semester'),
            'academic_year' => $academicYear ?? getSettingValue('academic_year')
        ])->first();

        return (int) ($comb ? $comb->parent_lesson_id : $this->id);
    }

    /**
     * Verilen sınav türünde sınav birleştirme ile bağlı derslerin (exam parent ve tüm exam child'lar) ID listesini döner.
     *
     * @param string $examType Sınav türü (ExamType değeri)
     * @param string|null $semester Dönem; verilmezse sistem ayarındaki dönem
     * @param string|null $academicYear Akademik yıl; verilmezse sistem ayarındaki yıl
     * @return array
     */
    public function getExamLinkedLessonIds(string $examType, ?string $semester = null, ?string $academicYear = null): array
    {
        $semester = $semester ?? getSettingValue('semester');
        $academicYear = $academicYear ?? getSettingValue('academic_year');

        $rootId = $this->getExamRootLessonId($examType, $semester, $academicYear);
        $ids = [$rootId];

        // Her sorgu için yeni nesne kullanılır; first() limit(1) ayarladığından aynı nesne
        // tekrar kullanılırsa sonraki all() sorgusu da tek kayıtla sınırlanır.
        $children = (new LessonCombination())->get()->where([
            'parent_lesson_id' => $rootId,
            'type' => $examType,
            'semester' => $semester,
            'academic_year' => $academicYear
        ])->all();

        foreach ($children as $child) {
            $ids[] = $child->child_lesson_id;
        }
        return array_unique($ids);
    }

    /**
     * Aynı ders kodu, program ve yarıyıldaki grup kardeşlerini (kendisi dahil, grup no sırasıyla) döner.
     * Gruplu değilse yalnızca kendisini döner.
     *
     * @return Lesson[]
     */
    public function getExamGroupLessons(): array
    {
        if ($this->group_no < 1) {
            return [$this];
        }
        $members = (new Lesson())->get()->where([
            'code' => $this->code,
            'program_id' => $this->program_id,
            'semester_no' => $this->semester_no,
            'group_no' => ['>' => 0],
        ])->all();
        usort($members, fn($a, $b) => $a->group_no <=> $b->group_no);
        return $members ?: [$this];
    }

    /**
     * Sınavın kapsadığı tüm dersler: kök (üst) ders, grup kardeşleri, sınav birleştirmesiyle bağlı
     * alt dersler ve onların grup kardeşleri. İlk eleman her zaman kök derstir.
     * Sınav kaydetme, silme/taşıma ve uyarı kontrolleri kapsamı buradan almalıdır.
     * Sınav birleştirmeleri sınav türüne özeldir (ör. vizede bağlı ders finalde bağlı olmayabilir).
     *
     * @param string $examType Sınav türü (ExamType değeri)
     * @return Lesson[] ders id => Lesson
     */
    public function getExamScope(string $examType, ?string $semester = null, ?string $academicYear = null): array
    {
        $rootId = $this->getExamRootLessonId($examType, $semester, $academicYear);
        $root = $rootId === (int)$this->id ? $this : ((new Lesson())->find($rootId) ?: $this);

        $scope = [];
        $addGroup = function (Lesson $lesson) use (&$scope) {
            foreach ($lesson->getExamGroupLessons() as $member) {
                $scope[(int)$member->id] ??= $member;
            }
        };

        $addGroup($root);
        $linkedIds = [];
        foreach ($scope as $member) {
            $linkedIds = array_merge($linkedIds, $member->getExamLinkedLessonIds($examType, $semester, $academicYear));
        }
        $childIds = array_diff(array_unique($linkedIds), array_keys($scope));
        if ($childIds) {
            foreach ((new Lesson())->get()->where(['id' => ['in' => array_values($childIds)]])->all() as $child) {
                $addGroup($child);
            }
        }

        return $scope;
    }

    /**
     * Sınav kapsamındaki (grup kardeşleri ve sınav birleştirmeleri dahil) tüm ders ID'leri.
     *
     * @param string $examType Sınav türü (ExamType değeri)
     * @return int[]
     */
    public function getExamAllLinkedLessonIds(string $examType, ?string $semester = null, ?string $academicYear = null): array
    {
        return array_keys($this->getExamScope($examType, $semester, $academicYear));
    }

    /**
     * Sınav programında birleştirilmiş toplam mevcudu (bağlı dersler ve diğer gruplar dahil) döner.
     *
     * @param string $examType Sınav türü (ExamType değeri)
     * @param string|null $semester Dönem; verilmezse sistem ayarındaki dönem
     * @param string|null $academicYear Akademik yıl; verilmezse sistem ayarındaki yıl
     * @return int
     */
    public function getExamTotalSize(string $examType, ?string $semester = null, ?string $academicYear = null): int
    {
        $linkedIds = $this->getExamAllLinkedLessonIds($examType, $semester, $academicYear);
        return (int)(new Lesson())->get()->where(['id' => ['in' => $linkedIds]])->sum('size');
    }

    /**
     * @return string
     * @throws Exception
     */
    public function getClassroomTypeName(): string
    {
        return ClassroomType::tryFrom((int)$this->classroom_type)?->label() ?? "";
    }

    public function getTypeName(): string
    {
        return LessonType::tryFrom((int)$this->type)?->label() ?? "";
    }

    /**
     * Sınav kapsamındaki tüm derslerin (grup kardeşleri ve sınav birleştirmeleri) verilen türdeki sınav kayıtları.
     *
     * @param int[]|null $lessonIds Kapsam önceden hesaplandıysa ders ID'leri
     * @return ScheduleItem[]
     * @throws Exception
     */
    public function getExamItems(string $examType, ?string $semester = null, ?string $academicYear = null, ?array $lessonIds = null): array
    {
        $schedules = (new Schedule())->get()->where([
            'owner_type' => OwnerType::LESSON->value,
            'owner_id' => ['in' => $lessonIds ?? $this->getExamAllLinkedLessonIds($examType, $semester, $academicYear)],
            'type' => $examType,
            'semester' => $semester ?? getSettingValue('semester'),
            'academic_year' => $academicYear ?? getSettingValue('academic_year')
        ])->with('items')->all();

        return array_merge([], ...array_map(fn(Schedule $schedule) => array_values($schedule->items), $schedules));
    }

    /**
     * Sınav kayıtlarının benzersiz saatleri, zaman sırasıyla.
     *
     * @param ScheduleItem[] $items
     * @return array<int, array{week_index: int, day_index: int, start_time: string}>
     */
    public static function examSlotsOf(array $items): array
    {
        $slots = [];
        foreach ($items as $item) {
            $start = substr((string) $item->start_time, 0, 5);
            $slots[sprintf('%03d|%d|%s', $item->week_index, $item->day_index, $start)] = [
                'week_index' => (int) $item->week_index,
                'day_index' => (int) $item->day_index,
                'start_time' => $start,
            ];
        }
        ksort($slots);

        return array_values($slots);
    }

    /**
     * Ders saati ile ders adına kayıtlı schedule sayısı aynı ise ders ders programı tamamlanmıştır.
     * @param string $type schedule type
     * @return bool true if complete
     * @throws Exception
     */
    public function IsScheduleComplete(string $type = "lesson", ?string $semester = null, ?string $academicYear = null): bool
    {
        $isExam = ExamType::isExamType($type);

        $semester = $semester ?? getSettingValue('semester');
        $academicYear = $academicYear ?? getSettingValue('academic_year');

        if ($isExam) {
            $linkedIds = $this->getExamAllLinkedLessonIds($type, $semester, $academicYear);

            // Toplam grup mevcudunu hesapla
            $targetSize = (new Lesson())->get()->where(['id' => ['in' => $linkedIds]])->sum('size');
            $items = $this->getExamItems($type, $semester, $academicYear, $linkedIds);
            $this->exam_slots = self::examSlotsOf($items);
        } else {
            $targetSize = isset($this->hours) ? $this->hours : 0;
            $schedules = (new Schedule())->get()->where([
                'owner_type' => OwnerType::LESSON->value,
                'owner_id' => $this->id,
                'type' => $type,
                'semester' => $semester,
                'academic_year' => $academicYear
            ])->with('items')->all();
            $items = array_merge([], ...array_map(fn(Schedule $schedule) => array_values($schedule->items), $schedules));
        }

        $this->placed_size = 0;
        if ($targetSize <= 0) {
            $this->remaining_size = 0;
            $this->placed_hours = 0;
            return true;
        }

        if (empty($items)) {
            $this->remaining_size = $targetSize;
            $this->placed_hours = 0;
            return false;
        }

        if ($isExam) {
            // Aynı slotta (hafta, gün, saat) birden fazla derslikte sınav olabilir.
            // Kullanıcı talebi: Derslik programlarına bakılmalı.
            $uniqueClassroomSlots = []; // [ 'week-day-start-classId' => assignment_data ]

            foreach ($items as $item) {
                $detail = is_string($item->detail) ? json_decode($item->detail, true) : $item->detail;
                if (isset($detail['assignments']) && is_array($detail['assignments'])) {
                    foreach ($detail['assignments'] as $assignment) {
                        $classId = $assignment['classroom_id'] ?? null;
                        if ($classId) {
                            $key = "{$item->week_index}_{$item->day_index}_{$item->start_time}_{$classId}";
                            $uniqueClassroomSlots[$key] = [
                                'classroom_id' => $classId,
                                'week' => $item->week_index,
                                'day' => $item->day_index,
                                'start' => $item->start_time
                            ];
                        }
                    }
                }
            }

            foreach ($uniqueClassroomSlots as $slot) {
                // Her derslik için o zamandaki resmi program kaydını (owner_type=classroom) bul
                $classroomSchedule = (new Schedule())->get()->where([
                    'owner_type' => OwnerType::CLASSROOM->value,
                    'owner_id' => $slot['classroom_id'],
                    'type' => $type,
                    'semester' => $semester,
                    'academic_year' => $academicYear
                ])->first();

                if ($classroomSchedule) {
                    $classroomItem = (new ScheduleItem())->get()->where([
                        'schedule_id' => $classroomSchedule->id,
                        'week_index' => $slot['week'],
                        'day_index' => $slot['day'],
                        'start_time' => $slot['start']
                    ])->first();

                    if ($classroomItem) {
                        $cDetail = is_string($classroomItem->detail) ? json_decode($classroomItem->detail, true) : $classroomItem->detail;
                        if (isset($cDetail['assignments']) && is_array($cDetail['assignments'])) {
                            foreach ($cDetail['assignments'] as $asgn) {
                                if ($asgn['classroom_id'] == $slot['classroom_id']) {
                                    $this->placed_size += (int) ($asgn['classroom_exam_size'] ?? 0);
                                    break;
                                }
                            }
                        } else {
                            // Geriye dönük uyumluluk: getSlotDatas üzerinden
                            foreach ($classroomItem->getSlotDatas() as $gd) {
                                if (isset($gd->classroom) && $gd->classroom->id == $slot['classroom_id']) {
                                    $this->placed_size += (int) ($gd->classroom->exam_size ?? 0);
                                    break;
                                }
                            }
                        }
                    }
                }
            }
            $this->logger()->debug("IsScheduleComplete(exam-classroom-verified) lesson {$this->id}: target={$targetSize}, placed={$this->placed_size}");
        } else {
            $lessonDuration = getSettingValue('duration', 'lesson', 50);
            $breakDuration = getSettingValue('break', 'lesson', 10);
            $totalSlotDuration = $lessonDuration + $breakDuration;

            foreach ($items as $item) {
                if ($item->status === ScheduleItemStatus::UNAVAILABLE->value || $item->status === ScheduleItemStatus::PREFERRED->value) {
                    continue;
                }
                $start = \DateTime::createFromFormat('H:i:s', $item->start_time) ?: \DateTime::createFromFormat('H:i', $item->start_time);
                $end = \DateTime::createFromFormat('H:i:s', $item->end_time) ?: \DateTime::createFromFormat('H:i', $item->end_time);

                if ($start && $end) {
                    $diffMinutes = ($end->getTimestamp() - $start->getTimestamp()) / 60;
                    $this->placed_size += round($diffMinutes / $totalSlotDuration);
                }
            }
            $this->placed_hours = $this->placed_size;
        }

        $this->remaining_size = $targetSize - $this->placed_size;

        // Sınav programı: ignore_remaining bayrağı kontrolü
        // Kullanıcı kapasite farkını kabul ettiyse, kalan mevcudu yok sayarak programı tamamlanmış kabul et
        if ($isExam && $this->remaining_size > 0) {
            foreach ($items as $item) {
                $detail = is_string($item->detail) ? json_decode($item->detail, true) : $item->detail;
                if (isset($detail['ignore_remaining']) && $detail['ignore_remaining'] === true) {
                    $this->remaining_size = 0;
                    break;
                }
            }
        }

        return $this->remaining_size <= 0;
    }
    /**
     * Todo bu metod Schedule_İtem modeline taşınabilir. gösterilen şey aslında item lesson değil 
     * @param bool $isExam
     * @param bool $onlyTable
     * @return string
     */
    public function getScheduleCSSClass(bool $isExam = false, bool $onlyTable = false): string
    {
        $isChild = $isExam
            ? !empty($this->examParentLesson)
            : !empty($this->parentLesson);

        // 1. Ders Türü Belirleme
        $typeClass = "lesson-type-normal"; // Varsayılan
        if ($isChild && !$onlyTable) {
            $typeClass = "lesson-type-child";
        } elseif ($this->classroom_type == 2) {
            $typeClass = "lesson-type-lab";
        } elseif ($this->classroom_type == 3) {
            $typeClass = "lesson-type-uzem";
        }

        // 2. Grup Belirleme (Opsiyonel Ek Sınıf)
        $groupClass = "";
        if ($this->group_no > 0) {
            $groupClass = "lesson-group-" . $this->group_no;
        }

        // Nihai Sınıf Listesi
        $finalClass = trim("$typeClass $groupClass");

        return $finalClass;
    }
}