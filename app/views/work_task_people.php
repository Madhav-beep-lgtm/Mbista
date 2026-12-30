<?php
declare(strict_types=1);

/** Staff to tick, with how many open tasks each has. $tkPeopleIds: who is ticked now, the lead first. */
?>
<div class="tk-people" data-people>
    <?php if ($staffUsers === []): ?><p>No active staff in this company yet.</p><?php endif; ?>
    <input type="hidden" name="lead_staff_id" value="<?= (int) ($tkPeopleIds[0] ?? 0) ?>">
    <?php foreach ($staffUsers as $person): ?>
        <?php $personId = (int) $person['id']; ?>
        <div class="tk-person">
            <label>
                <input type="checkbox" name="assigned_staff_user_ids[]" value="<?= $personId ?>" <?= in_array($personId, $tkPeopleIds, true) ? 'checked' : '' ?>>
                <?= work_task_avatar($personId, (string) $person['name']) ?>
                <span><b><?= e(work_person_label($person)) ?></b><small><?= (int) ($tkLoad[$personId] ?? 0) ?> open <?= (int) ($tkLoad[$personId] ?? 0) === 1 ? 'task' : 'tasks' ?></small></span>
            </label>
            <button type="button" class="tk-lead" data-lead="<?= $personId ?>" title="Make <?= e((string) $person['name']) ?> the lead" aria-label="Make <?= e((string) $person['name']) ?> the lead"><?= icon('star') ?><span>Lead</span></button>
        </div>
    <?php endforeach; ?>
</div>
