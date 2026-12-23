<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Lesson;
use App\Models\Department;
use App\Repositories\LessonAssignmentRepository;
use App\Enums\PermissionType;
use App\Enums\UserRole;

class LessonPolicy extends BasePolicy
{
    /**
     * Ders listesini görme yetkisi
     */
    public function list(User $user): bool
    {
        if ($this->hasExactRole($user, UserRole::Secretary)) {
            return $this->hasAnyPermission($user, PermissionType::MANAGE_LESSONS->value);
        }

        return $this->hasRole($user, UserRole::DepartmentHead) || 
               $this->hasAnyPermission($user, PermissionType::MANAGE_LESSONS->value);
    }

    /**
     * Ders detayını görme yetkisi
     */
    public function view(User $user, Lesson $lesson): bool
    {
        if ($this->hasRole($user, UserRole::SubManager)) {
            $lessonUnitId = $lesson->department ? $lesson->department->unit_id : (new Department())->find($lesson->department_id)?->unit_id;
            if (!is_null($user->unit_id) && $user->unit_id == $lessonUnitId) {
                return true;
            }
        }

        if ($user->role === UserRole::PayrollOfficer->value) {
            $lessonUnitId = $lesson->department ? $lesson->department->unit_id : (new Department())->find($lesson->department_id)?->unit_id;
            if (is_null($user->unit_id) || $user->unit_id == $lessonUnitId) {
                return true;
            }
        }

        // Dersi veren akademisyen
        if ($user->id === $lesson->lecturer?->id) {
            return true;
        }

        // Dersin bağlı olduğu bölümün başkanı
        if ($this->hasExactRole($user, UserRole::DepartmentHead)) {
            return $user->department_id === $lesson->department_id;
        }

        return $this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, $lesson) ||
               $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, $lesson);
    }

    /**
     * Yeni ders ekleme yetkisi
     */
    public function create(User $user, $model = null, $lessonData = null): bool
    {
        if ($this->hasRole($user, UserRole::SubManager)) {
            if (isset($lessonData->department_id)) {
                $dept = (new Department())->find($lessonData->department_id);
                if ($dept && !is_null($user->unit_id) && $user->unit_id == $dept->unit_id) {
                    return true;
                }
                // Kendi birimi dışındaysa aşağıda açıkça verilmiş yetkisine bakılır
            } else {
                return !is_null($user->unit_id);
            }
        }

        if ($this->hasExactRole($user, UserRole::DepartmentHead)) {
             if (isset($lessonData->department_id)) {
                 return $user->department_id == $lessonData->department_id;
             }
             return true;
        }

        if (isset($lessonData->department_id) || isset($lessonData->program_id)) {
            $data = [
                'department_id' => $lessonData->department_id ?? null,
                'program_id'    => $lessonData->program_id ?? null,
            ];
            return $this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, null, $data) ||
                   $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, null, $data);
        }

        return false;
    }

    /**
     * Ders güncelleme yetkisi
     */
    public function update(User $user, Lesson $lesson): bool
    {
        // Akademisyen kendi dersini güncelleyebilir; değiştirebileceği alanlar kısıtlıdır (bkz. edit_details)
        return $user->id === $lesson->lecturer?->id || $this->edit_details($user, $lesson);
    }

    /**
     * Dersin tüm bilgilerini (hoca, program, saat vb.) değiştirme yetkisi.
     * Yalnızca dersin hocası olmak yetmez; hoca kendi dersinde sadece mevcut ve derslik türünü değiştirebilir.
     */
    public function edit_details(User $user, Lesson $lesson): bool
    {
        if ($this->hasRole($user, UserRole::SubManager)) {
            $lessonUnitId = $lesson->department ? $lesson->department->unit_id : (new Department())->find($lesson->department_id)?->unit_id;
            if (!is_null($user->unit_id) && $user->unit_id == $lessonUnitId) {
                return true;
            }
        }

        // Bölüm başkanı kendi bölümünün derslerini güncelleyebilir
        if ($this->hasExactRole($user, UserRole::DepartmentHead)) {
            return $user->department_id === $lesson->department_id;
        }

        return $this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, $lesson) ||
               $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, $lesson);
    }

    /**
     * Ders silme yetkisi
     */
    public function delete(User $user, Lesson $lesson): bool
    {
        if ($this->hasRole($user, UserRole::SubManager)) {
            $lessonUnitId = $lesson->department ? $lesson->department->unit_id : (new Department())->find($lesson->department_id)?->unit_id;
            if (!is_null($user->unit_id) && $user->unit_id == $lessonUnitId) {
                return true;
            }
        }

        // Bölüm başkanı kendi bölümünün derslerini silebilir
        if ($this->hasExactRole($user, UserRole::DepartmentHead)) {
            return $user->department_id === $lesson->department_id;
        }

        return $this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, $lesson) ||
               $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, $lesson);
    }

    /**
     * Ders/sınav birleştirme yetkisi.
     * Model olarak Lesson verilirse ders kullanıcının birleştirme kapsamındaysa izin verir (bkz. {@see inCombineScope});
     * sınıf adı verilirse (ders henüz bilinmiyorsa) herhangi bir kapsamdaki yetkiye göre karar verir.
     *
     * İki dersi birleştirirken (veya bağlarını kaldırırken) derslerden birinin kapsamda olması yeterlidir;
     * bu kontrol LessonController tarafından yapılır (#134).
     *
     * @param array{semester: string, academic_year: string}|null $period İşlemin dönemi; hoca ve hocanın
     *        bağlantıları bu döneme göre belirlenir. Verilmezse aktif dönem kullanılır.
     */
    public function combine(User $user, $model = null, ?array $period = null): bool
    {
        if ($model instanceof Lesson) {
            return $this->inCombineScope($user, $model, $period['semester'] ?? null, $period['academic_year'] ?? null);
        }

        return $this->hasRole($user, UserRole::DepartmentHead) ||
               $this->hasAnyPermission($user, PermissionType::MANAGE_LESSONS->value) ||
               $this->hasAnyPermission($user, PermissionType::MANAGE_SCHEDULE->value);
    }

    /**
     * Dersin kullanıcının birleştirme kapsamında olup olmadığı:
     *  - dersin kendisi kullanıcının biriminde/bölümünde/yetkili olduğu kapsamdaysa, ya da
     *  - dersin (işlemin dönemindeki) hocası kullanıcının hocalarındansa: hocanın kadrosu veya o dönem
     *    ders verdiği yerler (user_affiliations) kullanıcının birimi/bölümü/yetkili olduğu kapsamdaysa.
     * Böylece bölüm başkanı kendi bölümünün hocalarının başka bölümlerde verdiği dersleri de birleştirebilir.
     */
    private function inCombineScope(User $user, Lesson $lesson, ?string $semester = null, ?string $academicYear = null): bool
    {
        if ($this->hasRole($user, UserRole::SubManager)) {
            $lessonUnitId = $lesson->department ? $lesson->department->unit_id : (new Department())->find($lesson->department_id)?->unit_id;
            if (is_null($user->unit_id) || $user->unit_id == $lessonUnitId) {
                return true;
            }
        }

        if ($this->hasExactRole($user, UserRole::DepartmentHead) && $user->department_id == $lesson->department_id) {
            return true;
        }

        if ($this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, $lesson) ||
            $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, $lesson)) {
            return true;
        }

        $hasPeriod = $semester !== null && $academicYear !== null;
        if ($hasPeriod) {
            // Dersin yüklü hocası başka bir dönemin olabilir; işlemin dönemindeki atama esas alınır
            $lecturer = (new LessonAssignmentRepository())->findByLessonAndPeriod((int) $lesson->id, $semester, $academicYear)?->lecturer;
        } else {
            $lecturer = $lesson->lecturer
                ?? (new LessonAssignmentRepository())->findActiveAssignmentForLesson((int) $lesson->id)?->lecturer;
        }
        return $lecturer instanceof User && $this->lecturerInScope($user, $lecturer, $semester, $academicYear);
    }

    /**
     * Hocanın kadrosu veya verilen dönemde (varsayılan aktif dönem) ders verdiği yerlerden biri kullanıcının kapsamında mı?
     */
    private function lecturerInScope(User $user, User $lecturer, ?string $semester = null, ?string $academicYear = null): bool
    {
        $places = [[
            'unit_id' => $lecturer->unit_id,
            'department_id' => $lecturer->department_id,
            'program_id' => $lecturer->program_id,
        ]];
        foreach ($lecturer->getAffiliations($semester, $academicYear) as $affiliation) {
            $places[] = [
                'unit_id' => $affiliation->unit_id,
                'department_id' => $affiliation->department_id,
                'program_id' => $affiliation->program_id,
            ];
        }

        $isSubManager = $this->hasRole($user, UserRole::SubManager);
        $isDepartmentHead = $this->hasExactRole($user, UserRole::DepartmentHead);
        foreach ($places as $place) {
            if (empty($place['unit_id']) && empty($place['department_id']) && empty($place['program_id'])) {
                continue;
            }
            if ($isSubManager && !is_null($user->unit_id) && $user->unit_id == $place['unit_id']) {
                return true;
            }
            if ($isDepartmentHead && !empty($user->department_id) && $user->department_id == $place['department_id']) {
                return true;
            }
            $data = array_filter($place);
            if ($this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, null, $data) ||
                $this->hasCascadePermission($user, PermissionType::MANAGE_SCHEDULE->value, null, $data)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Dersi ders/sınav programında yönetme yetkisi
     */
    public function manage_schedule(User $user, Lesson $lesson): bool
    {
        return $this->update($user, $lesson);
    }

    /**
     * Dersi yönetme yetkisi
     */
    public function manage_lessons(User $user, Lesson $lesson): bool
    {
        return $this->update($user, $lesson);
    }

    /**
     * Dersin hocasını değiştirme yetkisi
     */
    public function change_lecturer(User $user, Lesson $lesson): bool
    {
        if ($this->hasRole($user, UserRole::SubManager)) {
            $lessonUnitId = $lesson->department ? $lesson->department->unit_id : (new Department())->find($lesson->department_id)?->unit_id;
            if (!is_null($user->unit_id) && $user->unit_id == $lessonUnitId) {
                return true;
            }
        }

        if ($this->hasExactRole($user, UserRole::DepartmentHead)) {
            return $user->department_id === $lesson->department_id;
        }

        return $this->hasCascadePermission($user, PermissionType::MANAGE_LESSONS->value, $lesson);
    }
}
