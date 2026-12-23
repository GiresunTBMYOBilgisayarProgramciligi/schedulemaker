<?php

namespace Tests\Integration;

use App\Core\Mailer;
use App\Mailers\PasswordResetMailer;
use App\Mailers\ScheduleMailer;
use Tests\BaseTestCase;

/**
 * E-posta güvenliği düzeltmeleri: simülasyon log'u web kökü dışına yazılır ve
 * uygulama URL'si host başlığı yerine yapılandırmadan okunur (host başlığı zehirlenmesi).
 */
class MailSecurityFixesTest extends BaseTestCase
{
    public function testSimulationMailLogWrittenOutsidePublic(): void
    {
        $tmp = sys_get_temp_dir() . '/sm_maillog_' . uniqid();
        $prev = $_ENV['LOG_PATH'] ?? null;
        $_ENV['LOG_PATH'] = $tmp;
        $publicLog = dirname(__DIR__, 2) . '/Public/mail_log.html';
        $publicExistedBefore = file_exists($publicLog);

        try {
            $ok = Mailer::logEmailToFileDirect('a@b.com', 'Ali', 'Konu', '<p>Gövde</p>');
            $this->assertTrue($ok);
            $this->assertFileExists($tmp . '/mail_log.html', 'Log web kökü dışına (Logs) yazılmalı');
            if (!$publicExistedBefore) {
                $this->assertFileDoesNotExist($publicLog, 'Public altına log yazılmamalı');
            }
        } finally {
            @unlink($tmp . '/mail_log.html');
            @rmdir($tmp);
            if ($prev === null) {
                unset($_ENV['LOG_PATH']);
            } else {
                $_ENV['LOG_PATH'] = $prev;
            }
        }
    }

    public function testGetAppUrlPrefersConfiguredSettingOverHostHeader(): void
    {
        // `group` ve `key` MySQL'de ayrılmış sözcük olduğundan doğrudan backtick'li SQL kullanılır
        $stmt = $this->getDb()->prepare(
            "INSERT INTO settings (`group`, `key`, `value`, `type`) VALUES ('general', 'app_url', 'https://okul.example/', 'string')"
        );
        $stmt->execute();
        // Saldırgan host başlığı enjekte etse bile dikkate alınmamalı
        $_SERVER['HTTP_HOST'] = 'attacker.example';

        $getUrl = function (object $mailer): string {
            $m = new \ReflectionMethod($mailer, 'getAppUrl');
            return $m->invoke($mailer);
        };

        $this->assertSame('https://okul.example', $getUrl(new PasswordResetMailer()));
        $this->assertSame('https://okul.example', $getUrl(new ScheduleMailer()));
    }
}
