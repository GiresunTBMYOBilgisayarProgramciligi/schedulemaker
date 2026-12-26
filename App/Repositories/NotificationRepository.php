<?php

namespace App\Repositories;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use PDO;

/**
 * Site içi bildirimler (notifications) ve kullanıcı tercihleri (notification_preferences).
 */
class NotificationRepository extends BaseRepository
{
    public function add(int $userId, NotificationType $type, string $title, string $body, string $url): int
    {
        $this->db->prepare('INSERT INTO notifications (user_id, type, title, body, url) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $type->value, $title, $body, $url]);

        return (int)$this->db->lastInsertId();
    }

    /**
     * @return array<int, array{id: int, title: string, body: string, url: string, read_at: ?string, created_at: string}> En yeni önce
     */
    public function latest(int $userId, int $limit): array
    {
        $stmt = $this->db->prepare('SELECT id, title, body, url, read_at, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ' . $limit);
        $stmt->execute([$userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function unreadCount(int $userId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
        $stmt->execute([$userId]);

        return (int)$stmt->fetchColumn();
    }

    /**
     * @return string|null Bildirimin adresi; kullanıcıya ait değilse null
     */
    public function findUrl(int $userId, int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT url FROM notifications WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);

        return $stmt->fetchColumn() ?: null;
    }

    /**
     * @param int|null $id Verilmezse kullanıcının tüm bildirimleri
     */
    public function markRead(int $userId, ?int $id = null): void
    {
        $sql = 'UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL' . ($id !== null ? ' AND id = ?' : '');
        $this->db->prepare($sql)->execute($id !== null ? [$userId, $id] : [$userId]);
    }

    public function deleteOlderThan(int $days): int
    {
        $stmt = $this->db->prepare('DELETE FROM notifications WHERE created_at < NOW() - INTERVAL ? DAY');
        $stmt->execute([$days]);

        return $stmt->rowCount();
    }

    /**
     * Kullanıcının kaydettiği tercihler; kaydı olmayan tür için satır dönmez (tümü açık sayılır).
     *
     * @return array<string, array<string, bool>> [tür => [kanal => açık mı]]
     */
    public function preferences(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT type, mail, in_app, push FROM notification_preferences WHERE user_id = ?');
        $stmt->execute([$userId]);

        $preferences = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (NotificationChannel::cases() as $channel) {
                $preferences[$row['type']][$channel->value] = (bool)$row[$channel->value];
            }
        }

        return $preferences;
    }

    public function savePreference(int $userId, NotificationType $type, bool $mail, bool $inApp, bool $push): void
    {
        $this->db->prepare(
            'INSERT INTO notification_preferences (user_id, type, mail, in_app, push) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE mail = VALUES(mail), in_app = VALUES(in_app), push = VALUES(push)'
        )->execute([$userId, $type->value, (int)$mail, (int)$inApp, (int)$push]);
    }
}
