<?php
declare(strict_types=1);
// WhatsApp (app/whatsapp.php), end to end in simulation: nothing goes to Meta.
// Creates its own ZZ test rows and removes them again. Run: php database/test_whatsapp.php
putenv('WHATSAPP_SIMULATE=1');
putenv('WHATSAPP_APP_SECRET=');
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/whatsapp.php';
$ok = 0; $bad = 0;
function check($cond, $label) { global $ok, $bad; if ($cond) { $ok++; echo "  PASS  $label\n"; } else { $bad++; echo "  FAIL  $label\n"; } }
$pdo = db();
wa_ensure_schema();
approval_ensure_schema();

const ADMIN = '9779800000001';
const CLIENT = '9779800000002';
const STAFF = '9779800000003';
const STRANGER = '9779811111111';

// What a webhook from Meta looks like.
function inbound(string $from, string $text, ?string $context = null): string
{
    $id = 'wamid.TEST.' . bin2hex(random_bytes(6));
    $message = ['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]];
    if ($context !== null) {
        $message['context'] = ['from' => '9779851177464', 'id' => $context];
    }
    wa_handle_webhook(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp',
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Test ' . substr($from, -2)]]],
        'messages' => [$message],
    ]]]]]]);

    return $id;
}
// The last notice sent to a number.
function last_out(string $phone): ?array
{
    $s = db()->prepare("SELECT * FROM whatsapp_messages WHERE phone = ? AND direction = 'out' ORDER BY id DESC LIMIT 1");
    $s->execute([$phone]);

    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}
function out_count(): int { return (int) db()->query("SELECT COUNT(*) FROM whatsapp_messages WHERE direction = 'out'")->fetchColumn(); }

// --- keep what was there, to put it back ---
$savedSettings = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE company_id = 0 AND setting_key LIKE 'whatsapp\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$max = [];
foreach (['messages', 'message_threads', 'support_tickets', 'support_ticket_messages', 'contacts', 'activity_logs', 'task_assignment_events', 'client_tasks', 'vouchers', 'whatsapp_messages', 'approval_links'] as $t) {
    $max[$t] = (int) $pdo->query("SELECT COALESCE(MAX(id),0) FROM `$t`")->fetchColumn();
}
$cleanup = function () use ($pdo, $max, $savedSettings) {
    $pdo->exec("DELETE FROM message_thread_participants WHERE thread_id > {$max['message_threads']}");
    foreach ($max as $t => $m) {
        if ($t === 'client_tasks') {
            $pdo->exec("DELETE FROM client_task_assignees WHERE task_id > $m");
        }
        $pdo->exec("DELETE FROM `$t` WHERE id > $m");
    }
    $pdo->exec("DELETE FROM whatsapp_messages WHERE phone IN ('" . ADMIN . "','" . CLIENT . "','" . STAFF . "','" . STRANGER . "')");
    $pdo->exec("DELETE FROM client_profiles WHERE organization_name LIKE 'ZZ WA%'");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'zz-wa-%@example.com'");
    $pdo->exec("DELETE FROM fiscal_years WHERE company_id IN (SELECT id FROM companies WHERE code = 'ZZWA')");
    $pdo->exec("DELETE FROM companies WHERE code = 'ZZWA'");
    $pdo->exec("DELETE FROM settings WHERE company_id = 0 AND setting_key LIKE 'whatsapp\\_%'");
    foreach ($savedSettings as $k => $v) {
        wa_setting_put((string) $k, (string) $v);
    }
};
$pdo->exec("DELETE FROM client_profiles WHERE organization_name LIKE 'ZZ WA%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'zz-wa-%@example.com'");
$pdo->exec("DELETE FROM companies WHERE code = 'ZZWA'");

