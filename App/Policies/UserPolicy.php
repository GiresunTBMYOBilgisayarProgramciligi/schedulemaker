<?php

namespace App\Policies;

use App\Core\Gate;
use App\Models\Department;
use App\Models\Program;
use App\Models\User;
use App\Enums\PermissionType;
use App\Enums\UserRole;

class UserPolicy extends BasePolicy
{
    private function checkPermissionWithAffiliations(User $user, string $permission, User $targetUser): bool
    {
        if ($this->hasCascadePermission($user, $permission, null, [
            'unit_id' => $targetUser->unit_id,
            'department_id' => $targetUser->department_id,
            'program_id' => $targetUser->program_id
        ])) {
            return true;
        }

        foreach ($targetUser->getAffiliations() as $aff) {
            if ($this->hasCascadePermission($user, $permission, null, [
                'unit_id' => $aff->unit_id,
                'department_id' => $aff->department_id,
                'program_id' => $aff->program_id
            ])) {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Kullanıcı listesini görme yetkisi
     */
    public function list(User $user): bool
    {
        return $user->role === 'manager' || 
               $user->role === 'submanager' || 
               $user->role === 'department_head' ||
               $this->hasAnyPermission($user, PermissionType::MANAGE_USERS->value);
    }

    /**
     * Kullanıcı detayını görme yetkisi
     */
    public function view(User $user, User $targetUser): bool
    {
        if ($user->role === 'manager' || $user->role === 'submanager') {
            if (!is_null($user->unit_id)) {
                if ($user->unit_id == $targetUser->unit_id || empty($targetUser->unit_id)) return true;
                foreach ($targetUser->getAffiliations() as $aff) {
                    if ($aff->unit_id == $user->unit_id) return true;
                }
            }
        }

        if ($user->role === UserRole::PayrollOfficer->value) {
            if (is_null($user->unit_id)) return true;
            if ($user->unit_id == $targetUser->unit_id) return true;
            if ($targetUser->department && $targetUser->department->unit_id == $user->unit_id) return true;
            foreach ($targetUser->getAffiliations() as $aff) {
                if ($aff->unit_id == $user->unit_id) return true;
            }
        }

        // Kullanıcı kendini görebilir
        if ($user->id === $targetUser->id) {
            return true;
        }

        // Bölüm başkanı sadece kendi bölümündeki kullanıcıları veya atanmamış olanları görebilir
        if ($user->role === 'department_head') {
            if ($user->department_id === $targetUser->department_id || empty($targetUser->department_id)) return true;
            foreach ($targetUser->getAffiliations() as $aff) {
                if ($aff->department_id === $user->department_id) return true;
            }
            return false;
        }

        // Kullanıcının targetUser'ın birimini yönetme yetkisi varsa kullanıcıları görebilir
        if ($this->hasCascadePermission($user, PermissionType::MANAGE_UNIT->value, null, ['unit_id' => $targetUser->unit_id])) {
            return true;
        }
        foreach ($targetUser->getAffiliations() as $aff) {
            if ($this->hasCascadePermission($user, PermissionType::MANAGE_UNIT->value, null, ['unit_id' => $aff->unit_id])) return true;
        }

        // Kullanıcıları yönetme özel yetkisi (Birim, Bölüm veya Program bazında)
        return $this->checkPermissionWithAffiliations($user, PermissionType::MANAGE_USERS->value, $targetUser);
    }

    /**
     * Verilen rolü atama yetkisi. Kullanıcı yalnızca formda kendisine sunulan rolleri atayabilir.
     */
    public function assign_role(User $user, $model = null, UserRole|string|null $role = null): bool
    {
        $role = is_string($role) ? UserRole::tryFrom($role) : $role;
        return $role !== null && in_array($role, UserRole::getAssignableRoles($user), true);
    }

    /**
     * Rol hiyerarşisine göre hedef kullanıcıyı yönetebilir mi? Kendi kaydı, aynı/alt seviyedeki ve
     * rolünü atayabildiği kullanıcılar yönetilebilir; üst yetkidekiler yönetilemez.
     */
    public function manage_role(User $user, User $targetUser): bool
    {
        return (int) $user->id === (int) $targetUser->id
            || Gate::roleLevel($targetUser->role) <= Gate::roleLevel($user->role)
            || $this->assign_role($user, null, $targetUser->role);
    }

    /**
     * Yeni kullanıcı ekleme yetkisi
     *
     * @param \App\DTOs\UserDTO|null $userData Eklenecek kullanıcı; verilmezse genel ekleme yetkisi sorulur
     */
    public function create(User $user, $model = null, $userData = null): bool
    {
        if (isset($userData->role) && !$this->assign_role($user, null, $userData->role)) {
            return false;
        }

        // UserDTO alanları camelCase'tir (unitId, departmentId, programId)
        $unitId = $userData->unitId ?? null;
        $departmentId = $userData->departmentId ?? null;
        $programId = $userData->programId ?? null;

        if ($user->role === 'manager' || $user->role === 'submanager') {
            $targetUnitIds = array_filter([
                $unitId ?: null,
                $departmentId ? ((new Department())->find($departmentId)?->unit_id ?? 0) : null,
                $programId ? ((new Department())->find((new Program())->find($programId)?->department_id ?? 0)?->unit_id ?? 0) : null,
            ], fn($id) => $id !== null);
            // Hedef verilmemişse genel ekleme yetkisi sorulmuştur; verilmişse tümü kendi biriminde olmalı
            if (!is_null($user->unit_id) && array_filter($targetUnitIds, fn($id) => $id != $user->unit_id) === []) {
                return true;
            }
            if ($targetUnitIds === []) {
                return false;
            }
            // Kendi birimi dışındaysa aşağıda açıkça verilmiş yetkisine bakılır
        }

        if ($user->role === 'department_head' && $departmentId) {
             return $user->department_id == $departmentId;
        }

        if ($departmentId || $programId || $unitId) {
            // Kullanıcıları yönetme özel yetkisi (Birim, Bölüm veya Program bazında)
            return $this->hasCascadePermission($user, PermissionType::MANAGE_USERS->value, null, [
                'unit_id' => $unitId,
                'department_id' => $departmentId,
                'program_id' => $programId
            ]);
        }

        return $this->hasCascadePermission($user, PermissionType::MANAGE_USERS->value);
    }

    /**
     * Kullanıcı güncelleme yetkisi
     */
    public function update(User $user, User $targetUser): bool
    {
        if (!$this->manage_role($user, $targetUser)) {
            return false;
        }

        if ($user->role === 'manager' || $user->role === 'submanager') {
            if (!is_null($user->unit_id)) {
                if ($user->unit_id == $targetUser->unit_id) return true;
            }
        }

        // Kullanıcı kendi profilini güncelleyebilir
        if ($user->id === $targetUser->id) {
            return true;
        }

        // Bölüm başkanı sadece kendi bölümündeki kullanıcıları güncelleyebilir
        if ($user->role === 'department_head') {
            if ($user->department_id === $targetUser->department_id) return true;
            return false;
        }

        // Kullanıcının targetUser'ın birimini yönetme yetkisi varsa kullanıcıları görebilir
        if ($this->hasCascadePermission($user, PermissionType::MANAGE_UNIT->value, null, ['unit_id' => $targetUser->unit_id])) {
            return true;
        }

        // Kullanıcıları yönetme özel yetkisi (Birim, Bölüm veya Program bazında)
        return $this->hasCascadePermission($user, PermissionType::MANAGE_USERS->value, null, [
            'unit_id' => $targetUser->unit_id,
            'department_id' => $targetUser->department_id,
            'program_id' => $targetUser->program_id
        ]);
    }

    /**
     * Kullanıcı silme yetkisi
     */
    public function delete(User $user, User $targetUser): bool
    {
        if (!$this->manage_role($user, $targetUser)) {
            return false;
        }

        if ($user->role === 'manager' || $user->role === 'submanager') {
            if (!is_null($user->unit_id)) {
                if ($user->unit_id == $targetUser->unit_id) return true;
            }
        }

        if ($user->role === 'department_head') {
             if ($user->department_id === $targetUser->department_id) return true;
             return false;
        }

        // Kullanıcının targetUser'ın birimini yönetme yetkisi varsa kullanıcıları görebilir
        if ($this->hasCascadePermission($user, PermissionType::MANAGE_UNIT->value, null, ['unit_id' => $targetUser->unit_id])) {
            return true;
        }

        // Kullanıcıları yönetme özel yetkisi (Birim, Bölüm veya Program bazında)
        return $this->hasCascadePermission($user, PermissionType::MANAGE_USERS->value, null, [
            'unit_id' => $targetUser->unit_id,
            'department_id' => $targetUser->department_id,
            'program_id' => $targetUser->program_id
        ]);
    }

    /**
     * Kullanıcıları yönetme yetkisi
     */
    public function manage_users(User $user, User $targetUser): bool
    {
        return $this->update($user, $targetUser);
    }

    /**
     * Kullanıcının ders/sınav programını yönetme yetkisi
     */
    public function manage_schedule(User $user, User $targetUser): bool
    {
        if ($user->role === 'manager' || $user->role === 'submanager') {
            if (!is_null($user->unit_id)) {
                if ($user->unit_id == $targetUser->unit_id || empty($targetUser->unit_id)) return true;
                foreach ($targetUser->getAffiliations() as $aff) {
                    if ($aff->unit_id == $user->unit_id) return true;
                }
            }
        }

        if ($user->role === 'department_head') {
            if (!empty($targetUser->department_id) && $user->department_id === $targetUser->department_id) return true;
            foreach ($targetUser->getAffiliations() as $aff) {
                if ($aff->department_id === $user->department_id) return true;
            }
            return false;
        }

        if ($this->hasCascadePermission($user, PermissionType::MANAGE_UNIT->value, null, ['unit_id' => $targetUser->unit_id])) {
            return true;
        }
        foreach ($targetUser->getAffiliations() as $aff) {
            if ($this->hasCascadePermission($user, PermissionType::MANAGE_UNIT->value, null, ['unit_id' => $aff->unit_id])) return true;
        }

        return $this->checkPermissionWithAffiliations($user, PermissionType::MANAGE_SCHEDULE->value, $targetUser);
    }
}

