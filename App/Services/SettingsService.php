<?php

namespace App\Services;

use App\Models\Setting;
use App\Core\Database;
use App\Repositories\LessonRepository;
use Exception;
use function App\Helpers\getSettingValue;

class SettingsService extends BaseService
{
    /** Son kaydetmede etkin dönem değiştiği için yarıyılı değişen ders sayısı */
    public int $movedLessonCount = 0;

    /**
     * Toplu ayarları (upsert) veritabanına kaydeder.
     * Tüm işlem bir transaction bloğu içinde yapılır.
     *
     * @param array $settingsData Array of SettingDTO objects
     * @return bool
     * @throws Exception
     */
    public function saveMultipleSettings(array $settingsData): bool
    {
        $this->logger->debug('Toplu ayar güncellemesi başlatıldı', $this->logContext());

        try {
            return Database::transaction(function () use ($settingsData) {
                $term = [getSettingValue('semester'), getSettingValue('academic_year')];
                foreach ($settingsData as $dto) {
                    // Veritabanında aynı group ve key'e sahip kayıt var mı kontrol et
                    $existingSetting = (new Setting())->get()->where([
                        'group' => $dto->group,
                        'key' => $dto->key
                    ])->first();

                    if ($existingSetting) {
                        $existingSetting->value = $dto->value;
                        $existingSetting->type = $dto->type;
                        $existingSetting->update();
                    } else {
                        $newSetting = new Setting();
                        $newSetting->fill($dto->toArray());
                        $newSetting->create();
                    }
                }
                
                $this->logger->info('Toplu ayar güncellemesi başarıyla tamamlandı', $this->logContext([
                    'count'    => count($settingsData),
                    'settings' => array_map(fn($dto) => "{$dto->group}.{$dto->key}", $settingsData),
                ]));

                $newTerm = [getSettingValue('semester'), getSettingValue('academic_year')];
                $this->movedLessonCount = $newTerm !== $term ? $this->moveLessonsToTerm(...$newTerm) : 0;
                return true;
            });
        } catch (Exception $e) {
            $this->logger->error('Ayarlar kaydedilirken hata oluştu: ' . $e->getMessage(), $this->logContext());
            throw new Exception("Ayarlar kaydedilirken bir hata oluştu: " . $e->getMessage());
        }
    }

    /**
     * Etkin dönem değişince MYO'nun bütün 2. sınıf derslerini, hocası atanmış olsun olmasın, o dönemin yarıyılına alır
     * (Bahar 3 -> 4, Güz 4 -> 3). Geçmiş dönemlerin programları değişmez.
     */
    private function moveLessonsToTerm(?string $semester, ?string $academicYear): int
    {
        $repository = new LessonRepository();
        $lessons = $repository->findLessonsInWrongSemester((string) $semester, (string) $academicYear, onlyAssigned: false);
        if ($lessons) {
            $repository->moveLessonsToRightSemester($lessons, (string) $semester, (string) $academicYear);
            $this->logger->info("Etkin dönem $academicYear $semester oldu, " . count($lessons) . ' dersin yarıyılı güncellendi', $this->logContext([
                'lessons' => array_map(fn(array $lesson) => "{$lesson['id']}: {$lesson['from']} -> {$lesson['to']}", $lessons),
            ]));
        }
        return count($lessons);
    }

    /**
     * Anahtar ve gruba göre ayar modelini döner.
     *
     * @param string|null $key
     * @param string $group
     * @return Setting|null
     * @throws Exception
     */
    public function getSetting(?string $key = null, string $group = "general"): ?Setting
    {
        if (is_null($key)) {
            throw new Exception("Ayar için anahtar girilmelidir");
        }
        return (new Setting())->get()->where(["key" => $key, "group" => $group])->first();
    }

    /**
     * Tüm ayarları [group][key] = value şeklinde dizi olarak döner.
     *
     * @return array
     * @throws Exception
     */
    public function getAllSettings(): array
    {
        $settingModels = (new Setting())->get()->all();
        $settings = [];
        foreach ($settingModels as $setting) {
            $settings[$setting->group][$setting->key] = match ($setting->type) {
                'integer' => (int) $setting->value,
                'boolean' => filter_var($setting->value, FILTER_VALIDATE_BOOLEAN),
                'json'    => json_decode($setting->value, true),
                default   => $setting->value
            };
        }
        return $settings;
    }
}
