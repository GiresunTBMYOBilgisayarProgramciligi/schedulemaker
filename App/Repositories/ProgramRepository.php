<?php

namespace App\Repositories;

use App\Enums\UnitType;
use App\Enums\UserRole;
use App\Models\Program;
use App\Models\User;
use App\Middlewares\AuthMiddleware;
use function App\Helpers\getMaxSemesterNo;
use Exception;

class ProgramRepository extends BaseRepository
{
    protected string $modelClass = Program::class;

    /**
     * Yetkilendirilmiş programları birim ve bölüm ilişkileriyle birlikte getirir.
     *
     * @param User|null $user
     * @param array $conditions
     * @return Program[]
     * @throws Exception
     */
    public function getAuthorizedProgramsWithHierarchy(?User $user = null, array $conditions = ['active' => true]): array
    {
        $user = $user ?? AuthMiddleware::user();
        $relations = ['department' => ['with' => ['unit']]];

        if ($user && $user->role === UserRole::DepartmentHead->value && !empty($user->department_id)) {
            $conditions['department_id'] = $user->department_id;
        }

        return $this->getAuthorized('view', $conditions, $relations);
    }

    /**
     * Ada göre program bulur.
     * 
     * @param string $name
     * @return Program|null
     * @throws Exception
     */
    public function findByName(string $name): ?Program
    {
        return $this->findOneBy(["name" => $name]);
    }

    /**
     * Sadece aktif (active=1) programları ilişkileriyle birlikte getirir.
     *
     * @return Program[]
     * @throws Exception
     */
    public function getActiveProgramsWithDetails(): array
    {
        /** @var Program $model */
        $model = new $this->modelClass;
        return $model->get()->where(['active' => true])
            ->with(['lecturers', 'lessons', 'department' => ['with' => ['chairperson', 'unit']]])
            ->all();
    }

    /**
     * Program listesi için tüm programları bölüm bilgisiyle getirir.
     *
     * @return Program[]
     * @throws Exception
     */
    public function getAllProgramsWithDepartment(): array
    {
        /** @var Program $model */
        $model = new $this->modelClass;
        return $model->get()->with(['department'])->all();
    }

    /**
     * Program detay sayfası için programı ilişkileriyle getirir.
     *
     * @param int $id Program ID
     * @return Program|null
     * @throws Exception
     */
    public function findProgramWithDetails(int $id): ?Program
    {
        /** @var Program $model */
        $model = new $this->modelClass;
        return $model->get()->where(['id' => $id])
            ->with([
                'department' => ['with' => ['chairperson']], 
                'lecturers', 
                'lessons' => ['with' => ['lecturer', 'parentLesson' => ['with' => ['program']]]], 
                'schedules' => ['with' => ['items']]
            ])
            ->first();
    }

    /**
     * Programın birim türüne göre toplam yarıyıl sayısını hesaplar (MYO için 4, Fakülte/Yüksekokul için 8).
     *
     * @param int $programId
     * @return int
     * @throws Exception
     */
    public function getProgramTotalSemesters(int $programId): int
    {
        /** @var Program $model */
        $model = new $this->modelClass;
        $program = $model->get()->where(['id' => $programId])
            ->with(['department' => ['with' => ['unit']]])
            ->first();

        $unitTypeStr = $program?->department?->unit?->type ?? '';
        $unitType = UnitType::tryFrom($unitTypeStr);
        $defaultSemesters = $unitType ? $unitType->getDefaultSemesterCount() : 4;

        $maxRegistered = getMaxSemesterNo($programId);
        if ($maxRegistered > 4 && $defaultSemesters < 8) {
            $defaultSemesters = 8;
        }

        return max($defaultSemesters, $maxRegistered);
    }

    /**
     * Programın 2. sınıf dersleri dönemle birlikte 3. ve 4. yarıyıl arasında değişiyor mu? (bkz. UnitType::rotatesSemesters)
     */
    public function rotatesSemesters(int $programId): bool
    {
        /** @var Program|null $program */
        $program = (new $this->modelClass)->get()->where(['id' => $programId])
            ->with(['department' => ['with' => ['unit']]])
            ->first();

        return UnitType::tryFrom((string) $program?->department?->unit?->type)?->rotatesSemesters() ?? false;
    }
}
