<?php
/**
 * @var string $page_title
 * @var array $programs
 * @var bool|null $has_multiple_units
 * @var int|null $selected_program_id
 * @var array $lecturers
 * @var array $buildings
 * @var array $classroomTypes
 * @var array $lessonTypes
 * @var string $current_academic_year
 * @var string $current_semester
 */
use App\Core\Gate;
use App\Models\Lesson;
use App\Enums\UserRole;
use function App\Helpers\e;
use function App\Helpers\renderProgramSelectOptions;
use function App\Helpers\renderLecturerSelectOptions;
use function App\Helpers\renderBuildingSelectOptions;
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
                        <li class="breadcrumb-item active">Ders Atama</li>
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
            <!-- Filtre Kartı -->
            <div class="card card-primary card-outline mb-4">
                <div class="card-header">
                    <h3 class="card-title"><i class="bi bi-funnel me-1"></i> Dönem ve Program Seçimi</h3>
                </div>
                <div class="card-body">
                    <form id="filterForm" class="row g-3 align-items-end">
                        <!-- Akademik Yıl -->
                        <div class="col-xl-2 col-md-3">
                            <label for="academic_year" class="form-label fw-bold">Akademik Yıl</label>
                            <select class="form-select" id="academic_year" name="academic_year">
                                <?php for ($year = 2023; $year <= (int)date('Y') + 1; $year++): ?>
                                    <?php $yOption = $year . ' - ' . ($year + 1); ?>
                                    <option value="<?= e($yOption) ?>" <?= $current_academic_year === $yOption ? 'selected' : '' ?>>
                                        <?= e($yOption) ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <!-- Dönem -->
                        <div class="col-xl-2 col-md-3">
                            <label for="semester" class="form-label fw-bold">Dönem</label>
                            <select class="form-select" id="semester" name="semester">
                                <option value="Güz" <?= $current_semester === 'Güz' ? 'selected' : '' ?>>Güz</option>
                                <option value="Bahar" <?= $current_semester === 'Bahar' ? 'selected' : '' ?>>Bahar</option>
                                <option value="Yaz" <?= $current_semester === 'Yaz' ? 'selected' : '' ?>>Yaz</option>
                            </select>
                        </div>

                        <!-- Program -->
                        <div class="col-xl-3 col-md-6">
                            <label for="program_id" class="form-label fw-bold">Program</label>
                            <select class="form-select" id="program_id" name="program_id">
                                <?= renderProgramSelectOptions($programs, $selected_program_id, $has_multiple_units) ?>
                            </select>
                        </div>

                        <!-- Aksiyon Butonları -->
                        <div class="col-xl-5 col-md-12 text-md-end d-flex flex-wrap gap-1 justify-content-md-end align-items-center">
                            <button type="button" id="btnOpenUbsModal" class="btn btn-warning text-dark" title="UBS / ÖBS ders listesi Excel dosyasından aktar">
                                <i class="bi bi-file-earmark-arrow-up me-1"></i> UBS'den İçe Aktar
                            </button>
                            <button type="button" id="btnExportExcel" class="btn btn-success" title="Seçili programın ders atama listesini Excel formatında indir">
                                <i class="bi bi-file-earmark-excel me-1"></i> Excel İndir
                            </button>
                            <?php if (Gate::allowsRole(UserRole::DepartmentHead)): ?>
                                <button type="button" id="btnExportAllExcel" class="btn btn-outline-success" title="Yetkili olduğunuz tüm programların ders atama listesini tek dosyada indir">
                                    <i class="bi bi-file-earmark-spreadsheet me-1"></i> Tüm Programları Excel İndir
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- UBS İçe Aktarma Modu Bilgi Bandı -->
            <div id="ubsImportBanner" class="alert alert-warning border-warning shadow-sm d-none mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h5 class="alert-heading mb-1">
                            <i class="bi bi-file-earmark-spreadsheet-fill text-warning me-2"></i>
                            <strong>UBS İçe Aktarma Modu:</strong> <span id="ubsProgramName" class="fw-bold"></span>
                        </h5>
                        <p class="mb-0 small text-secondary" id="ubsSummaryText"></p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" id="btnCancelUbsMode" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-x-circle me-1"></i> İptal / Normal Listeye Dön
                        </button>
                        <button type="button" id="btnSaveAllUbs" class="btn btn-success btn-sm fw-bold">
                            <i class="bi bi-check-all me-1"></i> Tüm UBS Derslerini Kaydet
                        </button>
                    </div>
                </div>
            </div>

            <!-- Etkin olmayan dönem bilgisi (JS gösterir) -->
            <div id="lecturerOnlyNotice" class="alert alert-info d-none mb-3">
                <i class="bi bi-lock me-1"></i>
                Seçili dönem etkin değil, <strong>yalnızca öğretim elemanı</strong> değiştirilebilir. Mevcut, saat, tür, yarıyıl, derslik türü ve bina bütün dönemlerde ortak olduğundan kilitli.
            </div>

            <!-- Dersler Kartı -->
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h3 class="card-title m-0"><i class="bi bi-list-check me-1"></i> Ders Listesi ve Hoca Atamaları</h3>
                    <div class="ms-auto d-flex align-items-center gap-2">
                        <?php if (Gate::check("create", Lesson::class)): ?>
                            <a href="/admin/addlesson/<?= (int)($selected_program_id ?? 0) ?>" id="btnAddLesson" class="btn btn-sm btn-outline-primary" title="Seçili programa yeni ders ekle">
                                <i class="bi bi-plus-lg me-1"></i> Ders Ekle
                            </a>
                        <?php endif; ?>
                        <button type="button" id="btnToggleAllLecturers" class="btn btn-sm btn-outline-secondary" data-show-all="false" title="Tüm üniversite hocalarını hoca listelerine ekle/kaldır">
                            <i class="bi bi-globe me-1"></i> Tüm Hocaları Göster
                        </button>
                        <button type="button" class="btn btn-sm btn-success btn-save-all d-none">
                            <i class="bi bi-check-all me-1"></i> Tüm Değişiklikleri Kaydet
                        </button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0" id="assignmentTable">
                            <thead class="table-light">
                            <tr>
                                <th style="width: 90px;">Kodu</th>
                                <th style="width: 60px;" class="text-center">Grup</th>
                                <th>Dersin Adı</th>
                                <th style="width: 110px;" class="text-center">Yarıyıl</th>
                                <th style="width: 140px;">Türü</th>
                                <th style="width: 100px;" class="text-center">Mevcut</th>
                                <th style="width: 90px;" class="text-center">Saati</th>
                                <th style="width: 250px;">Öğretim Elemanı</th>
                                <th style="width: 160px;">Derslik Türü</th>
                                <th style="width: 150px;">Bina</th>
                                <th style="width: 80px;" class="text-center">İşlem</th>
                            </tr>
                            </thead>
                            <tbody id="assignmentTableBody">
                            <tr>
                                <td colspan="11" class="text-center py-4 text-muted">
                                    <i class="bi bi-arrow-up-circle fs-3 d-block mb-2"></i>
                                    Dersleri görüntülemek için yukarıdan seçim yapıp "Dersleri Listele" butonuna tıklayınız.
                                </td>
                            </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <!-- Card Footer (Alt kaydet butonu) -->
                <div class="card-footer text-end py-2">
                    <button type="button" class="btn btn-success btn-save-all d-none">
                        <i class="bi bi-check-all me-1"></i> Tüm Değişiklikleri Kaydet
                    </button>
                </div>
            </div>
        </div>
        <!--end::Container-->
    </div>
    <!--end::App Content-->
