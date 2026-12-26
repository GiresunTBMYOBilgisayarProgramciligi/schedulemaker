<?php

namespace App\Validators;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use App\Exceptions\ValidationException;

class NotificationPreferenceValidator extends BaseValidator
{
    public function validate(array $data): void
    {
        foreach (NotificationType::cases() as $type) {
            foreach (NotificationChannel::cases() as $channel) {
                if (!is_bool($data['preferences'][$type->value][$channel->value] ?? null)) {
                    throw new ValidationException('Bildirim tercihleri kaydedilemedi', ['preferences' => 'Tercihler eksik gönderildi. Sayfayı yenileyip tekrar deneyin.']);
                }
            }
        }
    }

    /**
     * @return array<string, array<string, bool>> [tür => [kanal => açık mı]]
     */
    public function getDTO(array $data): array
    {
        $this->validate($data);

        $preferences = [];
        foreach (NotificationType::cases() as $type) {
            foreach (NotificationChannel::cases() as $channel) {
                $preferences[$type->value][$channel->value] = $data['preferences'][$type->value][$channel->value];
            }
        }

        return $preferences;
    }
}
