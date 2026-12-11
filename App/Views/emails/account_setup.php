<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Hesabınız Oluşturuldu</title>
</head>
<body style="font-family: Arial, sans-serif; background-color: #f4f6f9; color: #333; margin: 0; padding: 20px;">
    <div style="max-width: 600px; margin: 0 auto; background-color: #fff; padding: 20px; border-radius: 5px; box-shadow: 0 0 10px rgba(0,0,0,0.1);">
        <h2 style="color: #0d6efd;">Merhaba <?= htmlspecialchars($user->name) ?>,</h2>
        <p>Ders ve sınav programı sisteminde sizin için bir hesap oluşturuldu. Giriş yapabilmek için aşağıdaki butona tıklayarak şifrenizi belirleyin.</p>

        <p style="text-align: center; margin: 30px 0;">
            <a href="<?= htmlspecialchars($setupLink) ?>" style="background-color: #0d6efd; color: #fff; padding: 12px 20px; text-decoration: none; border-radius: 5px; display: inline-block;">Şifremi Belirle</a>
        </p>

        <p>Kullanıcı adınız (e-posta): <strong><?= htmlspecialchars($user->mail) ?></strong></p>
        <p>Eğer butona tıklayamıyorsanız, aşağıdaki bağlantıyı tarayıcınızın adres çubuğuna kopyalayıp yapıştırabilirsiniz:</p>
        <p style="word-break: break-all; color: #6c757d;"><a href="<?= htmlspecialchars($setupLink) ?>"><?= htmlspecialchars($setupLink) ?></a></p>

        <hr style="border: none; border-top: 1px solid #eee; margin: 20px 0;">
        <p style="font-size: 12px; color: #999;">Bu bağlantı <?= (int) $validDays ?> gün geçerlidir ve tek kullanımlıktır.
            Süresi dolarsa <a href="<?= htmlspecialchars($loginUrl) ?>">giriş sayfasındaki</a> "Şifremi unuttum" bağlantısıyla yeni bir bağlantı isteyebilirsiniz.</p>
    </div>
</body>
</html>
