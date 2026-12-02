<?php

namespace Tests\Integration;

use Tests\BaseTestCase;
use App\Core\Gate;
use App\Controllers\LessonController;
use App\Exceptions\AuthorizationException;
use App\Models\Lesson;
use App\Models\User;
use App\Repositories\LessonAssignmentRepository;
use App\Repositories\UserAffiliationRepository;
use function App\Helpers\getSettingValue;

/**
 * #134: Bölüm başkanı kendi bölümünün hocalarının başka bölümlerde verdiği derslerle birleştirme yapabilmeli.
 * Hoca bağlantıları (user_affiliations) döneme göre tutulur ve ders atamalarından türetilir.
 */
class LessonCombinePermissionTest extends BaseTestCase
{
    private int $unitId;
    private int $otherUnitId;
    /** Bilgisayar Programcılığı */
    private int $bpDeptId;
    private int $bpProgramId;
    /** Bankacılık */
    private int $bankDeptId;
    private int $bankProgramId;
    /** Başka birimdeki bir bölüm */
    private int $otherDeptId;
    private int $otherProgramId;
    private string $semester;
    private string $academicYear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->semester = getSettingValue('semester');
        $this->academicYear = getSettingValue('academic_year');

        $this->unitId = $this->insert('units', ['name' => 'Yetki Birim ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $this->otherUnitId = $this->insert('units', ['name' => 'Yetki Diğer Birim ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        [$this->bpDeptId, $this->bpProgramId] = $this->createDepartment($this->unitId, 'BP');
        [$this->bankDeptId, $this->bankProgramId] = $this->createDepartment($this->unitId, 'Bank');
        [$this->otherDeptId, $this->otherProgramId] = $this->createDepartment($this->otherUnitId, 'Diğer');
    }

    /** @return array{int, int} [bölüm, program] */
    private function createDepartment(int $unitId, string $name): array
    {
        $deptId = $this->insert('departments', ['name' => "$name Bölüm " . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $programId = $this->insert('programs', ['name' => "$name Program " . rand(1000, 9999), 'department_id' => $deptId, 'active' => 1]);
        return [$deptId, $programId];
    }

    private function createUser(string $role, ?int $deptId, ?int $programId = null, ?int $unitId = null): int
    {
        return $this->insert('users', [
            'mail' => $role . '_' . uniqid() . '@test.com',
            'name' => 'Test',
            'last_name' => ucfirst($role),
            'role' => $role,
            'unit_id' => $unitId ?? $this->unitId,
            'department_id' => $deptId,
            'program_id' => $programId,
        ]);
    }

    private function createLesson(int $deptId, int $programId, ?int $lecturerId = null): int
    {
        $lessonId = $this->insert('lessons', [
            'code' => 'YTK' . rand(10000, 99999),
            'name' => 'Yetki Dersi',
            'department_id' => $deptId,
            'program_id' => $programId,
            'semester_no' => 1,
        ]);
        if ($lecturerId) {
            (new LessonAssignmentRepository())->upsert($lessonId, $lecturerId, $this->semester, $this->academicYear);
        }
        return $lessonId;
    }

    private function actAs(int $userId): void
    {
        $sessionKey = $_ENV["SESSION_KEY"] ?? 'user_id';
        $this->resetAuth();
        $_SESSION[$sessionKey] = $userId;
    }

    private function lesson(int $id): Lesson
    {
        return (new Lesson())->where(['id' => $id])->with(['department'])->first();
    }

    /** @return int[] Hocanın verilen dönemde bağlı olduğu bölümler */
    private function affiliatedDepartments(int $lecturerId, ?string $semester = null, ?string $academicYear = null): array
    {
        $affiliations = (new UserAffiliationRepository())->findForUser($lecturerId, $semester, $academicYear);
        $ids = array_map(fn($a) => (int) $a->department_id, $affiliations);
        sort($ids);
        return $ids;
    }

    /** LessonController::authorizeCombineLessons (private) çağrısı; dönem verilmezse aktif dönem */
    private function authorizeCombine(int ...$lessonIds): array
    {
        return $this->authorizeCombineIn($this->semester, $this->academicYear, ...$lessonIds);
    }

    private function authorizeCombineIn(string $semester, string $academicYear, int ...$lessonIds): array
    {
        $method = new \ReflectionMethod(LessonController::class, 'authorizeCombineLessons');
        return $method->invoke(new LessonController(), 'Birleştirme yetkiniz yok', $semester, $academicYear, ...$lessonIds);
    }

    // ── Hoca bağlantıları (user_affiliations) ──────────────────────────────────

    public function testAssignmentCreatesAffiliationForPeriodOnly(): void
    {
        $bpLecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $this->createLesson($this->bpDeptId, $this->bpProgramId, $bpLecturer);
        $this->createLesson($this->bankDeptId, $this->bankProgramId, $bpLecturer);

        // Kadrosundaki ders bağlantı oluşturmaz; başka bölümdeki ders oluşturur
        $this->assertSame([$this->bankDeptId], $this->affiliatedDepartments($bpLecturer));
        // Başka dönemde bağlantı yoktur
        $this->assertSame([], $this->affiliatedDepartments($bpLecturer, $this->semester, '1999 - 2000'));
    }

    public function testChangingLecturerMovesAffiliation(): void
    {
        $first = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $second = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $bankLesson = $this->createLesson($this->bankDeptId, $this->bankProgramId, $first);
        $this->assertSame([$this->bankDeptId], $this->affiliatedDepartments($first));

        (new LessonAssignmentRepository())->upsert($bankLesson, $second, $this->semester, $this->academicYear);

        $this->assertSame([], $this->affiliatedDepartments($first), 'Dersi bırakan hocanın bağlantısı kalkmalı');
        $this->assertSame([$this->bankDeptId], $this->affiliatedDepartments($second));
    }

    public function testDeletingAssignmentRemovesAffiliationButKeepsOtherLessonsInSameDepartment(): void
    {
        $lecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $bankLesson1 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $lecturer);
        $bankLesson2 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $lecturer);

        (new LessonAssignmentRepository())->deleteAssignment($bankLesson1, $this->semester, $this->academicYear);
        $this->assertSame([$this->bankDeptId], $this->affiliatedDepartments($lecturer), 'Bölümde başka dersi sürüyor');

        (new LessonAssignmentRepository())->deleteAssignment($bankLesson2, $this->semester, $this->academicYear);
        $this->assertSame([], $this->affiliatedDepartments($lecturer));
    }

    public function testMovingLessonToAnotherDepartmentUpdatesAffiliation(): void
    {
        $lecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $lessonId = $this->createLesson($this->bankDeptId, $this->bankProgramId, $lecturer);

        $lesson = (new Lesson())->find($lessonId);
        $lesson->department_id = $this->otherDeptId;
        $lesson->program_id = $this->otherProgramId;
        (new \App\Services\LessonService())->updateLesson($lesson);

        $this->assertSame([$this->otherDeptId], $this->affiliatedDepartments($lecturer));
    }

    public function testScheduleNoteQueriesRunWithAffiliationPeriodFilter(): void
    {
        $lecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $this->createLesson($this->bankDeptId, $this->bankProgramId, $lecturer);
        $repo = new \App\Repositories\ScheduleNoteRepository();

        // Her iki sorgu da parametre uyuşmazlığı olmadan çalışmalı (HY093 regresyonu)
        $this->assertIsArray($repo->getProgramNotes($this->bankProgramId, $this->academicYear, $this->semester, 'lesson'));
        $this->assertIsArray($repo->getUnitNotes($this->unitId, $this->academicYear, $this->semester, 'lesson'));
    }

    // ── Birleştirme yetkisi (#134) ──────────────────────────────────────────────

    public function testDepartmentHeadCanCombineLessonsOfOwnLecturerInOtherDepartment(): void
    {
        $head = $this->createUser('department_head', $this->bpDeptId);
        $bpLecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $bankLecturer = $this->createUser('lecturer', $this->bankDeptId, $this->bankProgramId);

        $ownLesson = $this->createLesson($this->bpDeptId, $this->bpProgramId, $bpLecturer);
        $bankLessonOfOwnLecturer = $this->createLesson($this->bankDeptId, $this->bankProgramId, $bpLecturer);
        $bankLesson = $this->createLesson($this->bankDeptId, $this->bankProgramId, $bankLecturer);

        $this->actAs($head);
        $this->assertTrue(Gate::check('combine', $this->lesson($ownLesson)));
        $this->assertTrue(Gate::check('combine', $this->lesson($bankLessonOfOwnLecturer)), 'Kendi hocasının başka bölümdeki dersi');
        $this->assertFalse(Gate::check('combine', $this->lesson($bankLesson)));
    }

    public function testDepartmentHeadScopeIncludesLecturersAffiliatedWithDepartment(): void
    {
        // Türk Dili örneği: hoca başka birimin kadrosunda, hem BP'de hem Bankacılıkta ders veriyor
        $head = $this->createUser('department_head', $this->bpDeptId);
        $sharedLecturer = $this->createUser('lecturer', $this->otherDeptId, $this->otherProgramId, $this->otherUnitId);
        $this->createLesson($this->bpDeptId, $this->bpProgramId, $sharedLecturer);
        $bankLesson = $this->createLesson($this->bankDeptId, $this->bankProgramId, $sharedLecturer);

        $this->actAs($head);
        $this->assertTrue(Gate::check('combine', $this->lesson($bankLesson)));

        // Hoca bu dönem BP'de ders vermiyorsa bağlantı ve yetki kalkar
        $bpLessons = (new \App\Models\LessonAssignment())->get()->where(['lecturer_id' => $sharedLecturer])->all();
        foreach ($bpLessons as $assignment) {
            if ((int) $assignment->lesson_id !== $bankLesson) {
                (new LessonAssignmentRepository())->deleteAssignment($assignment->lesson_id, $this->semester, $this->academicYear);
            }
        }
        $this->actAs($head);
        $this->assertFalse(Gate::check('combine', $this->lesson($bankLesson)));
    }

    public function testSubManagerScopeIncludesLessonsOfOwnUnitLecturers(): void
    {
        $subManager = $this->createUser('submanager', null, null, $this->unitId);
        $bpLecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $otherLecturer = $this->createUser('lecturer', $this->otherDeptId, $this->otherProgramId, $this->otherUnitId);
        $otherUnitLessonOfOwnLecturer = $this->createLesson($this->otherDeptId, $this->otherProgramId, $bpLecturer);
        $otherUnitLesson = $this->createLesson($this->otherDeptId, $this->otherProgramId, $otherLecturer);

        $this->actAs($subManager);
        $this->assertTrue(Gate::check('combine', $this->lesson($otherUnitLessonOfOwnLecturer)));
        $this->assertFalse(Gate::check('combine', $this->lesson($otherUnitLesson)));
    }

    public function testCombiningRequiresAtLeastOneLessonInScope(): void
    {
        $head = $this->createUser('department_head', $this->bpDeptId);
        $bpLecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $bankLecturer = $this->createUser('lecturer', $this->bankDeptId, $this->bankProgramId);
        $ownLesson = $this->createLesson($this->bpDeptId, $this->bpProgramId, $bpLecturer);
        $bankLesson1 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $bankLecturer);
        $bankLesson2 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $bankLecturer);

