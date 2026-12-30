<?php

namespace App\Controllers;

use App\Enums\PermissionType;
use App\Enums\UserRole;

use App\Core\Controller;
use App\Models\Lesson;
use App\Models\LessonCombination;
use App\Exceptions\AuthorizationException;
use App\Models\Program;
use App\Repositories\LessonRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\LessonAssignmentRepository;
use App\Core\Gate;

use App\Validators\LessonValidator;
use App\Services\LessonService;
use App\Middlewares\AuthMiddleware;
use App\Enums\LessonType;
use App\Validators\CombineLessonValidator;
use App\Enums\ExamType;
use App\Validators\CombineExamLessonValidator;
use App\Validators\DeleteCombineLessonValidator;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\Import\LessonImporter;
use App\Services\Import\UbsLessonParser;
use App\Services\Export\Excel\LessonAssignmentExcelExporter;
use App\Enums\ClassroomType;
use App\Core\Database;
use function App\Helpers\getSettingValue;
use function App\Helpers\getSemesterNumbers;
use function App\Helpers\getSuggestedSemesterNo;
use Exception;

class LessonController extends Controller
{
    protected string $table_name = "lessons";

    protected string $modelName = "App\Models\Lesson";

    /**
     * Dersin türünü seçmek için kullanılacak diziyi döner
     * @return string[]
     */
    public function getTypeList(): array
    {
        return LessonType::toArray();
    }

    /**
     * Yarıyıl seçimi yaparken kıllanılacak verileri dizi olarak döner
     * @return array
     */
    public function getSemesterNoList(): array
    {
        $list = [];
        for ($i = 1; $i <= 12; $i++) {
            $list[$i] = "$i. Yarıyıl";
        }
        return $list;
    }

    /**
     * @param ?int $lecturer_id Girildiğinde o kullanıcıya ait derslerin listesini döner
     * @return array
     * @throws Exception
     */
    public function getLessonsList(?int $lecturer_id = null): array
    {
        if (!is_null($lecturer_id)) {
            $asgns = (new LessonAssignmentRepository())->findActiveAssignmentsForLecturer($lecturer_id);
            return array_map(fn($a) => $a->lesson, array_filter($asgns, fn($a) => !is_null($a->lesson)));
        }
        return (new LessonRepository())->findBy([]);
    }



    /**
     * Yeni ders oluşturur (POST /ajax/lesson/add rotası için)
     */
    public function store(array $requestData): array
    {            
            $dto = (new LessonValidator())->getDTO($requestData);
            Gate::authorize(PermissionType::CREATE->value, Lesson::class, "Yeni Ders oluşturma yetkiniz yok", $dto);
            
            (new LessonService())->saveNew($dto);

            return [
                "status" => "success",
                "msg" => "Ders başarıyla oluşturuldu."
            ];
    }

    /**
     * Mevcut dersi günceller (POST /ajax/lesson/update rotası için)
     */
    public function update(array $requestData): array
    {            /** @var Lesson $lessonFromDb */
            $lessonFromDb = clone (new LessonRepository())->find((int)($requestData['id'] ?? 0));
            if (!$lessonFromDb) {
                throw new Exception("Güncellenecek ders bulunamadı.");
            }

            $currentUser = AuthMiddleware::user();
            $activeAssignment = (new LessonAssignmentRepository())->findActiveAssignmentForLesson($lessonFromDb->id);
            $isLecturerOwnLesson = Gate::allowsRole("lecturer", true)
                && $currentUser
                && $activeAssignment
                && $activeAssignment->lecturer_id == $currentUser->id;

            $dto = (new LessonValidator($isLecturerOwnLesson))->getDTO($requestData);

            (new LessonService())->updateLessonData($lessonFromDb->id, $dto, $isLecturerOwnLesson);

            return [
                "status" => "success",
                "msg" => "Ders başarıyla güncellendi."
            ];
    }

