<?php
declare(strict_types=1);

/** The step rows of a form. $stepRows: [[name, fee], ...]. $stepLists: ready lists to pick from. Follow with work_steps_script.php. */
?>
<?php if ($stepLists !== []): ?>
    <label>Use a ready list
        <select id="tkStepList" class="no-search"><option value="">Choose a list to add its steps</option><?php foreach ($stepLists as $list): ?><option value="<?= (int) $list['id'] ?>"><?= e((string) $list['name']) ?></option><?php endforeach; ?></select>
    </label>
<?php endif; ?>
<div id="tkSteps">
    <?php foreach ($stepRows ?: [['', 0]] as [$stepName, $stepFee]): ?>
        <div class="tk-step-row"><input type="text" name="step_names[]" maxlength="190" aria-label="Step name" value="<?= e((string) $stepName) ?>"><input type="number" name="step_fees[]" min="0" step="0.01" aria-label="Fee for this step" value="<?= (float) $stepFee > 0 ? e((string) $stepFee) : '' ?>"><button type="button" class="tk-icon is-red" data-step-remove title="Remove step" aria-label="Remove step"><?= icon('trash') ?></button></div>
    <?php endforeach; ?>
</div>
<div class="tk-row"><button type="button" class="button tk-soft-green" id="tkAddStep"><?= icon('plus') ?>Add step</button><small>Name on the left, fee on the right (leave empty for none).</small></div>
