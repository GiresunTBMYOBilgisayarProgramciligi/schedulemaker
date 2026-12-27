<?php

/**
 * ScheduleMaker - Yarıyılı Kaymış Dersleri Düzeltme
 *
 * Ders atama sayfasında başka bir dönem seçiliyken kaydedilen dersler 3. yarıyıldan 4. yarıyıla (Bahar) ya da 4'ten 3'e (Güz)
 * kayıyordu. Betik, etkin dönemde hocası olan ama yarıyılı o dönemin programında görünmeyen dersleri bulur, yarıyılı düzeltir
 * ve bu sürede yanlış yarıyılın program takvimine yazılan ders/sınav kayıtlarını doğru takvime taşır.
 *
 * Kullanım:
 *   php bin/fix_lesson_semesters.php           Yalnızca raporlar, değişiklik yapmaz
 *   php bin/fix_lesson_semesters.php --apply   Düzeltir (tek transaction)
 *
 * Çıkış kodu: düzeltilecek ders varsa ve --apply verilmediyse 1, aksi halde 0, hata olursa 2.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Bu betik yalnızca CLI (komut satırı) üzerinden çalıştırılabilir.\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Repositories\LessonRepository;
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

$db = Database::getConnection();
try {
    $repo = new LessonRepository();
    $lessons = $repo->findLessonsInWrongSemester($semester, $academicYear);
    echo "Dönem: $academicYear $semester\n";
    if (empty($lessons)) {
        echo "Yarıyılı kaymış ders yok.\n";
        exit(0);
    }

    // Rapor da gerçek düzeltmeyi yapıp geri alır; böylece çakışma varsa önceden görülür
    $db->beginTransaction();
    $moved = $repo->moveLessonsToRightSemester($lessons, $semester, $academicYear);
    $apply ? $db->commit() : $db->rollBack();

    foreach ($lessons as $lesson) {
        echo "  {$lesson['program']} | {$lesson['code']} {$lesson['name']} | {$lesson['from']} -> {$lesson['to']}\n";
    }
    echo ($apply ? 'Düzeltilen' : 'Düzeltilecek') . ' ders: ' . count($lessons) . "\n";
    echo ($apply ? 'Taşınan' : 'Taşınacak') . ' program kaydı (' . count($moved) . '): ' . implode(', ', $moved) . "\n";
    if (!$apply) {
        echo "\nDeğişiklik yapılmadı. Düzeltmek için --apply ile çalıştırın.\n";
        exit(1);
    }
    exit(0);
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Hata: ' . $e->getMessage() . "\n");
    exit(2);
}
