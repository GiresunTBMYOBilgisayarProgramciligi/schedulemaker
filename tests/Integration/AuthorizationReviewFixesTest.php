<?php

namespace Tests\Integration;

use App\Controllers\AdminPageController;
use App\Controllers\BuildingController;
use App\Controllers\BulkActionController;
use App\Controllers\ClassroomController;
use App\Controllers\DepartmentController;
use App\Controllers\LessonController;
use App\Controllers\PermissionController;
use App\Controllers\ProgramController;
use App\Controllers\ScheduleController;
use App\Controllers\SettingsController;
use App\Controllers\UserController;
use App\Core\Database;
use App\Core\Gate;
use App\Enums\UserRole;
use App\Exceptions\AuthorizationException;
use App\Exceptions\ValidationException;
use App\Middlewares\AuthMiddleware;
use App\Models\ScheduleItem;
use App\Models\User;
use App\Policies\ProgramPolicy;
use App\Services\Import\UserImporter;
use App\Services\LessonService;
use App\Validators\SettingsValidator;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\BaseTestCase;

/**
 * Güvenlik incelemesindeki yetki düzeltmelerini, kullanıcının eriştiği uçlar (controller/import) üzerinden doğrular.
 */
class AuthorizationReviewFixesTest extends BaseTestCase
{
    private const SEMESTER = 'Güz';
    private const YEAR = '2025 - 2026';