    /**
     * Dersi siler (POST /ajax/lesson/delete rotası için)
     */
    public function destroy(array $requestData): array
    {            if (empty($requestData['id'])) {
                throw new Exception("Silinecek ders ID'si belirtilmedi.");
            }

            $lesson = clone (new LessonRepository())->find($requestData['id']);
            if (!$lesson) {
                throw new Exception("Silinecek ders bulunamadı.");
            }

            Gate::authorize(PermissionType::DELETE->value, $lesson, "Ders silme yetkiniz yok");

            (new LessonService())->deleteLesson($lesson);

            return [
                "status" => "success",
                "msg" => "Ders başarıyla silindi."
            ];
    }


    /**
     * Birleştirme (veya bağ kaldırma) yetkisini kontrol eder: verilen derslerden en az biri kullanıcının
     * birleştirme kapsamında olmalıdır (#134). Böylece bölüm başkanı kendi dersini veya kendi hocasının
     * dersini başka bölümdeki bir dersle birleştirebilir.
     *
     * @return Lesson[] Kullanıcının kapsamı dışında kalan dersler (programları bu işlemle değişebilir)
     * @throws Exception
     */
    private function authorizeCombineLessons(string $message, string $semester, string $academicYear, int ...$lessonIds): array
    {
        Gate::authorize('combine', Lesson::class, $message);
        // Hoca ve hocanın bağlantıları işlemin dönemine göre belirlenir
        $period = [
            'semester' => $semester ?: getSettingValue('semester'),
            'academic_year' => $academicYear ?: getSettingValue('academic_year'),
        ];
        $inScope = false;
        $outOfScope = [];
        foreach (array_unique(array_filter($lessonIds)) as $lessonId) {
            $lesson = (new Lesson())->where(['id' => $lessonId])->with(['department'])->first()
                ?: throw new Exception("Ders bulunamadı");
            if (Gate::check('combine', $lesson, $period)) {
                $inScope = true;
            } else {
                $outOfScope[] = $lesson;
            }
        }
        if (!$inScope) {
            throw new AuthorizationException($message);
        }
        return $outOfScope;
    }

    /**
     * Kullanıcının kapsamı dışındaki bir dersi etkileyen birleştirme işlemini kayda geçirir.
     *
     * @param Lesson[] $outOfScopeLessons
     */
    private function logOutOfScopeCombine(string $action, array $outOfScopeLessons, array $context = []): void
    {
        if (empty($outOfScopeLessons)) {
            return;
        }
        $this->logger()->info("Başka bölümün dersini etkileyen birleştirme işlemi: $action", $this->logContext($context + [
            'out_of_scope_lessons' => array_map(fn(Lesson $l) => [
                'lesson_id' => $l->id,
                'lesson' => $l->getFullName(addCode: true),
                'department_id' => $l->department_id,
            ], $outOfScopeLessons),
        ]));
    }

    /**
     * Alt dersin verilen türdeki (ders veya sınav türü) birleştirmesinde bağlı olduğu üst dersin ID'si.
     */
    private function findCombinationParentId(int $childId, string $type, string $semester, string $academicYear): ?int
    {
        $link = (new LessonCombination())->get()->where([
            'child_lesson_id' => $childId,
            'type' => $type,
            'semester' => $semester,
            'academic_year' => $academicYear,
        ])->first();
        return $link ? (int) $link->parent_lesson_id : null;
    }

    /**
     * Ders birleştirme önizleme — DB değişikliği yapmaz.
     */
    public function previewCombine(array $requestData): array
    {
        $dto = (new CombineLessonValidator())->getDTO($requestData);
        $this->authorizeCombineLessons("Ders birleştirme yetkiniz yok", $dto->semester, $dto->academicYear, $dto->parentId, $dto->childId);
        return (new LessonService())->previewCombineLesson($dto);
    }

    /**
     * @throws Exception
     */
    public function combine(array $requestData): array
    {
        $dto = (new CombineLessonValidator())->getDTO($requestData);
        $outOfScope = $this->authorizeCombineLessons("Ders birleştirme yetkiniz yok", $dto->semester, $dto->academicYear, $dto->parentId, $dto->childId);

        if (!$dto->parentId || !$dto->childId) {
            throw new Exception("Birleştirmek için dersler belirtilmemiş");
        }

        $warnings = (new LessonService())->combineLesson($dto);
        $this->logOutOfScopeCombine('ders birleştirme', $outOfScope, [
            'parent_lesson_id' => $dto->parentId,
            'child_lesson_id' => $dto->childId,
        ]);

        return [
            "msg"      => $this->messageWithWarnings("Dersler Başarıyla birleştirildi.", $warnings),
            "status"   => "success",
            "redirect" => "self"
        ];
    }

