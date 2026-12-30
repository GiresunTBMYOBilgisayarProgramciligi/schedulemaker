<?php

namespace App\Services\Schedule\ExamRules;

use App\Helpers\TimeHelper;

/**
 * Salonları yetmediği için yarım kalan sınavın kalan kısmı, sınavın mevcut saatinden başka bir saate konuyorsa uyarır.
 * Bilerek iki oturum yapılabildiği için engellemez.
 */
class SplitExamRule implements ExamWarningRule
{
    public function title(): string
    {
        return 'Bu dersin sınavı başka bir saatte de var';
    }

    public function description(): string
    {
        return 'Devam ederseniz öğrenciler iki ayrı oturumda sınava girer. Amacınız eksik kalan öğrencilere salon '
            . 'bulmaksa vazgeçip ders listesindeki "Salon ekle" düğmesini kullanın.';
    }

    public function check(ExamRuleContext $context): array
    {
        $warnings = [];
        foreach ($context->newExams() as $exam) {
            $dto = $exam['dto'];
            // Sınav kendi saatinde düzenleniyor (salon/gözetmen değişikliği)
            if ($context->isEditedInPlace($dto)) {
                continue;
            }
            $type = (string) $exam['schedule']->type;
            $others = array_filter(
                $context->otherSessions($exam['lesson'], $exam['schedule']),
                fn(array $slot) => [$slot['week_index'], $slot['day_index'], substr($slot['start_time'], 0, 5)]
                    !== [$dto->weekIndex, $dto->dayIndex, substr($dto->startTime, 0, 5)]
            );
            if ($others) {
                $warnings[] = $exam['label'] . ' dersinin sınavı '
                    . implode(', ', array_map(fn(array $slot) => TimeHelper::examSlotLabel($type, $slot), $others))
                    . ' saatinde; yeni oturum '
                    . TimeHelper::examSlotLabel($type, ['week_index' => $dto->weekIndex, 'day_index' => $dto->dayIndex, 'start_time' => $dto->startTime])
                    . ' saatine ekleniyor.';
            }
        }

        return array_values(array_unique($warnings));
    }
}
