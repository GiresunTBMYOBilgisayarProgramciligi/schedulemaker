<?php
/**
 * @var Program $program
 * @var array $departments
 * @var Department $department
 * @var User $lecturer
 * @var Lesson $lesson
 * @var string $page_title
 * @var array $lecturers
 * @var array<string, array{id: int, name: string}> $term_lecturers "yıl|dönem" => o dönemin hocası
 * @var bool|null $has_multiple_units
 * @var array $classroomTypes
 * @var Building[] $buildings
 * @var bool|null $has_multiple_building_units
 */

use App\Core\Gate;
use App\Enums\LessonType;
use function App\Helpers\e;
use function App\Helpers\renderBuildingSelectOptions;
use function App\Helpers\renderLecturerSelectOptions;
use function App\Helpers\getSettingValue;

?>
<!--begin::App Main-->
<main class="app-main">
    <!--begin::App Content Header-->
    <div class="app-content-header">
        <!--begin::Container-->
        <div class="container-fluid">
            <!--begin::Row-->
            <div class="row">
                <div class="col-sm-6"><h3 class="mb-0"><?= e($page_title) ?></h3></div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-end">
                        <li class="breadcrumb-item"><a href="/admin">Ana Sayfa</a></li>
                        <li class="breadcrumb-item">Ders İşlemleri</li>
                        <li class="breadcrumb-item active">Düzenle</li>
                    </ol>
                </div>
            </div>
            <!--end::Row-->
        </div>
        <!--end::Container-->
    </div>
    <!--end::App Content Header-->
    <!--begin::App Content-->
    <div class="app-content">
        <!--begin::Container-->
        <div class="container-fluid">
            <!--begin::Row-->
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <form action="/ajax/updateLesson" method="post" class="ajaxForm updateForm"
                              title="Ders Bilgilerini Güncelle">
                            <input type="hidden" name="id" value="<?= (int)$lesson->id ?>">
                            <div class="card-body pb-0">
                                <div class="row">
                                    <div class="col-md-1">
                                        <div class="mb-3">
                                            <label class="form-label" for="code">Kodu</label>
                                            <input type="text" class="form-control" id="code" name="code"
                                                   placeholder="Kodu"
                                                   value="<?= e($lesson->code) ?>"
                                                   required
                                                <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>
                                            >
                                        </div>
                                    </div>
                                    <div class="col-md-1">
                                        <div class="mb-3">
                                            <label class="form-label" for="group_no">Grup No</label>
                                            <input type="number" class="form-control" id="group_no" name="group_no"
                                                   placeholder="Grup No"
                                                   value="<?= (int)$lesson->group_no ?>"
                                                   min="0"
                                                   <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>
                                                   required>
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="mb-3">
                                            <label class="form-label" for="type">Türü</label>
                                            <select class="form-select" id="type" name="type" <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <?php foreach (LessonType::toArray() as $id => $type): ?>
                                                    <option value="<?= (int)$id ?>"
                                                        <?= $id == $lesson->type ? "selected" : "" ?>><?= e($type) ?></option>
                                                <?php endforeach ?>
                                            </select>
                                        </div>
                                    </div>

                                    <div class="col-md-2">
                                        <div class="mb-3">
                                            <label class="form-label" for="semester_no">Yarıyılı</label>
                                            <select class="form-select" id="semester_no" name="semester_no" data-field="lesson-semester" <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <?php for ($i = 1; $i <= 12; $i++): ?>
                                                    <option value="<?= $i ?>"
                                                        <?= $i == $lesson->semester_no ? "selected" : "" ?>><?= $i ?>. Yarıyıl</option>
                                                <?php endfor ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label" for="name">Adı</label>
                                            <input type="text" class="form-control" id="name" name="name"
                                                   placeholder="Adı" value="<?= e($lesson->name) ?>" required <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                        </div>
                                    </div>
                                    <div class="col-md-2">
                                        <div class="mb-3">
                                            <label class="form-label" for="hours">Ders Saati</label>
                                            <input type="number" class="form-control" id="hours" name="hours"
                                                   placeholder="Ders Saati" value="<?= (int)$lesson->hours ?>" required <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label" for="unit_id">Üst Birim</label>
                                            <select class="form-select tom-select" id="unit_id" name="unit_id" required
                                                <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <option value="">Birim Seçiniz</option>
                                                <?php foreach ($units as $unit): ?>
                                                    <!-- Use $lesson->department->unit_id to select the correct unit -->
                                                    <option value="<?= (int)$unit->id ?>" <?= ($lesson->department->unit_id ?? '') == $unit->id ? 'selected' : '' ?>><?= e($unit->name) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label" for="department_id">Bölüm</label>
                                            <select class="form-select tom-select" id="department_id"
                                                name="department_id" required data-selected="<?= (int)($lesson->department_id ?? 0) ?>"
                                                <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <option value="0">İlk olarak Birim Seçiniz</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label" for="program_id">Program</label>
                                            <select class="form-select" id="program_id" name="program_id" required
                                                data-selected="<?= (int)($lesson->program_id ?? 0) ?>" <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <option value="0">İlk olarak Bölüm Seçiniz</option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <label class="col-form-label mb-0" for="building_id">Bina Seçimi</label>
                                                <div>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-load-all-buildings" title="Tüm Birimlerden Bina Seç" <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>><i class="bi bi-globe"></i> Tüm Binalar</button>
                                                </div>
                                            </div>
                                            <select class="form-select tom-select" id="building_id" name="building_id" required data-selected="<?= (int)($lesson->building_id ?? 0) ?>" <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <?= renderBuildingSelectOptions($buildings ?? [], (int)($lesson->building_id ?? 0) ?: null, $has_multiple_building_units ?? null, 'Bina seçiniz...') ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label"  for="classroom_type">Derslik Türü</label>
                                            <select class="form-select" id="classroom_type" name="classroom_type">
                                                <?php foreach ($classroomTypes as $id=>$classroomType): ?>
                                                    <option value="<?= (int)$id ?>" <?=$id==$lesson->classroom_type ? "selected":""?>><?= e($classroomType) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label" for="size">Mevcut / Kontenjan</label>
                                            <input type="number" class="form-control" id="size" name="size"
                                                   placeholder="Mevcut / Kontenjan" value="<?= (int)$lesson->size ?>" required>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label class="col-form-label" for="settings[general][academic_year]">Dönem</label>
                                            <div class="input-group ">
                                                <select class="form-select" id="academic_year" name="academic_year"
                                                    <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                    <?php 
                                                     $currentAcademicYear = getSettingValue('academic_year');
                                                     $currentSemester = getSettingValue('semester');
                                                     ?>
                                                    <?php for ($year = 2023; $year <= date('Y'); $year++): ?>
                                                        <option value="<?= e($year . ' - ' . ($year + 1)) ?>" <?= $currentAcademicYear == $year . ' - ' . ($year + 1) ? 'selected' : '' ?>>
                                                            <?= e($year . ' - ' . ($year + 1)) ?>
                                                        </option>
                                                    <?php endfor; ?>
                                                </select>
                                                <span class="input-group-text"> - </span>
                                                <select class="form-select" id="semester" name="semester"
                                                    <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                    <option value="Güz" <?= $currentSemester == 'Güz' ? 'selected' : '' ?>>Güz</option>
                                                    <option value="Bahar" <?= $currentSemester == 'Bahar' ? 'selected' : '' ?>>Bahar</option>
                                                    <option value="Yaz" <?= $currentSemester == 'Yaz' ? 'selected' : '' ?>>Yaz</option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <label class="col-form-label mb-0" for="lecturer_id">Dersin Hocası</label>
                                                <?php if(Gate::allowsRole("department_head")): ?>
                                                <div>
                                                    <button type="button" class="btn btn-sm btn-outline-primary" id="btn-load-filtered-lecturers" title="Seçili Birime Ait Hocaları Getir"><i class="bi bi-arrow-clockwise"></i> Listeyi Getir</button>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-load-all-lecturers" title="Tüm Birimlerden Seç"><i class="bi bi-globe"></i></button>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                            <select class="form-select tom-select" id="lecturer_id" name="lecturer_id"
                                                data-term-lecturers="<?= e(json_encode((object) ($term_lecturers ?? []), JSON_UNESCAPED_UNICODE)) ?>"
                                                <?= Gate::allowsRole("department_head") ? "" : "disabled" ?>>
                                                <?= renderLecturerSelectOptions($lecturers ?? [], $lesson->lecturer?->id, $has_multiple_units ?? null, '') ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                            </div>
                            <div class="card-footer text-end">
                                <button type="submit" class="btn btn-primary">Güncelle</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <!--end::Row-->
        </div>
        <!--end::Container-->
    </div>
    <!--end::App Content-->
</main>
<!--end::App Main-->