    /**
     * @throws Exception
     */
    public function deleteParentLesson(array $requestData): array
    {
        $requestData['type'] = 'lesson';
        $dto = (new DeleteCombineLessonValidator())->getDTO($requestData);

        if (empty($dto->id)) {
            throw new Exception("Bağlantısı silinecek dersin id numarası belirtilmemiş");
        }
        // Bağ, alt dersin veya üst dersin tarafından kaldırılabilir
        $parentId = $this->findCombinationParentId($dto->id, 'lesson', $dto->semester, $dto->academicYear);
        $outOfScope = $this->authorizeCombineLessons("Ders birleştirmesi kaldırma yetkiniz yok", $dto->semester, $dto->academicYear, $dto->id, (int) $parentId);

        (new LessonService())->deleteParentLesson($dto);
        $this->logOutOfScopeCombine('ders birleştirmesi kaldırma', $outOfScope, [
            'parent_lesson_id' => $parentId,
            'child_lesson_id' => $dto->id,
        ]);

        return [
            "msg" => "Ders birleştirmesi başarıyla kaldırıldı.",
            "status" => "success",
            "redirect" => "self"
        ];
    }

    /**
     * Sınav birleştirme — farklı hocaların derslerini sınav için birleştirir.
     * @throws Exception
     */
    public function combineExamLesson(array $requestData): array
    {
        $dto = (new CombineExamLessonValidator())->getDTO($requestData);
        $outOfScope = $this->authorizeCombineLessons("Sınav birleştirme yetkiniz yok", $dto->semester, $dto->academicYear, $dto->parentId, $dto->childId);

        if (empty($dto->parentId) || empty($dto->childId)) {
            throw new Exception("Birleştirmek için dersler belirtilmemiş");
        }

        ['combined' => $combined, 'warnings' => $warnings] = (new LessonService())->combineExamLessons($dto);
        foreach ($combined as $examType) {
            $this->logOutOfScopeCombine('sınav birleştirme', $outOfScope, [
                'parent_lesson_id' => $dto->parentId,
                'child_lesson_id' => $dto->childId,
                'exam_type' => $examType->value,
            ]);
        }
        $labels = implode(' ve ', array_map(fn(ExamType $type) => $type->label(), $combined));

        return [
            "msg"      => "{$labels} için sınavlar başarıyla birleştirildi.",
            "warnings" => $warnings,
            "status"   => "success",
            "redirect" => "self"
        ];
    }

    /**
     * Birleştirme sonucunda kullanıcıya bildirilecek uyarıları (kök derse yönlendirme vb.) mesaja ekler.
     *
     * @param string[] $warnings
     */
    private function messageWithWarnings(string $message, array $warnings): string
    {
        return $warnings ? $message . ' Dikkat: ' . implode(' ', $warnings) : $message;
    }

    /**
     * Sınav birleştirme bağlantısını kaldırır.
     */
    public function deleteExamParentLesson(array $requestData): array
    {
        $requestData['type'] = 'exam';
        $dto = (new DeleteCombineLessonValidator())->getDTO($requestData);

        if (empty($dto->id)) {
            throw new Exception("Bağlantısı silinecek dersin id numarası belirtilmemiş");
        }
        // Gruplu derslerde sınav bağı ilk grupta tutulur: 2. grup üzerinden gelen istekte ders koduyla ilk grup
        // bulunur ve işlem onunla yapılır (servis de aynı şekilde ilk gruba çevirir).
        $lesson = (new Lesson())->find($dto->id) ?: throw new Exception("Sınav ebeveyni silinecek ders bulunamadı");
        $examLessonId = (int) $lesson->getExamGroupLessons()[0]->id;

        // Bağ, alt dersin veya o türdeki üst dersin tarafından kaldırılabilir
        $parentId = $dto->examType
            ? $this->findCombinationParentId($examLessonId, $dto->examType->value, $dto->semester, $dto->academicYear)
            : null;
        $outOfScope = $this->authorizeCombineLessons("Sınav birleştirmesi kaldırma yetkiniz yok", $dto->semester, $dto->academicYear, $examLessonId, (int) $parentId);
        (new LessonService())->deleteExamParentLesson($dto);
        $this->logOutOfScopeCombine('sınav birleştirmesi kaldırma', $outOfScope, [
            'parent_lesson_id' => $parentId,
            'child_lesson_id' => $examLessonId,
            'exam_type' => $dto->examType?->value,
        ]);

        return [
            "msg"      => ($dto->examType?->label() ?? 'Sınav') . " birleştirmesi başarıyla kaldırıldı.",
            "status"   => "success",
            "redirect" => "self"
        ];
    }

