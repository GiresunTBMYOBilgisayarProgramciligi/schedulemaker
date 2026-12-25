<?php

namespace App\Services\Assistant;

use App\Core\Gate;
use App\Core\Log;
use App\DTOs\AssistantQuestionDTO;
use App\Enums\ExamType;
use App\Enums\PermissionType;
use App\Exceptions\ValidationException;
use App\Helpers\TimeHelper;
use App\Models\Schedule;
use App\Models\User;
use App\Repositories\AssistantQueryRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\UserRepository;
use App\Services\Schedule\AvailabilityService;
use App\Services\Schedule\ExamAnalysisService;
use App\Services\Schedule\ObserverRanking;
use App\Validators\AssistantQuestionValidator;
use function App\Helpers\getSettingValue;

/**
 * Yapay zekânın çağırabildiği salt okunur sorgular. Yapay zekâ veritabanına erişmez; yalnızca buradaki sorguları
 * denetlenen parametrelerle çalıştırabilir. Sonuçlar soruyu soran kullanıcının yetkisiyle sınırlıdır.
 */
class AssistantTools
{
    /** Tek sorguda döndürülen en fazla kayıt; fazlası için filtre istenir */
    private const MAX_ROWS = 100;
    private const MAX_WEEKS = 2;
    /** Boş hoca sorgusunda döndürülen en uygun aday sayısı */
    private const MAX_CANDIDATES = 15;

    private const RECORD_KINDS = ['lecturer', 'department', 'program', 'lesson', 'classroom'];

    private AssistantQueryRepository $repository;
    /** @var array<int, bool> */
    private array $visibleSchedules = [];
    private int $successfulQueries = 0;

    public function __construct(private AssistantQuestionDTO $context)
    {
        $this->repository = new AssistantQueryRepository();
    }

    /**
     * @return array<int, array{name: string, description: string, parameters: array}>
     */
    public function definitions(): array
    {
        $id = fn(string $description) => ['type' => 'integer', 'description' => $description . ' (kayit_bul sonucundaki id)'];
        $term = [
            'academic_year' => ['type' => 'string', 'description' => 'Akademik yıl, "2026 - 2027" biçiminde. Verilmezse sayfada seçili yıl.'],
            'semester' => ['type' => 'string', 'enum' => ['Güz', 'Bahar', 'Yaz'], 'description' => 'Verilmezse sayfada seçili dönem.'],
        ];
        $day = ['day' => ['type' => 'string', 'enum' => TimeHelper::DAYS]];
        $week = ['week' => ['type' => 'integer', 'description' => 'Sınav döneminin haftası: 1 veya 2. Yalnızca final iki haftadır.']];
        $examType = ['exam_type' => ['type' => 'string', 'enum' => ExamType::values(), 'description' => 'midterm-exam: ara sınav (vize), final-exam: final, makeup-exam: bütünleme']];
        $ids = fn(string $description) => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => $description . ' (kayit_bul sonucundaki id değerleri)'];
        $filters = [
            'lecturer_id' => $id('Dersi veren hoca'),
            'program_id' => $id('Program'),
            'department_id' => $id('Dersin bölümü'),
            'semester_no' => ['type' => 'integer', 'description' => 'Yarıyıl. 1. sınıf: 1-2, 2. sınıf: 3-4'],
            'lesson_id' => $id('Ders'),
            'classroom_id' => $id('Derslik'),
        ];

