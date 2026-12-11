# mariadb -u kullanici_adi vt_adi < update-database.sql
# Bu dosya yalnızca son yayınlanan sürümden (v0.3.6) sonraki veritabanı değişikliklerini içerir.
# Sürüm yayınlandığında başlık "#v0.3.6 -> vX.Y.Z" olarak güncellenir; bir sonraki sürümde dosya bu sürümün
# değişiklikleriyle yeniden başlar (eski bölümler git geçmişindedir: git show v0.3.6:update-database.sql).
#v0.3.6 -> v0.3.7

-- ============================================================================
-- Şifre bağlantılarının geçerlilik süresi bağlantı türüne göre: şifre sıfırlama 1 saat,
-- yeni hesabın şifre belirleme bağlantısı 7 gün. Süre artık kayıtta (expires_at) tutulur.
-- ============================================================================
ALTER TABLE password_resets ADD COLUMN expires_at TIMESTAMP NULL DEFAULT NULL AFTER created_at;
-- Mevcut (bekleyen) sıfırlama bağlantıları önceki kuralla (oluşturulduktan 1 saat sonra) dolar
UPDATE password_resets SET expires_at = created_at + INTERVAL 1 HOUR WHERE expires_at IS NULL;
