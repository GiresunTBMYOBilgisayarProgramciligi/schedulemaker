<?php
/**
 * @var Lesson $lesson
 * @var string $page_title
 * @var string $scheduleHTML
 * @var array $combineLessonList
 * @var array $examCombineLessonList
 * @var array<int, array<string, string>> $examCandidateParents [dersId => [examType => bağlı olduğu ders]]
 * @var array $examCombinations ['parents' => [id => ['lesson', 'examTypes']], 'children' => [...]]
 * @var bool $canCombine Kullanıcı bu dersin birleştirmelerini yönetebilir mi (bkz. LessonPolicy::combine)
 * @var string $combineSemester Sayfadaki bağlantıların ve birleştirme işlemlerinin dönemi
 * @var string $combineAcademicYear Sayfadaki bağlantıların ve birleştirme işlemlerinin akademik yılı
 */

use App\Enums\ExamType;
use App\Models\Lesson;
use App\Core\Gate;

/**
 * Bağlantı rozetleri: ders bağlantısı tek rozet, sınav bağlantıları sınav türü başına ayrı rozet.
 * Sınav birleştirmesi sınav türüne özel olduğundan her rozet yalnızca o türün bağlantısını kaldırır.
 */
$lessonLinkBadge = fn() => [
    'label' => 'Ders', 'class' => 'text-bg-primary', 'action' => '/ajax/deleteParentLesson',
    'title' => 'Ders bağlantısını kaldır', 'exam_type' => null,
];
$examLinkBadge = fn(ExamType $examType) => [
    'label' => $examType->label(), 'class' => $examType->badgeClass(), 'action' => '/ajax/deleteExamParentLesson',
    'title' => $examType->label() . ' sınav bağlantısını kaldır', 'exam_type' => $examType->value,
];

