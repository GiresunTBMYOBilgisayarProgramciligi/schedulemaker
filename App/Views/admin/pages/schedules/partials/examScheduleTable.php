<?php
use App\Models\Schedule;
use App\Core\View;
use App\Helpers\ScheduleViewHelper;
use App\Enums\ScheduleItemStatus;
use function App\Helpers\e;

/**
 * @var array $weekRows
 * @var array $weekHeaders
 * @var Schedule $schedule
 * @var bool $only_table
 * @var bool $preference_mode
 * @var int $closedDays İlk haftada dönem başlamadan önceki (kapalı) gün sayısı
 */

// rowspan takibi için
$coveredCells = []; // [$weekIndex][$rowIndex][$dayIndex]
?>
<div class="schedule-table-container">
    <?php
    foreach ($weekRows as $weekIndex => $scheduleRows):
        $dayHeaders = $weekHeaders[$weekIndex] ?? [];
        $displayClass = ($weekIndex === 0) ? 'active' : 'd-none';
        $tableOnlyClass = (!empty($only_table)) ? ' only-table' : '';
        ?>
        <table class="schedule-table schedule-table-exam <?= $displayClass ?><?= $tableOnlyClass ?>" data-week-index="<?= (int)$weekIndex ?>" role="grid"
            aria-label="Sınav Programı - Hafta <?= (int)$weekIndex + 1 ?>">
            <thead>
                <tr>
                    <th class="time-slot">Saat</th>
                    <?php foreach ($dayHeaders as $dayHeader): ?>
                        <?= $dayHeader ?>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($scheduleRows as $rowIndex => $scheduleRow): ?>
                    <tr>
                        <td class="time-slot">
                            <?= $scheduleRow['slotStartTime']->format('H:i') ?> -
                            <?= $scheduleRow['slotEndTime']->format('H:i') ?>
                        </td>
                        <?php foreach ($scheduleRow['days'] as $dayIndex => $scheduleItem): ?>
                            <?php
                            if (isset($coveredCells[$weekIndex][$rowIndex][$dayIndex])) {
                                continue;
                            }
                            ?>

                            <?php if ($scheduleItem):
                                // Aynı hücrede birden çok kayıt olabilir (hoca profilindeki birleşik görünüm)
                                $items = ScheduleViewHelper::cellItems($scheduleItem);
                                $firstItem = $items[0];
                                $rowSpan = ScheduleViewHelper::calculateRowSpan($scheduleRows, $rowIndex, $dayIndex);
                                for ($i = $rowIndex + 1; $i < $rowIndex + $rowSpan; $i++) {
                                    $coveredCells[$weekIndex][$i][$dayIndex] = true;
                                }

                                $dropZone = ($firstItem->status === ScheduleItemStatus::UNAVAILABLE->value || (isset($only_table) && $only_table)) ? '' : 'drop-zone'; ?>
                                <td class="<?= $dropZone ?>" rowspan="<?= (int)$rowSpan ?>"
                                    data-start-time="<?= $scheduleRow['slotStartTime']->format('H:i') ?>"
                                    data-end-time="<?= $scheduleRows[$rowIndex + $rowSpan - 1]['slotEndTime']->format('H:i') ?>"
                                    data-day-index="<?= (int) filter_var($dayIndex, FILTER_SANITIZE_NUMBER_INT) ?>"
                                    data-schedule-item-id="<?= (int)$firstItem->id ?>">

                                    <?php $hasGroup = !empty(array_filter($items, fn($it) => $it->status === ScheduleItemStatus::GROUP->value)); ?>
                                    <?php if ($hasGroup): ?>
                                        <div class="lesson-group-container h-100">
                                    <?php endif; ?>

                                    <?php $sideBySide = count($items) > 1; ?>
                                    <?php if ($sideBySide): ?>
                                        <div class="d-flex gap-1 h-100 exam-cell-multi">
                                    <?php endif; ?>
                                    <?php foreach ($items as $item): ?>
                                        <?php if ($sideBySide): ?>
                                            <div class="flex-fill" style="min-width: 0; flex-basis: 0;">
                                        <?php endif; ?>
                                        <?php if (count($item->getSlotDatas()) > 0): ?>
                                            <?php foreach ($item->getSlotDatas() as $slotData):
                                                $draggable = ScheduleViewHelper::isDraggable(
                                                    $slotData,
                                                    $schedule,
                                                    isset($only_table) && $only_table,
                                                    isset($preference_mode) && $preference_mode
                                                );
                                                echo View::renderComponent('schedules/_lessonCard', [
                                                    'scheduleItem' => $item,
                                                    'slotData' => $slotData,
                                                    'schedule' => $schedule,
                                                    'draggable' => $draggable,
                                                    'type' => 'exam',
                                                    'only_table' => $only_table ?? false,
                                                    'preference_mode' => $preference_mode ?? false
                                                ]);
                                            endforeach; ?>
                                        <?php else: ?>
                                            <?= View::renderComponent('schedules/_emptySlotDummy', [
                                                'scheduleItem' => $item,
                                                'preference_mode' => $preference_mode ?? false
                                            ]) ?>
                                        <?php endif; ?>
                                        <?php if ($sideBySide): ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <?php if ($sideBySide): ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($hasGroup): ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            <?php else: ?>
                                <?php
                                $isClosed = $weekIndex === 0 && (int) filter_var($dayIndex, FILTER_SANITIZE_NUMBER_INT) < ($closedDays ?? 0);
                                $emptyDropZone = $isClosed ? 'exam-closed-day' : ((isset($only_table) && $only_table) ? '' : 'drop-zone');
                                ?>
                                <td class="<?= $emptyDropZone ?>" data-start-time="<?= $scheduleRow['slotStartTime']->format('H:i') ?>"
                                    data-end-time="<?= $scheduleRow['slotEndTime']->format('H:i') ?>"
                                    data-day-index="<?= (int) filter_var($dayIndex, FILTER_SANITIZE_NUMBER_INT) ?>">
                                    <div class="empty-slot"></div>
                                </td>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
</div>