/* Turn opt-in admin form cards into a consistent New/Edit modal editor.
   The button that opens one sits on the page's title line, so the list comes
   first. data-popup-label names the button, data-popup-open="1" opens the
   form at once (editing), data-popup-home is where closing an edit goes.
   Anything marked data-head-action is moved up to the title line as well. */
(function () {
    'use strict';
    function text(node) { return (node && node.textContent || '').replace(/\s+/g, ' ').trim(); }
    // The buttons at the right of the page's title line, made when missing.
    function headActions() {
        var line = document.querySelector('.admin-page-line');
        if (!line) { return null; }
        var box = line.querySelector('.page-head-actions');
        if (!box) {
            box = document.createElement('div');
            box.className = 'page-head-actions';
            line.appendChild(box);
        }
        return box;
    }
    function setup(card) {
        if (card.dataset.formPopupReady) { return; }
        card.dataset.formPopupReady = '1';
        if (!window.HTMLDialogElement) {
            // No <dialog> here. The stylesheet has already hidden this card
            // waiting for us, so leaving now would hide the form for good --
            // it stays in the page instead, which is what it was before
            // anybody thought of putting it in a popup.
            card.style.display = '';
            return;
        }
        var heading = card.querySelector('.mbw-card-head h2, .jw-card-head h2');
        var title = text(heading) || 'Editor';
        var dialog = document.createElement('dialog');
        dialog.className = 'jw-order-dialog';
        dialog.setAttribute('aria-label', title);
        dialog.hidden = true;
        card.parentNode.insertBefore(dialog, card);
        dialog.appendChild(card);
        // The stylesheet hides popup sources before this script moves them,
        // preventing a one-frame in-page flash on direct popup URLs. It hides
        // them with display, so this is what puts the card back on screen.
        card.style.display = '';
        var close = document.createElement('button');
        close.type = 'button'; close.className = 'button secondary'; close.textContent = 'Close';
        var head = card.querySelector('.mbw-card-head, .jw-card-head');
        if (head) { head.appendChild(close); }
        var launch = document.createElement('button');
        launch.type = 'button'; launch.className = 'button';
        launch.textContent = card.dataset.popupLabel || title;
        if (/^(new|add|create|quote|send|upload|ask)\b/i.test(launch.textContent)) {
            launch.insertAdjacentHTML('afterbegin', '<svg class="ui-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>');
        }
        var actions = headActions();
        if (actions) {
            actions.appendChild(launch);
        } else {
            // Some form workspaces make every direct button fill the row. A popup
            // launcher is an action, not a form submit row, so keep it compact.
            launch.style.cssText = 'width:max-content!important;display:inline-flex!important;flex:0 0 auto;align-self:flex-start;margin:0 0 14px;';
            dialog.parentNode.insertBefore(launch, dialog);
        }
        function openDialog() { if (dialog.open) { return; } dialog.hidden = false; dialog.showModal(); }
        function openForHash() {
            var wanted = window.location.hash.slice(1);
            if (wanted !== '' && (card.id === wanted || card.querySelector('#' + CSS.escape(wanted)))) { openDialog(); }
        }
        close.addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('close', function () {
            dialog.hidden = true;
            // A closed edit goes back to the plain list, not a page still holding it.
            if (card.dataset.popupOpen === '1' && card.dataset.popupHome) { window.location.href = card.dataset.popupHome; }
        });
        card.addEventListener('popup:open', openDialog);
        window.addEventListener('hashchange', openForHash);
        document.addEventListener('click', function (event) {
            var link = event.target.closest('a[href^="#"]');
            if (link && card.id !== '' && link.getAttribute('href') === '#' + card.id) { event.preventDefault(); openDialog(); }
        });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) { dialog.close(); } });
        launch.addEventListener('click', openDialog);
        if (card.dataset.popupOpen === '1' || card.querySelector('.field-error, .is-invalid')) { openDialog(); } else { openForHash(); }
    }
    // A small form inside a table row opens as a dialog: a table that scrolls
    // sideways cut it off. The form itself is moved, so it submits as before.
    function setupPop(details) {
        var form = details.querySelector('form'), summary = details.querySelector('summary');
        if (!form || !summary || !window.HTMLDialogElement) { return; }
        var dialog = document.createElement('dialog');
        dialog.className = 'tk-dialog pop-dialog';
        var heading = document.createElement('h2');
        heading.textContent = details.dataset.pop;
        form.removeAttribute('style');
        form.classList.remove('pr-adjust-form');
        var close = document.createElement('button');
        close.type = 'button'; close.className = 'button secondary'; close.textContent = 'Cancel';
        var row = document.createElement('div');
        row.className = 'tk-row';
        var submit = form.querySelector('button[type="submit"]');
        form.appendChild(row);
        if (submit) { submit.classList.add('button'); row.appendChild(submit); }
        row.appendChild(close);
        dialog.appendChild(heading);
        dialog.appendChild(form);
        document.body.appendChild(dialog);
        summary.addEventListener('click', function (event) { event.preventDefault(); dialog.showModal(); });
        close.addEventListener('click', function () { dialog.close(); });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) { dialog.close(); } });
    }
    function boot() {
        document.querySelectorAll('[data-head-action]').forEach(function (node) {
            var from = node.parentNode, actions = headActions();
            if (!actions) { return; }
            actions.appendChild(node);
            if (from.children.length === 0 && text(from) === '') { from.remove(); }
        });
        document.querySelectorAll('[data-form-popup]').forEach(setup);
        document.querySelectorAll('details[data-pop]').forEach(setupPop);
    }
    // This script is loaded at the foot of the document, so by the time it
    // runs the cards it is looking for have already been parsed. Waiting for
    // DOMContentLoaded on top of that only holds the form back further, and
    // the form is hidden until this runs.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
