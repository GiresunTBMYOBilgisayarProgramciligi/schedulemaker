<?php

namespace App\Policies;

use App\Models\User;
use App\Models\ScheduleNote;
use App\DTOs\ScheduleNoteDTO;
use App\Enums\UserRole;
use App\Enums\PermissionType;
use App\Repositories\DepartmentRepository;
use App\Repositories\ScheduleNoteRepository;

class ScheduleNotePolicy extends BasePolicy
{
    /**
     * Akademisyenin not ekleme / güncelleme yetkisi (Kendi notu için veya Düzenleyici yetkisi)
     */
    public function create(User $user, mixed $model = null, ?ScheduleNoteDTO $dto = null): bool
    {
        if ($dto !== null) {
            if ((int)$user->id === (int)$dto->userId) {
                return true;
            }
            return $this->canManageLecturerNotes($user, (int)$dto->userId, $dto->semester, $dto->academicYear);
        }
        return true;
    }

    /**
     * Not okuma yetkisi (Kendi notu veya Düzenleyici yetkisi)
     */
    public function view(User $user, mixed $model = null, mixed $dto = null): bool
    {
        if ($model instanceof ScheduleNote) {
            return $this->manageNote($user, $model);
        }

        // Yalnızca hoca verildiğinde: herhangi bir dönemdeki notlarını görebilen; notlar listelenirken dönemine göre süzülür
        $targetUserId = null;
        if (is_numeric($dto)) {
            $targetUserId = (int)$dto;
        } elseif (is_numeric($model)) {
            $targetUserId = (int)$model;
        }

        if ($targetUserId !== null && (int)$user->id === (int)$targetUserId) {
            return true;
        }

        if ($targetUserId === null) {
            return $this->canManageNotes($user);
        }

        return $this->canManageLecturerNotes($user, $targetUserId);
    }

    /**
     * Not silme yetkisi (Not sahibi veya hocanın programlarını düzenleme yetkisi olan düzenleyici)
     */
    public function delete(User $user, ScheduleNote $note): bool
    {
        if ((int)$user->id === (int)$note->user_id) {
            return true;
        }

        return $this->canManageLecturerNotes($user, (int)$note->user_id, $note->semester, $note->academic_year);
    }

    /**
     * Notu düzenleyici olarak görme / durum güncelleme yetkisi (hocanın programlarını düzenleme kapsamına bağlı)
     */
    public function manageNote(User $user, ScheduleNote $note): bool
    {
        return $this->canManageLecturerNotes($user, (int)$note->user_id, $note->semester, $note->academic_year);
    }

    /**
     * Kullanıcı, hocanın verilen dönemdeki notlarını düzenleyici olarak görebilir ve yönetebilir mi?
     *
     * Hocanın kadrosunun bulunduğu veya o dönem ders verdiği yerlerden herhangi biri için şunlardan biri olmalıdır:
     * birimin müdürü/müdür yardımcısı, bölümün başkanı veya orada program düzenleme özel yetkisi olan kullanıcı.
     * Hocanın yalnızca başka dönemlerde ders verdiği bölümler notu göremez.
     *
     * @param string|null $semester Dönem verilmezse hocanın herhangi bir dönemdeki yerleri yeterlidir
     */
    public function canManageLecturerNotes(User $user, int $lecturerId, ?string $semester = null, ?string $academicYear = null): bool
    {
        static $cache = [];
        $key = implode(':', [$user->id, $user->role, $lecturerId, $semester, $academicYear]);
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        if ((int)$user->id === $lecturerId || $user->role === UserRole::Admin->value) {
            return $cache[$key] = true;
        }
        if (!$this->canManageNotes($user)) {
            return $cache[$key] = false;
        }

        $isUnitManager = $this->hasRole($user, UserRole::SubManager);
        if ($isUnitManager && $user->unit_id === null) {
            return $cache[$key] = true;
        }

        foreach ((new ScheduleNoteRepository())->getLecturerWorkplaces($lecturerId, $semester, $academicYear) as $place) {
            $chairpersonId = $place['chairperson_id'];
            unset($place['chairperson_id']);

            if (($isUnitManager && $place['unit_id'] === (int)$user->unit_id)
                || ($chairpersonId !== null && $chairpersonId === (int)$user->id)
                // Yeri belli olmayan kayıtta özel yetki aranmaz: hedefsiz sorgu herhangi bir yetkiyi yeterli sayar
                || (array_filter($place) && $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, null, $place))) {
                return $cache[$key] = true;
            }
        }

        return $cache[$key] = false;
    }

    /**
     * Program düzenleyicisi olarak notları görme, görüldü yapma ve durum güncelleme yetkisi
     */
    public function canManageNotes(User $user): bool
    {
        if (in_array($user->role, [
            UserRole::Admin->value,
            UserRole::Manager->value,
            UserRole::SubManager->value,
            UserRole::DepartmentHead->value,
        ], true)) {
            return true;
        }

        // Bölüm başkanı mı? (chairperson_id == $user->id)
        if ((new DepartmentRepository())->isChairpersonOfAnyDepartment($user->id)) {
            return true;
        }

        // Ders programı yönetme özel yetkisi var mı?
        if ($this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value)) {
            return true;
        }

        return false;
    }
}
