<?php

namespace App\Services\Notification;

use App\Core\Storage;
use Minishlink\WebPush\VAPID;
use RuntimeException;

/**
 * Sunucuyu push servislerine tanıtan anahtar çifti (VAPID). İlk kullanımda üretilip App/storage içinde saklanır.
 *
 * Abonelikler bu anahtara bağlıdır; dosya silinirse cihazlar, kullanıcı siteyi bir sonraki açışında yeniden kaydolur. Veritabanı başka bir
 * kuruluma kopyalandığında oradaki anahtar farklı olacağından gerçek kullanıcıların cihazlarına bildirim gitmez.
 */
final class VapidKeys
{
    private const FILE = 'vapid_keys.json';

    /** @var array{publicKey: string, privateKey: string}|null */
    private static ?array $cached = null;

    /**
     * @return array{publicKey: string, privateKey: string}
     */
    public static function get(): array
    {
        return self::$cached ??= self::loadOrGenerate(Storage::path(self::FILE));
    }

    private static function loadOrGenerate(string $file): array
    {
        // Dosya web sunucusuna ait olabilir; komut satırının yalnızca okuma izni yeterlidir
        $keys = is_readable($file) ? self::parse((string)file_get_contents($file)) : null;
        if ($keys !== null) {
            return $keys;
        }

        // Kilit altında yeniden okunur: eşzamanlı ilk istekler farklı anahtar üretmesin
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Bildirim anahtarı okunamadı veya oluşturulamadı: App/storage klasörünün izinlerini kontrol edin.');
        }
        try {
            flock($handle, LOCK_EX);
            $content = (string)stream_get_contents($handle);
            $keys = self::parse($content);
            if ($keys !== null) {
                return $keys;
            }
            if (trim($content) !== '') {
                throw new RuntimeException('Bildirim anahtarı dosyası bozuk: App/storage/' . self::FILE);
            }

            $keys = VAPID::createVapidKeys();
            $json = json_encode($keys);
            if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
                throw new RuntimeException('Bildirim anahtarı dosyaya yazılamadı: App/storage/' . self::FILE);
            }
            @chmod($file, 0640);

            return $keys;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function parse(string $content): ?array
    {
        $keys = json_decode($content, true);

        return is_array($keys) && !empty($keys['publicKey']) && !empty($keys['privateKey']) ? $keys : null;
    }
}
