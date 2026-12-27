<?php

namespace App\DTOs;

/**
 * Giriş yapmamış öğrencinin bildirim almak istediği sınıf.
 */
readonly class ProgramFollowDTO
{
    public function __construct(
        public int $programId,
        public int $classNo
    ) {
    }
}
