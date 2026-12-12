<?php

namespace App\Repositories;

use App\Core\Database;
use PDO;

class PasswordResetRepository
{
    protected PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * E-postaya ait eski token'ı siler.
     */
    public function deleteByEmail(string $email): void
    {
        $stmt = $this->db->prepare("DELETE FROM password_resets WHERE email = ?");
        $stmt->execute([$email]);
    }

    /**
     * E-postaya ait süresi dolmuş token'ları siler; geçerli olanlara dokunmaz.
     */
    public function deleteExpiredByEmail(string $email): void
    {
        $stmt = $this->db->prepare(
            "DELETE FROM password_resets WHERE email = ? AND COALESCE(expires_at, created_at + INTERVAL 1 HOUR) < NOW()"
        );
        $stmt->execute([$email]);
    }

    /**
     * Yeni bir şifre token'ı oluşturur.
     *
     * @param int $ttlMinutes Bağlantının geçerlilik süresi (dakika): şifre sıfırlama 60, yeni hesap kurulumu daha uzun
     */
    public function createToken(string $email, string $token, int $ttlMinutes = 60): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO password_resets (email, token, created_at, expires_at) VALUES (?, ?, NOW(), NOW() + INTERVAL ? MINUTE)"
        );
        $stmt->execute([$email, $token, max(1, $ttlMinutes)]);
    }

    /**
     * Verilen e-posta ve token'ın geçerli (süresi dolmamış) olup olmadığını kontrol eder.
     */
    public function findValidToken(string $email, string $token): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM password_resets WHERE email = ? AND token = ? AND COALESCE(expires_at, created_at + INTERVAL 1 HOUR) >= NOW()");
        $stmt->execute([$email, $token]);
        $record = $stmt->fetch();
        return $record ?: null;
    }
}
