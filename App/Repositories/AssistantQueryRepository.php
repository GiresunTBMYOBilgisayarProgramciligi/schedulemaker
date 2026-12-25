<?php

namespace App\Repositories;

use App\Enums\ClassroomType;
use App\Enums\OwnerType;
use App\Enums\UserRole;
use PDO;

/**
 * Program asistanının salt okunur sorguları. Yetki denetimi çağıran sınıftadır (AssistantTools).
 */
class AssistantQueryRepository extends BaseRepository
{
    private const SEARCH_LIMIT = 20;

    /**
     * Ders takvimlerindeki kayıtlar. Her ders/sınav, dersin kendi takviminde bir kez bulunur; program takvimleri
     * birleştirilmiş derslerde tekrar içerir.
     *
     * @param array{week_index?: ?int, day_index?: ?int, program_id?: ?int, department_id?: ?int, semester_no?: ?int, lesson_id?: ?int} $filters
     */
    public function lessonItems(string $type, string $semester, string $academicYear, array $filters = []): array
    {
        $sql = "SELECT s.id AS schedule_id, s.is_published, s.owner_id AS lesson_id, i.day_index, i.week_index, i.start_time, i.end_time,
                       i.data, i.detail, l.code, l.name, l.group_no, l.semester_no, l.size, l.program_id, p.name AS program
                FROM schedules s
                JOIN schedule_items i ON i.schedule_id = s.id
                JOIN lessons l ON l.id = s.owner_id
                LEFT JOIN programs p ON p.id = l.program_id
                WHERE s.owner_type = ? AND s.type = ? AND s.semester = ? AND s.academic_year = ? AND i.status IN ('single', 'group')";
        $params = [OwnerType::LESSON->value, $type, $semester, $academicYear];
        $columns = [
            'week_index' => 'i.week_index', 'day_index' => 'i.day_index', 'program_id' => 'l.program_id',
            'department_id' => 'p.department_id',
            'semester_no' => 'l.semester_no', 'lesson_id' => 'l.id',
        ];
        foreach ($columns as $key => $column) {
            if (isset($filters[$key])) {
                $sql .= " AND $column = ?";
                $params[] = $filters[$key];
            }
        }

        $rows = $this->fetch($sql . ' ORDER BY i.week_index, i.day_index, i.start_time, i.end_time, l.code, l.group_no, i.id', $params);
        foreach ($rows as &$row) {
            foreach (['data', 'detail'] as $field) {
                $value = is_string($row[$field]) ? @unserialize($row[$field], ['allowed_classes' => false]) : null;
                $row[$field] = is_array($value) ? $value : [];
            }
        }

        return $rows;
    }

    /**
     * Dönemdeki ders atamaları: ders kimliği => hoca.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function lecturersByLesson(string $semester, string $academicYear): array
    {
        $lecturers = [];
        $rows = $this->fetch(
            'SELECT la.lesson_id, u.id, u.title, u.name, u.last_name FROM lesson_assignments la
             JOIN users u ON u.id = la.lecturer_id WHERE la.semester = ? AND la.academic_year = ?',
            [$semester, $academicYear]
        );
        foreach ($rows as $row) {
            $lecturers[(int) $row['lesson_id']] = ['id' => (int) $row['id'], 'name' => $this->fullName($row)];
        }

        return $lecturers;
    }

    /**
     * @param int[] $ids
     * @return array<int, string> kullanıcı kimliği => unvanlı ad
     */
    public function userNames(array $ids): array
    {
        $rows = $this->fetchByIds('SELECT id, title, name, last_name FROM users WHERE id IN', $ids);

        return array_combine(array_map('intval', array_column($rows, 'id')), array_map($this->fullName(...), $rows));
    }

    /**
     * @param int[] $ids
     * @return array<int, string>
     */
    public function classroomNames(array $ids): array
    {
        $rows = $this->fetchByIds('SELECT id, name FROM classrooms WHERE id IN', $ids);

        return array_combine(array_map('intval', array_column($rows, 'id')), array_column($rows, 'name'));
    }

