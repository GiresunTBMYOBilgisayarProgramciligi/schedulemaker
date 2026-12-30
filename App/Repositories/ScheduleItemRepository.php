<?php

namespace App\Repositories;

use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Models\ScheduleItem;
use Exception;

/**
 * ScheduleItem Repository
 * 
 * ScheduleItem model için veri erişim katmanı
 */
class ScheduleItemRepository extends BaseRepository
{
    protected string $modelClass = ScheduleItem::class;

    /**
     * Silinen hoca/gözetmen veya dersliği, geride kalan sınav kayıtlarından (data ve detail) çıkarır; sınavın kendisi
     * korunur. Silinmiş kayda referans kalırsa ScheduleItem::getSlotDatas istisna fırlatır ve program açılmaz.
     *
     * @param string $ownerType 'user' | 'classroom'
     * @return int[] Güncellenen öğelerin bağlı olduğu program (schedule) id'leri
     */
    public function purgeExamResourceReferences(string $ownerType, int $resourceId): array
    {
        $isUser = $ownerType === OwnerType::USER->value;
        $dataKey = $isUser ? 'lecturer_id' : 'classroom_id';
        // detail içinde gözetmen observers[].id ya da (eski kayıtlarda) observer_id olarak geçer
        $detailKeys = $isUser ? ['id', 'observer_id'] : ['classroom_id'];

        // Ön eleme: id, serialize edilmiş veride string ("12") ya da int (i:12;) olabilir
        $likes = [];
        $params = [];
        foreach (array_merge([['data', $dataKey]], array_map(fn($key) => ['detail', $key], $detailKeys)) as [$column, $key]) {
            foreach (['s:' . strlen((string) $resourceId) . ':"' . $resourceId . '";', 'i:' . $resourceId . ';'] as $value) {
                $likes[] = "si.$column LIKE ?";
                $params[] = '%"' . $key . '";' . $value . '%';
            }
        }
        $types = ExamType::values();
        $stmt = $this->db->prepare(
            'SELECT si.id, si.schedule_id, si.data, si.detail, s.owner_type FROM schedule_items si
             JOIN schedules s ON s.id = si.schedule_id
             WHERE s.type IN (' . implode(',', array_fill(0, count($types), '?')) . ') AND (' . implode(' OR ', $likes) . ')'
        );
        $stmt->execute(array_merge($types, $params));

        $update = $this->db->prepare('UPDATE schedule_items SET data = ?, detail = ? WHERE id = ?');
        $scheduleIds = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $data = $row['data'] === null ? null : @unserialize((string) $row['data'], ['allowed_classes' => false]);
            $detail = $row['detail'] === null ? null : @unserialize((string) $row['detail'], ['allowed_classes' => false]);

            if (is_array($detail)) {
                $detail = $isUser
                    ? $this->withoutObserver($detail, $resourceId)
                    : $this->withoutClassroom($detail, $resourceId);
            }
            if (is_array($data)) {
                // Derslik kaydında data.lecturer_id ilk gözetmendir; sıradaki gözetmen varsa onun yerine geçer
                $replacement = $isUser && $row['owner_type'] === OwnerType::CLASSROOM->value
                    ? ($detail['observers'][0]['id'] ?? null)
                    : null;
                foreach ($data as $i => $entry) {
                    if (is_array($entry) && (int) ($entry[$dataKey] ?? 0) === $resourceId) {
                        $data[$i][$dataKey] = $replacement;
                    }
                }
            }

            $newData = is_array($data) ? serialize($data) : $row['data'];
            $newDetail = is_array($detail) ? serialize($detail) : $row['detail'];
            if ($newData !== $row['data'] || $newDetail !== $row['detail']) {
                $update->execute([$newData, $newDetail, (int) $row['id']]);
                $scheduleIds[] = (int) $row['schedule_id'];
            }
        }

