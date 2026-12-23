<?php

namespace Tests\Integration;

use App\Controllers\AdminPageController;
use App\Controllers\BulkActionController;
use App\Controllers\LessonController;
use App\Controllers\PermissionController;
use App\Controllers\ScheduleController;
use App\Controllers\SettingsController;
use App\Controllers\UserController;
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

    private function makeSchedule(string $ownerType, int $ownerId): int
    {
        return $this->insert('schedules', [
            'type' => 'lesson', 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'semester_no' => 1,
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
}
