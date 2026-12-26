<?php

namespace App\Services\Assistant;

use App\Core\AppSecret;
use App\Core\ClientRequest;
use App\Core\Encrypter;
use App\DTOs\AiSettingDTO;
use App\Enums\AiProviderType;
use App\Exceptions\AiAssistantException;
use App\Exceptions\ValidationException;
use App\Models\User;
use App\Repositories\UserAiSettingRepository;
use App\Repositories\UserConsentRepository;
use App\Services\BaseService;
use Closure;

/**
 * Kullanıcının kendi yapay zekâ servisi, modeli ve API anahtarı.
 */
class AiSettingService extends BaseService
{
    private const CONSENT_TYPE = 'ai_assistant';
    /** Panel veya profildeki bilgilendirme metni değişirse artırılır; kullanıcı yeniden onaylar */
    private const CONSENT_VERSION = 'v1.0';

    public const MAX_MODEL_REQUESTS_PER_MINUTE = 10;
    private const SESSION_KEY = 'ai_model_requests';

    private UserAiSettingRepository $repository;
    private UserConsentRepository $consents;

    /**
     * @param (Closure(AiProviderType, string): AiProvider)|null $providerFactory Testlerde sahte servis için
     */
    public function __construct(private ?Closure $providerFactory = null)
    {
        parent::__construct();
        $this->repository = new UserAiSettingRepository();
        $this->consents = new UserConsentRepository();
    }

    /**
     * Ekranda gösterilebilecek bilgiler; anahtarın yalnızca son 4 karakteri.
     *
     * @return array{provider: AiProviderType, model: string, last4: string}|null
     */
    public function summary(User $user): ?array
    {
        $setting = $this->repository->findByUser($user->id);

        return $setting ? ['provider' => $setting['provider'], 'model' => $setting['model'], 'last4' => $setting['key_last4']] : null;
    }

    public function hasConsent(User $user): bool
    {
        return $this->consents->hasAccepted($user->id, self::CONSENT_TYPE, self::CONSENT_VERSION);
    }

    /**
     * Girilen (yoksa aynı servis için kayıtlı) anahtarla kullanılabilen modeller; anahtarı da sınamış olur.
     */
    public function models(User $user, AiSettingDTO $dto): array
    {
        $this->limitModelRequests();
        $models = $this->provider($dto->provider, $this->resolveKey($user, $dto))->models();
        if ($models === []) {
            throw new AiAssistantException('Bu anahtarla kullanılabilecek uygun bir model bulunamadı.');
        }

        return $models;
    }

    public function save(User $user, AiSettingDTO $dto): void
    {
        if (!$dto->consent && !$this->hasConsent($user)) {
            throw new ValidationException('Asistan ayarları kaydedilemedi', ['consent' => 'Veri aktarımı bilgilendirmesini onaylamalısınız.']);
        }
        if (!AppSecret::isPersistent()) {
            throw new AiAssistantException('API anahtarı güvenle saklanamıyor: sunucunun App/storage klasörüne yazma izni yok. Sistem yöneticisine bildirin.');
        }
        if ($dto->model === null || !in_array($dto->model, array_column($this->models($user, $dto), 'id'), true)) {
            throw new ValidationException('Asistan ayarları kaydedilemedi', ['model' => 'Listeden bir model seçiniz.']);
        }

        $key = $this->resolveKey($user, $dto);
        $this->transaction(function () use ($user, $dto, $key) {
            $this->consents->recordConsent($user->id, self::CONSENT_TYPE, self::CONSENT_VERSION, ClientRequest::ip(), $_SERVER['HTTP_USER_AGENT'] ?? null);
            $this->repository->save($user->id, $dto->provider, $dto->model, Encrypter::encrypt($key, $this->keyContext($user)), substr($key, -4));
        });
        $this->logger->info('Asistan ayarları kaydedildi', $this->logContext(['user_id' => $user->id, 'provider' => $dto->provider->value, 'model' => $dto->model]));
    }

    public function delete(User $user): void
    {
        $this->repository->deleteByUser($user->id);
        $this->logger->info('Asistan API anahtarı silindi', $this->logContext(['user_id' => $user->id]));
    }

    /**
     * Kullanıcının kayıtlı servisi ve modeli.
     *
     * @return array{0: AiProvider, 1: string}
     */
    public function userProvider(User $user): array
    {
        $setting = $this->repository->findByUser($user->id);
        if ($setting === null || !$this->hasConsent($user)) {
            throw new AiAssistantException('Asistanı kullanmak için profil sayfanızdan API anahtarınızı girin.', ['needs_setup' => true]);
        }

        return [$this->provider($setting['provider'], $this->decryptKey($user, $setting['api_key_encrypted'])), $setting['model']];
    }

    /** Bu uç anahtar denemek için kullanılmasın diye oturum başına dakikalık sınır */
    private function limitModelRequests(): void
    {
        $recent = array_filter($_SESSION[self::SESSION_KEY] ?? [], fn(int $time) => $time > time() - 60);
        if (count($recent) >= self::MAX_MODEL_REQUESTS_PER_MINUTE) {
            throw new AiAssistantException('Çok sık denediniz. Bir dakika bekleyip tekrar deneyin.');
        }
        $_SESSION[self::SESSION_KEY] = [...array_values($recent), time()];
    }

    private function resolveKey(User $user, AiSettingDTO $dto): string
    {
        if ($dto->apiKey !== null) {
            return $dto->apiKey;
        }
        $setting = $this->repository->findByUser($user->id);
        if ($setting === null || $setting['provider'] !== $dto->provider) {
            throw new ValidationException('Anahtar gerekli', ['api_key' => $dto->provider->label() . ' API anahtarınızı giriniz.']);
        }

        return $this->decryptKey($user, $setting['api_key_encrypted']);
    }

    private function decryptKey(User $user, string $encrypted): string
    {
        return Encrypter::decrypt($encrypted, $this->keyContext($user))
            ?? throw new AiAssistantException('Kayıtlı API anahtarı okunamadı. Profil sayfanızdan yeniden girin.', ['needs_setup' => true]);
    }

    private function keyContext(User $user): string
    {
        return 'ai_key:' . $user->id;
    }

    private function provider(AiProviderType $type, #[\SensitiveParameter] string $key): AiProvider
    {
        if ($this->providerFactory !== null) {
            return ($this->providerFactory)($type, $key);
        }

        return match ($type) {
            AiProviderType::CLAUDE => new ClaudeProvider($key),
            AiProviderType::GEMINI => new GeminiProvider($key),
            AiProviderType::OPENAI => new OpenAiProvider($key),
        };
    }
}
