<?php
declare(strict_types=1);

/** The Tickets page. Included by admin/tickets.php, which loads the lists and handles every form. */
$ticketStaffOptions = static function (int $picked) use ($staffUsers): string {
    $out = '<option value="0">Nobody yet</option>';
    foreach ($staffUsers as $person) {
        $out .= '<option value="' . (int) $person['id'] . '"' . ((int) $person['id'] === $picked ? ' selected' : '') . '>' . e((string) $person['name']) . '</option>';
    }

    return $out;
};
$ticketPriority = static function (string $picked): void { ?>
    <fieldset class="tk-choice"><legend>Priority</legend>
        <?php foreach (WORK_TASK_PRIORITY as $key => [$label, $colour]): ?><label class="is-<?= $colour ?>"><input type="radio" name="priority" value="<?= $key ?>" <?= $picked === $key ? 'checked' : '' ?>><span><?= $label ?></span></label><?php endforeach; ?>
    </fieldset>
<?php };
?>
<div class="tk-page">
<?php if ($showNew): ?>
    <form method="post" enctype="multipart/form-data" class="tk-form">
        <?= $ticketToken ?><input type="hidden" name="action" value="create_ticket">
        <div class="tk-form-main"><section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-blue"><?= icon('tickets') ?></span>What the client needs</h2>
            <div class="tk-two">
                <label>Client<select name="client_id" required><option value="">Select client</option><?php foreach ($clients as $client): ?><option value="<?= (int) $client['id'] ?>"><?= e((string) $client['organization_name']) ?></option><?php endforeach; ?></select></label>
                <label>About<select name="category"><?php foreach ($categoryLabels as $key => $label): ?><option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?></select></label>
                <label class="is-wide">Subject<input type="text" name="subject" maxlength="190" required></label>
                <label class="is-wide">Details<textarea name="description" rows="6" required></textarea></label>
                <label class="is-wide"><span>File <i>optional</i></span><input type="file" name="attachment"></label>
            </div>
            <p>The client sees this ticket in the client portal.</p>
        </section></div>
        <aside class="tk-form-side"><section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('users') ?></span>Who and when</h2>
            <?php $ticketPriority('normal'); ?>
            <label>Staff<select name="assigned_staff_user_id"><?= $ticketStaffOptions(0) ?></select></label>
            <?php if ($hasTicketSla): ?><label><span>Reply by <i>optional</i></span><input type="datetime-local" name="sla_due_at"></label><?php endif; ?>
            <button class="button tk-green"><?= icon('plus') ?>Create ticket</button>
            <a class="button secondary" href="<?= e($ticketUrl()) ?>">Cancel</a>
        </section></aside>
    </form>

