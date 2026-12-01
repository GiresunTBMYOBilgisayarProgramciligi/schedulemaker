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
