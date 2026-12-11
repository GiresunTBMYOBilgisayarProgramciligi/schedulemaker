<?php

namespace Tests\Integration;

use App\Core\Mailer;
use App\DTOs\ResetPasswordDTO;
use App\DTOs\UserDTO;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\PasswordResetService;
use App\Services\Import\UserImporter;
use App\Services\UserService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\BaseTestCase;

/**
 * Yeni kullanıcı şifresiz kaydedilir; şifre rastgele atanır ve kullanıcı kendi şifresini
 * e-postayla gelen tek kullanımlık bağlantıyla (7 gün geçerli) belirler.
 */
class AccountSetupMailTest extends BaseTestCase
{
    private const SETUP_SUBJECT = 'Hesabınız Oluşturuldu - Şifrenizi Belirleyin';

    private function setUserSession(int $userId): void
    {
        $sessionKey = $_ENV["SESSION_KEY"] ?? 'user_id';
        $this->resetAuth();
        $_SESSION[$sessionKey] = $userId;
    }

    /** Gönderilen kurulum e-postasındaki bağlantıdan düz token'ı çıkarır */
    private function tokenFromSetupMail(string $email): string
    {
        foreach (Mailer::getSentMails() as $mail) {
            if ($mail['subject'] === self::SETUP_SUBJECT && $mail['to'][0][0] === $email) {
                $this->assertMatchesRegularExpression('/[?&]token=([0-9a-f]{64})/', $mail['body']);
                preg_match('/[?&]token=([0-9a-f]{64})/', $mail['body'], $m);
                return $m[1];
            }
        }
        $this->fail("$email adresine şifre belirleme e-postası gönderilmedi");
    }

    public function testNewUserGetsSetupLinkThatSetsPasswordAndHoldsNoPlainPassword(): void
    {
        $email = 'setup_' . uniqid() . '@test.com';
        $userId = (new UserService())->saveNew(
            new UserDTO(name: 'Yeni', lastName: 'HOCA', mail: $email, role: UserRole::Lecturer),
            true,
            $mailSent
        );
        $this->assertTrue($mailSent, 'Gönderim sonucu çağırana bildirilmeli');

        $token = $this->tokenFromSetupMail($email);
        $body = Mailer::getSentMails()[0]['body'];
        $this->assertStringContainsString('setup=1', $body);
        $this->assertStringContainsString('7 gün', $body);

        // Veritabanında token'ın kendisi değil hash'i tutulur; bağlantı 7 gün geçerlidir
        $stmt = $this->getDb()->prepare(
            "SELECT token, TIMESTAMPDIFF(HOUR, NOW(), expires_at) AS hours_left FROM password_resets WHERE email = ?"
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        $this->assertSame(hash('sha256', $token), $row['token']);
        $this->assertGreaterThanOrEqual(7 * 24 - 1, (int) $row['hours_left']);

        // Bağlantıyla şifre belirlenir ve kullanıcı giriş yapabilir
        (new PasswordResetService())->resetPassword(new ResetPasswordDTO(
            email: $email,
            token: $token,
            password: 'KendiSifrem123!',
            passwordConfirmation: 'KendiSifrem123!'
        ));
        $this->assertTrue(password_verify('KendiSifrem123!', (new User())->find($userId)->password));
    }

    public function testSaveNewWithoutFlagSendsNoMailButAssignsRandomPassword(): void
    {
        $email = 'nomail_' . uniqid() . '@test.com';
        $userId = (new UserService())->saveNew(new UserDTO(name: 'Sessiz', lastName: 'HOCA', mail: $email, role: UserRole::Lecturer));

        $this->assertEmpty(Mailer::getSentMails());
        $this->assertNotEmpty((new User())->find($userId)->password);
    }

    public function testForgotPasswordLinkStillExpiresInOneHour(): void
    {
        $email = 'forgot_' . uniqid() . '@test.com';
        $this->insert('users', ['name' => 'Unutkan', 'last_name' => 'HOCA', 'mail' => $email, 'role' => 'lecturer']);
        (new PasswordResetService())->sendResetLink(new \App\DTOs\ForgotPasswordDTO($email));

        $stmt = $this->getDb()->prepare("SELECT TIMESTAMPDIFF(MINUTE, created_at, expires_at) FROM password_resets WHERE email = ?");
        $stmt->execute([$email]);
        $this->assertSame(60, (int) $stmt->fetchColumn());
    }

    public function testTokenWithoutExpiryFromOldCodeIsValidForOneHour(): void
    {
        // Göç ile kod güncellemesi arasında eski kodun expires_at'sız eklediği satırlar 1 saat geçerli sayılır
        $email = 'old_' . uniqid() . '@test.com';
        $this->getDb()->prepare("INSERT INTO password_resets (email, token, created_at) VALUES (?, ?, NOW())")
            ->execute([$email, hash('sha256', 'fresh')]);
        $this->getDb()->prepare("INSERT INTO password_resets (email, token, created_at) VALUES (?, ?, NOW() - INTERVAL 2 HOUR)")
            ->execute([$email, hash('sha256', 'stale')]);

        $repo = new \App\Repositories\PasswordResetRepository();
        $this->assertNotNull($repo->findValidToken($email, hash('sha256', 'fresh')));
        $this->assertNull($repo->findValidToken($email, hash('sha256', 'stale')));
    }

    /**
     * @dataProvider importMailProvider
     */
    public function testImportSendsSetupMailOnlyToNewUsersWhenRequested(bool $sendSetupMail): void
    {
        $adminId = $this->insert('users', ['name' => 'Admin', 'last_name' => 'TEST', 'mail' => 'admin_' . uniqid() . '@test.com', 'role' => 'admin']);
        $this->setUserSession($adminId);

        $existingMail = 'mevcut_' . uniqid() . '@test.com';
        $this->insert('users', ['name' => 'Mevcut', 'last_name' => 'HOCA', 'mail' => $existingMail, 'role' => 'lecturer', 'password' => password_hash('x', PASSWORD_DEFAULT)]);
        $newMail = 'yeni_' . uniqid() . '@test.com';

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            ["Mail", "Ünvanı", "Adı", "Soyadı", "Görevi", "Fakülte / MYO / Enstitü", "Bölümü / Ana Bilim Dalı", "Programı / Bilim Dalı"],
            [$newMail, 'Öğr. Gör.', 'Yeni', 'Hoca', 'Akademisyen', '', '', ''],
            [$existingMail, 'Öğr. Gör.', 'Mevcut', 'Hoca', 'Akademisyen', '', '', ''],
        ]);

        $result = (new UserImporter($spreadsheet))->import($sendSetupMail);

        $this->assertSame(1, $result['added'], implode(' | ', $result['errors']));
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['mailFailed']);
        $sentTo = array_map(fn($m) => $m['to'][0][0], Mailer::getSentMails());
        if ($sendSetupMail) {
            $this->assertSame([$newMail], $sentTo, 'Yalnızca yeni kullanıcıya gönderilmeli');
        } else {
            $this->assertSame([], $sentTo);
        }
        // Yeni kullanıcı her iki durumda da rastgele bir şifreyle kaydedilir
        $stmt = $this->getDb()->prepare("SELECT password FROM users WHERE mail = ?");
        $stmt->execute([$newMail]);
        $this->assertNotEmpty($stmt->fetchColumn());
    }

    public static function importMailProvider(): array
    {
        return ['e-posta gönderilsin' => [true], 'e-posta gönderilmesin' => [false]];
    }
}
