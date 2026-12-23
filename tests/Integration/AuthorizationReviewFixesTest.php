<?php

namespace Tests\Integration;

use App\Controllers\PermissionController;
use App\Controllers\SettingsController;
use App\Controllers\UserController;
use App\DTOs\SavePermissionsDTO;
use App\Enums\UserRole;
use App\Exceptions\ValidationException;
use App\Middlewares\AuthMiddleware;
use App\Models\User;
use App\Validators\SettingsValidator;
use Tests\BaseTestCase;

/**
 * Güvenlik incelemesindeki yetki (erişim denetimi) düzeltmelerini doğrular:
 * rol yükseltme koruması, yetki yönetimi kapsamı, log temizleme ve ayarlar grubu reddi.
 */
class AuthorizationReviewFixesTest extends BaseTestCase
{
    private function actAs(string $role, ?int $unitId = null, int $id = 999, ?int $deptId = null): void
    {
        $u = new User();
        $u->id = $id;
        $u->role = $role;
        $u->unit_id = $unitId;
        $u->department_id = $deptId;
        $ref = new \ReflectionClass(AuthMiddleware::class);
        $ref->getProperty('currentUser')->setValue(null, $u);
        $ref->getProperty('isResolved')->setValue(null, true);
    }

    private function invokePrivate(object $obj, string $method, array $args)
    {
        $m = new \ReflectionMethod($obj, $method);
        return $m->invoke($obj, ...$args);
    }

    public function testRankOrdering(): void
    {
        $this->assertGreaterThan(UserRole::rankOf('manager'), UserRole::rankOf('admin'));
        $this->assertGreaterThan(UserRole::rankOf('submanager'), UserRole::rankOf('manager'));
        $this->assertGreaterThan(UserRole::rankOf('department_head'), UserRole::rankOf('submanager'));
        $this->assertGreaterThan(UserRole::rankOf('lecturer'), UserRole::rankOf('department_head'));
        $this->assertSame(10, UserRole::rankOf('bilinmeyen'));
        $this->assertSame(10, UserRole::rankOf(null));
    }

    /** Müdür yardımcısı kendi seviyesinin üzerinde (admin) rol atayamaz. */
    public function testSubmanagerCannotAssignAdminRole(): void
    {
        $this->actAs('submanager', 1, 999);
        $this->expectException(\Exception::class);
        $this->invokePrivate(new UserController(), 'assertRoleAndTargetAllowed', ['admin', 'user', 500]);
    }

    /** Müdür yardımcısı kendisinden üst yetkideki (manager) kullanıcıyı düzenleyemez. */
    public function testSubmanagerCannotEditHigherRankedUser(): void
    {
        $this->actAs('submanager', 1, 999);
        $this->expectException(\Exception::class);
        $this->invokePrivate(new UserController(), 'assertRoleAndTargetAllowed', ['manager', 'manager', 500]);
    }

    /** Alt roller atanabilir ve alt roldeki kullanıcı düzenlenebilir (istisna yok). */
    public function testSubmanagerCanManageLowerRanks(): void
    {
        $this->actAs('submanager', 1, 999);
        $this->invokePrivate(new UserController(), 'assertRoleAndTargetAllowed', ['department_head', 'user', 500]);
        $this->addToAssertionCount(1);
    }

    /** Admin her rolü atayabilir. */
    public function testAdminCanAssignAnyRole(): void
    {
        $this->actAs('admin', null, 1);
        $this->invokePrivate(new UserController(), 'assertRoleAndTargetAllowed', ['manager', 'manager', 500]);
        $this->addToAssertionCount(1);
    }

    /** Kendi kaydını aynı rolle düzenlemek serbest. */
    public function testSelfEditSameRoleAllowed(): void
    {
        $this->actAs('submanager', 1, 42);
        $this->invokePrivate(new UserController(), 'assertRoleAndTargetAllowed', ['submanager', 'submanager', 42]);
        $this->addToAssertionCount(1);
    }

