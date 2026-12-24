<?php

namespace App\Policies;

use App\Core\Gate;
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
        $placement = [
            'unit_id' => $userData->unitId ?? null,
            'department_id' => $userData->departmentId ?? null,
            'program_id' => $userData->programId ?? null,
        ];
        if (isset($userData->role) && !$this->canGrantAllUnits($user, $userData->role, $placement['unit_id'])) {
            return false;
        }

        $targets = $this->placementTargets($placement);
        if ($targets === []) {
            // Hedef verilmemiş: genel ekleme yetkisi soruluyor
            return $this->hasExactRole($user, UserRole::Manager, UserRole::SubManager)
                ? !is_null($user->unit_id)
                : $this->hasCascadePermission($user, PermissionType::MANAGE_USERS->value);
        }

        return $this->canPlaceInAll($user, $targets);
    }

    /**
     * Kullanıcının kadrosunu (birim/bölüm/program) değiştirme yetkisi; yalnızca değişen alanların hedefi denetlenir.
     */
    public function relocate(User $user, $stored, $updated = null): bool
    {
        $wasAllUnits = $this->coversAllUnits($stored->role, $stored->unit_id);
        if (!$wasAllUnits && !$this->canGrantAllUnits($user, $updated->role, $updated->unit_id)) {
            return false;
        }

        $placementOf = static fn(object $u): array => [
            'unit_id' => $u->unit_id, 'department_id' => $u->department_id, 'program_id' => $u->program_id,
        ];
        $targets = $this->placementTargets($placementOf($updated), $placementOf($stored));
        return $this->canPlaceInAll($user, $targets);
    }

    /**
     * Birimi olmayan müdür/müdür yardımcısı tüm birimlerin programında yetkilidir (bkz. SchedulePolicy).
     */
    private function coversAllUnits(UserRole|string|null $role, ?int $unitId): bool
    {
        $role = $role instanceof UserRole ? $role->value : $role;
        return empty($unitId) && in_array($role, [UserRole::Manager->value, UserRole::SubManager->value], true);
    }

    /**
     * Birimle sınırlı kullanıcı, birim alanını boş bırakarak kendine veya başkasına tüm birimlerde yetki veremez.
     */
    private function canGrantAllUnits(User $user, UserRole|string|null $role, ?int $unitId): bool
    {
        return !$this->coversAllUnits($role, $unitId) || $this->coversAllUnits($user->role, $user->unit_id);
    }

    /**
     * Kullanıcı bu birime/bölüme/programa personel ekleyebilir mi?
     */
    protected function canPlaceIn(User $user, array $target): bool
    {
        if ($this->hasExactRole($user, UserRole::Manager, UserRole::SubManager)
            && !is_null($user->unit_id) && $user->unit_id == $target['unit_id']) {
            return true;
        }
        // Kendi birimi dışındaysa aşağıda açıkça verilmiş yetkisine bakılır

        if ($user->role === UserRole::DepartmentHead->value && $target['department_id']) {
            return $user->department_id == $target['department_id'];
        }

        // Kullanıcıları yönetme özel yetkisi (Birim, Bölüm veya Program bazında)
        return $this->hasCascadePermission($user, PermissionType::MANAGE_USERS->value, null, $target);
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

