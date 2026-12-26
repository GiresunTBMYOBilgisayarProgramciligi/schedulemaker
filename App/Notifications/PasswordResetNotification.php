<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\PasswordResetMailer;
use App\Models\User;

/**
 * Hesap için şifre sıfırlama istendi. Bağlantı yalnızca e-postayla gider; site içi ve telefon bildirimi uyarı niteliğindedir.
 */
class PasswordResetNotification extends Notification
{
    public function __construct(#[\SensitiveParameter] private readonly string $token)
    {
    }

    public function type(): NotificationType
    {
        return NotificationType::ACCOUNT_SECURITY;
    }

    public function title(): string
    {
        return 'Şifre sıfırlama istendi';
    }

    public function body(): string
    {
        return 'Sıfırlama bağlantısı e-postanıza gönderildi. Bu isteği siz yapmadıysanız bağlantıyı kullanmayın.';
    }

    public function url(): string
    {
        return '/admin/profile';
    }

    public function sendMail(User $user): bool
    {
        return (new PasswordResetMailer())->sendResetLink($user, $this->token);
    }
}
