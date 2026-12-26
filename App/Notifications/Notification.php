<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\User;

/**
 * Kullanıcıya gönderilecek bir bildirim. Hangi yollarla (e-posta, site içi, telefon/tarayıcı) ulaşacağına
 * kullanıcının tercihlerine göre NotificationService karar verir.
 *
 * Başlık ve metin düz metindir; telefonun kilit ekranında görünebileceği için gizli bilgi (bağlantı, not metni) içermez.
 */
abstract class Notification
{
    abstract public function type(): NotificationType;

    abstract public function title(): string;

    abstract public function body(): string;

    /**
     * Bildirime tıklanınca açılacak sayfa: "/" ile başlayan site içi adres.
     */
    abstract public function url(): string;

    /**
     * Bildirimin e-postasını kuyruğa ekler.
     *
     * @return bool E-posta kuyruğa eklendiyse true
     */
    abstract public function sendMail(User $user): bool;
}
