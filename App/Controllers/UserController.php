<?php

namespace App\Controllers;

use App\Enums\PermissionType;
use App\Enums\UserRole;

use App\Core\Controller;
use App\Models\User;
use App\Core\Gate;
use App\Services\UserService;
use App\Validators\UserValidator;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\Import\UserImporter;
use App\Repositories\UserRepository;
use App\Middlewares\AuthMiddleware;
use Exception;

class UserController extends Controller
{
    protected string $table_name = "users";
    protected string $modelName = "App\Models\User";


    /**
     * Çağıran kullanıcının, atamak istediği rolün (kendi seviyesinin üzerinde olamaz) ve düzenlediği/sildiği
     * kullanıcının (kendisinden üst yetkide olamaz) yetki seviyesini aşmadığını doğrular. Admin her zaman yetkili.
     */
    private function assertRoleAndTargetAllowed(?string $requestedRole, ?string $currentRole, int $targetId): void
    {
        $caller = AuthMiddleware::user();
        $callerRank = UserRole::rankOf($caller?->role);
        if ($caller && (int) $caller->id !== $targetId && UserRole::rankOf($currentRole) > $callerRank) {
            throw new Exception("Sizden daha üst yetkideki bir kullanıcıyı düzenleyemezsiniz.");
        }
        if ($requestedRole !== $currentRole && UserRole::rankOf($requestedRole) > $callerRank) {
            throw new Exception("Kendi yetki seviyenizin üzerinde bir rol atayamazsınız.");
        }
    }

    /**
     * Yeni kullanıcı oluşturur (POST /ajax/user/add veya benzeri rotalar üzerinden tetiklenecek)
     * 
     * @param array $requestData Rota tarafından gönderilen POST verisi
     * @return array JSON formatında dönülecek yanıt dizisi
     */
    public function store(array $requestData): array
    {
        // 1. Doğrulama ve DTO oluşturma
        $dto = (new UserValidator())->getDTO($requestData);

        Gate::authorize(PermissionType::CREATE->value, User::class, "Kullanıcı oluşturma yetkiniz yok", $dto);
        $this->assertRoleAndTargetAllowed($dto->role, null, 0);

        // 3. Service'e gönder: şifre rastgele atanır, kullanıcı kendi şifresini e-postadaki bağlantıyla belirler
        (new UserService())->saveNew($dto, true, $mailSent);

        return [
            "status" => "success",
            "msg" => $mailSent
                ? "Kullanıcı başarıyla eklendi. Şifre belirleme bağlantısı {$dto->mail} adresine gönderildi."
                : "Kullanıcı eklendi ancak şifre belirleme e-postası gönderilemedi. Kullanıcı şifresini giriş sayfasındaki \"Şifremi unuttum\" bağlantısıyla belirleyebilir."
        ];
    }

    /**
     * Kullanıcı bilgilerini günceller (POST /ajax/user/update veya benzeri rotalar üzerinden)
     */
    public function update(array $requestData): array
    {            // İzin kontrolü için mevcut kullanıcıyı bul
            if (empty($requestData['id'])) {
                throw new Exception("Güncellenecek kullanıcı ID'si belirtilmedi.");
            }
            
            $user = (new UserRepository())->find($requestData['id']);
            if (!$user) {
                throw new Exception("Kullanıcı bulunamadı.");
            }

            Gate::authorize(PermissionType::UPDATE->value, $user, "Kullanıcı bilgilerini güncelleme yetkiniz yok");

            $currentUser = AuthMiddleware::user();
            $canEditSpecialFields = Gate::allowsRole('submanager') || ($currentUser->role === 'department_head' && $currentUser->id !== $user->id);

            if (!$canEditSpecialFields) {
                $requestData['role'] = $user->role;
                $requestData['title'] = $user->title;
                $requestData['department_id'] = $user->department_id;
                $requestData['program_id'] = $user->program_id;
                $requestData['unit_id'] = $user->unit_id;
            }

            // Yetki seviyesi koruması: üst yetkideki kullanıcı düzenlenemez, kendi seviyesinin üstünde rol atanamaz
            $this->assertRoleAndTargetAllowed($requestData['role'] ?? $user->role, $user->role, (int) $user->id);

            // 1. Doğrulama ve DTO oluşturma
            $dto = (new UserValidator())->getDTO($requestData);
            
            // 3. Service'e gönder (Fill işlemi servise devredildi)
            (new UserService())->updateUserData($requestData['id'], $dto);

            return [
                "status" => "success",
                "msg" => "Kullanıcı başarıyla güncellendi."
            ];
    }

