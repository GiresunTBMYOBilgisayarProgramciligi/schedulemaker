<?php

namespace App\Services\Notification;

use App\DTOs\ProgramFollowDTO;
use App\DTOs\PushSubscriptionDTO;
use App\Enums\ExamType;
use App\Exceptions\ValidationException;
use App\Models\Program;
use App\Models\Schedule;
use App\Repositories\ProgramFollowRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\PushSubscriptionRepository;
use App\Repositories\ScheduleRepository;
use App\Services\BaseService;
use DateTimeImmutable;
use Throwable;
use function App\Helpers\getClassFromSemesterNo;
use function App\Helpers\getSettingValue;

/**
 * Giriş yapmamış öğrencilerin telefon/tarayıcı bildirimleri. Öğrenci ana sayfada bir sınıfı takip eder; sınıfın programı
 * yayınlandığında ve yayındaki program değiştiğinde haber verilir.
 *
 * Değişiklikler düzenleme sırasında değil, dakikalık görevde programın son bildirilen hâliyle karşılaştırılarak bulunur:
 * hangi sayfadan yapılırsa yapılsın yakalanır, geri alınan taşımalar ve gözetmen değişiklikleri bildirilmez.
 */
class ProgramFollowService extends BaseService
{
    protected string $logChannel = 'notification';

    private const MAX_FOLLOWS = 10;
    /** Takip bir öğretim yılı içindir; eski kayıtlar silinir */
    private const RETENTION_DAYS = 400;
    /** Düzenleme sürerken her taşımada bildirim gitmesin */
    public const QUIET_MINUTES = 30;
    /** Değişiklikler gece bildirilmez, sabaha kalır */
    private const FIRST_HOUR = 8;
    private const LAST_HOUR = 22;
    private const LISTED_LESSONS = 3;

    private ProgramFollowRepository $repository;

    public function __construct()
    {
        parent::__construct();
        $this->repository = new ProgramFollowRepository();
    }

    public function follow(PushSubscriptionDTO $subscription, ProgramFollowDTO $follow): void
    {
        /** @var Program|null $program */
        $program = (new ProgramRepository())->find($follow->programId);
        if (!$program || !$program->active) {
            throw new ValidationException('Bildirimler açılamadı', ['program_id' => 'Program bulunamadı.']);
        }

        $this->transaction(function () use ($subscription, $follow) {
            $subscriptionId = $this->repository->saveSubscription($subscription);
            $this->repository->follow($subscriptionId, $follow, (string)getSettingValue('academic_year'));
            $this->repository->deleteOldest($subscriptionId, self::MAX_FOLLOWS);
        });
    }

    public function unfollow(string $endpoint, ProgramFollowDTO $follow): void
    {
        $this->transaction(fn() => $this->repository->unfollow($endpoint, $follow));
    }

    /**
     * Sınıf programı yayınlandığında çağrılır. Buradaki hata yayınlamayı durdurmaz.
     *
     * @return int Bildirim gidecek cihaz sayısı
     */
    public function announcePublished(Schedule $schedule): int
    {
        try {
            // Yayınlanan hâl yeni başlangıç noktasıdır; önceki farklar ayrıca bildirilmez
            $this->repository->deleteState((int)$schedule->id);

            return $this->enqueue($schedule, "{$schedule->getScheduleTypeName()} programı yayınlandı", '');
        } catch (Throwable $e) {
            $this->logger->error('Öğrenci bildirimi kuyruğa eklenemedi: ' . $e->getMessage(), $this->logContext(['schedule_id' => $schedule->id, 'exception' => $e]));

            return 0;
        }
    }

    /**
     * Yayındaki programlarda biten değişiklikleri bulup kuyruğa ekler. bin/queue_runner.php dakikada bir çağırır.
     *
     * @return int Kuyruğa eklenen bildirim sayısı
     */
    public function announceChanges(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable();
        $lock = new PushSubscriptionRepository();
        if (!$lock->lockQueue()) {
            return 0;
        }

        try {
            $this->repository->deleteExpired(self::RETENTION_DAYS);
            $rows = $this->repository->followedSchedules();
            $ids = array_map(fn(array $row) => (int)$row['id'], $rows);
            $this->repository->deleteOtherStates($ids);
            if (!$ids) {
                return 0;
            }

            $items = $this->repository->items($ids);
            $queued = 0;
            foreach ($rows as $row) {
                $queued += $this->transaction(fn() => $this->announceIfChanged($row, $items[(int)$row['id']] ?? [], $now));
            }

            return $queued;
        } finally {
            $lock->unlockQueue();
        }
    }

