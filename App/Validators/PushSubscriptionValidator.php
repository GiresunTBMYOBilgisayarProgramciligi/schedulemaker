<?php

namespace App\Validators;

use App\DTOs\PushSubscriptionDTO;
use App\Exceptions\ValidationException;

class PushSubscriptionValidator extends BaseValidator
{
    /**
     * Sunucu bu adreslere istek gönderdiği için yalnızca tarayıcıların bilinen push servisleri kabul edilir
     * (Chrome/Edge/Opera/Samsung, Firefox, Safari, Windows). Aksi halde iç ağdaki adreslere istek yaptırılabilirdi.
     */
    private const ALLOWED_HOSTS = ['fcm.googleapis.com', 'jmt17.google.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'];

    public function validate(array $data): void
    {
        $keys = is_array($data['keys'] ?? null) ? $data['keys'] : [];
        // Açık anahtar sıkıştırılmamış P-256 noktasıdır: 0x04 ile başlayan 65 bayt
        $publicKey = $this->decode($keys['p256dh'] ?? null);

        if (!$this->isPushServiceUrl($data['endpoint'] ?? null)) {
            throw new ValidationException('Bildirimler açılamadı', ['endpoint' => 'Tarayıcınızın bildirim servisi desteklenmiyor.']);
        }
        if ($publicKey === null || strlen($publicKey) !== 65 || $publicKey[0] !== "\x04" || strlen($this->decode($keys['auth'] ?? null) ?? '') !== 16) {
            throw new ValidationException('Bildirimler açılamadı', ['keys' => 'Tarayıcının gönderdiği anahtarlar geçersiz.']);
        }
    }

    public function getDTO(array $data): PushSubscriptionDTO
    {
        $this->validate($data);

        return new PushSubscriptionDTO($data['endpoint'], $data['keys']['p256dh'], $data['keys']['auth']);
    }

    private function isPushServiceUrl(mixed $url): bool
    {
        // Kullanıcı adı, port ve ters bölü kabul edilmez; sunucu adı farklı yorumlanamaz
        if (!is_string($url) || strlen($url) > 2000 || !preg_match('~^https://([a-z0-9.-]+)/[\x21-\x7E]*$~D', $url, $match)) {
            return false;
        }
        foreach (self::ALLOWED_HOSTS as $host) {
            if ($match[1] === $host || str_ends_with($match[1], '.' . $host)) {
                return true;
            }
        }

        return false;
    }

    private function decode(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,100}={0,2}$/D', $value)) {
            return null;
        }

        return base64_decode(strtr($value, '-_', '+/')) ?: null;
    }
}
