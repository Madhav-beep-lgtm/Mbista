<?php
declare(strict_types=1);

/** The office calendar, one Nepali month at a time. Included by admin/hr.php; the Super Admin also gets the forms. */
$calToday = date('Y-m-d');
$calNow = ad_to_bs($calToday) ?? [2083, 1, 1];
$calMonth = preg_match('/^(\d{4})-(\d{1,2})$/D', (string) ($_GET['month'] ?? ''), $m) ? [(int) $m[1], (int) $m[2]] : [$calNow[0], $calNow[1]];
if ($calMonth[1] < 1 || $calMonth[1] > 12 || $calMonth[0] < $calNow[0] - 5 || $calMonth[0] > $calNow[0] + 3) {
    $calMonth = [$calNow[0], $calNow[1]];
}
[$calYear, $calNumber] = $calMonth;
$calUrl = static fn(int $year, int $month): string => url('admin/hr.php?view=calendar&month=' . ($month < 1 ? $year - 1 : ($month > 12 ? $year + 1 : $year)) . '-' . ($month < 1 ? 12 : ($month > 12 ? 1 : $month)));
$calFirst = (string) bs_to_ad($calYear, $calNumber, 1);
$calLength = bs_month_days($calYear, $calNumber);
$calLast = date('Y-m-d', strtotime($calFirst . ' +' . ($calLength - 1) . ' days'));
$calSaved = office_calendar_rows($calFirst, $calLast);
$calOff = office_days_off($calFirst, $calLast);
$calEdit = user_is_super_admin();
$calWeekly = office_weekly_off();
$calNext = office_calendar_rows($calToday, date('Y-m-d', strtotime('+400 days')));
$calSuggest = array_values(array_filter(OFFICE_HOLIDAY_SUGGESTIONS, static fn(array $s): bool => $s[0] >= $calToday && !isset($calNext[$s[0]])));
$calToken = '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
?>
<section class="mbw-card">
    <div class="mbw-card-head">
        <h2><?= e(BS_MONTHS[$calNumber - 1] . ' ' . $calYear) ?> <small class="cal-ad"><?= e(date('d M', strtotime($calFirst)) . ' to ' . date('d M Y', strtotime($calLast))) ?></small></h2>
        <div class="mbw-card-tools">
            <a class="button secondary" href="<?= e($calUrl($calYear, $calNumber - 1)) ?>">Previous</a>
            <a class="button secondary" href="<?= e(url('admin/hr.php?view=calendar')) ?>">This month</a>
            <a class="button secondary" href="<?= e($calUrl($calYear, $calNumber + 1)) ?>">Next</a>
        </div>
    </div>
    <div class="cal-grid" role="list">
        <?php foreach (OFFICE_WEEKDAYS as $weekday): ?><div class="cal-week" aria-hidden="true"><?= substr($weekday, 0, 3) ?></div><?php endforeach; ?>
        <?php for ($i = 0, $lead = (int) date('w', strtotime($calFirst)); $i < $lead; $i++): ?><div class="cal-blank" aria-hidden="true"></div><?php endfor; ?>
        <?php for ($d = 1; $d <= $calLength; $d++): ?>
            <?php
            $date = date('Y-m-d', strtotime($calFirst . ' +' . ($d - 1) . ' days'));
            $off = $calOff[$date] ?? null;
            $row = $calSaved[$date] ?? null;
            $label = $row !== null ? (string) $row['name'] : '';
            $class = 'cal-day' . ($off !== null ? ' is-' . $off['kind'] : ($row !== null ? ' is-working' : '')) . ($date === $calToday ? ' is-today' : '');
            ?>
            <div class="<?= $class ?>" role="listitem"<?= $calEdit ? ' data-date="' . $date . '"' : '' ?><?= $row !== null && $row['reason'] ? ' title="' . e((string) $row['reason']) . '"' : '' ?>>
                <span class="cal-num"><?= $d ?></span><small><?= e(date('d M', strtotime($date))) ?></small>
                <?php if ($label !== ''): ?><b><?= e($label) ?></b><?php endif; ?>
            </div>
        <?php endfor; ?>
    </div>
    <p class="cal-key"><span class="is-weekly">Weekly holiday</span><span class="is-public">Public holiday</span><span class="is-festival">Festival</span><span class="is-office">Declared by office</span><span class="is-working">Office open</span></p>
</section>

