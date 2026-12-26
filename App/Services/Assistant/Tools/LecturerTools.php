<?php

namespace App\Services\Assistant\Tools;

use App\Core\Gate;
use App\Enums\ExamType;
use App\Enums\PermissionType;
use App\Helpers\TimeHelper;
use App\Repositories\UserRepository;

/**
 * Öğretim elemanları: ders yükü, gözetmenlik sayıları ve saat tercihleri.
 *
 * Hocaların yazdığı program notları (schedule_notes) bilerek eklenmemiştir: serbest metin olduğu için sağlık gibi
 * hassas bilgi içerebilir ve yurt dışındaki servise aktarılmamalıdır.
 */
class LecturerTools extends AssistantToolSet
{
    public function tools(): array
    {
        $department = ['department_id' => $this->idParam('Hocanın kadrosunun bulunduğu bölüm')];

        return [
            'hocalari_listele' => $this->tool('Kullanıcının ayrıntılarını görebildiği hocaları bölümü, ders sayısı ve haftalık ders saatiyle, en yüklüden başlayarak listeler. '
                . '"Hangi hocanın ders yükü fazla", "şu bölümün hocaları kim" gibi sorular için.', $department + $this->termParams(), [], $this->lecturers(...)),
            'hoca_bilgisini_getir' => $this->tool('Tek bir hocanın bölümünü, dönemdeki derslerini, haftalık ders saatini, sınav türlerine göre gözetmenlik sayısını ve saat tercihlerini getirir.',
                ['lecturer_id' => $this->idParam('Hoca')] + $this->termParams(), ['lecturer_id'], $this->lecturer(...)),
            'gozetmenlik_sayilarini_getir' => $this->tool('Hocaların gözetmenlik görevi sayılarını sınav türlerine göre, en çok görevliden başlayarak getirir. Görev dağılımı soruları için.',
                $department + $this->examTypeParam() + $this->termParams(), [], $this->duties(...)),
            'saat_tercihlerini_getir' => $this->tool('Hocaların tercih ettiği ve uygun olmadığını işaretlediği gün ve saatleri getirir.',
                $this->scheduleTypeParam() + ['lecturer_id' => $this->idParam('Hoca')] + $department + $this->termParams(), ['schedule_type'], $this->preferences(...)),
        ];
    }

    private function lecturers(array $input): array
    {
        [$year, $semester] = $this->term($input);

        return ['donem' => "$year $semester", 'not' => 'Yalnızca kullanıcının ayrıntılarını görebildiği hocalar listelenir. Birleştirilmiş dersler ders yükünde bir kez sayılır']
            + $this->limited(array_map(
                fn(array $row) => array_diff_key($row, ['id' => 0]),
                $this->viewableLoads($input, $semester, $year)
            ), 'hocalar');
    }

    private function lecturer(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $user = $this->viewableLecturer($this->id($input, 'lecturer_id') ?? 0, $semester, $year);
        $userId = (int) $user->id;
        $load = $this->repository->lecturerLoads(null, $semester, $year, null, $userId)[0] ?? [];
        $duties = (new UserRepository())->getExamDutyStats($semester, $year, userIds: [$userId])[0]['by_type'] ?? [];

        return ['donem' => "$year $semester"] + array_diff_key($load, ['id' => 0]) + [
            'dersleri' => array_map(fn(array $row) => array_filter([
                'kod' => $row['code'], 'ad' => $row['name'], 'grup' => $this->groupLetter((int) $row['group_no']), 'program' => $row['program'], 'yariyil' => (int) $row['semester_no'],
                'saat' => (int) $row['hours'], 'birlestirildigi_ders' => $row['parent'],
            ]), $this->repository->lessons($semester, $year, ['lecturer_id' => $userId])),
            'gozetmenlik_sayilari' => $this->byExamLabel($duties),
            'saat_tercihleri' => array_filter(array_combine(
                ['Ders programı', ...array_map(fn(ExamType $t) => $t->label(), ExamType::cases())],
                array_map(fn(string $type) => $this->preferenceRows([$userId], $type, $semester, $year), ['lesson', ...ExamType::values()])
            )),
        ];
    }

    private function duties(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $type = isset($input['exam_type']) ? $this->examType($input) : null;
        $departmentId = $this->id($input, 'department_id');
        $rows = [];
        foreach ($this->managedUnitIds() as $unitId) {
            foreach ((new UserRepository())->getExamDutyStats($semester, $year, $unitId, $departmentId, onlyTypes: $type ? [$type] : null) as $row) {
                $rows[$row['id']] = ['hoca' => $row['full_name'], 'bolum' => $row['department_name'], 'toplam' => $row['total'], 'toplam_dakika' => $row['total_minutes']]
                    + ($type ? [] : ['turlere_gore' => $this->byExamLabel($row['by_type'])]);
            }
        }
        usort($rows, fn(array $a, array $b) => [$b['toplam'], $a['hoca']] <=> [$a['toplam'], $b['hoca']]);

        return ['donem' => "$year $semester", 'sinav' => $type?->label() ?? 'Tüm sınavlar'] + $this->limited($rows, 'hocalar');
    }

    private function preferences(array $input): array
    {
        [$year, $semester] = $this->term($input);
        $type = $this->scheduleType($input);
        $lecturerId = $this->id($input, 'lecturer_id');
        $ids = $lecturerId !== null
            ? [(int) $this->viewableLecturer($lecturerId, $semester, $year)->id]
            : array_column($this->viewableLoads($input, $semester, $year), 'id');

        return ['donem' => "$year $semester", 'not' => 'Yalnızca kullanıcının ayrıntılarını görebildiği hocalar listelenir']
            + $this->limited($this->preferenceRows($ids, $type, $semester, $year, true));
    }

    /** Yönetilen birimlerdeki hocalardan, sitede profilini görebildikleri (UserPolicy::view) */
    private function viewableLoads(array $input, string $semester, string $year): array
    {
        $loads = $this->repository->lecturerLoads($this->managedUnitIds(), $semester, $year, $this->id($input, 'department_id'));
        $visible = [];
        foreach ((new UserRepository())->findByIds(array_column($loads, 'id')) as $user) {
            $visible[(int) $user->id] = Gate::check(PermissionType::VIEW->value, $user);
        }

        return array_values(array_filter($loads, fn(array $row) => $visible[$row['id']] ?? false));
    }

    private function preferenceRows(array $ids, string $type, string $semester, string $year, bool $withName = false): array
    {
        return array_map(fn(array $row) => ($withName ? ['hoca' => $row['lecturer']] : []) + ($type === 'lesson' ? [] : ['hafta' => (int) $row['week_index'] + 1]) + [
            'gun' => TimeHelper::dayName((int) $row['day_index']),
            'saat' => substr($row['start_time'], 0, 5) . '-' . substr($row['end_time'], 0, 5),
            'durum' => $row['status'] === 'preferred' ? 'Tercih ediyor' : 'Uygun değil',
        ], $this->repository->lecturerPreferences($ids, $type, $semester, $year));
    }

    /** @param array<string, int> $byType */
    private function byExamLabel(array $byType): array
    {
        $result = [];
        foreach ($byType as $type => $count) {
            $result[ExamType::from($type)->label()] = $count;
        }

        return $result;
    }
}
