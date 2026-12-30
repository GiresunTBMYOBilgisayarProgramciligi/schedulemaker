<?php

/**
 * ScheduleMaker - Final Birleştirmelerini Bütünlemeye Taşıma (tek seferlik)
 *
 * Etkin dönemde finalde birleştirilmiş ama bütünlemede birleştirilmemiş dersleri bütünlemede de birleştirir.
 * Hep üst dersin bütünleme sınavı kalır; bağlanan dersin varsa kendi bütünleme sınavı SİLİNİR. Silinen sınavların saati,
 * salonu ve gözetmeni listelenir. Bütünlemede başka bir derse bağlı olan dersler atlanır ve ayrıca listelenir.
 *
 * Kullanım:
 *   php bin/combine_makeup_exams.php           Yalnızca raporlar, değişiklik yapmaz
 *   php bin/combine_makeup_exams.php --apply   Birleştirir (önce veritabanı yedeği alın)
 *
 * Çıkış kodu: birleştirilecek ders varsa ve --apply verilmediyse 1, aksi halde 0, hata olursa 2.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Bu betik yalnızca CLI (komut satırı) üzerinden çalıştırılabilir.\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\DTOs\CombineExamLessonDTO;
use App\Enums\ExamType;
use App\Helpers\TimeHelper;
use App\Models\Lesson;
use App\Repositories\LessonCombinationRepository;
use App\Services\LessonService;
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

$lessonName = fn(int $id): string => (new Lesson())->where(['id' => $id])->with(['program'])->first()
    ?->getFullName(addCode: true, addProgram: true) ?? "#$id";

/** Dersin bütünleme oturumları: "20.01.2027 Salı 10:00 | D101 (Ad Soyad)" */
$describeExams = function (int $lessonId) use ($semester, $academicYear): array {
    $lines = [];
    foreach ((new Lesson())->find($lessonId)?->getExamItems(ExamType::MAKEUP->value, $semester, $academicYear) ?? [] as $item) {
        $rooms = array_map(
            fn(array $a) => ($a['classroom_name'] ?? '?') . ' (' . implode(', ', array_column($a['observers'] ?? [], 'name')) . ')',
            $item->detail['assignments'] ?? []
        );
        $lines[] = TimeHelper::examSlotLabel(ExamType::MAKEUP->value, [
            'week_index' => (int) $item->week_index, 'day_index' => (int) $item->day_index, 'start_time' => (string) $item->start_time,
        ]) . ($rooms ? ' | ' . implode(', ', $rooms) : '');
    }

    return array_values(array_unique($lines));
};

$db = Database::getConnection();
try {
    $repo = new LessonCombinationRepository();
    $links = $repo->findFinalLinksWithoutSameMakeupLink($semester, $academicYear);
    echo "Dönem: $academicYear $semester\n";
    if (!$links) {
        echo "Bütünlemeye taşınacak final birleştirmesi yok.\n";
        exit(0);
    }

    // Rapor da gerçek birleştirmeyi yapıp geri alır; böylece engeller önceden görülür
    $db->beginTransaction();
    $service = new LessonService();
    $done = $removed = 0;
    $errors = [];
    foreach ($links as $link) {
        $title = $lessonName($link['child_lesson_id']) . ' -> ' . $lessonName($link['parent_lesson_id']);
        if ($link['makeup_parent_id']) {
            continue; // Üst dersiyle birlikte taşınabilir; taşınmadıysa sonda listelenir
        }

        $childExams = $describeExams($link['child_lesson_id']);
        // Engele takılan bağın yarım kalan değişiklikleri geri alınsın, diğer bağlar etkilenmesin
        $db->exec('SAVEPOINT makeup_link');
        try {
            $warnings = $service->combineExamLesson(new CombineExamLessonDTO(
                $link['parent_lesson_id'], $link['child_lesson_id'], ExamType::MAKEUP, $semester, $academicYear
            ));
            $db->exec('RELEASE SAVEPOINT makeup_link');
        } catch (\Exception $e) {
            $db->exec('ROLLBACK TO SAVEPOINT makeup_link');
            $errors[$link['child_lesson_id']] = $e->getMessage();
            continue;
        }

        $done++;
        echo "\n  $title\n";
        if ($childExams) {
            $removed++;
            foreach ($childExams as $exam) {
                echo "      Kaldırılan sınav: $exam\n";
            }
        }
        foreach ($warnings as $warning) {
            echo "      ! $warning\n";
        }
    }
    $skipped = [];
    foreach ($repo->findFinalLinksWithoutSameMakeupLink($semester, $academicYear) as $link) {
        $skipped[] = $lessonName($link['child_lesson_id']) . ' -> ' . $lessonName($link['parent_lesson_id']) . "\n      "
            . ($link['makeup_parent_id']
                ? 'Bütünlemede başka derse bağlı: ' . $lessonName($link['makeup_parent_id'])
                : $errors[$link['child_lesson_id']] ?? 'Birleştirilemedi');
    }
    $apply ? $db->commit() : $db->rollBack();

    echo "\n" . ($apply ? 'Birleştirilen' : 'Birleştirilecek') . " ders: $done (kendi sınavı kaldırılan: $removed)\n";
    if ($skipped) {
        echo 'Atlanan ders: ' . count($skipped) . "\n";
        foreach ($skipped as $line) {
            echo "  $line\n";
        }
    }
    if (!$apply && $done) {
        echo "\nDeğişiklik yapılmadı. Birleştirmek için --apply ile çalıştırın.\n";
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
