<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Schedule\ObserverRanking;
use PHPUnit\Framework\TestCase;

class ObserverRankingTest extends TestCase
{
    private function observer(int $id, bool $prefers = false, bool $lesson = false, bool $exam = false, int $duty = 0): User
    {
        $user = new User();
        $user->id = $id;
        $user->prefers_slot = $prefers;
        $user->day_has_lesson = $lesson;
        $user->day_has_exam = $exam;
        $user->exam_duty_count = $duty;
        return $user;
    }

    private function order(array $observers): array
    {
        return array_map(fn(User $u) => $u->id, ObserverRanking::sort($observers));
    }

    public function testPreferredSlotAlwaysComesFirst(): void
    {
        // Tercih eden en yüklü hoca bile, dersi ve sınavı olan görevsiz hocanın önündedir
        $this->assertSame([1, 2], $this->order([
            $this->observer(2, lesson: true, exam: true, duty: 0),
            $this->observer(1, prefers: true, duty: 20),
        ]));
    }

    public function testLessonDayBeatsNoLessonWhenDutiesAreClose(): void
    {
        $this->assertSame([1, 2], $this->order([
            $this->observer(2, duty: 0),
            $this->observer(1, lesson: true, duty: 3),
        ]));
    }

    public function testHeavyDutyLoadOutweighsLessonDay(): void
    {
        // 6'dan fazla ek görev, "o gün dersi var" avantajını siler; eşitlikte az görevli önde
        $this->assertSame([2, 1], $this->order([
            $this->observer(1, lesson: true, duty: 8),
            $this->observer(2, duty: 0),
        ]));
    }

    public function testFewerDutiesFirstWithinSameSituation(): void
    {
        $this->assertSame([3, 1, 2], $this->order([
            $this->observer(1, duty: 2),
            $this->observer(2, duty: 4),
            $this->observer(3, duty: 1),
        ]));
    }

    public function testLessonDayRanksAboveExamDay(): void
    {
        $this->assertSame([1, 2, 3], $this->order([
            $this->observer(3),
            $this->observer(2, exam: true),
            $this->observer(1, lesson: true),
        ]));
    }
}
