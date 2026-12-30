<?php

namespace App\Services\Export\Ics;

use App\Core\Log;
use App\DTOs\ScheduleExportFilterDTO;
use App\DTOs\ScheduleExportOptionsDTO;
use App\Enums\ExamType;
use App\Services\Export\ScheduleExporterInterface;
use App\Services\Export\ScheduleExportFilterBuilder;
use JetBrains\PhpStorm\NoReturn;
use Monolog\Logger;
use function App\Helpers\getSettingValue;

/**
 * ICS dışa aktarma sınıfları için ortak altyapı:
 * - Tarih çözme ve takvim ayarları
 * - ICS formatı string kaçırma (escape)
 * - Dosyayı tarayıcıya indirme olarak gönderme
 */
abstract class BaseIcsExporter implements ScheduleExporterInterface
{
    protected ScheduleExportFilterBuilder $filterBuilder;

    public function __construct()
    {
        $this->filterBuilder = new ScheduleExportFilterBuilder();
    }

    protected function logger(): Logger
    {
        return Log::logger();
    }

    protected function logContext(array $extra = []): array
    {
        return Log::context($this, $extra);
    }

    /**
     * İlgili program türü için başlangıç ve bitiş tarihlerini ayarlardan çeker.
     *
     * Veritabanındaki ayar key'leri:
     *  - Ders programı : lesson_start_date / lesson_end_date  (group: lesson)
     *  - Sınav programı: {type}_start_date / {type}_end_date  (group: exam)
     *    Örnek: midterm_start_date, final_start_date, makeup_start_date
     *
     * Not: ExamType enum değerleri 'midterm-exam' gibi tire içerir;
     *      bu metod ExamType::startDateSettingKey() üzerinden doğru key'i türetir.
     *
     * @param \DateTimeZone $timezone
     * @param string $type  'lesson' | ExamType değeri ('midterm-exam', 'final-exam', 'makeup-exam')
     * @return array{startDate: ?\DateTime, endDate: ?\DateTime}
     */
    protected function getScheduleDates(\DateTimeZone $timezone, string $type = 'lesson'): array
    {
        if ($type === 'lesson') {
            $group        = 'lesson';
            $startDateKey = 'lesson_start_date';
            $endDateKey   = 'lesson_end_date';
        } else {
            // ExamType enum'dan doğru setting key'lerini al
            $examType     = ExamType::tryFrom($type);
            $group        = 'exam';
            $startDateKey = $examType?->startDateSettingKey() ?? "{$type}_start_date";
            // Bitiş tarihi key'i: 'midterm_start_date' → 'midterm_end_date'
            $endDateKey   = str_replace('_start_date', '_end_date', $startDateKey);
        }

        $startDateStr = getSettingValue($startDateKey, $group, '');
        $endDateStr   = getSettingValue($endDateKey, $group, '');

        $startDate = !empty($startDateStr) ? new \DateTime($startDateStr, $timezone) : null;
        $endDate   = !empty($endDateStr)   ? new \DateTime($endDateStr, $timezone)   : null;

        // Sınav tarihleri tabloyla aynı olsun: dönem hafta ortasında başlasa da hesap ilk haftanın Pazartesi gününden yapılır
        if ($monday = ExamType::tryFrom($type)?->firstMonday()) {
            $startDate = new \DateTime($monday->format('Y-m-d'), $timezone);
        }

        return [
            'startDate' => $startDate,
            'endDate'   => $endDate,
        ];
    }

    /**
     * Europe/Istanbul için VTIMEZONE bloğu (sabit +03:00, yaz saati uygulaması yok).
     *
     * TZID ile kullanılan her saat diliminin RFC 5545 gereği takvim dosyası
     * içinde tanımlanması gerekir; aksi halde bazı takvim uygulamaları (Outlook,
     * veya 2016'dan önceki Türkiye yaz saati kuralını hâlâ önbelleğinde tutan
     * eski istemciler) "Europe/Istanbul" etiketini kendi kurallarıyla yorumlayıp
     * etkinlikleri bir saat kaydırabiliyor.
     */
    protected function buildVTimezoneBlock(): array
    {
        return [
            'BEGIN:VTIMEZONE',
            'TZID:Europe/Istanbul',
            'BEGIN:STANDARD',
            'DTSTART:19700101T000000',
            'TZOFFSETFROM:+0300',
            'TZOFFSETTO:+0300',
            'TZNAME:+03',
            'END:STANDARD',
            'END:VTIMEZONE',
        ];
    }

