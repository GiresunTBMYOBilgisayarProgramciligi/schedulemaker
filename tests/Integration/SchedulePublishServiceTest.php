<?php

namespace Tests\Integration;

use Tests\BaseTestCase;
use App\Services\Schedule\SchedulePublishService;
use App\Middlewares\AuthMiddleware;
use App\Models\Schedule;
use App\Models\User;

class SchedulePublishServiceTest extends BaseTestCase
{
    private SchedulePublishService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new SchedulePublishService();

        // Bekleyen değişiklikler oturumdaki kullanıcının yetkisine göre süzülür
        $admin = $this->insert('users', ['name' => 'Test', 'last_name' => 'Admin', 'mail' => uniqid('admin') . '@test.com', 'role' => 'admin']);
        $ref = new \ReflectionClass(AuthMiddleware::class);
        $ref->getProperty('currentUser')->setValue(null, (new User())->find($admin));
        $ref->getProperty('isResolved')->setValue(null, true);
    }

    public function testTogglePublish(): void
    {
        $scheduleId = $this->insert('schedules', [
            'type' => 'lesson',
            'owner_type' => 'program',
            'owner_id' => rand(1000, 9999),
            'semester_no' => 1,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);

        $res1 = $this->service->togglePublish($scheduleId);
        $this->assertEquals('success', $res1['status']);
        $this->assertTrue($res1['is_published']);

        $schedule = (new Schedule())->find($scheduleId);
        $this->assertTrue((bool)$schedule->is_published);
        $this->assertNotNull($schedule->published_at);

        // Tekrar toggle yapıldığında yayından kaldırılmalı
        $res2 = $this->service->togglePublish($scheduleId);
        $this->assertEquals('success', $res2['status']);
        $this->assertFalse($res2['is_published']);

        $scheduleUpdated = (new Schedule())->find($scheduleId);
        $this->assertFalse((bool)$scheduleUpdated->is_published);
        $this->assertNull($scheduleUpdated->published_at);
    }

    public function testTogglePublishOnProgramScheduleNotifiesCrossUnitLecturer(): void
    {
        $unitId = $this->insert('units', ['name' => 'Birim ' . rand(1000, 9999), 'type' => 'faculty', 'active' => 1]);
        $deptId = $this->insert('departments', ['name' => 'Bölüm ' . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $programId = $this->insert('programs', ['name' => 'Program ' . rand(1000, 9999), 'department_id' => $deptId, 'active' => 1]);

        $otherUnitId = $this->insert('units', ['name' => 'Diğer Birim ' . rand(1000, 9999), 'type' => 'faculty', 'active' => 1]);
        $mail = 'crossunit_' . uniqid() . '@example.com';
        $lecturerId = $this->insert('users', [
            'name' => 'Farklı',
            'last_name' => 'Birim',
            'mail' => $mail,
            'role' => 'lecturer',
            'unit_id' => $otherUnitId
        ]);

        $lessonId = $this->insert('lessons', [
            'code' => 'XB' . rand(1000, 9999),
            'name' => 'Ortak Ders',
            'program_id' => $programId,
            'semester_no' => 1
        ]);
        $this->insert('lesson_assignments', [
            'lesson_id' => $lessonId,
            'lecturer_id' => $lecturerId,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026'
        ]);

        $scheduleId = $this->insert('schedules', [
            'type' => 'lesson',
            'owner_type' => 'program',
            'owner_id' => $programId,
            'semester_no' => 1,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);

        $res = $this->service->togglePublish($scheduleId);
        $this->assertTrue($res['is_published']);
        $this->assertEquals(1, $res['cross_unit_notified']);

        $stmt = $this->getDb()->prepare("SELECT COUNT(*) FROM mail_queue WHERE to_email = ?");
        $stmt->execute([$mail]);
        $this->assertEquals(1, (int)$stmt->fetchColumn(), 'Farklı birim hocasına bilgilendirme maili kuyruğa eklenmeli');

        // Yayından kaldırma mail göndermemeli
        $res2 = $this->service->togglePublish($scheduleId);
        $this->assertFalse($res2['is_published']);
        $stmt->execute([$mail]);
        $this->assertEquals(1, (int)$stmt->fetchColumn());
    }

    public function testBulkPublishByUserSingleAndClassroomSingleScope(): void
    {
        $adminId = $this->insert('users', [
            'name' => 'Admin',
            'last_name' => 'User',
            'mail' => 'admin_' . uniqid() . '@example.com',
            'role' => 'admin'
        ]);

        $sessionKey = $_ENV["SESSION_KEY"] ?? 'user_id';
        $_SESSION[$sessionKey] = $adminId;

        $userId = $this->insert('users', [
            'name' => 'Tekil',
            'last_name' => 'Hoca',
            'mail' => 'tekilhoca_' . uniqid() . '@example.com',
            'role' => 'lecturer'
        ]);

        $userScheduleId = $this->insert('schedules', [
            'type' => 'lesson',
            'owner_type' => 'user',
            'owner_id' => $userId,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);

        $this->insert('schedule_items', [
            'schedule_id' => $userScheduleId,
            'day_index' => 1,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'status' => 'single',
            'data' => json_encode([['lesson_id' => 1]])
        ]);

        $unitId = $this->insert('units', [
            'name' => 'Mühendislik Fakültesi ' . rand(1000, 9999),
            'type' => 'faculty',
            'active' => 1
        ]);

        $buildingId = $this->insert('buildings', [
            'name' => 'A Blok',
            'unit_id' => $unitId
        ]);

        $classroomId = $this->insert('classrooms', [
            'name' => 'Derslik 101',
            'building_id' => $buildingId,
            'class_size' => 40
        ]);

        $classroomScheduleId = $this->insert('schedules', [
            'type' => 'lesson',
            'owner_type' => 'classroom',
            'owner_id' => $classroomId,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);

        $this->insert('schedule_items', [
            'schedule_id' => $classroomScheduleId,
            'day_index' => 1,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'status' => 'single',
            'data' => json_encode([['lesson_id' => 1]])
        ]);

        // 1. user_single scope ile yayınla
        $resUser = $this->service->bulkPublishByScope(
            scope: 'user_single',
            scopeId: $userId,
            semester: 'Güz',
            academicYear: '2025 - 2026',
            type: 'lesson',
            publishStatus: true
        );
        $this->assertEquals(1, $resUser['count']);

        $userSched = (new Schedule())->find($userScheduleId);
        $this->assertTrue((bool)$userSched->is_published);

        // 2. classroom_single scope ile yayınla
        $resClass = $this->service->bulkPublishByScope(
            scope: 'classroom_single',
            scopeId: $classroomId,
            semester: 'Güz',
            academicYear: '2025 - 2026',
            type: 'lesson',
            publishStatus: true
        );
        $this->assertEquals(1, $resClass['count']);

        $classSched = (new Schedule())->find($classroomScheduleId);
        $this->assertTrue((bool)$classSched->is_published);

        // 3. stats testi
        $statsUser = $this->service->getPublishStatsByScope(
            scope: 'user_single',
            scopeId: $userId,
            semester: 'Güz',
            academicYear: '2025 - 2026',
            type: 'lesson'
        );
        $this->assertEquals(1, $statsUser['total_count']);
        $this->assertEquals(1, $statsUser['published_count']);
        $this->assertTrue($statsUser['all_published']);
    }

    public function testRecordChangeAndGetPendingChangesGroupedByLecturer(): void
    {
        $this->getDb()->exec("DELETE FROM schedule_changes_queue");
        $unitId = $this->insert('units', [
            'name'   => 'Mühendislik Fakültesi ' . rand(1000, 9999),
            'type'   => 'faculty',
            'active' => 1
        ]);

        $deptId = $this->insert('departments', [
            'name'    => 'Bilgisayar Mühendisliği ' . rand(1000, 9999),
            'unit_id' => $unitId
        ]);

        $lecturerAId = $this->insert('users', [
            'name'          => 'Ali',
            'last_name'     => 'Veli',
            'mail'          => 'ali_' . uniqid() . '@example.com',
            'role'          => 'lecturer',
            'unit_id'       => $unitId,
            'department_id' => $deptId
        ]);

        $lecturerBId = $this->insert('users', [
            'name'      => 'Veli',
            'last_name' => 'Kaya',
            'mail'      => 'veli_' . uniqid() . '@example.com',
            'role'      => 'lecturer'
        ]);

        $scheduleId = $this->insert('schedules', [
            'type'          => 'lesson',
            'owner_type'    => 'user',
            'owner_id'      => $lecturerAId,
            'semester'      => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published'  => 1
        ]);

        // Kayıt ekle
        $this->service->recordChange($scheduleId, 'update', 'Matematik saati değiştirildi', $lecturerAId);
        $this->service->recordChange($scheduleId, 'add', 'Fizik dersi eklendi', $lecturerAId);
        $this->service->recordChange($scheduleId, 'delete', 'Kimya dersi silindi', $lecturerBId);

        $pending = $this->service->getPendingChangesGroupedByLecturer();

        $this->assertCount(2, $pending);

        // Ali Veli kontrolü
        $aliGroup = null;
        $veliGroup = null;
        foreach ($pending as $p) {
            if ($p['id'] === $lecturerAId) $aliGroup = $p;
            if ($p['id'] === $lecturerBId) $veliGroup = $p;
        }

        $this->assertNotNull($aliGroup);
        $this->assertEquals(2, $aliGroup['change_count']);
        $this->assertCount(2, $aliGroup['changes']);
        $this->assertNotNull($aliGroup['department_name']);
        $this->assertNotNull($aliGroup['unit_name']);

        $this->assertNotNull($veliGroup);
        $this->assertEquals(1, $veliGroup['change_count']);
        $this->assertCount(1, $veliGroup['changes']);
    }

    public function testNotifyChangesWithSpecificLecturerIdsAndQueueVerification(): void
    {
        $this->getDb()->exec("DELETE FROM schedule_changes_queue");
        $lecturerAId = $this->insert('users', [
            'name'      => 'Ahmet',
            'last_name' => 'Test',
            'mail'      => 'ahmet_test_' . uniqid() . '@example.com',
            'role'      => 'lecturer'
        ]);

        $lecturerBId = $this->insert('users', [
            'name'      => 'Mehmet',
            'last_name' => 'Test',
            'mail'      => 'mehmet_test_' . uniqid() . '@example.com',
            'role'      => 'lecturer'
        ]);

        $scheduleId = $this->insert('schedules', [
            'type'          => 'lesson',
            'owner_type'    => 'user',
            'owner_id'      => $lecturerAId,
            'semester'      => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published'  => 1
        ]);

        $this->service->recordChange($scheduleId, 'update', 'Ders saati güncellendi', $lecturerAId);
        $this->service->recordChange($scheduleId, 'update', 'Sınav tarihi güncellendi', $lecturerBId);

        // 1. Boş dizi verildiğinde hiçbir işlem yapılmamalı (güvenlik kontrolü)
        $emptyResult = $this->service->notifyChanges([]);
        $this->assertEquals(0, $emptyResult);
        $this->assertCount(2, $this->service->getPendingChangesGroupedByLecturer());

        // 2. Sadece Lecturer A'ya bildirim gönder
        $notifiedCount = $this->service->notifyChanges([$lecturerAId]);
        $this->assertEquals(1, $notifiedCount);

        // Lecturer A'nın bildirimi mail_queue tablosuna düşmeli
        $stmtA = $this->getDb()->prepare("SELECT * FROM mail_queue WHERE to_email = (SELECT mail FROM users WHERE id = ?) ORDER BY id DESC LIMIT 1");
        $stmtA->execute([$lecturerAId]);
        $queuedA = $stmtA->fetch();
        $this->assertNotEmpty($queuedA, "Ahmet hocanın bildirimi mail_queue tablosuna eklenmiş olmalı");

        // ScheduleChangeQueue tablosunda Lecturer A'nın kaydı silinmiş olmalı ama Lecturer B kalmalı
        $pendingAfterA = $this->service->getPendingChangesGroupedByLecturer();
        $this->assertCount(1, $pendingAfterA);
        $this->assertEquals($lecturerBId, $pendingAfterA[0]['id']);

        // 2. Kalan bildirimleri gönder (parametre verilmeden tümü)
        $notifiedCountRemaining = $this->service->notifyChanges();
        $this->assertEquals(1, $notifiedCountRemaining);

        // Lecturer B'nin bildirimi de kuyruğa düşmeli
        $stmtB = $this->getDb()->prepare("SELECT * FROM mail_queue WHERE to_email = (SELECT mail FROM users WHERE id = ?) ORDER BY id DESC LIMIT 1");
        $stmtB->execute([$lecturerBId]);
        $queuedB = $stmtB->fetch();
        $this->assertNotEmpty($queuedB, "Mehmet hocanın bildirimi mail_queue tablosuna eklenmiş olmalı");

        // Artık hiç bekleyen değişiklik kalmamış olmalı
        $pendingEmpty = $this->service->getPendingChangesGroupedByLecturer();
        $this->assertEmpty($pendingEmpty);
    }

    /** Final ekranında ara sınavdan kalan değişiklikler listelenmemeli ve gönderilmemeli. */
    public function testChangesAreLimitedToSelectedTypeAndTerm(): void
    {
        $_SESSION[$_ENV["SESSION_KEY"] ?? 'user_id'] = $this->insert('users', [
            'name' => 'Admin', 'last_name' => 'User', 'mail' => 'admin_' . uniqid() . '@example.com', 'role' => 'admin'
        ]);
        $this->getDb()->exec('DELETE FROM schedule_changes_queue');
        $lecturerId = $this->insert('users', [
            'name' => 'Kapsam', 'last_name' => 'Hoca', 'mail' => 'kapsam_' . uniqid() . '@example.com', 'role' => 'lecturer'
        ]);
        foreach ([['midterm-exam', '2025 - 2026'], ['final-exam', '2025 - 2026'], ['final-exam', '2024 - 2025']] as [$type, $year]) {
            $scheduleId = $this->insert('schedules', [
                'type' => $type, 'owner_type' => 'user', 'owner_id' => $lecturerId, 'semester' => 'Güz', 'academic_year' => $year, 'is_published' => 1
            ]);
            $this->service->recordChange($scheduleId, 'move', "$type $year", $lecturerId);
        }
        $scope = ['schedule_type' => 'final-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026'];
        $controller = new \App\Controllers\ScheduleController();

        $pending = $controller->getPendingScheduleChanges($scope);
        $this->assertSame(1, $pending['total_changes']);
        $this->assertSame('final-exam 2025 - 2026', $pending['lecturers'][0]['changes'][0]['detail']);

        $this->assertSame('success', $controller->notifyScheduleChanges($scope + ['lecturer_ids' => [$lecturerId]])['status']);
        $left = array_column($this->service->getPendingChangesGroupedByLecturer()[0]['changes'], 'detail');
        $this->assertEqualsCanonicalizing(['midterm-exam 2025 - 2026', 'final-exam 2024 - 2025'], $left);
    }

    public function testProgramScopePublishDoesNotPublishLecturerSchedules(): void
    {
        $adminId = $this->insert('users', [
            'name' => 'Admin',
            'last_name' => 'User',
            'mail' => 'admin_' . uniqid() . '@example.com',
            'role' => 'admin'
        ]);
        $_SESSION[$_ENV["SESSION_KEY"] ?? 'user_id'] = $adminId;

        $unitId = $this->insert('units', ['name' => 'Birim ' . rand(1000, 9999), 'type' => 'faculty', 'active' => 1]);
        $deptId = $this->insert('departments', ['name' => 'Bölüm ' . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $programId = $this->insert('programs', ['name' => 'Program ' . rand(1000, 9999), 'department_id' => $deptId, 'active' => 1]);
        // Programa kadrolu hoca: eskiden program yayınıyla birlikte yayınlanıyordu
        $staffMail = 'kadrolu_' . uniqid() . '@example.com';
        $lecturerId = $this->insert('users', [
            'name' => 'Kadrolu',
            'last_name' => 'Hoca',
            'mail' => $staffMail,
            'role' => 'lecturer',
            'program_id' => $programId
        ]);

        $period = ['type' => 'midterm-exam', 'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0];
        $programScheduleId = $this->insert('schedules', $period + ['owner_type' => 'program', 'owner_id' => $programId, 'semester_no' => 1]);
        $userScheduleId = $this->insert('schedules', $period + ['owner_type' => 'user', 'owner_id' => $lecturerId]);
        foreach ([$programScheduleId, $userScheduleId] as $scheduleId) {
            $this->insert('schedule_items', [
                'schedule_id' => $scheduleId,
                'day_index' => 1,
                'start_time' => '09:00:00',
                'end_time' => '10:00:00',
                'status' => 'single',
                'data' => json_encode([['lesson_id' => 1]])
            ]);
        }

        // Program sekmesi: owner_type_tab gönderilmez
        $result = $this->service->bulkPublishByScope(
            scope: 'program',
            scopeId: $programId,
            semester: 'Güz',
            academicYear: '2025 - 2026',
            type: 'midterm-exam',
            publishStatus: true
        );

        $this->assertTrue((bool)(new Schedule())->find($programScheduleId)->is_published);
        $this->assertFalse((bool)(new Schedule())->find($userScheduleId)->is_published);

        // Kadrolu hocaya ek içermeyen bilgilendirme e-postası gider
        $this->assertSame(1, $result['staff_notified']);
        $stmt = $this->getDb()->prepare("SELECT subject, body FROM mail_queue WHERE to_email = ?");
        $stmt->execute([$staffMail]);
        $mails = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $mails);
        $this->assertStringContainsString('Ara Sınav Programı Yayınlandı', $mails[0]['subject']);
        $this->assertStringContainsString('Programınızın', $mails[0]['body']);

        // Zaten yayında olan kapsam yeniden yayınlanınca e-posta tekrar gitmez
        $again = $this->service->bulkPublishByScope(
            scope: 'program',
            scopeId: $programId,
            semester: 'Güz',
            academicYear: '2025 - 2026',
            type: 'midterm-exam',
            publishStatus: true
        );
        $this->assertSame(0, $again['staff_notified']);

        // Hoca sekmesi aynı kapsamda hoca programını yayınlar
        $this->service->bulkPublishByScope(
            scope: 'program',
            scopeId: $programId,
            semester: 'Güz',
            academicYear: '2025 - 2026',
            type: 'midterm-exam',
            publishStatus: true,
            ownerTypeTab: 'user'
        );
        $this->assertTrue((bool)(new Schedule())->find($userScheduleId)->is_published);
    }

    public function testTogglePublishOnProgramScheduleNotifiesStaffLecturer(): void
    {
        $unitId = $this->insert('units', ['name' => 'Birim ' . rand(1000, 9999), 'type' => 'faculty', 'active' => 1]);
        $deptId = $this->insert('departments', ['name' => 'Bölüm ' . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $programName = 'Kadro Programı ' . rand(1000, 9999);
        $programId = $this->insert('programs', ['name' => $programName, 'department_id' => $deptId, 'active' => 1]);

        $staffMail = 'staff_' . uniqid() . '@example.com';
        $this->insert('users', ['name' => 'Kadro', 'last_name' => 'Hoca', 'mail' => $staffMail, 'role' => 'lecturer', 'program_id' => $programId]);
        // Akademik olmayan kadro (sekreter) bilgilendirilmez
        $secretaryMail = 'secretary_' . uniqid() . '@example.com';
        $this->insert('users', ['name' => 'Kadro', 'last_name' => 'Sekreter', 'mail' => $secretaryMail, 'role' => 'secretary', 'program_id' => $programId]);

        $scheduleId = $this->insert('schedules', [
            'type' => 'lesson',
            'owner_type' => 'program',
            'owner_id' => $programId,
            'semester_no' => 1,
            'semester' => 'Güz',
            'academic_year' => '2025 - 2026',
            'is_published' => 0
        ]);

        $res = $this->service->togglePublish($scheduleId);
        $this->assertSame(1, $res['staff_notified']);

        $stmt = $this->getDb()->prepare("SELECT subject FROM mail_queue WHERE to_email = ?");
        $stmt->execute([$staffMail]);
        $this->assertSame("2025 - 2026 Güz Dönemi {$programName} Ders Programı Yayınlandı", $stmt->fetchColumn());
        $stmt->execute([$secretaryMail]);
        $this->assertFalse($stmt->fetchColumn());
    }
}

