# mariadb -u kullanici_adi vt_adi < update-database.sql
# Bu dosya yalnızca son yayınlanan sürümden (v0.3.8) sonraki veritabanı değişikliklerini içerir.
# Sürüm yayınlandığında başlık "#v0.3.8 -> vX.Y.Z" olarak güncellenir; bir sonraki sürümde dosya bu sürümün
# değişiklikleriyle yeniden başlar (eski bölümler git geçmişindedir: git show v0.3.8:update-database.sql).
#v0.3.8 -> yayınlanmadı

-- ============================================================================
-- Bildirimler: uygulama içi bildirimler, kullanıcı tercihleri, telefon/tarayıcı abonelikleri ve gönderim kuyruğu
-- ============================================================================
CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    type VARCHAR(40) NOT NULL,
    title VARCHAR(255) NOT NULL,
    body VARCHAR(1000) NOT NULL,
    url VARCHAR(255) NOT NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_notifications_user_read (user_id, read_at),
    INDEX idx_notifications_created (created_at)
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS notification_preferences (
    user_id INT NOT NULL,
    type VARCHAR(40) NOT NULL,
    mail TINYINT(1) NOT NULL DEFAULT 1,
    in_app TINYINT(1) NOT NULL DEFAULT 1,
    push TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id, type),
    CONSTRAINT fk_notification_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS push_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    endpoint TEXT NOT NULL,
    endpoint_hash CHAR(64) NOT NULL,
    p256dh VARCHAR(100) NOT NULL,
    auth VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_push_subscriptions_endpoint (endpoint_hash),
    CONSTRAINT fk_push_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS push_queue (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT NOT NULL,
    payload TEXT NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_push_queue_subscription FOREIGN KEY (subscription_id) REFERENCES push_subscriptions(id) ON DELETE CASCADE,
    INDEX idx_push_queue_created (created_at)
) ENGINE = INNODB;

-- Giriş yapmamış öğrencilerin sınıf takipleri: abonelik sahipsiz olabilir
ALTER TABLE push_subscriptions MODIFY user_id INT NULL;

CREATE TABLE IF NOT EXISTS push_follows (
    subscription_id INT NOT NULL,
    program_id INT NOT NULL,
    class_no TINYINT NOT NULL,
    academic_year VARCHAR(12) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subscription_id, program_id, class_no),
    CONSTRAINT fk_push_follows_subscription FOREIGN KEY (subscription_id) REFERENCES push_subscriptions(id) ON DELETE CASCADE,
    CONSTRAINT fk_push_follows_program FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
    INDEX idx_push_follows_class (program_id, class_no)
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS followed_schedule_states (
    schedule_id INT PRIMARY KEY,
    sent_state MEDIUMTEXT NOT NULL,
    pending_hash CHAR(64) NULL,
    changed_at DATETIME NULL,
    CONSTRAINT fk_followed_schedule_states_schedule FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE
) ENGINE = INNODB;
