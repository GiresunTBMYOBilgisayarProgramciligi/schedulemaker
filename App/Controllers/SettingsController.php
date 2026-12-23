<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Models\Setting;
use App\Core\Gate;
use App\Core\Mailer;
use App\Validators\SettingsValidator;
use App\Services\SettingsService;
use App\Services\MailQueueService;
use Exception;

class SettingsController extends Controller
{
    protected string $table_name = "settings";
    protected string $modelName = "App\Models\Setting";

    /**
     * @param $key
     * @param string $group
     * @return Setting|string
     * @throws Exception
     */
    public function getSetting($key = null, string $group = "general"): Setting|null
    {
        return (new SettingsService())->getSetting($key, $group);
    }

    /**
     * Toplu ayarları kaydeder (POST /ajax/settings/save rotası için)
     */
    public function store(array $requestData): array
    {
        Gate::authorizeRole("submanager", false, "Bu işlemi yapmak için yetkiniz yok");
        $settingsData = (new SettingsValidator())->getDTO($requestData);

        // Şifre sıfırlama bağlantıları bu adrese gider; değiştirebilen, herkesin bağlantısını ele geçirebilir
        foreach ($settingsData as $setting) {
            if ($setting->group === 'general' && strtolower((string) $setting->key) === 'app_url') {
                Gate::authorizeRole("admin", false, "Site adresini yalnızca yönetici değiştirebilir.");
            }
        }

        (new SettingsService())->saveMultipleSettings($settingsData);

        return [
            "status" => "success",
            "msg" => "Ayarlar kaydedildi"
        ];
    }

    /**
     * Tüm ayarları [group][key]= value şeklinde dizi olarak döndürür
     * @return array
     * @throws Exception
     */
    public function getSettings(): array
    {
        return (new SettingsService())->getAllSettings();
    }

    /**
     * Log dosyalarını temizler
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function clearLogs(array $requestData = []): array
    {
        // Loglar yalnızca admin tarafından görülebildiği için yalnızca admin temizleyebilir
        Gate::authorizeRole("admin", false, "Log kayıtlarını temizleme yetkiniz yok");
        $channel = $requestData['channel'] ?? null;
        $count = (new \App\Services\LogReaderService())->clearLogs($channel);
        return [
            "status" => "success",
            "msg" => "Log dosyaları başarıyla temizlendi ({$count} dosya)."
        ];
    }

    /**
     * Test / Simülasyon mail log dosyasını temizler
     * @return array
     */
    public function clearMailLogs(): array
    {
        Gate::authorizeRole("admin", false, "Mail loglarını temizleme yetkiniz yok");
        // Eski sürümün web kökünde bıraktığı dosya da kaldırılır
        foreach ([Mailer::mailLogPath(), dirname(__DIR__, 2) . '/Public/mail_log.html'] as $logFilePath) {
            if (file_exists($logFilePath)) {
                @unlink($logFilePath);
            }
        }
        return [
            'status' => 'success',
            'msg'    => 'Mail logları başarıyla temizlendi.'
        ];
    }

    /**
     * Mail kuyruğunu manuel olarak tetikler
     * @param array $requestData
     * @return array
     */
    public function processMailQueue(array $requestData = []): array
    {
        Gate::authorizeRole("submanager", false, "Bu işlemi yapmak için yetkiniz yok");
        $limit = (isset($requestData['limit']) && (int)$requestData['limit'] > 0) ? (int)$requestData['limit'] : null;
        $service = new MailQueueService();
        $result = $service->processQueue($limit);
        $stats = $service->getQueueStats();

        return [
            'status' => 'success',
            'msg'    => "Kuyruk işlendi: {$result['sent']} başarılı, {$result['failed']} başarısız.",
            'result' => $result,
            'stats'  => $stats
        ];
    }

    /**
     * Başarısız olmuş kuyruk e-postalarını yeniden bekleyen durumuna alır
     * @return array
     */
    public function retryFailedMailQueue(): array
    {
        Gate::authorizeRole("submanager", false, "Bu işlemi yapmak için yetkiniz yok");
        $service = new MailQueueService();
        $count = $service->retryFailed();
        $stats = $service->getQueueStats();

        return [
            'status' => 'success',
            'msg'    => "{$count} adet başarısız e-posta yeniden bekleyen kuyruğuna alındı.",
            'count'  => $count,
            'stats'  => $stats
        ];
    }

    /**
     * Gönderilmiş kuyruk kayıtlarını temizler
     * @return array
     */
    public function clearSentMailQueue(): array
    {
        Gate::authorizeRole("submanager", false, "Bu işlemi yapmak için yetkiniz yok");
        $service = new MailQueueService();
        $count = $service->clearSentLogs();
        $stats = $service->getQueueStats();

        return [
            'status' => 'success',
            'msg'    => "{$count} adet başarıyla gönderilmiş kayıt temizlendi.",
            'count'  => $count,
            'stats'  => $stats
        ];
    }

    /**
     * Tek bir kuyruk kaydını siler
     * @param array $requestData
     * @return array
     */
    public function deleteMailQueueItem(array $requestData): array
    {
        Gate::authorizeRole("submanager", false, "Bu işlemi yapmak için yetkiniz yok");
        $id = (int)($requestData['id'] ?? 0);
        $service = new MailQueueService();
        $deleted = $service->deleteItem($id);
        $stats = $service->getQueueStats();

        return [
            'status' => $deleted ? 'success' : 'error',
            'msg'    => $deleted ? 'Kuyruk kaydı silindi.' : 'Kayıt bulunamadı.',
            'stats'  => $stats
        ];
    }
}