<?php
declare(strict_types=1);

/** Notes and files on one task. $notesTask: task id. $notesHidden: the form's hidden fields. $notesUser: who is looking. */
$notesAll = work_task_notes($notesTask);
?>
<section class="mbw-card tk-part" id="notes">
    <h2><span class="mbw-chip tone-blue"><?= icon('messages') ?></span>Notes and files<?php if ($notesAll !== []): ?> <i><?= count($notesAll) ?></i><?php endif; ?></h2>
    <?php if ($notesAll === []): ?><p>No notes yet. Only the office sees notes, not the client.</p><?php else: ?>
    <div class="tk-talk">
        <?php foreach ($notesAll as $note): ?>
            <article class="tk-say <?= (int) $note['user_id'] === $notesUser ? 'is-ours' : '' ?>"><b><?= e((string) ($note['name'] ?: 'Former staff')) ?></b><?php if ($note['body'] !== ''): ?><p><?= nl2br(e((string) $note['body'])) ?></p><?php endif; ?><?php if ($note['attachment_path']): ?><a href="<?= e(url('attachment-download.php?type=task_note&id=' . (int) $note['id'])) ?>"><?= icon('download') ?><?= e((string) $note['attachment_name']) ?></a><?php endif; ?><small><?= e(app_date(substr((string) $note['created_at'], 0, 10)) . ', ' . date('g:i A', strtotime((string) $note['created_at']))) ?></small></article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="tk-reply"><?= $notesHidden ?>
        <label>Write a note<textarea name="body" rows="3" placeholder="For example: waiting for the bank statement"></textarea></label>
        <label><span>File <i>optional, up to 10 MB</i></span><input type="file" name="attachment"></label>
        <button class="button tk-soft-blue"><?= icon('plus') ?>Add note</button>
    </form>
</section>