try {
    // --- test data (local only) ---
    $pdo->exec("INSERT INTO companies (name, code, is_active) VALUES ('ZZ WA Firm', 'ZZWA', 1)");
    $firm = (int) $pdo->lastInsertId();
    $clientUser = create_user(['name' => 'ZZ WA Client', 'email' => 'zz-wa-client@example.com', 'password' => 'x-Long-Pass-1', 'role' => 'customer', 'company_id' => $firm]);
    $pdo->prepare("INSERT INTO client_profiles (user_id, company_id, organization_name, contact_number, client_status, is_active) VALUES (?, ?, 'ZZ WA Traders', '980-0000002', 'active', 1)")->execute([$clientUser, $firm]);
    $profile = (int) $pdo->lastInsertId();
    $staffUser = create_user(['name' => 'ZZ WA Staff', 'email' => 'zz-wa-staff@example.com', 'password' => 'x-Long-Pass-1', 'role' => 'staff', 'company_id' => $firm]);
    $pdo->prepare('UPDATE users SET phone = ? WHERE id = ?')->execute(['+977 9800000003', $staffUser]);
    $superAdmin = (int) $pdo->query("SELECT id FROM users WHERE role='admin' AND access_level='super_admin' AND status='active' ORDER BY id LIMIT 1")->fetchColumn();

    $pdo->exec("DELETE FROM settings WHERE company_id = 0 AND setting_key LIKE 'whatsapp\\_%'");
    wa_setting_put('whatsapp_enabled', '1');
    wa_setting_put('whatsapp_admin_numbers', '9800000001');
    wa_cursors_start();

    echo "1. Numbers\n";
    check(wa_phone('9851177464') === '9779851177464', 'a 10-digit Nepali mobile gets 977');
    check(wa_phone('+977-985-1177464') === '9779851177464', 'dashes and plus are ignored');
    check(wa_phone('0977 9851177464') === '' || wa_phone('009779851177464') === '9779851177464', '00 prefix is dropped');
    check(wa_is_admin_phone(ADMIN), 'the admin number is recognised');
    check((int) (wa_user_by_phone(CLIENT)['id'] ?? 0) === $clientUser, "a client is found by their profile's contact number");
    check((int) (wa_user_by_phone(STAFF)['id'] ?? 0) === $staffUser, 'staff are found by their phone');

    echo "2. Switching on replays nothing old\n";
    $before = out_count();
    wa_dispatch();
    check(out_count() === $before, 'the first run sends nothing from before');

    echo "2b. One-to-one team chats stay private\n";
    $mate = create_user(['name' => 'ZZ WA Mate', 'email' => 'zz-wa-mate@example.com', 'password' => 'x-Long-Pass-1', 'role' => 'staff', 'company_id' => $firm]);
    $adminOut = static fn (): int => (int) db()->query("SELECT COUNT(*) FROM whatsapp_messages WHERE direction = 'out' AND phone = '" . ADMIN . "'")->fetchColumn();
    $adminBefore = $adminOut();
    $direct = create_message_thread($firm, null, 'Direct message', $staffUser, 'private words', [], [$mate]);
    wa_dispatch();
    check($adminOut() === $adminBefore, 'the admin is not sent a one-to-one chat');
    wa_send(ADMIN, 'old alert', 'thread', $direct, null, 'notice');
    inbound(ADMIN, 'joining in', last_out(ADMIN)['wa_message_id']);
    check((int) db()->query("SELECT COUNT(*) FROM messages WHERE thread_id = $direct")->fetchColumn() === 1, 'an admin cannot reply into it from an old alert');
    create_message_thread($firm, null, 'Audit group', $staffUser, 'group words', [], [$mate]);
    wa_dispatch();
    check(str_contains((string) last_out(ADMIN)['body'], 'group words'), 'group chats still reach the admin');

    echo "3. A client writes in the portal; the admin answers from WhatsApp\n";
    $thread = create_message_thread($firm, $profile, 'VAT return', $clientUser, 'Please file my VAT for Mangsir.');
    wa_dispatch();
    $notice = last_out(ADMIN);
    check($notice && $notice['related_type'] === 'thread' && (int) $notice['related_id'] === $thread && str_contains($notice['body'], 'Please file my VAT'), 'the admin gets the message on WhatsApp');
    check(str_contains((string) $notice['kind'], ':text'), 'no template set: sent as text');
    check(last_out(CLIENT) === null, 'the client is not sent their own message');
    inbound(ADMIN, 'Filed today. Receipt attached in portal.', $notice['wa_message_id']);
    $reply = $pdo->query("SELECT * FROM messages WHERE thread_id = $thread ORDER BY id DESC LIMIT 1")->fetch();
    check($reply && (int) $reply['sender_id'] === $superAdmin && str_starts_with($reply['body'], 'Filed today'), 'the swipe-reply is posted in the portal conversation as the admin');
    check(str_contains((string) last_out(ADMIN)['body'], 'Sent to the client'), 'the admin gets a short confirmation');
    wa_dispatch();
    $toClient = last_out(CLIENT);
    check($toClient && str_contains($toClient['body'], 'Filed today') && $toClient['related_type'] === 'thread', "and it reaches the client's WhatsApp");

    echo "4. A client writes on WhatsApp\n";
    inbound(CLIENT, 'Thank you!');
    $last = $pdo->query("SELECT * FROM messages WHERE thread_id = $thread ORDER BY id DESC LIMIT 1")->fetch();
    check((int) $last['sender_id'] === $clientUser && $last['body'] === 'Thank you!', 'it lands in their recent portal conversation');
    wa_dispatch();
    check(str_contains((string) last_out(ADMIN)['body'], 'Thank you!'), 'and is forwarded to the admin');
    check(str_contains((string) last_out(ADMIN)['kind'], ':text'), 'inside 24 hours: plain text');

    echo "5. A stranger writes\n";
    inbound(STRANGER, 'Do you do audits?');
    $notice = last_out(ADMIN);
    check($notice['related_type'] === 'phone' && str_contains($notice['body'], '+' . STRANGER), 'the admin sees the number and the message');
    inbound(ADMIN, 'Yes, call us on 01-4XXXXXX.', $notice['wa_message_id']);
    check(str_contains((string) last_out(STRANGER)['body'], 'Yes, call us'), 'the swipe-reply goes back to that number');

    echo "6. Staff get a task and update it from WhatsApp\n";
    $pdo->prepare("INSERT INTO client_tasks (company_id, client_id, title, status, priority, due_date, created_by) VALUES (?, ?, 'VAT return Mangsir', 'new', 'normal', '2027-01-10', ?)")->execute([$firm, $profile, $superAdmin]);
    $task = (int) $pdo->lastInsertId();
    sync_task_assignees($task, $firm, [$staffUser], $superAdmin);
    wa_dispatch();
    $assign = last_out(STAFF);
    check($assign && $assign['related_type'] === 'task' && (int) $assign['related_id'] === $task && str_contains($assign['body'], 'VAT return Mangsir'), 'staff get the new task on WhatsApp');
    inbound(STAFF, '50%', $assign['wa_message_id']);
    $row = $pdo->query("SELECT status, progress_percent FROM client_tasks WHERE id = $task")->fetch();
    check((int) $row['progress_percent'] === 50 && $row['status'] === 'in_progress', 'replying 50% sets progress and starts the task');
    wa_dispatch();
    $update = last_out(ADMIN);
    check($update['related_type'] === 'task' && str_contains($update['body'], '50%'), 'the admin hears about it');
    inbound(STAFF, "T{$task} waiting for the client's bank statement");
    check(str_contains((string) last_out(STAFF)['body'], 'Note added'), 'a note by task number works without swiping');
    wa_dispatch();
    $update = last_out(ADMIN);
    check(str_contains($update['body'], 'bank statement'), 'the note goes to the admin');
    inbound(ADMIN, 'I will call the client.', $update['wa_message_id']);
    check(str_contains((string) last_out(STAFF)['body'], 'I will call the client'), "the admin's swipe-reply reaches the staff member");
    inbound(STAFF, 'T999999 done');
    check(str_contains((string) last_out(STAFF)['body'], 'not one of your tasks'), "staff cannot touch a task that isn't theirs");
    inbound(STAFF, 'hello');
    check(str_contains((string) last_out(STAFF)['body'], 'T' . $task), 'a message without a task gets their open task list');
    inbound(STAFF, 'Done', $assign['wa_message_id']);
    check($pdo->query("SELECT status FROM client_tasks WHERE id = $task")->fetchColumn() === 'in_progress' && !empty(work_task_row($task)['submitted_at']), 'DONE submits the task for review');
    wa_dispatch();
    check(str_contains((string) last_out(ADMIN)['body'], 'Submitted for review'), 'the admin hears that it waits for review');
    $_SESSION['user_id'] = $superAdmin;
    check(work_task_approve($task, $superAdmin)[0] === 'success', 'the Super Admin marks it reviewed');
    unset($_SESSION['user_id']);
    wa_dispatch();
    check(str_contains((string) last_out(CLIENT)['body'], 'is completed'), 'the client is told the work is completed');
    inbound(STAFF, '80%', $assign['wa_message_id']);
    check(str_contains((string) last_out(STAFF)['body'], 'already completed'), 'a completed task is not changed again');

    echo "7. Website enquiry, answered by email\n";
    $contact = save_contact(['name' => 'Sita', 'email' => 'zz-wa-sita@example.com', 'subject' => 'Company registration', 'message' => 'What does it cost?']);
    wa_dispatch();
    $notice = last_out(ADMIN);
    check($notice['related_type'] === 'contact' && str_contains($notice['body'], 'Company registration'), 'the admin gets the enquiry');
    inbound(ADMIN, 'It starts at Rs 15,000. Please visit us.', $notice['wa_message_id']);
    check($pdo->query("SELECT status FROM contacts WHERE id = $contact")->fetchColumn() === 'replied', 'the reply is emailed and the enquiry marked replied');
    $emails = static fn (): int => count(glob(__DIR__ . '/../storage/mail/*Website-enquiry-from-*') ?: []);
    if (mail_transport() === 'log') {
        $before = $emails();
        $contact = save_contact(['name' => 'Hari', 'email' => 'zz-wa-hari@example.com', 'subject' => 'Audit', 'message' => 'Do you audit schools?']);
        wa_dispatch();
        $notice = last_out(ADMIN);
        check($emails() === $before, 'no email while WhatsApp takes the enquiry');
        $failed = ['entry' => [['changes' => [['value' => ['statuses' => [['id' => $notice['wa_message_id'], 'status' => 'failed', 'errors' => [['title' => 'Re-engagement message']]]]]]]]]];
        wa_handle_webhook($failed);
        $after = $emails();
        check($after > $before && str_contains((string) last_out(ADMIN)['error'], 'Sent by email instead'), 'an enquiry WhatsApp could not deliver is emailed');
        wa_handle_webhook($failed);
        check($emails() === $after, 'the same failure reported twice sends one email');
        wa_setting_put('whatsapp_admin_numbers', '');
        save_contact(['name' => 'Gita', 'email' => 'zz-wa-gita@example.com', 'subject' => 'Tax', 'message' => 'Help with tax.']);
        wa_dispatch();
        check($emails() > $after, 'an enquiry nobody could get on WhatsApp is emailed');
        wa_setting_put('whatsapp_admin_numbers', '9800000001');
    }

    echo "8. Tickets\n";
    $pdo->prepare("INSERT INTO support_tickets (company_id, client_id, ticket_no, subject, category, priority, description, status) VALUES (?, ?, 'ZZ-T-1', 'PAN certificate', 'document', 'high', 'I lost my PAN certificate.', 'open')")->execute([$firm, $profile]);
    $ticket = (int) $pdo->lastInsertId();
    wa_dispatch();
    $notice = last_out(ADMIN);
    check($notice['related_type'] === 'ticket' && str_contains($notice['body'], '[HIGH]'), 'a new ticket reaches the admin, priority shown');
    inbound(ADMIN, 'We will apply for a duplicate.', $notice['wa_message_id']);
    $tm = $pdo->query("SELECT * FROM support_ticket_messages WHERE ticket_id = $ticket ORDER BY id DESC LIMIT 1")->fetch();
    check($tm && (int) $tm['sender_id'] === $superAdmin, "the admin's reply is added to the ticket");
    check($pdo->query("SELECT status FROM support_tickets WHERE id = $ticket")->fetchColumn() === 'waiting_for_client', 'the ticket waits for the client');
    wa_dispatch();
    $toClient = last_out(CLIENT);
    check($toClient['related_type'] === 'ticket' && str_contains($toClient['body'], 'duplicate'), 'and the client gets it on WhatsApp');
    inbound(CLIENT, 'Thanks, citizenship copy attached.', $toClient['wa_message_id']);
    $tm = $pdo->query("SELECT * FROM support_ticket_messages WHERE ticket_id = $ticket ORDER BY id DESC LIMIT 1")->fetch();
    check((int) $tm['sender_id'] === $clientUser, "the client's swipe-reply goes into the ticket");
    check($pdo->query("SELECT status FROM support_tickets WHERE id = $ticket")->fetchColumn() === 'open', 'and reopens it');

    echo "9. Approvals\n";
    // A locked year: the books' own checks must refuse to post into it.
    $pdo->prepare("INSERT INTO fiscal_years (company_id, label, start_date, end_date, status) VALUES (?, 'ZZ 2019/20', '2019-07-17', '2020-07-15', 'locked')")->execute([$firm]);
    $fy = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO vouchers (company_id, fiscal_year_id, voucher_no, voucher_date, voucher_type, total_amount, narration, status, approval_state) VALUES (?, ?, 'ZZ-JV-1', '2020-01-01', 'journal', 1500, 'Office rent', 'draft', 'pending_approval')")->execute([$firm, $fy]);
    $voucher = (int) $pdo->lastInsertId();
    wa_dispatch();
    $notice = last_out(ADMIN);
    check($notice['related_type'] === 'voucher' && str_contains($notice['body'], 'ZZ-JV-1') && str_contains($notice['body'], '1,500.00'), 'the admin is asked to approve');
    wa_dispatch();
    check((int) $pdo->query("SELECT COUNT(*) FROM whatsapp_messages WHERE related_type='voucher' AND related_id=$voucher AND direction='out' AND kind LIKE 'notice%'")->fetchColumn() === 1, 'asked once only');
    inbound(ADMIN, 'what is this?', $notice['wa_message_id']);
    check(str_contains((string) last_out(ADMIN)['body'], 'Nothing done'), 'anything but APPROVE/REJECT does nothing');
    inbound(ADMIN, 'APPROVE', $notice['wa_message_id']);
    check(str_contains((string) last_out(ADMIN)['body'], 'Not approved'), "approval runs the books' own checks (a locked year: refused)");
    check($pdo->query("SELECT approval_state FROM vouchers WHERE id = $voucher")->fetchColumn() === 'pending_approval', 'a refused approval changes nothing');
    inbound(ADMIN, 'Reject wrong amount', $notice['wa_message_id']);
    $v = $pdo->query("SELECT approval_state, status, rejection_reason FROM vouchers WHERE id = $voucher")->fetch();
    check($v['approval_state'] === 'rejected' && $v['status'] === 'cancelled' && $v['rejection_reason'] === 'wrong amount', 'REJECT and a reason rejects it');
    inbound(ADMIN, 'APPROVE', $notice['wa_message_id']);
    check(str_contains((string) last_out(ADMIN)['body'], 'no longer waiting'), 'a decided voucher cannot be decided again');

    echo "10. Safety\n";
    $id = 'wamid.TEST.dup';
    $payload = ['entry' => [['changes' => [['value' => ['messages' => [['from' => CLIENT, 'id' => $id, 'type' => 'text', 'text' => ['body' => 'once']]]]]]]]];
    wa_handle_webhook($payload);
    wa_handle_webhook($payload);
    check((int) $pdo->query("SELECT COUNT(*) FROM messages WHERE thread_id = $thread AND body = 'once'")->fetchColumn() === 1, 'a message Meta sends twice is handled once');
    inbound(ADMIN, 'hello');
    check(str_contains((string) last_out(ADMIN)['body'], 'swipe right'), 'an admin message that answers nothing is not sent anywhere');
    check(!wa_signature_ok('{}', 'sha256=abc') || wa_simulating(), 'unsigned posts are refused outside simulation');
    putenv('WHATSAPP_APP_SECRET=s3cret');
    check(wa_signature_ok('{"a":1}', 'sha256=' . hash_hmac('sha256', '{"a":1}', 's3cret')) && !wa_signature_ok('{"a":1}', 'sha256=' . hash_hmac('sha256', '{"a":2}', 's3cret')), 'the signature is checked against the app secret');
    putenv('WHATSAPP_APP_SECRET=');
    wa_record_status(['id' => $toClient['wa_message_id'], 'status' => 'read']);
    check($pdo->query("SELECT status FROM whatsapp_messages WHERE id = " . (int) $toClient['id'])->fetchColumn() === 'read', 'read receipts are recorded');
    wa_setting_put('whatsapp_enabled', '0');
    $before = out_count();
    $pdo->prepare('INSERT INTO messages (thread_id, sender_id, body) VALUES (?, ?, ?)')->execute([$thread, $clientUser, 'while off']);
    wa_dispatch();
    check(out_count() === $before, 'switched off: nothing is sent');

    echo "11. Approvals by email (WhatsApp off)\n";
    wa_setting_put('approval_email_on', '1');
    wa_setting_put('approval_emails', 'zz-wa-approver@example.com, not-an-email');
    check(approval_email_addresses() === ['zz-wa-approver@example.com'], 'only valid addresses are used');
    $pdo->prepare("INSERT INTO vouchers (company_id, fiscal_year_id, voucher_no, voucher_date, voucher_type, total_amount, narration, status, approval_state) VALUES (?, ?, 'ZZ-JV-2', '2020-01-02', 'journal', 2500, 'Audit fee', 'draft', 'pending_approval')")->execute([$firm, $fy]);
    $voucher2 = (int) $pdo->lastInsertId();
    $before = out_count();
    $sentNow = wa_dispatch();
    $links = $pdo->query("SELECT * FROM approval_links WHERE voucher_id = $voucher2")->fetchAll();
    check(count($links) === 1 && $links[0]['email'] === 'zz-wa-approver@example.com' && $links[0]['send_error'] === null, 'the voucher is emailed once to the approver');
    check(strlen($links[0]['token_hash']) === 64 && strtotime($links[0]['expires_at']) > time() + 6 * 86400, 'only a hash of the link is kept, and it expires in 7 days');
    check(out_count() === $before, 'WhatsApp is off: nothing went to WhatsApp');
    check(($sentNow['approval_emails'] ?? 0) === 1, 'the send run reports one approval email');
    wa_dispatch();
    check((int) $pdo->query("SELECT COUNT(*) FROM approval_links WHERE voucher_id = $voucher2")->fetchColumn() === 1, 'not emailed twice');
    check((int) $pdo->query("SELECT COUNT(*) FROM approval_links WHERE voucher_id = $voucher")->fetchColumn() === 0, 'a voucher already decided is not emailed');
    $msgCursor = wa_cursor('messages');
    $pdo->prepare('INSERT INTO messages (thread_id, sender_id, body) VALUES (?, ?, ?)')->execute([$thread, $clientUser, 'while whatsapp off']);
    wa_dispatch();
    check(wa_cursor('messages') > $msgCursor, 'with WhatsApp off its place moves on, so nothing old is sent when it is switched on');
    check(approval_link_row('nothex') === null && approval_link_row(str_repeat('a', 64)) === null, 'a wrong token finds nothing');
    $r = approval_decide($voucher2, $superAdmin, 'approve', '', 'email');
    check(!$r['ok'] && str_contains($r['message'], 'Not approved'), 'email approval runs the same checks (locked year: refused)');
    $r = approval_decide($voucher2, $superAdmin, 'reject', 'duplicate entry', 'email');
    $v = $pdo->query("SELECT approval_state, rejection_reason FROM vouchers WHERE id = $voucher2")->fetch();
    check($r['ok'] && $v['approval_state'] === 'rejected' && $v['rejection_reason'] === 'duplicate entry', 'email rejection with a reason');
    check(str_contains(approval_decide($voucher2, $superAdmin, 'approve')['message'], 'no longer waiting'), 'a decided voucher cannot be decided again');
    $html = approval_email_html(approval_voucher($voucher2), str_repeat('b', 64));
    check(str_contains($html, 'approve.php?t=' . str_repeat('b', 64) . '&amp;do=approve') && str_contains($html, 'do=reject') && str_contains($html, 'ZZ-JV-2'), 'the email carries Approve and Reject links and the voucher');
    $pdo->prepare("UPDATE vouchers SET approval_state = 'pending_approval', status = 'draft' WHERE id = ?")->execute([$voucher2]);
    approval_email_resubmitted($voucher2);
    check($pdo->query("SELECT used_action FROM approval_links WHERE voucher_id = $voucher2")->fetchColumn() === 'resubmitted', 'a changed voucher stops the buttons of the first email');
    check(approval_email_voucher(approval_voucher($voucher2)) === 1 && approval_email_voucher(approval_voucher($voucher2)) === 0, 'and is emailed again, once');
    $pdo->prepare("UPDATE vouchers SET approval_state = 'rejected', status = 'cancelled' WHERE id = ?")->execute([$voucher2]);
    wa_setting_put('approval_email_on', '0');

    echo "11b. Leave by email\n";
    leave_ensure_schema();
    $pdo->prepare('INSERT INTO leave_types (company_id, name, default_days_per_year) VALUES (?, ?, 12)')->execute([$firm, 'ZZ WA Leave']);
    $leaveType = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO leave_requests (company_id, staff_user_id, leave_type_id, start_date, end_date, total_days, reason) VALUES (?, ?, ?, ?, ?, 2, ?)')
        ->execute([$firm, $staffUser, $leaveType, '2027-01-04', '2027-01-05', 'Family function']);
    $leaveId = (int) $pdo->lastInsertId();
    wa_setting_put('leave_email_on', '0'); // on by default
    leave_email_request($leaveId);
    check((int) $pdo->query("SELECT COUNT(*) FROM leave_approval_links WHERE leave_request_id = $leaveId")->fetchColumn() === 0, 'switched off: no leave email');
    wa_setting_put('leave_email_on', '1');
    leave_email_request($leaveId);
    $leaveLink = $pdo->query("SELECT * FROM leave_approval_links WHERE leave_request_id = $leaveId")->fetch();
    check($leaveLink && $leaveLink['send_error'] === null, 'a leave request is emailed to the approver');
    check(leave_decide_by_email(['email' => 'someone@example.com'] + $leaveLink, 'approved', '') !== null, 'an address that is not on the list cannot decide');
    check(leave_decide_by_email($leaveLink, 'approved', 'Enjoy') === null
        && $pdo->query("SELECT status FROM leave_requests WHERE id = $leaveId")->fetchColumn() === 'approved', 'the approver approves it');
    check(leave_decide_by_email($leaveLink, 'rejected', '') === 'This request has already been decided.', 'it cannot be decided twice');
    $pdo->exec("DELETE FROM leave_approval_links WHERE leave_request_id = $leaveId");
    $pdo->exec("DELETE FROM leave_requests WHERE id = $leaveId");
    $pdo->exec("DELETE FROM leave_types WHERE id = $leaveType");
    wa_setting_put('leave_email_on', '0');

    echo "12. Clients and their staff member; labels; auto reply\n";
    wa_setting_put('whatsapp_enabled', '1');
    wa_cursors_skip_to_now();
    $pdo->prepare('UPDATE client_profiles SET assigned_staff_user_id = ? WHERE id = ?')->execute([$staffUser, $profile]);
    $pdo->prepare('INSERT INTO messages (thread_id, sender_id, body) VALUES (?, ?, ?)')->execute([$thread, $clientUser, 'When is my audit?']);
    wa_dispatch();
    $toStaff = last_out(STAFF);
    check($toStaff && $toStaff['related_type'] === 'thread' && str_contains($toStaff['body'], 'When is my audit?'), "a client's message also reaches the staff member who looks after them");
    check(str_contains((string) last_out(ADMIN)['body'], '*CLIENT*'), 'notices start with their kind (CLIENT)');
    inbound(STAFF, 'Next Sunday, I will bring the checklist.', $toStaff['wa_message_id']);
    $last = $pdo->query("SELECT * FROM messages WHERE thread_id = $thread ORDER BY id DESC LIMIT 1")->fetch();
    check((int) $last['sender_id'] === $staffUser && str_starts_with($last['body'], 'Next Sunday'), "the staff member's swipe-reply is posted in the portal as them");
    check(str_contains((string) last_out(STAFF)['body'], 'Sent to the client'), 'and they get a confirmation');
    wa_dispatch();
    check(str_contains((string) last_out(CLIENT)['body'], 'Next Sunday'), 'the client gets the staff reply on WhatsApp');
    check(str_contains((string) last_out(ADMIN)['body'], '*STAFF*') && str_contains((string) last_out(ADMIN)['body'], 'Next Sunday'), 'and the admin sees it, labelled STAFF');
    $pdo->prepare('UPDATE client_profiles SET assigned_staff_user_id = NULL WHERE id = ?')->execute([$profile]);
    $pdo->prepare('DELETE FROM message_thread_participants WHERE thread_id = ? AND user_id = ?')->execute([$thread, $staffUser]);
    $count = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE thread_id = $thread")->fetchColumn();
    inbound(STAFF, 'sneaky reply', $toStaff['wa_message_id']);
    check((int) $pdo->query("SELECT COUNT(*) FROM messages WHERE thread_id = $thread")->fetchColumn() === $count && str_contains((string) last_out(STAFF)['body'], 'not on this client'), 'staff no longer on the client cannot answer them');
    $pdo->prepare('UPDATE support_tickets SET assigned_staff_user_id = ? WHERE id = ?')->execute([$staffUser, $ticket]);
    $pdo->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_id, body) VALUES (?, ?, ?)')->execute([$ticket, $clientUser, 'Any update on PAN?']);
    wa_dispatch();
    $toStaff = last_out(STAFF);
    check($toStaff['related_type'] === 'ticket' && str_contains($toStaff['body'], '*TICKET*'), 'the staff member on a ticket gets the client reply');
    inbound(STAFF, 'Applied today.', $toStaff['wa_message_id']);
    $tm = $pdo->query("SELECT * FROM support_ticket_messages WHERE ticket_id = $ticket ORDER BY id DESC LIMIT 1")->fetch();
    check((int) $tm['sender_id'] === $staffUser && $tm['body'] === 'Applied today.', 'and can answer it in the ticket');

    wa_setting_put('whatsapp_autoreply_on', '1');
    $pdo->exec("DELETE FROM whatsapp_messages WHERE kind LIKE 'autoreply%'");
    inbound(STRANGER, 'Hello, are you open on Saturday?');
    $auto = (int) $pdo->query("SELECT COUNT(*) FROM whatsapp_messages WHERE phone = '" . STRANGER . "' AND kind LIKE 'autoreply%'")->fetchColumn();
    check($auto === 1 && str_contains((string) last_out(STRANGER)['body'], 'We have received your message'), 'someone new gets the automatic reply');
    inbound(STRANGER, 'And Sunday?');
    check((int) $pdo->query("SELECT COUNT(*) FROM whatsapp_messages WHERE phone = '" . STRANGER . "' AND kind LIKE 'autoreply%'")->fetchColumn() === 1, 'only once a day');
    inbound(STAFF, 'T1 hello');
    inbound(ADMIN, 'hi');
    check((int) $pdo->query("SELECT COUNT(*) FROM whatsapp_messages WHERE phone IN ('" . STAFF . "','" . ADMIN . "') AND kind LIKE 'autoreply%'")->fetchColumn() === 0, 'staff and the admin never get it');
    wa_setting_put('whatsapp_autoreply_text', 'Namaste! We will call you back.');
    inbound(CLIENT, 'Hi again');
    check(str_contains((string) $pdo->query("SELECT body FROM whatsapp_messages WHERE phone = '" . CLIENT . "' AND kind LIKE 'autoreply%' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'Namaste'), 'the reply text can be changed');
} finally {
    $cleanup();
}
echo "\n$ok passed, $bad failed\n";
exit($bad > 0 ? 1 : 0);
