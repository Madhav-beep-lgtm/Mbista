<?php
declare(strict_types=1);

/**
 * Step rows: add, remove, and fill from a ready list. Expects #tkSteps with one
 * row, #tkAddStep and, if there are lists, #tkStepList. $stepLists: work_step_lists().
 */
?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var steps = document.getElementById('tkSteps'), add = document.getElementById('tkAddStep'), pick = document.getElementById('tkStepList');
    if (!steps || !add) { return; }
    var lists = <?= json_encode(array_column(array_map(static fn(array $list): array => ['id' => (int) $list['id'], 'steps' => work_steps_decode($list['steps'])], $stepLists), 'steps', 'id') ?: new stdClass(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    var blank = steps.firstElementChild.cloneNode(true);
    blank.querySelectorAll('input').forEach(function (input) { input.value = ''; input.removeAttribute('value'); });
    var row = function (name, fee) {
        var made = blank.cloneNode(true), boxes = made.querySelectorAll('input');
        boxes[0].value = name || '';
        boxes[1].value = fee > 0 ? fee : '';
        steps.appendChild(made);
        return boxes[0];
    };
    add.addEventListener('click', function () { row('', 0).focus(); });
    steps.addEventListener('click', function (event) {
        var button = event.target.closest('[data-step-remove]');
        if (!button) { return; }
        if (steps.children.length > 1) { button.closest('.tk-step-row').remove(); return; }
        button.closest('.tk-step-row').querySelectorAll('input').forEach(function (input) { input.value = ''; });
    });
    if (pick) {
        pick.addEventListener('change', function () {
            var list = lists[pick.value];
            if (!list) { return; }
            Array.from(steps.children).forEach(function (r) { if (r.querySelector('input').value.trim() === '') { r.remove(); } });
            list.forEach(function (step) { row(step[0], step[1]); });
            pick.value = '';
        });
    }
});
</script>
