<?php

namespace App\Validators;

use App\DTOs\ProgramFollowDTO;
use App\Exceptions\ValidationException;

class ProgramFollowValidator extends BaseValidator
{
    /** 12 yarıyıl (bkz. getSemesterNumbers) */
    private const MAX_CLASS = 6;

    public function validate(array $data): void
    {
        $isNumber = fn(mixed $value, int $max) => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) !== false;
        if (!$isNumber($data['program_id'] ?? null, PHP_INT_MAX) || !$isNumber($data['class_no'] ?? null, self::MAX_CLASS)) {
            throw new ValidationException('Bildirim ayarı kaydedilemedi', ['program_id' => 'Program veya sınıf bilgisi geçersiz. Sayfayı yenileyip tekrar deneyin.']);
        }
    }

    public function getDTO(array $data): ProgramFollowDTO
    {
        $this->validate($data);

        return new ProgramFollowDTO((int)$data['program_id'], (int)$data['class_no']);
    }
}
