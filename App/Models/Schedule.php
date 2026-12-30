<?php

namespace App\Models;

use App\Core\Model;
use App\Models\Classroom;
use App\Models\Lesson;
use App\Models\Program;
use App\Models\User;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use function App\Helpers\getClassFromSemesterNo;
use function App\Helpers\getSettingValue;

class Schedule extends Model
{
    protected string $table_name = "schedules";
    protected array $excludeFromDb = ['items'];

    public ?int $id = null;
    /**
     * @var string|null Program türü lesson, midterm-exam, final-exam, makeup-exam
     */
    public ?string $type = null;
    /**
     * @var string|null Programın sahibinin türü user,lesson,classroom, program
     */
    public ?string $owner_type = null;
    /**
     * @var int|null Program sahibinin id numarası
     */
    public ?int $owner_id = null;
    /**
     * Sınıf ayrımı yapmak için kullanılır
     * @var int|null $semester_no 1,2 ...
     */
    public ?int $semester_no = null;
    public ?string $semester = null;
    public ?string $academic_year = null;
    public ?bool $is_published = null;
    public ?string $published_at = null;
    public ?string $updated_at = null;

    /**
     * @var ScheduleItem[]
     */
    public array $items = [];

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws \Exception
     */
    public function getItemsRelation(array $results, array $options = []): array
    {
        $scheduleIds = array_column($results, 'id');
        if (empty($scheduleIds))
            return $results;

        $query = (new ScheduleItem())
            ->get()
            ->where(['schedule_id' => ['in' => $scheduleIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $itemsRaw = $query->all();

        $itemsByScheduleId = [];
        foreach ($itemsRaw as $item) {
            $itemsByScheduleId[$item->schedule_id][] = $item;
        }

        foreach ($results as &$scheduleRow) {
            $scheduleId = $scheduleRow['id'];
            $scheduleRow['items'] = $itemsByScheduleId[$scheduleId] ?? [];
        }

        return $results;
    }

    public static function getdayName($dayString): string
    {
        $days = [
            "day0" => "Pazartesi",
            "day1" => "Salı",
            "day2" => "Çarşamba",
            "day3" => "Perşembe",
            "day4" => "Cuma",
            "day5" => "Cumartesi",
            "day6" => "Pazar",
        ];
        return $days[$dayString] ?? (string) $dayString;
    }

    public function getOwnerTypeScreenName(): string
    {
        $names = [
            OwnerType::USER->value => "Hoca",
            OwnerType::LESSON->value => "Ders",
            OwnerType::PROGRAM->value => "Program",
            OwnerType::CLASSROOM->value => "Derslik",
        ];
        return $names[$this->owner_type];
    }

    /**
     * Belirtilen özelliklere sahip kaydı getirir, yoksa oluşturur.
     * @param array $attributes
     * @return Schedule
     * @throws \Exception
     */
    public function firstOrCreate(array $attributes): Schedule
    {
        $searchAttributes = $attributes;
        $isProgram = isset($attributes['owner_type']) && $attributes['owner_type'] === OwnerType::PROGRAM->value;

        if (!$isProgram) {
            unset($searchAttributes['semester_no']);
            $attributes['semester_no'] = 0;
        }

        // Mevcut kaydı ara
        /** @var Schedule|null $instance */
        $instance = (new self())->get()->where($searchAttributes)->with("items")->first();

        if ($instance) {
            // Eğer hoca/derslik/ders programında legacy olarak semester_no farklı kalmışsa auto-heal yap
            if (!$isProgram && (int)$instance->semester_no !== 0) {
                $instance->semester_no = 0;
                $instance->update();
            }
            return $instance;
        }

        // Yoksa yeni oluştur
        $instance = new self();
        $instance->fill($attributes);
        if (!$isProgram) {
            $instance->semester_no = 0;
        }
        $instance->create();

        return $instance;
    }

    public function create(array $additionalExclusions = [], bool $acceptNull = true): void
    {
        if ($this->owner_type !== OwnerType::PROGRAM->value) {
            $this->semester_no = 0;
        }
        parent::create($additionalExclusions, $acceptNull);
    }

    /**
     * Sınav takviminin ilk haftasında, dönem başlamadığı için sınav konamayan gün sayısı (haftanın başından).
     * Dönem tarihleri yalnızca etkin dönem için tanımlı olduğundan eski dönemlerde 0'dır.
     */
    public function closedExamDays(): int
    {
        return $this->semester === getSettingValue('semester') && $this->academic_year === getSettingValue('academic_year')
            ? (ExamType::tryFrom((string) $this->type)?->closedDays() ?? 0)
            : 0;
    }

    public function update(array $additionalExclusions = [], bool $acceptNull = true): bool
    {
        if ($this->owner_type !== OwnerType::PROGRAM->value) {
            $this->semester_no = 0;
        }
        return parent::update($additionalExclusions, $acceptNull);
    }

    public function getScheduleTypeName(): string
    {
        return match ($this->type) {
            ExamType::MIDTERM->value => 'Ara Sınav',
            ExamType::FINAL->value   => 'Final',
            ExamType::MAKEUP->value  => 'Bütünleme',
            default                  => 'Ders',
        };
    }

    public function getScheduleScreenName(): string
    {
        $typeLabel = $this->getScheduleTypeName();
        return match ($this->owner_type) {
            OwnerType::USER->value => (new User())->find($this->owner_id)?->getFullName() . " $typeLabel Programı",
            OwnerType::LESSON->value => (new Lesson())->get()->where(['id' => $this->owner_id])->with('program')->first()?->getFullName(true, false, true, true) . " $typeLabel Programı",
            OwnerType::PROGRAM->value => (new Program())->find($this->owner_id)?->name . " " . ($this->semester_no ? getClassFromSemesterNo($this->semester_no) . ". Sınıf " : "") . "$typeLabel Programı",
            OwnerType::CLASSROOM->value => (new Classroom())->find($this->owner_id)?->name . " $typeLabel Programı",
            default => "$typeLabel Programı",
        };
    }
}