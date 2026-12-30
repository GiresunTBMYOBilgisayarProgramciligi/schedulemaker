<?php

namespace App\DTOs;

use App\Enums\ExamType;
use function App\Helpers\getSettingValue;

/**
 * Sınav birleştirme verisi için kesin tipli DTO.
 * Sınav birleştirmesi yalnızca belirtilen sınav türü (vize/final/bütünleme) için yapılır.
 */
readonly class CombineExamLessonDTO
{
    public function __construct(
        public int $parentId,
        public int $childId,
        public ExamType $examType,
        public string $semester,
        public string $academicYear,
        /** Final birleştirmesi bütünlemede de yapılsın mı */
        public bool $alsoMakeup = false
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            parentId: (int) ($data['parent_lesson_id'] ?? 0),
            childId: (int) ($data['child_lesson_id'] ?? 0),
            examType: ExamType::from((string) ($data['exam_type'] ?? '')),
            semester: (string) ($data['semester'] ?? getSettingValue('semester')),
            academicYear: (string) ($data['academic_year'] ?? getSettingValue('academic_year')),
            alsoMakeup: filter_var($data['also_makeup'] ?? false, FILTER_VALIDATE_BOOLEAN)
        );
    }

    public function toArray(): array
    {
        return [
            'parent_lesson_id' => $this->parentId,
            'child_lesson_id'  => $this->childId,
            'exam_type'        => $this->examType->value,
            'semester'         => $this->semester,
            'academic_year'    => $this->academicYear,
            'also_makeup'      => $this->alsoMakeup,
        ];
    }
}
