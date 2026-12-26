<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <title>Program Notu</title>
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f6f9; color: #333; margin: 0; padding: 20px; }
        .container { max-width: 600px; margin: 0 auto; background: #ffffff; padding: 20px; border-radius: 8px; border: 1px solid #e0e0e0; }
        .header { background: #007bff; color: #ffffff; padding: 15px; text-align: center; border-radius: 6px 6px 0 0; }
        .content { padding: 20px 10px; line-height: 1.6; }
        .note-box { background: #f8f9fa; border-left: 4px solid #007bff; padding: 12px; margin-top: 15px; }
        .footer { font-size: 12px; color: #777; text-align: center; margin-top: 20px; border-top: 1px solid #eeeeee; padding-top: 10px; }
    </style>
</head>
<body>
<div class="container">
    <div class="header">
        <h2 style="margin:0;"><?= $isUpdate ? 'Program Notu Güncellendi' : 'Yeni Program Notu' ?></h2>
    </div>
    <div class="content">
        <p>Sayın <strong><?= htmlspecialchars($recipient->getFullName()) ?></strong>,</p>
        <p>
            <strong><?= htmlspecialchars($lecturer->getFullName()) ?></strong> için <strong><?= htmlspecialchars($note->getContextLabel()) ?></strong> notu <?= $isUpdate ? 'güncellendi' : 'eklendi' ?>.
            <?php if ($author->id !== $lecturer->id): ?>
                Notu yazan: <strong><?= htmlspecialchars($author->getFullName()) ?></strong>
            <?php endif; ?>
        </p>
        <div class="note-box"><?= nl2br(htmlspecialchars($note->note)) ?></div>
        <p style="margin-top: 20px;"><a href="<?= htmlspecialchars($noteUrl) ?>">Notu sistemde aç</a></p>
    </div>
    <div class="footer">
        Bu e-posta otomatik olarak oluşturulmuştur. Lütfen doğrudan yanıtlamayınız.<br>
        Hangi e-postaları alacağınızı <a href="<?= htmlspecialchars(\App\Helpers\appUrl()) ?>/admin/profile#notification-settings">profil sayfanızdan</a> seçebilirsiniz.<br>
        &copy; <?= date('Y') ?> Schedule Maker
    </div>
</div>
</body>
</html>
