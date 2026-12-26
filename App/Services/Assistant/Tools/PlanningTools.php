<?php

namespace App\Services\Assistant\Tools;

use App\Enums\ClassroomType;
use App\Enums\LessonType;
use App\Exceptions\ValidationException;
use App\Services\Schedule\ExamAnalysisService;
use App\Services\Schedule\SchedulePublishService;

/**
 * Program hazırlığının durumu: dersler ve eksikleri, sınav sorunları, yayın durumu ve bildirilmemiş değişiklikler.
 * Yalnızca kullanıcının yönettiği programları kapsar.
 */
class PlanningTools extends AssistantToolSet
{
    /** Hoca başına gösterilen en fazla değişiklik */
    private const MAX_CHANGES = 10;

    public function tools(): array
    {
        return [
            'dersleri_listele' => $this->tool('Dönemde açılan dersleri hocası, haftalık saati, mevcudu, birleştirildiği ders ve ders programına yerleştirilen saatiyle listeler. '
                . 'Dersin ne zaman yapıldığını değil, dersin kendisini anlatır. Programa eksik yerleştirilen dersler için only_incomplete kullanılır.', [
                'program_id' => $this->idParam('Program'),
                'department_id' => $this->idParam('Dersin bölümü'),
                'lecturer_id' => $this->idParam('Dersi veren hoca'),
                'lesson_id' => $this->idParam('Ders'),
                'only_incomplete' => ['type' => 'boolean', 'description' => 'true: yalnızca ders programına hiç yerleştirilmemiş veya saati eksik dersler'],
            ] + $this->semesterNoParam() + $this->termParams(), [], $this->lessons(...)),
            'sinav_sorunlarini_bul' => $this->tool('Kullanıcının düzenleyebildiği programların sınav programındaki sorunları bulur: günlük sınav sınırını aşan sınıflar, '
                . 'çakışan sınıflar veya sınavı eksik dersler.', [
                'problem' => ['type' => 'string', 'enum' => ['daily_limit', 'class_overlap', 'incomplete'], 'description' => 'daily_limit: bir günde fazla sınav, class_overlap: aynı programın sınıfları arasında çakışma, incomplete: sınavı yerleştirilmemiş veya eksik dersler'],
                'program_id' => $this->idParam('Program'),
            ] + $this->examTypeParam() + $this->termParams(), ['problem', 'exam_type'], $this->examProblems(...)),
            'yayin_durumunu_getir' => $this->tool('Programların ders veya sınav programının yayınlanıp yayınlanmadığını yarıyıl yarıyıl getirir.',
                $this->scheduleTypeParam() + ['department_id' => $this->idParam('Bölüm')] + $this->termParams(), ['schedule_type'], $this->publishStatus(...)),
            'bekleyen_degisiklikleri_getir' => $this->tool('Hocalara henüz bildirilmemiş program değişikliklerini hocaya göre getirir.', [], [], $this->pendingChanges(...)),
        ];
    }

