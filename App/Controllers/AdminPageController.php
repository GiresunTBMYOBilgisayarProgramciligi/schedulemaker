<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\AssetManager;
use App\Core\Csrf;
use App\Core\Gate;
use App\Core\Mailer;
use App\Core\View;
use App\Exceptions\AuthorizationException;
use App\Middlewares\AuthMiddleware;
use App\Models\Classroom;
use App\Models\Department;
use App\Models\Lesson;
use App\Models\Program;
use App\Models\User;
use App\Models\Unit;
use App\Models\Building;
use App\Models\Setting;
use App\Repositories\ClassroomRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\UserRepository;
use App\Repositories\LessonRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\UnitRepository;
use App\Repositories\BuildingRepository;
use App\Repositories\LessonAssignmentRepository;
use App\Services\Assistant\AiSettingService;
use App\Services\Assistant\AssistantService;
use App\Services\LogReaderService;

use App\Enums\ClassroomType;
use App\Enums\LessonType;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Enums\UnitType;
use App\Enums\UserRole;
use App\Enums\PermissionType;
use App\DTOs\ExamAnalysisFilterDTO;
use App\Services\Schedule\ExamAnalysisService;
use App\Validators\Schedule\ExamAnalysisFilterValidator;
use App\Services\Schedule\SchedulePublishService;
use App\Services\MailQueueService;
use App\Services\Notification\NotificationService;
use App\Services\ProgramService;
use App\Services\UserService;
use App\Services\BuildingService;
use App\Services\SettingsService;
use function App\Helpers\getSettingValue;
use Exception;

class AdminPageController extends Controller
{
    /**
     * Dashboard ana sayfası için role göre özelleştirilmiş veri hazırlar.
     *
     * @throws Exception
     */
    public function getIndexPageData(User $currentUser, AssetManager $assetManager): array
    {
        $assetManager->addCss("/assets/css/schedule.css");
        $assetManager->addJs("/assets/js/exportSchedule.js");
        $assetManager->addJs("/assets/js/admin/ScheduleCard.js");
        $assetManager->addJs("/assets/js/admin/initializeScheduleCards.js");
        $assetManager->addJs("/assets/js/scheduleView.js");
        $assetManager->addJs("/assets/js/getSchedule.js");

        $dashboardRole = match(true) {
            Gate::allowsRole('submanager')                                                                         => 'admin',
            Gate::allowsRole('secretary')                                                                          => 'secretary',
            $currentUser->role === UserRole::PayrollOfficer->value                                                 => 'payroll_officer',
            $currentUser->role === UserRole::DepartmentHead->value && !is_null($currentUser->department_id)        => 'dept_head',
            Gate::allowsRole('lecturer', true)                                                                     => 'lecturer',
            default                                                                                                => 'user',
        };

        // Ortak veri
        $view_data = [
            "page_title"    => "Anasayfa",
            "dashboardRole" => $dashboardRole,
        ];

        // --- Yönetici grubu (admin / manager / submanager) ---
        if (Gate::allowsRole('submanager')) {
            $view_data['stats'] = [
                'units'      => (new UnitRepository())->count(),
                'academics'  => (new UserRepository())->getAcademicCount(),
                'classrooms' => (new ClassroomRepository())->count(),
                'lessons'    => (new LessonRepository())->count(),
                'departments'=> (new DepartmentRepository())->count(),
                'programs'   => (new ProgramRepository())->count(),
            ];
            $view_data['recentLogs']   = $currentUser->role === UserRole::Admin->value ? (new LogReaderService())->getRecent(10) : [];
            $view_data["programs"]     = (new ProgramRepository())->getAuthorized('view', ['active' => true], ['lecturers', 'lessons', 'department' => ['with' => ['chairperson', 'unit']]]);
            $view_data["units"]        = (new UnitRepository())->getAuthorized('view', ['active' => true]);
            $view_data["departments"]  = (new DepartmentRepository())->getAuthorized('view', [], ["chairperson", "unit"]);

        // --- Sekreter ---
        } elseif (Gate::allowsRole('secretary')) {
            $unitId = $currentUser->unit_id;
            $view_data['stats'] = [
                'classrooms' => $unitId ? (new ClassroomRepository())->countByUnit($unitId) : (new ClassroomRepository())->count(),
                'buildings'  => $unitId ? (new BuildingRepository())->count(['unit_id' => $unitId]) : (new BuildingRepository())->count(),
            ];

        // --- Mutemet (Payroll Officer) ---
        } elseif ($currentUser->role === UserRole::PayrollOfficer->value) {
            $departments = (new DepartmentRepository())->getAuthorized('view', ['active' => true]);
            $programs    = (new ProgramRepository())->getAuthorized('view', ['active' => true]);
            $academics   = (new UserRepository())->getAuthorized('view', ['role' => ['in' => UserRole::getAcademicRoles()]]);
            $lessons     = (new LessonRepository())->getAuthorized('view');

            $view_data['stats'] = [
                'departments' => count($departments),
                'programs'    => count($programs),
                'academics'   => count($academics),
                'lessons'     => count($lessons),
            ];
            $view_data['departments'] = $departments;
            $view_data['programs']    = $programs;
            $view_data['units']       = (new UnitRepository())->getAuthorized('view', ['active' => true]);

        // --- Bölüm Başkanı (sadece department_head rolü) ---
        } elseif ($currentUser->role === UserRole::DepartmentHead->value && !is_null($currentUser->department_id)) {
            $department = (new DepartmentRepository())->findDepartmentWithDetails($currentUser->department_id);
            $view_data['department']  = $department;
            $view_data['stats'] = [
                'programs'  => $department ? count($department->programs ?? []) : 0,
                'academics' => $department ? count($department->users ?? []) : 0,
                'lessons'   => $department ? count($department->lessons ?? []) : 0,
            ];
            // Bölüm başkanının ders programı
            try {
                $view_data["scheduleHTML"] = (new ScheduleController())->getSchedulesHTML(
                    ['owner_type' => OwnerType::USER->value, 'owner_id' => $currentUser->id, 'type' => 'lesson'], true
                );
            } catch (\Throwable $e) {
                $view_data["scheduleHTML"] = "<div class='alert alert-warning m-3'><i class='bi bi-exclamation-triangle me-2'></i>Ders programı yüklenemedi.</div>";
            }

            // Sınav programları (her exam tipi için)
            $view_data['examScheduleHTMLs'] = $this->getUserExamScheduleHTMLs($currentUser);

        // --- Akademisyen / Araştırma Görevlisi ---
        } else {
            // Kişisel ders programı
            try {
                $view_data["scheduleHTML"] = (new ScheduleController())->getSchedulesHTML(
                    ['owner_type' => OwnerType::USER->value, 'owner_id' => $currentUser->id, 'type' => 'lesson'], true
                );
            } catch (\Throwable $e) {
                $view_data["scheduleHTML"] = "<div class='alert alert-warning m-3'><i class='bi bi-exclamation-triangle me-2'></i>Ders programı yüklenemedi.</div>";
            }

            // Sınav programları (her exam tipi için)
            $view_data['examScheduleHTMLs'] = $this->getUserExamScheduleHTMLs($currentUser);

            // Haftalık ders yükü (saat toplamı) - Yeni atama sistemi ile
            $currentUser->lessons = (new UserRepository())->getActiveLessons($currentUser);

            $view_data['stats'] = [
                'lesson_count' => $currentUser->getLessonCount(),
                'weekly_hours' => $currentUser->getWeeklyHours(),
            ];
            $view_data['myLessons'] = $currentUser->lessons;
        }



        return $view_data;
    }