    private int $seq = 0;
    /** @var array{unit: int, dept: int, prog: int} */
    private array $own;
    /** @var array{unit: int, dept: int, prog: int} */
    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->own = $this->makeUnit();
        $this->other = $this->makeUnit();
    }

    private function makeUnit(): array
    {
        $name = 'AR ' . uniqid() . ++$this->seq;
        $unit = $this->insert('units', ['name' => $name, 'type' => 'myo', 'active' => 1]);
        $dept = $this->insert('departments', ['name' => $name, 'unit_id' => $unit, 'active' => 1]);
        $prog = $this->insert('programs', ['name' => $name, 'department_id' => $dept, 'active' => 1]);
        return compact('unit', 'dept', 'prog') + ['name' => $name];
    }

    private function makeUser(string $role, ?array $place = null, bool $withoutUnit = false): int
    {
        $place ??= $this->own;
        $data = ['name' => 'Deneme', 'last_name' => 'Kisi', 'mail' => uniqid($role) . ++$this->seq . '@test.com', 'role' => $role];
        return $this->insert('users', $withoutUnit ? $data : $data + ['unit_id' => $place['unit'], 'department_id' => $place['dept']]);
    }

    private function makeLesson(?array $place = null, ?int $lecturerId = null, ?string $semester = null, ?string $year = null): int
    {
        $place ??= $this->own;
        $id = $this->insert('lessons', [
            'name' => 'Ders', 'code' => 'AR' . rand(10000, 99999) . ++$this->seq, 'hours' => 2, 'size' => 10,
            'department_id' => $place['dept'], 'program_id' => $place['prog'], 'semester_no' => 1, 'type' => 1, 'classroom_type' => 1,
        ]);
        if ($lecturerId) {
            $this->insert('lesson_assignments', [
                'lesson_id' => $id, 'lecturer_id' => $lecturerId,
                'semester' => $semester ?? self::SEMESTER, 'academic_year' => $year ?? self::YEAR,
            ]);
        }
        return $id;
    }

    private function makeSchedule(string $ownerType, int $ownerId, string $type = 'lesson'): int
    {
        return $this->insert('schedules', [
            'type' => $type, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'semester_no' => 1,
            'semester' => self::SEMESTER, 'academic_year' => self::YEAR, 'is_published' => 0,
        ]);
    }

    private function makeItem(int $scheduleId, int $lessonId): int
    {
        return $this->insert('schedule_items', [
            'schedule_id' => $scheduleId, 'day_index' => 1, 'week_index' => 0, 'start_time' => '09:00', 'end_time' => '09:50',
            'status' => 'single', 'data' => serialize([['lesson_id' => $lessonId, 'lecturer_id' => null, 'classroom_id' => null]]),
        ]);
    }

    private function itemPayload(int $scheduleId, int $lessonId, ?int $itemId = null, int $day = 1): string
    {
        return json_encode([[
            'id' => $itemId, 'schedule_id' => $scheduleId, 'day_index' => $day, 'week_index' => 0,
            'start_time' => '09:00', 'end_time' => '09:50', 'status' => 'single',
            'data' => [['lesson_id' => $lessonId, 'lecturer_id' => null, 'classroom_id' => null]],
        ]]);
    }

    private function actAs(int $userId): void
    {
        $ref = new \ReflectionClass(AuthMiddleware::class);
        $ref->getProperty('currentUser')->setValue(null, (new User())->find($userId));
        $ref->getProperty('isResolved')->setValue(null, true);
    }

    private function grant(int $userId, string $scope, int $targetId, string $permission): void
    {
        $this->getDb()->prepare("INSERT INTO settings (`group`, `key`, `value`, `type`) VALUES ('permissions', ?, ?, 'json')")
            ->execute(["user_$userId", json_encode([$scope => [$targetId => [$permission]]])]);
    }

    private function assertDenied(callable $action, string $message = 'İşlem reddedilmeliydi'): void
    {
        try {
            $action();
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail($message);
    }

    private function roleOf(int $userId): ?string
    {
        return $this->scalar('SELECT role FROM users WHERE id = ?', $userId);
    }

    private function lecturerOf(int $lessonId, string $semester, string $year): int
    {
        return (int) $this->scalar('SELECT lecturer_id FROM lesson_assignments WHERE lesson_id = ? AND semester = ? AND academic_year = ?', $lessonId, $semester, $year);
    }

    private function scalar(string $sql, mixed ...$params): mixed
    {
        $stmt = $this->getDb()->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    private function userForm(int $id, string $role): array
    {
        $user = (new User())->find($id);
        return ['id' => $id, 'name' => $user->name, 'last_name' => $user->last_name, 'mail' => $user->mail, 'role' => $role,
            'unit_id' => $user->unit_id, 'department_id' => $user->department_id];
    }

    private function import(string $mail, UserRole $role, array $place): array
    {
        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray([
            ['Mail', 'Ünvanı', 'Adı', 'Soyadı', 'Görevi', 'Fakülte / MYO / Enstitü', 'Bölümü / Ana Bilim Dalı', 'Programı / Bilim Dalı'],
            [$mail, 'Öğr. Gör.', 'Deneme', 'Kisi', $role->getLabel(), $place['name'], $place['name'], $place['name']],
        ]);
        return (new UserImporter($sheet))->import(false);
    }

    // --- Rol atama ve üst yetkideki kullanıcı ---

    public function testUserUpdateCannotRaiseRole(): void
    {
        $caller = $this->makeUser('submanager');
        $target = $this->makeUser('user');
        $this->actAs($caller);

        $this->assertDenied(fn() => (new UserController())->update($this->userForm($caller, 'admin')));
        $this->assertDenied(fn() => (new UserController())->update($this->userForm($target, 'manager')));
        $this->assertSame('submanager', $this->roleOf($caller));
        $this->assertSame('user', $this->roleOf($target));

        (new UserController())->update($this->userForm($target, 'secretary'));
        $this->assertSame('secretary', $this->roleOf($target), 'Formda sunulan rol atanabilmeli');
    }

    public function testDepartmentHeadCannotAssignSecretaryOrPayroll(): void
    {
        $target = $this->makeUser('user');
        $this->actAs($this->makeUser('department_head'));

        foreach (['secretary', 'payroll_officer', 'department_head'] as $role) {
            $this->assertDenied(fn() => (new UserController())->update($this->userForm($target, $role)), $role);
        }
        (new UserController())->update($this->userForm($target, 'lecturer'));
        $this->assertSame('lecturer', $this->roleOf($target));
    }

    public function testHigherRankedUserCannotBeEditedOrDeleted(): void
    {
        $manager = $this->makeUser('manager');
        $this->actAs($this->makeUser('submanager'));

        $this->assertDenied(fn() => (new UserController())->update($this->userForm($manager, 'manager')));
        $this->assertDenied(fn() => (new UserController())->destroy(['id' => $manager]));

        $delete = (new BulkActionController())->bulkDeleteUsers(['ids' => [$manager]]);
        $this->assertSame([], $delete['details']['success']);
        $update = (new BulkActionController())->bulkUpdateUsers(['ids' => [$manager], 'fields' => ['role' => 'user']]);
        $this->assertSame([], $update['details']['success']);
        $this->assertSame('manager', $this->roleOf($manager), 'Müdür silinmemeli ve rolü değişmemeli');
    }

    public function testBulkUpdateCannotRaiseRole(): void
    {
        $target = $this->makeUser('user');
        $this->actAs($this->makeUser('submanager'));

        $res = (new BulkActionController())->bulkUpdateUsers(['ids' => [$target], 'fields' => ['role' => 'admin']]);
        $this->assertSame([], $res['details']['success']);
        $this->assertSame('user', $this->roleOf($target));

        (new BulkActionController())->bulkUpdateUsers(['ids' => [$target], 'fields' => ['role' => 'lecturer']]);
        $this->assertSame('lecturer', $this->roleOf($target));
    }

    public function testExcelImportCannotRaiseRole(): void
    {
        $caller = $this->makeUser('submanager');
        $mail = (new User())->find($caller)->mail;
        $this->actAs($caller);

        $this->assertSame(1, $this->import($mail, UserRole::Admin, $this->own)['errorCount'], 'Kendini yönetici yapamaz');
        $this->assertSame('submanager', $this->roleOf($caller));

        $new = uniqid('yeni') . '@test.com';
        $this->assertSame(1, $this->import($new, UserRole::Admin, $this->own)['errorCount'], 'Yeni yönetici ekleyemez');
        $this->assertNull($this->scalar('SELECT id FROM users WHERE mail = ?', $new));

        $this->assertSame(1, $this->import($new, UserRole::Lecturer, $this->own)['added'], 'Atanabilir rolle ekleyebilir');
    }

    /** UserDTO alanları camelCase olduğundan birim denetimi önceden hiç çalışmıyordu. */
    public function testUserCannotBeCreatedInOtherUnit(): void
    {
        $this->actAs($this->makeUser('submanager'));
        $form = fn(array $place) => ['name' => 'Yeni', 'last_name' => 'Kisi', 'mail' => uniqid('n') . '@test.com', 'role' => 'lecturer',
            'unit_id' => $place['unit'], 'department_id' => $place['dept']];

        $this->assertDenied(fn() => (new UserController())->store($form($this->other)));
        $this->assertDenied(fn() => (new UserController())->store(['unit_id' => null] + $form($this->other)), 'Bölüm üzerinden de engellenmeli');
        $this->assertDenied(fn() => (new UserController())->store(
            ['unit_id' => null, 'department_id' => null, 'program_id' => $this->other['prog']] + $form($this->other)
        ), 'Program üzerinden de engellenmeli');
        $this->assertSame('success', (new UserController())->store($form($this->own))['status']);
    }

    /** Başka birimde açıkça yetki verilmiş müdür yardımcısı o yetkiyi kullanabilmeli. */
    public function testSubmanagerCanUseExplicitPermissionInOtherUnit(): void
    {
        $caller = $this->makeUser('submanager');
        $this->grant($caller, 'departments', $this->other['dept'], 'manage_department');
        $this->actAs($caller);

        $res = (new UserController())->store(['name' => 'Yeni', 'last_name' => 'Kisi', 'mail' => uniqid('n') . '@test.com',
            'role' => 'lecturer', 'unit_id' => $this->other['unit'], 'department_id' => $this->other['dept']]);
        $this->assertSame('success', $res['status']);
        $this->assertTrue(Gate::check('create', \App\Models\Lesson::class, (object) ['department_id' => $this->other['dept']]));
    }

    /** manage_users yetkisi verilen düşük rollü kullanıcı öğretim elemanlarını yönetmeye devam edebilmeli. */
    public function testPermissionedUserCanStillManageAcademics(): void
    {
        $clerk = $this->makeUser('user');
        $this->grant($clerk, 'units', $this->own['unit'], 'manage_users');
        $this->actAs($clerk);

        $this->assertTrue(Gate::check('update', (new User())->find($this->makeUser('lecturer'))));
        $this->assertFalse(Gate::check('update', (new User())->find($this->makeUser('manager'))));
    }

    // --- Yetki yönetimi ---

    private function savePermission(int $userId, string $scope, int $targetId): array
    {
        return (new PermissionController())->savePermissions([
            'user_id' => $userId, 'scope' => $scope, 'target_id' => $targetId, 'permissions' => ['manage_schedule'],
        ]);
    }

    public function testPermissionsAreLimitedToOwnUnit(): void
    {
        $caller = $this->makeUser('submanager');
        $target = $this->makeUser('lecturer');
        $foreign = $this->makeUser('lecturer', $this->other);
        $this->actAs($caller);

        $this->assertSame('success', $this->savePermission($target, 'departments', $this->own['dept'])['status']);
        $this->assertDenied(fn() => $this->savePermission($target, 'units', $this->other['unit']));
        $this->assertDenied(fn() => $this->savePermission($target, 'programs', $this->other['prog']));
        $this->assertDenied(fn() => $this->savePermission($foreign, 'units', $this->own['unit']));
        $this->assertDenied(fn() => (new PermissionController())->getUserPermissions($foreign));
    }

    public function testManagerWithoutUnitManagesAllUnitsButNotSelfOrSuperior(): void
    {
        $caller = $this->makeUser('manager', null, true);
        $admin = $this->makeUser('admin');
        $target = $this->makeUser('lecturer', $this->other);
        $this->actAs($caller);

        $this->assertSame('success', (new PermissionController())->getUserPermissions($target)['status']);
        $this->assertSame('success', $this->savePermission($target, 'units', $this->other['unit'])['status']);
        $this->assertDenied(fn() => $this->savePermission($caller, 'units', $this->other['unit']));
        $this->assertDenied(fn() => $this->savePermission($admin, 'units', $this->own['unit']));
    }

    public function testLecturerCannotManagePermissions(): void
    {
        $lecturer = $this->makeUser('lecturer', null, true);
        $this->actAs($lecturer);
        $this->assertDenied(fn() => $this->savePermission($lecturer, 'units', $this->own['unit']));
    }

    public function testSettingsScreenCannotWritePermissions(): void
    {
        $this->actAs($this->makeUser('admin'));
        $this->expectException(ValidationException::class);
        (new SettingsController())->store(['settings' => ['permissions' => ['user_1' => ['type' => 'json', 'value' => '{}']]]]);
    }

    /** Ayarlar ekranı yalnızca admin'e açık; kaydetme ucu da öyle olmalı (SMTP sunucusu, site adresi). */
    public function testOnlyAdminCanSaveSettings(): void
    {
        foreach (['submanager', 'manager'] as $role) {
            $this->actAs($this->makeUser($role));
            foreach ([['mail', 'smtp_host'], ['general', 'app_url'], ['general', 'semester']] as [$group, $key]) {
                $this->assertDenied(fn() => (new SettingsController())
                    ->store(['settings' => [$group => [$key => ['type' => 'string', 'value' => 'https://saldirgan.example']]]]), "$role $group.$key");
            }
        }
    }

    /** Veritabanı eşleştirmesi harf duyarsız olduğundan farklı yazımla koruma aşılamamalı. */
    public function testProtectedSettingsCannotBeReachedWithDifferentSpelling(): void
    {
        $this->actAs($this->makeUser('admin'));
        $save = fn(string $group, string $key) => (new SettingsController())
            ->store(['settings' => [$group => [$key => ['type' => 'string', 'value' => 'https://a.example']]]]);
        foreach ([['Permissions', 'user_1'], ['permissions ', 'user_1'], ['General', 'app_url'], ['general', 'app_url ']] as [$group, $key]) {
            try {
                $save($group, $key);
                $this->fail("$group.$key reddedilmeliydi");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Ayarlar ekranındaki alan adlarının tümü doğrulamadan geçmeli. */
    public function testAllFieldsOfSettingsScreenAreAccepted(): void
    {
        $view = file_get_contents(dirname(__DIR__, 2) . '/App/Views/admin/pages/settings/settings.php');
        preg_match_all('/name="settings\[(\w+)]\[(\w+)]\[value]"/', $view, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches);
        $settings = [];
        foreach ($matches as [, $group, $key]) {
            $settings[$group][$key] = ['type' => 'string', 'value' => $key === 'app_url' ? 'https://okul.example' : '1'];
        }
        $this->assertArrayHasKey('maxDayIndex', $settings['lesson']);

        // Uygulama tr_TR ile çalışır (Public/index.php); düzenli ifadeler yerel ayara göre farklı eşleşebilir
        $previous = setlocale(LC_ALL, '0');
        if (setlocale(LC_ALL, 'tr_TR.UTF-8') === false) {
            $this->markTestSkipped('tr_TR.UTF-8 yerel ayarı kurulu değil');
        }
        try {
            $this->assertNotEmpty((new SettingsValidator())->getDTO(['settings' => $settings]));
        } finally {
            setlocale(LC_ALL, $previous);
        }
    }

    public function testSiteAddressMustBeRootUrl(): void
    {
        $save = fn(string $url) => (new SettingsController())->store(['settings' => ['general' => ['app_url' => ['type' => 'string', 'value' => $url]]]]);
        $this->actAs($this->makeUser('admin'));
        $this->assertSame('success', $save('https://okul.example')['status']);
        foreach (['javascript:alert(1)', 'https://okul.example@saldirgan.example', 'https://okul.example/yol'] as $bad) {
            try {
                $save($bad);
                $this->fail("$bad reddedilmeliydi");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLogsAreAdminOnly(): void
    {
        $this->actAs($this->makeUser('manager'));
        $this->assertDenied(fn() => (new SettingsController())->clearLogs());
        $this->assertDenied(fn() => (new SettingsController())->clearMailLogs());
        $this->assertDenied(fn() => (new AdminPageController())->getMailLogHtml());
    }

    // --- Program öğeleri ---

    public function testItemCannotBeDeletedThroughForgedScheduleId(): void
    {
        $lesson = $this->makeLesson($this->other);
        $item = $this->makeItem($this->makeSchedule('program', $this->other['prog']), $lesson);
        $ownSchedule = $this->makeSchedule('program', $this->own['prog']);
        $this->actAs($this->makeUser('submanager'));

        $payload = $this->itemPayload($ownSchedule, $lesson, $item);
        $this->assertDenied(fn() => (new ScheduleController())->deleteScheduleItems(['items' => $payload]));
        $this->assertDenied(fn() => (new ScheduleController())->moveScheduleItems([
            'items' => $this->itemPayload($ownSchedule, $this->makeLesson()), 'deleted_items' => $payload,
        ]));
        $this->assertDenied(fn() => (new ScheduleController())->moveExamScheduleItems(['items' => '[]', 'deleted_items' => $payload]));
        $this->assertNotNull((new ScheduleItem())->find($item));
    }

    public function testUnknownScheduleIsRejected(): void
    {
        $lesson = $this->makeLesson($this->other);
        $item = $this->makeItem($this->makeSchedule('program', $this->other['prog']), $lesson);
        $this->actAs($this->makeUser('submanager'));

        try {
            (new ScheduleController())->deleteScheduleItems(['items' => $this->itemPayload(999999999, $lesson, $item)]);
            $this->fail('Var olmayan program reddedilmeliydi');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Program bulunamadı', $e->getMessage());
        }
        $this->assertNotNull((new ScheduleItem())->find($item));
    }

    public function testOwnUnitItemCanBeDeleted(): void
    {
        $lesson = $this->makeLesson();
        $schedule = $this->makeSchedule('program', $this->own['prog']);
        $item = $this->makeItem($schedule, $lesson);
        $this->actAs($this->makeUser('submanager'));

        $res = (new ScheduleController())->deleteScheduleItems(['items' => $this->itemPayload($schedule, $lesson, $item)]);
        $this->assertSame('success', $res['status']);
        $this->assertNull((new ScheduleItem())->find($item));
    }

    public function testDeletedExamIsLoggedAsExam(): void
    {
        $handler = new \Monolog\Handler\TestHandler(\Monolog\Level::Debug, false);
        $logger = \App\Core\Log::channel('schedule');
        $logger->pushHandler($handler);
        try {
            foreach (['final-exam' => 'Final Sınavı', 'lesson' => 'dersi'] as $type => $word) {
                $handler->clear();
                $lesson = $this->makeLesson();
                $schedule = $this->makeSchedule('program', $this->own['prog'], $type);
                $item = $this->makeItem($schedule, $lesson);
                $this->actAs($this->makeUser('submanager'));

                (new ScheduleController())->deleteScheduleItems(['items' => $this->itemPayload($schedule, $lesson, $item)]);

                $records = array_values(array_filter($handler->getRecords(), fn($r) => ($r->context['action_type'] ?? null) === 'delete'));
                $this->assertCount(1, $records);
                $this->assertSame($type !== 'lesson', $records[0]->context['is_exam']);
                $this->assertStringContainsString($word, $records[0]->message);
            }
        } finally {
            $logger->popHandler();
        }
    }

    public function testLecturerManagesOnlyOwnLessonsInOwnSchedule(): void
    {
        $lecturer = $this->makeUser('lecturer');
        $ownLesson = $this->makeLesson(null, $lecturer);
        $foreignLesson = $this->makeLesson();
        $otherTermLesson = $this->makeLesson(null, $lecturer, 'Bahar', '2020 - 2021');
        $schedule = $this->makeSchedule('user', $lecturer);
        $this->actAs($lecturer);

        $save = fn(int $lesson) => (new ScheduleController())->saveScheduleItems(['items' => $this->itemPayload($schedule, $lesson)]);
        $this->assertDenied(fn() => $save($foreignLesson));
        $this->assertDenied(fn() => $save($otherTermLesson), 'Başka dönemde verdiği ders yetki kazandırmamalı');

        // Öğedeki gerçek ders, istemcinin bildirdiği dersle gizlenememeli
        $foreignItem = $this->makeItem($schedule, $foreignLesson);
        $this->assertDenied(fn() => (new ScheduleController())->deleteScheduleItems(['items' => $this->itemPayload($schedule, $ownLesson, $foreignItem)]));

        $ownItem = $this->insert('schedule_items', ['schedule_id' => $schedule, 'day_index' => 2, 'week_index' => 0, 'start_time' => '09:00',
            'end_time' => '09:50', 'status' => 'single', 'data' => serialize([['lesson_id' => $ownLesson, 'lecturer_id' => $lecturer, 'classroom_id' => null]])]);
        $res = (new ScheduleController())->deleteScheduleItems(['items' => $this->itemPayload($schedule, $ownLesson, $ownItem, 2)]);
        $this->assertSame('success', $res['status'], 'Hoca kendi dersini yönetebilmeli');
    }

    // --- Ders bilgileri ---

    public function testLecturerCannotReassignOwnLesson(): void
    {
        $semester = getSettingValue('semester');
        $year = getSettingValue('academic_year');
        $lecturer = $this->makeUser('lecturer');
        $colleague = $this->makeUser('lecturer');
        $lesson = $this->makeLesson(null, $lecturer, $semester, $year);
        $this->actAs($lecturer);

        foreach ([['lecturer_id' => $colleague], ['program_id' => $this->other['prog']]] as $fields) {
            $res = (new BulkActionController())->bulkUpdateLessons(['ids' => [$lesson], 'fields' => $fields]);
            $this->assertSame([], $res['details']['success'], key($fields));
        }
        $form = ['id' => $lesson, 'size' => 33, 'semester' => $semester, 'academic_year' => $year];
        $this->assertDenied(fn() => (new LessonController())->updateAssignment(['lecturer_id' => $colleague] + $form));
        $this->assertDenied(fn() => (new LessonController())->updateAssignment(['lecturer_id' => ''] + $form), 'Ders bırakılamaz');
        $this->assertDenied(fn() => (new LessonController())->updateAssignment(['lecturer_id' => $lecturer, 'hours' => 9] + $form));

        (new LessonController())->updateAssignment(['lecturer_id' => $lecturer, 'hours' => 2] + $form);
        $this->assertSame(33, (int) $this->scalar('SELECT size FROM lessons WHERE id = ?', $lesson), 'Mevcut güncellenebilmeli');
        $this->assertSame($lecturer, $this->lecturerOf($lesson, $semester, $year));
        $this->assertSame($this->own['prog'], (int) $this->scalar('SELECT program_id FROM lessons WHERE id = ?', $lesson));
    }

    public function testPermissionedLecturerCanAssignLessons(): void
    {
        $clerk = $this->makeUser('lecturer');
        $colleague = $this->makeUser('lecturer');
        $lesson = $this->makeLesson();
        $this->grant($clerk, 'departments', $this->own['dept'], 'manage_lessons');
        $this->actAs($clerk);

        (new LessonController())->updateAssignment(['id' => $lesson, 'lecturer_id' => $colleague, 'size' => 10, 'hours' => 2,
            'semester' => self::SEMESTER, 'academic_year' => self::YEAR]);
        $this->assertSame($colleague, $this->lecturerOf($lesson, self::SEMESTER, self::YEAR));
    }

    /** Etkin olmayan dönemde yalnızca hoca yazılır; mevcut, saat, yarıyıl vb. dersin bütün dönemlerinde ortaktır. */
    public function testOtherTermAssignmentChangesOnlyLecturer(): void
    {
        $active = getSettingValue('semester');
        $year = getSettingValue('academic_year');
        [$other, $registered, $suggested] = $active === 'Güz' ? ['Bahar', 3, 4] : ['Güz', 4, 3];
        $lecturer = $this->makeUser('lecturer');
        $lesson = $this->makeLesson();
        $db = Database::getConnection();
        $db->prepare('UPDATE lessons SET semester_no = ? WHERE id = ?')->execute([$registered, $lesson]);
        $row = fn() => $db->query("SELECT size, hours, semester_no FROM lessons WHERE id = $lesson")->fetch(\PDO::FETCH_NUM);
        $this->actAs($this->makeUser('submanager'));
        $save = fn(array $fields, string $semester) => (new LessonController())->bulkUpdateAssignments([
            'assignments' => [['id' => $lesson, 'lecturer_id' => $lecturer] + $fields], 'semester' => $semester, 'academic_year' => $year,
        ]);

        // Sayfanın gösterdiği (önerilen) yarıyıl değişiklik sayılmaz ve derse yazılmaz
        $save(['size' => 10, 'hours' => 2, 'type' => 1, 'semester_no' => $suggested], $other);
        $this->assertEquals([10, 2, $registered], $row());
        $this->assertSame($lecturer, $this->lecturerOf($lesson, $other, $year));

        foreach ([['size' => 25], ['hours' => 3], ['semester_no' => 2]] as $change) {
            try {
                $save($change, $other);
                $this->fail('Ortak alan başka dönemden değiştirilememeli: ' . key($change));
            } catch (\Exception $e) {
                $this->assertStringContainsString('yalnızca öğretim elemanı', $e->getMessage());
            }
        }
        (new LessonService())->saveUbsLessonItem(['lesson_id' => $lesson, 'program_id' => $this->own['prog'], 'code' => 'BASKA', 'name' => 'Başka Ad',
            'lecturer_id' => $lecturer, 'semester' => $other, 'academic_year' => $year]);
        $this->assertSame('Ders', $this->scalar('SELECT name FROM lessons WHERE id = ?', $lesson));
        $this->assertEquals([10, 2, $registered], $row());

        $save(['size' => 25, 'semester_no' => $suggested], $active);
        $this->assertEquals([25, 2, $suggested], $row(), 'Etkin dönemde gönderilen değerler yazılmalı');
    }

    /** Ders düzenleme sayfasında etkin dönem ve o dönemin hocası seçili gelir; eski dönemin ataması karışmaz. */
    public function testEditLessonPageSelectsLecturerOfActiveTerm(): void
    {
        [$old, $current] = [$this->makeUser('lecturer'), $this->makeUser('lecturer')];
        $semester = \App\Helpers\getSettingValue('semester');
        $year = \App\Helpers\getSettingValue('academic_year');
        $lesson = $this->makeLesson(null, $old, 'Bahar', '2024 - 2025');
        $this->insert('lesson_assignments', [
            'lesson_id' => $lesson, 'lecturer_id' => $current, 'semester' => $semester, 'academic_year' => $year,
        ]);
        $admin = (new \App\Repositories\UserRepository())->find($this->makeUser('admin'));
        $this->actAs($admin->id);

        $data = (new AdminPageController())->getEditLessonPageData($admin, new \App\Core\AssetManager(), $lesson);
        $this->assertSame($current, $data['term_lecturers']["$year|$semester"]['id']);
        $this->assertSame($old, $data['term_lecturers']['2024 - 2025|Bahar']['id']);

        ob_start();
        (static function () use ($data) {
            extract($data);
            include dirname(__DIR__, 2) . '/App/Views/admin/pages/lessons/editlesson.php';
        })();
        $html = ob_get_clean();
        $this->assertMatchesRegularExpression('/<option value="' . $current . '"[^>]*selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="' . preg_quote($year, '/') . '" selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="' . $semester . '" selected/u', $html);
    }

    /** Etkin dönem değişince MYO'nun bütün 2. sınıf dersleri o dönemin yarıyılına geçer; dört yıllık birimlerinki değişmez. */
    public function testChangingActiveTermMovesOnlyVocationalLessons(): void
    {
        $db = Database::getConnection();
        $db->prepare("UPDATE units SET type = 'myo' WHERE id = ?")->execute([$this->own['unit']]);
        $db->prepare("UPDATE units SET type = 'fakulte' WHERE id = ?")->execute([$this->other['unit']]);
        $lecturer = $this->makeUser('lecturer');
        $year = '2098 - 2099';
        $setTerm = function (string $semester) use ($year): int {
            $service = new \App\Services\SettingsService();
            $service->saveMultipleSettings([
                new \App\DTOs\SettingDTO(group: 'general', key: 'semester', value: $semester, type: 'string'),
                new \App\DTOs\SettingDTO(group: 'general', key: 'academic_year', value: $year, type: 'string'),
            ]);
            return $service->movedLessonCount;
        };
        $setTerm('Güz');
        $lessons = [
            'spring' => $this->makeLesson(null, $lecturer, 'Bahar', $year),
            'unassigned' => $this->makeLesson(),
            'faculty' => $this->makeLesson($this->other, $lecturer, 'Bahar', $year),
        ];
        $db->exec('UPDATE lessons SET semester_no = 3 WHERE id IN (' . implode(',', $lessons) . ')');
        $semesters = fn() => array_map(fn(int $id) => (int) $this->scalar('SELECT semester_no FROM lessons WHERE id = ?', $id), $lessons);

        $this->assertGreaterThanOrEqual(2, $setTerm('Bahar'));
        $this->assertSame(['spring' => 4, 'unassigned' => 4, 'faculty' => 3], $semesters());
        $this->assertSame(0, $setTerm('Bahar'), 'Dönem değişmediyse derslere dokunulmamalı');
        $setTerm('Güz');
        $this->assertSame(['spring' => 3, 'unassigned' => 3, 'faculty' => 3], $semesters());
    }

    public function testShiftedLessonsAndTheirItemsAreMovedBack(): void
    {
        $lesson = $this->makeLesson(null, $this->makeUser('lecturer'));
        $db = Database::getConnection();
        $db->prepare('UPDATE lessons SET semester_no = 4 WHERE id = ?')->execute([$lesson]);
        $wrong = $this->makeSchedule('program', $this->own['prog'], 'final-exam');
        $right = $this->makeSchedule('program', $this->own['prog'], 'midterm-exam');
        $db->prepare("UPDATE schedules SET semester_no = 4 WHERE id = ?")->execute([$wrong]);
        $db->prepare("UPDATE schedules SET semester_no = 3, type = 'final-exam' WHERE id = ?")->execute([$right]);
        $item = $this->makeItem($wrong, $lesson);
        $repo = new \App\Repositories\LessonRepository();
        $mine = fn() => array_values(array_filter($repo->findLessonsInWrongSemester(self::SEMESTER, self::YEAR), fn($l) => $l['id'] === $lesson));

        $this->assertCount(1, $mine());
        $this->assertSame([$item], $repo->moveLessonsToRightSemester($mine(), self::SEMESTER, self::YEAR));
        $this->assertSame([], $mine());
        $this->assertSame($right, (int) $this->scalar('SELECT schedule_id FROM schedule_items WHERE id = ?', $item));

        // Doğru takvimde aynı saat doluysa taşınmaz
        $db->prepare('UPDATE lessons SET semester_no = 4 WHERE id = ?')->execute([$lesson]);
        $this->makeItem($wrong, $lesson);
        $this->expectException(\RuntimeException::class);
        $repo->moveLessonsToRightSemester($mine(), self::SEMESTER, self::YEAR);
    }

    public function testUbsLessonCannotBeAddedToOtherUnit(): void
    {
        $this->actAs($this->makeUser('submanager'));
        $item = fn(array $place) => ['program_id' => $place['prog'], 'code' => 'UBS' . rand(1000, 9999), 'name' => 'Ubs', 'group_no' => 1, 'size' => 5,
            'hours' => 2, 'type' => 1, 'semester_no' => 1, 'classroom_type' => 1, 'lecturer_id' => $this->makeUser('lecturer')];

        $this->assertDenied(fn() => (new LessonService())->saveUbsLessonItem($item($this->other)));
        $this->assertSame('success', (new LessonService())->saveUbsLessonItem($item($this->own))['status']);
    }

    public function testProgramCreateScopedToSubmanagerUnit(): void
    {
        $policy = new ProgramPolicy();
        $submanager = (new User())->find($this->makeUser('submanager'));

        $this->assertTrue($policy->create($submanager, null, (object) ['department_id' => $this->own['dept']]));
        $this->assertFalse($policy->create($submanager, null, (object) ['department_id' => $this->other['dept']]));
    }

    // --- Taşımada hedef yetkisi ---

    private function parentOf(string $table, string $field, int $id): ?int
    {
        $value = $this->scalar("SELECT $field FROM $table WHERE id = ?", $id);
        return $value === null ? null : (int) $value;
    }

    /** @return array{0: int, 1: int} Kendi ve diğer birimin binası */
    private function makeBuildings(): array
    {
        return array_map(fn(array $place) => $this->insert('buildings', ['name' => 'B' . uniqid(), 'unit_id' => $place['unit']]), [$this->own, $this->other]);
    }

    public function testRecordsCannotBeMovedToOtherUnit(): void
    {
        [$ownBuilding, $otherBuilding] = $this->makeBuildings();
        $second = $this->insert('buildings', ['name' => 'B' . uniqid(), 'unit_id' => $this->own['unit']]);
        $secondDept = $this->insert('departments', ['name' => 'D' . uniqid(), 'unit_id' => $this->own['unit'], 'active' => 1]);
        $classroom = $this->insert('classrooms', ['name' => 'D1', 'building_id' => $ownBuilding, 'class_size' => 10, 'exam_size' => 5, 'type' => 1]);
        $this->actAs($this->makeUser('submanager'));

        $cases = [
            // tablo, alan, id, yabancı hedef, izinli hedef, controller, form, toplu uç
            ['programs', 'department_id', $this->own['prog'], $this->other['dept'], $secondDept, new ProgramController(), ['name' => 'Program', 'active' => 1], 'bulkUpdatePrograms'],
            ['classrooms', 'building_id', $classroom, $otherBuilding, $second, new ClassroomController(), ['name' => 'D1', 'class_size' => 10, 'exam_size' => 5, 'type' => 1], 'bulkUpdateClassrooms'],
            ['departments', 'unit_id', $this->own['dept'], $this->other['unit'], null, new DepartmentController(), ['name' => 'Bölüm', 'active' => 1], 'bulkUpdateDepartments'],
            ['buildings', 'unit_id', $ownBuilding, $this->other['unit'], null, new BuildingController(), ['name' => 'Bina'], 'bulkUpdateBuildings'],
        ];
        foreach ($cases as [$table, $field, $id, $foreign, $allowed, $controller, $form, $bulk]) {
            $before = $this->parentOf($table, $field, $id);

            $this->assertDenied(fn() => $controller->update(['id' => $id, $field => $foreign] + $form), $table);
            $res = (new BulkActionController())->$bulk(['ids' => [$id], 'fields' => [$field => $foreign]]);
            $this->assertSame([], $res['details']['success'], "$table toplu güncelleme");
            $this->assertSame($before, $this->parentOf($table, $field, $id), "$table taşınmamalı");

            $this->assertSame('success', $controller->update(['id' => $id, $field => $before] + $form)['status'], "$table yerinde güncellenebilmeli");
            if ($allowed) {
                $controller->update(['id' => $id, $field => $allowed] + $form);
                $this->assertSame($allowed, $this->parentOf($table, $field, $id), "$table kendi biriminde taşınabilmeli");
            }
        }
    }

    public function testDepartmentHeadCannotMoveProgramToOtherDepartment(): void
    {
        $this->actAs($this->makeUser('department_head'));
        $form = ['id' => $this->own['prog'], 'name' => 'Yeni Ad', 'active' => 1];

        $this->assertDenied(fn() => (new ProgramController())->update(['department_id' => $this->other['dept']] + $form));
        $this->assertSame('success', (new ProgramController())->update(['department_id' => $this->own['dept']] + $form)['status']);
    }

    public function testExplicitPermissionAllowsMovingToOtherUnit(): void
    {
        $caller = $this->makeUser('submanager');
        $this->grant($caller, 'units', $this->other['unit'], 'manage_unit');
        $this->actAs($caller);

        (new ProgramController())->update(['id' => $this->own['prog'], 'name' => 'P', 'active' => 1, 'department_id' => $this->other['dept']]);
        $this->assertSame($this->other['dept'], $this->parentOf('programs', 'department_id', $this->own['prog']));
        (new DepartmentController())->update(['id' => $this->own['dept'], 'name' => 'Bölüm', 'active' => 1, 'unit_id' => $this->other['unit']]);
        $this->assertSame($this->other['unit'], $this->parentOf('departments', 'unit_id', $this->own['dept']));
    }

    public function testUserCannotBeMovedToOtherUnit(): void
    {
        foreach (['submanager', 'department_head'] as $role) {
            $target = $this->makeUser('lecturer');
            $mail = (new User())->find($target)->mail;
            $this->actAs($this->makeUser($role));
            $form = $this->userForm($target, 'lecturer');

            $this->assertDenied(fn() => (new UserController())->update(['department_id' => $this->other['dept']] + $form), "$role: bölüm");
            $this->assertDenied(fn() => (new UserController())->update(['unit_id' => $this->other['unit']] + $form), "$role: birim");
            $this->assertDenied(fn() => (new UserController())->update(['program_id' => $this->other['prog']] + $form), "$role: program");
            foreach (['unit_id' => 'unit', 'department_id' => 'dept', 'program_id' => 'prog'] as $field => $key) {
                $res = (new BulkActionController())->bulkUpdateUsers(['ids' => [$target], 'fields' => [$field => $this->other[$key]]]);
                $this->assertSame([], $res['details']['success'], "$role: toplu $field");
            }
            $this->assertSame(1, $this->import($mail, UserRole::Lecturer, $this->other)['errorCount'], "$role: Excel");
            $this->assertSame($this->own['dept'], $this->parentOf('users', 'department_id', $target));

            $this->assertSame('success', (new UserController())->update(['program_id' => $this->own['prog']] + $form)['status'], "$role: kendi programı");
            $this->assertSame($this->own['prog'], $this->parentOf('users', 'program_id', $target));
        }
    }

    /** Birimi olmayan müdür yardımcısı tüm birimlerde yetkili sayılır; bu yetki birimi silerek alınamamalı. */
    public function testUnitCannotBeClearedToGainAllUnits(): void
    {
        $caller = $this->makeUser('submanager');
        $this->actAs($caller);
        $this->assertDenied(fn() => (new UserController())->update(['unit_id' => null] + $this->userForm($caller, 'submanager')));
        (new BulkActionController())->bulkUpdateUsers(['ids' => [$caller], 'fields' => ['unit_id' => '']]);
        $this->assertSame($this->own['unit'], $this->parentOf('users', 'unit_id', $caller));

        $this->actAs($this->makeUser('manager'));
        $this->assertDenied(fn() => (new UserController())->store(['name' => 'Yeni', 'last_name' => 'Kisi',
            'mail' => uniqid('n') . '@test.com', 'role' => 'submanager', 'unit_id' => null, 'department_id' => $this->own['dept']]));
    }

    public function testLessonCannotBeMovedToOtherUnit(): void
    {
        $secondProg = $this->insert('programs', ['name' => 'P' . uniqid(), 'department_id' => $this->own['dept'], 'active' => 1]);
        foreach (['submanager', 'department_head'] as $role) {
            $lesson = $this->makeLesson();
            $this->actAs($this->makeUser($role));
            $move = fn(array $fields) => (new LessonService())->updateLessonData($lesson, \App\DTOs\LessonDTO::fromArray($fields), false);

            $this->assertDenied(fn() => $move(['department_id' => $this->other['dept'], 'program_id' => $this->other['prog']]), $role);
            $this->assertDenied(fn() => $move(['program_id' => $this->other['prog']]), "$role: yalnızca program");
            $res = (new BulkActionController())->bulkUpdateLessons(['ids' => [$lesson], 'fields' => ['program_id' => $this->other['prog']]]);
            $this->assertSame([], $res['details']['success']);
            $this->assertSame($this->own['prog'], $this->parentOf('lessons', 'program_id', $lesson));

            $move(['program_id' => $secondProg]);
            $this->assertSame($secondProg, $this->parentOf('lessons', 'program_id', $lesson));
        }
    }

    /** Kendi bölümünü gönderip programı başka birimden seçmek ekleme denetimini aşmamalı. */
    public function testLessonCannotBeCreatedInForeignProgramWithOwnDepartment(): void
    {
        foreach (['submanager', 'department_head'] as $role) {
            $this->actAs($this->makeUser($role));
            $check = fn(int $dept, int $prog) => Gate::check('create', \App\Models\Lesson::class, (object) ['department_id' => $dept, 'program_id' => $prog]);
            $this->assertFalse($check($this->own['dept'], $this->other['prog']), $role);
            $this->assertTrue($check($this->own['dept'], $this->own['prog']), $role);
        }
    }

    /** Yalnızca program düzeyinde yetkisi olan, o programa (ve bölümüne) ders ekleyebilmeye devam etmeli. */
    public function testProgramLevelPermissionStillAllowsCreatingLesson(): void
    {
        $clerk = $this->makeUser('lecturer', $this->other);
        $this->grant($clerk, 'programs', $this->own['prog'], 'manage_lessons');
        $this->actAs($clerk);
        $this->assertTrue(Gate::check('create', \App\Models\Lesson::class, (object) ['department_id' => $this->own['dept'], 'program_id' => $this->own['prog']]));
    }

    // --- Yayın bildirimlerinin kapsamı ---

    private function queueChange(array $place, int $lecturerId): int
    {
        return $this->insert('schedule_changes_queue', [
            'schedule_id' => $this->makeSchedule('program', $this->insert('programs', ['name' => uniqid('P'), 'department_id' => $place['dept'], 'active' => 1])),
            'lecturer_id' => $lecturerId,
            'action_type' => 'move', 'detail' => 'Değişiklik',
        ]);
    }

    public function testPendingChangesAreLimitedToManagedSchedules(): void
    {
        $this->getDb()->prepare('UPDATE departments SET chairperson_id = ? WHERE id = ?')
            ->execute([$head = $this->makeUser('department_head'), $this->own['dept']]);

        foreach ([$this->makeUser('submanager'), $head] as $caller) {
            // Aynı hocanın hem kendi hem diğer birimin programında bekleyen değişikliği var
            $lecturer = $this->makeUser('lecturer');
            $foreign = $this->makeUser('lecturer', $this->other);
            $ownChange = $this->queueChange($this->own, $lecturer);
            $otherChanges = [$this->queueChange($this->other, $lecturer), $this->queueChange($this->other, $foreign)];
            $this->actAs($caller);

            $pending = (new ScheduleController())->getPendingScheduleChanges();
            $this->assertSame([$lecturer], array_column($pending['lecturers'], 'id'));
            $this->assertSame(1, $pending['total_changes']);

            $this->assertSame('info', (new ScheduleController())->notifyScheduleChanges(['lecturer_ids' => [$foreign]])['status']);
            $this->assertSame('success', (new ScheduleController())->notifyScheduleChanges([])['status']);
            $exists = fn(int $id) => $this->scalar('SELECT id FROM schedule_changes_queue WHERE id = ?', $id) !== null;
            $this->assertFalse($exists($ownChange));
            foreach ($otherChanges as $id) {
                $this->assertTrue($exists($id), 'Diğer birimin bildirimi kuyrukta kalmalı');
            }
            $this->assertNull($this->scalar('SELECT id FROM mail_queue WHERE to_email = ?', (new User())->find($foreign)->mail));
        }
    }

    public function testClassroomOfOtherUnitCannotBePublished(): void
    {
        [$ownBuilding, $otherBuilding] = $this->makeBuildings();
        $scheduleOf = fn(int $building) => (new \App\Models\Schedule())->find($this->makeSchedule('classroom',
            $this->insert('classrooms', ['name' => 'D' . uniqid(), 'building_id' => $building, 'class_size' => 10, 'exam_size' => 5, 'type' => 1])));
        $this->actAs($this->makeUser('submanager'));

        $this->assertTrue(Gate::check('publish_schedule', $scheduleOf($ownBuilding)));
        $this->assertFalse(Gate::check('publish_schedule', $scheduleOf($otherBuilding)));
    }

    /** Birimin tek programında yetkisi olan kullanıcı, birimin tüm hocalarına yayın e-postası gönderememeli. */
    public function testPartialScopePublishDoesNotNotifyWholeUnit(): void
    {
        $secondProg = $this->insert('programs', ['name' => 'P' . uniqid(), 'department_id' => $this->own['dept'], 'active' => 1]);
        $lecturer = $this->makeUser('lecturer');
        foreach ([$this->own['prog'], $secondProg] as $prog) {
            $this->makeItem($this->makeSchedule('program', $prog), $this->makeLesson(['prog' => $prog] + $this->own));
        }
        $clerk = $this->makeUser('user', $this->other);
        $this->grant($clerk, 'programs', $this->own['prog'], 'publish_schedule');
        $this->actAs($clerk);

        $res = (new \App\Services\Schedule\SchedulePublishService())
            ->bulkPublishByScope('unit', $this->own['unit'], self::SEMESTER, self::YEAR, 'lesson');
        $this->assertSame(1, $res['count']);
        $this->assertSame(0, $res['staff_notified']);
        $this->assertNull($this->scalar('SELECT id FROM mail_queue WHERE to_email = ?', (new User())->find($lecturer)->mail));
    }
}