<?php elseif ($ticketId === 0): ?>
    <section class="tk-kpis">
        <?php foreach ([
            ['blue', 'tickets', 'Our turn to reply', $stats['status']['open'] + $stats['status']['assigned'] + $stats['status']['in_progress'], ['status' => 'ours']],
            ['violet', 'timesheets', 'Waiting for client', $stats['status']['waiting_for_client'], ['status' => 'waiting_for_client']],
            ['red', 'bell', 'Reply is late', $stats['late'], ['status' => 'late']],
            ['amber', 'users', 'Nobody assigned', $stats['nobody'], ['staff' => 'none']],
            ['green', 'badge-check', 'Resolved this month', $stats['months'][5]['done'], ['status' => 'resolved']],
        ] as [$colour, $kpiIcon, $label, $value, $query]): ?>
            <a class="tk-kpi is-<?= $colour ?>" href="<?= e($ticketUrl($query)) ?>"><?= icon($kpiIcon) ?><span><?= $label ?></span><b><?= (int) $value ?></b></a>
        <?php endforeach; ?>
    </section>
    <section class="tk-graphs">
        <div class="mbw-card"><h2>By status</h2><?= work_task_donut(array_map(static fn(string $key, array $status): array => [$status[0], $stats['status'][$key], $status[2], $ticketUrl(['status' => $key])], array_keys($ticketStatus), $ticketStatus), 'tickets') ?></div>
        <div class="mbw-card"><h2>Open tickets per person</h2><?= work_task_load($stats['people'], $stats['nobody'], static fn($person): string => $ticketUrl(['staff' => $person]), 'No open tickets') ?></div>
        <div class="mbw-card"><h2>Last six months</h2><?= work_task_columns($stats['months'], 'Resolved') ?></div>
    </section>

    <form method="get" class="tk-tools tk-filter no-search">
        <input type="search" name="q" value="<?= e($filters['q'] ?? '') ?>" aria-label="Search subject, number or client" title="Search subject, number or client">
        <select name="status" aria-label="Status"><?php foreach (['active' => 'All open', 'ours' => 'Our turn to reply', 'late' => 'Reply is late'] + array_map(static fn(array $status): string => $status[0], $ticketStatus) + ['all' => 'Everything'] as $key => $label): ?><option value="<?= $key ?>" <?= $filters['status'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
        <select name="client_id" aria-label="Client"><option value="0">All clients</option><?php foreach ($clients as $client): ?><option value="<?= (int) $client['id'] ?>" <?= ($filters['client_id'] ?? '') === (string) $client['id'] ? 'selected' : '' ?>><?= e((string) $client['organization_name']) ?></option><?php endforeach; ?></select>
        <select name="staff" aria-label="Staff"><option value="">All staff</option><option value="none" <?= ($filters['staff'] ?? '') === 'none' ? 'selected' : '' ?>>Nobody assigned</option><?php foreach ($staffUsers as $person): ?><option value="<?= (int) $person['id'] ?>" <?= ($filters['staff'] ?? '') === (string) $person['id'] ? 'selected' : '' ?>><?= e((string) $person['name']) ?></option><?php endforeach; ?></select>
        <select name="priority" aria-label="Priority"><option value="">Any priority</option><?php foreach (WORK_TASK_PRIORITY as $key => [$label]): ?><option value="<?= $key ?>" <?= ($filters['priority'] ?? '') === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
        <button class="button tk-blue"><?= icon('filter') ?>Show</button>
        <?php if ($filters !== ['status' => 'active']): ?><a class="button secondary" href="<?= e($ticketUrl()) ?>">Clear</a><?php endif; ?>
        <a class="button tk-green tk-push" href="<?= e($ticketUrl(['mode' => 'new'])) ?>"><?= icon('plus') ?>New ticket</a>
    </form>

    <section class="mbw-card">
        <div class="att-scroll"><table class="tk-table">
            <thead><tr><th>Ticket</th><th>Client</th><th>Priority</th><th>Status</th><th>Staff</th><th>Opened</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($tickets as $t): [$statusLabel, $statusIcon, $statusColour] = $ticketStatus[$t['status']]; [$priorityLabel, $priorityColour] = WORK_TASK_PRIORITY[$t['priority']] ?? ['Normal', 'blue']; ?>
                    <tr>
                        <td><a href="<?= e($ticketUrl(['ticket_id' => $t['id']])) ?>"><b><?= e((string) $t['subject']) ?></b></a><small><?= e((string) $t['ticket_no']) ?><?= ($t['request_type'] ?? 'none') !== 'none' && isset($t['request_type']) ? ', ' . e($requestTypeLabels[$t['request_type']] ?? '') : '' ?></small></td>
                        <td><?= e((string) $t['organization_name']) ?></td>
                        <td><?= work_task_pill($priorityColour, $priorityLabel) ?></td>
                        <td><?= work_task_pill($statusColour, $statusLabel, $statusIcon) ?> <?= $replyPill($t) ?></td>
                        <td><?= $t['assigned_staff_name'] ? '<span class="tk-row">' . work_task_avatar((int) $t['assigned_staff_user_id'], (string) $t['assigned_staff_name']) . e((string) $t['assigned_staff_name']) . '</span>' : '<span class="tk-nobody">Nobody</span>' ?></td>
                        <td><?= e(app_date(substr((string) $t['created_at'], 0, 10))) ?></td>
                        <td><a class="tk-icon is-blue" href="<?= e($ticketUrl(['ticket_id' => $t['id']])) ?>" title="Open" aria-label="Open <?= e((string) $t['subject']) ?>"><?= icon('eye') ?></a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($tickets === []): ?><tr><td colspan="7" class="tk-empty">No tickets here.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <?php if ($totalPages > 1): ?><div class="tk-pages"><span><?= $totalTickets ?> tickets, page <?= $page ?> of <?= $totalPages ?></span><?php if ($page > 1): ?><a class="button secondary" href="<?= e($ticketUrl($filters + ['page' => $page - 1])) ?>">Previous</a><?php endif; ?><?php if ($page < $totalPages): ?><a class="button secondary" href="<?= e($ticketUrl($filters + ['page' => $page + 1])) ?>">Next</a><?php endif; ?></div><?php endif; ?>
    </section>

<?php else:
    [$statusLabel, $statusIcon, $statusColour] = $ticketStatus[$ticket['status']];
    [$priorityLabel, $priorityColour] = WORK_TASK_PRIORITY[$ticket['priority']] ?? ['Normal', 'blue'];
    $ticketIsOpen = in_array($ticket['status'], $openStatus, true);
    $ticketHidden = static fn(string $action): string => $ticketToken . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="ticket_id" value="' . $ticketId . '">';
    $ticketButton = static fn(string $status, string $label, string $buttonIcon, string $colour): string => '<form method="post">' . $ticketHidden('set_ticket_status') . '<input type="hidden" name="status" value="' . $status . '"><button class="button tk-' . $colour . '">' . icon($buttonIcon) . $label . '</button></form>';
    $ticketRequest = ($ticket['request_type'] ?? 'none') ?: 'none';
    $ticketMoney = static fn($amount): string => trim(site_currency_symbol()) . ' ' . number_format((float) $amount, 2);
    // A ticket opened with a file, or by us, already has its text as the first message.
    $ticketOpening = $ticketMessages === [] || trim((string) $ticketMessages[0]['body']) !== trim((string) $ticket['description']);
    $ticketTarget = '';
    if (!empty($ticket['target_task_id'])) {
        $targetStmt = db()->prepare('SELECT t.title, s.stage_name FROM client_tasks t LEFT JOIN task_stages s ON s.task_id = t.id AND s.id = ? WHERE t.id = ? AND t.company_id = ?');
        $targetStmt->execute([(int) ($ticket['target_stage_id'] ?? 0), (int) $ticket['target_task_id'], $companyId]);
        if ($target = $targetStmt->fetch(PDO::FETCH_ASSOC)) {
            $ticketTarget = $target['title'] . ($target['stage_name'] ? ', step ' . $target['stage_name'] : '');
        }
    }
?>
    <div class="tk-head">
        <a class="button secondary" href="<?= e($ticketUrl()) ?>">All tickets</a>
        <div class="tk-actions tk-push">
            <?php if ($ticketIsOpen && (int) $ticket['assigned_staff_user_id'] !== $userId && in_array($userId, array_map('intval', array_column($staffUsers, 'id')), true)): ?><form method="post"><?= $ticketHidden('take_ticket') ?><button class="button tk-violet"><?= icon('users') ?>Take it</button></form><?php endif; ?>
            <?php if ($ticketIsOpen): ?><?= $ticket['status'] === 'waiting_for_client' ? '' : $ticketButton('waiting_for_client', 'Wait for client', 'timesheets', 'amber') ?><?= $ticketButton('resolved', 'Resolve', 'check', 'green') ?>
            <?php else: ?><?= $ticketButton('in_progress', 'Open again', 'reconcile', 'blue') ?><?= $ticket['status'] === 'resolved' ? $ticketButton('closed', 'Close', 'close', 'gray') : '' ?><?php endif; ?>
        </div>
    </div>
    <section class="mbw-card tk-hero is-<?= $statusColour ?>">
        <span class="mbw-chip tone-blue"><?= icon('tickets') ?></span>
        <div>
            <h2><?= e((string) $ticket['subject']) ?></h2>
            <p><?= e((string) $ticket['organization_name']) ?></p>
            <div class="tk-row"><?= work_task_pill($statusColour, $statusLabel, $statusIcon) ?><?= work_task_pill($priorityColour, $priorityLabel . ' priority') ?><?= work_task_pill('gray', $categoryLabels[$ticket['category']] ?? (string) $ticket['category']) ?><?= $replyPill($ticket) ?></div>
        </div>
    </section>

    <div class="tk-detail">
        <div>
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-green"><?= icon('messages') ?></span>Conversation</h2>
                <div class="tk-talk">
                    <?php if ($ticketOpening): ?><article class="tk-say"><b><?= e((string) $ticket['organization_name']) ?></b><p><?= nl2br(e((string) $ticket['description'])) ?></p><small><?= e($when((string) $ticket['created_at'])) ?></small></article><?php endif; ?>
                    <?php foreach ($ticketMessages as $message): ?>
                        <article class="tk-say <?= $message['sender_role'] === 'customer' ? '' : 'is-ours' ?>"><b><?= e((string) $message['sender_name']) ?></b><p><?= nl2br(e((string) $message['body'])) ?></p><?php if ($message['attachment_path']): ?><a href="<?= e(url('attachment-download.php?type=ticket_message&id=' . (int) $message['id'])) ?>"><?= icon('download') ?><?= e((string) $message['attachment_name']) ?></a><?php endif; ?><small><?= e($when((string) $message['created_at'])) ?></small></article>
                    <?php endforeach; ?>
                </div>
                <form method="post" enctype="multipart/form-data" class="tk-reply"><?= $ticketHidden('reply_ticket') ?>
                    <label>Your reply<textarea name="body" rows="4" required></textarea></label>
                    <label><span>File <i>optional</i></span><input type="file" name="attachment"></label>
                    <div class="tk-row"><button class="button tk-blue"><?= icon('messages') ?>Send reply</button><button class="button tk-green" name="after" value="resolved"><?= icon('check') ?>Send and resolve</button></div>
                </form>
            </section>
        </div>
        <aside>
            <?php if ($ticketRequest !== 'none'): $decision = (string) ($ticket['decision_status'] ?? 'pending'); ?>
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-teal"><?= icon('invoices') ?></span><?= e($requestTypeLabels[$ticketRequest] ?? 'Request') ?></h2>
                <div class="tk-row"><?= work_task_pill($decisionColours[$decision] ?? 'gray', $requestDecisionLabels[$decision] ?? $decision) ?></div>
                <dl class="tk-sums">
                    <?php if ($ticketTarget !== ''): ?><div><dt>Task</dt><dd><?= e($ticketTarget) ?></dd></div><?php endif; ?>
                    <?php if (!empty($requestInvoice)): ?>
                        <div><dt>Invoice</dt><dd><a href="<?= e(url('admin/invoice.php?invoice_id=' . (int) $requestInvoice['id'])) ?>"><?= e((string) $requestInvoice['invoice_no']) ?></a></dd></div>
                        <div><dt>Invoice total</dt><dd><?= e($ticketMoney($requestInvoice['total_amount'])) ?></dd></div>
                        <?php if ((float) ($requestInvoice['discount_amount'] ?? 0) > 0): ?><div><dt>Discount already given</dt><dd><?= e($ticketMoney($requestInvoice['discount_amount'])) ?></dd></div><?php endif; ?>
                        <?php if (!empty($requestInvoice['due_on'])): ?><div><dt>Invoice due</dt><dd><?= e(app_date((string) $requestInvoice['due_on'])) ?></dd></div><?php endif; ?>
                    <?php endif; ?>
                    <?php if (!empty($ticket['requested_amount'])): ?><div><dt>Amount asked</dt><dd><?= e($ticketMoney($ticket['requested_amount'])) ?></dd></div><?php endif; ?>
                    <?php if (!empty($ticket['requested_percent'])): ?><div><dt>Percent asked</dt><dd><?= e((string) (float) $ticket['requested_percent']) ?>%</dd></div><?php endif; ?>
                    <?php if (!empty($ticket['requested_due_on'])): ?><div><dt>New due date asked</dt><dd><?= e(app_date((string) $ticket['requested_due_on'])) ?></dd></div><?php endif; ?>
                </dl>
                <?php if ($role === 'admin' && $decision !== 'approved'): ?>
                <form method="post" class="tk-reply"><?= $ticketHidden('process_ticket_request') ?>
                    <label>Amount<input type="number" name="approved_amount" min="0" step="0.01" value="<?= e((string) ($ticket['approved_amount'] ?? $ticket['requested_amount'] ?? '')) ?>"></label>
                    <label>Percent<input type="number" name="approved_percent" min="0" max="100" step="0.01" value="<?= e((string) ($ticket['approved_percent'] ?? $ticket['requested_percent'] ?? '')) ?>"></label>
                    <label>Due date<input type="date" name="approved_due_on" value="<?= e((string) ($ticket['approved_due_on'] ?? $ticket['requested_due_on'] ?? '')) ?>"></label>
                    <label><span>Note to the client <i>optional</i></span><textarea name="admin_note" rows="2"><?= e((string) ($ticket['admin_note'] ?? '')) ?></textarea></label>
                    <p>To offer other terms, change the figures and press Counter-offer.</p>
                    <div class="tk-row"><button class="button tk-green" name="decision" value="approved"><?= icon('check') ?>Approve</button><button class="button tk-blue" name="decision" value="negotiation"><?= icon('handshake') ?>Counter-offer</button><button class="button tk-soft-gray" name="decision" value="deferred"><?= icon('timesheets') ?>Later</button><button class="button tk-red" name="decision" value="rejected"><?= icon('close') ?>Reject</button></div>
                </form>
                <?php endif; ?>
            </section>
            <?php endif; ?>
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-purple"><?= icon('users') ?></span>Who and when</h2>
                <form method="post" class="tk-reply"><?= $ticketHidden('update_ticket') ?>
                    <label>Staff<select name="assigned_staff_user_id"><?= $ticketStaffOptions((int) $ticket['assigned_staff_user_id']) ?></select></label>
                    <label>Status<select name="status"><?php foreach ($ticketStatus as $key => [$label]): ?><option value="<?= $key ?>" <?= $ticket['status'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
                    <?php $ticketPriority((string) $ticket['priority']); ?>
                    <?php if ($hasTicketSla): ?><label><span>Reply by <i>optional</i></span><input type="datetime-local" name="sla_due_at" value="<?= e(!empty($ticket['sla_due_at']) ? date('Y-m-d\TH:i', strtotime((string) $ticket['sla_due_at'])) : '') ?>"></label><?php endif; ?>
                    <label><span>How it was solved <i>the client sees this</i></span><textarea name="resolution" rows="3"><?= e((string) ($ticket['resolution'] ?? '')) ?></textarea></label>
                    <button class="button tk-green"><?= icon('save') ?>Save</button>
                </form>
                <dl class="tk-sums">
                    <div><dt>Ticket number</dt><dd><?= e((string) $ticket['ticket_no']) ?></dd></div>
                    <div><dt>Opened</dt><dd><?= e($when((string) $ticket['created_at'])) ?></dd></div>
                    <?php if (!empty($ticket['resolved_at'])): ?><div><dt>Resolved</dt><dd><?= e($when((string) $ticket['resolved_at'])) ?></dd></div><?php endif; ?>
                </dl>
            </section>
        </aside>
    </div>
<?php endif; ?>
</div>
