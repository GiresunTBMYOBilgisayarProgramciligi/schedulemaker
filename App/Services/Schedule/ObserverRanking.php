<?php

namespace App\Services\Schedule;

use App\Models\User;

/**
 * Sınav gözetmeni seçim listesinin sıralaması.
 *
 * Her gözetmen için bir puan hesaplanır; yüksek puan üstte listelenir:
 *
 *   puan = 100 × (sınav saatini tercih ediyor)
 *        +  30 × (o gün dersi var)
 *        +  15 × (o gün başka sınavı var)
 *        −   5 × min(görev sayısı − listedeki en az görev sayısı, 6)
 *
 * - Tercih edilen saat her zaman belirleyicidir: tercih eden en düşük puan (100 − 30 = 70),
 *   tercih etmeyen en yüksek puandan (30 + 15 = 45) büyüktür.
 * - O gün okulda olmak (ders, sınav) öne çıkarır; ancak görev yükü bu avantajı törpüler:
 *   o gün dersi olan ama en az görevliden 6 fazla görevi olan hoca, dersi olmayan en az görevliyle eşitlenir.
 *   Böylece görev dağılımı dengelenir.
 * - Eşit puanda daha az görevli olan, o da eşitse sunucudan gelen sıra (usort kararlıdır) korunur.
 */
class ObserverRanking
{
    public const PREFERRED_WEIGHT = 100;
    public const LESSON_WEIGHT = 30;
    public const EXAM_WEIGHT = 15;
    public const DUTY_STEP = 5;
    public const DUTY_CAP = 6;

    /**
     * @param User[] $observers prefers_slot, day_has_lesson, day_has_exam ve exam_duty_count alanları doldurulmuş gözetmenler
     * @return User[] Sıralanmış gözetmenler (her birine rank_score yazılır)
     */
    public static function sort(array $observers): array
    {
        if (empty($observers)) {
            return [];
        }

        $minDuty = min(array_map(fn(User $o) => (int)($o->exam_duty_count ?? 0), $observers));
        foreach ($observers as $observer) {
            $observer->rank_score = self::score($observer, $minDuty);
        }

        usort($observers, fn(User $a, User $b) => [$b->rank_score, (int)$a->exam_duty_count] <=> [$a->rank_score, (int)$b->exam_duty_count]);

        return $observers;
    }

    public static function score(User $observer, int $minDuty = 0): int
    {
        $extraDuty = max(0, (int)($observer->exam_duty_count ?? 0) - $minDuty);

        return self::PREFERRED_WEIGHT * (int)!empty($observer->prefers_slot)
            + self::LESSON_WEIGHT * (int)!empty($observer->day_has_lesson)
            + self::EXAM_WEIGHT * (int)!empty($observer->day_has_exam)
            - self::DUTY_STEP * min($extraDuty, self::DUTY_CAP);
    }
}
