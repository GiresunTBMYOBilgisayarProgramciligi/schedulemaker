<?php
/**
 * @var Program $program
 * @var string $page_title
 * @var array $programs
 */
use App\Core\Gate;
use App\Models\Program;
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
                        <li class="breadcrumb-item">Program İşlemleri</li>
                        <li class="breadcrumb-item active">Liste</li>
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
                        <div class="card-header">
                            <h3 class="card-title">Programlar</h3>
                            <div class="card-tools">
                                <?php if (Gate::check("create", Program::class)): ?>
                                <a href="/admin/addprogram" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-plus-lg"></i> Yeni Program Ekle
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <!--begin::Bulk Actions Toolbar-->
                            <div id="bulkActionsToolbar" class="alert alert-info d-flex align-items-center justify-content-between mb-3 d-none">
                                <div>
                                    <i class="bi bi-check-square me-2"></i>
                                    <span><strong><span id="bulkSelectedCount">0</span></strong> kayıt seçildi</span>
                                </div>
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-warning" id="bulkEditBtn">
                                        <i class="bi bi-pencil me-1"></i> Toplu Düzenle
                                    </button>
                                    <button type="button" class="btn btn-danger" id="bulkDeleteBtn">
                                        <i class="bi bi-trash me-1"></i> Toplu Sil
                                    </button>
                                </div>
                            </div>
                            <!--end::Bulk Actions Toolbar-->
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped dataTable">
                                    <thead>
                                    <tr>
                                        <th scope="col" class="no-sort no-export text-center" style="width: 40px;">
                                            <input type="checkbox" class="form-check-input" id="bulkSelectAll">
                                        </th>
                                        <th scope="col">İd</th>
                                        <th scope="col">Adı</th>
                                        <th scope="col" class="filterable">Bölüm</th>
                                        <th scope="col">Aktif</th>
                                        <th scope="col" class="text-center no-export">İşlemler</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($programs as $program): ?>
                                        <tr>
                                            <td class="text-center no-export">
                                                <input type="checkbox" class="form-check-input bulk-select-row" data-id="<?= (int)$program->id ?>">
                                            </td>
                                            <td><?= (int)$program->id ?></td>
                                            <td><a href="/admin/program/<?= (int)$program->id ?>" class="text-dark" title="Görüntüle"><?= e($program->name) ?></a></td>
                                            <td><?= e($program->department?->name ?? '') ?></td>
                                            <td>
                                                <div class="form-check form-switch ">
                                                    <input name="active" class="form-check-input" type="checkbox"
                                                           id="flexSwitchCheckChecked"
                                                            <?= $program->active ? "checked" : "" ?> disabled>
                                                </div>
                                            </td>
                                            <td class="text-center">
                                                <?php if (Gate::check("update", $program)): ?>
                                                <a href="/admin/editprogram/<?= $program->id ?>" class="btn btn-sm btn-outline-warning" title="Düzenle">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                                <?php endif; ?>
                                                <?php if (Gate::check("delete", $program)): ?>
                                                <form action="/ajax/deleteprogram/<?= $program->id ?>"
                                                      class="ajaxFormDelete d-inline"
                                                      id="deleteProgram-<?= $program->id ?>"
                                                      method="post"
                                                      data-confirm-message="Programı sildiğinizde bu programa ait tüm dersler de silinecektir. Devam etmek istiyor musunuz?">
                                                    <input type="hidden" name="id" value="<?= $program->id ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?></tbody>
                                </table>
                            </div>
                        </div>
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
<script>
document.addEventListener('DOMContentLoaded', function() {
    BulkActions.init({
        entity: 'program',
        deleteUrl: '/ajax/bulkDeletePrograms',
        updateUrl: '/ajax/bulkUpdatePrograms',
        deleteConfirmMessage: 'Seçili programları silmek istediğinize emin misiniz? Bu işlem geri alınamaz.',
        deleteOptions: [{
            name: 'with_lessons',
            label: 'Bağlı dersleri de sil',
            help: 'İşaretlenmezse dersi olan programlar silinmez. İşaretlenirse programın dersleri ve bu derslerin tüm dönemlerdeki ders/sınav programı kayıtları da kalıcı olarak silinir.'
        }],
        editableFields: [
            { name: 'active', label: 'Aktiflik Durumu', type: 'switch' },
            { name: 'department_id', label: 'Bölüm', type: 'select', options: <?= json_encode($deptOptions ?? []) ?> }
        ]
    });
});
</script>