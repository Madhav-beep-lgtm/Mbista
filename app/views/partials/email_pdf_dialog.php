<?php
/**
 * "Email as PDF": a button with [data-email-pdf] opens this. It posts to the
 * Reports Centre, which makes the PDF and sends it. Expects $emailPdfAction
 * (the Reports Centre address of the report) and optionally $emailPdfReturn.
 * A client can send only to their own login email.
 */
$emailPdfUser = current_user();
$emailPdfOwn = (string) ($emailPdfUser['email'] ?? '');
$emailPdfClient = (string) ($emailPdfUser['role'] ?? '') === 'customer';
?>
<dialog id="emailPdfDialog" style="border:0;border-radius:18px;padding:22px 24px;width:min(430px,calc(100vw - 32px));box-shadow:0 24px 60px rgba(15,30,51,.28)">
    <form method="post" action="<?= e($emailPdfAction) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="email_report">
        <input type="hidden" name="return" value="<?= e($emailPdfReturn ?? '') ?>">
        <h3 style="margin:0 0 6px">Email as PDF</h3>
        <p class="frm-optional" style="margin:0 0 12px">The report is attached to the email. Anyone who gets the email can read it.</p>
        <label>Send to
            <input type="email" name="recipient" value="<?= e($emailPdfOwn) ?>" maxlength="190" required <?= $emailPdfClient ? 'readonly' : '' ?>>
        </label>
        <div class="actions" style="margin-top:16px">
            <button type="submit" class="button">Send PDF</button>
            <button type="button" class="button secondary" data-email-pdf-close>Cancel</button>
        </div>
    </form>
</dialog>
<script>
    (function () {
        var dialog = document.getElementById('emailPdfDialog');
        document.addEventListener('click', function (event) {
            if (event.target.closest('[data-email-pdf]')) { event.preventDefault(); dialog.showModal(); }
            if (event.target === dialog || event.target.closest('[data-email-pdf-close]')) { dialog.close(); }
        });
        dialog.querySelector('form').addEventListener('submit', function () {
            var send = this.querySelector('button[type="submit"]');
            setTimeout(function () { send.disabled = true; send.textContent = 'Sending…'; }, 0);
        });
    })();
</script>
