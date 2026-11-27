<?php

namespace App\Core;

/**
 * Uygulamanın kalıcı çalışma dosyalarını (APP_KEY, giriş denemeleri vb.) tuttuğu
 * App/storage klasörüne erişim.
 *
 * Klasör grup için de okunur/yazılır oluşturulur: web sunucusu (www-data) ve
 * komut satırı (cli) farklı kullanıcılarla çalıştığında, klasörün grubu ortak
 * tutulduğu sürece (bkz. README kurulum notu) iki taraf da erişebilir.
 */
final class Storage
{
    /** Klasör izni; gerçek izin umask ile daralabilir */
    public const DIR_PERMISSION = 0770;

    /**
     * Storage klasöründeki bir dosyanın tam yolunu döndürür; klasör yoksa oluşturur.
     */
    public static function path(string $file): string
    {
        $dir = dirname(__DIR__) . '/storage';
        if (!is_dir($dir)) {
            @mkdir($dir, self::DIR_PERMISSION, true);
        }

        return $dir . '/' . $file;
    }
}
