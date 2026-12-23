<?php

namespace Tests\Integration;

use App\Controllers\Auth\PasswordResetController;
use App\DTOs\ScheduleItemDTO;
use App\Enums\ClassroomType;
use App\Enums\OwnerType;
use App\Models\Department;
use App\Models\Lesson;
use App\Models\ScheduleItem;
use App\Models\ScheduleNote;
use App\Models\User;
use App\Repositories\ScheduleRepository;
use App\Services\DepartmentService;
use App\Services\Schedule\AvailabilityService;
use App\Services\Schedule\ExamScheduleService;
use App\Services\Schedule\ScheduleService;
use Tests\BaseTestCase;

/**
 * Güvenlik/veri kaybı incelemesinde bulunan hataların düzeltmelerini doğrular (doğruluk grubu).
 * Yetki (erişim denetimi) düzeltmeleri ayrı bir testte ele alınır.
 */
class SecurityReviewFixesTest extends BaseTestCase
{
    private ExamScheduleService $exam;
    private int $unitId;
    private int $deptId;
    private int $progId;
    private int $buildingId;
    private int $classroomId;
    private int $observerId;
    private int $lessonId;
    private int $programScheduleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exam = new ExamScheduleService();
        $r = rand(1000, 9999);
        $this->unitId = $this->insert('units', ['name' => "SR Unit $r", 'type' => 'myo', 'active' => 1]);
        $this->deptId = $this->insert('departments', ['name' => "SR Dept $r", 'unit_id' => $this->unitId, 'active' => 1]);
        $this->progId = $this->insert('programs', ['name' => "SR Prog $r", 'department_id' => $this->deptId, 'active' => 1]);
        $this->buildingId = $this->insert('buildings', ['name' => "SR Bldg $r", 'unit_id' => $this->unitId]);
        $this->classroomId = $this->insert('classrooms', [
            'name' => "SR C$r", 'type' => ClassroomType::CLASSROOM->value,
            'class_size' => 50, 'exam_size' => 40, 'building_id' => $this->buildingId,
        ]);
        $this->observerId = $this->insert('users', [
            'name' => 'Goz', 'last_name' => 'Etmen', 'mail' => "sr_obs_$r@test.com",
            'role' => 'lecturer', 'department_id' => $this->deptId, 'unit_id' => $this->unitId,
        ]);
        $this->lessonId = $this->insert('lessons', [
            'name' => 'Ders', 'code' => "SR$r", 'hours' => 3, 'department_id' => $this->deptId,
            'program_id' => $this->progId, 'building_id' => $this->buildingId,
            'classroom_type' => ClassroomType::CLASSROOM->value, 'semester_no' => 1, 'type' => 1,
        ]);
        $this->programScheduleId = $this->insert('schedules', [
            'type' => 'final-exam', 'owner_type' => OwnerType::PROGRAM->value, 'owner_id' => $this->progId,
            'semester_no' => 1, 'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0,
        ]);
    }

    private function examDto(int $day, ?int $id = null): ScheduleItemDTO
    {
        return ScheduleItemDTO::fromArray([
            'id' => $id, 'schedule_id' => $this->programScheduleId, 'day_index' => $day, 'week_index' => 0,
            'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'single',
            'data' => [['lesson_id' => $this->lessonId]],
            'detail' => ['assignments' => [[
                'classroom_id' => $this->classroomId,
                'observers' => [['id' => $this->observerId, 'name' => 'Goz Etmen']],
            ]]],
        ]);
    }

    private function programItemCount(): int
    {
        return count((new ScheduleItem())->get()->where(['schedule_id' => $this->programScheduleId])->all());
    }

    private function observerItemCount(): int
    {
        $s = (new ScheduleRepository())->findByOwnerAndPeriod(OwnerType::USER->value, $this->observerId, '2025 - 2026', 'Güz', 'final-exam');
        return $s ? count((new ScheduleItem())->get()->where(['schedule_id' => $s->id])->all()) : 0;
    }

    /** Bölüm kaydedilince başkanın şifresi yeniden hash'lenmemeli (giriş bozulmamalı). */
    public function testDepartmentSaveKeepsChairpersonPassword(): void
    {
        $hash = password_hash('123456', PASSWORD_DEFAULT);
        $chairId = $this->insert('users', [
            'name' => 'Bas', 'last_name' => 'Kan', 'mail' => 'sr_chair_' . rand(1000, 9999) . '@test.com',
            'role' => 'department_head', 'department_id' => $this->deptId, 'unit_id' => $this->unitId,
            'password' => $hash,
        ]);
        /** @var Department $dept */
        $dept = (new Department())->find($this->deptId);
        $dept->chairperson_id = $chairId;

        (new DepartmentService())->updateDepartment($dept);

        $reloaded = (new User())->find($chairId);
        $this->assertTrue(password_verify('123456', (string) $reloaded->password), 'Başkanın şifresi bozulmamalı');
    }

    /** Gözetmen silinince (kaynak temizliği) bağlı olduğu sınav programda kalmalı. */
    public function testWipingObserverKeepsExamInProgram(): void
    {
        $this->exam->saveExamScheduleItems([$this->examDto(1)]);
        $this->assertSame(1, $this->programItemCount());
        $this->assertSame(1, $this->observerItemCount());

        (new ScheduleService())->wipeResourceSchedules(OwnerType::USER->value, $this->observerId);

        $this->assertSame(1, $this->programItemCount(), 'Gözetmen silinince program sınavı kalmalı');
        $this->assertSame(0, $this->observerItemCount(), 'Gözetmenin kendi kaydı silinmeli');
    }

    /** Kilitli sınav taşınırken silme başarısız olursa işlem durur, çift kayıt oluşmaz. */
    public function testMovingLockedExamThrowsAndDoesNotDuplicate(): void
    {
        $this->exam->saveExamScheduleItems([$this->examDto(1)]);
        $item = (new ScheduleItem())->get()->where(['schedule_id' => $this->programScheduleId, 'day_index' => 1])->first();
        $detail = $item->detail;
        $detail['is_locked'] = true;
        $item->detail = $detail;
        $item->update();

        $threw = false;
        try {
            $this->exam->moveExamScheduleItems([$this->examDto(3)], [$this->examDto(1, (int) $item->id)]);
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Kilitli sınavın taşınması istisna fırlatmalı');
        $this->assertSame(1, $this->programItemCount(), 'Sınav çoğalmamalı (hâlâ tek kayıt)');
    }

    /** Kısa şifreyle sıfırlama, sistem hatası değil alan hatası döndürmeli. */
    public function testResetPasswordShortReturnsValidationError(): void
    {
        $res = (new PasswordResetController())->resetPassword([
            'token' => 'gecersiz', 'email' => 'a@b.com', 'password' => '123', 'password_confirmation' => '123',
        ]);
        $this->assertSame('error', $res['status']);
        $this->assertArrayHasKey('password', $res['errors']);
    }

    /** Aynı kodlu gruplu dersler farklı programlardaysa tek sınav kartına birleşmemeli. */
    public function testGroupExamLessonsSeparatesDifferentPrograms(): void
    {
        $make = function (int $programId) {
            $l = new Lesson();
            $l->code = 'ORTAK';
            $l->group_no = 1;
            $l->program_id = $programId;
            $l->semester_no = 1;
            $l->name = 'Ders';
            return $l;
        };
        $m = new \ReflectionMethod(AvailabilityService::class, 'groupExamLessons');
        $result = $m->invoke(new AvailabilityService(), [$make(101), $make(202)], 'midterm-exam');
        $this->assertCount(2, $result, 'Farklı programlardaki aynı kodlu gruplar ayrı kart olmalı');
    }

    /** Kullanıcı metni seri çözülerek nesneye/diziye çevrilmemeli; array sütunları çözülmeye devam etmeli. */
    public function testFillDoesNotDeserializeUserTextIntoString(): void
    {
        $note = new ScheduleNote();
        $note->fill(['note' => 'a:0:{}']);
        $this->assertSame('a:0:{}', $note->note, 'Metin alanı olduğu gibi kalmalı');

        $note2 = new ScheduleNote();
        $note2->fill(['note' => 'O:8:"stdClass":0:{}']);
        $this->assertIsString($note2->note, 'Nesne üretilmemeli');

        $item = new ScheduleItem();
        $item->fill(['data' => serialize([['lesson_id' => 5]])]);
        $this->assertSame([['lesson_id' => 5]], $item->data, 'Array sütunu seri çözülmeye devam etmeli');
    }
}
