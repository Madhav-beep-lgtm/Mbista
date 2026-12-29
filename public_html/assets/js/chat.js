/* Live Messages: new messages arrive by themselves, sending does not reload the
 * page, and @ tags a person. Used by the portal page and by the Messages app
 * (work site, /chat/). Without this file the page still works, by reloading. */
(function () {
    var app = document.querySelector('[data-chat-app]');
    if (!app || !window.fetch) { return; }
    var url = app.getAttribute('data-chat-live'), live = url !== null;
    var thread = Number(app.getAttribute('data-chat-thread')) || 0;
    var last = Number(app.getAttribute('data-chat-last')) || 0;
    var body = app.querySelector('[data-chat-body]');
    var composer = app.querySelector('[data-chat-composer]');
    var list = app.querySelector('.chat-list');

    // ---- sent, delivered, read ---------------------------------------------
    var receipts = {};
    try { receipts = JSON.parse(app.getAttribute('data-chat-receipts') || '{}') || {}; } catch (e) {}
    function paint() {
        app.querySelectorAll('.chat-tick').forEach(function (tick) {
            var at = tick.getAttribute('data-at');
            var read = receipts.read && receipts.read >= at, arrived = read || (receipts.delivered && receipts.delivered >= at);
            var word = read ? 'Read' : (arrived ? 'Delivered' : 'Sent');
            tick.classList.toggle('is-delivered', !!arrived);
            tick.classList.toggle('is-read', !!read);
            tick.title = word;
            tick.setAttribute('aria-label', word);
        });
    }
    paint();

    // ---- reply, edit, delete -----------------------------------------------
    var doing = composer && composer.querySelector('[data-chat-doing]');
    var box = composer && composer.querySelector('[data-chat-text]');
    var field = function (name, value) {
        var input = composer.querySelector('input[name="' + name + '"]');
        if (!input) { input = document.createElement('input'); input.type = 'hidden'; input.name = name; composer.appendChild(input); }
        input.value = value;
    };
    var editing = 0, usualAction = composer ? composer.querySelector('input[name="action"]').value : '', draft = '';
    function start(title, words) {
        doing.querySelector('b').textContent = title;
        doing.querySelector('span').textContent = words;
        doing.hidden = false;
        box.focus({ preventScroll: true });
    }
    function done(keepText) {
        if (!composer || !doing) { return; }
        if (editing && !keepText) { box.value = draft; }
        editing = 0;
        composer.classList.remove('is-editing');
        field('action', usualAction);
        field('reply_to', '');
        doing.hidden = true;
        box.dispatchEvent(new Event('input'));
    }
    function wordsOf(row) {
        var text = row.querySelector('.chat-text');
        return text ? text.innerText.replace(/\s+/g, ' ').trim().slice(0, 140) : '';
    }
    if (doing) { doing.querySelector('button').addEventListener('click', function () { done(false); }); }

    var menu = document.createElement('div');
    menu.className = 'chat-menu';
    menu.setAttribute('role', 'menu');
    menu.hidden = true;
    app.appendChild(menu);
    var opener = null;
    function shut(focus) {
        if (menu.hidden) { return; }
        menu.hidden = true;
        if (opener) { opener.removeAttribute('aria-expanded'); if (focus) { opener.focus(); } }
    }
    function remove(row, scope) {
        var both = row.hasAttribute('data-two') ? 'both of you' : 'everyone';
        if (!confirm(scope === 'all' ? 'Delete this message for ' + both + '?' : 'Delete this message for you only? The others will still see it.')) { return; }
        var data = new FormData();
        data.append('csrf_token', composer.querySelector('input[name="csrf_token"]').value);
        data.append('action', 'delete_message');
        data.append('message_id', row.getAttribute('data-id'));
        data.append('scope', scope);
        if (!live) {
            var form = document.createElement('form');
            form.method = 'post';
            data.forEach(function (value, name) { var i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = value; form.appendChild(i); });
            document.body.appendChild(form);
            form.submit();
            return;
        }
        complain(composer, '');
        post(composer, data).then(function () {
            if (scope === 'me') { row.remove(); }
            return ask().catch(function () {});
        }).catch(function (error) { complain(composer, error.message); });
    }
    function info(row) {
        var at = row.querySelector('.chat-tick').getAttribute('data-at');
        menu.textContent = '';
        receipts.people.forEach(function (p) {
            var line = document.createElement('p'), state = document.createElement('small');
            line.textContent = p.name;
            state.textContent = p.read >= at ? 'Read' : (p.delivered >= at ? 'Delivered' : 'Not delivered yet');
            line.appendChild(state);
            menu.appendChild(line);
        });
        place();
    }
    function place() {
        var b = opener.getBoundingClientRect();
        menu.style.left = Math.max(8, Math.min(b.right - menu.offsetWidth, window.innerWidth - menu.offsetWidth - 8)) + 'px';
        menu.style.top = Math.max(8, b.bottom + 4 + menu.offsetHeight > window.innerHeight ? b.top - menu.offsetHeight - 4 : b.bottom + 4) + 'px';
    }
    if (body && composer && doing) {
        body.addEventListener('click', function (event) {
            var quote = event.target.closest('[data-chat-quote]');
            if (quote) {
                event.preventDefault();
                var first = body.querySelector('.chat-msg[data-id="' + quote.getAttribute('data-chat-quote') + '"]');
                if (first) { first.scrollIntoView({ block: 'center', behavior: 'smooth' }); first.classList.add('is-found'); setTimeout(function () { first.classList.remove('is-found'); }, 1600); }
                return;
            }
            var button = event.target.closest('[data-chat-more]');
            if (!button) { return; }
            if (!menu.hidden && opener === button) { shut(); return; }
            shut();
            opener = button;
            var row = button.closest('.chat-msg'), can = row.getAttribute('data-can').split(' ');
            var actions = {
                reply: ['Reply', function () { done(false); field('reply_to', row.getAttribute('data-id')); start('Replying to ' + row.getAttribute('data-from'), wordsOf(row)); }],
                edit: ['Edit', function () {
                    done(false);
                    draft = box.value;
                    editing = Number(row.getAttribute('data-id'));
                    composer.classList.add('is-editing');
                    field('action', 'edit_message');
                    field('message_id', editing);
                    box.value = row.getAttribute('data-text');
                    start('Editing your message', wordsOf(row));
                    box.setSelectionRange(box.value.length, box.value.length);
                    box.dispatchEvent(new Event('input'));
                }],
                me: ['Delete for me', function () { remove(row, 'me'); }],
                all: [row.hasAttribute('data-two') ? 'Delete for both' : 'Delete for everyone', function () { remove(row, 'all'); }]
            };
            menu.textContent = '';
            var add = function (text, act, bad) {
                var item = document.createElement('button');
                item.type = 'button';
                item.setAttribute('role', 'menuitem');
                item.textContent = text;
                if (bad) { item.className = 'is-bad'; }
                item.addEventListener('click', act);
                menu.appendChild(item);
            };
            can.forEach(function (name) { add(actions[name][0], function () { shut(); actions[name][1](); }, name === 'me' || name === 'all'); });
            if (row.querySelector('.chat-tick') && receipts.people && receipts.people.length > 0) { add('Who has read it', function () { info(row); }); }
            menu.hidden = false;
            button.setAttribute('aria-expanded', 'true');
            place();
            menu.querySelector('button').focus({ preventScroll: true });
        });
        document.addEventListener('pointerdown', function (event) { if (!event.target.closest('.chat-menu, [data-chat-more]')) { shut(); } });
        body.addEventListener('scroll', function () { shut(); });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { if (!menu.hidden) { shut(true); } else if (!doing.hidden) { done(false); } return; }
            if (menu.hidden || (event.key !== 'ArrowDown' && event.key !== 'ArrowUp')) { return; }
            var items = Array.prototype.slice.call(menu.querySelectorAll('button')), at = items.indexOf(document.activeElement);
            if (items.length === 0) { return; }
            event.preventDefault();
            items[(at + (event.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
        });
    }
    if (!live) { return; }

    // ---- new messages ------------------------------------------------------
    var asking = null, again = false, timer = 0, lastTouch = Date.now();
    ['pointerdown', 'keydown'].forEach(function (name) { document.addEventListener(name, function () { lastTouch = Date.now(); }, true); });

    function atBottom() { return body.scrollHeight - body.scrollTop - body.clientHeight < 90; }
    function toBottom() { body.scrollTop = body.scrollHeight; }
    function show(data) {
        if (list && typeof data.list === 'string' && list.innerHTML !== data.list) {
            var at = list.scrollTop;
            list.innerHTML = data.list;
            list.scrollTop = at;
            var filter = app.querySelector('[data-chat-filter]');
            if (filter && filter.value !== '') { filter.dispatchEvent(new Event('input')); }
        }
        if (data.receipts) { receipts = data.receipts; }
        if (body && data.changed) {
            var fresh = document.createElement('div');
            fresh.innerHTML = data.changed;
            Array.prototype.slice.call(fresh.querySelectorAll('.chat-msg')).forEach(function (row) {
                var old = body.querySelector('.chat-msg[data-id="' + row.getAttribute('data-id') + '"]');
                if (!old || old.outerHTML === row.outerHTML) { return; }
                if (!old.classList.contains('is-first')) {
                    row.classList.remove('is-first');
                    var name = row.querySelector('.chat-sender');
                    if (name) { name.remove(); }
                }
                if (opener && old.contains(opener)) { shut(); }
                old.replaceWith(row);
            });
        }
        paint();
        if (!body || !data.messages || data.last <= last) { return; }
        var stick = atBottom();
        var box = document.createElement('div');
        box.innerHTML = data.messages;
        if (last === 0) { body.querySelectorAll('.chat-day').forEach(function (el) { el.remove(); }); }
        var waiting = body.querySelector('.chat-msg.is-waiting');
        while (box.firstElementChild) { body.insertBefore(box.firstElementChild, waiting); }
        last = data.last;
        paint();
        if (stick) { toBottom(); }
    }
    /** Asks once; a second request while one is running is asked right after it. */
    function ask() {
        if (asking) { again = true; return asking; }
        asking = fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'poll=1&thread_id=' + thread + '&after=' + last + (receipts.now ? '&since=' + encodeURIComponent(receipts.now) : ''), { headers: { 'X-Chat': '1' }, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { if (!r.ok || r.redirected) { throw new Error('signed out'); } return r.json(); })
            .then(show)
            .finally(function () {
                asking = null;
                if (again) { again = false; return ask().catch(function () {}); }
            });
        return asking;
    }
    // Every 5 seconds while the page is being used, slower when it is only left open.
    function plan() {
        clearTimeout(timer);
        if (document.hidden) { return; }
        timer = setTimeout(function () { ask().catch(function () {}).then(plan); }, Date.now() - lastTouch < 180000 ? 5000 : 20000);
    }
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) { clearTimeout(timer); return; }
        lastTouch = Date.now();
        ask().catch(function () {}).then(plan);
    });
    if (navigator.serviceWorker) {
        navigator.serviceWorker.addEventListener('message', function (event) { if (event.data === 'chat-new') { ask().catch(function () {}); } });
    }
    plan();

    // ---- sending -----------------------------------------------------------
    var queue = Promise.resolve(), waitingCount = 0;
    window.addEventListener('beforeunload', function (event) { if (waitingCount > 0) { event.preventDefault(); event.returnValue = ''; } });

    function post(form, data) {
        return fetch(url, { method: 'POST', body: data, headers: { 'X-Chat': '1' }, credentials: 'same-origin' }).then(function (r) {
            return r.text().then(function (text) {
                var answer = null;
                try { answer = JSON.parse(text); } catch (e) {}
                if (!answer) { throw new Error(r.redirected ? 'You are signed out. Open the page again and sign in.' : 'Not sent. Please try again.'); }
                if (!answer.ok) { throw new Error(answer.error || 'Not sent. Please try again.'); }
                return answer;
            });
        }, function () { throw new Error('No internet. The message was not sent.'); });
    }
    function complain(form, text) {
        var note = form.querySelector('.chat-error');
        if (!note) {
            note = document.createElement('p');
            note.className = 'chat-error';
            note.setAttribute('role', 'alert');
            form.insertBefore(note, form.firstChild);
        }
        note.textContent = text;
        note.hidden = text === '';
    }
    function bubble(text, file) {
        var row = document.createElement('div');
        row.className = 'chat-msg is-mine is-first is-waiting';
        var inner = document.createElement('div');
        inner.className = 'chat-bubble';
        var words = document.createElement('span');
        words.className = 'chat-text';
        words.style.whiteSpace = 'pre-line';
        words.textContent = (file ? '📎 ' + file + '\n' : '') + text;
        var time = document.createElement('span');
        time.className = 'chat-time';
        time.textContent = 'Sending…';
        inner.appendChild(words);
        inner.appendChild(time);
        row.appendChild(inner);
        body.appendChild(row);
        toBottom();
        return row;
    }
    // Before the page's own handler (main.js), which would lock the button until a reload.
    app.addEventListener('submit', function (event) {
        var form = event.target;
        if ((form.getAttribute('method') || '').toLowerCase() !== 'post' || form.hasAttribute('data-chat-plain')) { return; }
        event.preventDefault();
        event.stopPropagation();
        if (form.dataset.busy === '1') { return; }
        var data = new FormData(form);
        complain(form, '');
        if (form !== composer || !thread) {
            // The first message of a new chat: send it, then open the chat.
            var button = form.querySelector('button[type="submit"]');
            form.dataset.busy = '1';
            button.disabled = true;
            post(form, data).then(function (answer) { location.href = answer.go; }).catch(function (error) {
                form.dataset.busy = '';
                button.disabled = false;
                complain(form, error.message);
            });
            return;
        }
        var text = composer.querySelector('[data-chat-text]'), file = composer.querySelector('[data-chat-file]');
        var words = text.value.trim();
        if (words === '') { return; }
        if (editing) {
            form.dataset.busy = '1';
            post(composer, data).then(function () {
                box.value = draft;
                done(true);
                return ask().catch(function () {});
            }).catch(function (error) { complain(composer, error.message); }).then(function () { form.dataset.busy = ''; });
            return;
        }
        var answering = data.get('reply_to') || '', quoted = [doing.querySelector('b').textContent, doing.querySelector('span').textContent];
        done(true);
        var row = bubble(words, file && file.files[0] ? file.files[0].name : '');
        text.value = '';
        text.dispatchEvent(new Event('input'));
        if (file) { file.value = ''; file.dispatchEvent(new Event('change')); }
        text.focus({ preventScroll: true });
        waitingCount++;
        queue = queue.then(function () { return post(composer, data); }).then(function () {
            waitingCount--;
            return ask().catch(function () {}).then(function () { return ask(); }).then(function () { row.remove(); toBottom(); }, function () { row.querySelector('.chat-time').textContent = 'Sent'; });
        }).catch(function (error) {
            waitingCount--;
            row.remove();
            complain(composer, error.message);
            // Give the words back, before anything typed since.
            text.value = words + (text.value !== '' ? '\n' + text.value : '');
            if (answering !== '' && !editing) { field('reply_to', answering); start(quoted[0], quoted[1]); }
            text.dispatchEvent(new Event('input'));
        });
    }, true);

    // ---- tagging a person with @ -------------------------------------------
    var people = [];
    try { people = JSON.parse((composer && composer.getAttribute('data-chat-people')) || '[]'); } catch (e) {}
    if (people.length > 0) { (function () {
        var menu = document.createElement('div');
        menu.className = 'chat-at-menu';
        menu.setAttribute('role', 'listbox');
        menu.setAttribute('aria-label', 'Tag a person');
        menu.hidden = true;
        composer.appendChild(menu);
        var chosen = 0, start = -1;

        var close = function () { menu.hidden = true; start = -1; };
        var insert = function (name, from) {
            var caret = box.selectionStart, before = box.value.slice(0, from), after = box.value.slice(caret);
            if (before !== '' && !/\s$/.test(before)) { before += ' '; }
            box.value = before + '@' + name + ' ' + after.replace(/^ /, '');
            var at = before.length + name.length + 2;
            box.focus({ preventScroll: true });
            box.setSelectionRange(at, at);
            close();
            box.dispatchEvent(new Event('input'));
        };
        var mark = function () {
            Array.prototype.forEach.call(menu.children, function (el, i) { el.setAttribute('aria-selected', i === chosen ? 'true' : 'false'); if (i === chosen) { el.scrollIntoView({ block: 'nearest' }); } });
        };
        var look = function () {
            var typed = box.value.slice(0, box.selectionStart).match(/(?:^|\s)@([^@\n]{0,40})$/);
            var word = typed ? typed[1].toLowerCase() : '';
            var found = typed ? people.filter(function (name) { name = name.toLowerCase(); return name.indexOf(word) === 0 || name.indexOf(' ' + word) >= 0; }) : [];
            if (found.length === 0) { close(); return; }
            start = box.selectionStart - typed[1].length - 1;
            chosen = 0;
            menu.textContent = '';
            found.forEach(function (name) {
                var item = document.createElement('button');
                item.type = 'button';
                item.setAttribute('role', 'option');
                item.textContent = name;
                // Not "click": the box must keep the cursor and the phone its keyboard.
                item.addEventListener('pointerdown', function (event) { event.preventDefault(); });
                item.addEventListener('click', function () { insert(name, start); });
                menu.appendChild(item);
            });
            menu.hidden = false;
            mark();
        };
        box.addEventListener('input', look);
        box.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== box) { close(); } }, 200); });
        // First, or Enter would send the message instead of choosing the name.
        composer.addEventListener('keydown', function (event) {
            if (menu.hidden || event.target !== box) { return; }
            var count = menu.children.length;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { chosen = (chosen + (event.key === 'ArrowDown' ? 1 : count - 1)) % count; mark(); }
            else if (event.key === 'Enter' || event.key === 'Tab') { insert(menu.children[chosen].textContent, start); }
            else if (event.key === 'Escape') { close(); }
            else { return; }
            event.preventDefault();
            event.stopPropagation();
        }, true);
        var button = composer.querySelector('[data-chat-tag]');
        button.addEventListener('pointerdown', function (event) { event.preventDefault(); });
        button.addEventListener('click', function () {
            if (!menu.hidden) { close(); return; }
            var at = document.activeElement === box ? box.selectionStart : box.value.length;
            var before = box.value.slice(0, at);
            box.value = before + (before !== '' && !/\s$/.test(before) ? ' ' : '') + '@' + box.value.slice(at);
            at = before.length + (before !== '' && !/\s$/.test(before) ? 2 : 1);
            box.focus({ preventScroll: true });
            box.setSelectionRange(at, at);
            box.dispatchEvent(new Event('input'));
        });
        // A press on a name in the chat tags that person.
        app.classList.add('can-tag');
        body.addEventListener('click', function (event) {
            var name = event.target.closest('.chat-sender, .chat-at');
            if (!name) { return; }
            name = name.textContent.replace(/^@/, '').trim().toLowerCase();
            people.forEach(function (person) { if (person.toLowerCase() === name) { insert(person, box.selectionStart); } });
        });
    })(); }

    // ---- the app on a phone: keep the typing box above the keyboard ----------
    if (app.closest('.chat-standalone') && window.visualViewport) {
        var fit = function () {
            document.documentElement.style.setProperty('--chat-h', window.visualViewport.height + 'px');
            window.scrollTo(0, 0);
            if (body && document.activeElement && document.activeElement.hasAttribute('data-chat-text')) { toBottom(); }
        };
        window.visualViewport.addEventListener('resize', fit);
        fit();
    }
})();
