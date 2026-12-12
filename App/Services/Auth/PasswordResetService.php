<?php

namespace App\Services\Auth;

use App\Services\BaseService;
use App\DTOs\ForgotPasswordDTO;
use App\DTOs\ResetPasswordDTO;
use App\Repositories\UserRepository;
use App\Repositories\PasswordResetRepository;
use App\Core\EventDispatcher;
use App\Events\UserForgotPasswordEvent;
use App\Mailers\PasswordResetMailer;
use App\Models\User;
use Exception;

class PasswordResetService extends BaseService
{
    /** Şifre sıfırlama bağlantısının geçerlilik süresi (dakika) */
    public const RESET_LINK_TTL_MINUTES = 60;
    /** Yeni hesabın şifre belirleme bağlantısının geçerlilik süresi (dakika): 7 gün */
    public const SETUP_LINK_TTL_MINUTES = 7 * 24 * 60;

    /**
     * Yeni oluşturulan hesap için şifre belirleme bağlantısı üretir ve kullanıcıya e-postayla gönderir.
     * Hesabın şifresi rastgele olduğundan kullanıcı ilk girişten önce kendi şifresini bu bağlantıyla belirler.
     * Açık şifre hiçbir yerde (e-posta, kuyruk, log) tutulmaz; veritabanında yalnızca token'ın hash'i saklanır.
     *
     * @return bool E-posta kuyruğa eklendiyse true
     */
    public function sendAccountSetupLink(User $user): bool
    {
        $token = bin2hex(random_bytes(32));
        $resetRepo = new PasswordResetRepository();
        $resetRepo->deleteByEmail($user->mail);
        $resetRepo->createToken($user->mail, hash('sha256', $token), self::SETUP_LINK_TTL_MINUTES);

        $sent = (new PasswordResetMailer())->sendAccountSetupLink($user, $token, intdiv(self::SETUP_LINK_TTL_MINUTES, 24 * 60));
        if ($sent) {
            $this->logger->info("Yeni hesap için şifre belirleme bağlantısı gönderildi", $this->logContext(['user_id' => $user->id, 'email' => $user->mail]));
        } else {
            $this->logger->warning("Yeni hesap için şifre belirleme e-postası kuyruğa eklenemedi", $this->logContext(['user_id' => $user->id, 'email' => $user->mail]));
        }
        return $sent;
    }

    /**
     * E-posta adresi için token oluşturur, kaydeder ve mail olayını tetikler.
     * 
     * @param ForgotPasswordDTO $dto
     * @throws Exception
     */
    public function sendResetLink(ForgotPasswordDTO $dto): void
    {
        $userRepository = new UserRepository();
        $user = $userRepository->findByEmail($dto->email);

        if (!$user) {
            // Güvenlik gereği kullanıcı bulunamadıysa da hata vermiyoruz (bilgi sızdırmamak için).
            return;
        }

        $token = bin2hex(random_bytes(32));

        $resetRepo = new PasswordResetRepository();

        // Yalnızca süresi dolmuş tokenları sil. Geçerli eski bağlantılar korunur: e-postalar kuyrukla
        // gecikmeli gittiğinden kullanıcı birden çok kez istek yapıp önce gelen (eski) e-postadaki
        // bağlantıya tıklayabilir. Şifre sıfırlanınca bu e-postanın tüm tokenları silinir.
        $resetRepo->deleteExpiredByEmail($dto->email);

        // Veritabanında token'ın kendisi değil, hash'i saklanır (DB sızıntısında
        // token'ların doğrudan kullanılabilir olmasını engeller). E-postaya
        // gönderilen bağlantıda ise düz token kullanılmaya devam eder.
        $resetRepo->createToken($dto->email, hash('sha256', $token), self::RESET_LINK_TTL_MINUTES);

        // Olayı tetikle (Event Dispatcher aracılığıyla)
        $event = new UserForgotPasswordEvent($user, $token);
        EventDispatcher::getInstance()->dispatch($event);

        $this->logger->info("Şifre sıfırlama talebi alındı", $this->logContext(['email' => $dto->email]));
    }

    /**
     * Token'ı doğrular ve kullanıcının şifresini günceller.
     * 
     * @param ResetPasswordDTO $dto
     * @throws Exception
     */
    public function resetPassword(ResetPasswordDTO $dto): void
    {
        $resetRepo = new PasswordResetRepository();

        // Token'ı ve süresini kontrol et (DB'de hash'i tutulur)
        $record = $resetRepo->findValidToken($dto->email, hash('sha256', $dto->token));

        if (!$record) {
            throw new Exception("Bağlantı geçersiz veya süresi dolmuş. Giriş sayfasındaki \"Şifremi unuttum\" ile yeni bir bağlantı isteyebilirsiniz.");
        }

        $userRepository = new UserRepository();
        $user = $userRepository->findByEmail($dto->email);

        if (!$user) {
            throw new Exception("Kullanıcı bulunamadı.");
        }

        // Şifreyi güncelle
        $hashedPassword = password_hash($dto->password, PASSWORD_DEFAULT);
        $userRepository->updatePassword($user->id, $hashedPassword);

        // Kullanılmış token'ı sil
        $resetRepo->deleteByEmail($dto->email);

        $this->logger->info("Kullanıcı şifresi sıfırlandı", $this->logContext(['user_id' => $user->id]));
    }
}
