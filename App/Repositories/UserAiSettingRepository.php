<?php

namespace App\Repositories;

use App\Enums\AiProviderType;
use PDO;

/**
 * Kullanıcıların yapay zekâ servisi ayarları (user_ai_settings). API anahtarı burada yalnızca şifreli hâliyle bulunur.
 */
class UserAiSettingRepository extends BaseRepository
{
    private const WINDOW_SECONDS = 60;

    /**
     * @return array{provider: AiProviderType, model: string, api_key_encrypted: string, key_last4: string}|null
     */
    public function findByUser(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT provider, model, api_key_encrypted, key_last4 FROM user_ai_settings WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $provider = $row ? AiProviderType::tryFrom($row['provider']) : null;

        return $provider ? ['provider' => $provider] + $row : null;
    }

    public function save(int $userId, AiProviderType $provider, string $model, string $encryptedKey, string $last4): void
    {
        $this->db->prepare(
            'INSERT INTO user_ai_settings (user_id, provider, model, api_key_encrypted, key_last4) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE provider = VALUES(provider), model = VALUES(model),
                 api_key_encrypted = VALUES(api_key_encrypted), key_last4 = VALUES(key_last4)'
        )->execute([$userId, $provider->value, $model, $encryptedKey, $last4]);
    }

    public function deleteByUser(int $userId): void
    {
        $this->db->prepare('DELETE FROM user_ai_settings WHERE user_id = ?')->execute([$userId]);
    }

    /**
     * Dakikalık soru sayacını artırır. Kontrol ve artırma tek sorgudadır; eşzamanlı istekler sınırı aşamaz.
     *
     * @return bool Sınır aşıldıysa false
     */
    public function consumeQuota(int $userId, int $maxPerMinute): bool
    {
        $expired = 'window_started_at IS NULL OR window_started_at <= NOW() - INTERVAL ' . self::WINDOW_SECONDS . ' SECOND';
        // MariaDB atamaları soldan sağa yapar: sayaç, pencere başlangıcı değişmeden önce hesaplanmalı
        $stmt = $this->db->prepare(
            "UPDATE user_ai_settings
             SET window_count = IF($expired, 1, window_count + 1),
                 window_started_at = IF($expired, NOW(), window_started_at)
             WHERE user_id = ? AND ($expired OR window_count < ?)"
        );
        $stmt->execute([$userId, $maxPerMinute]);

        return $stmt->rowCount() > 0;
    }
}
