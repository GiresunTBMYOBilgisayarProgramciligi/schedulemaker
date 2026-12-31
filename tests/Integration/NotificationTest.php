<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Controllers\NotificationController;
use App\Core\Mailer;
use App\DTOs\PushSubscriptionDTO;
use App\DTOs\ScheduleNoteDTO;
use App\Enums\NotificationType;
use App\Events\ScheduleChangesNotifiedEvent;
use App\Events\ScheduleNoteDeletedEvent;
use App\Events\ScheduleNoteStatusUpdatedEvent;
use App\Events\SchedulePublishedEvent;
use App\Events\UserForgotPasswordEvent;
use App\Core\EventDispatcher;
use App\Exceptions\ValidationException;
use App\Models\ScheduleNote;
use App\Models\User;
use App\Policies\ScheduleNotePolicy;
use App\Notifications\Notification;
use App\Services\Notification\NotificationService;
use App\Services\Notification\ProgramFollowService;
use App\Services\Notification\PushService;
use App\Services\Schedule\SchedulePublishService;
use App\Services\ScheduleNoteService;
use App\Validators\PushSubscriptionValidator;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use Tests\BaseTestCase;

class NotificationTest extends BaseTestCase
{
    private int $unitId;
    private int $departmentId;
    private int $programId;