        return array_values(array_unique($scheduleIds));
    }

    /** Gözetmeni hem kaydın kendi listesinden hem de salon atamalarından çıkarır. */
    private function withoutObserver(array $detail, int $userId): array
    {
        $keep = fn($observer) => (int) (is_array($observer) ? ($observer['id'] ?? 0) : $observer) !== $userId;

        if (is_array($detail['observers'] ?? null)) {
            $detail['observers'] = array_values(array_filter($detail['observers'], $keep));
        }
        foreach (is_array($detail['assignments'] ?? null) ? $detail['assignments'] : [] as $i => $assignment) {
            if (!is_array($assignment)) {
                continue;
            }
            if (is_array($assignment['observers'] ?? null)) {
                $assignment['observers'] = array_values(array_filter($assignment['observers'], $keep));
            }
            if ((int) ($assignment['observer_id'] ?? 0) === $userId) {
                $next = $assignment['observers'][0] ?? null;
                $assignment['observer_id'] = $next['id'] ?? null;
                $assignment['observer_name'] = $next['name'] ?? '';
            }
            $detail['assignments'][$i] = $assignment;
        }
        return $detail;
    }

    /** Dersliği salon atamalarından çıkarır; gözetmenler sınavda kalsın diye atamanın kendisi silinmez. */
    private function withoutClassroom(array $detail, int $classroomId): array
    {
        foreach (is_array($detail['assignments'] ?? null) ? $detail['assignments'] : [] as $i => $assignment) {
            if (is_array($assignment) && (int) ($assignment['classroom_id'] ?? 0) === $classroomId) {
                $detail['assignments'][$i]['classroom_id'] = null;
                $detail['assignments'][$i]['classroom_name'] = '';
            }
        }
        return $detail;
    }

    /**
     * Verilen dersleri, kendilerini içeren tüm program öğelerinden çıkarır: öğede başka ders kalmıyorsa öğe silinir,
     * kalıyorsa yalnızca dersin payı veriden çıkarılır. Program türü, dönem ve sahipten bağımsız çalışır; ders
     * silinirken kardeş arama ile bulunamayan kayıtları (dersin eski programı/yarıyılı, eski staj kayıtları) temizler.
     *
     * @param int[] $lessonIds
     * @param bool $dryRun true ise değişiklik yapılmaz, yalnızca etkilenecek öğeler döner
     * @return array{updated: int[], deleted: int[]} Güncellenen ve silinen öğe id'leri
     */
    public function purgeLessonReferences(array $lessonIds, bool $dryRun = false): array
    {
        $lessonIds = array_values(array_unique(array_filter(array_map('intval', $lessonIds))));
        $result = ['updated' => [], 'deleted' => []];
        if (empty($lessonIds)) {
            return $result;
        }

        // Ön eleme: serialize edilmiş veride ders id'si string ("12") ya da int (i:12;) olarak geçebilir
        $likes = [];
        $params = [];
        foreach ($lessonIds as $id) {
            $likes[] = 'data LIKE ?';
            $params[] = '%"lesson_id";s:' . strlen((string)$id) . ':"' . $id . '";%';
            $likes[] = 'data LIKE ?';
            $params[] = '%"lesson_id";i:' . $id . ';%';
        }
        $stmt = $this->db->prepare('SELECT id, data FROM schedule_items WHERE ' . implode(' OR ', $likes));
        $stmt->execute($params);

        $update = $this->db->prepare('UPDATE schedule_items SET data = ? WHERE id = ?');
        $delete = $this->db->prepare('DELETE FROM schedule_items WHERE id = ?');
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $data = @unserialize((string)$row['data']);
            if (!is_array($data)) {
                continue;
            }
            $kept = array_values(array_filter(
                $data,
                fn($d) => !is_array($d) || !in_array((int)($d['lesson_id'] ?? 0), $lessonIds, true)
            ));
            if (count($kept) === count($data)) {
                continue;
            }
            $id = (int)$row['id'];
            if (empty(array_filter($kept))) {
                $result['deleted'][] = $id;
                if (!$dryRun) {
                    $delete->execute([$id]);
                }
            } else {
                $result['updated'][] = $id;
                if (!$dryRun) {
                    $update->execute([serialize($kept), $id]);
                }
            }
        }

        return $result;
    }

    /**
     * Program öğelerinde geçen ama ders tablosunda bulunmayan (silinmiş) ders id'leri.
     *
     * @return int[]
     */
    public function findMissingLessonIds(): array
    {
        $existing = array_flip(array_map('intval', $this->db->query('SELECT id FROM lessons')->fetchAll(\PDO::FETCH_COLUMN)));
        $missing = [];
        $stmt = $this->db->query("SELECT data FROM schedule_items WHERE data LIKE '%lesson_id%'");
        while (($data = $stmt->fetchColumn()) !== false) {
            $slots = @unserialize((string)$data);
            if (!is_array($slots)) {
                continue;
            }
            foreach ($slots as $slot) {
                $id = is_array($slot) ? (int)($slot['lesson_id'] ?? 0) : 0;
                if ($id > 0 && !isset($existing[$id])) {
                    $missing[$id] = true;
                }
            }
        }
        $ids = array_keys($missing);
        sort($ids);
        return $ids;
    }

    /**
     * Belirli bir schedule'daki tüm group item'ları bulur
     * @param int $scheduleId
     * @param int $dayIndex
     * @param int $weekIndex
     * @return array
     * @throws Exception
     */
    public function findGroupItems(int $scheduleId, int $dayIndex, int $weekIndex): array
    {
        return $this->findBy([
            'schedule_id' => $scheduleId,
            'day_index' => $dayIndex,
            'week_index' => $weekIndex,
            'status' => 'group'
        ]);
    }

    /**
     * Schedule item'larını toplu siler (ORM kullanarak)
     * Model'in delete() metodunu kullanır - beforeDelete hook'ları çalışır
     * @param array $itemIds
     * @return int Silinen kayıt sayısı
     * @throws Exception
     */
    public function deleteBatch(array $itemIds): int
    {
        if (empty($itemIds)) {
            return 0;
        }

        $deleted = 0;
        foreach ($itemIds as $id) {
            $item = $this->find($id);
            if ($item) {
                $item->delete(); // Model'in delete() metodu - transaction içinde, beforeDelete çalışır
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Belirli bir schedule'a ait tüm item'ları siler (ORM kullanarak)
     * @param int $scheduleId
     * @return int Silinen kayıt sayısı
     * @throws Exception
     */
    public function deleteByScheduleId(int $scheduleId): int
    {
        $items = $this->findBy(['schedule_id' => $scheduleId]);

        $deleted = 0;
        foreach ($items as $item) {
            $item->delete();
            $deleted++;
        }

        return $deleted;
    }

    /**
     * Bir sınav türünün dönemdeki tüm kayıtlarını (sınavlar, görevler, tercihler) verilen gün kadar ileri alır.
     * bin/shift_makeup_exams.php tarafından kullanılır.
     *
     * @return int Güncellenen kayıt sayısı
     */
    public function shiftExamDays(ExamType $type, string $semester, string $academicYear, int $days): int
    {
        // Son günden başlanır ve her gün ayrı sorguyla taşınır: aynı saatte ertesi günün kaydı durduğu sürece benzersizlik
        // kısıtı güncellemeyi reddeder. Tek sorguda ORDER BY yeterli değildir; bazı MariaDB sürümleri alt sorgulu
        // UPDATE'te sırayı uygulamaz.
        $stmt = $this->db->prepare(
            'UPDATE schedule_items SET day_index = ?
              WHERE day_index = ?
                AND schedule_id IN (SELECT id FROM schedules WHERE type = ? AND semester = ? AND academic_year = ?)'
        );
        $count = 0;
        for ($day = 6; $day >= 0; $day--) {
            $stmt->execute([$day + $days, $day, $type->value, $semester, $academicYear]);
            $count += $stmt->rowCount();
        }

        return $count;
    }

    /**
     * Bir sınav türünün dönemdeki kayıtları: her sınav bir kez (program kaydı) ve hocaların kapattığı saatler.
     *
     * @return array<int, array{owner: string, owner_type: string, status: string, week_index: int, day_index: int, start_time: string, end_time: string, lesson: string|null}>
     */
    public function findExamDayOverview(ExamType $type, string $semester, string $academicYear): array
    {
        $stmt = $this->db->prepare(
            "SELECT s.owner_type, COALESCE(CONCAT(p.name, ' ', s.semester_no, '. yarıyıl'), CONCAT(u.name, ' ', u.last_name), '?') AS owner,
                    si.status, si.week_index, si.day_index, si.start_time, si.end_time, si.data
               FROM schedule_items si
               JOIN schedules s ON s.id = si.schedule_id
               LEFT JOIN programs p ON s.owner_type = 'program' AND p.id = s.owner_id
               LEFT JOIN users u ON s.owner_type = 'user' AND u.id = s.owner_id
              WHERE s.type = ? AND s.semester = ? AND s.academic_year = ?
                AND (s.owner_type = 'program' OR (s.owner_type = 'user' AND si.status = 'unavailable'))
              ORDER BY s.owner_type, si.week_index, si.day_index, si.start_time, owner"
        );
        $stmt->execute([$type->value, $semester, $academicYear]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $names = $this->db->query('SELECT id, name FROM lessons')->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map(function (array $row) use ($names) {
            $data = $row['data'] ? @unserialize($row['data'], ['allowed_classes' => false]) : [];
            unset($row['data']);
            $lessonIds = is_array($data) ? array_filter(array_column($data, 'lesson_id')) : [];

            return ['week_index' => (int) $row['week_index'], 'day_index' => (int) $row['day_index']] + $row
                + ['lesson' => $lessonIds ? implode(', ', array_map(fn($id) => $names[$id] ?? "#$id", $lessonIds)) : null];
        }, $rows);
    }
}