?>
<!--begin::App Main-->
<main class="app-main">
    <!--begin::App Content Header-->
    <div class="app-content-header">
        <!--begin::Container-->
        <div class="container-fluid">
            <!--begin::Row-->
            <div class="row">
                <div class="col-sm-6">
                    <h3 class="mb-0"><?= e($page_title) ?></h3>
                </div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-end">
                        <li class="breadcrumb-item"><a href="/admin">Ana Sayfa</a></li>
                        <li class="breadcrumb-item">Ders İşlemleri</li>
                        <li class="breadcrumb-item active">Ders</li>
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
                <div class="col-md-9 col-sm-12">
                    <!-- Ders Bilgileri -->
                    <div class="card card-outline card-primary">
                        <div class="card-header">
                            <h3 class="card-title">Ders Bilgileri</h3>
                            <div class="card-tools">
                                <button type="button" class="btn btn-tool" data-lte-toggle="card-collapse">
                                    <i data-lte-icon="expand" class="bi bi-plus-lg"></i>
                                    <i data-lte-icon="collapse" class="bi bi-dash-lg"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body">
                            <dl class="row">
                                <dt class="col-sm-2">Ders Kodu - Grup No</dt>
                                <dd class="col-sm-4"><?= e($lesson->code) ?> - <?= (int)$lesson->group_no ?></dd>
                                <dt class="col-sm-2">Ders Adı</dt>
                                <dd class="col-sm-4"><?= e($lesson->name) ?></dd>
                                <dt class="col-sm-2">Ders Türü</dt>
                                <dd class="col-sm-4"><?= e($lesson->getTypeName()) ?></dd>
                                <dt class="col-sm-2">Saat</dt>
                                <dd class="col-sm-4"><?= (int)$lesson->hours ?></dd>
                                <dt class="col-sm-2">Yarıyılı</dt>
                                <dd class="col-sm-4"><?= (int)$lesson->semester_no . ". Yarıyıl" ?></dd>
                                <dt class="col-sm-2">Bölüm</dt>
                                <dd class="col-sm-4">
                                    <a href="/admin/department/<?= (int)$lesson->department_id ?>">
                                        <?= e($lesson->department->name ?? '') ?>
                                    </a>
                                </dd>
                                <dt class="col-sm-2">Program</dt>
                                <dd class="col-sm-4">
                                    <a href="/admin/program/<?= (int)$lesson->program_id ?>">
                                        <?= e($lesson->program->name ?? '') ?>
                                    </a>
                                </dd>
                                <dt class="col-sm-2">Bina</dt>
                                <dd class="col-sm-4"><?= e($lesson->building?->name ?? 'Belirtilmemiş') ?></dd>
                                <dt class="col-sm-2">Derslik Türü</dt>
                                <dd class="col-sm-4"><?= e($lesson->getClassroomTypeName()) ?></dd>
                                <dt class="col-sm-2">Dersin Hocası (Aktif)</dt>
                                <dd class="col-sm-4"><?= e($lesson->lecturer?->getFullName() ?? 'Atanmamış') ?></dd>
                                <dt class="col-sm-2">Dönemlik Görevlendirmeler</dt>
                                <dd class="col-sm-4">
                                    <?php if (!empty($lesson->assignments)): ?>
                                        <ul class="list-unstyled mb-0">
                                            <?php foreach ($lesson->assignments as $asgn): ?>
                                                <li class="mb-1">
                                                    <span class="badge text-bg-secondary me-1"><?= htmlspecialchars($asgn->academic_year) ?> <?= htmlspecialchars($asgn->semester) ?></span>
                                                    <?= htmlspecialchars($asgn->lecturer?->getFullName() ?? 'Bilinmeyen Hoca') ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php else: ?>
                                        <span class="text-muted">Görevlendirme kaydı yok</span>
                                    <?php endif; ?>
                                </dd>
                                <dt class="col-sm-2">Mevcut / Kontenjan</dt>
                                <dd class="col-sm-4"><?= $lesson->size ?></dd>

                                <?php
                                // ── Bağlı Olduğu Ders (ders bağlantısı + sınav türü bazında sınav bağlantıları) ──
                                // Bağlantı kaldırılırken her zaman alt dersin (child) id'si gönderilir.
                                // Bağı kaldırma yetkisi ($canCombine, controller'dan): bağın iki tarafından biri kapsamda olmalı; görüntülenen ders bir taraftır
                                $parentLinks = [];
                                if ($lesson->parentLesson) {
                                    $parentLinks[$lesson->parentLesson->id] = [
                                        'lesson' => $lesson->parentLesson,
                                        'childId' => $lesson->id,
                                        'badges' => [$lessonLinkBadge()],
                                    ];
                                }
                                // Gruplu derslerde sınav bağlantısı ilk grupta tutulur; kaldırma ilk grubun id'si ile yapılır
                                $examLinkOwnerId = (int) ($examCombinations['lessonId'] ?? $lesson->id);
                                foreach ($examCombinations['parents'] ?? [] as $parentId => $link) {
                                    if (isset($parentLinks[$parentId]) && $examLinkOwnerId !== (int) $lesson->id) {
                                        // Ders bağı bu grupta, sınav bağı ilk grupta: farklı id ile kaldırıldıkları için ayrı satır
                                        $parentId .= '-exam';
                                    }
                                    $parentLinks[$parentId] ??= ['lesson' => $link['lesson'], 'childId' => $examLinkOwnerId, 'badges' => []];
                                    foreach ($link['examTypes'] as $examType) {
                                        $parentLinks[$parentId]['badges'][] = $examLinkBadge($examType);
                                    }
                                }

                                // ── Bağlı Dersler (ders bağlantısı + sınav türü bazında sınav bağlantıları) ──
                                $childLinks = [];
                                foreach ($lesson->childLessons ?? [] as $child) {
                                    $childLinks[$child->id] = ['lesson' => $child, 'childId' => $child->id, 'badges' => [$lessonLinkBadge()]];
                                }
                                foreach ($examCombinations['children'] ?? [] as $childId => $link) {
                                    $childLinks[$childId] ??= ['lesson' => $link['lesson'], 'childId' => $childId, 'badges' => []];
                                    foreach ($link['examTypes'] as $examType) {
                                        $childLinks[$childId]['badges'][] = $examLinkBadge($examType);
                                    }
                                }

                                foreach (['Bağlı Olduğu Ders' => $parentLinks, 'Bağlı Dersler' => $childLinks] as $linkTitle => $links):
                                    if (empty($links)) continue;
                                    // Çok bağlantılı (ör. ders + vize + final) dersler üstte; eşitlikte ders adına göre
                                    // (intl yok) Türkçe alfabe sırası: özel harfler kendi temel harflerinin hemen arkasına
                                    $trSortKey = fn(string $name) => strtr(
                                        mb_strtolower(strtr($name, ['I' => 'ı', 'İ' => 'i'])),
                                        ['ç' => 'c{', 'ğ' => 'g{', 'ı' => 'h{', 'ö' => 'o{', 'ş' => 's{', 'ü' => 'u{']
                                    );
                                    foreach ($links as &$link) {
                                        $link['sortKey'] = $trSortKey($link['lesson']->getFullName(addCode: true, addProgram: true));
                                    }
                                    unset($link);
                                    uasort($links, fn($a, $b) => count($b['badges']) <=> count($a['badges'])
                                        ?: strcmp($a['sortKey'], $b['sortKey']));
                                ?>
                                    <dt class="col-sm-2"><?= $linkTitle ?></dt>
                                    <dd class="col-sm-4 p-0">
                                        <ul class="list-group list-group-flush">
                                            <?php foreach ($links as $link): ?>
                                                <li class="list-group-item d-flex align-items-center gap-2 flex-wrap">
                                                    <a href="/admin/lesson/<?= $link['lesson']->id ?>"
                                                        class="link-dark link-underline-opacity-0">
                                                        <?= $link['lesson']->getFullName(addCode: true, addProgram: true) ?>
                                                    </a>
                                                    <?php foreach ($link['badges'] as $badge): ?>
                                                        <?php if (!$canCombine): ?>
                                                            <span class="badge <?= $badge['class'] ?>"><?= e($badge['label']) ?></span>
                                                            <?php continue; ?>
                                                        <?php endif; ?>
                                                        <form action="<?= $badge['action'] ?>" method="post"
                                                            class="d-inline ajaxDeleteParentLesson" title="<?= e($badge['title']) ?>">
                                                            <input type="hidden" name="id" value="<?= $link['childId'] ?>">
                                                            <input type="hidden" name="semester" value="<?= e($combineSemester) ?>">
                                                            <input type="hidden" name="academic_year" value="<?= e($combineAcademicYear) ?>">
                                                            <?php if ($badge['exam_type']): ?>
                                                                <input type="hidden" name="exam_type" value="<?= $badge['exam_type'] ?>">
                                                            <?php endif; ?>
                                                            <button type="submit"
                                                                class="badge <?= $badge['class'] ?> border-0"
                                                                style="cursor:pointer;">
                                                                <?= e($badge['label']) ?>
                                                                <i class="bi bi-x-circle"></i>
                                                            </button>
                                                        </form>
                                                    <?php endforeach; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </dd>
                                <?php endforeach; ?>
                            </dl>
                        </div>
                        <div class="card-footer text-end">
                            <?php if ($canCombine): ?>
                                <button type="button" class="btn btn-primary" data-bs-toggle="modal"
                                    data-bs-target="#CombineLessonModal">Ders Birleştir
                                </button>
                                <button type="button" class="btn btn-info" data-bs-toggle="modal"
                                    data-bs-target="#CombineExamLessonModal">Sınav Birleştir
                                </button>
                            <?php endif; ?>
                            <?php if (Gate::check("update", $lesson)): ?>
                                <a href="/admin/editlesson/<?= $lesson->id ?>" class="btn btn-primary">Dersi Düzenle</a>
                            <?php endif; ?>
                            <?php if (Gate::check("delete", $lesson)): ?>
                                <form action="/ajax/deletelesson/<?= $lesson->id ?>" class="ajaxFormDelete d-inline"
                                    method="post">
                                    <input type="hidden" name="id" value="<?= $lesson->id ?>">
                                    <input type="submit" class="btn btn-danger" value="Sil">
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-12">
                    <?php $user = $lesson->lecturer; ?>
                    <?php if ($user): ?>
                    <!-- Profile Image -->
                    <div class="card card-primary card-outline">
                        <div class="card-body box-profile">
                            <div class="text-center">
                                <img class="img-fluid rounded-circle border border-3 p-1 mx-auto d-block" style="width: 100px;"
                                    src="<?= $user->getGravatarURL(150) ?>" alt="User profile picture">
                            </div>

                            <h3 class="profile-username text-center"><?= $user->getFullName() ?></h3>

                            <p class="text-muted text-center"><?= $user->title ?></p>

                            <ul class="list-group list-group-flush mb-3">
                                <li class="list-group-item d-flex justify-content-between align-items-start">
                                    <div class="ms-3 me-auto">
                                        <b>Ders</b>
                                    </div>
                                    <span class="badge text-bg-primary "><?= count($user->lessons ?? []) ?></span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-start">
                                    <div class="ms-3 me-auto">
                                        <b>Öğrenci sayısı</b>
                                    </div>
                                    <span
                                        class="badge text-bg-primary "><?= array_reduce($user->lessons ?? [], fn($sum, $l) => $sum + ($l->size ?? 0), 0) ?></span>
                                </li>
                                <li class="list-group-item d-flex justify-content-between align-items-start">
                                    <div class="ms-3 me-auto">
                                        <b>Ders Saati</b>
                                    </div>
                                    <span
                                        class="badge text-bg-primary "><?= array_reduce($user->lessons ?? [], fn($sum, $l) => $sum + ($l->hours ?? 0), 0) ?></span>
                                </li>
                            </ul>
                        </div>
                        <!-- /.card-body -->
                        <div class="card-footer text-end">
                            <a href="/admin/profile/<?= $user->id ?>" class="btn btn-primary">Profile git</a>
                        </div>
                    </div>
                    <!-- /.card -->
                    <?php else: ?>
                    <div class="card card-secondary card-outline">
                        <div class="card-body box-profile text-center">
                            <i class="bi bi-person-x display-4 text-muted"></i>
                            <h5 class="mt-2 text-muted">Hoca Atanmamış</h5>
                            <p class="small text-muted mb-0">Bu ders için aktif dönemde görevlendirilmiş akademisyen bulunmamaktadır.</p>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

            </div>
            <!--end::Row-->
            <!--begin::Row-->
            <div class="row mb-3">
                <div class="col-12">
                    <div class="card card-primary card-outline card-tabs">
                        <div class="card-header p-0 border-bottom-0">
                            <ul class="nav nav-tabs" id="lessonTabs" role="tablist">
                                <li class="nav-item">
                                    <a class="nav-link active" id="schedule-tab" data-bs-toggle="pill" href="#schedule"
                                        role="tab" aria-controls="schedule" aria-selected="true">Ders Programı</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" id="exams-tab" data-bs-toggle="pill" href="#exams" role="tab"
                                        aria-controls="exams" aria-selected="false">Sınav Programı</a>
                                </li>
                            </ul>
                        </div>
                        <div class="card-body">
                            <div class="tab-content" id="lessonTabsContent">
                                <div class="tab-pane fade show active" id="schedule" role="tabpanel"
                                    aria-labelledby="schedule-tab">
                                    <?= $scheduleHTML ?>
                                </div>
                                <div class="tab-pane fade" id="exams" role="tabpanel" aria-labelledby="exams-tab">
                                    <!-- Nested Tabs for Exams -->
                                    <ul class="nav nav-tabs mb-3" id="examTabs" role="tablist">
                                        <li class="nav-item">
                                            <a class="nav-link active" id="midterm-tab" data-bs-toggle="tab"
                                                href="#midterm" role="tab">Ara Sınav</a>
                                        </li>
                                        <li class="nav-item">
                                            <a class="nav-link" id="final-tab" data-bs-toggle="tab" href="#final"
                                                role="tab">Final</a>
                                        </li>
                                        <li class="nav-item">
                                            <a class="nav-link" id="makeup-tab" data-bs-toggle="tab" href="#makeup"
                                                role="tab">Bütünleme</a>
                                        </li>
                                    </ul>
                                    <div class="tab-content" id="examTabsContent">
                                        <div class="tab-pane fade show active" id="midterm" role="tabpanel">
                                            <?= $midtermScheduleHTML ?>
                                        </div>
                                        <div class="tab-pane fade" id="final" role="tabpanel">
                                            <?= $finalScheduleHTML ?>
                                        </div>
                                        <div class="tab-pane fade" id="makeup" role="tabpanel">
                                            <?= $makeupScheduleHTML ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- /.card -->
                    </div>
                </div>
            </div>
        </div>
        <!--end::Container-->
    </div>
    <!--end::App Content-->
