<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Unit;
use App\Models\Department;
use App\Models\Program;
use App\Middlewares\AuthMiddleware;
use App\Enums\PermissionType;
use App\Enums\UserRole;
use App\Core\Gate;
use function App\Helpers\getSettingValue;

/**
 * Tüm yetki sınıfları için temel sınıf
 */
abstract class BasePolicy
{
    /** Kaydın bağlı olduğu üst öğe alanları; değişirse hedefte ekleme yetkisi aranır (bkz. relocate) */
    protected const PARENT_FIELDS = [];

    /**
     * Herhangi bir yetki kontrolünden önce çalıştırılır.
     * Eğer true dönerse yetki her durumda verilir (örn. Admin için).
     *
     * @param User|null $user
     * @param string $action
     * @return bool|null
     */
    public function before(?User $user, string $action): ?bool
    {
        if ($user && $user->role === 'admin') {
            return true;
        }
        return null;
    }

    /**
     * Kullanıcının belirtilen rol seviyesine sahip olup olmadığını kontrol eder.
     */
    protected function hasRole(User $user, string|UserRole $role, bool $reverse = false): bool
    {
        return Gate::hasRole($user, $role, $reverse);
    }

    /**
     * Kullanıcının belirtilen rollerden herhangi birine tam olarak sahip olup olmadığını kontrol eder.
     */
    protected function hasExactRole(User $user, string|UserRole ...$roles): bool
    {
        $userRole = $user->role instanceof UserRole ? $user->role->value : $user->role;
        foreach ($roles as $r) {
            $roleValue = $r instanceof UserRole ? $r->value : $r;
            if ($userRole === $roleValue) {
                return true;
            }
        }
        return false;
    }

    /**
     * Kaydı başka bir üst öğeye (birim/bölüm/bina) taşıma yetkisi: hedefe yeni kayıt ekleyebilen taşıyabilir.
     * Üst öğe değişmiyorsa güncelleme yetkisi yeterlidir.
     *
     * @param object $stored Kaydın veritabanındaki hali
     * @param object|null $updated Kaydın kaydedilecek hali
     */
    public function relocate(User $user, $stored, $updated = null): bool
    {
        foreach (static::PARENT_FIELDS as $field) {
            if ((int) $stored->$field !== (int) $updated->$field) {
                return $this->create($user, null, $updated);
            }
        }
        return true;
    }

    /**
     * Yetki aranacak hedef yerleri çıkarır: önceki değere göre değişen her birim/bölüm/program için bir hedef.
     * Alanlar ayrı ayrı denetlenir; aksi halde kendi bölümünü gönderip programı başka birimden seçmek denetimi aşar.
     * Birbiriyle tutarlı alanlar tek hedefte birleşir (ör. yalnızca program yetkisi olan, o programın bölümünü de seçebilir).
     *
     * @param array{unit_id?: ?int, department_id?: ?int, program_id?: ?int} $new
     * @param array{unit_id?: ?int, department_id?: ?int, program_id?: ?int} $old Yeni kayıtta boş
     * @return array<int, array{unit_id: ?int, department_id: ?int, program_id: ?int}>
     */
    protected function placementTargets(array $new, array $old = []): array
    {
        $unitId = (int) ($new['unit_id'] ?? 0);
        $departmentId = (int) ($new['department_id'] ?? 0);
        $programId = (int) ($new['program_id'] ?? 0);
        $changed = static fn(string $field, int $value): bool => $value > 0 && $value !== (int) ($old[$field] ?? 0);

        $unitOf = static fn(int $id): ?int => $id ? (new Department())->find($id)?->unit_id : null;
        $programDepartmentId = $programId ? (int) (new Program())->find($programId)?->department_id : 0;
        $programInDepartment = $departmentId && $programDepartmentId === $departmentId ? $programId : null;

        $targets = [];
        if ($changed('program_id', $programId)) {
            $targets[] = ['unit_id' => $unitOf($programDepartmentId), 'department_id' => $programDepartmentId ?: null, 'program_id' => $programId];
        }
        if ($changed('department_id', $departmentId)) {
            $targets[] = ['unit_id' => $unitOf($departmentId), 'department_id' => $departmentId, 'program_id' => $programInDepartment];
        }
        if ($changed('unit_id', $unitId)) {
            $covered = $unitOf($departmentId) === $unitId;
            $targets[] = ['unit_id' => $unitId, 'department_id' => $covered ? $departmentId : null, 'program_id' => $covered ? $programInDepartment : null];
        }
        return $targets;
    }

