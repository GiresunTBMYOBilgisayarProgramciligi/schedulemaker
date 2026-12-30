<?php
use App\Core\View;
use App\Enums\ExamType;
use App\Helpers\ScheduleViewHelper;
use App\Helpers\TimeHelper;
use function App\Helpers\e;

/**
 * Available lessons panelindeki tek bir ders kartı component'i.
 *
 * Hem gerçek dersler hem dummy kartlar (preferred/unavailable) için kullanılır.
 * Frame wrapper (col-md-3) dahildir.
 *
 * Beklenen değişkenler:
 * @var \App\Models\Lesson|object $lesson  Lesson modeli veya dummy obje
 * @var \App\Models\Schedule $schedule     Üst schedule nesnesi
 * @var bool $isDummy                      Dummy kart mı
 */

$attributes = ScheduleViewHelper::buildAvailableLessonAttributes($lesson, $schedule, $isDummy);
$attrString = ScheduleViewHelper::renderAttributes($attributes);
// Salonları yetmediği için yarım kalan sınavın programdaki saatleri
$examSlots = !$isDummy && ExamType::isExamType($schedule->type) ? $lesson->exam_slots : [];

$lessonName = ScheduleViewHelper::getAvailableLessonName($lesson, $schedule, $isDummy);
$infoText = ScheduleViewHelper::getAvailableLessonInfoText($lesson, $schedule, $isDummy);

// Popover: Birleştirilmiş (child) dersler için
$popoverAttr = '';
if (!$isDummy) {
    $isExam = ExamType::isExamType($schedule->type);
    if ($isExam && !empty($lesson->examParentLesson)) {
        $parent = $lesson->examParentLesson ?? null;
        if ($parent) {
            $popoverTitle = 'Sınav Birleştirmesi';
            $popoverContent = 'Bu dersin sınavı, ' . $parent->getFullName(addCode: true, addProgram: true) . ' dersine bağlıdır.';
            $popoverAttr = 'data-bs-toggle="popover" title="' . e($popoverTitle) . '" data-bs-content="' . e($popoverContent) . '" data-bs-trigger="hover"';
        }
    } elseif (!$isExam && !empty($lesson->parentLesson)) {
        $parent = $lesson->parentLesson ?? null;
        if ($parent) {
            $popoverTitle = 'Birleştirilmiş Ders';
            $popoverContent = 'Bu ders ' . $parent->getFullName(addCode: true, addProgram: true) . ' dersine bağlı olduğu için düzenlenemez.';
            $popoverAttr = 'data-bs-toggle="popover" title="' . e($popoverTitle) . '" data-bs-content="' . e($popoverContent) . '" data-bs-trigger="hover"';
        }
    }
}
?>
<div class='frame col-md-3 p-1'>
    <div <?= $attrString ?> <?= $popoverAttr ?>>
        <span class="lesson-name" title="<?= e($lessonName) ?>">
            <?= e($lessonName) ?>
        </span>

        <div class="lesson-meta">
            <span class="lesson-lecturer">
                <?php if ($isDummy): ?>
                    -
                <?php else: ?>
                    <?= e(($lesson->lecturer ?? null)?->getFullName() ?? '') ?>

                <?php endif; ?>
            </span>
            <span class="lesson-classroom">
                <?= e($infoText) ?>
            </span>
        </div>

        <?php foreach ($examSlots as $slot): ?>
            <div class="exam-partial-slot">
                <span><i class="bi bi-exclamation-triangle-fill"></i> Sınavı var: <?= e(TimeHelper::examSlotLabel($schedule->type, $slot)) ?></span>
                <?php if ($attributes['draggable'] === 'true'): ?>
                    <button type="button" class="btn btn-sm btn-danger py-0 add-exam-classroom" data-week-index="<?= $slot['week_index'] ?>"
                        data-day-index="<?= $slot['day_index'] ?>" data-start-time="<?= e($slot['start_time']) ?>">Salon ekle</button>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (!$isDummy): ?>
            <?= View::renderComponent('schedules/_childLessons', [
                'lesson' => $lesson,
                'type' => ExamType::isExamType($schedule->type) ? 'exam' : 'lesson'
            ]) ?>
        <?php endif; ?>
    </div>
</div>
