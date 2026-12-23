<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Models\Department;
use App\Models\Program;
use App\Core\Gate;
use App\Middlewares\AuthMiddleware;
use App\DTOs\SavePermissionsDTO;
use App\Exceptions\AuthorizationException;
use App\Validators\PermissionValidator;
use Exception;

class PermissionController extends Controller
{
    /**
     * @param int $userId
     * @return array
     */
    public function getUserPermissions(int $userId): array
    {
        Gate::authorizeRole("submanager", false, "Yetkileri görüntüleme yetkiniz yok");
        $this->assertManagesUser($userId);

        $settingModel = new Setting();
        $setting = $settingModel->get()->where(["key" => "user_{$userId}", "group" => "permissions"])->first();

        $permissions = [];
        if ($setting) {
            $permissions = json_decode($setting->value, true) ?: [];
        }

        return [
            "status"      => "success",
            "permissions" => $permissions
        ];
    }

    /**
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function savePermissions(array $requestData): array
    {
        Gate::authorizeRole("submanager", false, "Yetki düzenleme yetkiniz yok");

        $dto = (new PermissionValidator())->getDTO($requestData);
        // Hedef kullanıcı ve verilecek birim/bölüm/program çağıranın birimi içinde olmalı (admin hariç);
        // aksi halde müdür yardımcısı başka birimlere ve kendine yetki verebiliyordu
        $this->assertManagesUser($dto->userId);
        $this->assertManagesScope($dto);
        $this->assertNotSelfOrSuperior($dto->userId);

        $settingModel = new Setting();
        $setting = $settingModel->get()->where(["key" => "user_{$dto->userId}", "group" => "permissions"])->first();

        $currentPermissions = [];
        if ($setting) {
            $currentPermissions = json_decode($setting->value, true) ?: [];
        }

        // Initialize scope array if it doesn't exist
        if (!isset($currentPermissions[$dto->scope])) {
            $currentPermissions[$dto->scope] = [];
        }

        // Update permissions for the target
        if (empty($dto->permissions)) {
            if (isset($currentPermissions[$dto->scope][$dto->targetId])) {
                unset($currentPermissions[$dto->scope][$dto->targetId]);
            }
        } else {
            $currentPermissions[$dto->scope][$dto->targetId] = $dto->permissions;
        }

        $encodedPermissions = json_encode($currentPermissions);

        if ($setting) {
            $setting->value = $encodedPermissions;
            $setting->type = 'json';
            $setting->update();
        } else {
            $settingModel->group = 'permissions';
            $settingModel->key = "user_{$dto->userId}";
            $settingModel->value = $encodedPermissions;
            $settingModel->type = 'json';
            $settingModel->create();
        }

        return [
            "status" => "success",
            "msg"    => "Yetkiler başarıyla güncellendi"
        ];
    }

    /**
     * Çağıranın yetki kapsamını döndürür: [birim id'si, tüm birimlerde yetkili mi].
     * Admin ile birimi tanımlı olmayan müdür/müdür yardımcısı tüm birimlerde yetkilidir (bkz. SchedulePolicy).
     *
     * @return array{0: int|null, 1: bool}
     */
    private function callerUnit(): array
    {
        $caller = AuthMiddleware::user();
        if (!$caller || !Gate::allowsRole('submanager')) {
            throw new AuthorizationException("Bu yetki işlemini yapma yetkiniz yok.");
        }
        if ($caller->role === 'admin' || is_null($caller->unit_id)) {
            return [null, true];
        }
        return [(int) $caller->unit_id, false];
    }

    /** Bir kullanıcının bağlı olduğu birim (önce kendi unit_id, yoksa bölümünün birimi). */
    private function unitOfUser(int $userId): ?int
    {
        $user = (new User())->find($userId);
        if (!$user) {
            throw new Exception("Kullanıcı bulunamadı.");
        }
        if (!is_null($user->unit_id)) {
            return (int) $user->unit_id;
        }
        return $user->department_id ? (new Department())->find($user->department_id)?->unit_id : null;
    }

    /** Verilen kapsam hedefinin (birim/bölüm/program) bağlı olduğu birim. */
    private function unitOfScope(string $scope, int $targetId): ?int
    {
        if ($scope === 'units') {
            return $targetId;
        }
        if ($scope === 'departments') {
            return (new Department())->find($targetId)?->unit_id;
        }
        if ($scope === 'programs') {
            $program = (new Program())->find($targetId);
            return $program && $program->department_id ? (new Department())->find($program->department_id)?->unit_id : null;
        }
        return null;
    }

    /** Admin dışında kimse kendi yetkilerini ya da üst yetkideki birinin yetkilerini değiştiremez. */
    private function assertNotSelfOrSuperior(int $userId): void
    {
        $caller = AuthMiddleware::user();
        if ($caller?->role === 'admin') {
            return;
        }
        if ((int) $caller?->id === $userId) {
            throw new AuthorizationException("Kendi yetkilerinizi değiştiremezsiniz.");
        }
        $target = (new User())->find($userId) ?: throw new Exception("Kullanıcı bulunamadı.");
        Gate::authorize('manage_role', $target, "Sizden üst yetkideki bir kullanıcının yetkilerini değiştiremezsiniz.");
    }

    private function assertManagesUser(int $userId): void
    {
        [$unit, $allUnits] = $this->callerUnit();
        if ($allUnits) {
            return;
        }
        if ((int) $this->unitOfUser($userId) !== $unit) {
            throw new AuthorizationException("Bu kullanıcının yetkilerini yönetemezsiniz.");
        }
    }

    private function assertManagesScope(SavePermissionsDTO $dto): void
    {
        [$unit, $allUnits] = $this->callerUnit();
        if ($allUnits) {
            return;
        }
        if ((int) $this->unitOfScope($dto->scope, $dto->targetId) !== $unit) {
            throw new AuthorizationException("Bu birim/bölüm/program için yetki veremezsiniz.");
        }
    }
}
