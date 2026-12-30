<?php

namespace App\Repositories;

use App\Enums\ExamType;
use App\Models\LessonCombination;
use Exception;

class LessonCombinationRepository extends BaseRepository
{
    protected string $modelClass = LessonCombination::class;

    /**
     * Yalnızca verilen sınav türü için kombinasyon kaydı oluşturur.
     * combineExamLesson işleminde kullanılır.
     *
     * @param int      $parentId
     * @param int      $childId
     * @param ExamType $examType
     * @param string   $semester
     * @param string   $academicYear
     * @throws Exception
     */
    public function createExamLink(int $parentId, int $childId, ExamType $examType, string $semester, string $academicYear): void
    {
        $this->createLink($parentId, $childId, $examType->value, $semester, $academicYear);
    }

    /**
     * Verilen türde ('lesson' veya ExamType değeri) kombinasyon kaydı oluşturur.
     *
     * @throws Exception
     */
    public function createLink(int $parentId, int $childId, string $type, string $semester, string $academicYear): void
    {
        $lc = new LessonCombination();
        $lc->parent_lesson_id = $parentId;
        $lc->child_lesson_id  = $childId;
        $lc->type             = $type;
        $lc->semester         = $semester;
        $lc->academic_year    = $academicYear;
        $lc->create();
    }

    /**
     * Bir dersin (eski üst ders) bu dönemdeki tüm alt bağlantılarını, bağlantı türüne göre yeni üst derslere taşır.
     * combineLesson sırasında bağlanan dersin alt derslerini zincir oluşmaması için yeni köke aktarmak için kullanılır.
     * Yalnızca parent_lesson_id = $oldParentId olan satırlar taşınır; alt dersin başka derslere olan bağlantıları korunur.
     *
     * @param int                $oldParentId
     * @param array<string, int> $newParentByType Bağlantı türü ('lesson' / ExamType değeri) => yeni üst ders ID'si
     * @param string             $semester
     * @param string             $academicYear
     * @return array<string, int[]> Bağlantı türü => taşınan alt ders ID'leri
     * @throws Exception
     */
    public function reparentChildrenOf(int $oldParentId, array $newParentByType, string $semester, string $academicYear): array
    {
        $moved = [];
        foreach ($newParentByType as $type => $newParentId) {
            /** @var LessonCombination[] $combinations */
            $combinations = (new LessonCombination())->get()->where([
                'parent_lesson_id' => $oldParentId,
                'type'             => $type,
                'semester'         => $semester,
                'academic_year'    => $academicYear,
            ])->all();
            foreach ($combinations as $combination) {
                $combination->parent_lesson_id = $newParentId;
                $combination->update();
                $moved[$type][] = (int) $combination->child_lesson_id;
            }
        }
        return $moved;
    }

    /**
     * Bir child dersin lesson tipindeki parent bağlantısını kaldırır.
     * deleteParentLesson işleminde kullanılır.
     *
     * @param int    $childId
     * @param string $semester
     * @param string $academicYear
     * @throws Exception
     */
    public function deleteLessonLink(int $childId, string $semester, string $academicYear): void
    {
        (new LessonCombination())->get()->where([
            'child_lesson_id' => $childId,
            'type'            => 'lesson',
            'semester'        => $semester,
            'academic_year'   => $academicYear,
        ])->delete();
    }

    /**
     * Bir child dersin verilen sınav türündeki parent bağlantısını kaldırır.
     * deleteExamParentLesson işleminde kullanılır; diğer sınav türlerindeki bağlantılar korunur.
     *
     * @param int      $childId
     * @param ExamType $examType
     * @param string   $semester
     * @param string   $academicYear
     * @throws Exception
     */
    public function deleteExamLink(int $childId, ExamType $examType, string $semester, string $academicYear): void
    {
        (new LessonCombination())->get()->where([
            'child_lesson_id' => $childId,
            'type'            => $examType->value,
            'semester'        => $semester,
            'academic_year'   => $academicYear,
        ])->delete();
    }

