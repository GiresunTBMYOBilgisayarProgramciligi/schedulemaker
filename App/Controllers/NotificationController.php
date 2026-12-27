<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Exceptions\AuthorizationException;
use App\Exceptions\ValidationException;
use App\Middlewares\AuthMiddleware;
use App\Models\User;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ProgramFollowService;
use App\Services\Notification\PushService;
use App\Validators\NotificationPreferenceValidator;
use App\Validators\ProgramFollowValidator;
use App\Validators\PushSubscriptionValidator;

/**
 * Bildirim uçları. Sınıf takibi (follow, unfollow) girişsiz açıktır; diğerlerinde her kullanıcı yalnızca kendi bildirimlerine, tercihlerine ve cihazlarına erişir; istekten kullanıcı kimliği alınmaz.
 */
class NotificationController extends Controller
{
    private const MENU_LIMIT = 8;

    private NotificationService $service;

    public function __construct()
    {
        $this->service = new NotificationService();
    }

    /**
     * Menü çubuğundaki zilin içeriği
     */
    public function latest(): array
    {
        $user = $this->currentUser();

        return [
            'status' => 'success',
            'unread' => $this->service->unreadCount($user),
            'notifications' => array_map(fn(array $n) => [
                'id'         => $n['id'],
                'title'      => $n['title'],
                'body'       => $n['body'],
                'read'       => $n['read_at'] !== null,
                'created_at' => date('d.m.Y H:i', strtotime($n['created_at'])),
            ], $this->service->latest($user, self::MENU_LIMIT)),
        ];
    }

    public function markAllRead(): array
    {
        $this->service->markAllRead($this->currentUser());

        return ['status' => 'success'];
    }

    public function savePreferences(array $requestData): array
    {
        $user = $this->currentUser();
        $this->service->savePreferences($user, (new NotificationPreferenceValidator())->getDTO($requestData));

        return ['status' => 'success', 'msg' => 'Bildirim tercihleriniz kaydedildi.'];
    }

    public function subscribe(array $requestData): array
    {
        $user = $this->currentUser();
        (new PushService())->subscribe($user, (new PushSubscriptionValidator())->getDTO($requestData));

        return ['status' => 'success', 'msg' => 'Bu cihazda bildirimler açıldı.'];
    }

    public function unsubscribe(array $requestData): array
    {
        $user = $this->currentUser();
        if (!is_string($requestData['endpoint'] ?? null)) {
            throw new ValidationException('Bildirimler kapatılamadı', ['endpoint' => 'Cihaz bilgisi eksik.']);
        }
        (new PushService())->unsubscribe($user, $requestData['endpoint']);

        return ['status' => 'success', 'msg' => 'Bu cihazda bildirimler kapatıldı.'];
    }

    /**
     * Girişsiz: cihaz, sınıfın program bildirimlerini almaya başlar
     */
    public function follow(array $requestData): array
    {
        $subscription = is_array($requestData['subscription'] ?? null) ? $requestData['subscription'] : [];
        (new ProgramFollowService())->follow((new PushSubscriptionValidator())->getDTO($subscription), (new ProgramFollowValidator())->getDTO($requestData));

        return ['status' => 'success', 'msg' => 'Bu sınıfın program bildirimleri açıldı.'];
    }

    /**
     * Girişsiz: cihazı yalnızca o tarayıcının bildiği bildirim adresi tanıtır
     */
    public function unfollow(array $requestData): array
    {
        if (!is_string($requestData['endpoint'] ?? null)) {
            throw new ValidationException('Bildirimler kapatılamadı', ['endpoint' => 'Cihaz bilgisi eksik.']);
        }
        (new ProgramFollowService())->unfollow($requestData['endpoint'], (new ProgramFollowValidator())->getDTO($requestData));

        return ['status' => 'success', 'msg' => 'Bu sınıfın program bildirimleri kapatıldı.'];
    }

    private function currentUser(): User
    {
        return AuthMiddleware::user() ?? throw new AuthorizationException('Oturum açmanız gerekmektedir.');
    }
}