        return [
            $this->definition('kayit_bul', 'Hoca, bölüm, program, ders veya dersliği adıyla arar ve id değerini döndürür. Diğer sorgulara id vermeden önce kullan. '
                . 'Aramaya "hoca" gibi hitap sözcüklerini ve Türkçe ekleri yazma.', [
                'kind' => ['type' => 'string', 'enum' => self::RECORD_KINDS],
                'query' => ['type' => 'string', 'description' => 'Adın tamamı veya bir parçası; derste ders kodu da olabilir'],
            ] + $term, ['kind', 'query']),
            $this->definition('sinavlari_listele', 'Kayıtlı sınavları gün, saat, ders, hoca, salon ve gözetmenleriyle listeler. lecturer_id dersi veren hocayı, '
                . 'observer_id gözetmeni süzer; ikisi ayrı şeylerdir. Boş liste, bu filtrelerle kayıtlı sınav olmadığı anlamına gelir.',
                $examType + $week + $day + $filters + ['observer_id' => $id('Gözetmen')] + $term, ['exam_type']),
            $this->definition('dersleri_listele', 'Haftalık ders programındaki dersleri gün, saat, hoca ve derslikleriyle listeler. Sınavları içermez.',
                $day + $filters + $term, []),
            $this->definition('bos_olanlari_bul', 'Verilen gün ve saat aralığında boş olan derslikleri veya hocaları listeler. '
                . 'Gözetmen önerirken veya bir hocanın yerine başkasını ararken de bunu kullan. Hocalar en uygundan başlayarak sıralı gelir. '
                . 'Kullanıcı bir bölümü veya hocayı istemediğinde listeden kendin eleme; ilgili süzgeçle yeniden sorgula.', [
                'kind' => ['type' => 'string', 'enum' => ['classroom', 'lecturer']],
                'schedule_type' => ['type' => 'string', 'enum' => ['lesson', ...ExamType::values()], 'description' => 'Doluluğuna bakılacak program: ders programı (lesson) veya sınav türü'],
                'start' => ['type' => 'string', 'description' => 'Başlangıç saati, SS:DD'],
                'end' => ['type' => 'string', 'description' => 'Bitiş saati, SS:DD'],
                'replaced_lecturer_id' => $id('Yerine başkası aranan hoca; yalnızca onun birimindeki hocalar getirilir'),
                'department_ids' => $ids('Yalnızca bu bölümlerin hocaları'),
                'exclude_department_ids' => $ids('Bu bölümlerin hocaları getirilmez'),
                'exclude_lecturer_ids' => $ids('Bu hocalar getirilmez'),
            ] + $week + $day + $term, ['kind', 'schedule_type', 'day', 'start', 'end']),
            $this->definition('sinav_sorunlarini_bul', 'Kullanıcının düzenleyebildiği programların sınav programındaki sorunları bulur: günlük sınav sınırını aşan sınıflar, '
                . 'çakışan sınıflar veya sınavı eksik dersler.', [
                'problem' => ['type' => 'string', 'enum' => ['daily_limit', 'class_overlap', 'incomplete'], 'description' => 'daily_limit: bir günde fazla sınav, class_overlap: aynı programın sınıfları arasında çakışma, incomplete: sınavı yerleştirilmemiş veya eksik dersler'],
                'program_id' => $id('Program'),
            ] + $examType + $term, ['problem', 'exam_type']),
        ];
    }

    /**
     * @return array{content: string, is_error: bool}
     */
    public function run(string $name, array $input): array
    {
        try {
            $result = match ($name) {
                'kayit_bul' => $this->find($input),
                'sinavlari_listele' => $this->listExams($input),
                'dersleri_listele' => $this->listLessons($input),
                'bos_olanlari_bul' => $this->findFree($input),
                'sinav_sorunlarini_bul' => $this->examProblems($input),
                default => throw new ValidationException('Böyle bir sorgu yok'),
            };
        } catch (ValidationException $e) {
            return ['content' => $e->getMessage(), 'is_error' => true];
        } catch (\Throwable $e) {
            Log::channel('system')->error('Asistan sorgusu çalıştırılamadı: ' . $e->getMessage(), ['tool' => $name, 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return ['content' => 'Sorgu sistemde bir hata nedeniyle çalıştırılamadı.', 'is_error' => true];
        }

        $this->successfulQueries++;

        return ['content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 'is_error' => false];
    }

    /** Cevap için programa hiç bakılmadıysa kullanıcı uyarılır */
    public function hasQueried(): bool
    {
        return $this->successfulQueries > 0;
    }

    private function find(array $input): array
    {
        $query = $input['query'] ?? null;
        if (!is_string($query) || trim($query) === '' || mb_strlen($query) > 100) {
            throw new ValidationException('query 1-100 karakter olmalıdır');
        }
        [$year, $semester] = $this->term($input);
        $rows = match ($this->option($input, 'kind', self::RECORD_KINDS)) {
            'lecturer' => $this->repository->searchLecturers($query),
            'department' => $this->repository->searchDepartments($query),
            'program' => $this->repository->searchPrograms($query),
            'lesson' => $this->repository->searchLessons($query, $semester, $year),
            'classroom' => $this->repository->searchClassrooms($query),
        };

        return ['sonuclar' => $rows];
    }

    private function listExams(array $input): array
    {
        return $this->listItems($this->examType($input), $input, $this->optionalInt($input, 'week', 1, self::MAX_WEEKS));
    }

    private function listLessons(array $input): array
    {
        return $this->listItems(null, $input, null);
    }

    private function listItems(?ExamType $examType, array $input, ?int $week): array
    {
        [$year, $semester] = $this->term($input);
        $type = $examType->value ?? 'lesson';
        $rows = $this->repository->lessonItems($type, $semester, $year, [
            'week_index' => $week === null ? null : $week - 1,
            'day_index' => isset($input['day']) ? $this->day($input) : null,
            'program_id' => $this->id($input, 'program_id'),
            'department_id' => $this->id($input, 'department_id'),
            'semester_no' => $this->optionalInt($input, 'semester_no', 1, 12),
            'lesson_id' => $this->id($input, 'lesson_id'),
        ]);
        $rows = array_filter($rows, $this->canSee(...));

        $lecturers = $this->repository->lecturersByLesson($semester, $year);
        $rows = array_map(fn(array $row) => $this->withPeople($row, $lecturers, $examType !== null), $rows);

        $lecturerId = $this->id($input, 'lecturer_id');
        $classroomId = $this->id($input, 'classroom_id');
        $observerId = $examType !== null ? $this->id($input, 'observer_id') : null;
        $rows = array_filter($rows, fn(array $row) =>
            ($lecturerId === null || in_array($lecturerId, $row['lecturer_ids'], true))
            && ($classroomId === null || isset($row['rooms'][$classroomId]))
            && ($observerId === null || in_array($observerId, array_merge([], ...array_values($row['rooms'])), true)));

        $entries = $this->merge($rows, $examType, $semester, $year);

        return [
            'donem' => "$year $semester",
            'program_turu' => $examType?->label() ?? 'Ders programı',
            'toplam' => count($entries),
            'kayitlar' => array_slice($entries, 0, self::MAX_ROWS),
        ] + (count($entries) > self::MAX_ROWS ? ['uyari' => 'Liste kesildi; ilk ' . self::MAX_ROWS . ' kayıt gösteriliyor. Filtre ekleyerek tekrar sorgula.'] : []);
    }

    /**
     * Satıra dersin hocalarını ve salonlarını (sınavda gözetmenleriyle) kimlik olarak ekler.
     */
    private function withPeople(array $row, array $lecturers, bool $isExam): array
    {
        $row['lecturer_ids'] = [];
        $row['rooms'] = [];
        if ($isExam) {
            // Sınav kaydındaki hoca alanı boştur; dersin hocası dönem atamasından gelir
            if (isset($lecturers[(int) $row['lesson_id']])) {
                $row['lecturer_ids'][] = $lecturers[(int) $row['lesson_id']]['id'];
            }
            foreach ($row['detail']['assignments'] ?? [] as $assignment) {
                $observers = array_map('intval', array_column($assignment['observers'] ?? [], 'id'));
                if ($observers === [] && !empty($assignment['observer_id'])) {
                    $observers = [(int) $assignment['observer_id']];
                }
                $row['rooms'][(int) ($assignment['classroom_id'] ?? 0)] = $observers;
            }
        } else {
            foreach ($row['data'] as $slot) {
                if (!empty($slot['lecturer_id'])) {
                    $row['lecturer_ids'][] = (int) $slot['lecturer_id'];
                }
                if (!empty($slot['classroom_id'])) {
                    $row['rooms'][(int) $slot['classroom_id']] = [];
                }
            }
        }

        return $row;
    }

    /**
     * Aynı anda aynı salonda olan dersler (gruplar, birleştirilmiş dersler) tek kayıtta toplanır ve kimlikler ada çevrilir.
     */
    private function merge(array $rows, ?ExamType $examType, string $semester, string $year): array
    {
        $rows = array_values($rows);
        $people = array_merge([], ...array_column($rows, 'lecturer_ids'));
        foreach ($rows as $row) {
            array_push($people, ...array_merge([], ...array_values($row['rooms'])));
        }
        $userNames = $this->repository->userNames($people);
        $roomNames = $this->repository->classroomNames(array_merge([], ...array_map(fn(array $row) => array_keys($row['rooms']), $rows)));

        $startDate = $examType !== null ? $this->examStartDate($examType, $semester, $year) : null;

        $entries = [];
        foreach ($rows as $row) {
            $roomIds = array_keys($row['rooms']);
            sort($roomIds);
            $key = implode('|', [
                $row['week_index'], $row['day_index'], $row['start_time'], $row['end_time'],
                $roomIds ? implode(',', $roomIds) : 'ders' . $row['lesson_id'],
                $examType === null ? implode(',', $row['lecturer_ids']) : '',
            ]);
            if (!isset($entries[$key])) {
                $dayIndex = (int) $row['day_index'];
                $weekIndex = (int) $row['week_index'];
                $entries[$key] = ($examType !== null ? array_filter([
                    'hafta' => $weekIndex + 1,
                    'tarih' => $startDate !== null ? $this->examDate($startDate, $weekIndex, $dayIndex) : null,
                ]) : []) + [
                    'gun' => TimeHelper::dayName($dayIndex),
                    'saat' => substr($row['start_time'], 0, 5) . '-' . substr($row['end_time'], 0, 5),
                    'dersler' => [],
                ];
                if ($examType !== null) {
                    foreach ($row['rooms'] as $roomId => $observers) {
                        $entries[$key]['salonlar'][] = [
                            'salon' => $roomNames[$roomId] ?? 'Belirtilmemiş',
                            'gozetmenler' => array_values(array_filter(array_map(fn(int $id) => $userNames[$id] ?? null, $observers))),
                        ];
                    }
                } elseif ($roomIds) {
                    $entries[$key]['derslik'] = implode(', ', array_filter(array_map(fn(int $id) => $roomNames[$id] ?? null, $roomIds)));
                }
            }
            $groupNo = (int) $row['group_no'];
            $entries[$key]['dersler'][(int) $row['lesson_id']] = array_filter([
                'kod' => $row['code'],
                'ad' => $row['name'],
                'grup' => $groupNo > 0 && $groupNo <= 26 ? chr(64 + $groupNo) : null,
                'program' => $row['program'],
                'yariyil' => (int) $row['semester_no'],
                'hoca' => implode(', ', array_filter(array_map(fn(int $id) => $userNames[$id] ?? null, array_unique($row['lecturer_ids'])))),
            ]);
        }

        return array_map(fn(array $entry) => ['dersler' => array_values($entry['dersler'])] + $entry, array_values($entries));
    }

    private function findFree(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $kind = $this->option($input, 'kind', ['classroom', 'lecturer']);
        $type = $this->option($input, 'schedule_type', ['lesson', ...ExamType::values()]);
        $day = $this->day($input);
        $start = $this->time($input, 'start');
        $end = $this->time($input, 'end');
        if ($start >= $end) {
            throw new ValidationException('Bitiş saati başlangıçtan sonra olmalıdır');
        }
        $week = $type === 'lesson' ? 1 : ($this->optionalInt($input, 'week', 1, self::MAX_WEEKS) ?? 1);
        $slot = [$type, $semester, $year, $week - 1, $day, $start, $end];

        return [
            'hafta' => $week,
            'gun' => TimeHelper::dayName($day),
            'saat' => "$start-$end",
        ] + ($kind === 'classroom' ? ['bos_olanlar' => $this->repository->freeClassrooms(...$slot)] : $this->freeLecturers($input, $slot));
    }

    /**
     * Boş hocaları uygunluğa göre sıralar. Eleme ve sıralama burada yapılır; uzun listeden seçimi modele bırakmak
     * yanlış bölümden veya rastgele isim önerilmesine yol açar.
     */
    private function freeLecturers(array $input, array $slot): array
    {
        $type = $slot[0];
        $filters = [];
        foreach (['department_ids', 'exclude_department_ids', 'exclude_lecturer_ids'] as $key) {
            $filters[$key] = $this->idList($input, $key);
        }
        $unitIds = $this->managedUnitIds();
        if (($replacedId = $this->id($input, 'replaced_lecturer_id')) !== null) {
            $filters['exclude_lecturer_ids'][] = $replacedId;
            $unitId = (int) (new UserRepository())->find($replacedId)?->unit_id;
            // Birimi olmayan veya kullanıcının yönetmediği birimdeki hocada süzgeç uygulanmaz
            $unitIds = array_values(array_intersect($unitIds, [$unitId])) ?: $unitIds;
        }

        $isExam = $type !== 'lesson';
        $lecturers = $isExam
            ? $this->rankedObservers($unitIds, $filters, $slot)
            : $this->repository->freeLecturers($unitIds, $filters, ...$slot);
        $total = count($lecturers);

        return [
            'toplam_bos_hoca' => $total,
            'siralama' => $isExam
                ? 'En uygundan başlar: saati tercih edenler, o gün dersi veya sınavı olanlar ve gözetmenlik görevi az olanlar öne alınır'
                : 'Ada göre',
            'bos_olanlar' => array_slice($lecturers, 0, self::MAX_CANDIDATES),
        ] + ($total > self::MAX_CANDIDATES ? ['uyari' => 'Yalnızca ilk ' . self::MAX_CANDIDATES . ' hoca gösteriliyor.'] : []);
    }

    /**
     * Sınav düzenleme ekranındaki gözetmen listesiyle aynı adaylar ve aynı sıralama (ObserverRanking).
     */
    private function rankedObservers(array $unitIds, array $filters, array $slot): array
    {
        if ($unitIds === []) {
            return [];
        }
        [$type, $semester, $year, $weekIndex, $day, $start, $end] = $slot;
        $observers = (new AvailabilityService())->availableObservers([
            'type' => $type, 'semester' => $semester, 'academic_year' => $year, 'week_index' => $weekIndex, 'day_index' => $day,
            'items' => [['start_time' => $start, 'end_time' => $end]],
        ], $unitIds);
        $observers = array_filter($observers, fn(User $user) =>
            ($filters['department_ids'] === [] || in_array((int) $user->department_id, $filters['department_ids'], true))
            && !in_array((int) $user->department_id, $filters['exclude_department_ids'], true)
            && !in_array((int) $user->id, $filters['exclude_lecturer_ids'], true));

        // Görev yükü listedeki en az göreve göre puanlandığı için süzülen liste yeniden sıralanır
        return array_map(fn(User $user) => [
            'hoca' => $user->getFullName(),
            'bolum' => $user->department?->name ?? 'Belirtilmemiş',
            'birim' => $user->unit?->name,
            'gozetmenlik_sayisi' => (int) $user->exam_duty_count,
            'not' => $user->day_note,
        ], ObserverRanking::sort(array_values($observers)));
    }

    private function examProblems(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $type = $this->examType($input);
        $programIds = $this->managedProgramIds();
        if (($programId = $this->id($input, 'program_id')) !== null) {
            if (!in_array($programId, $programIds, true)) {
                throw new ValidationException('Kullanıcının bu programın sınav analizini görme yetkisi yok');
            }
            $programIds = [$programId];
        }

        $analysis = new ExamAnalysisService();
        $result = match ($this->option($input, 'problem', ['daily_limit', 'class_overlap', 'incomplete'])) {
            'daily_limit' => $analysis->dailyLimitViolations($type, $semester, $year, $programIds),
            'class_overlap' => $analysis->classOverlaps($type, $semester, $year, $programIds),
            'incomplete' => $analysis->incompleteLessons($type, $semester, $year, $programIds),
        };

        return ['donem' => "$year $semester", 'sinav' => $type->label(), 'not' => 'week_index 0 birinci haftadır'] + $result;
    }

    /**
     * Kaydın takvimini soran kullanıcı görebiliyor mu? (yayınlanmamış programlar için SchedulePolicy::view)
     */
    private function canSee(array $row): bool
    {
        return $this->visibleSchedules[(int) $row['schedule_id']] ??= (function () use ($row) {
            $schedule = new Schedule();
            $schedule->id = (int) $row['schedule_id'];
            $schedule->owner_type = 'lesson';
            $schedule->owner_id = (int) $row['lesson_id'];
            $schedule->is_published = (bool) $row['is_published'];

            return Gate::check(PermissionType::VIEW->value, $schedule);
        })();
    }

    /**
     * Sınav döneminin ilk günü. Dönem tarihleri yalnızca etkin dönem için ayarlarda bulunur; diğer dönemlerde null.
     */
    private function examStartDate(ExamType $type, string $semester, string $year): ?\DateTimeImmutable
    {
        if ($semester !== getSettingValue('semester') || $year !== getSettingValue('academic_year')) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('!Y-m-d', (string) getSettingValue($type->startDateSettingKey(), 'exam', '')) ?: null;
    }

    /** Takvim çıktısıyla aynı kural: başlangıç tarihinden sonraki ilk ilgili gün + hafta */
    private function examDate(\DateTimeImmutable $start, int $weekIndex, int $dayIndex): string
    {
        $offset = ($dayIndex + 1 - (int) $start->format('N') + 7) % 7;

        return $start->modify('+' . ($offset + 7 * $weekIndex) . ' days')->format('d.m.Y');
    }

    /** @return int[] */
    private function managedUnitIds(): array
    {
        return array_values(array_unique(array_filter(array_map(fn($d) => (int) $d->unit_id, $this->managedDepartments()))));
    }

    /** @return int[] */
    private function managedProgramIds(): array
    {
        $departmentIds = array_map(fn($d) => (int) $d->id, $this->managedDepartments());

        return $departmentIds === [] ? [] : array_map(
            fn($p) => (int) $p->id,
            (new ProgramRepository())->findBy(['department_id' => ['in' => $departmentIds], 'active' => true])
        );
    }

    private function managedDepartments(): array
    {
        return (new DepartmentRepository())->getAuthorized(PermissionType::MANAGE_SCHEDULE->value, ['active' => true]);
    }

    private function definition(string $name, string $description, array $properties, array $required): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'parameters' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
        ];
    }

    /** @return array{0: string, 1: string} akademik yıl, dönem */
    private function term(array $input): array
    {
        $year = $input['academic_year'] ?? $this->context->academicYear;
        $semester = $input['semester'] ?? $this->context->semester;
        if (!AssistantQuestionValidator::isAcademicYear($year) || !AssistantQuestionValidator::isSemester($semester)) {
            throw new ValidationException('Akademik yıl "2026 - 2027" biçiminde, dönem Güz, Bahar veya Yaz olmalıdır');
        }

        return [$year, $semester];
    }

    private function examType(array $input): ExamType
    {
        return ExamType::from($this->option($input, 'exam_type', ExamType::values()));
    }

    private function day(array $input): int
    {
        return (int) array_search($this->option($input, 'day', TimeHelper::DAYS), TimeHelper::DAYS, true);
    }

    private function time(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value)) {
            throw new ValidationException("$key SS:DD biçiminde olmalıdır");
        }

        return $value;
    }

    private function option(array $input, string $key, array $allowed): string
    {
        $value = $input[$key] ?? null;
        if (!in_array($value, $allowed, true)) {
            throw new ValidationException("$key şunlardan biri olmalıdır: " . implode(', ', $allowed));
        }

        return $value;
    }

    private function id(array $input, string $key): ?int
    {
        return $this->optionalInt($input, $key, 1, PHP_INT_MAX);
    }

    /** @return int[] */
    private function idList(array $input, string $key): array
    {
        $values = $input[$key] ?? [];
        if (!is_array($values) || count($values) > 50) {
            throw new ValidationException("$key bir id listesi olmalıdır");
        }

        return array_values(array_map(fn($value) => $this->optionalInt([$key => $value], $key, 1, PHP_INT_MAX)
            ?? throw new ValidationException("$key için geçersiz değer"), $values));
    }

    private function optionalInt(array $input, string $key, int $min, int $max): ?int
    {
        if (!isset($input[$key])) {
            return null;
        }
        $value = filter_var($input[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $value !== false ? $value : throw new ValidationException("$key için geçersiz değer");
    }
}
