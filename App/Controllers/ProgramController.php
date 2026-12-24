<?php

namespace App\Controllers;

use App\Enums\PermissionType;

use App\Core\Controller;
use App\Models\Program;
use App\Repositories\ProgramRepository;
use Exception;
use App\Core\Gate;
use App\Validators\ProgramValidator;
use App\Services\ProgramService;
use function App\Helpers\getMaxSemesterNo;

class ProgramController extends Controller
{
    protected string $table_name = "programs";
    protected string $modelName = "App\Models\Program";


    /**
     * AjaxRouter için program listesi döner (yetki filtrelemesi uygulanır)
     */
    public function getProgramsListResponse(int $department_id): array
    {
        $action = $_GET['action'] ?? 'view';
        if ($action === 'public') {
            $programs = (new ProgramRepository())->findBy(['department_id' => $department_id, 'active' => true]);
        } else {
            // Kullanıcı düzenleme formları kapalı kayıtları da ister (kadrosu kapalı birimde olan hocanın bilgisi kaybolmasın)
            $filters = ['department_id' => $department_id];
            if (empty($_GET['include_inactive'])) {
                $filters['active'] = true;
            }
            $programs = (new ProgramRepository())->getAuthorized($action, $filters);
        }

        foreach ($programs as $program) {
            $program->max_semester = getMaxSemesterNo($program->id, $department_id);
        }

        return [
            'status' => "success",
            'programs' => $programs
        ];
    }

    /**
     * Yeni program oluşturur (POST /ajax/program/add rotası için)
     */
    public function store(array $requestData): array
    {
        $dto = (new ProgramValidator())->getDTO($requestData);
        Gate::authorize(PermissionType::CREATE->value, Program::class, "Yeni program oluşturma yetkiniz yok", $dto);

        (new ProgramService())->saveNew($dto);

        return [
            "status" => "success",
            "msg" => "Program başarıyla oluşturuldu."
        ];
    }

    /**
     * Mevcut programı günceller (POST /ajax/program/update rotası için)
     */
    public function update(array $requestData): array
    {
        $program = clone (new Program())->find($requestData['id']);
        if (!$program) {
            throw new Exception("Güncellenecek program bulunamadı.");
        }

        Gate::authorize(PermissionType::UPDATE->value, $program, "Program güncelleme yetkiniz yok");

        $dto = (new ProgramValidator())->getDTO($requestData);

        // DTO'dan Model'e aktar
        $stored = clone $program;
        $program->fill(array_merge(['id' => $requestData['id']], $dto->toArray()));
        Gate::authorize('relocate', $stored, "Programı seçilen bölüme taşımak için yetkiniz yok.", $program);

        (new ProgramService())->updateProgram($program);

        return [
            "status" => "success",
            "msg" => "Program başarıyla güncellendi."
        ];
    }

    /**
     * Programı siler (POST /ajax/program/delete rotası için)
     */
    public function destroy(array $requestData): array
    {
        if (empty($requestData['id'])) {
            throw new Exception("Silinecek program ID'si belirtilmedi.");
        }

        $program = clone (new Program())->find($requestData['id']);
        if (!$program) {
            throw new Exception("Silinecek program bulunamadı.");
        }

        Gate::authorize(PermissionType::DELETE->value, $program, "Program silme yetkiniz yok");

        (new ProgramService())->deleteProgram($program, filter_var($requestData['with_lessons'] ?? false, FILTER_VALIDATE_BOOLEAN));

        return [
            "status" => "success",
            "msg" => "Program başarıyla silindi."
        ];
    }
}