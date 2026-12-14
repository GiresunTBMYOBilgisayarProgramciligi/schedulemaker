<?php

namespace App\Models;

use App\Core\Model;
use App\Core\Gate;
use App\Enums\UserRole;
use App\Enums\OwnerType;
use App\Repositories\UserAffiliationRepository;
use function App\Helpers\getSettingValue;
use Exception;

/**
 * users tablosundaki her biri kayıtı temsil eden sınıf
 */
class User extends Model
{
    public ?int $id = null;
    public ?string $password = null;
    public ?string $mail = null;
    public ?string $name = null;
    public ?string $last_name = null;
    public ?string $role = null;
    public ?string $title = null;
    public ?int $department_id = null;
    public ?int $program_id = null;
    public ?int $unit_id = null;
    public ?\DateTime $register_date = null;
    public ?\DateTime $last_login = null;

    public ?Department $department = null;
    public ?Program $program = null;
    public ?Unit $unit = null;
    public array $schedules = [];
    public array $lessons = [];
    public array $affiliations = [];
    /** Gözetmen seçiminde gösterilen, aynı gün ders/sınav bilgisi (DB'ye yazılmaz) */
    public ?string $day_note = null;
    /** Gözetmen seçiminde gösterilen, düzenlenen sınav türündeki gözetmenlik görevi sayısı (DB'ye yazılmaz) */
    public ?int $exam_duty_count = null;
    /** Gözetmen seçiminde: hoca sınav saatini tercih edilen saat olarak işaretlemiş (DB'ye yazılmaz) */
    public ?bool $prefers_slot = null;
    /** Gözetmen seçiminde: sınav günü dersi var (staj hariç) (DB'ye yazılmaz) */
    public ?bool $day_has_lesson = null;
    /** Gözetmen seçiminde: sınav günü başka sınavı/görevi var (DB'ye yazılmaz) */
    public ?bool $day_has_exam = null;
    /** Gözetmen seçiminde sıralama puanı, ObserverRanking (DB'ye yazılmaz) */
    public ?int $rank_score = null;
    protected array $dateFields = ['register_date', 'last_login'];
    protected array $excludeFromDb = ['department', 'program', 'unit', 'schedules', 'lessons', 'affiliations', 'day_note', 'exam_duty_count', 'prefers_slot', 'day_has_lesson', 'day_has_exam', 'rank_score'];
    protected string $table_name = "users";


    public function getLabel(): string
    {
        return "kullanıcı";
    }

    public function getLogDetail(): string
    {
        return $this->getFullName();
    }

    /**
     * Hocanın kadrosu dışında ders verdiği birim/bölüm/program bağlantıları.
     * Bağlantılar döneme göre tutulur; dönem verilmezse aktif dönem kullanılır (ve sonuç önbelleğe alınır).
     *
     * @return UserAffiliation[]
     */
    public function getAffiliations(?string $semester = null, ?string $academicYear = null): array
    {
        $isActivePeriod = $semester === null && $academicYear === null;
        if ($isActivePeriod && !empty($this->affiliations)) {
            return $this->affiliations;
        }
        if (!$this->id) {
            return [];
        }
        $affiliations = (new UserAffiliationRepository())->findForUser((int) $this->id, $semester, $academicYear);
        if ($isActivePeriod) {
            $this->affiliations = $affiliations;
        }
        return $affiliations;
    }