    // --- Yetki yönetimi kapsamı (PermissionController) ---

    public function testPermissionManagementRejectsUserFromOtherUnit(): void
    {
        $unitA = $this->insert('units', ['name' => 'PA ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $unitB = $this->insert('units', ['name' => 'PB ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $targetId = $this->insert('users', [
            'name' => 'Baska', 'last_name' => 'Birim', 'mail' => 'pc_' . rand(1000, 9999) . '@t.com',
            'role' => 'lecturer', 'unit_id' => $unitB,
        ]);
        $this->actAs('submanager', $unitA, 999);
        $this->expectException(\Exception::class);
        $this->invokePrivate(new PermissionController(), 'assertManagesUser', [$targetId]);
    }

    public function testPermissionManagementRejectsScopeFromOtherUnit(): void
    {
        $unitA = $this->insert('units', ['name' => 'PA2 ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $unitB = $this->insert('units', ['name' => 'PB2 ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $targetId = $this->insert('users', [
            'name' => 'Ayni', 'last_name' => 'Birim', 'mail' => 'pc2_' . rand(1000, 9999) . '@t.com',
            'role' => 'lecturer', 'unit_id' => $unitA,
        ]);
        $this->actAs('submanager', $unitA, 999);
        // Aynı birimdeki kullanıcı kabul edilir
        $this->invokePrivate(new PermissionController(), 'assertManagesUser', [$targetId]);
        // Başka birime ait kapsam reddedilir
        $dto = new SavePermissionsDTO(userId: $targetId, scope: 'units', targetId: $unitB, permissions: ['manage_unit']);
        $this->expectException(\Exception::class);
        $this->invokePrivate(new PermissionController(), 'assertManagesScope', [$dto]);
    }

    public function testAdminManagesAnyScope(): void
    {
        $unitB = $this->insert('units', ['name' => 'PB3 ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $targetId = $this->insert('users', [
            'name' => 'Her', 'last_name' => 'Birim', 'mail' => 'pc3_' . rand(1000, 9999) . '@t.com',
            'role' => 'lecturer', 'unit_id' => $unitB,
        ]);
        $this->actAs('admin', null, 1);
        $dto = new SavePermissionsDTO(userId: $targetId, scope: 'units', targetId: $unitB, permissions: ['manage_unit']);
        $this->invokePrivate(new PermissionController(), 'assertManagesUser', [$targetId]);
        $this->invokePrivate(new PermissionController(), 'assertManagesScope', [$dto]);
        $this->addToAssertionCount(2);
    }

    // --- Log temizleme yalnızca admin ---

    public function testClearLogsRejectsSubmanager(): void
    {
        $this->actAs('submanager', 1, 999);
        $this->expectException(\Throwable::class);
        (new SettingsController())->clearLogs([]);
    }

    // --- Ayarlar ekranından yetki grubu reddi ---

    public function testSettingsValidatorRejectsPermissionsGroup(): void
    {
        $this->expectException(ValidationException::class);
        (new SettingsValidator())->validate([
            'settings' => ['permissions' => ['user_1' => ['type' => 'json', 'value' => '{}']]],
        ]);
    }

    // --- Takvim öğesi yetkilendirmesi (ScheduleController) ---

    /** Öğretim elemanı kendi takvimine yetkisi olmayan (yabancı) bir dersi ekleyemez. */
    public function testLecturerCannotAddForeignLessonToOwnSchedule(): void
    {
        $r = rand(1000, 9999);
        $unit = $this->insert('units', ['name' => "AZ $r", 'type' => 'myo', 'active' => 1]);
        $dept = $this->insert('departments', ['name' => "AZ $r", 'unit_id' => $unit, 'active' => 1]);
        $prog = $this->insert('programs', ['name' => "AZ $r", 'department_id' => $dept, 'active' => 1]);
        $foreignLesson = $this->insert('lessons', [
            'name' => 'Yabanci', 'code' => "FRN$r", 'hours' => 2, 'department_id' => $dept,
            'program_id' => $prog, 'semester_no' => 1, 'type' => 1,
        ]);
        $lecturerId = $this->insert('users', [
            'name' => 'Hoca', 'last_name' => 'Kisitli', 'mail' => "lec_$r@t.com",
            'role' => 'lecturer', 'unit_id' => $unit, 'department_id' => $dept,
        ]);
        $scheduleId = $this->insert('schedules', [
            'type' => 'lesson', 'owner_type' => 'user', 'owner_id' => $lecturerId,
            'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0,
        ]);

        $this->actAs('lecturer', $unit, $lecturerId, $dept);

        $dto = \App\DTOs\ScheduleItemDTO::fromArray([
            'schedule_id' => $scheduleId, 'day_index' => 1, 'week_index' => 0,
            'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'single',
            'data' => [['lesson_id' => $foreignLesson]],
        ]);

        $this->expectException(\App\Exceptions\AuthorizationException::class);
        $this->invokePrivate(new \App\Controllers\ScheduleController(), 'authorizeScheduleItemChanges', [[$dto]]);
    }

    /** Birden fazla takvime dokunan işlemde her takvim yetkilendirilir; admin için sorunsuz geçer. */
    public function testMultiScheduleAuthorizationAsAdmin(): void
    {
        $r = rand(1000, 9999);
        $unit = $this->insert('units', ['name' => "MS $r", 'type' => 'myo', 'active' => 1]);
        $dept = $this->insert('departments', ['name' => "MS $r", 'unit_id' => $unit, 'active' => 1]);
        $p1 = $this->insert('programs', ['name' => "MS1 $r", 'department_id' => $dept, 'active' => 1]);
        $p2 = $this->insert('programs', ['name' => "MS2 $r", 'department_id' => $dept, 'active' => 1]);
        $s1 = $this->insert('schedules', ['type' => 'lesson', 'owner_type' => 'program', 'owner_id' => $p1, 'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0]);
        $s2 = $this->insert('schedules', ['type' => 'lesson', 'owner_type' => 'program', 'owner_id' => $p2, 'semester' => 'Güz', 'academic_year' => '2025 - 2026', 'is_published' => 0]);

        $this->actAs('admin', null, 1);
        $mk = fn (int $sid) => \App\DTOs\ScheduleItemDTO::fromArray([
            'schedule_id' => $sid, 'day_index' => 1, 'week_index' => 0,
            'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'single', 'data' => [],
        ]);
        $this->invokePrivate(new \App\Controllers\ScheduleController(), 'authorizeScheduleItemChanges', [[$mk($s1), $mk($s2)]]);
        $this->addToAssertionCount(1);
    }

    // --- ProgramPolicy::create birim kapsamı ---

    public function testProgramCreateScopedToSubmanagerUnit(): void
    {
        $r = rand(1000, 9999);
        $unitA = $this->insert('units', ['name' => "CA $r", 'type' => 'myo', 'active' => 1]);
        $unitB = $this->insert('units', ['name' => "CB $r", 'type' => 'myo', 'active' => 1]);
        $deptA = $this->insert('departments', ['name' => "CA $r", 'unit_id' => $unitA, 'active' => 1]);
        $deptB = $this->insert('departments', ['name' => "CB $r", 'unit_id' => $unitB, 'active' => 1]);

        $policy = new \App\Policies\ProgramPolicy();
        $submanager = new User();
        $submanager->id = 777;
        $submanager->role = 'submanager';
        $submanager->unit_id = $unitA;

        $this->assertTrue($policy->create($submanager, null, (object) ['department_id' => $deptA]), 'Kendi biriminde program açabilir');
        $this->assertFalse($policy->create($submanager, null, (object) ['department_id' => $deptB]), 'Başka birimde program açamaz');

        $admin = new User();
        $admin->id = 1;
        $admin->role = 'admin';
        $this->assertTrue($policy->create($admin, null, (object) ['department_id' => $deptB]), 'Admin her birimde açabilir');
    }
}
