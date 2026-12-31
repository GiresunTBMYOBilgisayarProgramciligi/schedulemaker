<?php

namespace App\Repositories;

use App\Core\Database;
use App\Enums\ExamType;
use App\Models\Lesson;
use App\Models\LessonAssignment;
use function App\Helpers\getSuggestedSemesterNo;

class LessonRepository extends BaseRepository
{
    protected string $modelClass = Lesson::class;

    /**
     * Bölüm başkanının görebileceği, kendi bölümüne ait tüm dersleri ilişkileriyle birlikte getirir.
     *
     * @param int $deptId Bölüm ID'si
     * @return Lesson[]
     * @throws \Exception
     */
    public function getLessonsForDepartmentHead(int $deptId): array
    {
        /** @var Lesson $model */
        $model = new $this->modelClass;
        return $model->get()->where(['department_id' => $deptId])
            ->with(['program', 'lecturer', 'department', 'building', 'parentLesson' => ['with' => ['program']]])
            ->all();
    }

    /**
     * Admin için sistemdeki tüm dersleri ilişkileriyle birlikte getirir.
     *
     * @return Lesson[]
     * @throws \Exception
     */
    public function getAllLessonsWithDetails(): array
    {
        /** @var Lesson $model */
        $model = new $this->modelClass;
        return $model->get()
            ->with(['program', 'lecturer', 'department', 'building', 'parentLesson' => ['with' => ['program']]])
            ->all();
    }

    /**
     * Belirtilen dersin detaylarını (bağlı dersler, programlar vb.) getirir.
     *
     * @param int $id Ders ID'si
     * @return Lesson|null
     * @throws \Exception
     */
    public function findLessonWithDetails(int $id): ?Lesson
    {
        /** @var Lesson $model */
        $model = new $this->modelClass;
        return $model->where(['id' => $id])
            ->with([
                'program', 
                'lecturer' => ['with' => ['lessons']], 
                'department', 
                'building',
                'assignments' => ['with' => ['lecturer']],
                'parentLesson' => ['with' => ['program']], 
                'childLessons' => ['with' => ['program']]
            ])
            ->first();

    }