    private function lessons(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $onlyIncomplete = filter_var($input['only_incomplete'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $filters = [];
        foreach (['program_id', 'department_id', 'lecturer_id', 'lesson_id'] as $key) {
            $filters[$key] = $this->id($input, $key);
        }
        $filters['semester_no'] = $this->optionalInt($input, 'semester_no', 1, 12);
        $filters['program_ids'] = $this->managedProgramIds();
        $placed = $this->repository->placedLessonHours($semester, $year);

        $rows = [];
        foreach ($this->repository->lessons($semester, $year, $filters) as $row) {
            $placedHours = $placed[(int) $row['id']] ?? 0;
            // Staj dersleri programa yerleştirilmez
            $missing = (int) $row['type'] === LessonType::INTERNSHIP->value ? 0 : max(0, (int) $row['hours'] - $placedHours);
            if ($onlyIncomplete && $missing === 0) {
                continue;
            }
            $rows[] = array_filter([
                'kod' => $row['code'], 'ad' => $row['name'], 'grup' => $this->groupLetter((int) $row['group_no']),
                'program' => $row['program'], 'yariyil' => (int) $row['semester_no'], 'hoca' => $row['lecturer'],
                'tur' => LessonType::tryFrom((int) $row['type'])?->label(), 'derslik_turu' => ClassroomType::tryFrom((int) $row['classroom_type'])?->label(),
                'mevcut' => (int) $row['size'], 'birlestirildigi_ders' => $row['parent'],
            ]) + ['haftalik_saat' => (int) $row['hours'], 'yerlestirilen_saat' => $placedHours, 'eksik_saat' => $missing];
        }

        return ['donem' => "$year $semester"] + $this->limited($rows, 'dersler');
    }

    private function examProblems(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $type = $this->examType($input);
        $programIds = $this->managedProgramIds();
        if (($programId = $this->id($input, 'program_id')) !== null) {
            if (!in_array($programId, $programIds, true)) {
                throw new ValidationException('Kullanıcının bu programın sınav analizini görme yetkisi yok');
            }
            $programIds = [$programId];
        }

        $analysis = new ExamAnalysisService();
        $result = match ($this->option($input, 'problem', ['daily_limit', 'class_overlap', 'incomplete'])) {
            'daily_limit' => $analysis->dailyLimitViolations($type, $semester, $year, $programIds),
            'class_overlap' => $analysis->classOverlaps($type, $semester, $year, $programIds),
            'incomplete' => $this->incompleteExams($analysis->incompleteLessons($type, $semester, $year, $programIds)),
        };

        return ['donem' => "$year $semester", 'sinav' => $type->label(), 'not' => 'week_index 0 birinci haftadır'] + $result;
    }

    /** Yapay zekâya yalnızca gereken alanlar gider; liste üst sınırda kesilir */
    private function incompleteExams(array $analysis): array
    {
        $rows = [];
        foreach ($analysis['programs'] as $program) {
            foreach ($program['lessons'] as $lesson) {
                $rows[] = array_filter([
                    'program' => $program['program'], 'yariyil' => $lesson['semester_no'], 'kod' => $lesson['code'], 'ad' => $lesson['name'],
                    'gruplar' => implode(', ', $lesson['groups']), 'birlesik' => implode(', ', $lesson['combined']),
                    'hoca' => implode(', ', $lesson['lecturers']), 'mevcut' => $lesson['size'],
                    'yerlesmeyen_ogrenci' => $lesson['status'] === 'partial' ? $lesson['remaining'] : null,
                ]);
            }
        }

        return [
            'ders_sayisi' => $analysis['lesson_count'], 'hic_yerlestirilmemis' => $analysis['unplaced_count'], 'kismen_yerlestirilmis' => $analysis['partial_count'],
        ] + $this->limited($rows, 'eksik_dersler');
    }

    private function publishStatus(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $type = $this->scheduleType($input);
        $rows = array_map(
            fn(array $row) => ['program' => $row['program'], 'yariyil' => (int) $row['semester_no'], 'yayinda' => (bool) $row['is_published']],
            $this->repository->programPublishStates($this->managedProgramIds($this->id($input, 'department_id')), $type, $semester, $year)
        );

        return ['donem' => "$year $semester", 'yayinda_olmayan' => count(array_filter($rows, fn(array $row) => !$row['yayinda'])),
            'not' => 'Henüz hiç kaydı olmayan programlar listelenmez'] + $this->limited($rows, 'programlar');
    }

    private function pendingChanges(): array
    {
        // Yetki süzgeci serviste (notify_changes). E-posta adresi aktarılmaz.
        return $this->limited(array_map(fn(array $row) => [
            'hoca' => $row['name'], 'bolum' => $row['department_name'], 'degisiklik_sayisi' => $row['change_count'],
            'degisiklikler' => array_map(fn(array $change) => ['tarih' => $change['created_at'], 'aciklama' => $change['detail']], array_slice($row['changes'], 0, self::MAX_CHANGES)),
        ] + (count($row['changes']) > self::MAX_CHANGES ? ['uyari' => 'Yalnızca ilk ' . self::MAX_CHANGES . ' değişiklik gösteriliyor'] : []), (new SchedulePublishService())->getPendingChangesGroupedByLecturer()), 'hocalar');
    }
}
