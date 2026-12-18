<?php

namespace App\Repositories;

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
}
