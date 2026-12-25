<?php

namespace App\DTOs;

use App\Enums\AiProviderType;

/**
 * Kullanıcının yapay zekâ servisi, modeli ve (girdiyse) yeni API anahtarı.
 */
readonly class AiSettingDTO
{
    public function __construct(
        public AiProviderType $provider,
        #[\SensitiveParameter] public ?string $apiKey = null,
        public ?string $model = null,
        public bool $consent = false
    ) {
    }
}