    /**
     * Kullanıcıyı siler (POST /ajax/user/delete veya benzeri rotalar üzerinden)
     */
    public function destroy(array $requestData): array
    {            if (empty($requestData['id'])) {
                throw new Exception("Silinecek kullanıcı ID'si belirtilmedi.");
            }

            $user = (new UserRepository())->find($requestData['id']);
            if (!$user) {
                throw new Exception("Kullanıcı bulunamadı.");
            }

            Gate::authorize(PermissionType::DELETE->value, $user, "Kullanıcı Silme yetkiniz yok");
            $this->assertRoleAndTargetAllowed($user->role, $user->role, (int) $user->id);

            // Servis üzerinden silme (Önce ders programları, sonra kullanıcı)
            (new UserService())->deleteUser($user);

            return [
                "status" => "success",
                "msg" => "Kullanıcı başarıyla silindi."
            ];
    }

    /**
     * Excel dosyasından kullanıcıları içe aktarır
     * @param array $files Yüklenen dosyalar
     * @param array $requestData Form verisi: send_setup_mail işaretliyse yeni kullanıcılara şifre belirleme bağlantısı gönderilir
     * @return array
     */
    public function importUsers(array $files, array $requestData = []): array
    {
        Gate::authorize(PermissionType::CREATE->value, User::class, "Kullanıcı içe aktarma yetkiniz yok.");

        $uploadedFile = $this->validateUploadedFile($files);

        $spreadsheet = IOFactory::load($uploadedFile['tmp_name']);
        $sendSetupMail = filter_var($requestData['send_setup_mail'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $importer    = new UserImporter($spreadsheet);
        $result      = $importer->import($sendSetupMail);

        return [
            'status'       => "success",
            'msg'          => sprintf(
                "%d kullanıcı oluşturuldu, %d kullanıcı güncellendi. %d hatalı kayıt var.",
                $result['added'], $result['updated'], $result['errorCount']
            ) . ($result['added'] > 0
                ? ($sendSetupMail
                    ? ($result['mailFailed'] > 0
                        ? sprintf(" Yeni kullanıcılara şifre belirleme bağlantısı gönderildi; %d kullanıcıya e-posta gönderilemedi (bunlar \"Şifremi unuttum\" bağlantısını kullanabilir).", $result['mailFailed'])
                        : " Yeni kullanıcılara şifre belirleme bağlantısı gönderildi.")
                    : " Yeni kullanıcılara e-posta gönderilmedi; şifrelerini giriş sayfasındaki \"Şifremi unuttum\" bağlantısıyla belirleyebilirler.")
                : ''),
            'errors'       => $result['errors'],
            'addedUsers'   => $result['addedUsers'],
            'updatedUsers' => $result['updatedUsers']
        ];
    }

    /**
     * @param int $unitId
     * @return array
     * @throws Exception
     */
    public function getLecturersByUnitResponse(int $unitId): array
    {
        $action = $_GET['action'] ?? 'view';
        
        // Önce birime bağlı tüm akademisyenleri (kendi kadrosu veya affiliation) getir
        $lecturers = (new UserRepository())->getLecturersByUnit($unitId);
        
        if ($action !== 'public') {
            // Sonra yetkiye göre filtrele
            $lecturers = array_values(array_filter($lecturers, fn($m) => Gate::check($action, $m)));
        }

        $lecturersList = [];
        foreach ($lecturers as $lecturer) {
            $lecturersList[] = [
                'id' => $lecturer->id,
                'name' => $lecturer->getFullName()
            ];
        }

        return [
            'status' => 'success',
            'lecturers' => $lecturersList
        ];
    }

    /**
     * @return array
     * @throws Exception
     */
    public function getAllLecturersListResponse(): array
    {
        $lecturers = (new UserRepository())->getAllLecturers(['unit']);

        $lecturersList = [];
        foreach ($lecturers as $lecturer) {
            $unitName = $lecturer->unit ? $lecturer->unit->name : 'Birim Yok';
            $lecturersList[] = [
                'id' => $lecturer->id,
                'name' => $lecturer->getFullName() . " ($unitName)"
            ];
        }

        return [
            'status' => 'success',
            'lecturers' => $lecturersList
        ];
    }

    /**
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function getFilteredLecturersListResponse(array $requestData): array
    {
        $unitId = (int)($requestData['unit_id'] ?? 0);
        $departmentId = (int)($requestData['department_id'] ?? 0);
        $programId = (int)($requestData['program_id'] ?? 0);

        $lecturers = (new UserRepository())->getFilteredLecturers($unitId, $departmentId, $programId);

        $lecturersList = [];
        foreach ($lecturers as $lecturer) {
            $affiliationName = 'Birim Yok';
            if ($lecturer->department) {
                $affiliationName = $lecturer->department->name;
            } elseif ($lecturer->unit) {
                $affiliationName = $lecturer->unit->name;
            }
            $lecturersList[] = [
                'id' => $lecturer->id,
                'name' => $lecturer->getFullName() . " ($affiliationName)"
            ];
        }

        return [
            'status' => 'success',
            'lecturers' => $lecturersList
        ];
    }
}