    /**
     * ICS formatı için metin kaçırma (escape) işlemi.
     */
    protected function escapeIcsText(string $text): string
    {
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(';', '\;', $text);
        $text = str_replace(',', '\,', $text);
        $text = str_replace("\n", '\n', $text);
        $text = str_replace("\r", '', $text);
        return $text;
    }

    /**
     * Dosya adını üretir.
     */
    public function getFileName(ScheduleExportFilterDTO|array $filters): string
    {
        $filterDTO       = $filters instanceof ScheduleExportFilterDTO ? $filters : ScheduleExportFilterDTO::fromArray($filters);
        $scheduleFilters = $this->filterBuilder->build($filterDTO);
        $lastKey         = !empty($scheduleFilters) && is_array($scheduleFilters) ? array_key_last($scheduleFilters) : null;
        $fileTitle       = ($lastKey !== null && isset($scheduleFilters[$lastKey]['file_title'])) ? $scheduleFilters[$lastKey]['file_title'] : 'Program';
        $academicYear    = $filterDTO->academic_year ?? '';
        $semester        = $filterDTO->semester ?? '';
        $baseName        = $academicYear . "-" . $semester . "-" . $fileTitle;

        return $this->slugify($baseName) . ".ics";
    }

    /**
     * Dosyayı tarayıcıya indirme olarak gönderir.
     */
    #[NoReturn]
    public function export(ScheduleExportFilterDTO|array $filters, ScheduleExportOptionsDTO|array $showOptions = []): void
    {
        $filterDTO  = $filters instanceof ScheduleExportFilterDTO ? $filters : ScheduleExportFilterDTO::fromArray($filters);
        $optionsDTO = $showOptions instanceof ScheduleExportOptionsDTO ? $showOptions : ScheduleExportOptionsDTO::fromArray($showOptions);

        $raw      = $this->buildIcs($filterDTO, $optionsDTO);
        $content  = is_array($raw) ? implode("\r\n", $raw) . "\r\n" : (string)$raw;
        $fileName = $this->getFileName($filterDTO);

        $this->download($fileName, $content);
    }

    /**
     * Dışa aktarılan ICS dosyasının ham metin içeriğini string olarak döndürür.
     */
    public function getRawContent(ScheduleExportFilterDTO|array $filters, ScheduleExportOptionsDTO|array $showOptions = []): string
    {
        $filterDTO  = $filters instanceof ScheduleExportFilterDTO ? $filters : ScheduleExportFilterDTO::fromArray($filters);
        $optionsDTO = $showOptions instanceof ScheduleExportOptionsDTO ? $showOptions : ScheduleExportOptionsDTO::fromArray($showOptions);

        $raw = $this->buildIcs($filterDTO, $optionsDTO);
        return is_array($raw) ? implode("\r\n", $raw) . "\r\n" : (string)$raw;
    }

    /**
     * ICS içeriğini derler.
     *
     * @param ScheduleExportFilterDTO $filters
     * @param ScheduleExportOptionsDTO $showOptions
     * @return array|string
     */
    abstract protected function buildIcs(ScheduleExportFilterDTO $filters, ScheduleExportOptionsDTO $showOptions): array|string;

    /**
     * Dosyayı HTTP yanıtı olarak indirir.
     */
    #[NoReturn]
    protected function download(string $fileName, string $content): void
    {
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Cache-Control: max-age=0');

        echo $content;
        exit;
    }

    /**
     * Basit slug üretici (dosya adı için)
     */
    protected function slugify(string $text): string
    {
        $turkish = ['ı', 'ğ', 'ü', 'ş', 'i', 'ö', 'ç', 'I', 'Ğ', 'Ü', 'Ş', 'İ', 'Ö', 'Ç'];
        $english = ['i', 'g', 'u', 's', 'i', 'o', 'c', 'i', 'g', 'u', 's', 'i', 'o', 'c'];
        $text = str_replace($turkish, $english, mb_strtolower($text, 'UTF-8'));
        $text = preg_replace('~[^\pL\d]+~u', '-', $text);
        $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);
        $text = preg_replace('~[^-\w]+~', '', $text);
        $text = trim($text, '-');
        $text = preg_replace('~-+~', '-', $text);
        return strtolower($text);
    }
}
