<?php

namespace App\Validators;

use App\DTOs\AiSettingDTO;
use App\Enums\AiProviderType;
use App\Exceptions\ValidationException;

class AiSettingValidator extends BaseValidator
{
    public function validate(array $data): void
    {
        $errors = [];
        if (!is_string($data['provider'] ?? null) || AiProviderType::tryFrom($data['provider']) === null) {
            $errors['provider'] = 'Geçerli bir yapay zekâ servisi seçiniz.';
        }

        // Anahtar HTTP başlığında gönderilir: yalnızca görünür ASCII karakterler kabul edilir
        $apiKey = $data['api_key'] ?? '';
        if (!is_string($apiKey) || (trim($apiKey) !== '' && !preg_match('/^[\x21-\x7E]{16,512}$/D', trim($apiKey)))) {
            $errors['api_key'] = 'API anahtarı geçerli görünmüyor.';
        }

        $model = $data['model'] ?? '';
        if (!is_string($model) || ($model !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $model))) {
            $errors['model'] = 'Geçerli bir model seçiniz.';
        }

        if ($errors) {
            throw new ValidationException('Asistan ayarları kaydedilemedi', $errors);
        }
    }

    public function getDTO(array $data): AiSettingDTO
    {
        $this->validate($data);

        return new AiSettingDTO(
            provider: AiProviderType::from($data['provider']),
            apiKey: trim($data['api_key'] ?? '') ?: null,
            model: ($data['model'] ?? '') ?: null,
            consent: filter_var($data['consent'] ?? false, FILTER_VALIDATE_BOOLEAN)
        );
    }
}
