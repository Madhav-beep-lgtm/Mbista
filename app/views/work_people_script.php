<?php
declare(strict_types=1);

/** For work_task_people.php: one of the ticked people is the lead. */
?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-people]').forEach(function (list) {
        var lead = list.querySelector('[name=lead_staff_id]');
        var show = function () {
            var ticked = Array.from(list.querySelectorAll('input[type=checkbox]:checked')).map(function (box) { return box.value; });
            if (lead && ticked.indexOf(lead.value) < 0) { lead.value = ticked[0] || '0'; }
            list.querySelectorAll('[data-lead]').forEach(function (button) {
                button.hidden = ticked.indexOf(button.dataset.lead) < 0;
                button.classList.toggle('is-on', button.dataset.lead === lead.value);
                button.setAttribute('aria-pressed', button.dataset.lead === lead.value ? 'true' : 'false');
            });
        };
        list.addEventListener('change', show);
        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-lead]');
            if (button) { lead.value = button.dataset.lead; show(); }
        });
        show();
    });
});
</script>
