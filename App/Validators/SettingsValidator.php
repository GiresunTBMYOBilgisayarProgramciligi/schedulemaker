<?php

namespace App\Validators;

use App\Exceptions\ValidationException;
use App\DTOs\SettingDTO;

class SettingsValidator extends BaseValidator
{
    /**
     * Toplu ayar verilerini doğrular
     *
     * @param array $data Doğrulanacak veriler (Tüm settings dizisi)
     * @return void
     * @throws ValidationException
     */
    public function validate(array $data): void
    {
        $errors = [];

        if (!isset($data['settings']) || !is_array($data['settings'])) {
            $errors['settings'] = 'Ayarlar verisi geçerli bir formatta değil.';
            throw new ValidationException('Veri doğrulama hatası.', $errors);
        }

        foreach ($data['settings'] as $group => $settings) {
            if (empty($group)) {
                $errors['settings'] = 'Ayar grubu (group) boş olamaz.';
            }

            // Kullanıcı yetkileri bu ekrandan düzenlenemez; yalnızca yetki yönetimi akışından güncellenir
            if ($group === 'permissions') {
                $errors['settings[permissions]'] = 'Yetkiler ayarlar ekranından düzenlenemez.';
                continue;
            }

            // Veritabanı karşılaştırması büyük/küçük harf ve aksan duyarsız olduğundan "Permissions" gibi yazımlar
            // korunan ayarlarla eşleşir; bu yüzden yalnızca yalın adlar kabul edilir
            if (!preg_match('/^[a-z0-9_]+$/D', (string) $group) || !is_array($settings)) {
                $errors["settings[{$group}]"] = 'Ayar grubu geçersiz.';
                continue;
            }

            foreach ($settings as $key => $settingData) {
                // Hata mesajını ayar HTML "name" formatına göre ayarlayalım
                // HTML input name formatı: name="settings[group][key][value]" (veya benzeri, örn: name="settings[genel][title]")
                $errorKey = "settings[{$group}][{$key}]";

                if (empty($key)) {
                    $errors[$errorKey] = "Ayar anahtarı (key) boş olamaz.";
                }

                // /i kullanılmaz: tr_TR yerel ayarında "I" harfi a-z ile eşleşmez (ör. maxDayIndex)
                if (!preg_match('/^[A-Za-z0-9_]+$/D', (string) $key) || !is_array($settingData)) {
                    $errors[$errorKey] = "Ayar anahtarı geçersiz.";
                    continue;
                }

                if (!isset($settingData['type']) || empty($settingData['type'])) {
                    $errors[$errorKey] = "'$key' anahtarı için geçerli bir tip (type) belirtilmemiş.";
                }

                // E-postalardaki bağlantılar bu adresle kurulur; yalnızca kök adres kabul edilir
                if ($group === 'general' && strtolower((string) $key) === 'app_url') {
                    $url = trim((string) ($settingData['value'] ?? ''));
                    if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL)
                            || !preg_match('#^https?://[^/?\#@]+/?$#i', $url))) {
                        $errors[$errorKey] = "Site adresi https://ornek.edu.tr biçiminde olmalıdır.";
                    }
                }

                // Check allowed types
                $allowedTypes = ['string', 'integer', 'boolean', 'json', 'array'];
                if (isset($settingData['type']) && !in_array($settingData['type'], $allowedTypes)) {
                    $errors[$errorKey] = "'$key' anahtarı için geçersiz tip: '{$settingData['type']}'.";
                }
            }
        }

        if (!empty($errors)) {
            throw new ValidationException('Veri doğrulama hatası.', $errors);
        }
    }

    /**
     * Veriyi doğrular ve DTO nesneleri dizisi döndürür.
     * @param array $data
     * @return SettingDTO[]
     * @throws ValidationException
     */
    public function getDTO(array $data): array
    {
        $this->validate($data);
        
        $settingsData = [];
        foreach ($data['settings'] as $group => $settings) {
            foreach ($settings as $key => $item) {
                $settingsData[] = SettingDTO::fromArray([
                    'group' => $group,
                    'key' => $key,
                    'value' => $item['value'] ?? null,
                    'type' => $item['type'] ?? 'string'
                ]);
            }
        }
        return $settingsData;
    }
}
