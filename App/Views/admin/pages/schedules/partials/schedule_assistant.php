<?php
/**
 * Program asistanı: sağ altta sabit düğme ve sohbet paneli.
 *
 * @var array{provider: \App\Enums\AiProviderType, model: string, last4: string}|null $assistant_setting
 */
$assistantReady = !empty($assistant_setting);
?>
<button type="button" class="btn btn-primary rounded-circle shadow assistant-toggle" id="assistant-toggle"
    data-bs-toggle="offcanvas" data-bs-target="#assistant-panel" aria-controls="assistant-panel"
    title="Program Asistanı" aria-label="Program Asistanı">
    <i class="bi bi-chat-dots-fill" aria-hidden="true"></i>
</button>

<div class="offcanvas offcanvas-end assistant-panel" id="assistant-panel" tabindex="-1" aria-labelledby="assistant-title"
    data-bs-scroll="true" data-bs-backdrop="false" data-ready="<?= $assistantReady ? '1' : '0' ?>">
    <div class="offcanvas-header border-bottom">
        <div>
            <h5 class="offcanvas-title" id="assistant-title">Program Asistanı</h5>
            <?php if ($assistantReady): ?>
                <small class="text-body-secondary"><?= e($assistant_setting['provider']->label()) ?> · <?= e($assistant_setting['model']) ?></small>
            <?php endif; ?>
        </div>
        <div class="d-flex align-items-center gap-2 ms-auto">
            <button type="button" class="btn btn-sm btn-outline-secondary<?= $assistantReady ? '' : ' d-none' ?>" id="assistant-clear">Yeni sohbet</button>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Kapat"></button>
        </div>
    </div>
    <div class="offcanvas-body d-flex flex-column p-0">
        <div class="assistant-messages flex-grow-1 p-3" id="assistant-messages" role="log" aria-live="polite">
            <div id="assistant-intro">
                <?php if ($assistantReady): ?>
                    <p>Ders ve sınav programı hakkında soru sorabilirsiniz. Programda değişiklik yapmaz.</p>
                    <div class="d-grid gap-2">
                        <?php foreach ([
                            'Salı günü hangi sınavlar var?',
                            'Pazartesi 13:00-14:00 arasında hangi derslikler boş?',
                            'Sınavı henüz yerleştirilmemiş dersler hangileri?',
                        ] as $example): ?>
                            <button type="button" class="btn btn-sm btn-outline-primary text-start assistant-example"><?= e($example) ?></button>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p>Asistanı kullanmak için kendi yapay zekâ API anahtarınızı girip bir model seçmeniz gerekir.</p>
                    <a class="btn btn-primary" href="/admin/profile#ai-settings">Asistanı ayarla</a>
                <?php endif; ?>
            </div>
        </div>
        <form class="border-top p-3" id="assistant-form">
            <div class="input-group">
                <textarea class="form-control" id="assistant-question" rows="2" maxlength="1000" required
                    placeholder="Sorunuzu yazın" aria-label="Sorunuz" <?= $assistantReady ? '' : 'disabled' ?>></textarea>
                <button type="submit" class="btn btn-primary" id="assistant-send" aria-label="Gönder" <?= $assistantReady ? '' : 'disabled' ?>>
                    <i class="bi bi-send-fill" aria-hidden="true"></i>
                </button>
            </div>
            <div class="form-text">Cevaplar hatalı olabilir; önemli bilgileri programdan doğrulayın.</div>
        </form>
    </div>
</div>
