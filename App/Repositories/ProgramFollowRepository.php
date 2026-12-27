<?php

namespace App\Repositories;

use App\DTOs\ProgramFollowDTO;
use App\DTOs\PushSubscriptionDTO;
use PDO;

/**
 * Giriş yapmamış öğrencilerin sınıf takipleri (push_follows) ve takip edilen programların en son bildirilen hâli (followed_schedule_states).
 */
class ProgramFollowRepository extends BaseRepository
{
    /**
     * Aboneliği (yoksa sahipsiz olarak) kaydeder; tarayıcı bir kullanıcıya kayıtlıysa sahibi değişmez.
     *
     * @return int Abonelik kimliği
     */
    public function saveSubscription(PushSubscriptionDTO $dto): int
    {
        $this->db->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth) VALUES (NULL, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE endpoint_hash = VALUES(endpoint_hash)'
        )->execute([$dto->endpoint, $dto->endpointHash(), $dto->p256dh, $dto->auth]);
        $stmt = $this->db->prepare('SELECT id FROM push_subscriptions WHERE endpoint_hash = ?');
        $stmt->execute([$dto->endpointHash()]);

        return (int)$stmt->fetchColumn();
    }

    public function follow(int $subscriptionId, ProgramFollowDTO $dto, string $academicYear): void
    {
        $this->db->prepare(
            'INSERT INTO push_follows (subscription_id, program_id, class_no, academic_year) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE academic_year = VALUES(academic_year), created_at = CURRENT_TIMESTAMP'
        )->execute([$subscriptionId, $dto->programId, $dto->classNo, $academicYear]);
    }

    /**
     * Cihazın en yeni $keep takibi dışındakileri siler.
     */
    public function deleteOldest(int $subscriptionId, int $keep): void
    {
        $this->db->prepare(
            "DELETE f FROM push_follows f JOIN (
                SELECT program_id, class_no FROM push_follows WHERE subscription_id = ? ORDER BY created_at DESC, program_id DESC, class_no DESC LIMIT 100 OFFSET $keep
             ) AS oldest ON oldest.program_id = f.program_id AND oldest.class_no = f.class_no WHERE f.subscription_id = ?"
        )->execute([$subscriptionId, $subscriptionId]);
    }

    public function unfollow(string $endpoint, ProgramFollowDTO $dto): void
    {
        $this->db->prepare(
            'DELETE f FROM push_follows f JOIN push_subscriptions s ON s.id = f.subscription_id WHERE s.endpoint_hash = ? AND f.program_id = ? AND f.class_no = ?'
        )->execute([hash('sha256', $endpoint), $dto->programId, $dto->classNo]);
        $this->db->prepare(
            'DELETE s FROM push_subscriptions s WHERE s.endpoint_hash = ? AND s.user_id IS NULL AND NOT EXISTS (SELECT 1 FROM push_follows f WHERE f.subscription_id = s.id)'
        )->execute([hash('sha256', $endpoint)]);
    }

    /**
     * Süresi dolan takipleri ve hiçbir şeyi takip etmeyen sahipsiz cihazları siler.
     */
    public function deleteExpired(int $days): void
    {
        $this->db->prepare('DELETE FROM push_follows WHERE created_at < NOW() - INTERVAL ? DAY')->execute([$days]);
        $this->db->exec('DELETE s FROM push_subscriptions s WHERE s.user_id IS NULL AND NOT EXISTS (SELECT 1 FROM push_follows f WHERE f.subscription_id = s.id)');
    }

    /**
     * Bildirimi sınıfı takip eden tüm cihazlar için kuyruğa ekler.
     *
     * @return int Cihaz sayısı
     */
    public function enqueue(int $programId, int $classNo, string $academicYear, string $payload): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO push_queue (subscription_id, payload) SELECT subscription_id, ? FROM push_follows WHERE program_id = ? AND class_no = ? AND academic_year = ?'
        );
        $stmt->execute([$payload, $programId, $classNo, $academicYear]);

        return $stmt->rowCount();
    }

    /**
     * Yayında olan ve takip edilen programlar, en son bildirilen hâlleriyle.
     *
     * @return array<int, array{id: int, sent_state: ?string, pending_hash: ?string, changed_at: ?string}>
     */
    public function followedSchedules(): array
    {
        return $this->db->query(
            "SELECT s.id, st.sent_state, st.pending_hash, st.changed_at
             FROM schedules s LEFT JOIN followed_schedule_states st ON st.schedule_id = s.id
             WHERE s.owner_type = 'program' AND s.is_published = 1 AND EXISTS (
                SELECT 1 FROM push_follows f WHERE f.program_id = s.owner_id AND f.academic_year = s.academic_year AND f.class_no = CEIL(s.semester_no / 2)
             )"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param int[] $scheduleIds
     * @return array<int, array<int, array{day_index: int, week_index: int, start_time: string, end_time: string, data: ?string, detail: ?string}>> [program => öğeler]
     */
    public function items(array $scheduleIds): array
    {
        $items = [];
        $marks = implode(',', array_fill(0, count($scheduleIds), '?'));
        $stmt = $this->db->prepare("SELECT schedule_id, day_index, week_index, start_time, end_time, data, detail FROM schedule_items WHERE schedule_id IN ($marks) ORDER BY week_index, day_index, start_time");
        $stmt->execute($scheduleIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[(int)$row['schedule_id']][] = $row;
        }

        return $items;
    }

    /**
     * @param int[] $lessonIds
     * @return array<int, string>
     */
    public function lessonNames(array $lessonIds): array
    {
        if (!$lessonIds) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($lessonIds), '?'));
        $stmt = $this->db->prepare("SELECT id, name FROM lessons WHERE id IN ($marks)");
        $stmt->execute(array_values($lessonIds));

        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function saveState(int $scheduleId, string $sentState, ?string $pendingHash = null, ?string $changedAt = null): void
    {
        $this->db->prepare(
            'INSERT INTO followed_schedule_states (schedule_id, sent_state, pending_hash, changed_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE sent_state = VALUES(sent_state), pending_hash = VALUES(pending_hash), changed_at = VALUES(changed_at)'
        )->execute([$scheduleId, $sentState, $pendingHash, $changedAt]);
    }

    public function deleteState(int $scheduleId): void
    {
        $this->db->prepare('DELETE FROM followed_schedule_states WHERE schedule_id = ?')->execute([$scheduleId]);
    }

    /**
     * Yayından kaldırılan veya artık takip edilmeyen programların kayıtlarını siler.
     *
     * @param int[] $followedIds
     */
    public function deleteOtherStates(array $followedIds): void
    {
        $marks = implode(',', array_fill(0, count($followedIds), '?'));
        $this->db->prepare('DELETE FROM followed_schedule_states' . ($followedIds ? " WHERE schedule_id NOT IN ($marks)" : ''))->execute($followedIds);
    }
}