    public function searchLecturers(string $query): array
    {
        [$where, $params] = $this->allWords("CONCAT_WS(' ', u.title, u.name, u.last_name)", $query);
        $roles = UserRole::getAcademicRoles();

        return array_map(fn(array $row) => [
            'id' => (int) $row['id'], 'ad' => $this->fullName($row), 'bolum' => $row['department'],
        ], $this->fetch(
            'SELECT u.id, u.title, u.name, u.last_name, d.name AS department FROM users u LEFT JOIN departments d ON d.id = u.department_id
             WHERE u.role IN (' . $this->marks($roles) . ") AND $where ORDER BY u.name, u.last_name LIMIT " . self::SEARCH_LIMIT,
            [...$roles, ...$params]
        ));
    }

    public function searchDepartments(string $query): array
    {
        [$where, $params] = $this->allWords("CONCAT_WS(' ', d.name, u.name)", $query);

        return $this->fetch(
            "SELECT d.id, d.name AS ad, u.name AS birim FROM departments d LEFT JOIN units u ON u.id = d.unit_id
             WHERE d.active = 1 AND $where ORDER BY d.name LIMIT " . self::SEARCH_LIMIT,
            $params
        );
    }

    public function searchPrograms(string $query): array
    {
        [$where, $params] = $this->allWords("CONCAT_WS(' ', p.name, d.name)", $query);

        return $this->fetch(
            "SELECT p.id, p.name AS ad, d.name AS bolum FROM programs p LEFT JOIN departments d ON d.id = p.department_id
             WHERE p.active = 1 AND $where ORDER BY p.name LIMIT " . self::SEARCH_LIMIT,
            $params
        );
    }

    /**
     * Dönemde hocası atanmış dersler arasında arar.
     */
    public function searchLessons(string $query, string $semester, string $academicYear): array
    {
        [$where, $params] = $this->allWords("CONCAT_WS(' ', l.code, l.name)", $query);

        return $this->fetch(
            "SELECT l.id, l.code AS kod, l.name AS ad, l.group_no AS grup, l.semester_no AS yariyil, p.name AS program
             FROM lessons l LEFT JOIN programs p ON p.id = l.program_id
             WHERE $where AND EXISTS (SELECT 1 FROM lesson_assignments la WHERE la.lesson_id = l.id AND la.semester = ? AND la.academic_year = ?)
             ORDER BY l.name, p.name, l.group_no LIMIT " . self::SEARCH_LIMIT,
            [...$params, $semester, $academicYear]
        );
    }

    public function searchClassrooms(string $query): array
    {
        [$where, $params] = $this->allWords("CONCAT_WS(' ', c.name, b.name)", $query);

        return $this->fetch(
            "SELECT c.id, c.name AS ad, b.name AS bina FROM classrooms c LEFT JOIN buildings b ON b.id = c.building_id
             WHERE $where ORDER BY c.name LIMIT " . self::SEARCH_LIMIT,
            $params
        );
    }

    /**
     * Verilen saatte takvimi boş olan derslikler (uzaktan eğitim sınıfları hariç; onlar her zaman uygundur).
     */
    public function freeClassrooms(string $type, string $semester, string $academicYear, int $weekIndex, int $dayIndex, string $start, string $end): array
    {
        return $this->fetch(
            "SELECT c.name AS derslik, b.name AS bina, c.class_size AS ders_kapasitesi, c.exam_size AS sinav_kapasitesi
             FROM classrooms c LEFT JOIN buildings b ON b.id = c.building_id
             WHERE c.type <> ? AND NOT EXISTS (" . $this->busySql('c.id') . ') ORDER BY b.name, c.name',
            [ClassroomType::REMOTE_EDUCATION->value, OwnerType::CLASSROOM->value, $type, $semester, $academicYear, $weekIndex, $dayIndex, $end, $start]
        );
    }

    /**
     * Verilen saatte takvimi boş olan öğretim elemanları. "Uygun değil" işaretli saat dolu, tercih edilen saat boş sayılır.
     *
     * @param int[] $unitIds
     * @param array{department_ids?: int[], exclude_department_ids?: int[], exclude_lecturer_ids?: int[]} $filters
     * @return array<int, array{hoca: string, bolum: ?string, birim: ?string}>
     */
    public function freeLecturers(array $unitIds, array $filters, string $type, string $semester, string $academicYear, int $weekIndex, int $dayIndex, string $start, string $end): array
    {
        if ($unitIds === []) {
            return [];
        }
        $roles = UserRole::getAcademicRoles();
        $sql = 'SELECT u.title, u.name, u.last_name, d.name AS department, un.name AS unit FROM users u
             LEFT JOIN departments d ON d.id = u.department_id LEFT JOIN units un ON un.id = u.unit_id
             WHERE u.role IN (' . $this->marks($roles) . ') AND u.unit_id IN (' . $this->marks($unitIds) . ')
               AND NOT EXISTS (' . $this->busySql('u.id') . ')';
        $params = [...$roles, ...$unitIds, OwnerType::USER->value, $type, $semester, $academicYear, $weekIndex, $dayIndex, $end, $start];
        // Bölümü boş olan hoca "şu bölümden olmasın" süzgecinde listede kalır
        foreach ([
            'department_ids' => 'u.department_id IN (%s)',
            'exclude_department_ids' => '(u.department_id IS NULL OR u.department_id NOT IN (%s))',
            'exclude_lecturer_ids' => 'u.id NOT IN (%s)',
        ] as $key => $condition) {
            if (!empty($filters[$key])) {
                $sql .= ' AND ' . sprintf($condition, $this->marks($filters[$key]));
                array_push($params, ...$filters[$key]);
            }
        }

        return array_map(fn(array $row) => [
            'hoca' => $this->fullName($row), 'bolum' => $row['department'], 'birim' => $row['unit'],
        ], $this->fetch($sql . ' ORDER BY u.name, u.last_name', $params));
    }

    private function busySql(string $ownerColumn): string
    {
        return "SELECT 1 FROM schedules s JOIN schedule_items i ON i.schedule_id = s.id
                WHERE s.owner_type = ? AND s.owner_id = $ownerColumn AND s.type = ? AND s.semester = ? AND s.academic_year = ?
                  AND i.week_index = ? AND i.day_index = ? AND i.status <> 'preferred' AND i.start_time < ? AND i.end_time > ?";
    }

    /**
     * Aramadaki her sözcüğün geçmesini ister ("Samet ATABAŞ" ile "Atabaş Samet" aynı kişiyi bulur).
     *
     * @return array{0: string, 1: string[]}
     */
    private function allWords(string $expression, string $query): array
    {
        $words = array_slice(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
        if ($words === []) {
            return ['1 = 0', []];
        }

        return [
            implode(' AND ', array_fill(0, count($words), "$expression LIKE ?")),
            array_map(fn(string $word) => '%' . addcslashes($word, '%_\\') . '%', $words),
        ];
    }

    private function fullName(array $row): string
    {
        return trim($row['title'] . ' ' . $row['name'] . ' ' . $row['last_name']);
    }

    private function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private function fetchByIds(string $sql, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids === [] ? [] : $this->fetch("$sql (" . $this->marks($ids) . ')', $ids);
    }

    private function fetch(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
