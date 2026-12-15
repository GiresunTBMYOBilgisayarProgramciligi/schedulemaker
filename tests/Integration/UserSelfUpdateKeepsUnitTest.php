<?php

namespace Tests\Integration;

use App\Controllers\UserController;
use Tests\BaseTestCase;

/**
 * Kendi profilini düzenleyen hocada birim/bölüm/program alanları kilitli (disabled) olduğundan formla gelmez;
 * güncelleme sonrası bu bilgiler korunmalıdır (önceden birim bilgisi siliniyordu).
 */
class UserSelfUpdateKeepsUnitTest extends BaseTestCase
{
    public function testLecturerSelfUpdateKeepsAffiliation(): void
    {
        $unitId = $this->insert('units', ['name' => 'Self Unit ' . rand(1000, 9999), 'type' => 'myo', 'active' => 1]);
        $deptId = $this->insert('departments', ['name' => 'Self Dept ' . rand(1000, 9999), 'unit_id' => $unitId, 'active' => 1]);
        $programId = $this->insert('programs', ['name' => 'Self Prog ' . rand(1000, 9999), 'department_id' => $deptId, 'active' => 1]);
        $mail = 'self_' . uniqid() . '@test.com';
        $userId = $this->insert('users', [
            'name' => 'Kendi', 'last_name' => 'HOCA', 'mail' => $mail, 'role' => 'lecturer', 'title' => 'Öğr. Gör.',
            'unit_id' => $unitId, 'department_id' => $deptId, 'program_id' => $programId,
        ]);

        $this->resetAuth();
        $_SESSION[$_ENV['SESSION_KEY'] ?? 'user_id'] = $userId;

        // Kilitli alanlar (rol, unvan, birim, bölüm, program) formdan gönderilmez
        (new UserController())->update(['id' => $userId, 'name' => 'Kendi', 'last_name' => 'HOCAM', 'mail' => $mail]);

        $row = $this->getDb()->query("SELECT last_name, unit_id, department_id, program_id, role FROM users WHERE id = {$userId}")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('HOCAM', $row['last_name']);
        $this->assertSame($unitId, (int)$row['unit_id']);
        $this->assertSame($deptId, (int)$row['department_id']);
        $this->assertSame($programId, (int)$row['program_id']);
        $this->assertSame('lecturer', $row['role']);
    }
}
