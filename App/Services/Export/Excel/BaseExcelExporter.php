<?php

namespace App\Services\Export\Excel;

use App\Core\Log;
use App\Enums\ExamType;
use App\Enums\OwnerType;
use App\Exceptions\NotFoundException;
use App\Models\Classroom;
use App\Models\ScheduleItem;
use App\Models\Unit;
use App\DTOs\ScheduleExportFilterDTO;
use App\DTOs\ScheduleExportOptionsDTO;
use App\Repositories\BuildingRepository;
use App\Repositories\ClassroomRepository;
use App\Repositories\DepartmentRepository;
use App\Repositories\LessonRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\UnitRepository;
use App\Repositories\UserRepository;
use App\Services\Schedule\ExamScheduleService;
use App\Services\Export\ScheduleExporterInterface;
use App\Services\Export\ScheduleExportFilterBuilder;
use JetBrains\PhpStorm\NoReturn;
use Monolog\Logger;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Drawing as SharedDrawing;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use function App\Helpers\getSettingValue;

/**
 * Excel dışa aktarma sınıfları için ortak altyapı:
 * - Spreadsheet/sheet yönetimi
 * - Dosya başlığı yazma
 * - Gün başlığı yazma
 * - Kenarlık uygulama
 * - Dosyayı tarayıcıya gönderme
 */
abstract class BaseExcelExporter implements ScheduleExporterInterface
{
    protected Spreadsheet $spreadsheet;
    protected Worksheet $sheet;
    protected ScheduleExportFilterBuilder $filterBuilder;
    protected string $headerLastCol = '';

    /** Dosyaya yazılan program sayısı; sıfırsa indirme yerine hata verilir */
    protected int $writtenScheduleCount = 0;

    /** @var string[] Gün isimleri (0=Pazartesi … 6=Pazar) */
    protected const DAYS = ["Pazartesi", "Salı", "Çarşamba", "Perşembe", "Cuma", "Cumartesi", "Pazar"];

    /**
     * Yazdırmada her biri tek sayfaya sığdırılacak blokların (program / hafta) ilk satırları.
     * Boşsa sayfa yalnızca genişliğe sığdırılır (uzun listeler).
     *
     * @var int[]
     */
    protected array $printBlockStartRows = [];

    /** A4 kâğıt boyutları (pt) */
    private const A4_SHORT_PT = 595.0;
    private const A4_LONG_PT  = 842.0;

    /** Yazdırma kenar boşlukları (inç) */
    private const PRINT_MARGIN_SIDE     = 0.25;
    private const PRINT_MARGIN_VERTICAL = 0.4;

    /** Yüksekliği atanmamış satırlar için varsayılan yükseklik tahmini (pt) */
    private const DEFAULT_ROW_HEIGHT_PT = 15.0;

    /** Sütun genişliği ve satır yüksekliği tahminlerindeki sapmaya karşı ölçek payı */
    private const PRINT_SCALE_SAFETY = 0.95;

    /** @var array<string, string> "dersId|dönem|yıl" => ders hocası adı (sorgu önbelleği) */
    private array $lessonLecturerNames = [];