    protected function setUp(): void
    {
        parent::setUp();
        // Yerel veritabanı canlı yedekten kurulmuşsa gerçek abonelikler gönderim sayılarını bozmasın (test sonunda geri alınır)
        $this->getDb()->exec('DELETE FROM push_subscriptions');
        // Yerelde cron da aynı kuyruğu işler; test boyunca beklesin
        $this->assertSame(1, (int)$this->getDb()->query("SELECT GET_LOCK('schedulemaker_push_queue', 20)")->fetchColumn());
        // Yerel kuyrukta bekleyen gerçek kayıtlar testi etkilemesin (test sonunda geri alınır)
        $this->getDb()->exec('DELETE FROM push_queue');
        $this->unitId = $this->insert('units', ['type' => 'myo', 'name' => 'Bildirim Birimi ' . uniqid()]);
        $this->departmentId = $this->insert('departments', ['name' => 'Bildirim Bölümü ' . uniqid(), 'unit_id' => $this->unitId]);
        $this->programId = $this->insert('programs', ['name' => 'Bildirim Programı ' . uniqid(), 'department_id' => $this->departmentId, 'active' => 1]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->getDb()->exec("DO RELEASE_LOCK('schedulemaker_push_queue')");
    }

    private function user(string $role, array $data = []): User
    {
        $id = $this->insert('users', $data + ['name' => 'Bildirim', 'last_name' => ucfirst($role), 'mail' => uniqid($role) . '@example.com', 'role' => $role]);

        return (new User())->find($id);
    }

    private function lecturer(): User
    {
        return $this->user('lecturer', ['unit_id' => $this->unitId, 'department_id' => $this->departmentId, 'program_id' => $this->programId]);
    }

    private function saveNote(User $lecturer, string $text = 'Salı olmasın', ?User $author = null): void
    {
        (new ScheduleNoteService())->saveNote(new ScheduleNoteDTO($lecturer->id, '2026 - 2027', 'Güz', 'lesson', $text), $author);
    }

    private function notifications(User $user): array
    {
        return (new NotificationService())->latest($user);
    }

    /** Oturumdaki kullanıcıyı değiştirir */
    private function login(User $user): void
    {
        $this->resetAuth();
        $_SESSION[$_ENV['SESSION_KEY']] = $user->id;
    }

    private function subscribe(User $user, string $name): void
    {
        $keys = VAPID::createVapidKeys();
        (new PushService())->subscribe($user, new PushSubscriptionDTO("https://fcm.googleapis.com/fcm/send/$name", $keys['publicKey'], rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')));
    }

    private function processQueue(array $responses, array &$requests = []): array
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($requests));

        return (new PushService(new Client(['handler' => $stack])))->processQueue();
    }

    private function rowCount(string $table): int
    {
        return (int)$this->getDb()->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }

    public function testNoteIsAnnouncedToEveryoneWhoCanManageItButNotToOthers(): void
    {
        $lecturer = $this->lecturer();
        $submanager = $this->user('submanager', ['unit_id' => $this->unitId]);
        $chair = $this->user('department_head', ['unit_id' => $this->unitId, 'department_id' => $this->departmentId]);
        $this->getDb()->exec("UPDATE departments SET chairperson_id = {$chair->id} WHERE id = {$this->departmentId}");
        $permitted = $this->user('lecturer');
        $this->insert('settings', ['`key`' => "user_{$permitted->id}", 'value' => json_encode(['programs' => [$this->programId => ['manage_schedule']]]), 'type' => 'json', '`group`' => 'permissions']);

        $otherUnit = $this->insert('units', ['type' => 'myo', 'name' => 'Diğer Birim ' . uniqid()]);
        $otherSubmanager = $this->user('submanager', ['unit_id' => $otherUnit]);
        $otherChair = $this->user('department_head', ['unit_id' => $otherUnit]);
        $colleague = $this->lecturer();

        // Notu yazan hoca oturumdayken alıcılar kendi yetkilerine göre belirlenmelidir
        $this->login($lecturer);
        $this->saveNote($lecturer, author: $lecturer);

        foreach ([$submanager, $chair, $permitted] as $recipient) {
            $this->assertCount(1, $this->notifications($recipient), $recipient->last_name . ' ' . $recipient->role);
            $this->assertTrue(Mailer::hasSent('Yeni Program Notu', $recipient->mail));
        }
        foreach ([$lecturer, $otherSubmanager, $otherChair, $colleague] as $other) {
            $this->assertCount(0, $this->notifications($other), $other->last_name . ' ' . $other->role);
            $this->assertFalse(Mailer::hasSent('Yeni Program Notu', $other->mail));
        }
        $this->assertSame("/admin/profile/{$lecturer->id}#notes", $this->notifications($submanager)[0]['url']);
        // Profili göremeyen yetkili, notu gördüğü düzenleme sayfasına gider
        $this->assertSame("/admin/editschedule?lecturer_id={$lecturer->id}", $this->notifications($permitted)[0]['url']);
        $this->assertStringNotContainsString('Salı olmasın', $this->notifications($submanager)[0]['body']);
    }

    /**
     * Hoca bir bölümde yalnızca Güz'de ders veriyorsa Bahar notunu o bölümün başkanı görmez ve bildirim almaz.
     */
    public function testNoteIsVisibleOnlyToDepartmentsTaughtInThatPeriod(): void
    {
        $lecturer = $this->lecturer();
        $homeChair = $this->user('department_head', ['unit_id' => $this->unitId]);
        $this->getDb()->exec("UPDATE departments SET chairperson_id = {$homeChair->id} WHERE id = {$this->departmentId}");
        $manager = $this->user('manager', ['unit_id' => $this->unitId]);

        // Aynı birimde başka bir bölüm; hoca orada yalnızca Güz döneminde ders veriyor
        $chair = $this->user('department_head', ['unit_id' => $this->unitId]);
        $permitted = $this->user('lecturer');
        $departmentId = $this->insert('departments', ['name' => 'Güz Bölümü ' . uniqid(), 'unit_id' => $this->unitId, 'chairperson_id' => $chair->id]);
        $programId = $this->insert('programs', ['name' => 'Güz Programı ' . uniqid(), 'department_id' => $departmentId]);
        $this->insert('settings', ['`key`' => "user_{$permitted->id}", 'value' => json_encode(['departments' => [$departmentId => ['manage_schedule']]]), 'type' => 'json', '`group`' => 'permissions']);
        $lessonId = $this->insert('lessons', ['name' => 'Güz Dersi', 'code' => 'GUZ' . random_int(100000, 999999), 'department_id' => $departmentId, 'program_id' => $programId, 'semester_no' => 1, 'hours' => 2, 'size' => 10]);
        $this->insert('lesson_assignments', ['lesson_id' => $lessonId, 'lecturer_id' => $lecturer->id, 'semester' => 'Güz', 'academic_year' => '2026 - 2027']);

        $service = new ScheduleNoteService();
        $spring = $service->saveNote(new ScheduleNoteDTO($lecturer->id, '2026 - 2027', 'Bahar', 'lesson', 'Bahar notu'), $lecturer);
        foreach ([$homeChair, $manager] as $recipient) {
            $this->assertCount(1, $this->notifications($recipient));
        }
        foreach ([$chair, $permitted] as $other) {
            $this->assertCount(0, $this->notifications($other));
            $this->assertFalse(Mailer::hasSent('Yeni Program Notu', $other->mail));
        }

        $autumn = $service->saveNote(new ScheduleNoteDTO($lecturer->id, '2026 - 2027', 'Güz', 'lesson', 'Güz notu'), $lecturer);
        $policy = new ScheduleNotePolicy();
        foreach ([$chair, $permitted] as $editor) {
            $this->assertCount(1, $this->notifications($editor));
            $this->assertTrue($policy->view($editor, $autumn));
            $this->assertFalse($policy->view($editor, $spring));
            $this->assertFalse($policy->delete($editor, $spring));
        }
        // Profilde de yalnızca yetkili olduğu dönemin notu görünür; diğeri okundu işaretlenmez
        $this->assertSame([$autumn->id], array_column($service->getNotesForUserByEditor($lecturer->id, $chair), 'id'));
        $this->assertSame('pending', $this->getDb()->query("SELECT status FROM schedule_notes WHERE id = {$spring->id}")->fetchColumn());
    }

    public function testAuthorizationOfOthersDoesNotDependOnTheSessionUser(): void
    {
        $lecturer = $this->lecturer();
        $admin = $this->user('admin');
        $stranger = $this->user('department_head');

        $this->login($admin);
        $this->saveNote($lecturer, author: $admin);

        $this->assertCount(0, $this->notifications($stranger));
        // Not hoca adına yazıldığında hocaya da bildirilir, yazana bildirilmez
        $this->assertCount(1, $this->notifications($lecturer));
        $this->assertSame('/admin/profile#notes', $this->notifications($lecturer)[0]['url']);
        $this->assertCount(0, $this->notifications($admin));
    }

    public function testOnlyChangedNotesAreAnnouncedAgain(): void
    {
        $lecturer = $this->lecturer();
        $submanager = $this->user('submanager', ['unit_id' => $this->unitId]);

        $this->saveNote($lecturer);
        $this->saveNote($lecturer);
        $this->assertCount(1, $this->notifications($submanager));

        $this->saveNote($lecturer, 'Çarşamba olmasın');
        $this->assertCount(2, $this->notifications($submanager));
        $this->assertStringContainsString('güncellendi', $this->notifications($submanager)[0]['title']);
    }

    public function testMailedInformationIsAlsoShownInTheSite(): void
    {
        $lecturer = $this->lecturer();
        $editor = $this->user('admin');
        $schedule = ['owner_type' => 'user', 'owner_id' => $lecturer->id, 'semester_no' => 1, 'semester' => 'Güz', 'academic_year' => '2026 - 2027', 'is_published' => 1];
        $note = new ScheduleNote();
        $note->fill(['user_id' => $lecturer->id, 'academic_year' => '2026 - 2027', 'semester' => 'Güz', 'schedule_type' => 'final-exam', 'note' => 'x', 'status' => 'rejected']);

        $dispatcher = EventDispatcher::getInstance();
        $dispatcher->dispatch(new SchedulePublishedEvent($this->insert('schedules', $schedule + ['type' => 'final-exam'])));
        $dispatcher->dispatch(new ScheduleChangesNotifiedEvent($lecturer->id, [['action' => 'moved'], ['action' => 'moved']]));
        $dispatcher->dispatch(new ScheduleNoteStatusUpdatedEvent($note, $lecturer, $editor));
        $dispatcher->dispatch(new ScheduleNoteDeletedEvent($note, $lecturer, $editor));

        $this->assertSame([
            ['Program notunuz silindi', '/admin/profile#notes'],
            ['Program notunuz: Reddedildi', '/admin/profile#notes'],
            ['Programınızda değişiklik yapıldı', '/admin/profile#schedule'],
            ['Final programınız yayınlandı', '/admin/profile#exams'],
        ], array_map(fn(array $n) => [$n['title'], $n['url']], $this->notifications($lecturer)));
        $this->assertSame(4, count(Mailer::getSentMails()));
    }

    public function testProgramPublishNotifiesStaffAndVisitingLecturers(): void
    {
        $staff = $this->lecturer();
        $visitor = $this->user('lecturer', ['mail' => '']);
        $lessonId = $this->insert('lessons', ['name' => 'Bildirim Dersi', 'code' => 'BLD' . random_int(100000, 999999), 'department_id' => $this->departmentId, 'program_id' => $this->programId, 'semester_no' => 1, 'hours' => 2, 'size' => 10]);
        $this->insert('lesson_assignments', ['lesson_id' => $lessonId, 'lecturer_id' => $visitor->id, 'semester' => 'Güz', 'academic_year' => '2026 - 2027']);
        $scheduleId = $this->insert('schedules', ['type' => 'lesson', 'owner_type' => 'program', 'owner_id' => $this->programId, 'semester_no' => 1, 'semester' => 'Güz', 'academic_year' => '2026 - 2027', 'is_published' => 0]);
        $this->login($this->user('admin'));

        $result = (new SchedulePublishService())->togglePublish($scheduleId);

        $this->assertSame([1, 1], [$result['cross_unit_notified'], $result['staff_notified']]);
        $this->assertSame('Programınızın Ders programı yayınlandı', $this->notifications($staff)[0]['title']);
        // E-postası olmayan hoca da site içinden haberdar olur
        $this->assertSame('Ders verdiğiniz bir programın Ders programı yayınlandı', $this->notifications($visitor)[0]['title']);
    }

    public function testFailingMailDoesNotStopOtherChannels(): void
    {
        $user = $this->lecturer();
        $notification = new class extends Notification {
            public function type(): NotificationType { return NotificationType::SCHEDULE_CHANGED; }
            public function title(): string { return 'Başlık'; }
            public function body(): string { return 'Metin'; }
            public function url(): string { return '/'; }
            public function sendMail(User $user): bool { throw new \RuntimeException('e-posta hatası'); }
        };

        $this->assertTrue((new NotificationService())->notify($user, $notification));
        $this->assertCount(1, $this->notifications($user));
    }

    public function testPreferencesDecideTheChannels(): void
    {
        $lecturer = $this->lecturer();
        $submanager = $this->user('submanager', ['unit_id' => $this->unitId]);
        $this->subscribe($submanager, 'cihaz');
        $this->login($submanager);

        $preferences = (new NotificationService())->preferences($submanager);
        $this->assertNotContains(false, array_merge(...array_map('array_values', array_values($preferences))));

        $preferences[NotificationType::NOTE_ADDED->value] = ['mail' => false, 'in_app' => false, 'push' => true];
        (new NotificationController())->savePreferences(['preferences' => $preferences]);
        $this->saveNote($lecturer);

        $this->assertCount(0, $this->notifications($submanager));
        $this->assertFalse(Mailer::hasSent('Yeni Program Notu', $submanager->mail));
        $this->assertSame(1, $this->rowCount('push_queue'));
    }

    public function testPasswordResetMailCannotBeTurnedOffAndTokenIsOnlyInTheMail(): void
    {
        $user = $this->lecturer();
        $this->subscribe($user, 'cihaz');
        $this->login($user);
        $preferences = (new NotificationService())->preferences($user);
        $preferences[NotificationType::ACCOUNT_SECURITY->value]['mail'] = false;
        (new NotificationController())->savePreferences(['preferences' => $preferences]);

        EventDispatcher::getInstance()->dispatch(new UserForgotPasswordEvent($user, 'gizli-token'));

        $this->assertTrue(Mailer::hasSent('Şifre Sıfırlama', $user->mail));
        $stored = json_encode($this->notifications($user)) . $this->getDb()->query('SELECT payload FROM push_queue')->fetchColumn();
        $this->assertStringContainsString('istendi', $stored);
        $this->assertStringNotContainsString('gizli-token', $stored);
    }

    public function testIncompletePreferencesAreRejected(): void
    {
        $this->login($this->lecturer());
        $this->expectException(ValidationException::class);
        (new NotificationController())->savePreferences(['preferences' => ['note_added' => ['mail' => true]]]);
    }

    public function testNotificationsBelongToTheirOwner(): void
    {
        $lecturer = $this->lecturer();
        $submanager = $this->user('submanager', ['unit_id' => $this->unitId]);
        $this->saveNote($lecturer);
        $service = new NotificationService();
        $id = (int)$this->notifications($submanager)[0]['id'];

        $this->assertSame('/admin/notifications', $service->open($lecturer, $id));
        $this->assertSame(1, $service->unreadCount($submanager));
        $this->assertSame("/admin/profile/{$lecturer->id}#notes", $service->open($submanager, $id));
        $this->assertSame(0, $service->unreadCount($submanager));
    }

    public function testQueueSendsEncryptedNotificationToEachDevice(): void
    {
        $lecturer = $this->lecturer();
        $submanager = $this->user('submanager', ['unit_id' => $this->unitId]);
        $this->subscribe($submanager, 'telefon');
        $this->subscribe($submanager, 'bilgisayar');
        $this->saveNote($lecturer);

        $requests = [];
        $this->assertSame(['sent' => 2, 'failed' => 0], $this->processQueue([new Response(201), new Response(201)], $requests));
        $this->assertSame(0, $this->rowCount('push_queue'));
        $request = $requests[0]['request'];
        $this->assertSame('/fcm/send/telefon', $request->getUri()->getPath());
        $this->assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
        $this->assertSame('high', $request->getHeaderLine('Urgency'));
        $this->assertStringNotContainsString('program notu', (string)$request->getBody());
    }

    public function testExpiredSubscriptionIsDeletedAndTemporaryErrorIsRetriedThreeTimes(): void
    {
        $lecturer = $this->lecturer();
        $submanager = $this->user('submanager', ['unit_id' => $this->unitId]);
        $this->subscribe($submanager, 'silinmis');
        $this->subscribe($submanager, 'gecici-hata');
        $this->saveNote($lecturer);
        $count = "SELECT COUNT(*) FROM push_subscriptions WHERE user_id = {$submanager->id}";

        $this->assertSame(['sent' => 0, 'failed' => 2], $this->processQueue([new Response(410), new Response(503)]));
        $this->assertSame(1, (int)$this->getDb()->query($count)->fetchColumn());
        $this->assertSame(1, $this->rowCount('push_queue'));

        $this->processQueue([new Response(503)]);
        $this->processQueue([new Response(503)]);
        $this->assertSame(0, $this->rowCount('push_queue'));
        $this->assertSame(1, (int)$this->getDb()->query($count)->fetchColumn());
    }

    public function testSharedBrowserMovesToTheNewUserAndOnlyOwnerCanUnsubscribe(): void
    {
        $first = $this->lecturer();
        $second = $this->lecturer();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/ortak';
        $this->subscribe($first, 'ortak');
        $this->subscribe($second, 'ortak');
        $owner = 'SELECT user_id FROM push_subscriptions WHERE endpoint_hash = "' . hash('sha256', $endpoint) . '"';
        $this->assertSame($second->id, (int)$this->getDb()->query($owner)->fetchColumn());

        $this->login($first);
        (new NotificationController())->unsubscribe(['endpoint' => $endpoint]);
        $this->assertSame($second->id, (int)$this->getDb()->query($owner)->fetchColumn());
        $this->login($second);
        (new NotificationController())->unsubscribe(['endpoint' => $endpoint]);
        $this->assertFalse($this->getDb()->query($owner)->fetchColumn());
    }

    private function follow(string $name, int $classNo = 1, ?int $programId = null): array
    {
        $request = ['program_id' => $programId ?? $this->programId, 'class_no' => $classNo];
        (new NotificationController())->follow($request + ['subscription' => [
            'endpoint' => "https://fcm.googleapis.com/fcm/send/$name",
            'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')],
        ]]);

