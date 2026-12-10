# mysql -u kullanici_adi vt_adi < update-database.sql
# Bu dosya yalnızca son yayınlanan sürümden (v0.3.5) sonraki veritabanı değişikliklerini içerir.
# Sürüm yayınlandığında başlık "#v0.3.5 -> vX.Y.Z" olarak güncellenir; bir sonraki sürümde dosya bu sürümün
# değişiklikleriyle yeniden başlar (eski bölümler git geçmişindedir: git show v0.3.5:update-database.sql).
#v0.3.5 -> Unreleased

-- ============================================================================
-- Şifre sıfırlama token'ları artık hash'li saklanır: eski (düz metin) token'lar eşleşmeyeceğinden temizlenir.
-- ============================================================================
DELETE FROM password_resets;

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

-- ----------------------------------------------------------------------------
-- Sınav bağları gruplu derslerde her zaman ilk grupta (en küçük group_no > 0) tutulur
-- (Lesson::getExamGroupLessons). Eski sistemde 2., 3. gruplara kurulmuş bağlar ve ders bağlarından
-- türetilen sınav bağları ilk gruba taşınır. Ders bağları (type='lesson') seçilen gruplar arasında kalır.
-- Bu bölüm tek başına ve tekrar çalıştırılabilir (yukarıdaki bölüm zaten çalıştırılmışsa da).
-- ----------------------------------------------------------------------------
-- 1) Üst ders ilk gruba çevrilir (benzersiz anahtar alt derse göre olduğundan yerinde güncellenebilir)
UPDATE lesson_combinations
   SET parent_lesson_id = COALESCE((SELECT f.id FROM lessons l JOIN lessons f
                     ON f.code = l.code AND f.program_id <=> l.program_id AND f.semester_no <=> l.semester_no
                    AND f.group_no > 0
                  WHERE l.id = parent_lesson_id AND l.group_no > 0 ORDER BY f.group_no, f.id LIMIT 1), parent_lesson_id)
 WHERE type <> 'lesson';

-- 2) Alt ders ilk gruba çevrilir: ilk grup için yeni bağ kurulur, ilk grubun o türde zaten bir bağı
--    varsa o korunur (IGNORE); ardından ilk grupta olmayan alt ders bağları silinir.
--    Aynı dersin farklı grupları aynı türde farklı derslere bağlıysa (eski ders birleştirmelerinden) en küçük
--    id'li bağ kalır; grupların sınavı ortak olduğundan ders tek bir üst derse bağlanabilir.
INSERT IGNORE INTO lesson_combinations (parent_lesson_id, child_lesson_id, type, semester, academic_year)
SELECT x.parent_lesson_id, x.new_child, x.type, x.semester, x.academic_year
  FROM (SELECT c.id, c.parent_lesson_id, c.child_lesson_id, c.type, c.semester, c.academic_year,
               COALESCE((SELECT f.id FROM lessons l JOIN lessons f
                     ON f.code = l.code AND f.program_id <=> l.program_id AND f.semester_no <=> l.semester_no
                    AND f.group_no > 0
                  WHERE l.id = c.child_lesson_id AND l.group_no > 0 ORDER BY f.group_no, f.id LIMIT 1), c.child_lesson_id) AS new_child
          FROM lesson_combinations c
         WHERE c.type <> 'lesson') x
 WHERE x.new_child <> x.child_lesson_id
 ORDER BY x.id;

--    Silme kendini korur: bağ yalnızca ilk grubun aynı tür ve dönemde bir bağı varsa silinir. Böylece bu ifade
--    yukarıdaki INSERT'ten önce/tek başına çalıştırılsa da ilk gruba taşınmamış bir bağ kaybolmaz.
DELETE c FROM lesson_combinations c
  JOIN (SELECT l.id,
               (SELECT f.id FROM lessons f
                 WHERE f.code = l.code AND f.program_id <=> l.program_id AND f.semester_no <=> l.semester_no
                   AND f.group_no > 0
                 ORDER BY f.group_no, f.id LIMIT 1) AS first_id
          FROM lessons l
         WHERE l.group_no > 0) g ON g.id = c.child_lesson_id AND g.first_id <> g.id
  JOIN lesson_combinations k ON k.child_lesson_id = g.first_id AND k.type = c.type
                            AND k.semester = c.semester AND k.academic_year = c.academic_year
 WHERE c.type <> 'lesson';

-- 3) Aynı dersin iki grubu arasındaki sınav bağı kaldırılır (sınavları zaten ortaktır)
DELETE FROM lesson_combinations WHERE type <> 'lesson' AND parent_lesson_id = child_lesson_id;

-- Zincirleri düzleştir (üst dersin üst dersi olamaz): üst dersi aynı türde başka bir derse bağlı olan
-- bağlar kök derse yönlendirilir. Zincir derinliği için üç kez çalıştırılır.
UPDATE lesson_combinations c
  JOIN lesson_combinations p ON p.child_lesson_id = c.parent_lesson_id AND p.type = c.type
                            AND p.semester = c.semester AND p.academic_year = c.academic_year
   SET c.parent_lesson_id = p.parent_lesson_id
 WHERE c.type <> 'lesson';
UPDATE lesson_combinations c
  JOIN lesson_combinations p ON p.child_lesson_id = c.parent_lesson_id AND p.type = c.type
                            AND p.semester = c.semester AND p.academic_year = c.academic_year
   SET c.parent_lesson_id = p.parent_lesson_id
 WHERE c.type <> 'lesson';
UPDATE lesson_combinations c
  JOIN lesson_combinations p ON p.child_lesson_id = c.parent_lesson_id AND p.type = c.type
                            AND p.semester = c.semester AND p.academic_year = c.academic_year
   SET c.parent_lesson_id = p.parent_lesson_id
 WHERE c.type <> 'lesson';

-- Düzleştirme sonucu kendine bağlanan ders (döngü) kalmamalı
DELETE FROM lesson_combinations WHERE parent_lesson_id = child_lesson_id;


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
