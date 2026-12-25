<?php

namespace App\Validators;

use App\DTOs\AssistantQuestionDTO;
use App\Enums\ExamType;
use App\Exceptions\ValidationException;

class AssistantQuestionValidator extends BaseValidator
{
    public const MAX_QUESTION_LENGTH = 1000;
    /** Sohbetten servise gönderilen en fazla önceki mesaj; eskileri düşer */
    public const MAX_HISTORY = 10;
    private const MAX_HISTORY_TEXT = 4000;

    public function validate(array $data): void
    {
        $errors = [];
        $question = $data['question'] ?? null;
        if (!is_string($question) || !$this->hasValidLength(trim($question), 1, self::MAX_QUESTION_LENGTH)) {
            $errors['question'] = 'Soru boş olamaz ve en fazla ' . self::MAX_QUESTION_LENGTH . ' karakter olabilir.';
        }
        if (!self::isAcademicYear($data['academic_year'] ?? null)) {
            $errors['academic_year'] = 'Geçerli bir akademik yıl seçiniz.';
        }
        if (!self::isSemester($data['semester'] ?? null)) {
            $errors['semester'] = 'Geçerli bir dönem seçiniz.';
        }
        $type = $data['schedule_type'] ?? null;
        if (!is_string($type) || ($type !== 'lesson' && !ExamType::isExamType($type))) {
            $errors['schedule_type'] = 'Geçerli bir program türü seçiniz.';
        }

        if ($errors) {
            throw new ValidationException('Soru gönderilemedi', $errors);
        }
    }

    public function getDTO(array $data): AssistantQuestionDTO
    {
        $this->validate($data);
        $id = fn(string $key): ?int => filter_var($data[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

        return new AssistantQuestionDTO(
            question: trim($data['question']),
            academicYear: $data['academic_year'],
            semester: $data['semester'],
            scheduleType: $data['schedule_type'],
            history: $this->history($data['history'] ?? []),
            programId: $id('program_id'),
            lecturerId: $id('lecturer_id')
        );
    }

    public static function isAcademicYear(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4} - \d{4}$/D', $value) === 1;
    }

    public static function isSemester(mixed $value): bool
    {
        return in_array($value, ['Güz', 'Bahar', 'Yaz'], true);
    }

    /**
     * Önceki mesajları soru-cevap çiftleri olarak ayıklar: ilk mesaj kullanıcınındır ve roller sırayla değişir.
     */
    private function history(mixed $raw): array
    {
        $history = [];
        foreach (is_array($raw) ? array_slice(array_values($raw), -self::MAX_HISTORY) : [] as $message) {
            $role = is_array($message) ? ($message['role'] ?? null) : null;
            $text = is_array($message) ? ($message['text'] ?? null) : null;
            if (!is_string($text) || trim($text) === '' || $role !== (count($history) % 2 === 0 ? 'user' : 'assistant')) {
                continue;
            }
            $history[] = ['role' => $role, 'text' => mb_substr(trim($text), 0, self::MAX_HISTORY_TEXT)];
        }
        // Cevapsız kalmış son soru atılır; ardından yeni soru gelecek
        if (count($history) % 2 === 1) {
            array_pop($history);
        }

        return $history;
    }
}
