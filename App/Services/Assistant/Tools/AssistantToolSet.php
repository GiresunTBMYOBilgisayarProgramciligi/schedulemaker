<?php

namespace App\Services\Assistant\Tools;

use App\Core\Gate;
use App\DTOs\AssistantQuestionDTO;
use App\Enums\ExamType;
use App\Enums\PermissionType;
use App\Exceptions\ValidationException;
use App\Helpers\TimeHelper;
use App\Models\User;
use App\Repositories\AssistantQueryRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\ProgramRepository;
use App\Validators\AssistantQuestionValidator;

/**
 * Yapay zekânın kullanabildiği bir işlev grubu. Yeni işlev eklemek için tools() listesine bir satır eklenir; ad, açıklama
 * ve parametreler her istekte yapay zekâya gönderilir, seçimi o yapar.
 *
 * Kurallar: işlevler yalnızca okur, parametreleri kendisi denetler, sonucu kullanıcının yetkisiyle sınırlar ve
 * e-posta, telefon, parola gibi bilgileri döndürmez.
 */
abstract class AssistantToolSet
{
    /** Tek sorguda döndürülen en fazla kayıt; fazlası için filtre istenir */
    protected const MAX_ROWS = 100;
    protected const MAX_WEEKS = 2;

    protected AssistantQueryRepository $repository;
    private ?array $managedDepartments = null;

    public function __construct(protected AssistantQuestionDTO $context)
    {
        $this->repository = new AssistantQueryRepository();
    }

    /**
     * @return array<string, array{description: string, properties: array, required: string[], handler: callable(array): array}>
     */
    abstract public function tools(): array;

    protected function tool(string $description, array $properties, array $required, callable $handler): array
    {
        return compact('description', 'properties', 'required', 'handler');
    }

    /** Listeyi üst sınırda keser; kesildiyse yapay zekâya bildirir */
    protected function limited(array $rows, string $key = 'kayitlar'): array
    {
        return ['toplam' => count($rows), $key => array_slice(array_values($rows), 0, self::MAX_ROWS)]
            + (count($rows) > self::MAX_ROWS ? ['uyari' => 'Liste kesildi; ilk ' . self::MAX_ROWS . ' kayıt gösteriliyor. Filtre ekleyerek tekrar sorgula.'] : []);
    }

    /** 1 => A; grupsuz derste null */
    protected function groupLetter(int $groupNo): ?string
    {
        return $groupNo > 0 && $groupNo <= 26 ? chr(64 + $groupNo) : null;
    }

    // --- Parametre tanımları ---

    protected function idParam(string $description): array
    {
        return ['type' => 'integer', 'description' => $description . ' (kayit_bul sonucundaki id)'];
    }