</main>
<!--end::App Main-->

<?php if ($canCombine): ?>
<div class="modal" tabindex="-1" id="CombineLessonModal">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="/ajax/combineLesson" name="CombineLesson" id="CombineLesson" method="post"
                title="Dersler birleştiriliyor">
                <input type="hidden" name="semester" value="<?= e($combineSemester) ?>">
                <input type="hidden" name="academic_year" value="<?= e($combineAcademicYear) ?>">
                <div class="modal-body">
                    <div class="accordion " id="accordionCombineLesson">
                        <div class="accordion-item">
                            <h2 class="accordion-header" id="headingOne">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#collapseOne" aria-expanded="false" aria-controls="collapseOne">
                                    Bu Dersi Başka Derse Bağla
                                </button>
                            </h2>
                            <div id="collapseOne" class="accordion-collapse collapse" aria-labelledby="headingOne"
                                data-bs-parent="#accordionCombineLesson">
                                <div class="accordion-body">
                                    <p>
                                        Bu dersi başka bir derse bağladığınızda bu dersi programda düzenleyemezsiniz.Bu
                                        ders bağlandığı ders hangi gün ve saate eklenirse o saate otomatik olarak
                                        eklenir
                                    </p>
                                    <label for="parent_lesson_id" class="form-label">Birleştirilecek Ders</label>
                                    <select class="form-select" name="parent_lesson_id" id="parent_lesson_id">
                                        <option value="0">Ders Seçiniz</option>
                                        <?php
                                        $programName = "";
                                        /** @var Lesson $combineLesson */
                                        foreach ($combineLessonList as $combineLesson):
                                            if ($programName != ($combineLesson->program->name ?? '')) {
                                                $programName = $combineLesson->program->name ?? '';
                                                echo '<option disabled>' . $programName . '</option>';
                                            }
                                            ?>
                                            <option value="<?= $combineLesson->id ?>"><?= $combineLesson->getFullName(addCode: true) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                </div>
                            </div>
                        </div>
                        <div class="accordion-item">
                            <h2 class="accordion-header" id="headingTwo">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#collapseTwo" aria-expanded="false" aria-controls="collapseTwo">
                                    Bu Derse Başka Ders Bağla
                                </button>
                            </h2>
                            <div id="collapseTwo" class="accordion-collapse collapse" aria-labelledby="headingTwo"
                                data-bs-parent="#accordionCombineLesson">
                                <div class="accordion-body">
                                    <p>
                                        Bu derse bağlanan dersler programda düzenlenemezler. Bağlı ders bağlandığı ders
                                        hangi gün ve saate eklenirse o saate otomatik olarak eklenir
                                    </p>
                                    <input type="hidden" name="lesson_id" id="parent_lesson_id"
                                        value="<?= $lesson->id ?>">
                                    <label for="child_lesson_id" class="form-label">Birleştirilecek Ders</label>
                                    <select class="form-select" name="child_lesson_id" id="child_lesson_id">
                                        <option value="0">Ders Seçiniz</option>
                                        <?php
                                        $programName = "";
                                        /** @var Lesson $combineLesson */
                                        foreach ($combineLessonList as $combineLesson):
                                            if ($programName != ($combineLesson->program->name ?? '')) {
                                                $programName = $combineLesson->program->name ?? '';
                                                echo '<option disabled>' . $programName . '</option>';
                                            }
                                            ?>
                                            <option value="<?= $combineLesson->id ?>"><?= $combineLesson->getFullName(addCode: true) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" id="modalCancel" data-bs-dismiss="modal">Kapat
                    </button>
                    <button type="submit" class="btn btn-primary" id="modalConfirm">Birleştir</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Saat Farkı Seçim Modalı -->
