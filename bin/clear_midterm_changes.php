<?php

/**
 * ScheduleMaker - Ara Sınavdan Kalan Değişiklik Kayıtlarını Silme (tek seferlik)
 *
 * Ara sınav programında yapılıp hocalara bildirilmemiş değişiklikler "Değişiklikleri Bildir" listesinde bekler. Sınavlar
 * bittikten sonra bu kayıtların anlamı kalmaz. Betik etkin dönemin bekleyen ara sınav kayıtlarını siler; hocalara bildirim
 * göndermez, sınav programına ve diğer türlerin (ders, final, bütünleme) kayıtlarına dokunmaz.
 *
 * Kullanım:
 *   php bin/clear_midterm_changes.php           Yalnızca listeler, değişiklik yapmaz
 *   php bin/clear_midterm_changes.php --apply   Siler (geri alınamaz)
 *
 * Çıkış kodu: silinecek kayıt varsa ve --apply verilmediyse 1, aksi halde 0, hata olursa 2.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Bu betik yalnızca CLI (komut satırı) üzerinden çalıştırılabilir.\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Enums\ExamType;
use App\Models\ScheduleChangeQueue;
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

try {
    $semester = (string) getSettingValue('semester');
    $academicYear = (string) getSettingValue('academic_year');
    if (ExamType::current() === ExamType::MIDTERM) {
        echo "$academicYear $semester ara sınav dönemi henüz bitmemiş; kayıtlar silinmez.\n";
        exit(0);
    }

    $changes = array_filter(
        (new ScheduleChangeQueue())->get()->with(['schedule', 'lecturer'])->all(),
        fn(ScheduleChangeQueue $change) => $change->schedule?->type === ExamType::MIDTERM->value
            && $change->schedule->semester === $semester
            && $change->schedule->academic_year === $academicYear
    );
    echo "Dönem: $academicYear $semester, bekleyen ara sınav değişikliği: " . count($changes) . "\n";
    if (!$changes) {
        exit(0);
    }
    foreach ($changes as $change) {
        echo "  {$change->created_at} | " . ($change->lecturer?->getFullName() ?? '-') . " | {$change->detail}\n";
    }

    if (!isset($options['apply'])) {
        echo "\nDeğişiklik yapılmadı. Silmek için --apply ile çalıştırın.\n";
        exit(1);
    }
    (new ScheduleChangeQueue())->get()->where(['id' => ['in' => array_values(array_map(fn($change) => $change->id, $changes))]])->delete();
    echo "\nSilinen kayıt: " . count($changes) . ". Hocalara bildirim gönderilmedi.\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Hata: ' . $e->getMessage() . "\n");
    exit(2);
}
