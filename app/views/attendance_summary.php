<?php
declare(strict_types=1);

/** The firm's attendance for one Nepali month: everybody, or one person's days. Figures from attendance_summary_data.php. */
$sumNum = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
$sumTone = ['present' => 'tone-green', 'holiday' => 'tone-purple', 'leave' => 'tone-teal', 'unpaid' => 'tone-red', 'absent' => 'tone-red', 'paid' => 'tone-green', 'check' => 'tone-amber', 'before' => 'tone-gray', 'ahead' => 'tone-gray', 'out' => 'tone-gray'];
$sumCanMark = user_can_do('hr', 'approve');
$sumAll = static fn(string $key): int => array_sum(array_map(static fn(array $p): int => (int) $p['total'][$key], $sumRows));
?>
<section class="mbw-kpi-grid att-cards" aria-label="This month">
    <?php foreach ([['Days present', 'present', 'attendance', 'tone-green'], ['Leave days', 'leave', 'leave', 'tone-blue'], ['Absent or unpaid', 'absent', 'users', 'tone-red'], ['Please check', 'check', 'bell', 'tone-amber']] as [$label, $key, $glyph, $tone]): ?>
        <div class="mbw-kpi"><div><span class="mbw-kpi-label"><?= e($label) ?></span><div class="mbw-kpi-value"><?= $sumPerson !== null ? (int) $sumPerson['total'][$key] + ($key === 'absent' ? (int) $sumPerson['total']['unpaid'] : 0) : $sumAll($key) + ($key === 'absent' ? $sumAll('unpaid') : 0) ?></div></div><span class="mbw-chip <?= $tone ?>"><?= icon($glyph) ?></span></div>
    <?php endforeach; ?>
</section>

