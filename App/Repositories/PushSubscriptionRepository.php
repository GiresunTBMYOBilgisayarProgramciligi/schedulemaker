<?php

namespace App\Repositories;

use App\DTOs\PushSubscriptionDTO;
use PDO;

/**
 * Telefon/tarayıcı bildirim abonelikleri (push_subscriptions) ve gönderim kuyruğu (push_queue).
 */
class PushSubscriptionRepository extends BaseRepository
{
    private const LOCK_NAME = 'schedulemaker_push_queue';

    /**
     * Aboneliği kaydeder; aynı tarayıcı daha önce kayıtlıysa yeni kullanıcıya geçirir.
     */
    public function save(int $userId, PushSubscriptionDTO $dto): void
    {
        $this->db->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth)'
        )->execute([$userId, $dto->endpoint, $dto->endpointHash(), $dto->p256dh, $dto->auth]);
    }

    /**
     * Kullanıcının en yeni $keep aboneliği dışındakileri siler.
     */
    public function deleteOldest(int $userId, int $keep): void
    {
        $this->db->prepare(
            "DELETE FROM push_subscriptions WHERE user_id = ? AND id NOT IN (
                SELECT id FROM (SELECT id FROM push_subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT $keep) AS newest
             )"
        )->execute([$userId, $userId]);
    }

    public function deleteByEndpoint(int $userId, string $endpoint): void
    {
        $this->db->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?')->execute([$userId, hash('sha256', $endpoint)]);
    }

    public function delete(int $id): void
    {
        $this->db->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$id]);
    }

    /**
     * Bildirimi kullanıcının tüm cihazları için kuyruğa ekler.
     *
     * @return int Cihaz sayısı
     */
    public function enqueue(int $userId, string $payload): int
    {
        $stmt = $this->db->prepare('INSERT INTO push_queue (subscription_id, payload) SELECT id, ? FROM push_subscriptions WHERE user_id = ?');
        $stmt->execute([$payload, $userId]);

        return $stmt->rowCount();
    }

    /**
     * Kuyruğu aynı anda tek bir çalıştırma işlesin diye kilit alır; önceki çalıştırma sürüyorsa beklemeden false döner.
     */
    public function lockQueue(): bool
    {
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([self::LOCK_NAME]);

        return (int)$stmt->fetchColumn() === 1;
    }

    public function unlockQueue(): void
    {
        $this->db->prepare('DO RELEASE_LOCK(?)')->execute([self::LOCK_NAME]);
    }

    /**
     * Sıradaki kayıtlar; $afterId ile aynı çalıştırmada bir kayıt ikinci kez denenmez.
     *
     * @return array<int, array{id: int, subscription_id: int, payload: string, attempts: int, endpoint: string, p256dh: string, auth: string}>
     */
    public function pending(int $afterId, int $limit): array
    {
        $stmt = $this->db->prepare(
            "SELECT q.id, q.subscription_id, q.payload, q.attempts, s.endpoint, s.p256dh, s.auth
             FROM push_queue q JOIN push_subscriptions s ON s.id = q.subscription_id
             WHERE q.id > ? ORDER BY q.id LIMIT $limit"
        );
        $stmt->execute([$afterId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function removeFromQueue(int $id): void
    {
        $this->db->prepare('DELETE FROM push_queue WHERE id = ?')->execute([$id]);
    }

    public function increaseAttempts(int $id): void
    {
        $this->db->prepare('UPDATE push_queue SET attempts = attempts + 1 WHERE id = ?')->execute([$id]);
    }

    public function deleteExpiredFromQueue(int $hours): void
    {
        $this->db->prepare('DELETE FROM push_queue WHERE created_at < NOW() - INTERVAL ? HOUR')->execute([$hours]);
    }
}
