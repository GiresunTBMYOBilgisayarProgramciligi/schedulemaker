<?php
/**
 * Bildirim tercihleri: hangi bildirimin hangi yolla geleceği ve bu cihazda telefon/tarayıcı bildirimlerinin açılması.
 *
 * @var array<string, array<string, bool>> $notification_preferences [tür => [kanal => açık mı]]
 */

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;

?>
<div class="row mb-3" id="notification-settings">
    <div class="col-12">
        <form class="card card-outline card-primary collapsed-card" id="notification-settings-form">
            <div class="card-header">
                <h3 class="card-title">Bildirim Tercihleri</h3>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-lte-toggle="card-collapse" aria-label="Bildirim Tercihleri: aç/kapat">
                        <i data-lte-icon="expand" class="bi bi-plus-lg"></i>
                        <i data-lte-icon="collapse" class="bi bi-dash-lg"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                    <div class="flex-grow-1">
                        <strong>Bu cihazdaki bildirimler:</strong> <span id="push-status" role="status">kontrol ediliyor…</span>
                        <div class="form-text mt-0">Site kapalıyken de telefonunuza veya bilgisayarınıza bildirim gelmesi için her cihazda ayrıca açın.</div>
                    </div>
                    <button type="button" class="btn btn-outline-primary d-none" id="push-toggle"></button>
                </div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Bildirim</th>
                                <?php foreach (NotificationChannel::cases() as $channel): ?>
                                    <th scope="col" class="text-center"><?= e($channel->label()) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (NotificationType::cases() as $type): ?>
                                <tr>
                                    <td>
                                        <?= e($type->label()) ?>
                                        <div class="form-text mt-0"><?= e($type->description()) ?></div>
                                    </td>
                                    <?php foreach (NotificationChannel::cases() as $channel): ?>
                                        <td class="text-center">
                                            <input class="form-check-input" type="checkbox"
                                                data-type="<?= $type->value ?>" data-channel="<?= $channel->value ?>"
                                                aria-label="<?= e($type->label() . ': ' . $channel->label()) ?>"
                                                <?= $notification_preferences[$type->value][$channel->value] ? 'checked' : '' ?>
                                                <?= $type->isRequired($channel) ? 'disabled' : '' ?>>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer text-end">
                <button type="submit" class="btn btn-primary">Kaydet</button>
            </div>
        </form>
    </div>
</div>
