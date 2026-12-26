<?php
/**
 * Kullanıcının bildirimleri
 *
 * @var string $page_title
 * @var array<int, array{id: int, title: string, body: string, url: string, read_at: ?string, created_at: string}> $notifications
 */

use App\Services\Notification\NotificationService;

$hasUnread = in_array(null, array_column($notifications, 'read_at'), true);
?>
<main class="app-main">
    <div class="app-content-header">
        <div class="container-fluid">
            <div class="row">
                <div class="col-sm-6"><h3 class="mb-0"><?= e($page_title) ?></h3></div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-end">
                        <li class="breadcrumb-item"><a href="/admin">Ana Sayfa</a></li>
                        <li class="breadcrumb-item active">Bildirimler</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>
    <div class="app-content">
        <div class="container-fluid">
            <div class="card card-outline card-primary">
                <div class="card-header d-flex align-items-center gap-2">
                    <a href="/admin/profile#notification-settings" class="btn btn-sm btn-outline-primary">Bildirim tercihleri</a>
                    <?php if ($hasUnread): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-notifications-read>Tümünü okundu işaretle</button>
                    <?php endif; ?>
                </div>
                <?php if ($notifications): ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($notifications as $notification): ?>
                            <a href="/admin/opennotification/<?= (int)$notification['id'] ?>" class="list-group-item list-group-item-action">
                                <span class="d-flex justify-content-between gap-3">
                                    <span class="<?= $notification['read_at'] ? '' : 'fw-bold' ?>" data-notification-title>
                                        <?= e($notification['title']) ?>
                                        <?php if (!$notification['read_at']): ?><span class="badge text-bg-primary" data-notification-new>Yeni</span><?php endif; ?>
                                    </span>
                                    <small class="text-body-secondary text-nowrap"><?= date('d.m.Y H:i', strtotime($notification['created_at'])) ?></small>
                                </span>
                                <span class="d-block text-body-secondary"><?= e($notification['body']) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <div class="card-footer text-body-secondary small">Son <?= NotificationService::PAGE_LIMIT ?> bildirim gösterilir; bildirimler <?= NotificationService::RETENTION_DAYS ?> gün sonra silinir.</div>
                <?php else: ?>
                    <div class="card-body text-body-secondary">Henüz bildiriminiz yok.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
