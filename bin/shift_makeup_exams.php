<?php

/**
 * ScheduleMaker - Bütünleme Sınavlarını Gerçek Tarihine Kaydırma (tek seferlik)
 *
 * Bütünleme dönemi hafta ortasında (ör. Salı) başlarken tablo, başlangıç tarihini Pazartesi sütununa yazıyordu:
 * "19.01.2027 Pazartesi". Tarihler artık takvime göre yazıldığından, bu düzeltmeden önce yerleştirilen kayıtlar bir gün
 * geride kalır. Betik etkin dönemin tüm bütünleme kayıtlarını (sınavlar, salon ve gözetmen görevleri, hocaların tercih
 * ettiği/kapattığı saatler) dönemin başladığı gün kadar ileri alır; sınavların tarihi aynı kalır, gün adı düzelir.
 *
 * Güncellemeden hemen sonra, yeni bütünleme sınavı eklenmeden çalıştırılmalıdır. Dönemden önceki güne düşen sınav
 * kalmadıysa işlem yapılmış sayılır ve ikinci kez kaydırmaz.
 *
 * Kullanım:
 *   php bin/shift_makeup_exams.php           Yalnızca raporlar, değişiklik yapmaz
 *   php bin/shift_makeup_exams.php --apply   Kaydırır (önce veritabanı yedeği alın)
 *
 * Çıkış kodu: kaydırılacak sınav varsa ve --apply verilmediyse 1, aksi halde 0, hata olursa 2.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Bu betik yalnızca CLI (komut satırı) üzerinden çalıştırılabilir.\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Enums\ExamType;
use App\Helpers\TimeHelper;
use App\Repositories\ScheduleItemRepository;
use Dotenv\Dotenv;
use function App\Helpers\getSettingValue;

if (file_exists(dirname(__DIR__) . '/App/.env')) {
    Dotenv::createImmutable(dirname(__DIR__) . '/App')->safeLoad();
}

$options = getopt('', ['apply', 'help']);
if (isset($options['help'])) {
    preg_match('#/\*\*(.*?)\*/#s', file_get_contents(__FILE__), $header);
    echo trim(preg_replace('/^\s*\* ?/m', '', $header[1] ?? '')) . "\n";
    exit(0);
}
$apply = isset($options['apply']);
$semester = (string) getSettingValue('semester');
$academicYear = (string) getSettingValue('academic_year');
$type = ExamType::MAKEUP;

$db = Database::getConnection();
try {
    $repo = new ScheduleItemRepository();
    $days = $type->closedDays();
    $rows = $repo->findExamDayOverview($type, $semester, $academicYear);
    $isExam = fn(array $row): bool => $row['owner_type'] === 'program';

    echo "Dönem: $academicYear $semester, bütünleme başlangıcı: " . (getSettingValue($type->startDateSettingKey(), 'exam') ?: 'ayarlanmamış') . "\n";
    if (!array_filter($rows, fn(array $row) => $isExam($row) && $row['week_index'] === 0 && $row['day_index'] < $days)) {
        echo "Dönem başlamadan önceki güne düşen sınav yok; kaydırma gerekmiyor ya da daha önce yapılmış.\n";
        exit(0);
    }

    $lastDay = (int) getSettingValue('maxDayIndex', 'exam', 4);
    $overflow = array_filter($rows, fn(array $row) => $row['day_index'] + $days > $lastDay);
    if ($overflow) {
        echo 'Kaydırılamaz: ' . count($overflow) . ' kayıt tablonun son gününü (' . TimeHelper::dayName($lastDay) . ") aşıyor.\n";
        exit(2);
    }

    $line = function (array $row) use ($type, $days): string {
        return '  ' . TimeHelper::dayName($row['day_index']) . ' -> ' . TimeHelper::examSlotLabel($type->value, ['day_index' => $row['day_index'] + $days] + $row) . " | {$row['owner']}" . ($row['lesson'] ? " | {$row['lesson']}" : '') . "\n";
    };
    $exams = array_filter($rows, $isExam);
    $closed = array_filter($rows, fn(array $row) => !$isExam($row));
    echo "\nSınavlar (" . count($exams) . "):\n" . implode('', array_map($line, $exams));
    if ($closed) {
        echo "\nHocaların kapattığı saatler (" . count($closed) . "), birlikte kayar:\n" . implode('', array_map($line, $closed));
    }

    $weekend = array_filter($exams, fn(array $row) => $row['day_index'] + $days >= 5);
    echo "\nCumartesi/Pazar gününe düşen sınav: " . count($weekend) . "\n";

    // Rapor da gerçek güncellemeyi yapıp geri alır; böylece engel varsa önceden görülür
    $db->beginTransaction();
    $count = $repo->shiftExamDays($type, $semester, $academicYear, $days);
    $apply ? $db->commit() : $db->rollBack();
    echo ($apply ? 'Kaydırılan' : 'Kaydırılacak') . " toplam kayıt (salon ve gözetmen görevleri dahil): $count, $days gün ileri\n";
    if (!$apply) {
        echo "\nDeğişiklik yapılmadı. Kaydırmak için --apply ile çalıştırın.\n";
        exit(1);
    }
    exit(0);
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Hata, değişiklik yapılmadı: ' . $e->getMessage() . "\n");
    exit(2);
}