    protected function idsParam(string $description): array
    {
        return ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => $description . ' (kayit_bul sonucundaki id değerleri)'];
    }

    protected function termParams(): array
    {
        return [
            'academic_year' => ['type' => 'string', 'description' => 'Akademik yıl, "2026 - 2027" biçiminde. Verilmezse sayfada seçili yıl.'],
            'semester' => ['type' => 'string', 'enum' => ['Güz', 'Bahar', 'Yaz'], 'description' => 'Verilmezse sayfada seçili dönem.'],
        ];
    }

    protected function dayParam(): array
    {
        return ['day' => ['type' => 'string', 'enum' => TimeHelper::DAYS]];
    }

    protected function weekParam(): array
    {
        return ['week' => ['type' => 'integer', 'description' => 'Sınav döneminin haftası: 1 veya 2. Yalnızca final iki haftadır.']];
    }

    protected function examTypeParam(): array
    {
        return ['exam_type' => ['type' => 'string', 'enum' => ExamType::values(), 'description' => 'midterm-exam: ara sınav (vize), final-exam: final, makeup-exam: bütünleme']];
    }

    protected function scheduleTypeParam(): array
    {
        return ['schedule_type' => ['type' => 'string', 'enum' => ['lesson', ...ExamType::values()], 'description' => 'lesson: ders programı, midterm-exam: ara sınav, final-exam: final, makeup-exam: bütünleme']];
    }

    protected function semesterNoParam(): array
    {
        return ['semester_no' => ['type' => 'integer', 'description' => 'Yarıyıl. 1. sınıf: 1-2, 2. sınıf: 3-4']];
    }

    // --- Yetki kapsamı ---

    /** Hocanın kadrosu veya o dönem ders verdiği birimlerden biri kullanıcının kapsamında olmalıdır */
    protected function managedLecturer(int $lecturerId, string $semester, string $academicYear): User
    {
        $user = (new User())->find($lecturerId);
        if (!$user || array_intersect(array_map('intval', $user->getRelatedUnitIds($semester, $academicYear)), $this->managedUnitIds()) === []) {
            throw new ValidationException('Böyle bir hoca yok veya kullanıcının yönettiği birimlerde değil');
        }

        return $user;
    }

    /** Kişisel ayrıntılar (dersler, ders yükü, saat tercihleri) için: sitede profilini görebildiği hocalar */
    protected function viewableLecturer(int $lecturerId, string $semester, string $academicYear): User
    {
        $user = $this->managedLecturer($lecturerId, $semester, $academicYear);
        if (!Gate::check(PermissionType::VIEW->value, $user)) {
            throw new ValidationException('Kullanıcının bu hocanın ayrıntılarını görme yetkisi yok');
        }

        return $user;
    }

    // --- Yardımcılar ---

    protected function scheduleType(array $input): string
    {
        return $this->option($input, 'schedule_type', ['lesson', ...ExamType::values()]);
    }

    /** Ders programı haftalıktır; sınavda verilmezse ilk hafta */
    protected function weekIndex(array $input, string $type): int
    {
        return $type === 'lesson' ? 0 : ($this->optionalInt($input, 'week', 1, self::MAX_WEEKS) ?? 1) - 1;
    }

    /** @return int[] */
    protected function managedUnitIds(): array
    {
        return array_values(array_unique(array_filter(array_map(fn($d) => (int) $d->unit_id, $this->managedDepartments()))));
    }

    /** @return int[] */
    protected function managedProgramIds(?int $departmentId = null): array
    {
        $departmentIds = array_map(fn($d) => (int) $d->id, $this->managedDepartments());
        if ($departmentId !== null) {
            $departmentIds = array_values(array_intersect($departmentIds, [$departmentId]));
        }

        return $departmentIds === [] ? [] : array_map(
            fn($p) => (int) $p->id,
            (new ProgramRepository())->findBy(['department_id' => ['in' => $departmentIds], 'active' => true])
        );
    }

    protected function managedDepartments(): array
    {
        return $this->managedDepartments ??= (new DepartmentRepository())->getAuthorized(PermissionType::MANAGE_SCHEDULE->value, ['active' => true]);
    }

    /** @return array{0: string, 1: string} akademik yıl, dönem */
    protected function term(array $input): array
    {
        $year = $input['academic_year'] ?? $this->context->academicYear;
        $semester = $input['semester'] ?? $this->context->semester;
        if (!AssistantQuestionValidator::isAcademicYear($year) || !AssistantQuestionValidator::isSemester($semester)) {
            throw new ValidationException('Akademik yıl "2026 - 2027" biçiminde, dönem Güz, Bahar veya Yaz olmalıdır');
        }

        return [$year, $semester];
    }

    protected function examType(array $input): ExamType
    {
        return ExamType::from($this->option($input, 'exam_type', ExamType::values()));
    }

    protected function day(array $input): int
    {
        return (int) array_search($this->option($input, 'day', TimeHelper::DAYS), TimeHelper::DAYS, true);
    }

    protected function time(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value)) {
            throw new ValidationException("$key SS:DD biçiminde olmalıdır");
        }

        return $value;
    }

    protected function option(array $input, string $key, array $allowed): string
    {
        $value = $input[$key] ?? null;
        if (!in_array($value, $allowed, true)) {
            throw new ValidationException("$key şunlardan biri olmalıdır: " . implode(', ', $allowed));
        }

        return $value;
    }

    protected function id(array $input, string $key): ?int
    {
        return $this->optionalInt($input, $key, 1, PHP_INT_MAX);
    }

    /** @return int[] */
    protected function idList(array $input, string $key): array
    {
        $values = $input[$key] ?? [];
        if (!is_array($values) || count($values) > 50) {
            throw new ValidationException("$key bir id listesi olmalıdır");
        }

        return array_values(array_map(fn($value) => $this->optionalInt([$key => $value], $key, 1, PHP_INT_MAX)
            ?? throw new ValidationException("$key için geçersiz değer"), $values));
    }

    protected function optionalInt(array $input, string $key, int $min, int $max): ?int
    {
        if (!isset($input[$key])) {
            return null;
        }
        $value = filter_var($input[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $value !== false ? $value : throw new ValidationException("$key için geçersiz değer");
    }
}
