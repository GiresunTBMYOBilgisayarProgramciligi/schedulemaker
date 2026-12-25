<?php

namespace App\Core;

use RuntimeException;

/**
 * Veritabanında saklanan gizli değerleri (ör. kullanıcıların yapay zekâ API anahtarları) AES-256-GCM ile şifreler.
 *
 * Şifreleme anahtarı uygulama anahtarından (AppSecret) türetilir; APP_KEY değişirse eski değerler çözülemez ve
 * kullanıcının yeniden girmesi gerekir. $context (ör. "ai_key:15") şifreli değeri sahibine bağlar: başka bir
 * kullanıcının satırına kopyalanan değer çözülmez.
 */
final class Encrypter
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    public static function encrypt(#[\SensitiveParameter] string $plain, string $context): string
    {
        if (!AppSecret::isPersistent()) {
            throw new RuntimeException('Uygulama anahtarı kalıcı değil; değer şifrelenmedi. App/storage klasörüne yazma izni verin veya .env dosyasında APP_KEY tanımlayın.');
        }

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $cipherText = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, $context, self::TAG_LENGTH);
        if ($cipherText === false) {
            throw new RuntimeException('Değer şifrelenemedi.');
        }

        return base64_encode($iv . $tag . $cipherText);
    }

    /**
     * @return string|null Değer bozuksa, başka bir bağlama aitse veya uygulama anahtarı değiştiyse null
     */
    public static function decrypt(string $encoded, string $context): ?string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= self::IV_LENGTH + self::TAG_LENGTH) {
            return null;
        }
        $plain = openssl_decrypt(
            substr($raw, self::IV_LENGTH + self::TAG_LENGTH),
            self::CIPHER,
            self::key(),
            OPENSSL_RAW_DATA,
            substr($raw, 0, self::IV_LENGTH),
            substr($raw, self::IV_LENGTH, self::TAG_LENGTH),
            $context
        );

        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'schedulemaker/encrypter/v1', AppSecret::get(), true);
    }
}
