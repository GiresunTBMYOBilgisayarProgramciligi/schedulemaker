<?php

namespace App\Enums;

/**
 * Kullanıcının tercihini ayrı ayrı yapabildiği bildirim türleri.
 */
enum NotificationType: string
{
    case SCHEDULE_PUBLISHED = 'schedule_published';
    case SCHEDULE_CHANGED = 'schedule_changed';
    case NOTE_ADDED = 'note_added';
    case NOTE_ANSWERED = 'note_answered';
    case ACCOUNT_SECURITY = 'account_security';

    public function label(): string
    {
        return match ($this) {
            self::SCHEDULE_PUBLISHED => 'Program yayınlandığında',
            self::SCHEDULE_CHANGED => 'Programım değiştiğinde',
            self::NOTE_ADDED => 'Program notu eklendiğinde',
            self::NOTE_ANSWERED => 'Notum yanıtlandığında veya silindiğinde',
            self::ACCOUNT_SECURITY => 'Hesap güvenliği',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SCHEDULE_PUBLISHED => 'Kendi programınız, ders verdiğiniz veya kadrosunda olduğunuz birimlerin programları',
            self::SCHEDULE_CHANGED => 'Yayınlanmış programınızda yapılan ve size bildirilen değişiklikler',
            self::NOTE_ADDED => 'Programını düzenleyebildiğiniz hocaların notları ve sizin adınıza eklenen notlar',
            self::NOTE_ANSWERED => 'Düzenleyicinin ders ve sınav programı notlarınıza verdiği yanıtlar',
            self::ACCOUNT_SECURITY => 'Şifre sıfırlama istekleri; e-postası kapatılamaz',
        };
    }

    /**
     * Şifre sıfırlama bağlantısı yalnızca e-postayla gider; kapatılırsa kullanıcı hesabına giremez.
     */
    public function isRequired(NotificationChannel $channel): bool
    {
        return $this === self::ACCOUNT_SECURITY && $channel === NotificationChannel::MAIL;
    }
}
