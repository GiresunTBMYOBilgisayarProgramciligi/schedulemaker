<?php

namespace App\Mailers;

use App\Core\Mailer;
use App\Core\View;
use App\Models\User;
use function App\Helpers\getSettingValue;

class PasswordResetMailer extends Mailer
{
    /**
     * Şifre sıfırlama bağlantısını içeren e-postayı gönderir.
     * 
     * @param User $user
     * @param string $token
     * @return bool
     */
    public function sendResetLink(User $user, string $token): bool
    {
        try {
            $this->resetMailerState();
            $this->mailer->addAddress($user->mail, $user->getFullName());
            $this->mailer->Subject = 'Şifre Sıfırlama İsteği';

            $resetLink = $this->getAppUrl() . "/auth/resetpassword?token=" . urlencode($token) . "&email=" . urlencode($user->mail);
            $body = View::renderEmail('password_reset', [
                'user'      => $user,
                'resetLink' => $resetLink
            ]);

            $this->mailer->Body = $body;

            return $this->send();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Yeni hesap için şifre belirleme bağlantısını içeren hoş geldin e-postasını gönderir.
     *
     * @param int $validDays Bağlantının geçerli olduğu gün sayısı (e-postada gösterilir)
     */
    public function sendAccountSetupLink(User $user, string $token, int $validDays): bool
    {
        try {
            $this->resetMailerState();
            $this->mailer->addAddress($user->mail, $user->getFullName());
            $this->mailer->Subject = 'Hesabınız Oluşturuldu - Şifrenizi Belirleyin';

            $appUrl = $this->getAppUrl();
            $setupLink = $appUrl . "/auth/resetpassword?token=" . urlencode($token) . "&email=" . urlencode($user->mail) . "&setup=1";
            $this->mailer->Body = View::renderEmail('account_setup', [
                'user'      => $user,
                'setupLink' => $setupLink,
                'loginUrl'  => $appUrl . '/auth/login',
                'validDays' => $validDays,
            ]);

            return $this->send();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Geçerli uygulamanın kök URL'sini döndürür.
     */
    private function getAppUrl(): string
    {
        // Host başlığı zehirlenmesine karşı önce yapılandırılmış URL kullanılır (ayarlar > genel > app_url);
        // tanımlı değilse isteğin host başlığına düşülür.
        $configured = trim((string) getSettingValue('app_url', 'general', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $port = $_SERVER['SERVER_PORT'] ?? null;
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $port == 443;
        $protocol = $isHttps ? "https://" : "http://";
        $domainName = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $protocol . $domainName;
    }
}
