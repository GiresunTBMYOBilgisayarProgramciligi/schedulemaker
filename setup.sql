CREATE DATABASE if not exists schedule_maker CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
/* .env dosyasında belirttiğiniz kullanıcı adı ve şifreyi ilgili alanlara yazdıktan sonra çalıştırın*/
CREATE USER if not exists 'kullanici_adi'@'localhost' IDENTIFIED BY 'parola';
GRANT ALL PRIVILEGES ON schedule_maker.* TO 'kullanici_adi'@'localhost';
/*Eğer kullanıcı uzak bağlantı yapacaksa: */
#CREATE USER if not exists 'kullanici_adi'@'%' IDENTIFIED BY 'parola';
#GRANT ALL PRIVILEGES ON schedule_maker.* TO 'kullanici_adi'@'%';
FLUSH PRIVILEGES;
use schedule_maker;

create table if not exists schedules
(
    id            int AUTO_INCREMENT,
    type          ENUM('lesson','midterm-exam','final-exam','makeup-exam') NOT NULL,
    owner_type    ENUM('user','lesson','program','classroom') NOT NULL,
    owner_id      int,
    semester_no   int NOT NULL DEFAULT 0,
    semester      ENUM('Güz','Bahar','Yaz') NOT NULL,
    academic_year varchar(12),
    is_published  BOOLEAN DEFAULT false,
    published_at  TIMESTAMP NULL,
    updated_at    TIMESTAMP NULL,
    primary key (id),
    unique key uk_schedules_owner_period (owner_type, owner_id, semester_no, semester, academic_year, type)
) ENGINE = INNODB;

create table if not exists schedule_items
(
    id            int AUTO_INCREMENT,
    schedule_id   int,
    day_index     int,
    week_index    int,
    start_time    TIME,
    end_time      TIME,
    status        ENUM('preferred','unavailable','group','single'),
    data          TEXT,
    detail        TEXT,
    primary key (id),
    unique (schedule_id,day_index,week_index,start_time,end_time),
    CONSTRAINT fk_schedule_items_schedule_id foreign key (schedule_id) references schedules (id) on delete cascade
) ENGINE = INNODB;