</main>
<!--end::App Main-->

<!-- Seçenek Şablonları (JS tarafından kullanılır) -->
<template id="lecturerOptionsTemplate">
    <option value="">-- Atanmamış --</option>
    <?php foreach ($lecturers as $lec): ?>
        <?php if (!$lec->isAcademic()) continue; ?>
        <?php
            $unitId = (int)($lec->department?->unit_id ?? $lec->unit_id ?? 0);
            $unitName = $lec->department?->unit?->name ?? $lec->unit?->name ?? 'Diğer Birim';
            $deptId = (int)($lec->department_id ?? 0);
            $deptName = $lec->department?->name ?? 'Diğer Bölüm';
        ?>
        <option value="<?= (int)$lec->id ?>" 
                data-unit-id="<?= $unitId ?>"
                data-unit-name="<?= e($unitName) ?>"
                data-department-id="<?= $deptId ?>"
                data-department-name="<?= e($deptName) ?>">
            <?= e($lec->getFullName(true)) ?>
        </option>
    <?php endforeach; ?>
</template>

<template id="lessonTypeOptionsTemplate">
    <?php foreach ($lessonTypes as $val => $lbl): ?>
        <option value="<?= e($val) ?>"><?= e($lbl) ?></option>
    <?php endforeach; ?>
</template>

<template id="classroomTypeOptionsTemplate">
    <option value="">-- Seçiniz --</option>
    <?php foreach ($classroomTypes as $val => $lbl): ?>
        <option value="<?= e($val) ?>"><?= e($lbl) ?></option>
    <?php endforeach; ?>
</template>

<template id="semesterNoOptionsTemplate">
    <?php foreach ($semesterNoList as $val => $lbl): ?>
        <option value="<?= (int)$val ?>"><?= e($lbl) ?></option>
    <?php endforeach; ?>
</template>

<template id="buildingOptionsTemplate">
    <?= renderBuildingSelectOptions($buildings, null, $has_multiple_building_units ?? null) ?>
</template>

<!-- UBS İçe Aktarma Modalı -->
<div class="modal fade" id="ubsImportModal" tabindex="-1" aria-labelledby="ubsImportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning bg-opacity-25">
                <h5 class="modal-title" id="ubsImportModalLabel">
                    <i class="bi bi-file-earmark-spreadsheet me-2"></i> UBS'den Ders İçe Aktar
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <form id="ubsUploadForm" enctype="multipart/form-data">
                <div class="modal-body">
                    <div class="alert alert-light border mb-3">
                        <div class="small text-muted mb-1">Seçili Hedef:</div>
                        <div class="fw-bold" id="ubsModalTargetInfo">Program: - | Dönem: -</div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="ubsFileInput" class="form-label fw-bold">UBS Dosyası <span class="text-muted fw-normal">(.xlsx, .xls veya .csv)</span></label>
                        <input type="file" class="form-control" id="ubsFileInput" name="importFile" accept=".xlsx,.xls,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,text/csv" required>
                        <div class="form-text">
                            Üniversite Bilgi Sistemi'nden (ÖBS / UBS) indirilen
                            <strong>AcilanDersler.xlsx</strong> veya <strong>.csv</strong> dosyasını seçiniz.
                        </div>
                    </div>

                    <div class="bg-light p-2 rounded small text-secondary">
                        <ul class="mb-0 ps-3">
                            <li>Hocası atanmamış dersler otomatik elenir.</li>
                            <li>Tek şubeli derslerin grubu <strong>0</strong> olarak ayarlanır.</li>
                            <li>Sistemde mevcut olanlar ve yeni eklenecekler tabloda renklerle ayrıştırılır.</li>
                            <li>İstenmeyen dersleri tablodan tek tıkla silebilirsiniz.</li>
                        </ul>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" id="btnSubmitUbsFile" class="btn btn-primary">
                        <i class="bi bi-search me-1"></i> Dosyayı Çözümle ve Listele
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