    /**
     * Kullanıcı hedeflerin tümüne kayıt koyabilir mi? (bkz. placementTargets)
     */
    protected function canPlaceInAll(User $user, array $targets): bool
    {
        foreach ($targets as $target) {
            if (!$this->canPlaceIn($user, $target)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Kullanıcı bu birime/bölüme/programa kayıt koyabilir mi? Yerleşim denetimi yapan politikalar tanımlar.
     *
     * @param array{unit_id: ?int, department_id: ?int, program_id: ?int} $target
     */
    protected function canPlaceIn(User $user, array $target): bool
    {
        return false;
    }

    /**
     * Sınıfta tanımlanmamış yetki istekleri (örn. manage_* eylemleri) için sihirli metod.
     * Politikada spesifik bir metod yoksa kaskad JSON yetki kontrolüne devreder.
     *
     * @param string $name
     * @param array $arguments
     * @return bool
     */
    public function __call(string $name, array $arguments): bool
    {
        $user = $arguments[0] ?? null;
        $model = $arguments[1] ?? null;

        if (!$user) {
            return false;
        }

        if (str_starts_with($name, 'manage_')) {
            return $this->hasCascadePermission($user, $name, $model);
        }

        return false;
    }

    /**
     * Kullanıcının özel yetkilerini Settings'ten JSON olarak alır
     * @param int|null $userId
     * @return array
     */
    public function getUserPermissions(?int $userId = null): array
    {
        if (is_null($userId)) {
            $user = AuthMiddleware::user();
            if (!$user) return [];
            $userId = $user->id;
        }

        $key = 'user_' . $userId;
        $perms = getSettingValue($key, 'permissions', []);

        if (!is_array($perms)) {
            $perms = [];
        }

        return $perms;
    }

    /**
     * Kullanıcının kaskad hiyerarşisinde (Birim -> Bölüm -> Program) ilgili yetkiye sahip olup olmadığını kontrol eder.
     *
     * Mantık Adımları:
     * 1. Hiyerarşik ID'ler tespit edilir (Program -> Bölüm -> Birim bağlantısı kurulur).
     * 2. İstenen yetkiyi sağlayan kapsayıcı üst yetkiler (Miras Listesi: örn. MANAGE_UNIT yetkisi MANAGE_DEPARTMENT ve MANAGE_SCHEDULE'u da kapsar) belirlenir.
     * 3. Yukarı Yönlü Kontrol (Parent): Kullanıcının bu hedef Program, Bölüm veya Birim seviyelerinin herhangi birinde yetkisi var mı bakılır.
     * 4. Aşağı Yönlü Kontrol (Child): Bir Birim veya Bölüm sorgulandığında, altındaki bölüm/programlarda kullanıcının tanımlı bir yetkisi var mı bakılır.
     *
     * @param User|int $user User nesnesi veya User ID
     * @param string $permission İstenen yetki türü (örn. 'manage_schedule')
     * @param mixed $model Model nesnesi (Unit, Department, Program vb.) veya null
     * @param array $data Opsiyonel manuel ID verileri
     * @return bool
     */
    public function hasCascadePermission(User|int $user, string $permission, $model = null, array $data = []): bool
    {
        $userObj = $user instanceof User ? $user : (new User())->find((int) $user);
        if ($userObj && $userObj->role === 'admin') {
            return true;
        }

        $userId = $userObj ? $userObj->id : (int) $user;
        $perms = $this->getUserPermissions($userId);

        // --- Adım 1: Hiyerarşik ID'leri tespit et ---
        $unitId = $data['unit_id'] ?? null;
        $departmentId = $data['department_id'] ?? null;
        $programId = $data['program_id'] ?? null;

        if ($model) {
            $programId = $programId ?? ($model->program_id ?? ($model instanceof Program ? $model->id : null));
            $departmentId = $departmentId ?? ($model->department_id ?? ($model instanceof Department ? $model->id : null));
            $unitId = $unitId ?? ($model->unit_id ?? ($model instanceof Unit ? $model->id : null));
        }

        if ($programId && !$departmentId) {
            $departmentId = (new Program())->find($programId)?->department_id;
        }
        if ($departmentId && !$unitId) {
            $unitId = (new Department())->find($departmentId)?->unit_id;
        }

        // Spesifik bir hedef (Birim/Bölüm/Program) belirtilmemişse genel yetki var mı diye bakılır
        if (!$programId && !$departmentId && !$unitId) {
            return $this->hasAnyPermission($userObj ?? $userId, $permission);
        }

        // --- Adım 2: İstenen yetkiyi kapsayan üst yetkileri tanımla (Kaskad Miras Eşleşmesi) ---
        $impliedPermissions = match ($permission) {
            PermissionType::MANAGE_DEPARTMENT->value => [$permission, PermissionType::MANAGE_UNIT->value],
            PermissionType::MANAGE_PROGRAM->value,
            PermissionType::MANAGE_USERS->value,
            PermissionType::MANAGE_SCHEDULE->value,
            PermissionType::MANAGE_LESSONS->value => [$permission, PermissionType::MANAGE_DEPARTMENT->value, PermissionType::MANAGE_UNIT->value],
            default => [$permission]
        };

        $hasPerm = static function(?array $granted) use ($impliedPermissions): bool {
            return is_array($granted) && count(array_intersect($granted, $impliedPermissions)) > 0;
        };

        // --- Adım 3: Yukarı Yönlü (Parent) Kontrol ---
        // Kullanıcının Program, Bölüm veya Birim seviyesinde yetkisi var mı?
        if (($programId && $hasPerm($perms['programs'][$programId] ?? null)) ||
            ($departmentId && $hasPerm($perms['departments'][$departmentId] ?? null)) ||
            ($unitId && $hasPerm($perms['units'][$unitId] ?? null))) {
            return true;
        }

        // --- Adım 4: Aşağı Yönlü (Child Cascade) Kontrol ---
        // Üst seviye (Birim/Bölüm) sorgulanırken, kullanıcının alt birimlerde yetkisi var mı?
        if ($model instanceof Unit) {
            $departments = (new Department())->get()->where(['unit_id' => $model->id])->all();
            foreach ($departments as $dept) {
                if ($hasPerm($perms['departments'][$dept->id] ?? null)) return true;
                $programs = (new Program())->get()->where(['department_id' => $dept->id])->all();
                foreach ($programs as $prog) {
                    if ($hasPerm($perms['programs'][$prog->id] ?? null)) return true;
                }
            }
        } elseif ($model instanceof Department) {
            $programs = (new Program())->get()->where(['department_id' => $model->id])->all();
            foreach ($programs as $prog) {
                if ($hasPerm($perms['programs'][$prog->id] ?? null)) return true;
            }
        }

        return false;
    }

    /**
     * Kullanıcının sistemin herhangi bir yerinde (Birim, Bölüm veya Program fark etmeksizin) ilgili yetkiye sahip olup olmadığını kontrol eder.
     * Genellikle menü görünürlüğü ve genel yetki kontrollerinde kullanılır.
     *
     * @param User|int $user
     * @param string $permission
     * @return bool
     */
    public function hasAnyPermission(User|int $user, string $permission): bool
    {
        $userObj = $user instanceof User ? $user : (new User())->find((int) $user);
        if ($userObj && in_array($userObj->role, ['admin', 'manager', 'submanager'])) {
            return true;
        }

        $userId = $userObj ? $userObj->id : (int) $user;
        $perms = $this->getUserPermissions($userId);

        $impliedPermissions = match ($permission) {
            PermissionType::MANAGE_DEPARTMENT->value => [$permission, PermissionType::MANAGE_UNIT->value],
            PermissionType::MANAGE_PROGRAM->value,
            PermissionType::MANAGE_USERS->value,
            PermissionType::MANAGE_SCHEDULE->value,
            PermissionType::MANAGE_LESSONS->value => [$permission, PermissionType::MANAGE_DEPARTMENT->value, PermissionType::MANAGE_UNIT->value],
            default => [$permission]
        };

        foreach ($perms as $scope => $items) {
            foreach ($items as $id => $grantedPerms) {
                if (is_array($grantedPerms) && count(array_intersect($impliedPermissions, $grantedPerms)) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}

