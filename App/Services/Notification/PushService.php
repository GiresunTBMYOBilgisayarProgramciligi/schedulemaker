<?php

namespace App\Services\Notification;

use App\DTOs\PushSubscriptionDTO;
use App\Models\User;
use App\Repositories\PushSubscriptionRepository;
use App\Services\BaseService;
use GuzzleHttp\Client;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Psr\Log\NullLogger;
use Throwable;
use function App\Helpers\appUrl;
use function App\Helpers\getSettingValue;

/**
 * Telefon/tarayıcı bildirimleri (Web Push). Bildirimler kuyruğa yazılır, bin/queue_runner.php dakikada bir gönderir.
 */
class PushService extends BaseService
{
    protected string $logChannel = 'notification';

    private const MAX_DEVICES = 10;
    private const MAX_ATTEMPTS = 3;
    /** Gönderilemeyen veya cihazı kapalı olan bildirimin geçerlilik süresi */
    private const LIFETIME_HOURS = 24;
    private const BATCH_SIZE = 50;
    /** Dakikada bir çalışan cron'un sonraki çalıştırmasına sarkmasın */
    private const TIME_LIMIT_SECONDS = 45;

    private PushSubscriptionRepository $repository;

    /**
     * @param ClientInterface|null $client Testlerde sahte push servisi için
     */
    public function __construct(private ?ClientInterface $client = null)
    {
        parent::__construct();
        $this->repository = new PushSubscriptionRepository();
    }

    /**
     * Tarayıcının abone olurken kullandığı açık anahtar; anahtar oluşturulamıyorsa null.
     */
    public function publicKey(): ?string
    {
        try {
            return VapidKeys::get()['publicKey'];
        } catch (Throwable $e) {
            $this->logger->error($e->getMessage(), $this->logContext(['exception' => $e]));
            return null;
        }
    }

    public function subscribe(User $user, PushSubscriptionDTO $dto): void
    {
        $this->repository->save($user->id, $dto);
        $this->repository->deleteOldest($user->id, self::MAX_DEVICES);
    }

    public function unsubscribe(User $user, string $endpoint): void
    {
        $this->repository->deleteByEndpoint($user->id, $endpoint);
    }

    /**
     * @return bool Kullanıcının bildirimleri açtığı en az bir cihaz varsa true
     */
    public function enqueue(User $user, string $title, string $body, string $url): bool
    {
        // tag: aynı bildirim yanlışlıkla iki kez gönderilirse cihazda tek görünür
        $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $url, 'tag' => bin2hex(random_bytes(8))], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->repository->enqueue($user->id, $payload) > 0;
    }

    /**
     * Kuyruktaki bildirimleri gönderir. Artık geçerli olmayan abonelikler silinir, geçici hatalar sonraki çalıştırmada yeniden denenir.
     *
     * @return array{sent: int, failed: int}
     */
    public function processQueue(): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        if (!$this->repository->lockQueue()) {
            return $result;
        }

        try {
            $this->repository->deleteExpiredFromQueue(self::LIFETIME_HOURS);
            $deadline = time() + self::TIME_LIMIT_SECONDS;
            $webPush = null;
            $lastId = 0;
            while (time() < $deadline && ($items = $this->repository->pending($lastId, self::BATCH_SIZE))) {
                $webPush ??= $this->webPush();
                foreach ($items as $item) {
                    if (time() >= $deadline) {
                        break;
                    }
                    $lastId = (int)$item['id'];
                    $result[$this->send($webPush, $item) ? 'sent' : 'failed']++;
                }
            }
        } finally {
            $this->repository->unlockQueue();
        }

        return $result;
    }

    private function send(WebPush $webPush, array $item): bool
    {
        try {
            $report = $webPush->sendOneNotification(new Subscription($item['endpoint'], $item['p256dh'], $item['auth'], 'aes128gcm'), $item['payload']);
            if ($report->isSuccess()) {
                $this->repository->removeFromQueue((int)$item['id']);
                return true;
            }
            // 404/410: kullanıcı izni kaldırmış veya tarayıcı aboneliği yenilemiş (kuyruktaki kayıtları da silinir)
            if ($report->isSubscriptionExpired()) {
                $this->repository->delete((int)$item['subscription_id']);
                return false;
            }
            $reason = $report->getReason();
        } catch (Throwable $e) {
            $reason = $e->getMessage();
        }

        if ((int)$item['attempts'] + 1 >= self::MAX_ATTEMPTS) {
            $this->repository->removeFromQueue((int)$item['id']);
        } else {
            $this->repository->increaseAttempts((int)$item['id']);
        }
        $this->logger->warning("Telefon/tarayıcı bildirimi gönderilemedi: $reason", $this->logContext([
            'subscription_id' => $item['subscription_id'],
            'push_service'    => parse_url($item['endpoint'], PHP_URL_HOST),
            'attempt'         => (int)$item['attempts'] + 1,
        ]));

        return false;
    }

    private function webPush(): WebPush
    {
        // Push servisleri sorun olursa ulaşmak için https veya mailto adresi ister
        $url = appUrl();
        $subject = str_starts_with($url, 'https://') ? $url : 'mailto:' . getSettingValue('mail_from', 'mail', 'noreply@localhost');

        return new WebPush(
            ['VAPID' => ['subject' => $subject] + VapidKeys::get()],
            // Öncelik belirtilmezse Android, ekranı kapalı telefona bildirimi geç teslim edebilir
            ['TTL' => self::LIFETIME_HOURS * 3600, 'urgency' => 'high'],
            $this->client ?? new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]),
            // Kütüphane, isteğe bağlı GMP/BCMath eklentisi yoksa her çalıştırmada uyarı üretir
            logger: new NullLogger()
        );
    }
}
