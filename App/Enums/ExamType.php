<?php

namespace App\Enums;

enum ExamType: string
{
    case MIDTERM = 'midterm-exam';
    case FINAL = 'final-exam';
    case MAKEUP = 'makeup-exam';

    public function label(): string
    {
        return match($this) {
            self::MIDTERM => 'Ara Sınav',
            self::FINAL   => 'Final Sınavı',
            self::MAKEUP  => 'Bütünleme Sınavı',
        };
    }

    /**
     * Sınav türü rozetlerinin Bootstrap renk sınıfı (ders bağlantısı rozeti text-bg-primary'dir).
     */
    public function badgeClass(): string
    {
        return match($this) {
            self::MIDTERM => 'text-bg-success',
            self::FINAL   => 'text-bg-warning',
            self::MAKEUP  => 'text-bg-danger',
        };
    }

    /**
     * Tüm sınav tiplerinin string değerlerini döndürür.
     * DB sorguları ve in_array kontrolleri için kullanılır.
     *
     * @return string[]
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Verilen string'in geçerli bir sınav tipi olup olmadığını kontrol eder.
     */
    public static function isExamType(string $type): bool
    {
        return self::tryFrom($type) !== null;
    }

    /**
     * URL parametrelerindeki kısa/Türkçe adları (vize, final, but vb.) sınav tipine çevirir.
     * Büyük/küçük harf, Türkçe karakter, boşluk ve alt çizgi farkları yok sayılır.
     */
    public static function fromAlias(string $alias): ?self
    {
        $normalized = strtr(mb_strtolower(trim($alias), 'UTF-8'), [
            "\u{0307}" => '', // "İ" küçültülünce oluşan birleşik nokta
            'ı' => 'i', 'ü' => 'u', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'ö' => 'o',
            '_' => '-', ' ' => '-',
        ]);

        return match($normalized) {
            'midterm-exam', 'midterm', 'vize', 'ara-sinav', 'arasinav' => self::MIDTERM,
            'final-exam', 'final', 'final-sinavi', 'final-sinav' => self::FINAL,
            'makeup-exam', 'makeup', 'butunleme', 'but', 'butunleme-sinavi' => self::MAKEUP,
            default => null,
        };
    }

    /**
     * Sınav başlangıç tarih ayar anahtarını döndürür.
     */
    public function startDateSettingKey(): string
    {
        return match($this) {
            self::MIDTERM => 'midterm_start_date',
            self::FINAL   => 'final_start_date',
            self::MAKEUP  => 'makeup_start_date',
        };
    }

    /**
     * Sınav bitiş tarih ayar anahtarını döndürür.
     */
    public function endDateSettingKey(): string
    {
        return str_replace('_start_date', '_end_date', $this->startDateSettingKey());
    }

    /**
     * Sınav takviminin ilk haftasının Pazartesi günü (hafta 0, gün 0). Tablo, Excel, takvim dosyası, uyarılar ve asistan
     * sınav tarihini buradan hesaplar. Dönem hafta ortasında başlıyorsa önceki günler closedDays() ile kapalıdır.
     * Başlangıç, tabloda sütunu olmayan bir güne (ör. Pazar) denk gelirse takvim izleyen Pazartesi başlar.
     */
    public function firstMonday(): ?\DateTimeImmutable
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) getSettingValue($this->startDateSettingKey(), 'exam', ''));
        if (!$start) {
            return null;
        }
        $dayIndex = (int) $start->format('N') - 1;

        return $dayIndex > (int) getSettingValue('maxDayIndex', 'exam', 4)
            ? $start->modify('next monday')
            : $start->modify("-{$dayIndex} days");
    }

    /**
     * Sınavın takvimdeki tarihi; dönem başlangıcı ayarlanmamışsa null.
     */
    public function dateOf(int $weekIndex, int $dayIndex): ?\DateTimeImmutable
    {
        return $this->firstMonday()?->modify('+' . ($weekIndex * 7 + $dayIndex) . ' days');
    }

    /**
     * İlk haftada dönem başlamadan önceki gün sayısı: Salı başlayan dönemde 1 (Pazartesi kapalı), Pazartesi başlayanda 0.
     */
    public function closedDays(): int
    {
        $monday = $this->firstMonday();
        $start = getSettingValue($this->startDateSettingKey(), 'exam', '');

        return $monday ? max(0, (int) $monday->diff(new \DateTimeImmutable((string) $start))->format('%r%a')) : 0;
    }

    /**
     * Sınav döneminin gün sayısı (bitiş tarihi ayarı yoksa başlangıçtan hesaplamak için): final iki hafta, diğerleri bir hafta.
     */
    public function durationDays(): int
    {
        return $this === self::FINAL ? 14 : 7;
    }

    /**
     * Yönetmeliğe göre bir sınıfın (program + yarıyıl) bir günde en fazla kaç sınavı olabileceği:
     * final sınavlarında 1, ara sınav ve bütünlemede 2.
     */
    public function maxExamsPerDay(): int
    {
        return $this === self::FINAL ? 1 : 2;
    }

    /**
     * Bugün sırada olan sınav türü; dönem tarihleri ayarlardan ('exam' grubu) okunur.
     * Bitiş tarihi ayarı yoksa başlangıç tarihinden dönem süresi kadar sonrası kullanılır.
     */
    public static function current(?\DateTimeInterface $today = null): self
    {
        $endDates = [];
        foreach (self::cases() as $type) {
            $end = getSettingValue($type->endDateSettingKey(), 'exam');
            if (empty($end) && ($start = getSettingValue($type->startDateSettingKey(), 'exam'))) {
                $startDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$start);
                $end = $startDate ? $startDate->modify('+' . ($type->durationDays() - 1) . ' days')->format('Y-m-d') : null;
            }
            $endDates[$type->value] = $end ?: null;
        }

        return self::forDate($today ?? new \DateTimeImmutable('today'), $endDates);
    }

    /**
     * Verilen tarihte sırada olan sınav türü: ara sınav dönemi bitene kadar ara sınav, bittikten sonra final,
     * final dönemi (iki hafta) bittikten sonra bütünleme.
     *
     * @param array<string, string|null> $endDates ExamType değeriyle anahtarlanmış dönem bitiş tarihleri (Y-m-d); bilinmeyen null
     */
    public static function forDate(\DateTimeInterface $date, array $endDates): self
    {
        $day = $date->format('Y-m-d');
        foreach ([self::MIDTERM, self::FINAL] as $type) {
            $end = $endDates[$type->value] ?? null;
            if ($end === null || $day <= $end) {
                return $type;
            }
        }

        return self::MAKEUP;
    }
}