<?php if ($calEdit): ?>
    <section class="mbw-card" id="add-day" data-form-popup data-popup-label="Add a holiday">
        <div class="mbw-card-head"><h2>Add a holiday</h2></div>
        <form method="post" class="workspace-form-grid" id="calForm">
            <?= $calToken ?><input type="hidden" name="action" value="office_day_add">
            <label>Type<select name="kind" required><?php foreach (OFFICE_DAY_KINDS as $key => $label): ?><option value="<?= $key ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
            <label>Name<input type="text" name="name" maxlength="120" required placeholder="Dashain holiday"></label>
            <label>First day<input type="date" name="from" required></label>
            <label>Last day (if more than one)<input type="date" name="to"></label>
            <label class="workspace-span-2">Reason (needed when the office declares it)<input type="text" name="reason" maxlength="500"></label>
            <label class="att-tick workspace-span-2"><input type="checkbox" name="tell_staff" value="1"><span>Email all staff about this day</span></label>
            <div class="workspace-span-2"><button type="submit" class="button">Save</button></div>
        </form>
    </section>
<?php endif; ?>

<section class="mbw-card">
    <div class="mbw-card-head"><h2>Coming holidays</h2></div>
    <div class="mbw-tablewrap"><table>
        <thead><tr><th>Date</th><th>BS date</th><th>Holiday</th><th>Type</th><?php if ($calEdit): ?><th>Action</th><?php endif; ?></tr></thead>
        <tbody>
            <?php if ($calNext === []): ?><tr><td colspan="<?= $calEdit ? 5 : 4 ?>">No holidays added yet<?= $calWeekly !== [] ? ', apart from every ' . e(implode(' and ', array_map(static fn(int $d): string => OFFICE_WEEKDAYS[$d], $calWeekly))) : '' ?>.</td></tr><?php endif; ?>
            <?php foreach ($calNext as $date => $row): ?>
                <tr>
                    <td><?= e(date('D, d M Y', strtotime((string) $date))) ?></td>
                    <td><?= e(bs_format((string) $date)) ?></td>
                    <td><strong><?= e((string) $row['name']) ?></strong><?php if ($row['reason']): ?><small class="att-sub"><?= e((string) $row['reason']) ?></small><?php endif; ?></td>
                    <td><span class="mbw-pill <?= ['public' => 'tone-blue', 'festival' => 'tone-purple', 'office' => 'tone-amber', 'working' => 'tone-green'][$row['kind']] ?? 'tone-gray' ?>"><?= e(['public' => 'Public', 'festival' => 'Festival', 'office' => 'Declared by office', 'working' => 'Office open'][$row['kind']] ?? '') ?></span></td>
                    <?php if ($calEdit): ?><td><form method="post" onsubmit="return confirm('Remove this day from the calendar?')"><?= $calToken ?><input type="hidden" name="action" value="office_day_remove"><input type="hidden" name="day_id" value="<?= (int) $row['id'] ?>"><button type="submit" class="button secondary">Remove</button></form></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
</section>

<?php if ($calEdit): ?>
    <?php if ($calSuggest !== []): ?>
        <section class="mbw-card">
            <div class="mbw-card-head"><h2>Government holidays, rest of 2083</h2></div>
            <p>From the government's published list. Untick any day your office stays open, then add them.</p>
            <form method="post">
                <?= $calToken ?><input type="hidden" name="action" value="office_suggested_add">
                <div class="cal-suggest">
                    <?php foreach ($calSuggest as [$date, $name, $kind, $note]): ?>
                        <label class="att-tick"><input type="checkbox" name="dates[]" value="<?= $date ?>" <?= $note === '' ? 'checked' : '' ?>><span><?= e($name) ?><small class="att-sub"><?= e(date('D, d M Y', strtotime($date))) ?><?= $note !== '' ? ' · ' . e($note) : '' ?></small></span></label>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="button">Add ticked holidays</button>
            </form>
        </section>
    <?php endif; ?>
    <section class="mbw-card">
        <div class="mbw-card-head"><h2>Weekly holiday</h2></div>
        <form method="post">
            <?= $calToken ?><input type="hidden" name="action" value="office_weekly_save">
            <div class="cal-weekly"><?php foreach (OFFICE_WEEKDAYS as $number => $weekday): ?><label class="att-tick"><input type="checkbox" name="weekly[]" value="<?= $number ?>" <?= in_array($number, $calWeekly, true) ? 'checked' : '' ?>><span><?= $weekday ?></span></label><?php endforeach; ?></div>
            <button type="submit" class="button">Save</button>
        </form>
    </section>
    <script>
    // A click on a day starts a new entry for that date.
    document.querySelectorAll('.cal-day[data-date]').forEach(function (day) {
        day.addEventListener('click', function () {
            var form = document.getElementById('calForm');
            ['from', 'to'].forEach(function (name) {
                form.elements[name].value = name === 'from' ? day.dataset.date : '';
                form.elements[name].dispatchEvent(new Event('change', { bubbles: true }));
            });
            document.getElementById('add-day').dispatchEvent(new Event('popup:open'));
            form.elements.name.focus({ preventScroll: true });
        });
    });
    </script>
<?php endif; ?>
