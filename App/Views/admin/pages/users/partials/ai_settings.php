<?php
/**
 * Program asistanı ayarları: kullanıcının kendi yapay zekâ servisi, API anahtarı ve modeli.
 *
 * @var array{setting: array{provider: \App\Enums\AiProviderType, model: string, last4: string}|null, consent: bool} $ai_settings
 */

use App\Enums\AiProviderType;

$setting = $ai_settings['setting'];
?>
<div class="row mb-3" id="ai-settings">
    <div class="col-12">
        <form class="card card-outline card-primary collapsed-card" id="ai-settings-form" autocomplete="off" data-saved-provider="<?= e($setting['provider']->value ?? '') ?>" data-saved-model="<?= e($setting['model'] ?? '') ?>">
            <div class="card-header">
                <h3 class="card-title">Program Asistanı</h3>
                <div class="card-tools">
                    <button type="button" class="btn btn-tool" data-lte-toggle="card-collapse" aria-label="Program Asistanı: aç/kapat">
                        <i data-lte-icon="expand" class="bi bi-plus-lg"></i>
                        <i data-lte-icon="collapse" class="bi bi-dash-lg"></i>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <p>Program düzenleme sayfalarındaki asistan, sizin seçtiğiniz yapay zekâ servisiyle çalışır. Kullanım ücreti kendi API hesabınızdan düşer.</p>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="ai-provider">Servis</label>
                        <select class="form-select" id="ai-provider" name="provider">
                            <?php foreach (AiProviderType::cases() as $provider): ?>
                                <option value="<?= $provider->value ?>" data-key-url="<?= e($provider->keyUrl()) ?>" <?= ($setting['provider'] ?? null) === $provider ? 'selected' : '' ?>><?= e($provider->label()) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="ai-key">API anahtarı</label>
                        <div class="input-group">
                            <input type="password" class="form-control" id="ai-key" name="api_key" maxlength="512" autocomplete="new-password" spellcheck="false"
                                data-saved-placeholder="<?= $setting ? 'Kayıtlı anahtar: …' . e($setting['last4']) : '' ?>">
                            <button type="button" class="btn btn-outline-primary" id="ai-load-models">Modelleri getir</button>
                        </div>
                        <div class="form-text"><a id="ai-key-url" href="#" target="_blank" rel="noopener noreferrer">API anahtarı oluşturma sayfası</a></div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="ai-model">Model</label>
                        <select class="form-select" id="ai-model" name="model" required>
                            <?php if ($setting): ?>
                                <option value="<?= e($setting['model']) ?>"><?= e($setting['model']) ?></option>
                            <?php else: ?>
                                <option value="">Önce modelleri getirin</option>
                            <?php endif; ?>
                        </select>
                    </div>
                </div>
                <?php if (!$ai_settings['consent']): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="ai-consent" name="consent" value="1" required>
                        <label class="form-check-label" for="ai-consent">
                            Sorularımın ve cevap için gereken program bilgilerinin (öğretim elemanı adları, dersler, sınavlar, gözetmenlikler, saat tercihleri) seçtiğim
                            servisin yurt dışındaki sunucularına gönderileceğini biliyorum. Ayrıntılar: <a href="/legal/kvkk" target="_blank">KVKK Aydınlatma Metni</a>
                        </label>
                    </div>
                <?php endif; ?>
            </div>
            <div class="card-footer">
                <div class="d-flex justify-content-end gap-2">
                    <?php if ($setting): ?>
                        <button type="button" class="btn btn-outline-danger" id="ai-delete">Anahtarı sil</button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary">Kaydet</button>
                </div>
            </div>
        </form>
    </div>
</div>