    /**
     * Excel dosyasından dersleri içe aktarır
     * @param array $files Yüklenen dosyalar
     * @param array $requestData Ek veriler
     * @return array
     */
    public function importLessons(array $files, array $requestData): array
    {
        Gate::authorize(PermissionType::CREATE->value, Lesson::class, "Ders içe aktarma yetkiniz yok.");

        $uploadedFile = $this->validateUploadedFile($files);

        $spreadsheet = IOFactory::load($uploadedFile['tmp_name']);
        $importer    = new LessonImporter($spreadsheet, $requestData);
        $result      = $importer->import();

        return [
            'status'         => "success",
            'msg'            => sprintf(
                "%d Ders oluşturuldu,%d Ders güncellendi. %d hatalı kayıt var",
                $result['added'], $result['updated'], $result['errorCount']
            ),
            'errors'         => $result['errors'],
            'addedLessons'   => $result['addedLessons'],
            'updatedLessons' => $result['updatedLessons']
        ];
    }

    /**
     * Seçilen programa ve döneme ait dersleri hoca atamalarıyla birlikte döner.
     *
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function getProgramLessonsForAssignment(array $requestData): array
    {
        $programId = (int)($requestData['program_id'] ?? 0);
        $semester = trim((string)($requestData['semester'] ?? ''));
        $academicYear = trim((string)($requestData['academic_year'] ?? ''));

        if ($programId <= 0 || empty($semester) || empty($academicYear)) {
            throw new Exception("Program, dönem ve akademik yıl seçilmelidir.");
        }

        /** @var Program|null $program */
        $program = (new ProgramRepository())->find($programId);
        if (!$program) {
            throw new Exception("Program bulunamadı.");
        }

        Gate::authorize(PermissionType::VIEW->value, $program, "Bu programın derslerini görme yetkiniz yok.");

        $programRepo   = new ProgramRepository();
        $totalSemesters = $programRepo->getProgramTotalSemesters($programId);
        $validSemesters = getSemesterNumbers($semester, $totalSemesters, true);

        $lessons = (new LessonService())->getLessonsByProgramAndPeriod($programId, $semester, $academicYear, $totalSemesters);

        $data = array_map(function (Lesson $lesson) use ($semester, $totalSemesters) {
            $suggestedSemesterNo = getSuggestedSemesterNo((int)$lesson->semester_no, $semester, $totalSemesters);

            return [
                'id'                   => $lesson->id,
                'code'                 => $lesson->code,
                'group_no'             => $lesson->group_no,
                'name'                 => $lesson->name,
                'semester_no'          => $suggestedSemesterNo,
                'type'                 => $lesson->type,
                'type_name'            => $lesson->getTypeName(),
                'size'                 => $lesson->size ?? 0,
                'hours'                => $lesson->hours,
                'lecturer_id'          => $lesson->lecturer?->id ?? null,
                'lecturer_name'        => $lesson->lecturer?->getFullName() ?? null,
                'classroom_type'       => $lesson->classroom_type,
                'classroom_type_name'  => $lesson->getClassroomTypeName(),
                'building_id'          => $lesson->building_id,
                'building_name'        => $lesson->building?->name ?? '—'
            ];
        }, $lessons);

        usort($data, function ($a, $b) {
            if ($a['semester_no'] !== $b['semester_no']) {
                return $a['semester_no'] <=> $b['semester_no'];
            }
            return strcmp((string)$a['code'], (string)$b['code']);
        });

