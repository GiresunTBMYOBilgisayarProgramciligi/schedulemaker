<?php
/**
 * @var string $page_title
 * @var array $settings
 */

use function App\Helpers\e;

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
                        <li class="breadcrumb-item">Ayarlar</li>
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
                    <form id="addUserForm" action="/ajax/saveSettings" method="post" class="ajaxForm updateForm" title="Ayarları Düzenle">
                        <div class="row g-3">
                            <!-- Left rail -->
                            <div class="col-md-3">
                                <div class="list-group list-group-flush nav nav-pills flex-column" id="settings-nav" role="tablist">
                                    <a href="#general" class="list-group-item list-group-item-action active" data-bs-toggle="pill" role="tab" aria-selected="true">
                                        <i class="bi bi-gear me-2" aria-hidden="true"></i>Genel Ayarlar
                                    </a>
                                    <a href="#lesson" class="list-group-item list-group-item-action" data-bs-toggle="pill" role="tab">
                                        <i class="bi bi-journal-text me-2" aria-hidden="true"></i>Ders Ayarları
                                    </a>
                                    <a href="#exam" class="list-group-item list-group-item-action" data-bs-toggle="pill" role="tab">
                                        <i class="bi bi-pencil-square me-2" aria-hidden="true"></i>Sınav Ayarları
                                    </a>
                                    <a href="#mail" class="list-group-item list-group-item-action" data-bs-toggle="pill" role="tab">
                                        <i class="bi bi-envelope me-2" aria-hidden="true"></i>Mail Ayarları
                                    </a>
                                    <a href="#log" class="list-group-item list-group-item-action" data-bs-toggle="pill" role="tab">
                                        <i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i>Log Ayarları
                                    </a>
                                </div>
                            </div>

                            <!-- Tab content -->
                            <div class="col-md-9">
                                <div class="tab-content">
                                    <!-- General Settings Tab -->
                                    <div class="tab-pane fade show active" id="general" role="tabpanel">
                                        <div class="card">
                                            <div class="card-header">
                                                <h3 class="card-title">Genel Ayarlar</h3>
                                            </div>
                                            <div class="card-body">
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[general][academic_year][value]">Dönem</label>
                                                        <input type="hidden" name="settings[general][academic_year][type]"
                                                            id="settings[general][academic_year][type]" value="string">
                                                        <div class="input-group ">
                                                            <select class="form-select"
                                                                id="settings[general][academic_year][value]"
                                                                name="settings[general][academic_year][value]">
                                                                <?php for ($year = 2023; $year <= date('Y'); $year++): ?>
                                                                    <option value="<?= e($year . ' - ' . ($year + 1)) ?>"
                                                                        <?= ($settings['general']["academic_year"] ?? '') == $year . ' - ' . ($year + 1) ? 'selected' : '' ?>>
                                                                        <?= e($year . ' - ' . ($year + 1)) ?>
                                                                    </option>
                                                                <?php endfor; ?>
                                                            </select>
                                                            <span class="input-group-text"> - </span>
                                                            <input type="hidden" name="settings[general][semester][type]"
                                                                id="settings[general][semester][type]" value="string">
                                                            <select class="form-select" id="settings[general][semester][value]"
                                                                name="settings[general][semester][value]">
                                                                <option value="Güz" <?= $settings['general']["semester"] == 'Güz' ? 'selected' : '' ?>>Güz</option>
                                                                <option value="Bahar"
                                                                    <?= $settings['general']["semester"] == 'Bahar' ? 'selected' : '' ?>>Bahar</option>
                                                                <option value="Yaz" <?= $settings['general']["semester"] == 'Yaz' ? 'selected' : '' ?>>Yaz</option>
                                                            </select>
                                                        </div>
                                                    </div>
                                                    <?php if (\App\Core\Gate::allowsRole('admin')): ?>
                                                    <div class="col-md-6">
                                                        <?php $appUrlSaved = !empty($settings['general']['app_url']); ?>
                                                        <label class="col-form-label" for="settings[general][app_url][value]">Site Adresi</label>
                                                        <input type="hidden" name="settings[general][app_url][type]" value="string">
                                                        <input type="url" class="form-control" id="settings[general][app_url][value]"
                                                            name="settings[general][app_url][value]" placeholder="https://ornek.edu.tr"
                                                            value="<?= e(\App\Helpers\appUrl()) ?>">
                                                        <div class="form-text <?= $appUrlSaved ? '' : 'text-danger' ?>">
                                                            <?= $appUrlSaved
                                                                ? 'E-postalardaki bağlantılar bu adresle oluşturulur.'
                                                                : 'Henüz kaydedilmedi. Güvenlik için adresi doğrulayıp Kaydet düğmesine basın; e-postalardaki şifre bağlantıları bu adresle oluşturulur.' ?>
                                                        </div>
                                                    </div>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="text-end mt-3">
                                                    <button type="submit" class="btn btn-primary">Kaydet</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Lesson Settings Tab -->
                                    <div class="tab-pane fade" id="lesson" role="tabpanel">
                                        <div class="card">
                                            <div class="card-header">
                                                <h3 class="card-title">Ders Ayarları</h3>
                                            </div>
                                            <div class="card-body">
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[lesson][maxDayIndex][value]">Ders Programının Son
                                                            Günü</label>
                                                        <input type="hidden" name="settings[lesson][maxDayIndex][type]"
                                                            id="settings[lesson][maxDayIndex][type]" value="integer">
                                                        <select class="form-select" id="settings[lesson][maxDayIndex][value]"
                                                            name="settings[lesson][maxDayIndex][value]">
                                                            <?php $maxDay = isset($settings['lesson']["maxDayIndex"]) ? (int) $settings['lesson']["maxDayIndex"] : 4; ?>
                                                            <option value="0" <?= $maxDay == 0 ? 'selected' : '' ?>>Pazartesi</option>
                                                            <option value="1" <?= $maxDay == 1 ? 'selected' : '' ?>>Salı</option>
                                                            <option value="2" <?= $maxDay == 2 ? 'selected' : '' ?>>Çarşamba</option>
                                                            <option value="3" <?= $maxDay == 3 ? 'selected' : '' ?>>Perşembe</option>
                                                            <option value="4" <?= $maxDay == 4 ? 'selected' : '' ?>>Cuma</option>
                                                            <option value="5" <?= $maxDay == 5 ? 'selected' : '' ?>>Cumartesi</option>
                                                            <option value="6" <?= $maxDay == 6 ? 'selected' : '' ?>>Pazar</option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[lesson][lesson_start_date][value]">Derslerin başlangıç
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[lesson][lesson_start_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[lesson][lesson_start_date][value]"
                                                            name="settings[lesson][lesson_start_date][value]"
                                                            value="<?= e((string)($settings['lesson']['lesson_start_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[lesson][lesson_end_date][value]">Derslerin bitiş
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[lesson][lesson_end_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[lesson][lesson_end_date][value]"
                                                            name="settings[lesson][lesson_end_date][value]"
                                                            value="<?= e((string)($settings['lesson']['lesson_end_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[lesson][day_start][value]">Gün Başlangıç Saati</label>
                                                        <input type="hidden" name="settings[lesson][day_start][type]"
                                                            value="string">
                                                        <input type="time" class="form-control"
                                                            id="settings[lesson][day_start][value]"
                                                            name="settings[lesson][day_start][value]"
                                                            value="<?= e((string)($settings['lesson']['day_start'] ?? '08:00')) ?>">
                                                        <div class="form-text">Ders programı gün başlangıç saati. Varsayılan
                                                            08:00</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[lesson][day_end][value]">Gün
                                                            Bitiş Saati</label>
                                                        <input type="hidden" name="settings[lesson][day_end][type]"
                                                            value="string">
                                                        <input type="time" class="form-control"
                                                            id="settings[lesson][day_end][value]"
                                                            name="settings[lesson][day_end][value]"
                                                            value="<?= e((string)($settings['lesson']['day_end'] ?? '17:00')) ?>">
                                                        <div class="form-text">Ders programı gün bitiş saati. Varsayılan 17:00
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[lesson][duration][value]">Ders Süresi (Dakika)</label>
                                                        <input type="hidden" name="settings[lesson][duration][type]"
                                                            value="integer">
                                                        <input type="number" class="form-control"
                                                            id="settings[lesson][duration][value]"
                                                            name="settings[lesson][duration][value]"
                                                            value="<?= (int)($settings['lesson']['duration'] ?? 50) ?>">
                                                        <div class="form-text">Bir ders saatinin kaç dakika süreceğini belirler.
                                                            varsayılan 50</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[lesson][break][value]">Tenefüs Süresi (Dakika)</label>
                                                        <input type="hidden" name="settings[lesson][break][type]"
                                                            value="integer">
                                                        <input type="number" class="form-control"
                                                            id="settings[lesson][break][value]"
                                                            name="settings[lesson][break][value]"
                                                            value="<?= (int)($settings['lesson']['break'] ?? 10) ?>">
                                                        <div class="form-text">Dersler arası molanın kaç dakika süreceğini
                                                            belirler. Varsayılan 10</div>
                                                    </div>
                                                </div>
                                                <div class="text-end mt-3">
                                                    <button type="submit" class="btn btn-primary">Kaydet</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Exam Settings Tab -->
                                    <div class="tab-pane fade" id="exam" role="tabpanel">
                                        <div class="card">
                                            <div class="card-header">
                                                <h3 class="card-title">Sınav Ayarları</h3>
                                            </div>
                                            <div class="card-body">
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][midterm_start_date][value]">Vize başlangıç
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[exam][midterm_start_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[exam][midterm_start_date][value]"
                                                            name="settings[exam][midterm_start_date][value]"
                                                            value="<?= e((string)($settings['exam']['midterm_start_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][midterm_end_date][value]">Vize bitiş
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[exam][midterm_end_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[exam][midterm_end_date][value]"
                                                            name="settings[exam][midterm_end_date][value]"
                                                            value="<?= e((string)($settings['exam']['midterm_end_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][final_start_date][value]">Final başlangıç
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[exam][final_start_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[exam][final_start_date][value]"
                                                            name="settings[exam][final_start_date][value]"
                                                            value="<?= e((string)($settings['exam']['final_start_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][final_end_date][value]">Final bitiş
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[exam][final_end_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[exam][final_end_date][value]"
                                                            name="settings[exam][final_end_date][value]"
                                                            value="<?= e((string)($settings['exam']['final_end_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][makeup_start_date][value]">Bütünleme başlangıç
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[exam][makeup_start_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[exam][makeup_start_date][value]"
                                                            name="settings[exam][makeup_start_date][value]"
                                                            value="<?= e((string)($settings['exam']['makeup_start_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][makeup_end_date][value]">Bütünleme bitiş
                                                            tarihi</label>
                                                        <input type="hidden" name="settings[exam][makeup_end_date][type]"
                                                            value="string">
                                                        <input type="date" class="form-control"
                                                            id="settings[exam][makeup_end_date][value]"
                                                            name="settings[exam][makeup_end_date][value]"
                                                            value="<?= e((string)($settings['exam']['makeup_end_date'] ?? '')) ?>">
                                                        <div class="form-text">Gün/Ay/Yıl olarak seçiniz.</div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][maxDayIndex][value]">Sınav Programının Son
                                                            Günü</label>
                                                        <input type="hidden" name="settings[exam][maxDayIndex][type]"
                                                            id="settings[exam][maxDayIndex][type]" value="integer">
                                                        <select class="form-select" id="settings[exam][maxDayIndex][value]"
                                                            name="settings[exam][maxDayIndex][value]">
                                                            <?php $maxExam = isset($settings['exam']["maxDayIndex"]) ? (int) $settings['exam']["maxDayIndex"] : 5; ?>
                                                            <option value="0" <?= ($maxExam === 0) ? 'selected' : '' ?>>Pazartesi</option>
                                                            <option value="1" <?= ($maxExam === 1) ? 'selected' : '' ?>>Salı</option>
                                                            <option value="2" <?= ($maxExam === 2) ? 'selected' : '' ?>>Çarşamba</option>
                                                            <option value="3" <?= ($maxExam === 3) ? 'selected' : '' ?>>Perşembe</option>
                                                            <option value="4" <?= ($maxExam === 4) ? 'selected' : '' ?>>Cuma</option>
                                                            <option value="5" <?= ($maxExam === 5) ? 'selected' : '' ?>>Cumartesi</option>
                                                            <option value="6" <?= ($maxExam === 6) ? 'selected' : '' ?>>Pazar</option>
                                                        </select>
                                                        <div class="form-text">Sınav takviminde haftanın dahil edileceği son
                                                            günü belirler. Varsayılan: Cumartesi.</div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[exam][day_start][value]">Gün
                                                            Başlangıç Saati</label>
                                                        <input type="hidden" name="settings[exam][day_start][type]"
                                                            value="string">
                                                        <input type="time" class="form-control"
                                                            id="settings[exam][day_start][value]"
                                                            name="settings[exam][day_start][value]"
                                                            value="<?= e((string)($settings['exam']['day_start'] ?? '08:00')) ?>">
                                                        <div class="form-text">Sınav programı gün başlangıç saati. Varsayılan
                                                            08:00</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[exam][day_end][value]">Gün
                                                            Bitiş Saati</label>
                                                        <input type="hidden" name="settings[exam][day_end][type]"
                                                            value="string">
                                                        <input type="time" class="form-control"
                                                            id="settings[exam][day_end][value]"
                                                            name="settings[exam][day_end][value]"
                                                            value="<?= e((string)($settings['exam']['day_end'] ?? '17:00')) ?>">
                                                        <div class="form-text">Sınav programı gün bitiş saati. Varsayılan 17:00
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label"
                                                            for="settings[exam][duration][value]">Sınav Süresi (Dakika)</label>
                                                        <input type="hidden" name="settings[exam][duration][type]"
                                                            value="integer">
                                                        <input type="number" class="form-control"
                                                            id="settings[exam][duration][value]"
                                                            name="settings[exam][duration][value]"
                                                            value="<?= (int)($settings['exam']['duration'] ?? 30) ?>">
                                                        <div class="form-text">Bir sınavın kaç dakika süreceğini belirler (slot
                                                            aralığı). Varsayılan 30</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[exam][break][value]">Sınav
                                                            Arası (Dakika)</label>
                                                        <input type="hidden" name="settings[exam][break][type]" value="integer">
                                                        <input type="number" class="form-control"
                                                            id="settings[exam][break][value]"
                                                            name="settings[exam][break][value]"
                                                            value="<?= (int)($settings['exam']['break'] ?? 0) ?>">
                                                        <div class="form-text">Sınavlar arası molanın kaç dakika süreceğini
                                                            belirler. Varsayılan 0</div>
                                                    </div>
                                                </div>
                                                <div class="text-end mt-3">
                                                    <button type="submit" class="btn btn-primary">Kaydet</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Mail Settings Tab -->
                                    <?php $isTestMailMode = (@$settings['mail']['mail_driver'] !== 'smtp'); ?>
                                    <div class="tab-pane fade" id="mail" role="tabpanel">
                                        <div class="card">
                                            <div class="card-header">
                                                <h3 class="card-title">Mail Ayarları</h3>
                                                <div class="card-tools">
                                                    <a href="/admin/mailqueue" class="btn btn-primary btn-sm">
                                                        <i class="bi bi-envelope-paper me-1"></i> E-posta Kuyruğu & Crontab
                                                    </a>
                                                    <?php if ($isTestMailMode && \App\Core\Gate::allowsRole('admin')): ?>
                                                    <a href="/admin/maillog" target="_blank" class="btn btn-outline-primary btn-sm">
                                                        <i class="bi bi-file-earmark-text"></i> Simülasyon Logları
                                                    </a>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="card-body">
                                                <div class="row mb-3">
                                                    <div class="col-md-12">
                                                        <label class="col-form-label fw-bold" for="settings[mail][mail_driver][value]">Mail Gönderim Modu</label>
                                                        <input type="hidden" name="settings[mail][mail_driver][type]" value="string">
                                                        <select class="form-select border-primary" id="settings[mail][mail_driver][value]" name="settings[mail][mail_driver][value]">
                                                            <option value="log" <?= (@$settings['mail']['mail_driver'] !== 'smtp') ? 'selected' : '' ?>>
                                                                🧪 Simülasyon / Test Modu (E-postaları gönderme, simülasyon loguna kaydet)
                                                            </option>
                                                            <option value="smtp" <?= (@$settings['mail']['mail_driver'] === 'smtp') ? 'selected' : '' ?>>
                                                                🚀 Canlı Mod (Gerçek SMTP sunucusu ile kullanıcılara e-posta gönder)
                                                            </option>
                                                        </select>
                                                        <div class="form-text">
                                                            Test modunda kullanıcılar rahatsız edilmez; oluşturulan tüm e-postalar ve ekleri simülasyon loguna kaydedilir. Logu yalnızca yöneticiler görebilir.
                                                        </div>
                                                    </div>
                                                </div>
                                                <hr>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][smtp_host][value]">SMTP Host</label>
                                                        <input type="hidden" name="settings[mail][smtp_host][type]" value="string">
                                                        <input type="text" class="form-control" id="settings[mail][smtp_host][value]" name="settings[mail][smtp_host][value]" value="<?= e((string)($settings['mail']['smtp_host'] ?? 'localhost')) ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][smtp_port][value]">SMTP Port</label>
                                                        <input type="hidden" name="settings[mail][smtp_port][type]" value="integer">
                                                        <input type="number" class="form-control" id="settings[mail][smtp_port][value]" name="settings[mail][smtp_port][value]" value="<?= (int)($settings['mail']['smtp_port'] ?? 587) ?>">
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][smtp_user][value]">Kullanıcı Adı (Email)</label>
                                                        <input type="hidden" name="settings[mail][smtp_user][type]" value="string">
                                                        <input type="text" class="form-control" id="settings[mail][smtp_user][value]" name="settings[mail][smtp_user][value]" value="<?= e((string)($settings['mail']['smtp_user'] ?? '')) ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][smtp_pass][value]">Parola</label>
                                                        <input type="hidden" name="settings[mail][smtp_pass][type]" value="string">
                                                        <input type="password" class="form-control" id="settings[mail][smtp_pass][value]" name="settings[mail][smtp_pass][value]" value="<?= e((string)($settings['mail']['smtp_pass'] ?? '')) ?>">
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][smtp_secure][value]">Güvenlik Tipi</label>
                                                        <input type="hidden" name="settings[mail][smtp_secure][type]" value="string">
                                                        <select class="form-select" id="settings[mail][smtp_secure][value]" name="settings[mail][smtp_secure][value]">
                                                            <option value="tls" <?= (($settings['mail']['smtp_secure'] ?? '') == 'tls') ? 'selected' : '' ?>>TLS</option>
                                                            <option value="ssl" <?= (($settings['mail']['smtp_secure'] ?? '') == 'ssl') ? 'selected' : '' ?>>SSL</option>
                                                            <option value="" <?= (empty($settings['mail']['smtp_secure'])) ? 'selected' : '' ?>>Yok</option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][mail_from][value]">Gönderen Email</label>
                                                        <input type="hidden" name="settings[mail][mail_from][type]" value="string">
                                                        <input type="email" class="form-control" id="settings[mail][mail_from][value]" name="settings[mail][mail_from][value]" value="<?= e((string)($settings['mail']['mail_from'] ?? 'noreply@localhost')) ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][mail_from_name][value]">Gönderen Adı</label>
                                                        <input type="hidden" name="settings[mail][mail_from_name][type]" value="string">
                                                        <input type="text" class="form-control" id="settings[mail][mail_from_name][value]" name="settings[mail][mail_from_name][value]" value="<?= e((string)($settings['mail']['mail_from_name'] ?? 'Schedule Maker')) ?>">
                                                    </div>
                                                </div>
                                                <hr>
                                                <h6 class="fw-bold text-secondary mb-3"><i class="bi bi-clock-history me-1"></i>Kuyruk & Performans Ayarları</h6>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][mail_batch_size][value]">Tek Seferde Gönderilecek E-posta Sayısı (Batch Boyutu)</label>
                                                        <input type="hidden" name="settings[mail][mail_batch_size][type]" value="integer">
                                                        <input type="number" min="1" max="100" class="form-control" id="settings[mail][mail_batch_size][value]" name="settings[mail][mail_batch_size][value]" value="<?= (int)($settings['mail']['mail_batch_size'] ?? 10) ?>">
                                                        <div class="form-text">Cron veya manuel tetiklemede tek seferde sunucuyu yormadan gönderilecek maksimum mail sayısı. Varsayılan: 10</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[mail][mail_max_attempts][value]">Maksimum Yeniden Deneme Hakkı</label>
                                                        <input type="hidden" name="settings[mail][mail_max_attempts][type]" value="integer">
                                                        <input type="number" min="1" max="10" class="form-control" id="settings[mail][mail_max_attempts][value]" name="settings[mail][mail_max_attempts][value]" value="<?= (int)($settings['mail']['mail_max_attempts'] ?? 3) ?>">
                                                        <div class="form-text">Hata alan bir e-postanın kaç defa otomatik tekrar deneneceğini belirler. Varsayılan: 3</div>
                                                    </div>
                                                </div>
                                                <div class="text-end mt-3">
                                                    <button type="submit" class="btn btn-primary">Kaydet</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <!-- Log Settings Tab -->
                                    <div class="tab-pane fade" id="log" role="tabpanel">
                                        <div class="card">
                                            <div class="card-header">
                                                <h3 class="card-title">Log ve Hata Yönetimi Ayarları</h3>
                                            </div>
                                            <div class="card-body">
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[log][log_rotation_period][value]">Yeni Dosya Oluşturma Sıklığı (Rotasyon Periyodu)</label>
                                                        <input type="hidden" name="settings[log][log_rotation_period][type]" value="string">
                                                        <?php $currentPeriod = strtolower((string)($settings['log']['log_rotation_period'] ?? 'daily')); ?>
                                                        <select class="form-select" id="settings[log][log_rotation_period][value]" name="settings[log][log_rotation_period][value]">
                                                            <option value="daily" <?= $currentPeriod === 'daily' ? 'selected' : '' ?>>Günlük (Her gün yeni dosya: {kanal}-YYYY-MM-DD.log)</option>
                                                            <option value="weekly" <?= $currentPeriod === 'weekly' ? 'selected' : '' ?>>Haftalık (Her hafta yeni dosya: {kanal}-YYYY-Www.log)</option>
                                                            <option value="monthly" <?= $currentPeriod === 'monthly' ? 'selected' : '' ?>>Aylık (Her ay yeni dosya: {kanal}-YYYY-MM.log)</option>
                                                        </select>
                                                        <div class="form-text">Yeni bir log dosyasının hangi periyotla açılacağını belirler. Canlı ve yoğun sistemler için Günlük veya Haftalık önerilir.</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[log][log_retention_days][value]">Log Saklama Süresi (Kaç Günden Eski Olanlar Silinecek)</label>
                                                        <input type="hidden" name="settings[log][log_retention_days][type]" value="integer">
                                                        <input type="hidden" name="settings[log][log_max_files][type]" value="integer">
                                                        <?php $retentionDays = (int)($settings['log']['log_retention_days'] ?? ($settings['log']['log_max_files'] ?? 14)); ?>
                                                        <input type="number" min="1" max="365" class="form-control" id="settings[log][log_retention_days][value]" name="settings[log][log_retention_days][value]" value="<?= $retentionDays ?>">
                                                        <input type="hidden" name="settings[log][log_max_files][value]" value="<?= $retentionDays ?>">
                                                        <div class="form-text">Bu günden daha eski log dosyaları disk doluluğunu önlemek için otomatik olarak temizlenir. Varsayılan: 14 gün.</div>
                                                    </div>
                                                </div>
                                                <div class="row mb-3">
                                                    <div class="col-md-6">
                                                        <label class="col-form-label" for="settings[log][log_level][value]">Minimum Kayıt Seviyesi (Log Level)</label>
                                                        <input type="hidden" name="settings[log][log_level][type]" value="string">
                                                        <?php $currentLogLevel = strtoupper((string)($settings['log']['log_level'] ?? 'DEBUG')); ?>
                                                        <select class="form-select" id="settings[log][log_level][value]" name="settings[log][log_level][value]">
                                                            <option value="DEBUG" <?= $currentLogLevel === 'DEBUG' ? 'selected' : '' ?>>DEBUG (Hata Ayıklama - Tüm Detaylar)</option>
                                                            <option value="INFO" <?= $currentLogLevel === 'INFO' ? 'selected' : '' ?>>INFO (Genel Bilgilendirme)</option>
                                                            <option value="NOTICE" <?= $currentLogLevel === 'NOTICE' ? 'selected' : '' ?>>NOTICE (Önemli Bildirimler)</option>
                                                            <option value="WARNING" <?= $currentLogLevel === 'WARNING' ? 'selected' : '' ?>>WARNING (Uyarılar ve Potansiyel Sorunlar)</option>
                                                            <option value="ERROR" <?= $currentLogLevel === 'ERROR' ? 'selected' : '' ?>>ERROR (Çalışma Zamanı Hataları)</option>
                                                            <option value="CRITICAL" <?= $currentLogLevel === 'CRITICAL' ? 'selected' : '' ?>>CRITICAL (Kritik Sistem Sorunları)</option>
                                                            <option value="ALERT" <?= $currentLogLevel === 'ALERT' ? 'selected' : '' ?>>ALERT (Derhal Müdahale Gerektiren Durumlar)</option>
                                                            <option value="EMERGENCY" <?= $currentLogLevel === 'EMERGENCY' ? 'selected' : '' ?>>EMERGENCY (Sistem Kullanılamaz Durumda)</option>
                                                        </select>
                                                        <div class="form-text">Seçilen seviye ve üzerindeki log kayıtları dosyalara işlenir. Canlı ortamlar için INFO veya WARNING önerilir.</div>
                                                    </div>
                                                </div>
                                                <div class="text-end mt-3">
                                                    <button type="submit" class="btn btn-primary">Kaydet</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            <!--end::Row-->
        </div>
        <!--end::Container-->
    </div>
    <!--end::App Content-->
</main>
<!--end::App Main-->