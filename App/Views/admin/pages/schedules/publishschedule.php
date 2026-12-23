<?php
/**
 * @var string $page_title
 * @var array $departments
 * @var array $lecturers
 * @var array $classrooms
 */

use App\Core\View;
use App\Enums\ExamType;
use function App\Helpers\e;
use function App\Helpers\getSettingValue;

$mailDriver = getSettingValue('mail_driver', 'mail', 'log');
$isTestMode = ($mailDriver !== 'smtp');
$canViewMailLog = $isTestMode && \App\Core\Gate::allowsRole('admin');
?>
<!--begin::App Main-->
<main class="app-main" data-is-test-mode="<?= $isTestMode ? 'true' : 'false' ?>" data-mail-log-url="<?= $canViewMailLog ? '/admin/maillog' : '' ?>">
    <!--begin::App Content Header-->
    <div class="app-content-header">
        <!--begin::Container-->
        <div class="container-fluid">
            <!--begin::Row-->
            <div class="row">
                <div class="col-sm-6 d-flex align-items-center">
                    <h3 class="mb-0 me-3"><?= e($page_title) ?></h3>
                    <?php if ($canViewMailLog): ?>
                        <a href="/admin/maillog" target="_blank" class="btn btn-outline-info btn-sm shadow-sm" title="Gönderilen test maillerini görüntüle">
                            <i class="bi bi-envelope-paper"></i> Test Mail Logları
                        </a>
                    <?php endif; ?>
                </div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-end">
                        <li class="breadcrumb-item"><a href="/admin">Ana Sayfa</a></li>
                        <li class="breadcrumb-item">Takvim İşlemleri</li>
                        <li class="breadcrumb-item active">Program Yayınla</li>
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
            <div class="row mb-3">
                <div class="col-12">
                    <div class="card card-primary card-outline">
                        <!-- .card-header -->
                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
                            <h3 class="card-title flex-fill"></h3>
                            <div class="flex-fill">
                                <div class="input-group">
                                    <select class="form-select" id="schedule_type" name="schedule_type">
                                        <option value="lesson">Ders Programı</option>
                                        <option value="<?= ExamType::MIDTERM->value ?>">Ara Sınav Programı</option>
                                        <option value="<?= ExamType::FINAL->value ?>">Final Programı</option>
                                        <option value="<?= ExamType::MAKEUP->value ?>">Bütünleme Programı</option>
                                    </select>
                                    <span class="input-group-text"> - </span>
                                    <select class="form-select" id="academic_year" name="academic_year">
                                        <?php for ($year = 2023; $year <= date('Y'); $year++): ?>
                                            <option value="<?= e($year . ' - ' . ($year + 1)) ?>"
                                                <?= getSettingValue("academic_year") == $year . ' - ' . ($year + 1) ? 'selected' : '' ?>>
                                                <?= e($year . ' - ' . ($year + 1)) ?>
                                            </option>
                                        <?php endfor; ?>
                                    </select>
                                    <span class="input-group-text"> - </span>
                                    <select class="form-select" id="semester" name="semester">
                                        <option value="Güz" <?= getSettingValue("semester") == 'Güz' ? 'selected' : '' ?>>
                                            Güz
                                        </option>
                                        <option value="Bahar" <?= getSettingValue("semester") == 'Bahar' ? 'selected' : '' ?>>
                                            Bahar
                                        </option>
                                        <option value="Yaz" <?= getSettingValue("semester") == 'Yaz' ? 'selected' : '' ?>>
                                            Yaz
                                        </option>
                                    </select>
                                </div>
                            </div>
                            <div class="card-tools">
                                <button type="button" class="btn btn-tool" data-lte-toggle="card-collapse">
                                    <i data-lte-icon="expand" class="bi bi-plus-lg"></i>
                                    <i data-lte-icon="collapse" class="bi bi-dash-lg"></i>
                                </button>
                            </div>
                        </div>
                        <!-- /.card-header -->
                        <div class="card-body">
                            <!-- Tabs navs -->
                            <ul class="nav nav-tabs mb-3" id="publishTabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link active" id="program-tab" data-bs-toggle="tab"
                                        data-bs-target="#program-tab-pane" type="button" role="tab"
                                        aria-controls="program-tab-pane" aria-selected="true" data-tab-value="program">Birim/Bölüm/Program
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="lecturer-tab" data-bs-toggle="tab"
                                        data-bs-target="#lecturer-tab-pane" type="button" role="tab"
                                        aria-controls="lecturer-tab-pane" aria-selected="false" data-tab-value="user">Hoca
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link" id="classroom-tab" data-bs-toggle="tab"
                                        data-bs-target="#classroom-tab-pane" type="button" role="tab"
                                        aria-controls="classroom-tab-pane" aria-selected="false" data-tab-value="classroom">Derslik
                                    </button>
                                </li>
                            </ul>

                            <!-- Tabs content -->
                            <div class="tab-content" id="publishTabsContent">
                                <!-- Bölüm/Program Tab -->
                                <div class="tab-pane fade show active" id="program-tab-pane" role="tabpanel"
                                    aria-labelledby="program-tab" tabindex="0">
                                    <!--begin::Row-->
                                    <div class="row">
                                        <div class="col-12 mb-3">
                                            <?= View::renderComponent('schedules/_programSelector', [
                                                'units' => $units ?? [],
                                                'selectedUnitId' => $selected_unit_id ?? '',
                                                'selectedDepartmentId' => $selected_department_id ?? '',
                                                'selectedProgramId' => $selected_program_id ?? '',
                                                'selectedSemesterNo' => $selected_semester_no ?? '',
                                                'selectedSemester' => getSettingValue("semester") ?? 'Güz',
                                                'showFormText' => true,
                                                'customButtonHtml' => '<div class="d-flex align-items-center gap-3">'
                                                    . '<div class="btn-group publish-btn-group" role="group" aria-label="Birim/Bölüm/Program yayınlama">'
                                                    . '<button class="btn btn-success btn-publish" type="button" data-action="publish" disabled>'
                                                    . '<i class="bi bi-globe me-1"></i>Yayınla'
                                                    . '</button>'
                                                    . '<button class="btn btn-secondary btn-unpublish" type="button" data-action="unpublish" disabled>'
                                                    . '<i class="bi bi-globe-x me-1"></i>Yayından Kaldır'
                                                    . '</button>'
                                                    . '</div>'
                                                    . '<span class="badge text-bg-info publish-stats d-none"></span>'
                                                    . '</div>'
                                            ]) ?>
                                        </div>
                                    </div>
                                    <!--end::Row-->
                                </div>
                                <!-- Hoca Tab -->
                                <div class="tab-pane fade" id="lecturer-tab-pane" role="tabpanel"
                                    aria-labelledby="lecturer-tab" tabindex="0">
                                    <!--begin::Row-->
                                    <div class="row">
                                        <div class="col-12 mb-3">
                                            <div class="row">
                                                <div class="col-12 col-md-6">
                                                    <select class="form-select tom-select" id="lecturer_unit_id" name="lecturer_unit_id">
                                                        <option value="">Birim Seçiniz</option>
                                                        <?php foreach ($units as $unit): ?>
                                                            <option value="<?= (int)$unit->id ?>"><?= e($unit->name) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <div class="form-text">
                                                        Birim seçilmezse işlem yapılamaz.
                                                    </div>
                                                </div>
                                                <div class="col-12 col-md-6">
                                                    <div class="input-group">
                                                        <select class="form-select tom-select" id="lecturer_id" name="lecturer_id" placeholder="Öğretim Üyesi / Görevlisi Seçiniz">
                                                            <option value="0">İlk olarak Birim Seçiniz</option>
                                                        </select>
                                                        <div class="btn-group publish-btn-group" role="group" aria-label="Hoca yayınlama">
                                                            <button class="btn btn-success btn-publish" type="button" data-action="publish" disabled>
                                                                <i class="bi bi-globe me-1"></i>Yayınla
                                                            </button>
                                                            <button class="btn btn-secondary btn-unpublish" type="button" data-action="unpublish" disabled>
                                                                <i class="bi bi-globe-x me-1"></i>Yayından Kaldır
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <div class="form-text mt-1">
                                                        Hoca seçilmezse birime ait tüm hoca programları işlem görür.
                                                        <span class="badge text-bg-info publish-stats ms-2 d-none"></span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <!--end::Row-->
                                </div>
                                <!-- Derslik Tab -->
                                <div class="tab-pane fade" id="classroom-tab-pane" role="tabpanel"
                                    aria-labelledby="classroom-tab" tabindex="0">
                                    <!--begin::Row-->
                                    <div class="row">
                                        <div class="col-12 mb-3">
                                            <div class="row">
                                                <div class="col-12 col-md-4">
                                                    <select class="form-select tom-select" id="classroom_unit_id" name="classroom_unit_id">
                                                        <option value="">Birim Seçiniz</option>
                                                        <?php foreach ($units as $unit): ?>
                                                            <option value="<?= (int)$unit->id ?>"><?= e($unit->name) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <div class="form-text">
                                                        Birim seçilmezse işlem yapılamaz.
                                                    </div>
                                                </div>
                                                <div class="col-12 col-md-4">
                                                    <select class="form-select tom-select" id="classroom_building_id" name="classroom_building_id">
                                                        <option value="0">İlk olarak Birim Seçiniz</option>
                                                    </select>
                                                    <div class="form-text">
                                                        Bina seçilmezse birime ait tüm derslikler işlem görür.
                                                    </div>
                                                </div>
                                                <div class="col-12 col-md-4">
                                                    <div class="input-group">
                                                        <select class="form-select" id="classroom_id" name="classroom_id">
                                                            <option value="0">İlk olarak Bina Seçiniz</option>
                                                        </select>
                                                        <div class="btn-group publish-btn-group" role="group" aria-label="Derslik yayınlama">
                                                            <button class="btn btn-success btn-publish" type="button" data-action="publish" disabled>
                                                                <i class="bi bi-globe me-1"></i>Yayınla
                                                            </button>
                                                            <button class="btn btn-secondary btn-unpublish" type="button" data-action="unpublish" disabled>
                                                                <i class="bi bi-globe-x me-1"></i>Yayından Kaldır
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <div class="form-text mt-1">
                                                        Derslik seçilmezse binaya ait tüm derslikler işlem görür.
                                                        <span class="badge text-bg-info publish-stats ms-2 d-none"></span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <!--end::Row-->
                                </div>
                            </div>
                            
                            <!-- Sonuç konteyneri -->
                            <div id="publish_results_container" class="mt-4" style="display:none;">
                                <div class="alert alert-info">
                                    <h5 class="alert-heading mb-1"><i class="bi bi-info-circle me-2"></i>İşlem Sonucu</h5>
                                    <p class="mb-0 result-text"></p>
                                </div>
                            </div>
                        </div>
                        <!--end::card-body-->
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
