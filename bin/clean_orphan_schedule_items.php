<?php

/**
 * ScheduleMaker - Silinmiş Derslerden Kalan Program Öğelerini Temizleme
 *
 * Program öğelerinde (schedule_items.data) geçen ama ders tablosunda artık bulunmayan dersleri bulur ve
 * bu derslerin payını öğelerden çıkarır: öğede başka ders kalmıyorsa öğe silinir, kalıyorsa yalnızca silinmiş
 * dersin payı çıkarılır. Var olan derslerin kayıtlarına (geçmiş dönemler dahil) dokunulmaz.
 *
 * Bu kayıtlar ders silinirken eski programda kalan öğelerdir (ders başka programa/yarıyıla taşınmışsa ya da
 * staj dersinin staj düzenlemesi öncesinden kalan program kaydıysa). Program sayfalarında ve program silmede
 * "ders bulunamadı" hatasına yol açarlar.
 *
 * Kullanım:
 *   php bin/clean_orphan_schedule_items.php           Yalnızca raporlar, değişiklik yapmaz
 *   php bin/clean_orphan_schedule_items.php --apply   Temizler (tek transaction)
 *
 * Çıkış kodu: temizlenecek kayıt varsa ve --apply verilmediyse 1, aksi halde 0, hata olursa 2.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Bu betik yalnızca CLI (komut satırı) üzerinden çalıştırılabilir.\n");
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Repositories\ScheduleItemRepository;
use Dotenv\Dotenv;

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

try {
    $repo = new ScheduleItemRepository();
    $missing = $repo->findMissingLessonIds();
    if (empty($missing)) {
        echo "Silinmiş derse işaret eden program öğesi yok.\n";
        exit(0);
    }

    $result = $apply
        ? Database::transaction(fn() => $repo->purgeLessonReferences($missing))
        : $repo->purgeLessonReferences($missing, true);

    echo "Silinmiş ders id'leri (" . count($missing) . "): " . implode(', ', $missing) . "\n";
    echo ($apply ? 'Silinen' : 'Silinecek') . " öğe (" . count($result['deleted']) . "): " . implode(', ', $result['deleted']) . "\n";
    echo ($apply ? 'Güncellenen' : 'Güncellenecek') . " öğe (" . count($result['updated']) . "): " . implode(', ', $result['updated']) . "\n";
    if (!$apply) {
        echo "\nDeğişiklik yapılmadı. Temizlemek için --apply ile çalıştırın.\n";
        exit(1);
    }
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "Hata: " . $e->getMessage() . "\n");
    exit(2);
}