    private function announceIfChanged(array $row, array $items, DateTimeImmutable $now): int
    {
        $id = (int)$row['id'];
        /** @var Schedule $schedule */
        $schedule = (new ScheduleRepository())->find($id);
        $state = $this->state($items, ExamType::isExamType((string)$schedule->type));
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($row['sent_state'] === null) {
            $this->repository->saveState($id, $json);
            return 0;
        }

        $sent = json_decode($row['sent_state'], true, 512, JSON_THROW_ON_ERROR);
        $changed = [];
        foreach ($state + $sent as $lessonId => $lesson) {
            if (($state[$lessonId]['slots'] ?? null) !== ($sent[$lessonId]['slots'] ?? null)) {
                $changed[] = $lesson['name'];
            }
        }
        if (!$changed) {
            if ($row['pending_hash'] !== null) {
                $this->repository->saveState($id, $row['sent_state']);
            }
            return 0;
        }

        $hash = hash('sha256', $json);
        if ($hash !== $row['pending_hash']) {
            $this->repository->saveState($id, $row['sent_state'], $hash, $now->format('Y-m-d H:i:s'));
            return 0;
        }
        $hour = (int)$now->format('G');
        if ($now->modify('-' . self::QUIET_MINUTES . ' minutes') < new DateTimeImmutable($row['changed_at']) || $hour < self::FIRST_HOUR || $hour >= self::LAST_HOUR) {
            return 0;
        }

        $this->repository->saveState($id, $json);

        return $this->enqueue($schedule, "{$schedule->getScheduleTypeName()} programı değişti", ': ' . $this->lessonList($changed));
    }

    private function lessonList(array $names): string
    {
        $names = array_values(array_unique($names));
        sort($names);
        $rest = count($names) - self::LISTED_LESSONS;

        return implode(', ', array_slice($names, 0, self::LISTED_LESSONS)) . ($rest > 0 ? " ve $rest ders daha" : '');
    }

    /**
     * Programın öğrenciyi ilgilendiren hâli: her dersin gün, saat ve derslikleri, ders programında ayrıca hocası.
     * Aynı dersin art arda gelen saatleri birleştirilir; öğenin bölünmesi değişiklik sayılmaz.
     *
     * @return array<int, array{name: string, slots: string[]}>
     */
    private function state(array $items, bool $isExam): array
    {
        $break = $isExam ? 0 : (int)getSettingValue('break', 'lesson', 10);
        $minutes = fn(string $time) => (int)substr($time, 0, 2) * 60 + (int)substr($time, 3, 2);
        $slots = [];
        foreach ($items as $item) {
            $data = @unserialize((string)$item['data'], ['allowed_classes' => false]) ?: [];
            $detail = @unserialize((string)$item['detail'], ['allowed_classes' => false]) ?: [];
            $examRooms = array_map('intval', array_column($detail['assignments'] ?? [], 'classroom_id'));
            sort($examRooms);
            foreach ($data as $entry) {
                if (!is_array($entry) || empty($entry['lesson_id'])) {
                    continue;
                }
                // Sınavda gözetmen öğrenciye gösterilmez, değişmesi de bildirilmez
                $place = $isExam ? implode(',', array_unique($examRooms)) : (int)($entry['classroom_id'] ?? 0) . '/' . (int)($entry['lecturer_id'] ?? 0);
                $key = "{$item['week_index']}|{$item['day_index']}|$place";
                $list = &$slots[(int)$entry['lesson_id']][$key];
                $list ??= [];
                [$start, $end] = [$minutes($item['start_time']), $minutes($item['end_time'])];
                $last = array_key_last($list);
                if ($last !== null && $start - $list[$last][1] <= $break) {
                    $list[$last][1] = max($end, $list[$last][1]);
                } else {
                    $list[] = [$start, $end];
                }
                unset($list);
            }
        }

        $names = $this->repository->lessonNames(array_keys($slots));
        $state = [];
        foreach ($slots as $lessonId => $places) {
            $lessonSlots = [];
            foreach ($places as $key => $times) {
                foreach ($times as [$start, $end]) {
                    $lessonSlots[] = "$key|$start-$end";
                }
            }
            sort($lessonSlots);
            $state[$lessonId] = ['name' => $names[$lessonId] ?? 'Silinen ders', 'slots' => $lessonSlots];
        }
        ksort($state);

        return $state;
    }

    private function enqueue(Schedule $schedule, string $title, string $details): int
    {
        $classNo = (int)getClassFromSemesterNo($schedule->semester_no);
        $program = (new ProgramRepository())->find((int)$schedule->owner_id);
        $url = '/?' . http_build_query([
            'program_id'    => $schedule->owner_id,
            'semester_no'   => $schedule->semester_no,
            'type'          => $schedule->type,
            'semester'      => $schedule->semester,
            'academic_year' => $schedule->academic_year,
        ]);
        // Aynı programın yeni bildirimi cihazda eskisinin yerine geçer
        $payload = json_encode([
            'title' => $title,
            'body'  => "{$program?->name} {$classNo}. sınıf$details",
            'url'   => $url,
            'tag'   => "program-{$schedule->id}",
            'renotify' => true,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $count = $this->repository->enqueue((int)$schedule->owner_id, $classNo, (string)$schedule->academic_year, $payload);
        if ($count > 0) {
            $this->logger->info("Öğrenci bildirimi: $title ({$program?->name} {$classNo}. sınıf$details), $count cihaz", $this->logContext(['schedule_id' => $schedule->id, 'devices' => $count]));
        }

        return $count;
    }
}
