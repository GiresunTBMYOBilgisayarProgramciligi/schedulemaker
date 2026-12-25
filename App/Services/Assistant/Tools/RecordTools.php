<?php

namespace App\Services\Assistant\Tools;

use App\Enums\ClassroomType;
use App\Enums\ExamType;
use App\Exceptions\ValidationException;
use App\Helpers\TimeHelper;
use function App\Helpers\getSettingValue;

/**
 * Tanım kayıtları: arama, birim/bölüm/program yapısı, derslikler ve dönem ayarları.
 */
class RecordTools extends AssistantToolSet
{
    private const RECORD_KINDS = ['lecturer', 'department', 'program', 'lesson', 'classroom'];

    public function tools(): array
    {
        return [
            'kayit_bul' => $this->tool('Hoca, bölüm, program, ders veya dersliği adıyla arar ve id değerini döndürür. Diğer işlevlere id vermeden önce kullan. '
                . 'Aramaya "hoca" gibi hitap sözcüklerini ve Türkçe ekleri yazma.', [
                'kind' => ['type' => 'string', 'enum' => self::RECORD_KINDS],
                'query' => ['type' => 'string', 'description' => 'Adın tamamı veya bir parçası; derste ders kodu da olabilir'],
            ] + $this->termParams(), ['kind', 'query'], $this->find(...)),
            'birim_yapisini_getir' => $this->tool('Kullanıcının yönettiği birimleri, bölümleri, bölüm başkanlarını ve programları id değerleriyle getirir.', [], [], $this->structure(...)),
            'derslikleri_listele' => $this->tool('Derslikleri bina, tür, ders ve sınav kapasitesiyle listeler. Belirli bir saatte boş derslik için bos_olanlari_bul kullanılır.', [
                'type' => ['type' => 'string', 'enum' => array_values(ClassroomType::toArray())],
                'min_class_size' => ['type' => 'integer', 'description' => 'En az ders kapasitesi'],
                'min_exam_size' => ['type' => 'integer', 'description' => 'En az sınav kapasitesi'],
            ], [], $this->classrooms(...)),
            'donem_bilgisini_getir' => $this->tool('Etkin akademik yıl ve dönemi, ders ve sınav dönemlerinin tarihlerini, gün içi saatleri ve bir sınıfın günlük sınav sınırını getirir.', [], [], $this->termInfo(...)),
        ];
    }

    private function find(array $input): array
    {
        $query = $input['query'] ?? null;
        if (!is_string($query) || trim($query) === '' || mb_strlen($query) > 100) {
            throw new ValidationException('query 1-100 karakter olmalıdır');
        }
        [$year, $semester] = $this->term($input);
        $rows = match ($this->option($input, 'kind', self::RECORD_KINDS)) {
            'lecturer' => $this->repository->searchLecturers($query),
            'department' => $this->repository->searchDepartments($query),
            'program' => $this->repository->searchPrograms($query),
            'lesson' => $this->repository->searchLessons($query, $semester, $year),
            'classroom' => $this->repository->searchClassrooms($query),
        };

        return ['sonuclar' => $rows];
    }

    private function structure(): array
    {
        return ['birimler' => $this->repository->departmentTree(array_map(fn($d) => (int) $d->id, $this->managedDepartments()))];
    }

    private function classrooms(array $input): array
    {
        $types = ClassroomType::toArray();
        $type = isset($input['type']) ? (int) array_search($this->option($input, 'type', array_values($types)), $types, true) : null;

        return $this->limited(array_map(
            fn(array $row) => ['tur' => $types[(int) $row['type']] ?? null] + array_diff_key($row, ['type' => 0]),
            $this->repository->classrooms($type, $this->optionalInt($input, 'min_class_size', 1, 10000), $this->optionalInt($input, 'min_exam_size', 1, 10000))
        ));
    }

    private function termInfo(): array
    {
        $exams = [];
        foreach (ExamType::cases() as $type) {
            $startKey = $type->startDateSettingKey();
            $exams[$type->label()] = [
                'baslangic' => getSettingValue($startKey, 'exam'),
                'bitis' => getSettingValue(str_replace('_start_', '_end_', $startKey), 'exam'),
                'bir_sinifin_gunluk_sinav_siniri' => $type->maxExamsPerDay(),
            ];
        }
        $hours = fn(string $group) => [
            'gun_baslangici' => getSettingValue('day_start', $group), 'gun_bitisi' => getSettingValue('day_end', $group),
            'son_gun' => TimeHelper::dayName((int) getSettingValue('maxDayIndex', $group, 4)),
            'sure_dakika' => getSettingValue('duration', $group), 'ara_dakika' => getSettingValue('break', $group),
        ];

        return [
            'etkin_donem' => getSettingValue('academic_year') . ' ' . getSettingValue('semester'),
            'ders_donemi' => ['baslangic' => getSettingValue('lesson_start_date', 'lesson'), 'bitis' => getSettingValue('lesson_end_date', 'lesson')] + $hours('lesson'),
            'sinav_gunu' => $hours('exam'),
            'sinavlar' => $exams,
        ];
    }
}