        return $request + ['endpoint' => "https://fcm.googleapis.com/fcm/send/$name"];
    }

    private function classSchedule(string $type, int $semesterNo = 1, int $published = 1): int
    {
        return $this->insert('schedules', ['type' => $type, 'owner_type' => 'program', 'owner_id' => $this->programId, 'semester_no' => $semesterNo,
            'semester' => 'Güz', 'academic_year' => \App\Helpers\getSettingValue('academic_year'), 'is_published' => $published]);
    }

    private function followedLesson(string $name): int
    {
        return $this->insert('lessons', ['name' => $name, 'code' => 'TKP' . random_int(100000, 999999), 'department_id' => $this->departmentId,
            'program_id' => $this->programId, 'semester_no' => 1, 'hours' => 2, 'size' => 10]);
    }

    private function item(int $schedule, int $lesson, string $start, string $end, array $assignments = [], ?int $lecturer = null): int
    {
        return $this->insert('schedule_items', ['schedule_id' => $schedule, 'day_index' => 0, 'week_index' => 0, 'start_time' => $start, 'end_time' => $end, 'status' => 'single',
            'data' => serialize([['lesson_id' => $lesson, 'lecturer_id' => $lecturer, 'classroom_id' => null]]), 'detail' => serialize(['assignments' => $assignments])]);
    }

    /** @return array<int, array{title: string, body: string, url: string}> */
    private function queued(): array
    {
        return array_map(fn(string $payload) => json_decode($payload, true), $this->getDb()->query('SELECT payload FROM push_queue ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function announceAt(string $time): int
    {
        return (new ProgramFollowService())->announceChanges(new \DateTimeImmutable($time));
    }

    public function testStudentFollowingTheClassHearsThatItsProgramIsPublished(): void
    {
        $this->resetAuth();
        $this->follow('birinci-sinif');
        $this->follow('ikinci-sinif', 2);
        $first = $this->classSchedule('final-exam', 1, 0);
        $second = $this->classSchedule('lesson', 3, 0);
        $this->item($second, $this->followedLesson('Matematik'), '09:00', '09:50');
        $this->login($this->user('admin'));

        (new SchedulePublishService())->togglePublish($first);
        $queued = $this->queued();
        $this->assertCount(1, $queued);
        $this->assertSame('Final programı yayınlandı', $queued[0]['title']);
        $this->assertStringEndsWith(' 1. sınıf', $queued[0]['body']);
        $this->assertStringContainsString("program_id={$this->programId}&semester_no=1&type=final-exam", $queued[0]['url']);

        (new SchedulePublishService())->togglePublish($first);
        $this->assertCount(1, $this->queued(), 'Yayından kaldırma bildirilmez');
        (new SchedulePublishService())->bulkPublishByScope('program', $this->programId, 'Güz', \App\Helpers\getSettingValue('academic_year'), 'lesson');
        $this->assertStringEndsWith(' 2. sınıf', $this->queued()[1]['body'] ?? '', 'Toplu yayında 2. sınıfa bildirilmeli');
        $this->assertSame(['sent' => 2, 'failed' => 0], $this->processQueue([new Response(201), new Response(201)]));
    }

    public function testFinishedChangesOfPublishedProgramAreAnnouncedOnce(): void
    {
        $this->follow('ogrenci');
        $schedule = $this->classSchedule('final-exam');
        $moved = $this->followedLesson('Ağ Temelleri');
        $kept = $this->followedLesson('Matematik');
        $item = $this->item($schedule, $moved, '09:00', '10:00', [['classroom_id' => 1, 'observer_id' => 5]]);
        $this->item($schedule, $kept, '11:00', '12:00', [['classroom_id' => 1, 'observer_id' => 5]]);
        $set = fn(string $column, string $value) => $this->getDb()->prepare("UPDATE schedule_items SET $column = ? WHERE id = ?")->execute([$value, $item]);

        $this->assertSame(0, $this->announceAt('2026-12-28 10:00'), 'İlk çalıştırma başlangıç hâlini kaydeder');
        $set('detail', serialize(['assignments' => [['classroom_id' => 1, 'observer_id' => 6]]]));
        $this->announceAt('2026-12-28 10:01');
        $this->assertSame(0, $this->announceAt('2026-12-28 11:00'), 'Gözetmen değişikliği bildirilmez');

        $set('start_time', '08:00');
        $this->assertSame(0, $this->announceAt('2026-12-28 11:01'));
        $set('start_time', '08:30');
        $this->assertSame(0, $this->announceAt('2026-12-28 11:20'));
        $this->assertSame(0, $this->announceAt('2026-12-28 11:45'), 'Süre son değişiklikten başlar');
        $this->assertSame(1, $this->announceAt('2026-12-28 11:50'));
        $this->assertSame(0, $this->announceAt('2026-12-28 13:00'));
        $this->assertSame('Final programı değişti', $this->queued()[0]['title']);
        $this->assertStringEndsWith(' 1. sınıf: Ağ Temelleri', $this->queued()[0]['body']);

        // Geri alınan taşıma bildirilmez; gece biten değişiklik sabaha kalır, silinen sınav da değişikliktir
        $set('start_time', '08:00');
        $this->announceAt('2026-12-28 14:00');
        $set('start_time', '08:30');
        $this->announceAt('2026-12-28 14:10');
        $this->assertSame(0, $this->announceAt('2026-12-28 15:00'));
        $this->getDb()->exec("DELETE FROM schedule_items WHERE id = $item");
        $this->announceAt('2026-12-28 23:00');
        $this->assertSame(0, $this->announceAt('2026-12-29 07:59'));
        $this->assertSame(1, $this->announceAt('2026-12-29 08:00'));
    }

    public function testSplittingALessonIsNotAChangeButItsLecturerIs(): void
    {
        $this->follow('ogrenci');
        $schedule = $this->classSchedule('lesson');
        $lesson = $this->followedLesson('Matematik');
        $item = $this->item($schedule, $lesson, '09:00', '11:50', [], 5);
        $this->announceAt('2026-12-28 10:00');

        $this->getDb()->exec("UPDATE schedule_items SET end_time = '09:50' WHERE id = $item");
        $second = $this->item($schedule, $lesson, '10:00', '11:50', [], 5);
        $this->announceAt('2026-12-28 10:01');
        $this->assertSame(0, $this->announceAt('2026-12-28 11:00'));

        $this->getDb()->prepare('UPDATE schedule_items SET data = ? WHERE id = ?')->execute([serialize([['lesson_id' => $lesson, 'lecturer_id' => 6, 'classroom_id' => null]]), $second]);
        $this->announceAt('2026-12-28 11:01');
        $this->assertSame(1, $this->announceAt('2026-12-28 11:31'));
    }

    public function testStudentCanUnfollowAndUnusedDeviceIsDeletedButUsersDeviceIsKept(): void
    {
        $find = fn(string $name) => $this->getDb()->query('SELECT COUNT(*) FROM push_subscriptions WHERE endpoint_hash = "' . hash('sha256', "https://fcm.googleapis.com/fcm/send/$name") . '"')->fetchColumn();
        $first = $this->follow('ogrenci');
        $second = $this->follow('ogrenci', 2);
        $controller = new NotificationController();
        $controller->unfollow($first);
        $this->assertSame(1, (int)$find('ogrenci'));
        $controller->unfollow($second);
        $this->assertSame(0, (int)$find('ogrenci'));

        $lecturer = $this->lecturer();
        $this->subscribe($lecturer, 'hoca');
        $controller->unfollow($this->follow('hoca'));
        $owner = $this->getDb()->query('SELECT user_id FROM push_subscriptions WHERE endpoint_hash = "' . hash('sha256', 'https://fcm.googleapis.com/fcm/send/hoca') . '"')->fetchColumn();
        $this->assertSame($lecturer->id, (int)$owner);
    }

    public function testDeviceKeepsOnlyTheNewestFollows(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $program = $this->insert('programs', ['name' => "Takip $i " . uniqid(), 'department_id' => $this->departmentId, 'active' => 1]);
            $this->follow('ogrenci', 1, $program);
        }
        $this->assertSame(10, (int)$this->getDb()->query("SELECT COUNT(*) FROM push_follows WHERE program_id IN (SELECT id FROM programs WHERE department_id = {$this->departmentId})")->fetchColumn());
    }

    public function testInvalidFollowsAreRejected(): void
    {
        foreach ([[0, 1], [$this->programId, 0], [$this->programId, 7], [PHP_INT_MAX, 1]] as [$programId, $classNo]) {
            try {
                $this->follow('ogrenci', $classNo, $programId);
                $this->fail("Kabul edildi: $programId / $classNo");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    /**
     * @dataProvider unsafeEndpoints
     */
    public function testServerDoesNotSendRequestsToArbitraryAddresses(string $endpoint): void
    {
        $this->expectException(ValidationException::class);
        (new PushSubscriptionValidator())->validate(['endpoint' => $endpoint, 'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => 'AAAAAAAAAAAAAAAAAAAAAA']]);
    }

    public static function unsafeEndpoints(): array
    {
        return [
            ['http://fcm.googleapis.com/x'],
            ['https://127.0.0.1/x'],
            ['https://fcm.googleapis.com.evil.com/x'],
            ['https://evilfcm.googleapis.com.tr/x'],
            ['https://notfcm.googleapis.com/x'],
            ['https://fcm.googleapis.com:8080/x'],
            ['https://user@fcm.googleapis.com/x'],
            ['https://evil.com\\@fcm.googleapis.com/x'],
            ["https://fcm.googleapis.com/x\n"],
        ];
    }

    public function testKnownPushServicesAreAccepted(): void
    {
        $keys = ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => 'AAAAAAAAAAAAAAAAAAAAAA'];
        foreach (['https://fcm.googleapis.com/fcm/send/a:b-c_d', 'https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/x', 'https://wns2-db5p.notify.windows.com/w/?token=x%3d'] as $endpoint) {
            $this->assertSame($endpoint, (new PushSubscriptionValidator())->getDTO(['endpoint' => $endpoint, 'keys' => $keys])->endpoint);
        }
    }
}
