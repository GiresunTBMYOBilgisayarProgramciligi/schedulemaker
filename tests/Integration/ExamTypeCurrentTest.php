<?php

namespace Tests\Integration;

use App\Enums\ExamType;
use Tests\BaseTestCase;

/**
 * ExamType::current() sınav dönemi tarihlerini ayarlardan okuyup bugünün sınav türünü seçer;
 * bitiş tarihi ayarı yoksa başlangıçtan dönem süresi kadar sonrası kullanılır.
 */
class ExamTypeCurrentTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->getDb()->exec("DELETE FROM settings WHERE `group` = 'exam' AND `key` LIKE '%\\_date'");
        $stmt = $this->getDb()->prepare("INSERT INTO settings (`key`, `value`, `type`, `group`) VALUES (?, ?, 'string', 'exam')");
        foreach ([
            'midterm_start_date' => '2096-11-09',
            'midterm_end_date' => '2096-11-15',
            'final_start_date' => '2097-01-04',
            // final_end_date bilerek yok: başlangıç + 14 gün - 1 = 2097-01-17
            'makeup_start_date' => '2097-01-19',
            'makeup_end_date' => '2097-01-24',
        ] as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }

    public function testMidtermUntilMidtermEnds(): void
    {
        $this->assertSame(ExamType::MIDTERM, ExamType::current(new \DateTimeImmutable('2096-11-15')));
    }

    public function testFinalAfterMidtermEnds(): void
    {
        $this->assertSame(ExamType::FINAL, ExamType::current(new \DateTimeImmutable('2096-11-16')));
    }

    public function testFinalEndFallsBackToStartPlusTwoWeeks(): void
    {
        $this->assertSame(ExamType::FINAL, ExamType::current(new \DateTimeImmutable('2097-01-17')));
        $this->assertSame(ExamType::MAKEUP, ExamType::current(new \DateTimeImmutable('2097-01-18')));
    }
}
