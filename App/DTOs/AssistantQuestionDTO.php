<?php

namespace App\DTOs;

/**
 * Asistana sorulan soru, sayfadaki sohbetin önceki mesajları ve sayfada seçili bağlam.
 */
readonly class AssistantQuestionDTO
{
    /**
     * @param array<int, array{role: 'user'|'assistant', text: string}> $history
     */
    public function __construct(
        public string $question,
        public string $academicYear,
        public string $semester,
        public string $scheduleType,
        public array $history = [],
        public ?int $programId = null,
        public ?int $lecturerId = null
    ) {
    }
}