    /**
     * Bir dersi referans eden tüm kombinasyon kayıtlarını başka bir derse yönlendirir.
     * Merge işlemlerinde kaynak ders silinmeden önce çağrılmalıdır.
     * Hedef ders için zaten var olan (unique constraint çakışması yaratacak) satırlar atlanır.
     *
     * @param int $sourceLessonId  Taşınmak istenen (silinecek) dersin ID'si
     * @param int $targetLessonId  Kombinasyonların devredileceği dersin ID'si
     * @throws Exception
     */
    public function transferCombinations(int $sourceLessonId, int $targetLessonId): void
    {
        // parent_lesson_id olarak geçen satırlar
        $stmt = $this->db->prepare(
            "UPDATE lesson_combinations
                SET parent_lesson_id = :new_id
              WHERE parent_lesson_id = :old_id
                AND child_lesson_id <> :new_id_self
                AND NOT EXISTS (
                    SELECT 1 FROM (SELECT * FROM lesson_combinations) AS lc2
                     WHERE lc2.parent_lesson_id = :new_id2
                       AND lc2.child_lesson_id  = lesson_combinations.child_lesson_id
                       AND lc2.type             = lesson_combinations.type
                       AND lc2.semester         = lesson_combinations.semester
                       AND lc2.academic_year    = lesson_combinations.academic_year
                )"
        );
        $stmt->execute([
            ':new_id'      => $targetLessonId,
            ':old_id'      => $sourceLessonId,
            ':new_id2'     => $targetLessonId,
            ':new_id_self' => $targetLessonId,
        ]);

        // child_lesson_id olarak geçen satırlar
        $stmt2 = $this->db->prepare(
            "UPDATE lesson_combinations
                SET child_lesson_id = :new_id
              WHERE child_lesson_id = :old_id
                AND parent_lesson_id <> :new_id_self
                AND NOT EXISTS (
                    -- unique (child_lesson_id, type, semester, academic_year): hedef ders o türde zaten
                    -- bir derse bağlıysa (üst ders farklı olsa da) satır taşınmaz, kaynakla birlikte silinir
                    SELECT 1 FROM (SELECT * FROM lesson_combinations) AS lc2
                     WHERE lc2.child_lesson_id  = :new_id2
                       AND lc2.type             = lesson_combinations.type
                       AND lc2.semester         = lesson_combinations.semester
                       AND lc2.academic_year    = lesson_combinations.academic_year
                )"
        );
        $stmt2->execute([
            ':new_id'      => $targetLessonId,
            ':old_id'      => $sourceLessonId,
            ':new_id2'     => $targetLessonId,
            ':new_id_self' => $targetLessonId,
        ]);
    }

    /**
     * Finalde birleştirilmiş, bütünlemede aynı üst derse bağlı olmayan dersler.
     * bin/combine_makeup_exams.php tarafından kullanılır.
     *
     * @return array<int, array{parent_lesson_id: int, child_lesson_id: int, makeup_parent_id: int|null}>
     *         makeup_parent_id: dersin bütünlemede bağlı olduğu başka üst ders (yoksa null)
     */
    public function findFinalLinksWithoutSameMakeupLink(string $semester, string $academicYear): array
    {
        $stmt = $this->db->prepare(
            "SELECT f.parent_lesson_id, f.child_lesson_id, m.parent_lesson_id AS makeup_parent_id
               FROM lesson_combinations f
               LEFT JOIN lesson_combinations m
                 ON m.child_lesson_id = f.child_lesson_id AND m.type = ?
                AND m.semester = f.semester AND m.academic_year = f.academic_year
              WHERE f.type = ? AND f.semester = ? AND f.academic_year = ?
                AND (m.id IS NULL OR m.parent_lesson_id <> f.parent_lesson_id)
              ORDER BY f.parent_lesson_id, f.child_lesson_id"
        );
        $stmt->execute([ExamType::MAKEUP->value, ExamType::FINAL->value, $semester, $academicYear]);

        return array_map(fn(array $row) => [
            'parent_lesson_id' => (int) $row['parent_lesson_id'],
            'child_lesson_id' => (int) $row['child_lesson_id'],
            'makeup_parent_id' => $row['makeup_parent_id'] === null ? null : (int) $row['makeup_parent_id'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }
}