        return [
            'status'          => 'success',
            'lessons'         => $data,
            'valid_semesters' => $validSemesters
        ];
    }

    /**
     * Program derslerini Excel olarak dışa aktarır.
     *
     * @param array $requestData
     * @return void
     * @throws Exception
     */
    public function exportLessonAssignments(array $requestData): void
    {
        $programId = (int)($requestData['program_id'] ?? 0);
        $semester = trim((string)($requestData['semester'] ?? ''));
        $academicYear = trim((string)($requestData['academic_year'] ?? ''));

        if ($programId <= 0 || empty($semester) || empty($academicYear)) {
            throw new Exception("Program, dönem ve akademik yıl seçilmelidir.");
        }

        /** @var Program|null $program */
        $program = (new ProgramRepository())->find($programId);
        if (!$program) {
            throw new Exception("Program bulunamadı.");
        }

        Gate::authorize(PermissionType::VIEW->value, $program, "Bu programın derslerini dışa aktarma yetkiniz yok.");

        $showClassroomType = filter_var($requestData['show_classroom_type'] ?? $requestData['include_classroom_type'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $showBuilding = filter_var($requestData['show_building'] ?? $requestData['include_building'] ?? true, FILTER_VALIDATE_BOOLEAN);

        (new LessonAssignmentExcelExporter())->export(
            $programId,
            $semester,
            $academicYear,
            $showClassroomType,
            $showBuilding
        );
    }

    /**
     * Kullanıcının yetkili olduğu tüm programların ders görevlendirmelerini tek bir Excel dosyasında dışa aktarır.
     *
     * @param array $requestData
     * @return void
     * @throws Exception
     */
    public function exportAllLessonAssignments(array $requestData): void
    {
        $semester = trim((string)($requestData['semester'] ?? ''));
        $academicYear = trim((string)($requestData['academic_year'] ?? ''));

        if (empty($semester) || empty($academicYear)) {
            throw new Exception("Dönem ve akademik yıl seçilmelidir.");
        }

        Gate::authorizeRole(UserRole::DepartmentHead->value, false, "Tüm programların ders atamalarını dışa aktarma yetkiniz yok.");

        $currentUser = AuthMiddleware::user();
        if (!$currentUser) {
            throw new Exception("Oturum açmış kullanıcı bulunamadı.");
        }

        $programRepo = new ProgramRepository();
        if ($currentUser->role === UserRole::DepartmentHead->value && !empty($currentUser->department_id)) {
            $programs = $programRepo->getAuthorized('view', ['department_id' => $currentUser->department_id, 'active' => true], ['department']);
        } else {
            $programs = $programRepo->getAuthorized('view', ['active' => true], ['department']);
        }

        if (empty($programs)) {
            throw new Exception("Dışa aktarılacak yetkili program bulunamadı.");
        }

        $programIds = array_map(fn(Program $p) => (int)$p->id, $programs);

        $showClassroomType = filter_var($requestData['show_classroom_type'] ?? $requestData['include_classroom_type'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $showBuilding = filter_var($requestData['show_building'] ?? $requestData['include_building'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $customFileName = null;
        if ($currentUser->role === UserRole::DepartmentHead->value && !empty($programs[0]->department?->name)) {
            $customFileName = sprintf('%s_%s_%s_Tum_Programlar_Ders_Görevlendirme_Listesi.xlsx', $academicYear, $semester, $programs[0]->department->name);
        }

        (new LessonAssignmentExcelExporter())->exportMultiple(
            $programIds,
            $semester,
            $academicYear,
            $showClassroomType,
            $showBuilding,
            $customFileName
        );
    }

    /**
     * Tek bir dersin mevcudunu, saatini ve hoca atamasını günceller.
     *
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function updateAssignment(array $requestData): array
    {
        $requestData = $this->keepRegisteredSemesterNo($requestData);
        $dto = (new LessonValidator(isAssignmentUpdate: true))->getDTO($requestData);

        // Kimin hangi alanı değiştirebileceğini updateLessonData denetler
        (new LessonService())->updateLessonData((int)$dto->id, $dto, false);

        return [
            'status' => 'success',
            'msg' => 'Ders ataması başarıyla kaydedildi.'
        ];
    }

    /**
     * Başka dönemin ataması yapılırken sayfanın önerdiği yarıyılın (Bahar: 3 -> 4, Güz: 4 -> 3) derse yazılmasını önler.
     * Yarıyıl dersin kendisinde tutulur; değişirse ders etkin dönemin programından ve uygun ders listesinden çıkar.
     * Etkin dönemin atamasında ya da kullanıcı öneriden farklı bir yarıyıl seçtiğinde gönderilen değer geçerlidir.
     */
    private function keepRegisteredSemesterNo(array $requestData): array
    {
        $activeSemester = getSettingValue('semester');
        $activeYear = getSettingValue('academic_year');
        $semester = trim((string)($requestData['semester'] ?? '')) ?: $activeSemester;
        $academicYear = trim((string)($requestData['academic_year'] ?? '')) ?: $activeYear;
        if (empty($requestData['semester_no']) || ($semester === $activeSemester && $academicYear === $activeYear)) {
            return $requestData;
        }

        /** @var Lesson|null $lesson */
        $lesson = (new LessonRepository())->find((int)($requestData['id'] ?? 0));
        if ($lesson?->program_id && $lesson->semester_no) {
            $totalSemesters = (new ProgramRepository())->getProgramTotalSemesters((int)$lesson->program_id);
            if ((int)$requestData['semester_no'] === getSuggestedSemesterNo((int)$lesson->semester_no, $semester, $totalSemesters)) {
                $requestData['semester_no'] = (int)$lesson->semester_no;
            }
        }

        return $requestData;
    }

    /**
     * Birden fazla dersin atamasını toplu kaydeder.
     *
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function bulkUpdateAssignments(array $requestData): array
    {
        $assignments = $requestData['assignments'] ?? [];
        if (!is_array($assignments)) {
            throw new Exception("Geçersiz veri formatı.");
        }

        $semester = trim((string)($requestData['semester'] ?? getSettingValue('semester')));
        $academicYear = trim((string)($requestData['academic_year'] ?? getSettingValue('academic_year')));

        $updatedCount = 0;
        foreach ($assignments as $item) {
            $item['semester'] = $semester;
            $item['academic_year'] = $academicYear;
            $this->updateAssignment($item);
            $updatedCount++;
        }

        return [
            'status' => 'success',
            'msg' => "{$updatedCount} ders ataması başarıyla kaydedildi."
        ];
    }

    /**
     * Yüklenen UBS Excel/CSV dosyasını seçilen program için analiz eder ve ders listesini döner.
     * Desteklenen format: .xlsx, .xls, .csv
     *
     * @param array $files
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function parseUbsLessons(array $files, array $requestData): array
    {
        $programId = (int)($requestData['program_id'] ?? 0);
        $semester = trim((string)($requestData['semester'] ?? getSettingValue('semester')));
        $academicYear = trim((string)($requestData['academic_year'] ?? getSettingValue('academic_year')));

        if ($programId <= 0) {
            throw new Exception("Lütfen bir program seçiniz.");
        }

        $program = (new ProgramRepository())->find($programId);
        if (!$program) {
            throw new Exception("Seçilen program bulunamadı.");
        }

        Gate::authorize(PermissionType::LIST->value, Lesson::class, "Dersleri inceleme yetkiniz yok.");

        $fileKey = isset($files['importFile']) ? 'importFile' : 'file';
        $uploadedFile = $this->validateUploadedFile($files, $fileKey, ['xlsx', 'xls', 'csv']);

        $spreadsheet = UbsLessonParser::loadSpreadsheet($uploadedFile['tmp_name'], $uploadedFile['name'] ?? null);
        $parser = new UbsLessonParser();
        $result = $parser->parse($spreadsheet, $programId, $semester, $academicYear);

        return [
            'status' => 'success',
            'data'   => $result,
        ];
    }

    /**
     * UBS tablosundan gelen tek bir dersi kaydeder veya günceller.
     *
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function saveUbsLessonItem(array $data): array
    {
        return (new LessonService())->saveUbsLessonItem($data);
    }

    /**
     * UBS tablosundaki tüm veya seçili dersleri topluca kaydeder.
     *
     * @param array $requestData
     * @return array
     * @throws Exception
     */
    public function bulkSaveUbsLessons(array $requestData): array
    {
        return (new LessonService())->bulkSaveUbsLessons($requestData);
    }
}