    /**
     * Kullanıcının her sınav tipi için sınav programı HTML'ini döndürür.
     * Yüklenemeyen tip için uyarı mesajı yer alır.
     *
     * @return array<string, string> ExamType değeri => HTML
     */
    private function getUserExamScheduleHTMLs(User $user): array
    {
        $htmls = [];
        foreach (ExamType::cases() as $examType) {
            try {
                $htmls[$examType->value] = (new ScheduleController())->getSchedulesHTML(
                    ['owner_type' => OwnerType::USER->value, 'owner_id' => $user->id, 'type' => $examType->value], true
                );
            } catch (\Throwable $e) {
                $htmls[$examType->value] = "<div class='alert alert-warning m-3'><i class='bi bi-exclamation-triangle me-2'></i>Sınav programı yüklenemedi.</div>";
            }
        }
        return $htmls;
    }

    /**
     * Sınav analizleri sayfası birim/bölüm filtresini kullanıcının yetkisiyle sınırlar.
     * Yetkisiz birim/bölüm null'a düşer. Dönem, yıl ve sınav tipi ExamAnalysisFilterValidator tarafından doğrulanır.
     *
     * @param Unit[] $authorizedUnits
     * @param Department[] $authorizedDepartments
     */
    private function authorizeExamAnalysisFilters(ExamAnalysisFilterDTO $dto, array $authorizedUnits, array $authorizedDepartments): ExamAnalysisFilterDTO
    {
        $unitId = $dto->unit_id;
        if (!in_array($unitId, array_map(fn($u) => (int)$u->id, $authorizedUnits), true)) {
            $unitId = null;
        }

        $departmentId = $dto->department_id;
        $department = null;
        foreach ($authorizedDepartments as $dept) {
            if ((int)$dept->id === $departmentId) {
                $department = $dept;
                break;
            }
        }
        // Bölüm, seçili birime ait değilse yok sayılır
        if (!$department || ($unitId && (int)$department->unit_id !== $unitId)) {
            $departmentId = null;
        }

        return $dto->withScope($unitId, $departmentId);
    }

    /**
     * Sınav görevi istatistiklerinden özet değerlerini hesaplar.
     *
     * @param array $stats UserRepository::getExamDutyStats() çıktısı
     * @return array{total:int, assigned_count:int, unassigned_count:int, average:float, max:int}
     */
    private function summarizeExamDutyStats(array $stats): array
    {
        $totals = array_column($stats, 'total');
        $assignedCount = count(array_filter($totals));
        $total = array_sum($totals);

        return [
            'total'            => $total,
            'assigned_count'   => $assignedCount,
            'unassigned_count' => count($totals) - $assignedCount,
            'average'          => $assignedCount ? round($total / $assignedCount, 1) : 0.0,
            'max'              => $totals ? max($totals) : 0,
        ];
    }

    /**
     * Sınav analizleri sayfası: gözetmenlik dağılımı, sınıf düzeyi çakışmaları, günlük sınav sınırı aşımları ve sınav programı tamamlanmamış dersler.
     *
     * @param array $filters ['academic_year', 'semester', 'exam_type', 'unit_id', 'department_id']
     * @throws AuthorizationException
     * @throws Exception
     */
    public function getExamAnalysisPageData(User $currentUser, AssetManager $assetManager, array $filters = []): array
    {
        if (!Gate::allowsRole('submanager')) {
            throw new AuthorizationException("Sınav analizlerini görme yetkiniz yok", [], 403);
        }

        // exportschedule asset grubu: birim → bölüm seçimi için formEvents.js + TomSelect
        $assetManager->loadPageAssets('exportschedule');
        $assetManager->addCss("/assets/css/examanalysis.css");

        $units = (new UnitRepository())->getAuthorized('view', ['active' => true]);
        $departments = (new DepartmentRepository())->getAuthorized('view', []);
        $filter = $this->authorizeExamAnalysisFilters((new ExamAnalysisFilterValidator())->getDTO($filters), $units, $departments);

        // Sınav tipi seçilmediyse tüm sınav tipleri analiz edilir
        $examTypes = $filter->examTypes();
        $programIds = $this->filterExamAnalysisProgramIds($filter, $departments);
        $analysis = new ExamAnalysisService();
        $examDutyStats = (new UserRepository())->getExamDutyStats(
            $filter->semester, $filter->academic_year, $filter->unit_id, $filter->department_id, onlyTypes: $examTypes
        );
        $perType = fn(callable $analyze) => $this->mergeExamAnalysisByType(array_combine(
            array_map(fn(ExamType $t) => $t->value, $examTypes),
            array_map($analyze, $examTypes)
        ));

        return [
            "page_title"        => "Sınav Analizleri",
            "units"             => $units,
            "filters"           => $filter->toArray(),
            "examTypes"         => ExamType::cases(),
            "analyzedExamTypes" => $examTypes,
            "examDutyStats"     => $examDutyStats,
            "examDutySummary"   => $this->summarizeExamDutyStats($examDutyStats),
            "classOverlaps"     => $perType(fn(ExamType $t) => $analysis->classOverlaps($t, $filter->semester, $filter->academic_year, $programIds)),
            "dailyLimit"        => $perType(fn(ExamType $t) => $analysis->dailyLimitViolations($t, $filter->semester, $filter->academic_year, $programIds)),
            "incompleteLessons" => $perType(fn(ExamType $t) => $analysis->incompleteLessons($t, $filter->semester, $filter->academic_year, $programIds)),
        ];
    }

    /**
     * Sınav tipi başına üretilen analiz sonuçlarını tek sonuçta birleştirir.
     * Sayaçlar toplanır (günlük sınır 'max' türe göre değiştiğinden birleşik sonuca alınmaz), program listeleri sınav tipi sırasıyla
     * art arda eklenir ve her programa 'exam_type' (ExamType değeri) yazılır.
     * 'affected_program_count' sorun çıkan farklı program sayısıdır.
     *
     * @param array<string, array> $results ExamType değeriyle anahtarlanmış ExamAnalysisService çıktıları
     */
    private function mergeExamAnalysisByType(array $results): array
    {
        $merged = ['programs' => []];
        foreach ($results as $type => $result) {
            foreach ($result as $key => $value) {
                if ($key === 'programs') {
                    foreach ($value as $program) {
                        $merged['programs'][] = $program + ['exam_type' => $type];
                    }
                } elseif ($key === 'max') {
                    continue;
                } elseif (is_int($value)) {
                    $merged[$key] = ($merged[$key] ?? 0) + $value;
                } elseif (!array_key_exists($key, $merged)) {
                    $merged[$key] = $value;
                }
            }
        }
        $merged['affected_program_count'] = count(array_unique(array_column($merged['programs'], 'program_id')));

        return $merged;
    }

    /**
     * Kullanıcının görebildiği aktif programlardan birim/bölüm filtresine uyanların kimliklerini döner.
     *
     * @param Department[] $authorizedDepartments
     * @return int[]
     */
    private function filterExamAnalysisProgramIds(ExamAnalysisFilterDTO $filter, array $authorizedDepartments): array
    {
        $departmentUnits = [];
        foreach ($authorizedDepartments as $department) {
            $departmentUnits[(int)$department->id] = (int)$department->unit_id;
        }

        $programIds = [];
        foreach ((new ProgramRepository())->getAuthorized('view', ['active' => true]) as $program) {
            $departmentId = (int)$program->department_id;
            if ($filter->department_id && $departmentId !== $filter->department_id) {
                continue;
            }
            if ($filter->unit_id && ($departmentUnits[$departmentId] ?? null) !== $filter->unit_id) {
                continue;
            }
            $programIds[] = (int)$program->id;
        }

        return $programIds;
    }

