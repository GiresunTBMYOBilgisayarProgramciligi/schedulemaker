<?php

namespace App\DTOs;

/**
 * Tarayıcının push servisinden aldığı abonelik: gönderim adresi ve şifreleme anahtarları.
 */
readonly class PushSubscriptionDTO
{
    public function __construct(
        public string $endpoint,
        public string $p256dh,
        public string $auth
    ) {
    }

    public function endpointHash(): string
    {
        return hash('sha256', $this->endpoint);
    }
}
