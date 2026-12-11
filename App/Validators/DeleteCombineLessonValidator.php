<?php

namespace App\Validators;

use App\Exceptions\ValidationException;
use function App\Helpers\normalizeAcademicYear;
use App\DTOs\DeleteCombineLessonDTO;
use App\Enums\ExamType;

class DeleteCombineLessonValidator extends BaseValidator
{
    public function validate(array $data): void
    {
        $errors = [];

        if (empty($data['id']) || !is_numeric($data['id']) || $data['id'] <= 0) {
            $errors['id'] = 'Geçersiz ID.';
        }

        if (isset($data['type']) && !in_array($data['type'], ['lesson', 'exam'])) {
            $errors['type'] = 'Geçersiz tür.';
        }

        // Sınav bağlantıları sınav türüne özeldir; hangi türün bağlantısının kaldırılacağı belirtilmelidir
        if (($data['type'] ?? null) === 'exam'
            && (empty($data['exam_type']) || !is_string($data['exam_type']) || !ExamType::isExamType($data['exam_type']))) {
            $errors['exam_type'] = 'Bağlantısı kaldırılacak sınav türü belirtilmemiş veya geçersiz.';
        }

        if (isset($data['semester']) && !in_array($data['semester'], ['Güz', 'Bahar', 'Yaz'])) {
            $errors['semester'] = 'Geçersiz dönem seçimi.';
        }

        if (isset($data['academic_year']) && normalizeAcademicYear($data['academic_year']) === null) {
            $errors['academic_year'] = 'Geçersiz akademik yıl formatı. Örn: 2023 - 2024';
        }

        if (!empty($errors)) {
            throw new ValidationException('Veri doğrulama hatası.', $errors);
        }
    }

    public function getDTO(array $data): DeleteCombineLessonDTO
    {
        $this->validate($data);
        // Akademik yıl veritabanındaki "2026 - 2027" biçimine çevrilir ("2026-2027" de kabul edilir)
        if (isset($data['academic_year'])) {
            $data['academic_year'] = normalizeAcademicYear($data['academic_year']);
        }
        return DeleteCombineLessonDTO::fromArray($data);
    }
}
