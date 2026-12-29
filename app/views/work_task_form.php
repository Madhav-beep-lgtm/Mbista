<?php
declare(strict_types=1);

/** Create or edit a task. Included by work_tasks.php; $editTask is null for a new one. */
$tkEdit = $editTask;
$tkPicked = $tkEdit ? $editTaskAssigneeIds : [];
$tkLoad = array_column($tkStats['staff'], 'total', 'user_id');
$tkBack = $tkEdit ? $tkUrl(['task_id' => (int) $tkEdit['id']]) : $tkUrl();
?>
<form method="post" class="tk-form" id="tkForm">
    <?= $tkToken ?>
    <input type="hidden" name="action" value="<?= $tkEdit ? 'update_task' : 'create_task' ?>">
    <?php if ($tkEdit): ?><input type="hidden" name="task_id" value="<?= (int) $tkEdit['id'] ?>"><?php endif; ?>
    <div class="tk-form-main">
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-blue"><?= icon('tasks') ?></span>The work</h2>
            <div class="tk-two">
                <?php if ($tkEdit): ?>
                    <label>Client<input type="text" value="<?= e((string) $tkEdit['organization_name']) ?>" readonly></label>
                <?php else: ?>
                    <label>Client
                        <select name="client_id" id="tkClient" required>
                            <option value="">Select client</option>
                            <?php foreach ($clients as $client): ?><option value="<?= (int) $client['id'] ?>" <?= $clientFilter === (int) $client['id'] ? 'selected' : '' ?>><?= e((string) $client['organization_name']) ?></option><?php endforeach; ?>
                        </select>
                        <?php if (user_is_super_admin()): ?><small>Not in the list? <a href="<?= e(url('admin/add-client.php')) ?>">New client</a> or <a href="<?= e(url('admin/add-client.php?view=existing')) ?>">existing company</a></small><?php endif; ?>
                    </label>
                <?php endif; ?>
                <label><span>Contract <i>optional</i></span>
                    <select name="contract_id" id="tkContract" class="no-search">
                        <option value="0">No contract</option>
                        <?php foreach ($contracts as $contract): ?>
                            <?php if (!$tkEdit || (int) $contract['client_id'] === (int) $tkEdit['client_id']): ?><option value="<?= (int) $contract['id'] ?>" data-client="<?= (int) $contract['client_id'] ?>" <?= (int) ($tkEdit['contract_id'] ?? 0) === (int) $contract['id'] ? 'selected' : '' ?>><?= e($contract['contract_no'] . ' - ' . $contract['title']) ?></option><?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="is-wide">Task title<input type="text" name="title" maxlength="190" required value="<?= e((string) ($tkEdit['title'] ?? '')) ?>"></label>
                <label class="is-wide"><span>Details <i>optional</i></span><textarea name="description" rows="4"><?= e((string) ($tkEdit['description'] ?? '')) ?></textarea></label>
                <?php if ($tkEdit && $serviceProviderEntities !== []): ?>
                    <label class="is-wide">Service provider
                        <select name="service_provider_entity_id">
                            <option value="0">Not selected</option>
                            <?php foreach ($serviceProviderEntities as $entity): ?><option value="<?= (int) $entity['id'] ?>" <?= (int) ($tkEdit['service_provider_entity_id'] ?? 0) === (int) $entity['id'] ? 'selected' : '' ?>><?= e((string) $entity['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
            </div>
        </section>

        <?php if (!$tkEdit): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-green"><?= icon('layers') ?></span>Steps <i>optional</i></h2>
            <p>Split the work into steps. Progress goes up as each step is finished.</p>
            <?php $stepLists = work_step_lists($companyId); $stepRows = []; require __DIR__ . '/work_steps_fields.php'; require __DIR__ . '/work_steps_script.php'; ?>
        </section>
        <?php endif; ?>

        <?php if ($hasTaskAssignment): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-purple"><?= icon('users') ?></span>Who will do it</h2>
            <?php $tkPeopleIds = $tkPicked; require __DIR__ . '/work_task_people.php'; ?>
            <label class="tk-team"><span>Team <i>optional</i></span>
                <select name="team_id" class="no-search">
                    <option value="0">No team</option>
                    <?php foreach ($teams as $team): if ((int) $team['is_active'] !== 1 && (int) ($tkEdit['team_id'] ?? 0) !== (int) $team['id']) { continue; } ?><option value="<?= (int) $team['id'] ?>" <?= (int) ($tkEdit['team_id'] ?? 0) === (int) $team['id'] ? 'selected' : '' ?>><?= e((string) $team['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <?= work_reviewer_field($staffUsers, (int) ($tkEdit['reviewer_user_id'] ?? 0)) ?>
        </section>
        <?php endif; ?>
    </div>

    <aside class="tk-form-side">
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('calendar') ?></span>When and how much</h2>
            <fieldset class="tk-choice"><legend>Priority</legend>
                <?php foreach (WORK_TASK_PRIORITY as $key => [$label, $colour]): ?><label class="is-<?= $colour ?>"><input type="radio" name="priority" value="<?= $key ?>" <?= ($tkEdit['priority'] ?? 'normal') === $key ? 'checked' : '' ?>><span><?= $label ?></span></label><?php endforeach; ?>
            </fieldset>
            <?php if ($tkEdit): ?>
                <label>Status
                    <select name="status" class="no-search">
                        <?php foreach ($allowedTaskStatus as $key): ?><?php if ($key === 'terminated' && $tkEdit['status'] !== 'terminated') { continue; } ?><option value="<?= $key ?>" <?= $tkEdit['status'] === $key ? 'selected' : '' ?>><?= e($key === 'completed' && $tkEdit['status'] !== 'completed' ? ((work_task_waiting($tkEdit) ? work_task_can_review($tkEdit) : user_is_super_admin()) ? 'Reviewed and submitted' : 'Submit for review') : WORK_TASK_STATUS[$key][0]) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <?php if ($hasProgressColumn): ?><label><span>Progress % <i>empty = from the steps</i></span><input type="number" name="progress_percent" min="0" max="100" step="1" value="<?= $tkEdit['progress_percent'] !== null ? (int) $tkEdit['progress_percent'] : '' ?>"></label><?php endif; ?>
            <?php endif; ?>
            <label><span>Start date <i>optional</i></span><input type="date" name="start_date" value="<?= e((string) ($tkEdit['start_date'] ?? '')) ?>"></label>
            <label><span>Due date <i>optional</i></span><input type="date" name="due_date" value="<?= e((string) ($tkEdit['due_date'] ?? '')) ?>"></label>
            <label>Total fee (<?= e(trim(site_currency_symbol())) ?>)<input type="number" name="quoted_fee" min="0" step="0.01" required value="<?= e((string) ($tkEdit['quoted_fee'] ?? '')) ?>"></label>
            <button type="submit" class="button tk-green"><?= icon($tkEdit ? 'save' : 'plus') ?><?= $tkEdit ? 'Save changes' : 'Create task' ?></button>
            <a class="button secondary" href="<?= e($tkBack) ?>">Cancel</a>
        </section>
    </aside>
</form>