<div class="modal" tabindex="-1" id="CombineLessonConfirmModal">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Ders Saati Seçimi</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning" id="hoursDiffAlert"></div>
                <p class="mb-2 fw-semibold">Aşağıdaki dersi hangi saaten <strong>kaldırılacak?</strong></p>
                <p class="text-muted small">Bağlanacak ders için program oluşturulurken seçtiğiniz saatler <strong>kopyalanmaz</strong>.</p>
                <div id="itemSelectionList" class="list-group mt-3"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">İptal</button>
                <button type="button" class="btn btn-primary" id="confirmCombineBtn" disabled>Birleştir</button>
            </div>
        </div>
    </div>
</div>

<!-- Sınav Birleştirme Modalı -->
<div class="modal" tabindex="-1" id="CombineExamLessonModal">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="/ajax/combineExamLesson" name="CombineExamLesson" id="CombineExamLesson" method="post"
                title="Sınav birleştiriliyor">
                <input type="hidden" name="semester" value="<?= e($combineSemester) ?>">
                <input type="hidden" name="academic_year" value="<?= e($combineAcademicYear) ?>">
                <div class="modal-header">
                    <h5 class="modal-title">Sınav Birleştir</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="combine_exam_type" class="form-label">Sınav Türü</label>
                        <select class="form-select" name="exam_type" id="combine_exam_type" required>
                            <?php foreach (ExamType::cases() as $examType): ?>
                                <option value="<?= $examType->value ?>" data-badge-class="<?= $examType->badgeClass() ?>" <?= ($currentExamType ?? null) === $examType ? 'selected' : '' ?>><?= $examType->label() ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">
                            Birleştirme yalnızca seçilen sınav türü için yapılır. Örneğin ara sınavda birleştirilen dersler
                            final sınavında ayrı kalır; diğer sınav türlerinin programı etkilenmez.
                        </div>
                        <div class="form-check mt-2 d-none" id="also_makeup_wrapper">
                            <input class="form-check-input" type="checkbox" name="also_makeup" value="1" id="also_makeup" checked>
                            <label class="form-check-label" for="also_makeup">Bütünlemede de birleştir</label>
                        </div>
                        <div class="form-text">
                            Birleştirmeden sonra üst dersin sınavı geçerli olur; bağlanan dersin varsa kendi sınavı programdan kaldırılır.
                        </div>
                    </div>
                    <div class="accordion" id="accordionCombineExamLesson">
                        <div class="accordion-item">
                            <h2 class="accordion-header" id="headingExamOne">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#collapseExamOne" aria-expanded="false" aria-controls="collapseExamOne">
                                    Bu Dersi Başka Derse Bağla
                                </button>
                            </h2>
                            <div id="collapseExamOne" class="accordion-collapse collapse" aria-labelledby="headingExamOne"
                                data-bs-parent="#accordionCombineExamLesson">
                                <div class="accordion-body">
                                    <p>
                                        Bu dersi başka bir derse bağladığınızda bu dersin seçilen sınav türündeki programını düzenleyemezsiniz. Bu ders o sınav programında bağlandığı ders ile aynı saate otomatik olarak eklenir.
                                    </p>
                                    <label for="exam_parent_lesson_select" class="form-label">Birleştirilecek Ders</label>
                                    <select class="tom-select" name="parent_lesson_id" id="exam_parent_lesson_select"
                                        placeholder="Ders ara...">
                                        <option value="0">Ders Seçiniz</option>
                                        <?php
                                        $programName = "";
                                        /** @var Lesson $examCombineLesson */
                                        foreach ($examCombineLessonList as $examCombineLesson):
                                            // Sınav türüne göre zaten bağlı olan dersler birleştirme sırasında kontrol edilir
                                            // Kendisini atla
                                            if ($examCombineLesson->id === $lesson->id) continue;
                                            if ($programName != ($examCombineLesson->program->name ?? '')) {
                                                $programName = $examCombineLesson->program->name ?? '';
                                                echo '<option disabled>' . $programName . '</option>';
                                            }
                                            ?>
                                            <option value="<?= $examCombineLesson->id ?>" data-exam-parents="<?= e(json_encode($examCandidateParents[(int) $examCombineLesson->id] ?? new stdClass(), JSON_UNESCAPED_UNICODE)) ?>"><?= $examCombineLesson->getFullName(addCode: true, addSize: true,addProgram: true) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="accordion-item">
                            <h2 class="accordion-header" id="headingExamTwo">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#collapseExamTwo" aria-expanded="false" aria-controls="collapseExamTwo">
                                    Bu Derse Başka Ders Bağla
                                </button>
                            </h2>
                            <div id="collapseExamTwo" class="accordion-collapse collapse" aria-labelledby="headingExamTwo"
                                data-bs-parent="#accordionCombineExamLesson">
                                <div class="accordion-body">
                                    <p>
                                        Bu derse bağlanan derslerin seçilen sınav türündeki programı düzenlenemez. Bağlı dersler o sınav programında bu ders ile aynı saate otomatik olarak eklenir.
                                    </p>
                                    <input type="hidden" name="lesson_id" value="<?= $lesson->id ?>">
                                    <label for="exam_child_lesson_select2" class="form-label">Birleştirilecek Ders</label>
                                    <select class="tom-select" name="child_lesson_id" id="exam_child_lesson_select2"
                                        placeholder="Ders ara...">
                                        <option value="0">Ders Seçiniz</option>
                                        <?php
                                        $programName = "";
                                        foreach ($examCombineLessonList as $examCombineLesson):
                                            if ($examCombineLesson->id === $lesson->id) continue;
                                            if ($programName != ($examCombineLesson->program->name ?? '')) {
                                                $programName = $examCombineLesson->program->name ?? '';
                                                echo '<option disabled>' . $programName . '</option>';
                                            }
                                            ?>
                                            <option value="<?= $examCombineLesson->id ?>" data-exam-parents="<?= e(json_encode($examCandidateParents[(int) $examCombineLesson->id] ?? new stdClass(), JSON_UNESCAPED_UNICODE)) ?>"><?= $examCombineLesson->getFullName(addCode: true, addSize: true,addProgram: true) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Kapat</button>
                    <button type="submit" class="btn btn-info">Birleştir</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>
