<?php

namespace App\Services\Notification;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use App\Models\User;
use App\Notifications\Notification;
use App\Repositories\NotificationRepository;
use App\Services\BaseService;
use Throwable;

/**
 * Bildirimleri kullanıcının tercih ettiği yollarla ulaştırır: e-posta kuyruğu, site içi bildirim, telefon/tarayıcı kuyruğu.
 */
class NotificationService extends BaseService
{
    protected string $logChannel = 'notification';

    /** Bildirim sayfasında gösterilen en fazla kayıt */
    public const PAGE_LIMIT = 100;
    public const RETENTION_DAYS = 90;

    private NotificationRepository $repository;
    private PushService $push;

    public function __construct()
    {
        parent::__construct();
        $this->repository = new NotificationRepository();
        $this->push = new PushService();
    }

    /**
     * Bir yoldaki hata diğerlerini ve bildirimi doğuran işlemi (not kaydı, yayınlama) durdurmaz.
     *
     * @return bool En az bir yolla iletildiyse true
     */
    public function notify(User $user, Notification $notification): bool
    {
        $preferences = $this->preferences($user)[$notification->type()->value];
        $delivered = false;
        $url = $notification->url();

        // Site içi kayıt önce oluşur: telefondaki bildirime tıklanınca bu kayıt okundu işaretlenir
        foreach ([NotificationChannel::IN_APP, NotificationChannel::PUSH, NotificationChannel::MAIL] as $channel) {
            if (!$preferences[$channel->value]) {
                continue;
            }
            try {
                switch ($channel) {
                    case NotificationChannel::IN_APP:
                        $id = $this->repository->add($user->id, $notification->type(), $notification->title(), $notification->body(), $url);
                        $url = '/admin/opennotification/' . $id;
                        $delivered = true;
                        break;
                    case NotificationChannel::PUSH:
                        $delivered = $this->push->enqueue($user, $notification->title(), $notification->body(), $url) || $delivered;
                        break;
                    case NotificationChannel::MAIL:
                        $delivered = (!empty($user->mail) && $notification->sendMail($user)) || $delivered;
                        break;
                }
            } catch (Throwable $e) {
                $this->logger->error("Bildirim gönderilemedi ({$channel->label()}): {$e->getMessage()}", $this->logContext([
                    'user_id'      => $user->id,
                    'notification' => $notification::class,
                    'exception'    => $e,
                ]));
            }
        }

        return $delivered;
    }

    /**
     * Kullanıcının tüm tercihleri; kaydedilmemiş türlerde her yol açıktır.
     *
     * @return array<string, array<string, bool>> [tür => [kanal => açık mı]]
     */
    public function preferences(User $user): array
    {
        $saved = $this->repository->preferences($user->id);
        $preferences = [];
        foreach (NotificationType::cases() as $type) {
            foreach (NotificationChannel::cases() as $channel) {
                $preferences[$type->value][$channel->value] = $type->isRequired($channel) || ($saved[$type->value][$channel->value] ?? true);
            }
        }

        return $preferences;
    }

    /**
     * @param array<string, array<string, bool>> $preferences
     */
    public function savePreferences(User $user, array $preferences): void
    {
        $this->transaction(function () use ($user, $preferences) {
            foreach (NotificationType::cases() as $type) {
                $row = $preferences[$type->value];
                $this->repository->savePreference(
                    $user->id,
                    $type,
                    $row[NotificationChannel::MAIL->value] || $type->isRequired(NotificationChannel::MAIL),
                    $row[NotificationChannel::IN_APP->value],
                    $row[NotificationChannel::PUSH->value]
                );
            }
        });
        $this->logger->info('Bildirim tercihleri kaydedildi', $this->logContext(['user_id' => $user->id]));
    }

    /**
     * @return array<int, array{id: int, title: string, body: string, url: string, read_at: ?string, created_at: string}>
     */
    public function latest(User $user, int $limit = self::PAGE_LIMIT): array
    {
        return $this->repository->latest($user->id, $limit);
    }

    public function unreadCount(User $user): int
    {
        return $this->repository->unreadCount($user->id);
    }

    public function markAllRead(User $user): void
    {
        $this->repository->markRead($user->id);
    }

    /**
     * Bildirimi okundu işaretler ve gidilecek adresi döndürür; kayıt silinmişse veya başkasınınsa bildirimler sayfası.
     */
    public function open(User $user, int $id): string
    {
        $url = $this->repository->findUrl($user->id, $id);
        if ($url === null) {
            return '/admin/notifications';
        }
        $this->repository->markRead($user->id, $id);

        return $url;
    }

    public function deleteOld(): int
    {
        return $this->repository->deleteOlderThan(self::RETENTION_DAYS);
    }
}