<section class="mbw-card">
    <div class="mbw-card-head">
        <h2><?= $sumPerson !== null ? e($sumPerson['name']) . ', ' : '' ?><?= e($sumName) ?> <small class="cal-ad"><?= e(date('d M', strtotime($sumFrom)) . ' to ' . date('d M Y', strtotime($sumTo))) ?></small></h2>
        <div class="mbw-card-tools">
            <?php if ($sumPerson !== null): ?><a class="button secondary" href="<?= e($sumUrl($sumYear, $sumNumber)) ?>"><?= icon('users') ?>All staff</a><?php endif; ?>
            <a class="button secondary" href="<?= e($sumUrl($sumYear, $sumNumber - 1, $sumPerson !== null ? $sumStaff : 0)) ?>">Previous</a>
            <a class="button secondary" href="<?= e($sumUrl($sumNow[0], $sumNow[1], $sumPerson !== null ? $sumStaff : 0)) ?>">This month</a>
            <a class="button secondary" href="<?= e($sumUrl($sumYear, $sumNumber + 1, $sumPerson !== null ? $sumStaff : 0)) ?>">Next</a>
            <?php if ($sumPerson === null): ?><a class="button" href="<?= e($sumUrl($sumYear, $sumNumber) . '&download=1') ?>"><?= icon('download') ?>Excel (CSV)</a><?php endif; ?>
        </div>
    </div>

    <?php if ($sumPerson === null): ?>
        <div class="att-scroll" tabindex="0" role="region" aria-label="Attendance this month">
            <table class="att-table">
                <thead><tr><th>Staff</th><th class="is-numeric">Working days</th><th class="is-numeric">Present</th><th class="is-numeric">Holidays</th><th class="is-numeric">Paid leave</th><th class="is-numeric">Unpaid leave</th><th class="is-numeric">Absent</th><th class="is-numeric">Please check</th><th class="is-numeric">Late</th><th class="is-numeric">Hours</th><th class="is-numeric">Days to pay</th></tr></thead>
                <tbody>
                    <?php if ($sumRows === []): ?><tr><td colspan="11">No staff in the firm yet.</td></tr><?php endif; ?>
                    <?php foreach ($sumRows as $personId => $person): ?>
                        <?php $t = $person['total']; ?>
                        <tr>
                            <td><strong><a href="<?= e($sumUrl($sumYear, $sumNumber, $personId)) ?>"><?= e($person['name']) ?></a></strong>
                                <?php if ($person['started'] === null): ?><small class="att-sub">No attendance recorded yet</small>
                                <?php elseif ($t['before'] > 0): ?><small class="att-sub">Attendance started <?= e(app_date((string) $person['started'])) ?></small><?php endif; ?></td>
                            <td class="is-numeric"><?= $t['working'] ?></td>
                            <td class="is-numeric"><?= $t['present'] ?><?php if ($t['on_holiday'] > 0): ?><small class="att-sub"><?= $t['on_holiday'] ?> on holiday</small><?php endif; ?></td>
                            <td class="is-numeric"><?= $t['holiday'] ?></td>
                            <td class="is-numeric"><?= $t['leave'] ?></td>
                            <td class="is-numeric"><?= $t['unpaid'] ?></td>
                            <td class="is-numeric"><?= $t['absent'] ?></td>
                            <td class="is-numeric"><?php if ($t['check'] > 0): ?><a class="mbw-pill tone-amber" href="<?= e($sumUrl($sumYear, $sumNumber, $personId)) ?>"><?= $t['check'] ?></a><?php else: ?>0<?php endif; ?></td>
                            <td class="is-numeric"><?= $t['late'] ?></td>
                            <td class="is-numeric"><?= e(number_format((float) $t['hours'], 2)) ?><?php if ($t['no_out'] > 0): ?><small class="att-sub is-away"><?= $t['no_out'] ?> without check-out</small><?php endif; ?></td>
                            <td class="is-numeric"><strong><?= e($sumNum($person['pay_days'])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="att-sub att-help">Open a name to see each day and mark absences. "Please check" is a working day with no check-in and no leave. It stays paid until you mark it absent. Late days do not cut pay.<?= $sumTo >= date('Y-m-d') ? ' This month is not finished, so the days to come are counted as paid.' : '' ?></p>
    <?php else: ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="attendance_mark">
            <input type="hidden" name="staff_user_id" value="<?= $sumStaff ?>">
            <?php if ($sumCanMark): ?>
                <div class="att-markbar">
                    <span>Tick the days, then:</span>
                    <button type="submit" name="mark" value="absent" class="button att-absent"><?= icon('close') ?>Mark absent</button>
                    <button type="submit" name="mark" value="paid" class="button att-paid"><?= icon('check') ?>Mark as paid day</button>
                    <button type="submit" name="mark" value="clear" class="button secondary">Clear mark</button>
                    <strong>Days to pay: <?= e($sumNum($sumPerson['pay_days'])) ?></strong>
                </div>
            <?php endif; ?>
            <div class="mbw-tablewrap">
                <table class="att-table">
                    <thead><tr><?php if ($sumCanMark): ?><th><span class="sr-only">Tick</span></th><?php endif; ?><th>Day</th><th>Status</th><th>Check in</th><th>Check out</th><th class="is-numeric">Hours</th><th>Note</th></tr></thead>
                    <tbody>
                        <?php $sumDay = 0; foreach ($sumPerson['days'] as $date => $day): $sumDay++; ?>
                            <?php $sumMarkable = $date < date('Y-m-d') && in_array($day['status'], ['check', 'before', 'absent', 'paid'], true); ?>
                            <tr>
                                <?php if ($sumCanMark): ?><td><?php if ($sumMarkable): ?><input type="checkbox" class="att-pick" name="dates[]" value="<?= e($date) ?>" aria-label="<?= e($sumDay . ' ' . $sumName) ?>"><?php endif; ?></td><?php endif; ?>
                                <td><strong><?= $sumDay ?> <?= e(BS_MONTHS[$sumNumber - 1]) ?></strong><small class="att-sub"><?= e(date('D, d M Y', strtotime($date))) ?></small></td>
                                <td><span class="mbw-pill <?= $sumTone[$day['status']] ?>"><?= e(ATTENDANCE_DAY_LABELS[$day['status']]) ?></span><?php if ($day['late']): ?> <span class="mbw-pill tone-amber">Late</span><?php endif; ?></td>
                                <td><?= $day['in'] !== null ? e(date('g:i A', strtotime($day['in']))) : '–' ?></td>
                                <td><?= $day['out'] !== null ? e(date('g:i A', strtotime($day['out']))) : '–' ?></td>
                                <td class="is-numeric"><?= $day['hours'] > 0 ? e(number_format($day['hours'], 2)) : '–' ?></td>
                                <td><?= e($day['note']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="att-sub att-help">If the person worked but forgot to check in, add the time in Attendance, under "Manual entry".</p>
        </form>
    <?php endif; ?>
</section>
