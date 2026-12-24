<?php

namespace App\Services;

use App\Models\Program;
use App\Models\User;
use App\Models\Lesson;
use App\DTOs\ProgramDTO;
use App\DTOs\BulkDeleteDTO;
use App\DTOs\BulkUpdateDTO;
use App\DTOs\BulkActionResultDTO;
use App\Repositories\ProgramRepository;
use App\Services\Schedule\ScheduleService;
use App\Core\Database;
use App\Core\Gate;
use App\Enums\PermissionType;
use Exception;
use PDOException;

/**
 * Program yönetimi iş mantığı servisi.
 */
class ProgramService extends BaseService
{
    private ProgramRepository $programRepository;

    public function __construct(?ProgramRepository $programRepository = null)
    {
        parent::__construct();
        $this->programRepository = $programRepository ?? new ProgramRepository();
    }

    /**
     * Programları Birim Adı -> Bölüm Adı -> Program Adı hiyerarşisine göre sıralar.
     *
     * @param Program[] $programs
     * @param bool $hasMultipleUnits
     * @return Program[]
     */
    public function sortProgramsHierarchically(array $programs, bool $hasMultipleUnits = false): array
    {
        usort($programs, function (Program $a, Program $b) use ($hasMultipleUnits) {
            if ($hasMultipleUnits) {
                $unitA = $a->department?->unit?->name ?? '';
                $unitB = $b->department?->unit?->name ?? '';
                $unitCmp = strcmp($unitA, $unitB);
                if ($unitCmp !== 0) {
                    return $unitCmp;
                }
            }
            $deptA = $a->department?->name ?? '';
            $deptB = $b->department?->name ?? '';
            $deptCmp = strcmp($deptA, $deptB);
            if ($deptCmp !== 0) {
                return $deptCmp;
            }
            return strcmp($a->name ?? '', $b->name ?? '');
        });

        return $programs;
    }

    /**
     * Kullanıcının yetkili olduğu programları getirir, sıralar ve birden fazla birim durumunu hesaplar.
     *
     * @param User|null $user
     * @param array $conditions
     * @return array{programs: Program[], has_multiple_units: bool, department_count: int}
     * @throws Exception
     */
    public function getAuthorizedProgramsData(?User $user = null, array $conditions = ['active' => true]): array
    {
        $programs = $this->programRepository->getAuthorizedProgramsWithHierarchy($user, $conditions);

        $unitIds = array_unique(array_filter(array_map(
            fn($p) => $p->department?->unit_id ?? $p->department?->unit?->id,
            $programs
        )));
        $hasMultipleUnits = count($unitIds) > 1;

        $departmentIds = array_unique(array_filter(array_map(
            fn($p) => $p->department_id,
            $programs
        )));
        $departmentCount = count($departmentIds);

        $programs = $this->sortProgramsHierarchically($programs, $hasMultipleUnits);

        return [
            'programs' => $programs,
            'has_multiple_units' => $hasMultipleUnits,
            'department_count' => $departmentCount
        ];
    }

