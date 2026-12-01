<?php

namespace Tests\Integration;

use Tests\BaseTestCase;
use App\Enums\ExamType;
use App\Models\Lesson;
use App\Repositories\LessonCombinationRepository;

class LessonCombinationReparentTest extends BaseTestCase
{
    private int $programId;

    protected function setUp(): void
    {
        parent::setUp();

        $unitId = $this->insert('units', [
            'name' => 'Test Unit ' . rand(1000, 9999),
            'type' => 'myo',
            'active' => 1
        ]);
        $deptId = $this->insert('departments', [
            'name' => 'Test Dept ' . rand(1000, 9999),
            'unit_id' => $unitId,
            'active' => 1
        ]);
        $this->programId = $this->insert('programs', [
            'name' => 'Test Program ' . rand(1000, 9999),
            'department_id' => $deptId,
            'active' => 1
        ]);
    }

    private function createLesson(string $code): int
    {
        return $this->insert('lessons', [
            'code' => $code . rand(1000, 9999),
            'name' => 'Ders ' . $code,
            'program_id' => $this->programId,
            'semester_no' => 1,
        ]);
    }

    private function createLink(int $parentId, int $childId, string $type): int
    {
        return $this->insert('lesson_combinations', [
            'parent_lesson_id' => $parentId,
            'child_lesson_id' => $childId,
            'type' => $type,
            'semester' => getSettingValue('semester'),
            'academic_year' => getSettingValue('academic_year'),
        ]);
    }

    private function parentOf(int $combinationId): int
    {
        $stmt = $this->getDb()->prepare("SELECT parent_lesson_id FROM lesson_combinations WHERE id = ?");
        $stmt->execute([$combinationId]);
        return (int)$stmt->fetchColumn();
    }

    public function testReparentChildrenOfMovesOnlyGivenTypes(): void
    {
        $oldParent = $this->createLesson('OLD');
        $newParent = $this->createLesson('NEW');
        $grandChild = $this->createLesson('GC');

        $midtermLink = $this->createLink($oldParent, $grandChild, ExamType::MIDTERM->value);
        $finalLink = $this->createLink($oldParent, $grandChild, ExamType::FINAL->value);
        $lessonLink = $this->createLink($oldParent, $grandChild, 'lesson');

        $moved = (new LessonCombinationRepository())->reparentChildrenOf($oldParent, [ExamType::MIDTERM->value => $newParent], getSettingValue('semester'), getSettingValue('academic_year'));

        $this->assertSame([ExamType::MIDTERM->value => [$grandChild]], $moved);
        $this->assertSame($newParent, $this->parentOf($midtermLink));
        $this->assertSame($oldParent, $this->parentOf($finalLink), 'Diğer sınav türündeki bağlantı taşınmamalı');
        $this->assertSame($oldParent, $this->parentOf($lessonLink));
    }

    public function testExamLinksAreScopedByExamType(): void
    {
        $parent = $this->createLesson('P');
        $child = $this->createLesson('C');
        $this->createLink($parent, $child, ExamType::MIDTERM->value);

        $lesson = (new Lesson())->find($child);
        $this->assertSame($parent, $lesson->getExamRootLessonId(ExamType::MIDTERM->value));
        $this->assertSame($child, $lesson->getExamRootLessonId(ExamType::FINAL->value), 'Vizede bağlı ders finalde bağımsız olmalı');

        (new LessonCombinationRepository())->deleteExamLink($child, ExamType::FINAL, getSettingValue('semester'), getSettingValue('academic_year'));
        $this->assertSame($parent, (new Lesson())->find($child)->getExamRootLessonId(ExamType::MIDTERM->value), 'Final bağlantısını kaldırmak vize bağlantısını bozmamalı');
    }

    public function testReparentChildrenOfLeavesLinksToOtherParentsUntouched(): void
    {
        $oldParent = $this->createLesson('OLD');
        $otherParent = $this->createLesson('OTH');
        $newRoot = $this->createLesson('NEW');
        $grandChild = $this->createLesson('GC');

        $lessonLink = $this->createLink($oldParent, $grandChild, 'lesson');
        // Alt dersin final bağlantısı eski üst derse değil başka bir derse gidiyor
        $finalLink = $this->createLink($otherParent, $grandChild, ExamType::FINAL->value);

        (new LessonCombinationRepository())->reparentChildrenOf($oldParent, ['lesson' => $newRoot, ExamType::FINAL->value => $newRoot], getSettingValue('semester'), getSettingValue('academic_year'));

        $this->assertSame($newRoot, $this->parentOf($lessonLink));
        $this->assertSame($otherParent, $this->parentOf($finalLink), 'Başka üst derse giden bağlantı taşınmamalı');
    }

    public function testTransferCombinationsSkipsRowsViolatingUniqueKey(): void
    {
        $source = $this->createLesson('SRC');
        $target = $this->createLesson('TRG');
        $parentA = $this->createLesson('PA');
        $parentB = $this->createLesson('PB');

        // Hedef ders finalde zaten başka bir derse bağlı; kaynağın final bağlantısı taşınamaz (unique)
        $this->createLink($parentA, $target, ExamType::FINAL->value);
        $sourceFinal = $this->createLink($parentB, $source, ExamType::FINAL->value);
        $sourceMidterm = $this->createLink($parentB, $source, ExamType::MIDTERM->value);

        (new LessonCombinationRepository())->transferCombinations($source, $target);

        $stmt = $this->getDb()->prepare("SELECT child_lesson_id FROM lesson_combinations WHERE id = ?");
        $stmt->execute([$sourceFinal]);
        $this->assertSame($source, (int) $stmt->fetchColumn(), 'Çakışan satır taşınmamalı');
        $stmt->execute([$sourceMidterm]);
        $this->assertSame($target, (int) $stmt->fetchColumn(), 'Çakışmayan tür taşınmalı');
    }

    public function testGetExamLinkedLessonIdsReturnsAllChildren(): void
    {
        $parent = $this->createLesson('P');
        $children = [];
        for ($i = 0; $i < 3; $i++) {
            $children[] = $child = $this->createLesson('C' . $i);
            $this->createLink($parent, $child, ExamType::MIDTERM->value);
        }

        $expected = array_merge([$parent], $children);
        sort($expected);

        foreach ([$parent, $children[0]] as $lessonId) {
            $ids = (new Lesson())->find($lessonId)->getExamLinkedLessonIds(ExamType::MIDTERM->value);
            sort($ids);
            $this->assertSame($expected, array_map('intval', $ids));
        }
    }
}