    public function __construct()
    {
        $this->spreadsheet   = new Spreadsheet();
        $this->sheet         = $this->spreadsheet->getActiveSheet();
        $this->filterBuilder = new ScheduleExportFilterBuilder();

        // Varsayılan font
        $this->spreadsheet->getDefaultStyle()->getFont()->setName('Times New Roman')->setSize(10);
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
     * Filtre bilgilerinden veya sistemdeki aktif birimlerden birim adını çözümler.
     */
    protected function resolveUnitName(ScheduleExportFilterDTO|array $filters): string
    {
        $ownerType = $filters instanceof ScheduleExportFilterDTO ? ($filters->owner_type ?? '') : ($filters['owner_type'] ?? '');
        $ownerId   = $filters instanceof ScheduleExportFilterDTO ? $filters->owner_id : (!empty($filters['owner_id']) ? (int) $filters['owner_id'] : null);
        $unitIdFilter = $filters instanceof ScheduleExportFilterDTO ? null : (!empty($filters['unit_id']) ? (int) $filters['unit_id'] : null);

        if (!empty($unitIdFilter)) {
            /** @var Unit|null $unit */
            $unit = (new UnitRepository())->find($unitIdFilter);
            return $unit?->name ?? '';
        }

        if ($ownerId && $ownerType) {
            $unitId = match ($ownerType) {
                'unit', 'classroom_unit' => $ownerId,
                'department' => (new DepartmentRepository())->find($ownerId)?->unit_id,
                OwnerType::PROGRAM->value => (new DepartmentRepository())->find((new ProgramRepository())->find($ownerId)?->department_id)?->unit_id,
                OwnerType::USER->value => (new UserRepository())->find($ownerId)?->unit_id ?? (new DepartmentRepository())->find((new UserRepository())->find($ownerId)?->department_id)?->unit_id,
                OwnerType::CLASSROOM->value => ((new ClassroomRepository())->find($ownerId) instanceof Classroom) ? (new ClassroomRepository())->find($ownerId)->getUnit()?->id : null,
                'building' => (new BuildingRepository())->find($ownerId)?->unit_id,
                OwnerType::LESSON->value => (new DepartmentRepository())->find((new LessonRepository())->find($ownerId)?->department_id)?->unit_id,
                default => null,
            };

            if ($unitId) {
                /** @var Unit|null $unit */
                $unit = (new UnitRepository())->find($unitId);
                if ($unit) {
                    return $unit->name;
                }
            }
        }

        $activeUnits = (new UnitRepository())->getActiveUnits();
        return !empty($activeUnits) ? $activeUnits[0]->name : '';
    }

    /**
     * Excel başlık satırlarını yazar (Üniversite / Birim / Dönem bilgisi ve iki yanda logo).
     *
     * @param ScheduleExportFilterDTO|array $filters
     * @return int Verilerin başlayacağı bir sonraki satır numarası
     */
    protected function writeFileTitle(ScheduleExportFilterDTO|array $filters): int
    {
        $filtersDTO  = $filters instanceof ScheduleExportFilterDTO ? $filters : ScheduleExportFilterDTO::fromArray($filters);
        $type        = $filtersDTO->type ?? 'lesson';
        $maxDayIndex = getSettingValue('maxDayIndex', $type, 4);

        $isExam      = in_array($type, ['exam', ExamType::MIDTERM->value, ExamType::FINAL->value, ExamType::MAKEUP->value], true);
        $colsPerDay  = ($isExam || $this->isClassroomExport($filtersDTO)) ? 1 : 2;

        $totalCols   = ($maxDayIndex + 1) * $colsPerDay + 1;
        $lastCol     = Coordinate::stringFromColumnIndex($totalCols);
        $this->headerLastCol = $lastCol;

        $universityName = getSettingValue('university_name', 'general', 'Giresun Üniversitesi');
        $unitName       = $this->resolveUnitName($filtersDTO);
        $periodLabel    = $this->getPeriodLabel($type);

        $academicYear = $filtersDTO->academic_year ?? getSettingValue('academic_year');
        $semester     = $filtersDTO->semester ?? getSettingValue('semester');

        $upperUniversity = mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], $universityName), 'UTF-8');
        $upperUnit       = mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], $unitName), 'UTF-8');
        $titleLine1      = trim("{$upperUniversity} {$upperUnit}");
        $titleLine2      = trim("{$academicYear} {$semester} YARIYILI {$periodLabel}");

        $this->renderHeaderRow($titleLine1, $titleLine2, $lastCol, $totalCols);

        return 3;
    }

    /**
     * Derslik bazlı bir dışa aktarma mı? (derslik, birim derslikleri veya bina)
     * Bu durumda ızgarada ayrı derslik ("S") sütunu bulunmaz.
     */
    protected function isClassroomExport(ScheduleExportFilterDTO $filters): bool
    {
        return in_array($filters->owner_type, [OwnerType::CLASSROOM->value, 'classroom_unit', 'building'], true);
    }

    /**
     * Sınavı yapılan dersin hocasının adını döndürür.
     *
     * Slot verisindeki ders, hoca ilişkisi olmadan yüklenir; slottaki "lecturer" ise kayıt türüne göre
     * ders hocası (program kaydı) ya da gözetmen (derslik / gözetmenlik kaydı) olabilir. Bu yüzden:
     *  1) Gözetmenlik kaydında hizmet katmanının eklediği detail['lesson_lecturer'] kullanılır
     *  2) Program kaydında (detail['assignments'] dolu) slottaki hoca dersin hocasıdır
     *  3) Diğer durumlarda ders ataması dönem bazında sorgulanır (ders başına bir kez)
     */
    protected function resolveExamLessonLecturerName(ScheduleItem $item, object $data): string
    {
        if (!empty($item->detail['lesson_lecturer'])) {
            return $item->detail['lesson_lecturer'];
        }
        if (isset($item->detail['assignments']) && !empty($data->lecturer)) {
            return $data->lecturer->getFullName();
        }
        if (!empty($data->lesson?->lecturer)) {
            return $data->lesson->lecturer->getFullName();
        }

        $lessonId = (int) ($data->lesson?->id ?? 0);
        if ($lessonId === 0) {
            return '';
        }
        $semester     = $item->schedule?->semester ?? getSettingValue('semester');
        $academicYear = $item->schedule?->academic_year ?? getSettingValue('academic_year');
        $cacheKey     = "{$lessonId}|{$semester}|{$academicYear}";

        if (!array_key_exists($cacheKey, $this->lessonLecturerNames)) {
            $names = (new ExamScheduleService())->getLessonLecturerNames([$lessonId], $semester, $academicYear);
            $this->lessonLecturerNames[$cacheKey] = $names[$lessonId] ?? '';
        }

        return $this->lessonLecturerNames[$cacheKey];
    }

    /**
     * Sınav türüne göre ayarlarda tanımlı sınav başlangıç tarihini döndürür.
     * Gün indeksi 0 bu tarihe, hafta indeksi 1 bu tarihten 7 gün sonrasına karşılık gelir.
     */
    protected function resolveStartDate(string $type): ?\DateTime
    {
        $settingKey = ExamType::tryFrom($type)?->startDateSettingKey();
        if ($settingKey === null) {
            return null;
        }

        $startDateString = getSettingValue($settingKey, 'exam');

        return $startDateString ? new \DateTime($startDateString) : null;
    }

    /**
     * Ortak başlık formatını uygular ve logoları ekler.
     */
    protected function renderHeaderRow(string $titleLine1, string $titleLine2, string $lastCol, int $totalCols): void
    {
        // Başlık satırlarının yükseklikleri (ferah ve logolarla dengeli)
        $this->sheet->getRowDimension(1)->setRowHeight(30);
        $this->sheet->getRowDimension(2)->setRowHeight(30);

        // A1'den son sütunun 2. satırına kadar tek bir büyük hücre olarak birleştir
        $this->sheet->mergeCells("A1:{$lastCol}2");

        // İki satırlı başlık metnini RichText olarak oluştur
        $richText = new RichText();
        $run1 = $richText->createTextRun($titleLine1 . "\n");
        $run1->getFont()->setBold(true)->setSize(13);

        $run2 = $richText->createTextRun($titleLine2);
        $run2->getFont()->setBold(true)->setSize(11);

        $this->sheet->setCellValue("A1", $richText);
        $this->sheet->getStyle("A1")->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setWrapText(true);

        // İki yana kurumsal logoları yerleştir
        $this->addHeaderLogos($totalCols);
    }

    /**
     * Başlığın sol ve sağ tarafına kurum logolarını ekler.
     *
     * @param int $totalCols Toplam sütun sayısı
     */
    protected function addHeaderLogos(int $totalCols): void
    {
        $logoPath = dirname(__DIR__, 4) . '/Public/assets/images/gru_official_logo.png';
        if (!file_exists($logoPath)) {
            $logoPath = dirname(__DIR__, 4) . '/Public/assets/images/gru_logo.png';
        }
        if (!file_exists($logoPath)) {
            return;
        }

        // Sol Logo (A1 - Saat sütunu sol kenarından 12px içeride, dikeyde ortalı)
        $leftDrawing = new Drawing();
        $leftDrawing->setName('Kurum Logosu (Sol)');
        $leftDrawing->setDescription('Giresun Üniversitesi Logosu');
        $leftDrawing->setPath($logoPath);
        $leftDrawing->setCoordinates('A1');
        $leftDrawing->setHeight(60);
        $leftDrawing->setOffsetX(12);
        $leftDrawing->setOffsetY(10);
        $leftDrawing->setWorksheet($this->sheet);

        if ($totalCols >= 3) {
            $lastCol = Coordinate::stringFromColumnIndex($totalCols);
            $rightDrawing = new Drawing();
            $rightDrawing->setName('Kurum Logosu (Sağ)');
            $rightDrawing->setDescription('Giresun Üniversitesi Logosu');
            $rightDrawing->setPath($logoPath);
            $rightDrawing->setHeight(60);
            $rightDrawing->setOffsetY(10);
            $rightDrawing->setCoordinates($lastCol . '1');
            $rightDrawing->setOffsetX(0);
            $rightDrawing->setWorksheet($this->sheet);
        }
    }

    /**
     * Tablo hücreleri ve sütun genişlikleri oluştuktan sonra, sağ logoyu
     * tablonun en sağ kenarına tam yaslar (taşma olmadan, simetrik boşlukla).
     */
    protected function alignRightHeaderLogo(): void
    {
        if (empty($this->headerLastCol)) {
            return;
        }

        $rightDrawing = null;
        foreach ($this->sheet->getDrawingCollection() as $drawing) {
            if ($drawing->getName() === 'Kurum Logosu (Sağ)') {
                $rightDrawing = $drawing;
                break;
            }
        }

        if (!$rightDrawing) {
            return;
        }

        $this->sheet->calculateColumnWidths();
        $font = $this->spreadsheet->getDefaultStyle()->getFont();

        $logoWidth = $rightDrawing->getWidth() > 0 ? $rightDrawing->getWidth() : 60;
        $padding = 10; // Sağ sınır ile logo arasındaki boşluk (px)
        $requiredWidth = $logoWidth + $padding;

        $targetColIdx = Coordinate::columnIndexFromString($this->headerLastCol);
        $accumulatedWidth = 0;

        // Son sütundan geriye doğru sütun genişliklerini topla
        while ($targetColIdx >= 1) {
            $colString = Coordinate::stringFromColumnIndex($targetColIdx);
            $colWidth = $this->sheet->getColumnDimension($colString)->getWidth();
            $colPx = SharedDrawing::cellDimensionToPixels($colWidth > 0 ? $colWidth : 10, $font);

            $accumulatedWidth += $colPx;
            if ($accumulatedWidth >= $requiredWidth || $targetColIdx === 1) {
                $offsetX = (int) max(0, $accumulatedWidth - $requiredWidth);
                $rightDrawing->setCoordinates($colString . '1');
                $rightDrawing->setOffsetX($offsetX);
                break;
            }

            $targetColIdx--;
        }
    }

    /**
     * Yazdırılacak bir bloğun (program / hafta) başladığı satırı işaretler.
     * İlk blok her zaman dosya başlığıyla (1. satır) birlikte başlar.
     */
    protected function markPrintBlockStart(int $row): void
    {
        $this->printBlockStartRows[] = $row;
    }

    /**
     * Yazıcı ayarlarını önceden yapar: A4, dar kenar boşluğu, yatayda ortalı,
     * içeriğin oranına göre yatay/dikey yön.
     *
     * - Tek blok: "1 sayfa geniş × 1 sayfa uzun" sığdırma (ölçeği Excel hesaplar)
     * - Birden çok blok: her blok ayrı sayfaya. Excel "Sığdır" seçeneğinde elle konan sayfa
     *   sonlarını yok saydığından, en büyük bloğu sayfaya sığdıran ölçek hesaplanır ve
     *   bloklar arasına sayfa sonu eklenir.
     * - Blok işaretlenmemişse (uzun listeler): yalnızca genişlik tek sayfaya sığdırılır.
     */
    protected function applyPrintSetup(): void
    {
        $this->sheet->calculateColumnWidths();
        $lastCol = $this->sheet->getHighestColumn();
        $lastRow = $this->sheet->getHighestRow();

        $pageSetup = $this->sheet->getPageSetup();
        $pageSetup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $pageSetup->setHorizontalCentered(true);
        $pageSetup->setPrintArea("A1:{$lastCol}{$lastRow}");
        $this->sheet->getPageMargins()
            ->setLeft(self::PRINT_MARGIN_SIDE)
            ->setRight(self::PRINT_MARGIN_SIDE)
            ->setTop(self::PRINT_MARGIN_VERTICAL)
            ->setBottom(self::PRINT_MARGIN_VERTICAL)
            ->setHeader(0)
            ->setFooter(0);

        $contentWidth = $this->contentWidthPt($lastCol);

        if (empty($this->printBlockStartRows)) {
            $portraitWidth = self::A4_SHORT_PT - 2 * self::PRINT_MARGIN_SIDE * 72;
            $pageSetup->setOrientation($contentWidth > $portraitWidth
                ? PageSetup::ORIENTATION_LANDSCAPE
                : PageSetup::ORIENTATION_PORTRAIT);
            $pageSetup->setFitToWidth(1);
            $pageSetup->setFitToHeight(0);
            return;
        }

        $blocks       = $this->printBlocks($lastRow);
        $blockHeights = array_map(fn(array $b) => $this->rowsHeightPt($b[0], $b[1]), $blocks);
        $maxHeight    = max($blockHeights);

        $landscapeScale = $this->pageScale($contentWidth, $maxHeight, true);
        $portraitScale  = $this->pageScale($contentWidth, $maxHeight, false);
        $landscape      = $landscapeScale >= $portraitScale;
        $pageSetup->setOrientation($landscape ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);

        if (count($blocks) === 1) {
            $pageSetup->setFitToWidth(1);
            $pageSetup->setFitToHeight(1);
            return;
        }

        $scale = (int) floor(max($landscapeScale, $portraitScale) * self::PRINT_SCALE_SAFETY * 100);
        $pageSetup->setScale(max(10, min(100, $scale)));
        foreach (array_slice($blocks, 1) as [$start]) {
            $this->sheet->setBreak('A' . ($start - 1), Worksheet::BREAK_ROW);
        }
    }

    /**
     * İşaretlenen blok başlangıçlarından [ilk satır, son satır] aralıklarını üretir.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function printBlocks(int $lastRow): array
    {
        $starts = array_values(array_unique(array_filter(
            $this->printBlockStartRows,
            fn(int $r) => $r > 1 && $r <= $lastRow
        )));
        sort($starts);
        // İlk blok dosya başlığını da kapsar
        if (!empty($starts)) {
            $starts[0] = 1;
        } else {
            $starts = [1];
        }

        $blocks = [];
        foreach ($starts as $i => $start) {
            $end      = isset($starts[$i + 1]) ? $starts[$i + 1] - 1 : $lastRow;
            $blocks[] = [$start, max($start, $end)];
        }

        return $blocks;
    }

    /**
     * Sayfanın yazdırılabilir alanına sığması için gereken ölçek (1 = %100).
     */
    private function pageScale(float $widthPt, float $heightPt, bool $landscape): float
    {
        $pageWidth  = $landscape ? self::A4_LONG_PT : self::A4_SHORT_PT;
        $pageHeight = $landscape ? self::A4_SHORT_PT : self::A4_LONG_PT;
        $availWidth  = $pageWidth - 2 * self::PRINT_MARGIN_SIDE * 72;
        $availHeight = $pageHeight - 2 * self::PRINT_MARGIN_VERTICAL * 72;

        return min(1.0, $availWidth / max(1.0, $widthPt), $availHeight / max(1.0, $heightPt));
    }

    /**
     * A sütunundan verilen sütuna kadar toplam genişlik (pt).
     */
    private function contentWidthPt(string $lastCol): float
    {
        $font  = $this->spreadsheet->getDefaultStyle()->getFont();
        $total = 0.0;
        $last  = Coordinate::columnIndexFromString($lastCol);
        for ($i = 1; $i <= $last; $i++) {
            $width  = $this->sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->getWidth();
            $total += SharedDrawing::cellDimensionToPixels($width > 0 ? $width : 10, $font) * 0.75;
        }

        return $total;
    }

    /**
     * Verilen satır aralığının toplam yüksekliği (pt); yüksekliği atanmamış satırlar varsayılanla sayılır.
     */
    private function rowsHeightPt(int $firstRow, int $lastRow): float
    {
        $total = 0.0;
        for ($r = $firstRow; $r <= $lastRow; $r++) {
            $height = $this->sheet->getRowDimension($r)->getRowHeight();
            $total += $height > 0 ? $height : self::DEFAULT_ROW_HEIGHT_PT;
        }

        return $total;
    }

    /**
     * Bu sınıftan türemeyen Excel çıktıları için: A4, genişlik tek sayfaya sığdırılır,
     * verilen başlık satırı her sayfada tekrarlanır.
     */
    public static function applyFitToWidthPrintSetup(Worksheet $sheet, bool $landscape = true, ?int $repeatHeaderRow = null): void
    {
        $pageSetup = $sheet->getPageSetup();
        $pageSetup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $pageSetup->setOrientation($landscape ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $pageSetup->setHorizontalCentered(true);
        $pageSetup->setFitToWidth(1);
        $pageSetup->setFitToHeight(0);
        if ($repeatHeaderRow !== null) {
            $pageSetup->setRowsToRepeatAtTopByStartAndEnd($repeatHeaderRow, $repeatHeaderRow);
        }
        $sheet->getPageMargins()
            ->setLeft(self::PRINT_MARGIN_SIDE)
            ->setRight(self::PRINT_MARGIN_SIDE)
            ->setTop(self::PRINT_MARGIN_VERTICAL)
            ->setBottom(self::PRINT_MARGIN_VERTICAL);
    }

    /**
     * Program tipine göre dönem başlığı metnini döndürür.
     */
    protected function getPeriodLabel(string $type): string
    {
        return match ($type) {
            ExamType::MIDTERM->value => 'ARA SINAV PROGRAMI',
            ExamType::FINAL->value   => 'FİNAL SINAV PROGRAMI',
            ExamType::MAKEUP->value  => 'BÜTÜNLEME SINAV PROGRAMI',
            default                  => 'HAFTALIK DERS PROGRAMI',
        };
    }

    /**
     * Spreadsheet içeriğini derler.
     */
    abstract protected function buildSpreadsheet(ScheduleExportFilterDTO $filters, ScheduleExportOptionsDTO $showOptions): void;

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
        
        return $this->slugify($baseName) . ".xlsx";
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

    /**
     * Dosyayı tarayıcıya indirme olarak gönderir.
     *
     * @throws NotFoundException Görüntüleme yetkisi olan, içerik barındıran hiçbir program bulunamazsa
     */
    #[NoReturn]
    public function export(ScheduleExportFilterDTO|array $filters, ScheduleExportOptionsDTO|array $showOptions = []): void
    {
        $filterDTO  = $filters instanceof ScheduleExportFilterDTO ? $filters : ScheduleExportFilterDTO::fromArray($filters);
        $optionsDTO = $showOptions instanceof ScheduleExportOptionsDTO ? $showOptions : ScheduleExportOptionsDTO::fromArray($showOptions);

        $this->buildSpreadsheet($filterDTO, $optionsDTO);
        if ($this->writtenScheduleCount === 0) {
            throw new NotFoundException("Dışa aktarılacak program bulunamadı. Program boş olabilir ya da görüntüleme yetkiniz olmayabilir.");
        }
        $this->alignRightHeaderLogo();
        $this->applyPrintSetup();
        $this->download($this->getFileName($filterDTO));
    }

    /**
     * Dışa aktarılan Excel dosyasının ham binary içeriğini string olarak döndürür.
     */
    public function getRawContent(ScheduleExportFilterDTO|array $filters, ScheduleExportOptionsDTO|array $showOptions = []): string
    {
        $filterDTO  = $filters instanceof ScheduleExportFilterDTO ? $filters : ScheduleExportFilterDTO::fromArray($filters);
        $optionsDTO = $showOptions instanceof ScheduleExportOptionsDTO ? $showOptions : ScheduleExportOptionsDTO::fromArray($showOptions);

        $this->buildSpreadsheet($filterDTO, $optionsDTO);
        $this->alignRightHeaderLogo();
        $this->applyPrintSetup();
        $writer = IOFactory::createWriter($this->spreadsheet, 'Xlsx');
        ob_start();
        $writer->save('php://output');
        return (string) ob_get_clean();
    }

    /**
     * Dosyayı tarayıcıya indirme olarak gönderir.
     */
    #[NoReturn]
    protected function download(string $fileName): void
    {
        self::sendDownload($this->spreadsheet, $fileName);
    }

    /**
     * Verilen çalışma kitabını .xlsx olarak tarayıcıya gönderir ve isteği sonlandırır.
     * Bu sınıftan türemeyen Excel çıktıları (ör. LessonAssignmentExcelExporter) da kullanır.
     */
    #[NoReturn]
    public static function sendDownload(Spreadsheet $spreadsheet, string $fileName): void
    {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Cache-Control: max-age=0');

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');
        exit;
    }

    /**
     * Program başlık çubuğunu yazar.
     *
     * @return int Bir sonraki satır numarası
     */
    protected function writeTitleBar(string $title, int $row, string $lastCol, string $fillRgb, ?string $fontRgb = null): int
    {
        $range = "A{$row}:{$lastCol}{$row}";
        $this->sheet->setCellValue("A{$row}", $title);
        $this->sheet->mergeCells($range);
        $this->sheet->getStyle($range)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);
        $this->sheet->getStyle($range)->getFont()->setBold(true)->setSize(11);
        $this->sheet->getStyle($range)->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fillRgb);
        if ($fontRgb !== null) {
            $this->sheet->getStyle($range)->getFont()->getColor()->setRGB($fontRgb);
        }

        return $row + 1;
    }

    /**
     * Tablo kenarlıklarını çizer.
     */
    protected function drawBorders(string $firstCell, string $lastCol, int $lastRow): void
    {
        $this->sheet->getStyle("{$firstCell}:{$lastCol}{$lastRow}")
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    }

    /**
     * Sütun genişliklerini otomatik ayarlar (manuel set edilmemiş olanlar için).
     */
    protected function autoSizeColumns(string $firstCol, string $lastCol): void
    {
        foreach ($this->sheet->getColumnIterator($firstCol, $lastCol) as $column) {
            $colIdx = $column->getColumnIndex();
            if ($this->sheet->getColumnDimension($colIdx)->getWidth() <= 0) {
                $this->sheet->getColumnDimension($colIdx)->setAutoSize(true);
            }
        }
    }
}