    /**
     * Program listesini <optgroup> (Birim), <option disabled> (Bölüm) ve <option> (Program)
     * hiyerarşisiyle girintili HTML olarak oluşturur.
     *
     * @param Program[] $programs
     * @param int|null $selectedProgramId
     * @param bool|null $hasMultipleUnits
     * @param string $emptyOptionLabel
     * @return string
     */
    public function renderProgramSelectOptions(
        array $programs,
        ?int $selectedProgramId = null,
        ?bool $hasMultipleUnits = null,
        string $emptyOptionLabel = 'Tanımlı program bulunamadı'
    ): string {
        if (empty($programs)) {
            return '<option value="">' . htmlspecialchars($emptyOptionLabel) . '</option>';
        }

        if ($hasMultipleUnits === null) {
            $unitIds = array_unique(array_filter(array_map(
                fn($p) => $p->department?->unit_id ?? $p->department?->unit?->id,
                $programs
            )));
            $hasMultipleUnits = count($unitIds) > 1;
        }

        $departmentCount = count(array_unique(array_filter(array_map(
            fn($p) => $p->department_id,
            $programs
        ))));

        $html = '';
        $currentUnit = null;
        $currentDept = null;

        foreach ($programs as $prog) {
            if ($hasMultipleUnits) {
                $unitName = $prog->department?->unit?->name ?? 'Diğer';
                $deptName = $prog->department?->name ?? '';

                if ($currentUnit !== $unitName) {
                    if ($currentUnit !== null) {
                        $html .= '</optgroup>';
                    }
                    $currentUnit = $unitName;
                    $currentDept = null;
                    $html .= '<optgroup label="' . htmlspecialchars($currentUnit) . '">';
                }

                if ($deptName !== '' && $deptName !== $currentDept) {
                    $currentDept = $deptName;
                    $html .= '<option disabled>&nbsp;&nbsp;' . htmlspecialchars($currentDept) . '</option>';
                }

                $indent = $deptName !== '' ? '&nbsp;&nbsp;&nbsp;&nbsp;' : '&nbsp;&nbsp;';
            } elseif ($departmentCount > 1) {
                $deptName = $prog->department?->name ?? 'Diğer';

                if ($currentDept !== $deptName) {
                    if ($currentDept !== null) {
                        $html .= '</optgroup>';
                    }
                    $currentDept = $deptName;
                    $html .= '<optgroup label="' . htmlspecialchars($currentDept) . '">';
                }

                $indent = '';
            } else {
                $indent = '';
            }

            $selected = ($selectedProgramId !== null && (int)$selectedProgramId === (int)$prog->id) ? ' selected' : '';
            $deptId = (int)($prog->department_id ?? 0);

            $html .= '<option value="' . $prog->id . '" data-department-id="' . $deptId . '"' . $selected . '>'
                . $indent . htmlspecialchars($prog->name ?? '')
                . '</option>';
        }

        if ($currentUnit !== null || (!$hasMultipleUnits && $currentDept !== null)) {
            $html .= '</optgroup>';
        }

        return $html;
    }
    /**
     * Yeni program oluşturur.
     *
     * @param ProgramDTO $dto Program verileri
     * @return int Oluşturulan programın ID'si
     * @throws Exception Duplicate isim veya kayıt hatası
     */
    public function saveNew(ProgramDTO $dto): int
    {
        $this->logger->debug('Yeni program ekleniyor', $this->logContext(['name' => $dto->name ?? null]));

        try {
            return Database::transaction(function () use ($dto) {
                $program = new Program();
                $program->fill($dto->toArray());
                $program->create();

                $this->logger->info('Program eklendi', $this->logContext(['id' => $program->id]));
                return $program->id;
            });
        } catch (PDOException $e) {
            if ($e->getCode() == '23000') {
                throw new Exception("Bu bölümde bu isimde bir program zaten kayıtlı. Lütfen farklı bir isim giriniz.");
            }
            throw new Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Mevcut programı günceller.
     *
     * @param Program $program Güncellenmiş Program nesnesi
     * @return int Programın ID'si
     * @throws Exception Duplicate isim veya güncelleme hatası
     */
    public function updateProgram(Program $program): int
    {
        $this->logger->debug('Program güncelleniyor', $this->logContext(['id' => $program->id]));

        try {
            return Database::transaction(function () use ($program) {
                $program->update();
                $this->logger->info('Program güncellendi', $this->logContext(['id' => $program->id]));
                return $program->id;
            });
        } catch (PDOException $e) {
            if ($e->getCode() == '23000') {
                throw new Exception("Bu bölümde bu isimde bir program zaten kayıtlı. Lütfen farklı bir isim giriniz.");
            }
            throw new Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Programı sistemden siler.
     *
     * Programa bağlı ders varsa varsayılan olarak silme reddedilir. $withLessons verilirse dersler de
     * LessonService::deleteLesson ile (birleşik sınavlardan pay ayrılarak, tüm program kayıtları temizlenerek)
     * silinir; her ders için silme yetkisi ayrıca kontrol edilir. Ders ve program silme tek işlemde yapılır:
     * herhangi bir adım başarısız olursa hiçbir şey silinmez.
     *
     * @param Program $program Silinecek program nesnesi
     * @param bool $withLessons Bağlı dersler de silinsin mi
     * @throws Exception
     */
    public function deleteProgram(Program $program, bool $withLessons = false): void
    {
        $this->logger->debug('Program siliniyor', $this->logContext(['id' => $program->id, 'with_lessons' => $withLessons]));

        /** @var Lesson[] $lessons */
        $lessons = (new Lesson())->get()->where(['program_id' => $program->id])->all();
        if (!empty($lessons) && !$withLessons) {
            throw new Exception(
                "Bu programa bağlı " . self::summarizeLessonNames($lessons) . " bulunmaktadır. Programı silmek için önce " .
                "bu dersleri silmeli, başka bir programa taşımalı ya da toplu silmede \"Bağlı dersleri de sil\" seçeneğini kullanmalısınız."
            );
        }

        foreach ($lessons as $lesson) {
            if (!Gate::check(PermissionType::DELETE->value, $lesson)) {
                throw new Exception("Programa bağlı \"{$lesson->name}\" dersini silme yetkiniz yok.");
            }
        }

        try {
            Database::transaction(function () use ($program, $lessons) {
                $lessonService = new LessonService();
                foreach ($lessons as $lesson) {
                    $lessonService->deleteLesson($lesson);
                }
                (new ScheduleService())->wipeResourceSchedules('program', $program->id);
                $program->delete();
            });

            $this->logger->info('Program başarıyla silindi', $this->logContext([
                'id' => $program->id,
                'deleted_lesson_count' => count($lessons),
            ]));
        } catch (Exception $e) {
            $this->logger->error('Program silinirken hata oluştu', $this->logContext([
                'id' => $program->id,
                'error' => $e->getMessage()
            ]));
            throw new Exception("Program silinirken bir hata oluştu: " . $e->getMessage());
        }
    }

    /**
     * Ders listesini okunur özete çevirir: "18 ders (İşyeri Uygulaması ×6, Staj ×6, İşyeri Eğitimi ×6)".
     *
     * @param Lesson[] $lessons
     */
    public static function summarizeLessonNames(array $lessons): string
    {
        $counts = array_count_values(array_map(fn($l) => (string) $l->name, $lessons));
        arsort($counts);
        $parts = [];
        foreach ($counts as $name => $count) {
            $parts[] = $count > 1 ? "{$name} ×{$count}" : $name;
        }
        return count($lessons) . ' ders (' . implode(', ', $parts) . ')';
    }

    /**
     * Birden fazla programı toplu siler.
     *
     * @param BulkDeleteDTO|array $dtoOrIds
     * @return BulkActionResultDTO
     */
    public function bulkDelete(BulkDeleteDTO|array $dtoOrIds): BulkActionResultDTO
    {
        $dto = $dtoOrIds instanceof BulkDeleteDTO ? $dtoOrIds : new BulkDeleteDTO(ids: array_map('intval', (array)$dtoOrIds));
        $this->logger->debug('Toplu program silme başlatıldı', $this->logContext(['ids' => $dto->ids]));

        $success = [];
        $failed = [];

        foreach ($dto->ids as $id) {
            try {
                $program = (new Program())->find($id);
                if (!$program) {
                    $failed[$id] = "Program bulunamadı.";
                    continue;
                }

                if (!Gate::check(PermissionType::DELETE->value, $program)) {
                    $failed[$id] = "Silme yetkiniz yok.";
                    continue;
                }

                $this->deleteProgram($program, $dto->option('with_lessons'));
                $success[] = $id;
            } catch (Exception $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        $this->logger->info('Toplu program silme tamamlandı', $this->logContext([
            'success_count' => count($success),
            'failed_count'  => count($failed)
        ]));

        return new BulkActionResultDTO(success: $success, failed: $failed);
    }

    /**
     * Birden fazla programı toplu günceller.
     *
     * @param BulkUpdateDTO|array $dtoOrIds
     * @param array<string, mixed> $fields
     * @return BulkActionResultDTO
     */
    public function bulkUpdate(BulkUpdateDTO|array $dtoOrIds, array $fields = []): BulkActionResultDTO
    {
        $dto = $dtoOrIds instanceof BulkUpdateDTO
            ? $dtoOrIds
            : new BulkUpdateDTO(ids: array_map('intval', (array)$dtoOrIds), fields: $fields);

        $this->logger->debug('Toplu program güncelleme başlatıldı', $this->logContext(['ids' => $dto->ids, 'fields' => $dto->fields]));

        $success = [];
        $failed = [];

        foreach ($dto->ids as $id) {
            try {
                $program = clone (new Program())->find($id);
                if (!$program) {
                    $failed[$id] = "Program bulunamadı.";
                    continue;
                }

                if (!Gate::check(PermissionType::UPDATE->value, $program)) {
                    $failed[$id] = "Güncelleme yetkiniz yok.";
                    continue;
                }

                $stored = clone $program;
                foreach ($dto->fields as $fieldName => $fieldValue) {
                    $program->{$fieldName} = $fieldValue === '' ? null : $fieldValue;
                }
                if (!Gate::check('relocate', $stored, $program)) {
                    $failed[$id] = "Seçilen hedefe taşıma yetkiniz yok.";
                    continue;
                }

                $this->updateProgram($program);
                $success[] = $id;
            } catch (Exception $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        $this->logger->info('Toplu program güncelleme tamamlandı', $this->logContext([
            'success_count' => count($success),
            'failed_count'  => count($failed)
        ]));

        return new BulkActionResultDTO(success: $success, failed: $failed);
    }
}
