# mysql -u kullanici_adi vt_adi < update-database.sql
#v0.3.4 -> v0.3.5

-- ============================================================================
-- Veritabanı loglama iptali: logs tablosunun kaldırılması (v0.3.5)
-- ============================================================================
DROP TABLE IF EXISTS `logs`;

#Unreleased
-- ============================================================================
-- Sınav birleştirmesi sınav türüne göre: lesson_combinations.type
-- 'exam' yerine ExamType değeri (midterm-exam, final-exam, makeup-exam) tutar.
-- Mevcut 'exam' bağlantıları ara sınava (midterm-exam) aktarılır. Ders birleştirmesi (type='lesson')
-- olan dersler için final ve bütünleme bağlantıları da kurulur (ders birleştirmesi tüm sınav türlerinde
-- geçerlidir); yalnızca sınav birleştirmesi olanlar ara sınavda kalır.
-- ============================================================================
ALTER TABLE lesson_combinations
    MODIFY type ENUM('lesson', 'exam', 'midterm-exam', 'final-exam', 'makeup-exam') NOT NULL;

UPDATE lesson_combinations SET type = 'midterm-exam' WHERE type = 'exam';

-- Ders birleştirmeleri final ve bütünleme için de sınav bağlantısı alır (tekrar çalıştırılabilir)
INSERT IGNORE INTO lesson_combinations (parent_lesson_id, child_lesson_id, type, semester, academic_year)
SELECT l.parent_lesson_id, l.child_lesson_id, t.exam_type, l.semester, l.academic_year
  FROM lesson_combinations l
  CROSS JOIN (SELECT 'final-exam' AS exam_type UNION ALL SELECT 'makeup-exam') t
 WHERE l.type = 'lesson';

ALTER TABLE lesson_combinations
    MODIFY type ENUM('lesson', 'midterm-exam', 'final-exam', 'makeup-exam') NOT NULL;


-- ============================================================================
-- Hoca bağlantıları (user_affiliations) döneme göre: semester ve academic_year eklendi (#134).
-- Kayıtlar ders atamalarından (lesson_assignments) türetildiğinden tüm tablo yeniden oluşturulur:
-- hocanın kadrosu dışındaki birim/bölüm/programda o dönem verdiği her ders için bir kayıt.
-- ============================================================================
ALTER TABLE user_affiliations
    ADD COLUMN semester ENUM('Güz', 'Bahar', 'Yaz') NULL AFTER program_id,
    ADD COLUMN academic_year VARCHAR(12) NULL AFTER semester;

-- Aynı yerde birden fazla dönem ders veren hoca için birden çok kayıt olacağından benzersiz anahtar dönemi içermeli.
-- Yeni anahtar eskisi kaldırılmadan önce eklenir (user_id yabancı anahtarı bir indekse ihtiyaç duyar).
ALTER TABLE user_affiliations
    ADD UNIQUE KEY uq_user_affiliation_period (user_id, unit_id, department_id, program_id, semester, academic_year);

ALTER TABLE user_affiliations DROP INDEX uq_user_affiliation;

DELETE FROM user_affiliations;

INSERT INTO user_affiliations (user_id, unit_id, department_id, program_id, semester, academic_year)
SELECT DISTINCT la.lecturer_id, d.unit_id, d.id, l.program_id, la.semester, la.academic_year
  FROM lesson_assignments la
  JOIN lessons l ON l.id = la.lesson_id
  JOIN users u ON u.id = la.lecturer_id
  LEFT JOIN programs p ON p.id = l.program_id
  LEFT JOIN departments d ON d.id = COALESCE(l.department_id, p.department_id)
 WHERE (d.id IS NOT NULL OR l.program_id IS NOT NULL)
   AND NOT (u.unit_id <=> d.unit_id AND u.department_id <=> d.id AND u.program_id <=> l.program_id);

ALTER TABLE user_affiliations
    MODIFY semester ENUM('Güz', 'Bahar', 'Yaz') NOT NULL,
    MODIFY academic_year VARCHAR(12) NOT NULL;