    /**
     * Ders birleştirme için (aynı hocanın, aynı dönemde verdiği diğer dersler) aday ders listesini getirir.
     *
     * @param int $lecturerId Dersin hocasının ID'si
     * @param int $excludeLessonId Aramadan dışlanacak mevcut dersin ID'si
     * @param string $semester Yarıyıl (Güz/Bahar vb.)
     * @param string $academicYear Akademik yıl (Örn: 2023-2024)
     * @return Lesson[]
     * @throws \Exception
     */
    public function getCombineLessonList(?int $lecturerId, int $excludeLessonId, string $semester, string $academicYear): array
    {
        if (is_null($lecturerId)) {
            return [];
        }

        $stmt = $this->db->prepare("
            SELECT DISTINCT lesson_id 
            FROM lesson_assignments 
            WHERE lecturer_id = :lecturer_id 
              AND semester = :semester 
              AND academic_year = :academic_year 
              AND lesson_id != :exclude_lesson_id
        ");
        $stmt->execute([
            'lecturer_id'       => $lecturerId,
            'semester'          => $semester,
            'academic_year'     => $academicYear,
            'exclude_lesson_id' => $excludeLessonId,
        ]);
        $lessonIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        if (empty($lessonIds)) {
            return [];
        }

        /** @var Lesson $model */
        $model = new $this->modelClass;
        return $model->get()->where([
            'id' => ['in' => $lessonIds]
        ])->with([
            'program', 
            'lecturer' => ['semester' => $semester, 'academic_year' => $academicYear, 'with' => ['lessons']], 
            'department', 
            'parentLesson' => ['with' => ['program']], 
            'childLessons' => ['with' => ['program']]
        ])->all();
    }

    /**
     * Sınav birleştirme için aynı dönem ve akademik yıldaki diğer tüm dersleri getirir.
     *
     * Ders sayfasındaki "Sınav Birleştir" modalının aday ders listesidir. Hangi sınav türünde zaten bağlı
     * olduğu türe göre değiştiğinden burada elenmez; birleştirme sırasında LessonService kontrol eder.
     *
     * @param int $excludeLessonId Aramadan dışlanacak mevcut dersin ID'si
     * @param string $semester Yarıyıl
     * @param string $academicYear Akademik yıl
     * @return Lesson[]
     * @throws \Exception
     */
    public function getExamCombineLessonList(int $excludeLessonId, string $semester, string $academicYear): array
    {
        $stmt = $this->db->prepare("
            SELECT DISTINCT lesson_id 
            FROM lesson_assignments 
            WHERE semester = :semester 
              AND academic_year = :academic_year 
              AND lesson_id != :exclude_lesson_id
        ");
        $stmt->execute([
            'semester'          => $semester,
            'academic_year'     => $academicYear,
            'exclude_lesson_id' => $excludeLessonId,
        ]);
        $lessonIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        if (empty($lessonIds)) {
            return [];
        }

        /** @var Lesson $model */
        $model = new $this->modelClass;
        return $model->get()->where([
            'id' => ['in' => $lessonIds]
        ])->with(['program'])->all();
    }

    /**
     * Verilen derslerin sınav türüne göre bağlı olduğu (üst) dersin adını döner.
     * "Sınav Birleştir" modalındaki aday listede bağlı dersleri işaretlemek için kullanılır.
     * Gruplu derslerde sınav bağı ilk grupta tutulduğundan her grup ilk grubunun bağını gösterir.
     *
     * @param int[] $lessonIds
     * @return array<int, array<string, string>> [dersId => [examType => üst dersin tam adı]]
     * @throws \Exception
     */
    public function getExamParentNames(array $lessonIds, string $semester, string $academicYear): array
    {
        $lessonIds = array_values(array_unique(array_map('intval', $lessonIds)));
        if (empty($lessonIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($lessonIds), '?'));
        $examTypes = ExamType::values();
        $typePlaceholders = implode(',', array_fill(0, count($examTypes), '?'));
        // Her ders ilk grubuna (en küçük group_no > 0) çevrilir, bağ ilk grup üzerinden aranır
        $stmt = $this->db->prepare(
            "SELECT x.id AS lesson_id, c.type, c.parent_lesson_id
               FROM (SELECT l.id,
                            COALESCE((SELECT f.id FROM lessons f
                                       WHERE f.code = l.code AND f.program_id <=> l.program_id
                                         AND f.semester_no <=> l.semester_no AND f.group_no > 0 AND l.group_no > 0
                                       ORDER BY f.group_no, f.id LIMIT 1), l.id) AS first_id
                       FROM lessons l WHERE l.id IN ($placeholders)) x
               JOIN lesson_combinations c ON c.child_lesson_id = x.first_id
              WHERE c.type IN ($typePlaceholders) AND c.semester = ? AND c.academic_year = ?"
        );
        $stmt->execute([...$lessonIds, ...$examTypes, $semester, $academicYear]);
        $rows = $stmt->fetchAll(\PDO::FETCH_OBJ);
        if (empty($rows)) {
            return [];
        }

        $parents = [];
        $parentIds = array_values(array_unique(array_map(fn($row) => (int) $row->parent_lesson_id, $rows)));
        foreach ((new Lesson())->get()->where(['id' => ['in' => $parentIds]])->with(['program'])->all() as $parent) {
            $parents[(int) $parent->id] = $parent->getFullName(addCode: true, addProgram: true);
        }

        $result = [];
        foreach ($rows as $row) {
            if (isset($parents[(int) $row->parent_lesson_id])) {
                $result[(int) $row->lesson_id][$row->type] = $parents[(int) $row->parent_lesson_id];
            }
        }
        return $result;
    }

    /**
     * Dersin sınav birleştirme bağlantılarını sınav türüne göre gruplayarak döner.
     * Ders sayfasında hangi sınav türünde hangi derse bağlı olduğunu göstermek için kullanılır.
     * Gruplu derslerde bağlantılar ilk grupta tutulduğundan ilk grubun bağlantıları döner
     * ('lessonId' bağlantının sahibi olan ilk grubun ID'sidir; bağlantı kaldırma bu ID ile yapılır).
     *
     * @param int $lessonId
     * @param string $semester
     * @param string $academicYear
     * @return array{lessonId: int, parents: array<int, array{lesson: Lesson, examTypes: ExamType[]}>, children: array<int, array{lesson: Lesson, examTypes: ExamType[]}>}
     * @throws \Exception
     */
    public function getExamCombinationsByType(int $lessonId, string $semester, string $academicYear): array
    {
        $lesson = (new Lesson())->find($lessonId);
        if ($lesson) {
            $lessonId = (int) $lesson->getExamGroupLessons()[0]->id;
        }
        $result = ['lessonId' => $lessonId, 'parents' => [], 'children' => []];
        $examTypes = ExamType::values();
        $typePlaceholders = implode(',', array_fill(0, count($examTypes), '?'));
        $stmt = $this->db->prepare(
            "SELECT parent_lesson_id, child_lesson_id, type FROM lesson_combinations
              WHERE (parent_lesson_id = ? OR child_lesson_id = ?)
                AND type IN ($typePlaceholders) AND semester = ? AND academic_year = ?"
        );
        $stmt->execute([$lessonId, $lessonId, ...$examTypes, $semester, $academicYear]);
        $combinations = $stmt->fetchAll(\PDO::FETCH_OBJ);
        if (empty($combinations)) {
            return $result;
        }

        $relatedIds = [];
        foreach ($combinations as $combination) {
            $relatedIds[] = (int) ($combination->parent_lesson_id == $lessonId ? $combination->child_lesson_id : $combination->parent_lesson_id);
        }
        $lessons = [];
        foreach ((new Lesson())->get()->where(['id' => ['in' => array_values(array_unique($relatedIds))]])->with(['program'])->all() as $lesson) {
            $lessons[(int) $lesson->id] = $lesson;
        }

        // Sınav türleri her zaman ExamType sırasıyla (vize, final, bütünleme) listelenir
        $order = array_flip(ExamType::values());
        usort($combinations, fn($a, $b) => $order[$a->type] <=> $order[$b->type]);
        foreach ($combinations as $combination) {
            $isParentSide = $combination->child_lesson_id == $lessonId;
            $relatedId = (int) ($isParentSide ? $combination->parent_lesson_id : $combination->child_lesson_id);
            if (!isset($lessons[$relatedId])) {
                continue;
            }
            $key = $isParentSide ? 'parents' : 'children';
            $result[$key][$relatedId]['lesson'] = $lessons[$relatedId];
            $result[$key][$relatedId]['examTypes'][] = ExamType::from($combination->type);
        }
        return $result;
    }


    /**
     * Belirtilen programa ve yarıyıllara ait dersleri ilişkileriyle birlikte getirir.
     *
     * @param int $programId
     * @param array $semesters
     * @param string $semester
     * @param string $academicYear
     * @return Lesson[]
     * @throws \Exception
     */
    public function getLessonsByProgramAndSemesters(int $programId, array $semesters, string $semester, string $academicYear): array
    {
        $where = ['program_id' => $programId];
        if (!empty($semesters)) {
            $where['semester_no'] = ['in' => $semesters];
        }

        /** @var Lesson $model */
        $model = new $this->modelClass;
        return $model->get()->where($where)->with([
            'program',
            'department',
            'building',
            'lecturer' => ['semester' => $semester, 'academic_year' => $academicYear],
            'parentLesson' => ['with' => ['program']]
        ])->all();
    }

    /**
     * Yarıyılı verilen dönemin programında görünmeyen dersleri bulur (Güz'de 4, Bahar'da 3; bkz. getSuggestedSemesterNo).
     *
     * @param bool $onlyAssigned Yalnızca o dönemde hocası olan dersler
     * @return array<int, array{id: int, code: string, name: string, program_id: int, program: string, from: int, to: int}>
     */
    public function findLessonsInWrongSemester(string $semester, string $academicYear, bool $onlyAssigned = true): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT l.id, l.code, l.name, l.program_id, p.name AS program, l.semester_no
             FROM lessons l JOIN programs p ON p.id = l.program_id
             WHERE ? = 0 OR EXISTS (SELECT 1 FROM lesson_assignments a WHERE a.lesson_id = l.id AND a.semester = ? AND a.academic_year = ?)
             ORDER BY p.name, l.code, l.id'
        );
        $stmt->execute([(int) $onlyAssigned, $semester, $academicYear]);

        $rotates = [];
        $found = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $programId = (int) $row['program_id'];
            $rotates[$programId] ??= (new ProgramRepository())->rotatesSemesters($programId);
            $from = (int) $row['semester_no'];
            $to = getSuggestedSemesterNo($from, $semester, $rotates[$programId]);
            if ($to !== $from) {
                $found[] = ['id' => (int) $row['id'], 'code' => $row['code'], 'name' => $row['name'],
                    'program_id' => $programId, 'program' => $row['program'], 'from' => $from, 'to' => $to];
            }
        }
        return $found;
    }

    /**
     * Yarıyılı kaymış dersleri düzeltir ve bu sürede yanlış yarıyılın program takvimine yazılan öğeleri doğru takvime taşır.
     * Çağıran, işlemi transaction içinde yapmalıdır.
     *
     * @param array $lessons findLessonsInWrongSemester sonucu
     * @return int[] Taşınan öğe kimlikleri
     * @throws \RuntimeException Doğru takvimde aynı saatte başka kayıt varsa
     */
    public function moveLessonsToRightSemester(array $lessons, string $semester, string $academicYear): array
    {
        $db = Database::getConnection();
        $update = $db->prepare('UPDATE lessons SET semester_no = ? WHERE id = ?');
        $shifts = [];
        foreach ($lessons as $lesson) {
            $update->execute([$lesson['to'], $lesson['id']]);
            $shifts["{$lesson['program_id']}|{$lesson['from']}"] = $lesson;
        }

        $schedules = $db->prepare("SELECT id, type FROM schedules WHERE owner_type = 'program' AND owner_id = ? AND semester_no = ? AND semester = ? AND academic_year = ?");
        $target = $db->prepare("SELECT id FROM schedules WHERE owner_type = 'program' AND owner_id = ? AND semester_no = ? AND semester = ? AND academic_year = ? AND type = ?");
        $overlap = $db->prepare('SELECT a.id AS moved, b.id AS existing FROM schedule_items a JOIN schedule_items b
             ON b.schedule_id = ? AND a.day_index = b.day_index AND a.week_index = b.week_index AND a.start_time < b.end_time AND b.start_time < a.end_time
             WHERE a.schedule_id = ? LIMIT 1');
        $items = $db->prepare('SELECT id FROM schedule_items WHERE schedule_id = ?');
        $moved = [];
        foreach ($shifts as $shift) {
            $schedules->execute([$shift['program_id'], $shift['from'], $semester, $academicYear]);
            foreach ($schedules->fetchAll(\PDO::FETCH_ASSOC) as $wrong) {
                $items->execute([$wrong['id']]);
                $itemIds = array_map('intval', $items->fetchAll(\PDO::FETCH_COLUMN));
                if (!$itemIds) {
                    continue;
                }
                $target->execute([$shift['program_id'], $shift['to'], $semester, $academicYear, $wrong['type']]);
                $targetId = $target->fetchColumn();
                if ($targetId === false) {
                    $db->prepare('UPDATE schedules SET semester_no = ? WHERE id = ?')->execute([$shift['to'], $wrong['id']]);
                } else {
                    $overlap->execute([$targetId, $wrong['id']]);
                    if ($clash = $overlap->fetch(\PDO::FETCH_ASSOC)) {
                        throw new \RuntimeException("{$shift['program']} programında {$clash['moved']} numaralı öğe, aynı saatteki {$clash['existing']} numaralı öğeyle çakışıyor. Hiçbir değişiklik yapılmadı.");
                    }
                    $db->prepare('UPDATE schedule_items SET schedule_id = ? WHERE schedule_id = ?')->execute([$targetId, $wrong['id']]);
                }
                $moved = array_merge($moved, $itemIds);
            }
        }
        return $moved;
    }
}
