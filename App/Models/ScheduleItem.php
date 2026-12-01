<?php

namespace App\Models;

use App\Core\Model;
use App\Enums\ExamType;
use App\Enums\LessonType;
use App\Enums\ScheduleItemStatus;
use function App\Helpers\getSettingValue;

class ScheduleItem extends Model
{
    protected string $table_name = "schedule_items";
    protected array $excludeFromDb = ['schedule'];

    public ?int $id = null;
    public ?int $schedule_id = null;
    public ?int $day_index = null;
    public ?int $week_index = 0;
    public ?string $start_time = null;
    public ?string $end_time = null;
    /**
     * ENUM('preferred','unavailable','group','single')
     */
    public ?string $status = null;
    public ?array $data = null;
    public ?array $detail = null;

    public ?Schedule $schedule = null;

    /**
     * @param array $results
     * @param array $options
     * @return array
     * @throws \Exception
     */
    public function getScheduleRelation(array $results, array $options = []): array
    {
        $scheduleIds = array_column($results, 'schedule_id');
        $scheduleIds = array_unique($scheduleIds);

        if (empty($scheduleIds))
            return $results;

        $query = (new Schedule())
            ->get()
            ->where(['id' => ['in' => $scheduleIds]]);

        if (isset($options['with'])) {
            $query->with($options['with']);
        }

        $schedules = $query->all();

        $schedulesKeyed = [];
        foreach ($schedules as $schedule) {
            $schedulesKeyed[$schedule->id] = $schedule;
        }

        foreach ($results as &$itemRow) {
            if (isset($schedulesKeyed[$itemRow['schedule_id']])) {
                $itemRow['schedule'] = $schedulesKeyed[$itemRow['schedule_id']];
            } else {
                $itemRow['schedule'] = null;
            }
        }

        return $results;
    }

    public function getLessons()
    {
        $lessons = [];
        foreach ($this->data as $dayData) {
            if ($dayData == null)
                continue;
            $lessons[] = (new Lesson())->get()->where(['id' => $dayData['lesson_id']])->first();
        }
        //$this->logger()->debug('Lessons: ', ['lessons' => $lessons]);
        return $lessons;
    }

    public function getLecturers()
    {
        $lecturers = [];
        foreach ($this->data as $dayData) {
            if ($dayData == null)
                continue;
            $lecturers[] = (new User())->get()->where(['id' => $dayData['lecturer_id']])->first();
        }
        //$this->logger()->debug('Lecturers: ', ['lecturers' => $lecturers]);
        return $lecturers;
    }

    public function getClassrooms()
    {
        $classrooms = [];
        foreach ($this->data as $dayData) {
            if ($dayData == null)
                continue;
            $classrooms[] = (new Classroom())->get()->where(['id' => $dayData['classroom_id']])->first();
        }
        //$this->logger()->debug('Classrooms: ', ['classrooms' => $classrooms]);
        return $classrooms;
    }
    public function getSlotDatas()
    {
        $slotDatas = [];
        if ($this->data == null) {
            return $slotDatas;
        }
        
        $semester = getSettingValue('semester');
        $academicYear = getSettingValue('academic_year');
        if ($this->schedule_id) {
            if (!$this->schedule) {
                $this->schedule = (new Schedule())->get()->where(['id' => $this->schedule_id])->first();
            }
            if ($this->schedule) {
                $semester = $this->schedule->semester;
                $academicYear = $this->schedule->academic_year;
            }
        }
        
        $relationOptions = [
            'with' => ['program'],
            'semester' => $semester,
            'academic_year' => $academicYear
        ];
        $with = [
            'childLessons' => $relationOptions,
            'program',
            'parentLesson' => $relationOptions,
        ];
        // Sınav birleştirmeleri sınav türüne özeldir; yalnızca sınav programlarında o türün ilişkileri yüklenir
        if ($this->schedule && ExamType::isExamType((string) $this->schedule->type)) {
            $examOptions = $relationOptions + ['exam_type' => $this->schedule->type];
            $with['examParentLesson'] = $examOptions;
            $with['examChildLessons'] = $examOptions;
        }

        foreach ($this->data as $dayData) {
            if ($dayData == null)
                continue;

            $lesson = (new Lesson())->get()->where(['id' => $dayData['lesson_id']])->with($with)->first();
            if ($lesson === null) {
                throw new \Exception("ScheduleItem ID: {$this->id} için ders (ID: {$dayData['lesson_id']}) bulunamadı.");
            }

            $lecturer = null;
            if (!empty($dayData['lecturer_id'])) {
                $lecturer = (new User())->get()->where(['id' => $dayData['lecturer_id']])->first();
                if ($lecturer === null) {
                    throw new \Exception("ScheduleItem ID: {$this->id} için öğretim elemanı (ID: {$dayData['lecturer_id']}) bulunamadı.");
                }
            }

            $classroom = null;
            if (!empty($dayData['classroom_id'])) {
                $classroom = (new Classroom())->get()->where(['id' => $dayData['classroom_id']])->with(['building'])->first();
                if ($classroom === null) {
                    throw new \Exception("ScheduleItem ID: {$this->id} için derslik (ID: {$dayData['classroom_id']}) bulunamadı.");
                }
            }

            $slotDatas[] = (object) [
                'lesson' => $lesson,
                'lecturer' => $lecturer,
                'classroom' => $classroom,
            ];
        }
        //$this->logger()->debug('SlotDatas: ', $this->logContext(['slotDatas' => $slotDatas]));
        return $slotDatas;
    }
    public function getSlotCSSClass()
    {
        switch ($this->status) {
            case 'preferred':
                return 'slot-preferred';
            case 'unavailable':
                return 'slot-unavailable';
            default:
                return '';
        }
    }

    /**
     * Hocanın tercih / uygun değil (dummy) kaydı mı?
     */
    public function isDummy(): bool
    {
        return in_array($this->status, [ScheduleItemStatus::PREFERRED->value, ScheduleItemStatus::UNAVAILABLE->value], true);
    }

    /**
     * Kayıt yalnızca staj derslerinden mi oluşuyor? (Program programında staj dersleri ana ızgara yerine
     * ayrı tabloda gösterilir.) Ders verisi boşsa false döner.
     *
     * @throws \Exception
     */
    public function isInternshipOnly(): bool
    {
        $slotDatas = $this->getSlotDatas();
        if (empty($slotDatas)) {
            return false;
        }
        foreach ($slotDatas as $slotData) {
            if (!$slotData->lesson || (int)$slotData->lesson->type !== LessonType::INTERNSHIP->value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Grup etiketi: hoca sınav görünümünde birleştirilen grup kardeşleri için "A, B",
     * aksi halde dersin kendi grup harfi. Grup yoksa null.
     */
    public function getGroupLabel(?Lesson $lesson): ?string
    {
        if (!empty($this->detail['group_letters'])) {
            return implode(', ', $this->detail['group_letters']);
        }
        return $lesson?->getGroupLetter();
    }

    /**
     * @return string H:i formatında başlangıç saati
     */
    public function getShortStartTime(): string
    {
        return $this->start_time ? substr($this->start_time, 0, 5) : "";
    }

    /**
     * @return string H:i formatında bitiş saati
     */
    public function getShortEndTime(): string
    {
        return $this->end_time ? substr($this->end_time, 0, 5) : "";
    }
}
