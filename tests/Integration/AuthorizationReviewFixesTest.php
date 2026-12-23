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
}
