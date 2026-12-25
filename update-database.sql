# mariadb -u kullanici_adi vt_adi < update-database.sql
# Bu dosya yalnızca son yayınlanan sürümden (v0.3.7) sonraki veritabanı değişikliklerini içerir.
# Sürüm yayınlandığında başlık "#v0.3.7 -> vX.Y.Z" olarak güncellenir; bir sonraki sürümde dosya bu sürümün
# değişiklikleriyle yeniden başlar (eski bölümler git geçmişindedir: git show v0.3.7:update-database.sql).
#v0.3.7 -> (yayınlanmadı)

-- ============================================================================
-- Program asistanı: kullanıcının seçtiği yapay zekâ servisi, modeli ve şifreli API anahtarı
-- ============================================================================
CREATE TABLE IF NOT EXISTS user_ai_settings (
    user_id INT NOT NULL PRIMARY KEY,
    provider VARCHAR(20) NOT NULL,
    model VARCHAR(100) NOT NULL,
    api_key_encrypted TEXT NOT NULL,
    key_last4 VARCHAR(4) NOT NULL,
    window_started_at DATETIME NULL,
    window_count INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_ai_settings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE = INNODB;