    public function getAffiliationsRelation(array $results, array $options = []): array
    {
        $userIds = array_unique(array_column($results, 'id'));
        if (empty($userIds)) return $results;

        $affiliations = (new UserAffiliationRepository())->findForUsers(
            array_map('intval', $userIds),
            $options['semester'] ?? null,
            $options['academic_year'] ?? null
        );
        $grouped = [];
        foreach ($affiliations as $aff) {
            $grouped[$aff->user_id][] = $aff;
        }

        foreach ($results as &$row) {
            $row['affiliations'] = $grouped[$row['id']] ?? [];
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getLessonsRelation(array $results, array $options = []): array
    {
        $userIds = array_column($results, 'id');
        if (empty($userIds))
            return $results;

        $semester = $options['semester'] ?? getSettingValue('semester');
        $academicYear = $options['academic_year'] ?? getSettingValue('academic_year');

        $where = ['lecturer_id' => ['in' => $userIds]];
        if (!empty($semester)) {
            $where['semester'] = $semester;
        }
        if (!empty($academicYear)) {
            $where['academic_year'] = $academicYear;
        }

        $assignments = (new LessonAssignment())->get()->where($where)->all();

        $lessonIds = array_unique(array_column($assignments, 'lesson_id'));
        $lessonsKeyed = [];
        if (!empty($lessonIds)) {
            $query = (new Lesson())->get()->where(['id' => ['in' => $lessonIds]]);
            if (isset($options['with'])) {
                $query->with($options['with']);
            }
            foreach ($query->all() as $lesson) {
                $lessonsKeyed[$lesson->id] = $lesson;
            }
        }

        $lessonsGrouped = [];
        foreach ($assignments as $asgn) {
            if (isset($lessonsKeyed[$asgn->lesson_id])) {
                $lessonsGrouped[$asgn->lecturer_id][] = $lessonsKeyed[$asgn->lesson_id];
            }
        }

        foreach ($results as &$row) {
            $row['lessons'] = $lessonsGrouped[$row['id']] ?? [];
        }
        return $results;
    }


    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getSchedulesRelation(array $results, array $options = []): array
    {
        $ids = array_column($results, 'id');
        if (empty($ids))
            return $results;

        $query = (new Schedule())->get()
            ->where([
                'owner_type' => OwnerType::USER->value,
                'owner_id' => ['in' => $ids]
            ]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $schedules = $query->all();

        $schedulesGrouped = [];
        foreach ($schedules as $schedule) {
            $schedulesGrouped[$schedule->owner_id][] = $schedule;
        }

        foreach ($results as &$row) {
            $row['schedules'] = $schedulesGrouped[$row['id']] ?? [];
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getDepartmentRelation(array $results, array $options = []): array
    {
        $departmentIds = array_unique(array_column($results, 'department_id'));
        if (empty($departmentIds))
            return $results;

        $query = (new Department())->get()->where(['id' => ['in' => $departmentIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $departments = $query->all();
        $departmentsKeyed = [];
        foreach ($departments as $dept) {
            $departmentsKeyed[$dept->id] = $dept;
        }

        foreach ($results as &$userRow) {
            if (isset($userRow['department_id']) && isset($departmentsKeyed[$userRow['department_id']])) {
                $userRow['department'] = $departmentsKeyed[$userRow['department_id']];
            } else {
                $userRow['department'] = null;
            }
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getProgramRelation(array $results, array $options = []): array
    {
        $programIds = array_unique(array_column($results, 'program_id'));
        if (empty($programIds))
            return $results;

        $query = (new Program())->get()->where(['id' => ['in' => $programIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $programs = $query->all();
        $programsKeyed = [];
        foreach ($programs as $prog) {
            $programsKeyed[$prog->id] = $prog;
        }

        foreach ($results as &$userRow) {
            if (isset($userRow['program_id']) && isset($programsKeyed[$userRow['program_id']])) {
                $userRow['program'] = $programsKeyed[$userRow['program_id']];
            } else {
                $userRow['program'] = null;
            }
        }
        return $results;
    }

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws Exception
     */
    public function getUnitRelation(array $results, array $options = []): array
    {
        $unitIds = array_unique(array_column($results, 'unit_id'));
        if (empty($unitIds))
            return $results;

        $query = (new Unit())->get()->where(['id' => ['in' => $unitIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $units = $query->all();
        $unitsKeyed = [];
        foreach ($units as $unit) {
            $unitsKeyed[$unit->id] = $unit;
        }

        foreach ($results as &$userRow) {
            if (isset($userRow['unit_id']) && isset($unitsKeyed[$userRow['unit_id']])) {
                $userRow['unit'] = $unitsKeyed[$userRow['unit_id']];
            } else {
                $userRow['unit'] = null;
            }
        }
        return $results;
    }

    public function getRegisterDate(): string
    {
        return !is_null($this->register_date) ? $this->register_date->format('Y-m-d H:i:s') : "";
    }

    public function getLastLogin(): string
    {
        return !is_null($this->last_login) ? $this->last_login->format('Y-m-d H:i:s') : "Hiç Giriş Yapılmadı";
    }

    /**
     * Kullanıdı Ünvanı, Adı ve Soyadını birleştirerek döner
     * todo Lesson fullname gibi parametreler eklenebilir.
     * @return string
     */
    public function getFullName(): string
    {
        return trim($this->title . " " . $this->name . " " . $this->last_name);
    }

    public function getRoleName(): string
    {
        $roleEnum = UserRole::tryFrom($this->role);
        return $roleEnum ? $roleEnum->getLabel() : "";
    }

    public function getGravatarURL($size = 50): string
    {
        $default = "";
        return "https://www.gravatar.com/avatar/" . md5(strtolower(trim($this->mail))) . "?d=" . urlencode($default) . "&s=" . $size;
    }

    /**
     * Kullanıcının haftalık ders saatini hesaplar.
     * $withChild false ise birleştirilmiş (çocuk) dersler katılmaz, true ise hepsi katılır.
     *
     * @param bool $withChild
     * @return int
     */
    public function getWeeklyHours(bool $withChild = false): int
    {
        return array_reduce(
            $this->lessons,
            fn(int $sum, $lesson) => $sum + ($withChild || empty($lesson->parentLesson) ? ($lesson->hours ?? 0) : 0),
            0
        );
    }

    /**
     * Kullanıcının ders sayısını hesaplar.
     * $withChild false ise birleştirilmiş (çocuk) dersler katılmaz, true ise hepsi katılır.
     *
     * @param bool $withChild
     * @return int
     */
    public function getLessonCount(bool $withChild = false): int
    {
        if ($withChild) {
            return count($this->lessons);
        }

        return array_reduce(
            $this->lessons,
            fn(int $sum, $lesson) => $sum + (empty($lesson->parentLesson) ? 1 : 0),
            0
        );
    }

    /**
     * Kullanıcının derslerindeki toplam öğrenci sayısını hesaplar.
     *
     * @return int
     */
    public function getTotalStudents(): int
    {
        return array_reduce(
            $this->lessons,
            fn(int $sum, $lesson) => $sum + ($lesson->size ?? 0),
            0
        );
    }

    /**
     * Kadrosunun bulunduğu birim ve verilen dönemde (varsayılan aktif dönem) ders verdiği diğer birimlerin ID'leri.
     * @return array
     */
    public function getRelatedUnitIds(?string $semester = null, ?string $academicYear = null): array
    {
        $ids = [];
        if ($this->unit_id) {
            $ids[] = $this->unit_id;
        }
        foreach ($this->getAffiliations($semester, $academicYear) as $affil) {
            if ($affil->unit_id) {
                $ids[] = $affil->unit_id;
            }
        }
        return array_unique($ids);
    }

    /**
     * Kadrosunun bulunduğu bölüm ve verilen dönemde (varsayılan aktif dönem) ders verdiği diğer bölümlerin ID'leri.
     * @return array
     */
    public function getRelatedDepartmentIds(?string $semester = null, ?string $academicYear = null): array
    {
        $ids = [];
        if ($this->department_id) {
            $ids[] = $this->department_id;
        }
        foreach ($this->getAffiliations($semester, $academicYear) as $affil) {
            if ($affil->department_id) {
                $ids[] = $affil->department_id;
            }
        }
        return array_unique($ids);
    }

    /**
     * Kadrosunun bulunduğu program ve verilen dönemde (varsayılan aktif dönem) ders verdiği diğer programların ID'leri.
     * @return array
     */
    public function getRelatedProgramIds(?string $semester = null, ?string $academicYear = null): array
    {
        $ids = [];
        if ($this->program_id) {
            $ids[] = $this->program_id;
        }
        foreach ($this->getAffiliations($semester, $academicYear) as $affil) {
            if ($affil->program_id) {
                $ids[] = $affil->program_id;
            }
        }
        return array_unique($ids);
    }

    /**
     * Kullanıcının belirtilen rol seviyesine sahip olup olmadığını kontrol eder.
     *
     * @param string|UserRole $role
     * @param bool $reverse
     * @return bool
     */
    public function hasRole(string|UserRole $role, bool $reverse = false): bool
    {
        return Gate::hasRole($this, $role, $reverse);
    }

    /**
     * Kullanıcının akademik bir role sahip olup olmadığını kontrol eder.
     *
     * @return bool
     */
    public function isAcademic(): bool
    {
        $roleEnum = UserRole::tryFrom($this->role ?? '');
        return $roleEnum?->isAcademic() ?? false;
    }

    /**
     * Kullanıcının idari (akademik olmayan) bir role sahip olup olmadığını kontrol eder.
     *
     * @return bool
     */
    public function isAdministrative(): bool
    {
        $roleEnum = UserRole::tryFrom($this->role ?? '');
        return $roleEnum?->isAdministrative() ?? true;
    }
}