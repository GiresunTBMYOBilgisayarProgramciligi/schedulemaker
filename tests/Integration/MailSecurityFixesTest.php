<?php

namespace Tests\Integration;

use App\Controllers\AdminPageController;
use App\Controllers\SettingsController;
use App\Core\Csrf;
use App\Core\Mailer;
use App\Middlewares\AuthMiddleware;
use App\Models\User;
use Tests\BaseTestCase;
use function App\Helpers\appUrl;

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

    /** Yakalanan e-postalar admin sayfasında görünmeli, CSRF belirteci eklenmeli ve temizlenebilmeli. */
    public function testMailLogPageShowsAndClearsCapturedMails(): void
    {
        $tmp = sys_get_temp_dir() . '/sm_maillog_' . uniqid();
        $prev = $_ENV['LOG_PATH'] ?? null;
        $_ENV['LOG_PATH'] = $tmp;
        $adminId = $this->insert('users', ['name' => 'A', 'last_name' => 'B', 'mail' => uniqid('adm') . '@test.com', 'role' => 'admin']);
        $ref = new \ReflectionClass(AuthMiddleware::class);
        $ref->getProperty('currentUser')->setValue(null, (new User())->find($adminId));
        $ref->getProperty('isResolved')->setValue(null, true);

        try {
            $page = new AdminPageController();
            $this->assertStringContainsString('<html', $page->getMailLogHtml(), 'Log yokken boş sayfa açılmalı');

            Mailer::logEmailToFileDirect('a@b.com', 'Ali', 'Konu-XYZ', '<p>Gövde</p>');
            $html = $page->getMailLogHtml();
            $this->assertStringContainsString('Konu-XYZ', $html);
            $this->assertStringContainsString('<meta name="csrf-token" content="' . Csrf::getToken() . '">', $html);

            (new SettingsController())->clearMailLogs();
            $this->assertFileDoesNotExist(Mailer::mailLogPath());
            $this->assertStringNotContainsString('Konu-XYZ', $page->getMailLogHtml());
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

    public function testAppUrlPrefersConfiguredSettingOverHostHeader(): void
    {
        $previousHost = $_SERVER['HTTP_HOST'] ?? null;
        try {
            $this->getDb()->exec("DELETE FROM settings WHERE `group` = 'general' AND `key` = 'app_url'");
            // Ayar yokken biçimi bozuk host bağlantıya taşınmamalı
            $_SERVER['HTTP_HOST'] = 'a.example/x?y=';
            $this->assertStringEndsWith('://localhost', appUrl());

            // `group` ve `key` MySQL'de ayrılmış sözcük olduğundan doğrudan backtick'li SQL kullanılır
            $this->getDb()->exec(
                "INSERT INTO settings (`group`, `key`, `value`, `type`) VALUES ('general', 'app_url', 'https://okul.example/', 'string')"
            );
            $_SERVER['HTTP_HOST'] = 'attacker.example';
            $this->assertSame('https://okul.example', appUrl());
        } finally {
            if ($previousHost === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $previousHost;
            }
        }
    }
}
