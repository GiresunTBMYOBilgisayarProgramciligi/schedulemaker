<?php

namespace Tests\Unit;

use App\Enums\ExamType;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Sınav programı düzenleme sayfasında bugünün tarihine göre seçili gelen sınav türü.
 */
class ExamTypeForDateTest extends TestCase
{
    private const END_DATES = [
        'midterm-exam' => '2026-11-15',
        'final-exam'   => '2027-01-15',
        'makeup-exam'  => '2027-01-24',
    ];

    /**
     * @dataProvider dates
     */
    public function testPicksExamTypeByPeriodEnd(string $today, ExamType $expected): void
    {
        $this->assertSame($expected, ExamType::forDate(new DateTimeImmutable($today), self::END_DATES));
    }

    public static function dates(): array
    {
        return [
            'dönem başı'                  => ['2026-09-21', ExamType::MIDTERM],
            'ara sınavın son günü'        => ['2026-11-15', ExamType::MIDTERM],
            'ara sınav bitti'             => ['2026-11-16', ExamType::FINAL],
            'finalin ikinci haftası'      => ['2027-01-15', ExamType::FINAL],
            'final bitti'                 => ['2027-01-16', ExamType::MAKEUP],
            'bütünleme sonrası'           => ['2027-02-10', ExamType::MAKEUP],
        ];
    }

    public function testMissingDatesFallBackToMidterm(): void
    {
        $this->assertSame(ExamType::MIDTERM, ExamType::forDate(new DateTimeImmutable('2027-01-20'), []));
    }

    public function testEndDateSettingKeys(): void
    {
        $this->assertSame('midterm_end_date', ExamType::MIDTERM->endDateSettingKey());
        $this->assertSame('final_end_date', ExamType::FINAL->endDateSettingKey());
        $this->assertSame('makeup_end_date', ExamType::MAKEUP->endDateSettingKey());
    }
}
