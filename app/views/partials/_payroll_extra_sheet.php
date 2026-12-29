<?php
/** Worksheet of an extra or part-salary run: one amount per person, nothing else. Included by admin/payroll.php. */
$extraIsPart = $runKind === 'part';
$extraBasic = array_column($rosterForRun, 'basic_salary', 'id');
$extraSum = ['amount' => 0.0, 'tax' => 0.0, 'less' => 0.0, 'net' => 0.0];
$extraShowLess = !$extraIsPart && array_sum(array_map(static fn (array $l): float => (float) $l['adj_deduction'], $lines)) > 0;
?>
<section class="mbw-card prx-panel prx-sheet" aria-label="Payment worksheet">
    <div class="prx-panel-head">
        <div>
            <h2>Worksheet: <?= e($runName) ?></h2>
            <p><?= $extraIsPart
                ? 'Paid early as an advance, so no tax is taken now. The ' . e($runMonth) . ' salary run takes it back and works out the tax on the whole salary.'
                : 'Paid on top of the salary. Only the tax this payment adds to the year is taken here. Click an employee to see the working.' ?></p>
        </div>
    </div>
    <div class="prx-scroll" tabindex="0" role="region" aria-label="Payment worksheet table">
    <table class="pr-table">
        <thead><tr>
            <th>Employee</th><th>What for</th><th class="is-numeric">Monthly basic</th><th class="is-numeric"><?= $extraIsPart ? 'Paid now' : 'Amount' ?></th>
            <?php if (!$extraIsPart): ?><th class="is-numeric">Tax</th><?php endif; ?>
            <?php if ($extraShowLess): ?><th class="is-numeric">Deduction</th><?php endif; ?>
            <th class="is-numeric pr-net">Net payable</th><th><span class="sr-only">Actions</span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($lines as $line): ?>
            <?php
            $extraAmount = payroll_line_typed_amount($run, $line);
            $extraSum['amount'] += $extraAmount;
            $extraSum['tax'] += (float) $line['tax_month'];
            $extraSum['less'] += (float) $line['adj_deduction'];
            $extraSum['net'] += (float) $line['net_pay'];
            $lineName = $line['employee_code'] . ' — ' . $line['person_name'];
            ?>
            <tr class="pr-line<?= $line['line_status'] !== 'ok' ? ' pr-line-' . e($line['line_status']) : '' ?>" data-emp="<?= (int) $line['payroll_employee_id'] ?>" data-line-trace="<?= e((string) $line['trace']) ?>" data-line-name="<?= e($lineName) ?>">
                <td>
                    <button type="button" class="prx-emp" data-show-tax><b><?= e($line['person_name']) ?></b><small><?= e($line['employee_code']) ?><?= (string) $line['department'] !== '' ? ', ' . e($line['department']) : '' ?></small></button>
                </td>
                <td><?= e((string) ($line['adj_remark'] ?? '') !== '' ? (string) $line['adj_remark'] : (string) $run['period_label']) ?></td>
                <td class="is-numeric"><?= e($fmt((float) ($extraBasic[(int) $line['payroll_employee_id']] ?? 0))) ?></td>
                <td class="is-numeric"><strong><?= e($fmt($extraAmount)) ?></strong></td>
                <?php if (!$extraIsPart): ?><td class="is-numeric"><?= e($fmt((float) $line['tax_month'])) ?></td><?php endif; ?>
                <?php if ($extraShowLess): ?><td class="is-numeric"><?= e($fmt((float) $line['adj_deduction'])) ?></td><?php endif; ?>
                <td class="is-numeric pr-net"><strong><?= e($fmt((float) $line['net_pay'])) ?></strong></td>
                <td>
                    <div class="pr-actions">
                        <?php if ((string) ($currentUser['role'] ?? '') === 'admin'): ?><a class="pr-act" target="_blank" href="<?= e(url('admin/payroll-payslip.php?line=' . (int) $line['id'])) ?>" title="Open payslip"><?= icon('documents') ?><span>Payslip</span></a><?php endif; ?>
                        <?php if ($isEditable): ?>
                        <details class="pr-adjust" data-pop-title="Change: <?= e($lineName) ?>">
                            <summary class="pr-act" title="Change the amount"><?= icon('edit') ?><span>Change</span></summary>
                            <form method="post" class="pr-adjust-form">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="edit_line">
                                <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                <input type="hidden" name="line_id" value="<?= (int) $line['id'] ?>">
                                <label><?= $extraIsPart ? 'Paid now' : 'Amount (taxable)' ?><input type="number" step="0.01" min="0.01" name="adj_earning" required value="<?= e(number_format($extraAmount, 2, '.', '')) ?>"></label>
                                <?php if (!$extraIsPart): ?><label>Extra deduction<input type="number" step="0.01" min="0" name="adj_deduction" value="<?= e(number_format((float) $line['adj_deduction'], 2, '.', '')) ?>"></label><?php endif; ?>
                                <label>What for<input type="text" name="adj_remark" maxlength="255" value="<?= e((string) ($line['adj_remark'] ?? '')) ?>" placeholder="<?= e((string) $run['period_label']) ?>"></label>
                                <button type="submit">Save</button>
                            </form>
                        </details>
                        <?php if (!$extraIsPart): ?>
                        <details class="pr-adjust" data-pop-title="Tax: <?= e($lineName) ?>">
                            <summary class="pr-act" title="Set the tax by hand"><?= icon('scale') ?><span>Tax<?= $line['tax_override'] !== null ? ' *' : '' ?></span></summary>
                            <form method="post" class="pr-adjust-form">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="edit_tax_override">
                                <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                <input type="hidden" name="employee_id" value="<?= (int) $line['payroll_employee_id'] ?>">
                                <label>Tax worked out by the system<input type="text" readonly value="<?= e($fmt((float) (json_decode((string) $line['trace'], true)['withholding']['system_tax'] ?? $line['tax_month']))) ?>"></label>
                                <label>Tax to take instead<input type="number" step="0.01" min="0" name="approved_tax" value="<?= $line['tax_override'] !== null ? e(number_format((float) $line['tax_override'], 2, '.', '')) : '' ?>"></label>
                                <label>Reason (required)<input type="text" name="override_reason" maxlength="255" value="<?= e((string) ($line['tax_override_reason'] ?? '')) ?>"></label>
                                <button type="submit">Use this tax</button>
                                <?php if ($line['tax_override'] !== null): ?><button type="submit" name="clear" value="1" class="button secondary">Go back to the system tax</button><?php endif; ?>
                            </form>
                        </details>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="pr-total">
            <td><strong>Total</strong> <small><?= count($lines) ?> employee<?= count($lines) === 1 ? '' : 's' ?></small></td><td></td><td></td>
            <td class="is-numeric"><strong><?= e($fmt($extraSum['amount'])) ?></strong></td>
            <?php if (!$extraIsPart): ?><td class="is-numeric"><strong><?= e($fmt($extraSum['tax'])) ?></strong></td><?php endif; ?>
            <?php if ($extraShowLess): ?><td class="is-numeric"><strong><?= e($fmt($extraSum['less'])) ?></strong></td><?php endif; ?>
            <td class="is-numeric pr-net"><strong><?= e($fmt($extraSum['net'])) ?></strong></td><td></td>
        </tr></tfoot>
    </table>
    </div>
</section>
