<?php

namespace App\Enums;

/**
 * Bildirimin ulaştırıldığı yol. Değerler notification_preferences tablosundaki sütun adlarıdır.
 */
enum NotificationChannel: string
{
    case MAIL = 'mail';
    case IN_APP = 'in_app';
    case PUSH = 'push';

    public function label(): string
    {
        return match ($this) {
            self::MAIL => 'E-posta',
            self::IN_APP => 'Site içi',
            self::PUSH => 'Telefon / tarayıcı',
        };
    }
}