    public function getListUsersPageData(User $currentUser, AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, User::class, "Kullanıcı listesini görme yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        $view_data = [
            "page_title" => "Kullanıcı Listesi",
        ];

        $view_data['unitOptions'] = array_map(fn($u) => ['value' => $u->id, 'label' => $u->name], (new UnitRepository())->findAll());
        $view_data['deptOptions'] = array_map(fn($d) => ['value' => $d->id, 'label' => $d->name], (new DepartmentRepository())->findAll());
        $view_data['progOptions'] = array_map(fn($p) => ['value' => $p->id, 'label' => $p->name], (new ProgramRepository())->findAll());
        $view_data['roleOptions'] = array_map(fn($r) => ['value' => $r->value, 'label' => $r->getLabel()], UserRole::cases());
        if ($currentUser->role == "department_head") {
            $view_data['users'] = (new UserRepository())->getUsersForDepartmentHead($currentUser->department_id);
        } else {
            $view_data['users'] = (new UserRepository())->getAuthorized('view', [], ['department', 'program', 'unit']);
        }
        return $view_data;
    }

    /**
     * @throws Exception
     */
    public function getAddUserPageData(AssetManager $assetManager, ?int $department_id = null, ?int $program_id = null): array
    {
        if ($department_id) {
            $department = (new Department())->find($department_id) ?: throw new Exception("Bölüm Bulunamadı");
            Gate::authorize(PermissionType::UPDATE->value, $department, "Bu bölüme yeni kullanıcı ekleme yetkiniz yok");
        }
        if ($program_id) {
            $program = (new Program())->find($program_id) ?: throw new Exception("Program bulunamadı");
            Gate::authorize(PermissionType::UPDATE->value, $program, "Bu programa yeni kullanıcı ekleme yetkiniz yok");
        }
        if (!(isset($department) or isset($program))) {
            Gate::authorize(PermissionType::CREATE->value, User::class, "Yeni kullanıcı ekleme yetkiniz yok");
        }
        $assetManager->loadPageAssets('formpages');
        return [
            "page_title" => "Kullanıcı Ekle",
            "units" => (new UnitRepository())->getAuthorized('view'),
            "departments" => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "department_id" => $department_id,
            "program_id" => $program_id,
            "programs" => (new ProgramRepository())->getActiveProgramsWithDetails()
        ];
    }

    /**
     * @throws Exception
     */
    public function getProfilePageData(User $currentUser, AssetManager $assetManager, $id = null): array
    {
        if (is_null($id)) {
            $user = $currentUser;
        } else {
            $user = (new UserRepository())->findUserWithProfileDetails($id);
            if (!$user)
                throw new Exception("Kullanıcı bulunamadı");
        }

        Gate::authorize(PermissionType::VIEW->value, $user, "Bu profili görme yetkiniz yok");
        $assetManager->loadPageAssets('profilepage');
        $assetManager->loadPageAssets('formpages');
        

        $allAssignments = (new LessonAssignmentRepository())->findByLecturer($user->id);

        $semesterOrder = [
            'Güz'   => 1,
            'Bahar' => 2,
            'Yaz'   => 3,
        ];

        usort($allAssignments, function ($a, $b) use ($semesterOrder) {
            $yearCmp = strnatcmp($b->academic_year ?? '', $a->academic_year ?? '');
            if ($yearCmp !== 0) {
                return $yearCmp;
            }

            $orderA = $semesterOrder[$a->semester ?? ''] ?? 99;
            $orderB = $semesterOrder[$b->semester ?? ''] ?? 99;

            return $orderA <=> $orderB;
        });

        $groupedAssignments = [];
        foreach ($allAssignments as $asgn) {
            if ($asgn->lesson) {
                $periodKey = $asgn->academic_year . ' ' . $asgn->semester;
                $groupedAssignments[$periodKey][] = $asgn->lesson;
            }
        }

        // Asistan ayarları kişiye özeldir: yalnızca kullanıcının kendi profilinde ve düzenleme yetkisi varsa gösterilir
        $aiSettings = null;
        if ($user->id === $currentUser->id && AssistantService::isAllowed()) {
            $aiSettingService = new AiSettingService();
            $aiSettings = ['setting' => $aiSettingService->summary($currentUser), 'consent' => $aiSettingService->hasConsent($currentUser)];
        }

        return [
            "user" => $user,
            "ai_settings" => $aiSettings,
            // Bildirim tercihleri de kişiye özeldir
            "notification_preferences" => $user->id === $currentUser->id ? (new NotificationService())->preferences($user) : null,
            "groupedAssignments" => $groupedAssignments,
            "canEditSpecialFields" => Gate::allowsRole('submanager') || ($currentUser->role === 'department_head' && $currentUser->id !== $user->id),

            "page_title" => $user->getFullName() . " Profil Sayfası",
            "units" => (new UnitRepository())->getAuthorized('view'),
            "departments" => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "department_programs" => (new DepartmentRepository())->getDepartmentProgramsList($user->department_id ?? null),
            "scheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::USER->value,
                    'owner_id' => $user->id,
                    'type' => 'lesson',
                ],
                false,
                true
            ),
            "midtermScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::USER->value,
                    'owner_id' => $user->id,
                    'type' => ExamType::MIDTERM->value,
                ],
                false,
                true
            ),
            "finalScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::USER->value,
                    'owner_id' => $user->id,
                    'type' => ExamType::FINAL->value,
                ],
                false,
                true
            ),
            "makeupScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::USER->value,
                    'owner_id' => $user->id,
                    'type' => ExamType::MAKEUP->value,
                ],
                false,
                true
            ),
        ];
    }

    /**
     * @throws Exception
     */
    public function getEditUserPageData(User $currentUser, AssetManager $assetManager, $id = null): array
    {
        if (is_null($id)) {
            $user = $currentUser;
        } else {
            $user = (new User())->find($id) ?: throw new Exception("Kullanıcı bulunamadı");
        }
        Gate::authorize(PermissionType::UPDATE->value, $user, "Kullanıcı düzenleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        return [
            "user" => $user,
            "page_title" => $user->getFullName() . " Kullanıcı Düzenle",
            "units" => (new UnitRepository())->getAuthorized('view'),
            "departments" => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "department_programs" => (new DepartmentRepository())->getDepartmentProgramsList($user->department_id ?? null),
            "programs" => (new ProgramRepository())->getActiveProgramsWithDetails(),
        ];
    }

    public function getImportUsersPageData(AssetManager $assetManager): array
    {
        Gate::authorizeRole("submanager", false, "Kullanıcı İçe aktarma yetkiniz yok");
        $assetManager->loadPageAssets('importpages');
        return [
            "page_title" => " Kullanıcı İçe aktar",
        ];
    }

    /**
     * @throws Exception
     */
    public function getLessonPageData(AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $lesson = (new LessonRepository())->findLessonWithDetails($id) ?: throw new Exception("Ders bulunamadı");
        } else {
            throw new Exception("Ders İd numarası belirtilmelidir");
        }
        Gate::authorize(PermissionType::VIEW->value, $lesson, "Bu dersi görme yetkiniz yok");
        $assetManager->loadPageAssets('singlepages');
        $assetManager->loadPageAssets('formpages');
        $assetManager->addJs('/assets/js/admin/combineLesson.js');
        $assetManager->addJs('/assets/js/admin/combineExamLesson.js');

        // Sayfadaki bağlantılar ve birleştirme işlemleri bu döneme aittir; formlar da bu dönemi gönderir
        $semester = getSettingValue('semester');
        $academicYear = getSettingValue('academic_year');
        $canCombine = Gate::check('combine', $lesson, ['semester' => $semester, 'academic_year' => $academicYear]);
        $lessonRepository = new LessonRepository();
        // Birleştirme modallarının aday listeleri yalnızca birleştirme yetkisi olan kullanıcı için hesaplanır
        $examCombineLessonList = $canCombine ? $lessonRepository->getExamCombineLessonList($lesson->id, $semester, $academicYear) : [];

        return [
            "lesson" => $lesson,
            "combineSemester" => $semester,
            "combineAcademicYear" => $academicYear,
            "canCombine" => $canCombine,
            "currentExamType" => ExamType::current(),
            "page_title" => $lesson->name . " Sayfası",
            "scheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::LESSON->value,
                    'owner_id' => $lesson->id,
                    'type' => 'lesson',
                ],
                true,
                true
            ),
            "midtermScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::LESSON->value,
                    'owner_id' => $lesson->id,
                    'type' => ExamType::MIDTERM->value,
                ],
                true,
                true
            ),
            "finalScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::LESSON->value,
                    'owner_id' => $lesson->id,
                    'type' => ExamType::FINAL->value,
                ],
                true,
                true
            ),
            "makeupScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::LESSON->value,
                    'owner_id' => $lesson->id,
                    'type' => ExamType::MAKEUP->value,
                ],
                true,
                true
            ),
            'combineLessonList' => $canCombine ? $lessonRepository->getCombineLessonList($lesson->lecturer?->id, $lesson->id, $semester, $academicYear) : [],

            // "Sınav Birleştir" modalındaki seçilebilir dersler (aday liste)
            'examCombineLessonList' => $examCombineLessonList,
            // Aday derslerin sınav türüne göre bağlı olduğu ders (listede "Bağlı" işareti ve ipucu için)
            'examCandidateParents' => $canCombine ? $lessonRepository->getExamParentNames(
                array_map(fn($candidate) => (int) $candidate->id, $examCombineLessonList),
                $semester,
                $academicYear
            ) : [],
            // Dersin mevcut sınav bağlantıları, sınav türüne göre: ['parents' => ..., 'children' => ...]
            // (eski examParentLesson / examChildLessons gösteriminin yerine)
            'examCombinations' => $lessonRepository->getExamCombinationsByType($lesson->id, $semester, $academicYear),
        ];
    }

    public function getListLessonsPageData(User $currentUser, AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, Lesson::class, "Ders listesini görme yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        $view_data = [
            "page_title" => "Ders Listesi"
        ];
        
        $view_data['buildingOptions'] = array_map(fn($b) => ['value' => $b->id, 'label' => $b->name], (new BuildingRepository())->findAll());
        $view_data['lecturerOptions'] = array_map(fn($u) => ['value' => $u->id, 'label' => $u->getFullName()], (new UserRepository())->findAll());
        $view_data['deptOptions'] = array_map(fn($d) => ['value' => $d->id, 'label' => $d->name], (new DepartmentRepository())->findAll());
        $view_data['progOptions'] = array_map(fn($p) => ['value' => $p->id, 'label' => $p->name], (new ProgramRepository())->findAll());
        if ($currentUser->role == "department_head") {
            $view_data['lessons'] = (new LessonRepository())->getLessonsForDepartmentHead($currentUser->department_id);
        } else {
            $view_data['lessons'] = (new LessonRepository())->getAuthorized('view', [], [
                'lecturer', 
                'program', 
                'department', 
                'building', 
                'parentLesson' => ['with' => ['program']]
            ]);

        }
        return $view_data;
    }

    public function getAssignLessonsPageData(User $currentUser, AssetManager $assetManager, ?int $program_id = null): array
    {
        Gate::authorize(PermissionType::LIST->value, Lesson::class, "Ders atama sayfasını görme yetkiniz yok.");
        $assetManager->loadPageAssets('formpages');
        $assetManager->addJs('/assets/js/admin/assignLessons.js');

        $programData = (new ProgramService())->getAuthorizedProgramsData($currentUser);
        $programs = $programData['programs'];
        $hasMultipleUnits = $programData['has_multiple_units'];
        $selectedProgramId = $program_id ?? (!empty($programs) ? $programs[0]->id : null);

        $lecturerData = (new UserService())->getAuthorizedLecturersData($currentUser);
        $lecturers = $lecturerData['lecturers'];

        $buildingData = (new BuildingService())->getAuthorizedBuildingsData($currentUser);
        $buildings = $buildingData['buildings'];

        return [
            "page_title" => "Ders Atama",
            "programs" => $programs,
            "has_multiple_units" => $hasMultipleUnits,
            "selected_program_id" => $selectedProgramId,
            "lecturers" => $lecturers,
            "buildings" => $buildings,
            "has_multiple_building_units" => $buildingData['has_multiple_units'],
            "classroomTypes" => ClassroomType::toArray(),
            "lessonTypes" => LessonType::toArray(),
            "semesterNoList" => array_combine(range(1, 12), array_map(fn($i) => "$i. Yarıyıl", range(1, 12))),
            "current_academic_year" => getSettingValue('academic_year'),
            "current_semester" => getSettingValue('semester')
        ];
    }

    public function getAddLessonPageData(User $currentUser, AssetManager $assetManager, ?int $program_id = null): array
    {
        Gate::authorize(PermissionType::CREATE->value, Lesson::class, "Yeni ders ekleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        $buildingData = (new BuildingService())->getAuthorizedBuildingsData($currentUser);
        $view_data = [
            "page_title"                  => "Ders Ekle",
            "departments"                 => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "units"                       => (new UnitRepository())->getAuthorized('view'),
            "classroomTypes"              => ClassroomType::toArray(),
            "buildings"                   => $buildingData['buildings'],
            "has_multiple_building_units" => $buildingData['has_multiple_units'],
            "program_id"                  => $program_id
        ];
        $view_data['lecturers'] = [];
        if ($program_id) {
            $program = (new ProgramRepository())->findProgramWithDetails($program_id);
            if ($program) {
                $view_data['department_id'] = $program->department_id;
                $view_data['unit_id'] = $program->department->unit_id ?? null;
            }
        }
        return $view_data;
    }

    /**
     * @throws Exception
     */
    public function getEditLessonPageData(User $currentUser, AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $lesson = (new LessonRepository())->findLessonWithDetails($id) ?: throw new Exception("Ders bulunamadı");
        } else {
            throw new Exception("Ders id numarası belirtilmelidir");
        }
        Gate::authorize(PermissionType::UPDATE->value, $lesson, "Bu dersi düzenleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        $buildingData = (new BuildingService())->getAuthorizedBuildingsData($currentUser);
        $lecturerData = (new UserService())->getAuthorizedLecturersData($currentUser);
        $view_data = [
            "lesson"                      => $lesson,
            "page_title"                  => $lesson->getFullName(true) . " Düzenle",
            "departments"                 => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "units"                       => (new UnitRepository())->getAuthorized('view'),
            "department_programs"         => (new DepartmentRepository())->getDepartmentProgramsList($lesson->department_id ?? null),
            "classroomTypes"              => ClassroomType::toArray(),
            "buildings"                   => $buildingData['buildings'],
            "has_multiple_building_units" => $buildingData['has_multiple_units'],
            "has_multiple_units"          => $lecturerData['has_multiple_units'],
        ];

        // Hoca döneme göre atanır: etkin dönemin hocası seçili gelir, dönem değişince sayfa o dönemin hocasını gösterir
        $view_data['lecturers'] = $lesson->lecturer ? [$lesson->lecturer] : [];
        $view_data['term_lecturers'] = [];
        foreach ($lesson->assignments as $assignment) {
            if ($assignment->lecturer) {
                $view_data['term_lecturers'][$assignment->academic_year . '|' . $assignment->semester] = [
                    'id'   => (int) $assignment->lecturer->id,
                    'name' => $assignment->lecturer->getFullName(),
                ];
            }
        }
        return $view_data;
    }

    public function getImportLessonsPageData(AssetManager $assetManager): array
    {
        $user = AuthMiddleware::user();
        if (!Gate::allowsRole("department_head") && (!$user || !Gate::hasAnyPermission($user, PermissionType::MANAGE_LESSONS->value))) {
            throw new AuthorizationException("Ders İçe aktarma yetkiniz yok");
        }
        $assetManager->loadPageAssets('importpages');
        return [
            "page_title" => " Ders İçe aktar",
        ];
    }

    /**
     * @throws Exception
     */
    public function getClassroomPageData(AssetManager $assetManager, $id = null): array
    {
        Gate::authorizeRole("submanager", false, "Derslik sayfasını görme yetkiniz yok");
        if (!is_null($id)) {
            $classroom = (new ClassroomRepository())->findClassroomWithSchedules($id) ?: throw new Exception("Derslik bulunamadı");
        } else {
            throw new Exception("Derslik id Numarası belirtilmemiş");
        }
        $assetManager->loadPageAssets('classroompage');
        return [
            "classroom" => $classroom,
            "page_title" => $classroom->name . " Sayfası",
            "scheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::CLASSROOM->value,
                    'owner_id' => $classroom->id,
                    'type' => 'lesson',
                ],
                true
            ),
            "midtermScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::CLASSROOM->value,
                    'owner_id' => $classroom->id,
                    'type' => ExamType::MIDTERM->value,
                ],
                true
            ),
            "finalScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::CLASSROOM->value,
                    'owner_id' => $classroom->id,
                    'type' => ExamType::FINAL->value,
                ],
                true
            ),
            "makeupScheduleHTML" => (new ScheduleController())->getSchedulesHTML(
                [
                    'owner_type' => OwnerType::CLASSROOM->value,
                    'owner_id' => $classroom->id,
                    'type' => ExamType::MAKEUP->value,
                ],
                true
            ),
        ];
    }

    public function getListClassroomsPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, Classroom::class, "Derslik listesini görme yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        return [
            "classrooms" => (new ClassroomRepository())->getAuthorized('view', [], ['building']),
            "page_title" => "Derslik Listesi",
            "buildingOptions" => array_map(fn($b) => ['value' => $b->id, 'label' => $b->name], (new BuildingRepository())->findAll())
        ];
    }

    public function getAddClassroomPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::CREATE->value, Classroom::class, "Yeni derslik ekleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        $currentUser = AuthMiddleware::user();
        $buildingData = (new BuildingService())->getAuthorizedBuildingsData($currentUser);
        return [
            "page_title"                  => "Derslik Ekle",
            "classroomTypes"              => ClassroomType::toArray(),
            "buildings"                   => $buildingData['buildings'],
            "has_multiple_building_units" => $buildingData['has_multiple_units'],
        ];
    }

    /**
     * @throws Exception
     */
    public function getEditClassroomPageData(AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $classroom = (new Classroom())->find($id) ?: throw new Exception("Derslik bulunamadı");
            Gate::authorize(PermissionType::UPDATE->value, $classroom, "Bu dersliği düzenleme yetkiniz yok");
        } else {
            throw new Exception("Derslik Bulunamadı");
        }
        $assetManager->loadPageAssets('formpages');
        $currentUser = AuthMiddleware::user();
        $buildingData = (new BuildingService())->getAuthorizedBuildingsData($currentUser);
        return [
            "classroom"                   => $classroom,
            "classroomTypes"              => ClassroomType::toArray(),
            "buildings"                   => $buildingData['buildings'],
            "has_multiple_building_units" => $buildingData['has_multiple_units'],
            "page_title"                  => $classroom->name . " Düzenle",
        ];
    }

    /**
     * @throws Exception
     */
    public function getDepartmentPageData(AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $department = (new DepartmentRepository())->findDepartmentWithDetails($id) ?: throw new Exception("Bölüm bulunamadı");
        } else {
            throw new Exception("İd belirtilmemiş");
        }
        Gate::authorize(PermissionType::VIEW->value, $department, "Bu bölüm sayfasını görme yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        $assetManager->loadPageAssets('singlepages');
        return [
            "department" => $department,
            "page_title" => $department->name . " Sayfası"
        ];
    }

    public function getListDepartmentsPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, Department::class, "Bölümler listesini görmek için yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        return [
            "departments" => (new DepartmentRepository())->getAuthorized('view', [], ['chairperson', 'unit']),
            "page_title" => "Bölüm Listesi",
            "unitOptions" => array_map(fn($u) => ['value' => $u->id, 'label' => $u->name], (new UnitRepository())->findAll())
        ];
    }

    public function getAddDepartmentPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::CREATE->value, Department::class, "Yeni Bölüm ekleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        return [
            "page_title" => "Bölüm Ekle",
            "units"      => (new UnitRepository())->getAuthorized('view'),
        ];
    }

    /**
     * @throws Exception
     */
    public function getEditDepartmentPageData(AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $department = (new Department())->find($id) ?: throw new Exception("Bölüm bulunamadı");
            Gate::authorize(PermissionType::UPDATE->value, $department, "Bu bölümü düzenleme yetkiniz yok");
        } else {
            throw new Exception("Bölüm bulunamadı");
        }
        $assetManager->loadPageAssets('formpages');
        $lecturers = [];
        if (!empty($department->unit_id)) {
            $lecturers = (new UserRepository())->findBy(['unit_id' => $department->unit_id]);
        }
        if (!empty($department->chairperson_id)) {
            $chairpersonExists = false;
            foreach ($lecturers as $l) {
                if ($l->id == $department->chairperson_id) {
                    $chairpersonExists = true;
                    break;
                }
            }
            if (!$chairpersonExists) {
                $chairperson = (new UserRepository())->find($department->chairperson_id);
                if ($chairperson) {
                    $lecturers[] = $chairperson;
                }
            }
        }
        return [
            "department"           => $department,
            "page_title"           => ($department->name ?? '') . ' Düzenle',
            "units"                => (new UnitRepository())->getAuthorized('view'),
            "lecturers"            => $lecturers,
        ];
    }

    /**
     * @throws Exception
     */
    public function getProgramPageData(AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $program = (new ProgramRepository())->findProgramWithDetails($id) ?: throw new Exception("Program bulunamadı");
        } else {
            throw new Exception("Program id değeri belirtilmelidir");
        }
        Gate::authorize(PermissionType::VIEW->value, $program, "Bu programı görüntülemek için yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        $assetManager->loadPageAssets('singlepages');

        // Program takvimini yönetme yetkisi olmayan kullanıcılar için eksik program kaydı oluşturulmaz;
        // sadece mevcut ve görüntüleme yetkisi olan (yayınlanmış veya SchedulePolicy::view izin veren) programlar gösterilir.
        $scheduleFilter = [
            'owner_type' => OwnerType::PROGRAM->value,
            'owner_id' => $program->id,
        ];
        if (!Gate::check(PermissionType::MANAGE_SCHEDULE->value, $program)) {
            $scheduleFilter['is_published'] = "true";
        }

        return [
            "program" => $program,
            "page_title" => $program->name . " Sayfası",
            "scheduleHTML" => (new ScheduleController())->getSchedulesHTML($scheduleFilter + ['type' => 'lesson'], true, false),
            "midtermScheduleHTML" => (new ScheduleController())->getSchedulesHTML($scheduleFilter + ['type' => ExamType::MIDTERM->value], true, false),
            "finalScheduleHTML" => (new ScheduleController())->getSchedulesHTML($scheduleFilter + ['type' => ExamType::FINAL->value], true, false),
            "makeupScheduleHTML" => (new ScheduleController())->getSchedulesHTML($scheduleFilter + ['type' => ExamType::MAKEUP->value], true, false),
        ];
    }

    /**
     * @throws Exception
     */
    public function getListProgramsPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, Program::class, "Programlar listesini görmek için yetkiniz yok");
        $assetManager->loadPageAssets('listpages');
        return [
            "programs" => (new ProgramRepository())->getAuthorized('view', [], ['department']),
            "page_title" => "Program Listesi",
            "deptOptions" => array_map(fn($d) => ['value' => $d->id, 'label' => $d->name], (new DepartmentRepository())->findAll())
        ];
    }

    public function getAddProgramPageData(AssetManager $assetManager, $department_id = null): array
    {
        Gate::authorize(PermissionType::CREATE->value, Program::class, "Program ekleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        return [
            "page_title" => "Program Ekle",
            "departments" => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "units" => (new UnitRepository())->getAuthorized('view'),
            "department_id" => $department_id
        ];
    }

    /**
     * @throws Exception
     */
    public function getEditProgramPageData(AssetManager $assetManager, $id = null): array
    {
        if (!is_null($id)) {
            $program = (new Program())->get()->with(['department'])->find($id) ?: throw new Exception("Program bulunamadı");
        } else {
            throw new Exception("Program id numarası belirtilmelidir");
        }
        Gate::authorize(PermissionType::UPDATE->value, $program, "Program düzenleme yetkiniz yok");
        $assetManager->loadPageAssets('formpages');
        return [
            "program" => $program,
            "departments" => (new DepartmentRepository())->getAuthorized('view', ['active' => true]),
            "units" => (new UnitRepository())->getAuthorized('view'),
            "page_title" => $program->name ?? "" . " Düzenle",
        ];
    }



    /**
     * @throws Exception
     */
    public function getEditSchedulePageData(AssetManager $assetManager): array
    {
        $assetManager->loadPageAssets('editschedule');
        
        $departments = (new DepartmentRepository())->getAuthorized('manage_schedule', ['active' => true]);
        
        if (empty($departments)) {
            throw new AuthorizationException("Ders programı düzenleme yetkiniz yok", [], 403);
        }
        $selectedUnitId = $_GET['unit_id'] ?? null;
        $selectedDepartmentId = $_GET['department_id'] ?? null;
        $selectedProgramId = $_GET['program_id'] ?? null;
        $selectedSemesterNo = $_GET['semester_no'] ?? null;
        $selectedLecturerId = $_GET['lecturer_id'] ?? null;
        $selectedLecturerUnitId = null;

        if (!empty($selectedLecturerId)) {
            /** @var User|null $lecturer */
            $lecturer = (new UserRepository())->find((int)$selectedLecturerId);
            if ($lecturer) {
                $selectedLecturerUnitId = $lecturer->unit_id;
            } else {
                $selectedLecturerId = null;
            }
        }

        if (!empty($selectedProgramId)) {
            $authorizedProgs = (new ProgramRepository())->getAuthorized('view', ['id' => (int)$selectedProgramId, 'active' => true]);
            $prog = $authorizedProgs[0] ?? null;
            if ($prog) {
                $selectedDepartmentId = $selectedDepartmentId ?? $prog->department_id;
            } else {
                $selectedProgramId = null;
            }
        }

        if (!empty($selectedDepartmentId)) {
            $authorizedDepts = (new DepartmentRepository())->getAuthorized('manage_schedule', ['id' => (int)$selectedDepartmentId, 'active' => true]);
            $dept = $authorizedDepts[0] ?? null;
            if ($dept) {
                $selectedUnitId = $selectedUnitId ?? $dept->unit_id;
            } else {
                $selectedDepartmentId = null;
            }
        }

        $view_data = [
            "departments" => $departments,
            "units" => (new UnitRepository())->getAuthorized('view', ['active' => true]),
            "page_title" => "Ders Programı Düzenle",
            "assistant_setting" => (new AiSettingService())->summary(AuthMiddleware::user()),
            "classrooms" => (new ClassroomRepository())->getAuthorized('view', [], ['building']),
            "selected_unit_id" => $selectedUnitId,
            "selected_department_id" => $selectedDepartmentId,
            "selected_program_id" => $selectedProgramId,
            "selected_semester_no" => $selectedSemesterNo,
            "selected_lecturer_id" => $selectedLecturerId,
            "selected_lecturer_unit_id" => $selectedLecturerUnitId,
            "active_tab" => !empty($selectedLecturerId) ? 'lecturer' : 'program',
        ];
        $view_data['lecturers'] = (new UserRepository())->getAuthorized('view', ['role' => ['in' => UserRole::getAcademicRoles()]]);
        return $view_data;
    }

    /**
     * @throws Exception
     */
    public function getEditExamSchedulePageData(AssetManager $assetManager): array
    {
        $assetManager->loadPageAssets('editexamschedule');
        
        $departments = (new DepartmentRepository())->getAuthorized('manage_schedule', ['active' => true]);

        if (empty($departments)) {
            throw new AuthorizationException("Sınav programı düzenleme yetkiniz yok", [], 403);
        }
        $selectedUnitId = $_GET['unit_id'] ?? null;
        $selectedDepartmentId = $_GET['department_id'] ?? null;
        $selectedProgramId = $_GET['program_id'] ?? null;
        $selectedSemesterNo = $_GET['semester_no'] ?? null;
        $selectedLecturerId = $_GET['lecturer_id'] ?? null;
        $selectedLecturerUnitId = null;

        if (!empty($selectedLecturerId)) {
            /** @var User|null $lecturer */
            $lecturer = (new UserRepository())->find((int)$selectedLecturerId);
            if ($lecturer) {
                $selectedLecturerUnitId = $lecturer->unit_id;
            } else {
                $selectedLecturerId = null;
            }
        }

        if (!empty($selectedProgramId)) {
            $authorizedProgs = (new ProgramRepository())->getAuthorized('view', ['id' => (int)$selectedProgramId, 'active' => true]);
            $prog = $authorizedProgs[0] ?? null;
            if ($prog) {
                $selectedDepartmentId = $selectedDepartmentId ?? $prog->department_id;
            } else {
                $selectedProgramId = null;
            }
        }

        if (!empty($selectedDepartmentId)) {
            $authorizedDepts = (new DepartmentRepository())->getAuthorized('manage_schedule', ['id' => (int)$selectedDepartmentId, 'active' => true]);
            $dept = $authorizedDepts[0] ?? null;
            if ($dept) {
                $selectedUnitId = $selectedUnitId ?? $dept->unit_id;
            } else {
                $selectedDepartmentId = null;
            }
        }

        $view_data = [
            "departments" => $departments,
            "units" => (new UnitRepository())->getAuthorized('view', ['active' => true]),
            "page_title" => "Sınav Programını Düzenle",
            "assistant_setting" => (new AiSettingService())->summary(AuthMiddleware::user()),
            "classrooms" => (new ClassroomRepository())->getAuthorized('view', [], ['building']),
            "selected_unit_id" => $selectedUnitId,
            "selected_department_id" => $selectedDepartmentId,
            "selected_program_id" => $selectedProgramId,
            "selected_semester_no" => $selectedSemesterNo,
            "selected_lecturer_id" => $selectedLecturerId,
            "selected_lecturer_unit_id" => $selectedLecturerUnitId,
            "active_tab" => !empty($selectedLecturerId) ? 'lecturer' : 'program',
            "selected_exam_type" => ExamType::current(),
        ];
        $userRepository = new UserRepository();
        if (Gate::allowsRole(UserRole::SubManager)) {
            $view_data['lecturers'] = $userRepository->getAllLecturers();
        } else {
            $deptIds = array_column($departments, 'id');
            $view_data['lecturers'] = $userRepository->findBy(['department_id' => ['in' => $deptIds], 'role' => ['in' => UserRole::getAcademicRoles()]]);
        }
        return $view_data;
    }

    /**
     * @throws Exception
     */
    public function getExportSchedulePageData(User $currentUser, AssetManager $assetManager): array
    {
        $assetManager->loadPageAssets('exportschedule');
        
        $units       = (new UnitRepository())->getAuthorized('view', ['active' => true]);
        $departments = (new DepartmentRepository())->getAuthorized('view', ['active' => true]);

        if (empty($departments) && empty($units)) {
            throw new AuthorizationException("Ders programı Dışa aktarma yetkiniz yok", [], 403);
        }

        $view_data = [
            "units"              => $units,
            "departments"        => $departments,
            "page_title"         => "Program Dışa Aktar",
            "classrooms"         => (new ClassroomRepository())->getAuthorized('view', [], ['building']),
            "lecturers"          => (new UserRepository())->getAuthorized('view', ['role' => ['in' => UserRole::getAcademicRoles()]])
        ];

        return $view_data;
    }

    public function getPublishSchedulePageData(User $currentUser, AssetManager $assetManager): array
    {
        if (!Gate::hasAnyPermission($currentUser, PermissionType::PUBLISH_SCHEDULE->value)) {
            throw new AuthorizationException("Ders programı yayınlama yetkiniz yok", [], 403);
        }

        $assetManager->loadPageAssets('exportschedule');
        $assetManager->addJs('/assets/js/publishSchedule.js');
        
        $units       = (new UnitRepository())->getAuthorized('view', ['active' => true]);
        $departments = (new DepartmentRepository())->getAuthorized('view', ['active' => true]);

        if ($currentUser->role !== 'admin' && empty($departments) && empty($units)) {
            throw new AuthorizationException("Ders programı yayınlama yetkiniz yok", [], 403);
        }

        // Program yayınlama sayfası yüklendiğinde boş schedule kayıtlarını temizle
        (new SchedulePublishService())->cleanEmptySchedules();

        $view_data = [
            "units"              => $units,
            "departments"        => $departments,
            "page_title"         => "Program Yayınla",
            "classrooms"         => (new ClassroomRepository())->getAuthorized('view', [], ['building']),
            "lecturers"          => (new UserRepository())->getAuthorized('view', ['role' => ['in' => UserRole::getAcademicRoles()]])
        ];

        return $view_data;
    }

    public function getSettingsPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::CREATE->value, Setting::class, "Ayarları görüntüleme yetkiniz yok.");
        $assetManager->loadPageAssets('formpages');

        // Ayarları model üzerinden çekiyoruz (SettingsService getAllSettings metodu ile)
        $settings = (new SettingsService())->getAllSettings();

        // View'a gönderilecek veriler
        return [
            "settings"   => $settings,
            "page_title" => "Ayarlar",
        ];
    }

    public function getEditPermissionPageData(AssetManager $assetManager): array
    {
        Gate::authorizeRole("submanager", false, "Yetkileri düzenleme yetkiniz yok.");
        $assetManager->loadPageAssets('formpages');
        $assetManager->addJs('/assets/js/permissionsWizard.js'); // Sihirbaz JS dosyası

        return [
            "page_title" => "Yetkileri Düzenle",
            "users"      => (new UserRepository())->getAllUsersWithDetails(),
            "units"      => (new UnitRepository())->getAuthorized('view')
        ];
    }

    /**
     * Simülasyon modunda yakalanan e-postaların sayfası. Şifre sıfırlama bağlantıları da içerdiğinden yalnızca admin görür.
     */
    public function getMailLogHtml(): string
    {
        Gate::authorizeRole("admin", false, "Mail loglarına erişim yetkiniz yok");
        $path = Mailer::mailLogPath();
        $html = is_file($path) ? (string) file_get_contents($path) : '';
        if ($html === '') {
            $html = View::renderEmail('simulation/mail_log_page');
        }

        // Dosya oturumdan bağımsız üretildiği için "Temizle" düğmesinin CSRF belirteci gösterim anında eklenir
        $meta = '<meta name="csrf-token" content="' . htmlspecialchars(Csrf::getToken(), ENT_QUOTES) . '">';
        return preg_replace('/<head>/', '<head>' . "\n    " . $meta, $html, 1);
    }

    public function getLogsPageData(AssetManager $assetManager, array $requestData = []): array
    {
        Gate::authorizeRole("admin", false, "Kayıtlara erişim yetkiniz yok");
        $assetManager->loadPageAssets('listpages');

        $logReader = new LogReaderService();
        $selectedChannel = $requestData['channel'] ?? 'all';
        $selectedLevel = $requestData['level'] ?? '';
        $search = $requestData['search'] ?? '';

        $logs = $logReader->getLogs([
            'channel' => $selectedChannel,
            'level'   => $selectedLevel,
            'search'  => $search,
        ], 500);

        return [
            "page_title"      => "Kayıtlar",
            "logs"            => $logs,
            "channels"        => $logReader->getAvailableChannels(),
            "selectedChannel" => $selectedChannel,
            "selectedLevel"   => $selectedLevel,
        ];
    }

    /**
     * E-posta kuyruğu ve Crontab yönetim sayfası verilerini hazırlar
     * @param User $currentUser
     * @param AssetManager $assetManager
     * @return array
     * @throws Exception
     */
    public function getMailQueuePageData(User $currentUser, AssetManager $assetManager): array
    {
        Gate::authorizeRole("submanager", false, "Bu sayfayı görüntüleme yetkiniz yok");
        $assetManager->loadPageAssets('listpages');

        $mailQueueService = new MailQueueService();
        $stats = $mailQueueService->getQueueStats();
        $items = $mailQueueService->getItems(null, 200);

        // Sunucu Crontab komutu oluşturma (Web/FPM yerine CLI binary kullanılmalıdır)
        $phpBin = $_ENV['PHP_BINARY'] ?? (file_exists('/usr/bin/php') ? '/usr/bin/php' : (PHP_BINARY && !str_contains(PHP_BINARY, 'fpm') && !str_contains(PHP_BINARY, 'cgi') ? PHP_BINARY : 'php'));
        $scriptPath = dirname(__DIR__, 2) . '/bin/queue_runner.php';
        $logPath = dirname(__DIR__, 2) . '/Logs/queue.log';
        // Betik Monolog queue kanalı üzerinden rotasyonlu log yazdığı için cron çıktısı /dev/null'a yönlendirilir
        $cronCommand = "* * * * * {$phpBin} {$scriptPath} > /dev/null 2>&1";

        $batchSize = (int)getSettingValue('mail_batch_size', 'mail', 10);
        $maxAttempts = (int)getSettingValue('mail_max_attempts', 'mail', 3);

        return [
            "page_title"   => "E-posta Kuyruğu & Crontab Yönetimi",
            "stats"        => $stats,
            "items"        => $items,
            "cronCommand"  => $cronCommand,
            "scriptPath"   => $scriptPath,
            "logPath"      => $logPath,
            "phpBin"       => $phpBin,
            "batchSize"    => $batchSize,
            "maxAttempts"  => $maxAttempts
        ];
    }

    /**
     * @throws Exception
     */
    public function downloadFile($filename): void
    {
        $filename = urldecode($filename);
        $filename = basename($filename);
        $filePath = $_ENV["DOWNLOAD_PATH"] . "/" . $filename;
        if (!file_exists($filePath)) {
            if (isDebug()) {
                error_log(__LINE__ . ". satırda filePath değişkeni:" . var_export($filePath, true));
            }
            throw new Exception("İndirilecek dosya bulunamadı", 404);
        }

        $realPath = realpath($filePath);
        $baseDir  = realpath($_ENV["DOWNLOAD_PATH"]);
        if (!str_starts_with($realPath, $baseDir)) {
            throw new Exception("Bu dosyaya erişim izniniz yok.", 403);
        }

        $filename        = basename($filePath);
        $encodedFilename = rawurlencode($filename);
        $fileSize        = filesize($filePath);
        $fileType        = mime_content_type($filePath);

        header("Content-Description: File Transfer");
        header("Content-Type: " . $fileType);
        header("Content-Disposition: attachment; filename=\"$filename\"; filename*=UTF-8''$encodedFilename");
        header("Content-Length: " . $fileSize);
        header("Cache-Control: must-revalidate");
        header("Pragma: public");
        header("Expires: 0");

        readfile($filePath);
        exit;
    }

    // =========================================================
    // Birim (Unit) Sayfaları
    // =========================================================

    public function getListUnitsPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, Unit::class, 'Birim listesini görme yetkiniz yok');
        $assetManager->loadPageAssets('listpages');
        return [
            'units'      => (new UnitRepository())->getAuthorized('view', [], ['manager']),
            'unitTypes'  => UnitType::toArray(),
            'page_title' => 'Birim Listesi',
        ];
    }

    public function getAddUnitPageData(AssetManager $assetManager, ?User $currentUser = null): array
    {
        Gate::authorize(PermissionType::CREATE->value, Unit::class, 'Yeni birim ekleme yetkiniz yok');
        $assetManager->loadPageAssets('formpages');
        $lecturerData = (new UserService())->getAuthorizedLecturersData($currentUser);
        return [
            'page_title'         => 'Birim Ekle',
            'unitTypes'          => UnitType::toArray(),
            'lecturers'          => $lecturerData['lecturers'],
            'has_multiple_units' => $lecturerData['has_multiple_units'],
        ];
    }

    /**
     * @throws Exception
     */
    public function getUnitPageData(AssetManager $assetManager, $id = null): array
    {
        if (is_null($id)) {
            throw new Exception('Birim ID belirtilmeli.');
        }
        $unit = (new UnitRepository())->findUnitWithDetails($id)
            ?: throw new Exception('Birim bulunamadı.');

        Gate::authorize(PermissionType::VIEW->value, $unit, 'Bu birimi görme yetkiniz yok');
        $assetManager->loadPageAssets('listpages');
        $assetManager->loadPageAssets('singlepages');
        return [
            'unit'       => $unit,
            'page_title' => $unit->name . ' Sayfası',
        ];
    }

    /**
     * @throws Exception
     */
    public function getEditUnitPageData(AssetManager $assetManager, $id = null, ?User $currentUser = null): array
    {
        if (is_null($id)) {
            throw new Exception('Birim bulunamadı.');
        }
        $unit = (new Unit())->find($id) ?: throw new Exception('Birim bulunamadı.');
        Gate::authorize(PermissionType::UPDATE->value, $unit, 'Bu birimi düzenleme yetkiniz yok');
        $assetManager->loadPageAssets('formpages');
        $lecturerData = (new UserService())->getAuthorizedLecturersData($currentUser);
        return [
            'unit'               => $unit,
            'unitTypes'          => UnitType::toArray(),
            'lecturers'          => $lecturerData['lecturers'],
            'has_multiple_units' => $lecturerData['has_multiple_units'],
            'page_title'         => ($unit->name ?? '') . ' Düzenle',
        ];
    }

    // =========================================================
    // Bina (Building) Sayfaları
    // =========================================================

    public function getListBuildingsPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::LIST->value, Building::class, 'Bina listesini görme yetkiniz yok');
        $assetManager->loadPageAssets('listpages');

        return [
            'buildings'  => (new BuildingRepository())->getAuthorized('view', [], ['unit']),
            'page_title' => 'Bina Listesi',
            "unitOptions" => array_map(fn($u) => ['value' => $u->id, 'label' => $u->name], (new UnitRepository())->findAll())
        ];

    }

    public function getAddBuildingPageData(AssetManager $assetManager): array
    {
        Gate::authorize(PermissionType::CREATE->value, Building::class, 'Yeni bina ekleme yetkiniz yok');
        $assetManager->loadPageAssets('formpages');

        $units = (new UnitRepository())->getAuthorized('view');

        return [
            'page_title' => 'Bina Ekle',
            'units'      => $units,
        ];
    }

    /**
     * @throws Exception
     */
    public function getBuildingPageData(AssetManager $assetManager, $id): array
    {
        if (is_null($id)) {
            throw new Exception('Bina bulunamadı.');
        }

        $building = (new BuildingRepository())->findBuildingWithClassrooms($id);
        if (!$building) {
            throw new Exception('Bina bulunamadı.');
        }

        Gate::authorize(PermissionType::VIEW->value, $building, 'Bina detayını görme yetkiniz yok');
        
        return [
            'page_title' => $building->name,
            'building'   => $building,
        ];
    }

    /**
     * @throws Exception
     */
    public function getEditBuildingPageData(AssetManager $assetManager, $id = null): array
    {
        if (is_null($id)) {
            throw new Exception('Bina bulunamadı.');
        }
        $building = (new Building())->find($id) ?: throw new Exception('Bina bulunamadı.');
        Gate::authorize(PermissionType::UPDATE->value, $building, 'Bu binayı düzenleme yetkiniz yok');
        $assetManager->loadPageAssets('formpages');

        $units = (new UnitRepository())->getAuthorized('view');

        return [
            'building'   => $building,
            'units'      => $units,
            'page_title' => ($building->name ?? '') . ' Düzenle',
        ];
    }

    /**
     * Kullanıcının bildirimleri sayfası
     */
    public function getNotificationsPageData(User $currentUser): array
    {
        return [
            "page_title" => "Bildirimler",
            "notifications" => (new NotificationService())->latest($currentUser),
        ];
    }
}
