<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Exceptions\AiAssistantException;
use App\Exceptions\AuthorizationException;
use App\Middlewares\AuthMiddleware;
use App\Models\User;
use App\Services\Assistant\AiSettingService;
use App\Services\Assistant\AssistantService;
use App\Validators\AiSettingValidator;
use App\Validators\AssistantQuestionValidator;

/**
 * Program asistanı uçları. Her kullanıcı yalnızca kendi ayarlarına erişir; istekten kullanıcı kimliği alınmaz.
 */
class AssistantController extends Controller
{
    private AiSettingService $settings;

    public function __construct(?AiSettingService $settings = null)
    {
        $this->settings = $settings ?? new AiSettingService();
    }

    public function models(array $requestData): array
    {
        $user = $this->authorizedUser();
        $dto = (new AiSettingValidator())->getDTO($requestData);

        return $this->respond(fn() => ['models' => $this->settings->models($user, $dto)]);
    }

    public function saveSetting(array $requestData): array
    {
        $user = $this->authorizedUser();
        $dto = (new AiSettingValidator())->getDTO($requestData);

        return $this->respond(function () use ($user, $dto) {
            $this->settings->save($user, $dto);
            return ['msg' => 'Asistan ayarlarınız kaydedildi.'];
        });
    }

    /**
     * Düzenleme yetkisi sonradan kaldırılan kullanıcı da kendi anahtarını silebilir.
     */
    public function deleteSetting(): array
    {
        $this->settings->delete($this->currentUser());

        return ['status' => 'success', 'msg' => 'API anahtarınız silindi.'];
    }

    public function ask(array $requestData): array
    {
        $user = $this->authorizedUser();
        $dto = (new AssistantQuestionValidator())->getDTO($requestData);

        return $this->respond(fn() => ['answer' => (new AssistantService($this->settings))->ask($user, $dto)]);
    }

    /**
     * Kullanıcıya gösterilebilecek servis hatalarını (geçersiz anahtar, biten kredi vb.) cevaba çevirir.
     */
    private function respond(callable $action): array
    {
        try {
            return ['status' => 'success'] + $action();
        } catch (AiAssistantException $e) {
            return ['status' => 'error', 'msg' => $e->getMessage(), 'needs_setup' => $e->getContext()['needs_setup'] ?? false];
        }
    }

    private function authorizedUser(): User
    {
        $user = $this->currentUser();
        if (!AssistantService::isAllowed()) {
            throw new AuthorizationException('Asistanı yalnızca program düzenleme yetkisi olanlar kullanabilir.');
        }

        return $user;
    }

    private function currentUser(): User
    {
        return AuthMiddleware::user() ?? throw new AuthorizationException('Oturum açmanız gerekmektedir.');
    }
}
