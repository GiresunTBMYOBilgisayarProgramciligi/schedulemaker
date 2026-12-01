<?php

namespace App\Repositories;

use App\Models\UserAffiliation;
use Exception;
use function App\Helpers\getSettingValue;

/**
 * Hoca bağlantıları (user_affiliations).
 *
 * Bir kayıt, hocanın kadrosu dışındaki bir birim/bölüm/programda o dönem ders verdiğini gösterir.
 * Kayıtlar elle girilmez; ders atamalarından (lesson_assignments) türetilir ve {@see rebuild} ile
 * yeniden hesaplanır. Bu yüzden atama kaldırıldığında veya hoca değiştiğinde eski bağlantı kalmaz.
 */
class UserAffiliationRepository extends BaseRepository
{
    protected string $modelClass = UserAffiliation::class;

    /**
     * Verilen hocaların ve/veya dönemin bağlantılarını ders atamalarından yeniden oluşturur.
     *
     * @param int[]|null $lecturerIds null ise tüm hocalar
     * @param string|null $semester null ise tüm dönemler (academicYear ile birlikte verilmeli)
     * @param string|null $academicYear
     * @throws Exception
     */
    public function rebuild(?array $lecturerIds = null, ?string $semester = null, ?string $academicYear = null): void
    {
        if ($lecturerIds !== null) {
            $lecturerIds = array_values(array_unique(array_filter(array_map('intval', $lecturerIds))));
            if (empty($lecturerIds)) {
                return;
            }
        }

        $deleteWhere = ['1 = 1'];
        $selectWhere = [];
        $params = [];
        if ($lecturerIds !== null) {
            $placeholders = [];
            foreach ($lecturerIds as $i => $id) {
                $placeholders[] = ":uid$i";
                $params["uid$i"] = $id;
            }
            $in = implode(',', $placeholders);
            $deleteWhere[] = "user_id IN ($in)";
            $selectWhere[] = "la.lecturer_id IN ($in)";
        }
        if ($semester !== null && $academicYear !== null) {
            $deleteWhere[] = 'semester = :semester AND academic_year = :academic_year';
            $selectWhere[] = 'la.semester = :semester AND la.academic_year = :academic_year';
            $params['semester'] = $semester;
            $params['academic_year'] = $academicYear;
        }

        $delete = $this->db->prepare('DELETE FROM user_affiliations WHERE ' . implode(' AND ', $deleteWhere));
        $delete->execute($params);

        // Hocanın kadrosuyla (birim, bölüm, program) birebir aynı yerdeki dersler bağlantı oluşturmaz
        $insert = $this->db->prepare("
            INSERT INTO user_affiliations (user_id, unit_id, department_id, program_id, semester, academic_year)
            SELECT DISTINCT la.lecturer_id, d.unit_id, d.id, l.program_id, la.semester, la.academic_year
              FROM lesson_assignments la
              JOIN lessons l ON l.id = la.lesson_id
              JOIN users u ON u.id = la.lecturer_id
              LEFT JOIN programs p ON p.id = l.program_id
              LEFT JOIN departments d ON d.id = COALESCE(l.department_id, p.department_id)
             WHERE (d.id IS NOT NULL OR l.program_id IS NOT NULL)
               AND NOT (u.unit_id <=> d.unit_id AND u.department_id <=> d.id AND u.program_id <=> l.program_id)
               " . ($selectWhere ? 'AND ' . implode(' AND ', $selectWhere) : '')
        );
        $insert->execute($params);
    }

    /**
     * Bir dersin atandığı tüm hocaların bağlantılarını (tüm dönemler) yeniden oluşturur.
     * Dersin bölümü/programı değiştiğinde veya ders silinmeden önce/sonra kullanılır.
     *
     * @param int[] $extraLecturerIds Atama silinmişse etkilenen hocalar ayrıca verilebilir
     * @throws Exception
     */
    public function rebuildForLesson(int $lessonId, array $extraLecturerIds = []): void
    {
        $this->rebuild(array_merge($this->lecturerIdsOfLesson($lessonId), $extraLecturerIds));
    }

    /**
     * Dersin atandığı hocaların ID'leri (tüm dönemler). Ders silinmeden önce etkilenecek hocaları almak için.
     *
     * @return int[]
     */
    public function lecturerIdsOfLesson(int $lessonId): array
    {
        $stmt = $this->db->prepare('SELECT DISTINCT lecturer_id FROM lesson_assignments WHERE lesson_id = :lesson_id');
        $stmt->execute(['lesson_id' => $lessonId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Hocanın verilen dönemdeki bağlantıları. Dönem verilmezse aktif dönem kullanılır.
     *
     * @return UserAffiliation[]
     * @throws Exception
     */
    public function findForUser(int $userId, ?string $semester = null, ?string $academicYear = null): array
    {
        return $this->findForUsers([$userId], $semester, $academicYear);
    }

    /**
     * Hocaların verilen dönemdeki bağlantıları. Dönem verilmezse aktif dönem kullanılır.
     *
     * @param int[] $userIds
     * @return UserAffiliation[]
     * @throws Exception
     */
    public function findForUsers(array $userIds, ?string $semester = null, ?string $academicYear = null): array
    {
        if (empty($userIds)) {
            return [];
        }
        return (new UserAffiliation())->get()->where(array_merge(
            ['user_id' => ['in' => array_values($userIds)]],
            self::periodFilter($semester, $academicYear)
        ))->all();
    }

    /**
     * Verilen birim/bölüm/programa o dönem bağlı (orada ders veren) hocaların ID'leri.
     * Dönem verilmezse aktif dönem kullanılır.
     *
     * @param array{unit_id?: int, department_id?: int, program_id?: int} $filters
     * @return int[]
     * @throws Exception
     */
    public function findUserIdsBy(array $filters, ?string $semester = null, ?string $academicYear = null): array
    {
        $affiliations = (new UserAffiliation())->get()->where(array_merge(
            $filters,
            self::periodFilter($semester, $academicYear)
        ))->all();
        return array_values(array_unique(array_map(fn($a) => (int) $a->user_id, $affiliations)));
    }

    /**
     * @return array{semester: string, academic_year: string}
     */
    private static function periodFilter(?string $semester, ?string $academicYear): array
    {
        return [
            'semester' => $semester ?: getSettingValue('semester'),
            'academic_year' => $academicYear ?: getSettingValue('academic_year'),
        ];
    }
}
