/**
 * Cabine d'essayage : change les images du joueur et enregistre le choix.
 * Le premier affichage est fait par le serveur (app/kit.php).
 */
(function () {
    var openBtn = document.getElementById('kitOpenBtn');
    var dialog = document.getElementById('kitDialog');
    var player = document.getElementById('kitPlayer');
    if (!openBtn || !dialog || !player) return;

    var closeBtn = document.getElementById('kitDialogClose');
    var note = document.getElementById('kitSaveNote');
    var tabs = document.getElementById('kitTabs');
    var state = {};
    var timer = null;
    var changed = false;

    dialog.querySelectorAll('.kit-swatch.is-active').forEach(function (b) { state[b.dataset.kit] = b.dataset.kitId; });

    function say(key) { if (note) note.textContent = note.getAttribute('data-msg-' + key) || ''; }

    function layer(name) { return player.querySelector('[data-couche="' + name + '"]'); }

    function show(name, file) {
        var img = layer(name);
        var src = player.dataset.base + file + player.dataset.suffix;
        if (img.getAttribute('src') === src) return;
        // l'ancienne image reste jusqu'à ce que la nouvelle soit prête
        var next = new Image();
        img.dataset.attendu = src;
        next.onload = function () { if (img.dataset.attendu === src) img.src = src; };
        next.src = src;
    }

    function draw() {
        show('corps', 'corps-' + state.corps + '-' + state.teint);
        show('short', 'short-' + state.corps + '-' + state.shorts.replace('shorts_', ''));
        show('maillot', 'maillot-' + state.corps + '-' + (state.jersey || 'neutre'));
        show('cheveux', 'cheveux-' + state.corps + '-' + state.coiffe + '-' + state.cheveux);
        var on = dialog.querySelector('.kit-swatch--prop.is-active .kit-emoji');
        layer('objet').textContent = on ? on.textContent : '';
        layer('objet').classList.toggle('joueur-objet--sol', state.prop === 'prop_ball');
    }

    function save() {
        fetch((window.PRONO_API || 'api/') + 'kit_save', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                jersey: state.jersey || '', shorts: state.shorts || '', prop: state.prop || '',
                corps: state.corps, teint: state.teint, coiffe: state.coiffe, cheveux: state.cheveux,
                csrf_token: window.PRONO_CSRF || ''
            })
        }).then(function (r) { return r.json(); }).then(function (j) { say(j && j.ok ? 'saved' : 'error'); changed = true; })
            .catch(function () { say('error'); });
    }

    function onKey(e) { if (e.key === 'Escape') close(); }

    function close() {
        dialog.hidden = true;
        document.body.classList.remove('kit-dialog-open');
        document.removeEventListener('keydown', onKey);
        openBtn.focus();
        // le joueur de la page reprend la tenue choisie
        var page = document.querySelector('.look-stage .joueur');
        if (changed && page) page.innerHTML = player.innerHTML;
    }

    openBtn.addEventListener('click', function () {
        dialog.hidden = false;
        document.body.classList.add('kit-dialog-open');
        closeBtn.focus();
        document.addEventListener('keydown', onKey);
    });
    closeBtn.addEventListener('click', close);
    document.getElementById('kitDialogBackdrop').addEventListener('click', close);

    tabs.addEventListener('click', function (e) {
        var b = e.target.closest('.bets-tab');
        if (!b) return;
        tabs.querySelectorAll('.bets-tab').forEach(function (x) {
            x.classList.toggle('is-active', x === b);
            x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
        });
        dialog.querySelectorAll('.cabine-pane').forEach(function (p) { p.hidden = p.dataset.pane !== b.dataset.tab; });
    });

    dialog.addEventListener('click', function (e) {
        var b = e.target.closest('.kit-swatch');
        if (!b) return;
        if (b.dataset.kitLocked) {
            say('locked');
            return;
        }
        state[b.dataset.kit] = b.dataset.kitId;
        dialog.querySelectorAll('.kit-swatch--' + b.dataset.kit).forEach(function (x) {
            x.classList.toggle('is-active', x === b);
            x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
        });
        draw();
        say('saving');
        clearTimeout(timer);
        timer = setTimeout(save, 350);
    });
})();