        $this->actAs($head);
        // Kendi dersi + başka bölümün dersi: izin verilir, kapsam dışı ders (log için) döner
        $outOfScope = $this->authorizeCombine($ownLesson, $bankLesson1);
        $this->assertSame([$bankLesson1], array_map(fn(Lesson $l) => (int) $l->id, $outOfScope));
        // Üst ders başka bölümde olsa da izin verilir
        $this->assertCount(1, $this->authorizeCombine($bankLesson1, $ownLesson));

        // İki ders de kapsam dışı: reddedilir
        $this->expectException(AuthorizationException::class);
        $this->authorizeCombine($bankLesson1, $bankLesson2);
    }

    public function testCombineScopeUsesLecturerOfOperationPeriod(): void
    {
        $head = $this->createUser('department_head', $this->bpDeptId);
        $bpLecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $bankLecturer = $this->createUser('lecturer', $this->bankDeptId, $this->bankProgramId);
        // Bankacılık dersi aktif dönemde Bankacılık hocasında, başka bir dönemde BP hocasında
        $bankLesson1 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $bankLecturer);
        $bankLesson2 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $bankLecturer);
        $otherYear = '1999 - 2000';
        (new LessonAssignmentRepository())->upsert($bankLesson1, $bpLecturer, $this->semester, $otherYear);
        (new LessonAssignmentRepository())->upsert($bankLesson2, $bpLecturer, $this->semester, $otherYear);

        $this->actAs($head);
        // Aktif dönemde iki Bankacılık dersi de kapsam dışı
        try {
            $this->authorizeCombineIn($this->semester, $this->academicYear, $bankLesson1, $bankLesson2);
            $this->fail('Aktif dönemde iki ders de kapsam dışı olmalı');
        } catch (AuthorizationException) {
        }
        // İşlemin döneminde dersler BP hocasında: izin verilir
        $this->assertSame([], $this->authorizeCombineIn($this->semester, $otherYear, $bankLesson1, $bankLesson2));
    }

    public function testRemovingExamLinkViaSecondGroupUsesFirstGroupAndParentScope(): void
    {
        $head = $this->createUser('department_head', $this->bpDeptId);
        $bpLecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $bankLecturer = $this->createUser('lecturer', $this->bankDeptId, $this->bankProgramId);
        $root = $this->createLesson($this->bpDeptId, $this->bpProgramId, $bpLecturer);
        // Bankacılıkta iki gruplu ders; sınav bağı ilk grupta
        $code = 'GRP' . rand(10000, 99999);
        $groups = [];
        foreach ([1, 2] as $groupNo) {
            $groups[] = $this->insert('lessons', [
                'code' => $code, 'name' => 'Gruplu Ders', 'group_no' => $groupNo,
                'department_id' => $this->bankDeptId, 'program_id' => $this->bankProgramId, 'semester_no' => 1,
            ]);
            (new LessonAssignmentRepository())->upsert(end($groups), $bankLecturer, $this->semester, $this->academicYear);
        }
        $this->insert('lesson_combinations', [
            'parent_lesson_id' => $root, 'child_lesson_id' => $groups[0], 'type' => 'final-exam',
            'semester' => $this->semester, 'academic_year' => $this->academicYear,
        ]);

        // Başkan yalnızca üst dersin kapsamında; istek 2. grubun id'siyle gelir
        $this->actAs($head);
        $result = (new LessonController())->deleteExamParentLesson([
            // Arayüz gibi dönem gönderilmez; DTO aktif dönemi kullanır
            'id' => $groups[1], 'exam_type' => 'final-exam',
        ]);

        $this->assertSame('success', $result['status']);
        $stmt = $this->getDb()->prepare("SELECT COUNT(*) FROM lesson_combinations WHERE child_lesson_id = ? AND type = 'final-exam'");
        $stmt->execute([$groups[0]]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'İlk grubun sınav bağı kaldırılmalı');
    }

    public function testLecturerCannotCombineEvenOwnLessons(): void
    {
        $lecturer = $this->createUser('lecturer', $this->bpDeptId, $this->bpProgramId);
        $lesson1 = $this->createLesson($this->bpDeptId, $this->bpProgramId, $lecturer);
        $lesson2 = $this->createLesson($this->bankDeptId, $this->bankProgramId, $lecturer);

        $this->actAs($lecturer);
        $this->expectException(AuthorizationException::class);
        $this->authorizeCombine($lesson1, $lesson2);
    }
}