# Üst birim tablosu (Fakülte, Enstitü, MYO, Yüksekokul vb.)
create table if not exists units
(
    id         INT AUTO_INCREMENT,
    name       VARCHAR(150) NOT NULL,
    type       VARCHAR(30)  NOT NULL,
    manager_id INT          NULL DEFAULT NULL,
    active     TINYINT(1) DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE (name),
    CONSTRAINT fk_units_manager FOREIGN KEY (manager_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE = INNODB;

# Bina tablosu (kampüsteki binalar)
create table if not exists buildings
(
    id      INT AUTO_INCREMENT,
    name    VARCHAR(150) NOT NULL,
    unit_id INT          NOT NULL,
    PRIMARY KEY (id),
    UNIQUE (unit_id, name),
    CONSTRAINT fk_buildings_unit_id foreign key (unit_id) references units (id) on delete restrict on update cascade
) ENGINE = INNODB;

create table if not exists users
(
    id            int AUTO_INCREMENT,
    password      text,
    mail          varchar(90) NOT NULL,
    name          varchar(50),
    last_name     varchar(50),
    role          varchar(20) default 'user',
    title         varchar(50),
    department_id int,
    program_id    int,
    unit_id       int,
    register_date timestamp   default current_timestamp,
    last_login    timestamp,
    approved      BOOLEAN     DEFAULT false,
    primary key (id),
    unique (mail)
) ENGINE = INNODB;

create table if not exists user_affiliations
(
    id            INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    unit_id       INT,
    department_id INT,
    program_id    INT,
    semester      ENUM('Güz', 'Bahar', 'Yaz') NOT NULL, -- ders atamasının dönemi
    academic_year VARCHAR(12) NOT NULL,
    CONSTRAINT fk_ua_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ua_unit FOREIGN KEY (unit_id) REFERENCES units(id) ON DELETE CASCADE,
    CONSTRAINT fk_ua_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE CASCADE,
    CONSTRAINT fk_ua_program FOREIGN KEY (program_id) REFERENCES programs(id) ON DELETE CASCADE,
    UNIQUE KEY uq_user_affiliation_period (user_id, unit_id, department_id, program_id, semester, academic_year)
) ENGINE = INNODB;

create table if not exists departments
(
    id             int AUTO_INCREMENT,
    name           varchar(100),
    chairperson_id int,
    active         tinyint(1) default 0,
    unit_id        int,
    primary key (id),
    unique (unit_id, name),
    CONSTRAINT fk_departments_chairperson_id foreign key (chairperson_id) references users (id) on delete set null on update cascade,
    CONSTRAINT fk_departments_unit_id foreign key (unit_id) references units (id) on delete set null on update cascade
) ENGINE = INNODB;

create table if not exists classrooms
(
    id          int AUTO_INCREMENT,
    name        varchar(20),
    plan        text,
    type        varchar(50),
    class_size  int default 0,
    exam_size   int default 0,
    building_id int,
    primary key (id),
    unique (building_id, name),
    CONSTRAINT fk_classrooms_building_id foreign key (building_id) references buildings (id) on delete set null on update cascade
) ENGINE = INNODB;

create table if not exists programs
(
    id            int AUTO_INCREMENT,
    name          varchar(100) not null,
    department_id int,
    active tinyint(1) default 0,
    primary key (id),
    unique (department_id, name),
    CONSTRAINT fk_programs_department_id foreign key (department_id) references departments (id) on delete set null
) ENGINE = INNODB;

create table if not exists lessons
(
    id             int AUTO_INCREMENT,
    code           varchar(50) NOT NULL,
    group_no       int NOT NULL DEFAULT 0,
    name           text        NOT NULL,
    size           int,
    hours          int         NOT NULL DEFAULT 2,
    type           int          default 1,
    semester_no    int,
    department_id  int,
    program_id     int,
    classroom_type int,
    building_id    int,
    primary key (id),
    unique (code, program_id, group_no),
    CONSTRAINT fk_lessons_department_id foreign key (department_id) references departments (id) on delete set null,
    CONSTRAINT fk_lessons_program_id foreign key (program_id) references programs (id) on delete set null,
    CONSTRAINT fk_lessons_building_id foreign key (building_id) references buildings (id) on delete set null
) ENGINE = INNODB;

create table if not exists lesson_assignments
(
    id            INT AUTO_INCREMENT PRIMARY KEY,
    lesson_id     INT NOT NULL,
    lecturer_id   INT NOT NULL,
    semester      ENUM('Güz', 'Bahar', 'Yaz') NOT NULL,
    academic_year VARCHAR(12) NOT NULL,
    CONSTRAINT fk_la_lesson_id   FOREIGN KEY (lesson_id)   REFERENCES lessons(id) ON DELETE CASCADE,
    CONSTRAINT fk_la_lecturer_id FOREIGN KEY (lecturer_id) REFERENCES users(id)   ON DELETE CASCADE,
    UNIQUE KEY uq_la (lesson_id, semester, academic_year)
) ENGINE = INNODB;

create table if not exists lesson_combinations
(
    id INT AUTO_INCREMENT PRIMARY KEY,
    parent_lesson_id INT NOT NULL,
    child_lesson_id INT NOT NULL,
    type ENUM('lesson', 'midterm-exam', 'final-exam', 'makeup-exam') NOT NULL, -- 'lesson' veya ExamType değeri
    semester ENUM('Güz', 'Bahar', 'Yaz') NOT NULL,
    academic_year VARCHAR(12) NOT NULL,
    CONSTRAINT fk_lc_parent_lesson_id FOREIGN KEY (parent_lesson_id) REFERENCES lessons(id) ON DELETE CASCADE,
    CONSTRAINT fk_lc_child_lesson_id FOREIGN KEY (child_lesson_id) REFERENCES lessons(id) ON DELETE CASCADE,
    UNIQUE KEY (child_lesson_id, type, semester, academic_year)
) ENGINE = INNODB;

create table if not exists settings
(
    id           int AUTO_INCREMENT,
    `key`        varchar(255)                                           NOT NULL,                                                       -- Ayarın benzersiz anahtarı
    `value`      text                                                   NOT NULL,                                                       -- Ayarın değeri
    `type`       enum ('string', 'integer', 'boolean', 'json', 'array') NOT NULL DEFAULT 'string',                                      -- Veri türü
    `group`      VARCHAR(100)                                                    DEFAULT 'general',                                     -- Ayarın hangi gruba ait olduğu
    `created_at` TIMESTAMP                                                       DEFAULT CURRENT_TIMESTAMP,                             -- Oluşturulma tarihi
    `updated_at` TIMESTAMP                                                       DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, -- Güncellenme tarihi
    primary key (id),
    unique (`key`, `group`)
);

-- users tablosuna department_id için dış anahtar ekleme
ALTER TABLE users
    ADD CONSTRAINT fk_users_department_id FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL ON UPDATE CASCADE;
ALTER TABLE users
    ADD CONSTRAINT fk_users_program_id FOREIGN KEY (program_id) REFERENCES programs (id) ON DELETE SET NULL ON UPDATE CASCADE;
ALTER TABLE users
    ADD CONSTRAINT fk_users_unit_id FOREIGN KEY (unit_id) REFERENCES units (id) ON DELETE SET NULL ON UPDATE CASCADE;

/* password is 123456 */
insert into users (password, mail, name, last_name, title, role, approved)values ('$2y$10$OOqHpMPJhvAR2uyoLFCPAuKTgFJDfEB1CtlrpSnxB9SQIYc/bWqYC', 'admin@admin.com', 'Admin', 'Admin', 'Admin', 'admin', true);

-- Polimorfik ve Hiyerarşik Silmeler İçin Trigger'lar
CREATE TRIGGER trg_dept_del_prog BEFORE DELETE ON departments FOR EACH ROW 
DELETE FROM programs WHERE department_id = OLD.id;

CREATE TRIGGER trg_dept_del_less BEFORE DELETE ON departments FOR EACH ROW 
DELETE FROM lessons WHERE department_id = OLD.id AND program_id IS NULL;

CREATE TRIGGER trg_prog_del_less BEFORE DELETE ON programs FOR EACH ROW 
DELETE FROM lessons WHERE program_id = OLD.id;

CREATE TRIGGER trg_prog_del_sched BEFORE DELETE ON programs FOR EACH ROW 
DELETE FROM schedules WHERE owner_type = 'program' AND owner_id = OLD.id;

CREATE TRIGGER trg_lesson_del_sched BEFORE DELETE ON lessons FOR EACH ROW 
DELETE FROM schedules WHERE owner_type = 'lesson' AND owner_id = OLD.id;

CREATE TRIGGER trg_user_del_sched BEFORE DELETE ON users FOR EACH ROW 
DELETE FROM schedules WHERE owner_type = 'user' AND owner_id = OLD.id;

CREATE TRIGGER trg_class_del_sched BEFORE DELETE ON classrooms FOR EACH ROW 
DELETE FROM schedules WHERE owner_type = 'classroom' AND owner_id = OLD.id;

CREATE TABLE `password_resets` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  KEY `password_resets_email_index` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mail Ayarları
INSERT INTO settings (`group`, `key`, `value`, `type`) VALUES
('mail', 'mail_driver', 'log', 'string'),
('mail', 'smtp_host', 'localhost', 'string'),
('mail', 'smtp_port', '587', 'integer'),
('mail', 'smtp_user', '', 'string'),
('mail', 'smtp_pass', '', 'string'),
('mail', 'smtp_secure', 'tls', 'string'),
('mail', 'mail_from', 'noreply@localhost', 'string'),
('mail', 'mail_from_name', 'Schedule Maker', 'string'),
('mail', 'mail_batch_size', '10', 'integer'),
('mail', 'mail_max_attempts', '3', 'integer');

-- Log ve Hata Yönetimi Ayarları
INSERT INTO settings (`group`, `key`, `value`, `type`) VALUES
('log', 'log_rotation_period', 'daily', 'string'),
('log', 'log_retention_days', '14', 'integer'),
('log', 'log_max_files', '14', 'integer'),
('log', 'log_level', 'INFO', 'string');

CREATE TABLE IF NOT EXISTS schedule_notes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    academic_year VARCHAR(12) NOT NULL,
    semester ENUM('Güz', 'Bahar', 'Yaz') NOT NULL,
    schedule_type ENUM('lesson', 'midterm-exam', 'final-exam', 'makeup-exam') NOT NULL,
    note TEXT NOT NULL,
    status ENUM('pending', 'read', 'completed', 'rejected', 'info_sent') DEFAULT 'pending',
    editor_feedback TEXT NULL,
    read_at TIMESTAMP NULL,
    read_by INT NULL,
    status_updated_at TIMESTAMP NULL,
    status_updated_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_schedule_notes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_schedule_notes_read_by FOREIGN KEY (read_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_schedule_notes_status_by FOREIGN KEY (status_updated_by) REFERENCES users(id) ON DELETE SET NULL,
    UNIQUE KEY uq_user_schedule_note (user_id, academic_year, semester, schedule_type),
    INDEX idx_schedule_note_context (academic_year, semester, schedule_type),
    INDEX idx_status (status)
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS schedule_changes_queue (
    id INT AUTO_INCREMENT PRIMARY KEY,
    schedule_id INT NOT NULL,
    lecturer_id INT NULL,
    action_type VARCHAR(50) NOT NULL,
    detail TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_schedule_changes_queue_schedule FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
    CONSTRAINT fk_schedule_changes_queue_lecturer FOREIGN KEY (lecturer_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_schedule_changes_queue_schedule (schedule_id),
    INDEX idx_schedule_changes_queue_lecturer (lecturer_id)
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS mail_queue (
    id INT AUTO_INCREMENT PRIMARY KEY,
    to_email VARCHAR(150) NOT NULL,
    to_name VARCHAR(150) NULL,
    subject VARCHAR(255) NOT NULL,
    body LONGTEXT NOT NULL,
    alt_body TEXT NULL,
    attachments JSON NULL,
    status ENUM('pending', 'processing', 'sent', 'failed') DEFAULT 'pending',
    attempts INT DEFAULT 0,
    error_message TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    INDEX idx_mail_queue_status (status),
    INDEX idx_mail_queue_created (created_at)
) ENGINE = INNODB;

CREATE TABLE IF NOT EXISTS user_consents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    consent_type VARCHAR(50) NOT NULL,
    version VARCHAR(20) NOT NULL DEFAULT 'v1.0',
    ip_address VARCHAR(45) NOT NULL,
    user_agent VARCHAR(255) NULL,
    accepted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_consents_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_consent_lookup (user_id, consent_type, version)
) ENGINE = INNODB;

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
