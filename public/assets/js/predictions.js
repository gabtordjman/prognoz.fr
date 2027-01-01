/**
 * Pronostics - brouillon local + validation explicite en base.
 */
(function () {
    var STORAGE_KEY = 'prognoz_draft_ticket';
    var apiBase = window.PRONO_API || 'api/';
    var markets = window.PRONO_MARKETS || {};
    var validated = window.PRONO_VALIDATED || {};

    function i18n(key, replace) {
        if (typeof window.t === 'function') return window.t(key, replace || {});
        var dict = window.PRONO_I18N || {};
        var text = dict[key] || key;
        if (replace) {
            Object.keys(replace).forEach(function (k) {
                text = text.split('{' + k + '}').join(String(replace[k]));
            });
        }
        return text;
    }

    function apiUrl(name) {
        name = String(name || '').replace(/^\//, '');
        name = name.replace(/\.php(?=\?|$)/i, '');
        return apiBase + name;
    }

    function closestEl(el, sel) {
        if (window.prognozClosest) {
            return window.prognozClosest(el, sel);
        }
        if (!el) {
            return null;
        }
        if (el.nodeType === 3) {
            el = el.parentElement || el.parentNode;
        }
        return el && el.closest ? el.closest(sel) : null;
    }

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    function pickLabel(meta, reponse) {
        if (meta.type === 'score_exact') return i18n('js.score_prefix') + ' ' + reponse;
        if (meta.type === 'buteur') return reponse;
        if (meta.type === 'fav_team') {
            var m = String(reponse || '').match(/^([WL]):(.+)$/);
            if (m) {
                return m[1] === 'L'
                    ? i18n('js.fav_lose_team', { team: m[2] })
                    : i18n('js.fav_win_team', { team: m[2] });
            }
            return reponse === 'L' ? i18n('js.fav_lose') : i18n('js.fav_win');
        }
        var choice = findChoice(meta, reponse);
        if (choice && meta.type !== '1x2') return choice[1];
        if (reponse === '1') return meta.home;
        if (reponse === '2') return meta.away;
        return i18n('js.draw');
    }

    /* ---------- Cotes : mêmes règles que app/paris.php, qui a le dernier mot ---------- */
    var goals = window.PRONO_GOALS || {};
    var TICKET_MAX = 100;
    var MATCHS_MAX = 8;

    function findChoice(meta, reponse) {
        var list = (meta && meta.choices) || [];
        for (var i = 0; i < list.length; i++) {
            if (list[i][0] === reponse) return list[i];
        }
        return null;
    }

    function poisson(mean, k) {
        var p = Math.exp(-mean);
        for (var i = 1; i <= k; i++) p *= mean / i;
        return p;
    }

    function coteOf(meta, reponse) {
        var c = findChoice(meta, reponse);
        if (c) return c[2];
        var g = goals[String(meta.match)];
        var s = String(reponse || '').match(/^(\d+)-(\d+)$/);
        if (meta.type !== 'score_exact' || !g || !s) return null;
        var p = poisson(g[0], +s[1]) * poisson(g[1], +s[2]);
        return Math.round(Math.max(1.05, Math.min(40, 1 / Math.max(0.001, p))) * 100) / 100;
    }

    function coteText(c) {
        var s = c >= 1000 ? String(Math.round(c)) : c.toFixed(2);
        return (window.PRONO_LANG || 'fr') === 'fr' ? s.replace('.', ',') : s;
    }

    function ticketPoints(cotes, need) {
        var s = [1], k;
        for (k = 1; k <= need; k++) s[k] = 0;
        cotes.forEach(function (c) { for (k = need; k >= 1; k--) s[k] += s[k - 1] * c; });
        var combos = 1;
        for (k = 0; k < need; k++) combos = combos * (cotes.length - k) / (k + 1);
        return Math.max(1, Math.min(TICKET_MAX, Math.round(s[need] / combos * cotes.length)));
    }

    /* ---------- Mode du ticket ---------- */
    var mode = 'simple';
    var need = 0;
    try { mode = sessionStorage.getItem('prognoz_ticket_mode') || 'simple'; } catch (e) { /* ignore */ }
    if (['simple', 'combine', 'multiple'].indexOf(mode) < 0) mode = 'simple';

    /** Ce qui empêche de valider ce ticket dans ce mode, ou ''. */
    function ticketProblem(ticket) {
        if (mode === 'simple') return '';
        var seen = {}, clash = false, alone = '';
        ticket.forEach(function (i) {
            i.clash = !!seen[i.match];
            if (i.clash) clash = true;
            seen[i.match] = true;
            if (i.cote === null) { i.clash = true; alone = i.market_label; }
        });
        if (alone) return i18n('ticket.simple_only', { type: alone });
        if (clash) return i18n('ticket.one_per_match');
        if (mode === 'combine' && (ticket.length < 2 || ticket.length > MATCHS_MAX)) return i18n('ticket.need_two', { max: MATCHS_MAX });
        if (mode === 'multiple' && (ticket.length < 3 || ticket.length > MATCHS_MAX)) return i18n('ticket.need_three', { max: MATCHS_MAX });
        return '';
    }

    function buildTicketItem(marketId, reponse, isValidated) {
        var meta = markets[String(marketId)];
        if (!meta) return null;
        return {
            market_id: marketId,
            reponse: reponse,
            competition: meta.competition,
            home: meta.home,
            away: meta.away,
            market_type: meta.type,
            market_label: meta.label,
            pick_label: pickLabel(meta, reponse),
            match: meta.match,
            cote: coteOf(meta, reponse),
            points: coteOf(meta, reponse) === null ? meta.points : Math.max(1, Math.round(coteOf(meta, reponse))),
            validated: !!isValidated
        };
    }

    function loadDraftPicks() {
        try {
            var raw = localStorage.getItem(STORAGE_KEY);
            if (!raw) {
                raw = localStorage.getItem('prognoz_guest_ticket');
                if (raw) {
                    localStorage.setItem(STORAGE_KEY, raw);
                    localStorage.removeItem('prognoz_guest_ticket');
                }
            }
            if (!raw) return {};
            var data = JSON.parse(raw);
            return data && typeof data === 'object' ? data : {};
        } catch (e) {
            return {};
        }
    }

    function saveDraftPicks(picks) {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(picks));
    }

    function clearDraftPicks() {
        localStorage.removeItem(STORAGE_KEY);
    }

    function isValidatedMarket(marketId) {
        return Object.prototype.hasOwnProperty.call(validated, String(marketId));
    }

    function draftPicksToTicket(picks) {
        var ticket = [];
        Object.keys(picks).forEach(function (k) {
            var marketId = parseInt(k, 10);
            if (isValidatedMarket(marketId)) {
                return;
            }
            var item = buildTicketItem(marketId, picks[k].reponse, false);
            if (item) ticket.push(item);
        });
        return ticket;
    }

    function draftTicket() {
        return draftPicksToTicket(loadDraftPicks());
    }

    function ticketGain(ticket) {
        var g = 0;
        ticket.forEach(function (i) { g += i.points || 0; });
        return g;
    }

    function draftCount() {
        var picks = loadDraftPicks();
        var n = 0;
        Object.keys(picks).forEach(function (k) {
            if (!isValidatedMarket(parseInt(k, 10))) n++;
        });
        return n;
    }

    var mobileMq = window.matchMedia('(max-width: 768px)');

    function isMobileTicket() {
        return mobileMq.matches;
    }

    function updateMobileTicketSpace() {
        if (!isMobileTicket()) return;
        var panel = document.getElementById('pronosTicket');
        if (!panel) return;
        var rect = panel.getBoundingClientRect();
        var viewportH = window.innerHeight || document.documentElement.clientHeight;
        var visibleBottom = Math.min(rect.bottom, viewportH);
        var visibleTop = Math.max(rect.top, 0);
        var visibleHeight = Math.max(0, visibleBottom - visibleTop);
        document.documentElement.style.setProperty(
            '--ticket-mobile-space',
            Math.ceil(visibleHeight + 14) + 'px'
        );
    }

    function setTicketCollapsed(collapsed, persist) {
        var panel = document.getElementById('pronosTicket');
        if (!panel || !isMobileTicket()) return;
        panel.classList.toggle('is-collapsed', collapsed);
        var handle = document.getElementById('ticketMobileHandle');
        if (handle) handle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        if (persist !== false) {
            try {
                sessionStorage.setItem('prognoz_ticket_collapsed', collapsed ? '1' : '0');
            } catch (e) { /* ignore */ }
        }
        updateMobileTicketSpace();
    }

    function observeMobileTicketHeight() {
        var panel = document.getElementById('pronosTicket');
        if (!panel || typeof ResizeObserver === 'undefined') return;
        var ro = new ResizeObserver(function () {
            if (isMobileTicket()) {
                updateMobileTicketSpace();
            }
        });
        ro.observe(panel);
    }

    function expandMobileTicket() {
        setTicketCollapsed(false);
    }

    function initMobileTicket() {
        var panel = document.getElementById('pronosTicket');
        var handle = document.getElementById('ticketMobileHandle');
        var head = document.getElementById('ticketHead');
        if (!panel) return;

        function toggleCollapsed() {
            setTicketCollapsed(!panel.classList.contains('is-collapsed'));
        }

        if (handle) {
            handle.addEventListener('click', toggleCollapsed);
        }
        if (head) {
            head.addEventListener('click', function (e) {
                if (closestEl(e.target, '#ticketCount')) return;
                toggleCollapsed();
            });
        }

        panel.addEventListener('transitionend', function (e) {
            if (e.propertyName === 'transform') {
                updateMobileTicketSpace();
            }
        });

        try {
            if (isMobileTicket()) {
                var stored = sessionStorage.getItem('prognoz_ticket_collapsed');
                if (stored === '0') {
                    setTicketCollapsed(false, false);
                } else {
                    setTicketCollapsed(true, false);
                }
            } else {
                panel.classList.remove('is-collapsed', 'is-dragging');
                document.documentElement.style.removeProperty('--ticket-mobile-space');
            }
        } catch (e) { /* ignore */ }

        var touchStartY = 0;
        var touchDelta = 0;
        var dragging = false;

        panel.addEventListener('touchstart', function (e) {
            if (!isMobileTicket()) return;
            touchStartY = e.touches[0].clientY;
            touchDelta = 0;
            dragging = true;
            panel.classList.add('is-dragging');
        }, { passive: true });

        panel.addEventListener('touchmove', function (e) {
            if (!dragging || !isMobileTicket()) return;
            touchDelta = e.touches[0].clientY - touchStartY;
        }, { passive: true });

        panel.addEventListener('touchend', function () {
            if (!dragging) return;
            dragging = false;
            panel.classList.remove('is-dragging');
            if (touchDelta > 50) {
                setTicketCollapsed(true);
            } else if (touchDelta < -50) {
                setTicketCollapsed(false);
            }
            touchDelta = 0;
        });

        if (typeof mobileMq.addEventListener === 'function') {
            mobileMq.addEventListener('change', function () {
                if (!mobileMq.matches) {
                    panel.classList.remove('is-collapsed', 'is-dragging');
                    document.documentElement.style.removeProperty('--ticket-mobile-space');
                } else {
                    updateMobileTicketSpace();
                }
            });
        }

        observeMobileTicketHeight();
    }

    function showFlash(msg, ok) {
        var el = document.getElementById('ticketFlash');
        if (!el) return;
        el.textContent = msg;
        el.hidden = false;
        el.classList.toggle('ticket-flash-ok', !!ok);
        el.classList.toggle('ticket-flash-err', !ok);
    }

    function playTicketStamp(done) {
        var slip = document.getElementById('pronosTicket');
        var finish = typeof done === 'function' ? done : function () {};
        var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!slip) {
            finish();
            return Promise.resolve();
        }
        if (isMobileTicket()) {
            expandMobileTicket();
        }
        slip.classList.remove('is-stamping');
        void slip.offsetWidth;
        slip.classList.add('is-stamping');
        return new Promise(function (resolve) {
            window.setTimeout(function () {
                slip.classList.remove('is-stamping');
                finish();
                resolve();
            }, reduced ? 80 : 850);
        });
    }

    function renderModes(ticket, problem) {
        var modes = document.getElementById('ticketModes');
        var help = document.getElementById('ticketHelp');
        var needEl = document.getElementById('ticketNeed');
        if (!modes) return;
        modes.hidden = ticket.length === 0;
        modes.querySelectorAll('.tmode').forEach(function (b) {
            b.classList.toggle('is-active', b.dataset.mode === mode);
            b.setAttribute('aria-pressed', b.dataset.mode === mode ? 'true' : 'false');
        });
        help.hidden = ticket.length === 0;
        help.textContent = problem || i18n('ticket.help_' + mode);
        help.classList.toggle('is-problem', !!problem);
        var n = ticket.length;
        needEl.hidden = mode !== 'multiple' || n < 3;
        if (!needEl.hidden) {
            if (need < 2 || need >= n) need = n - 1;
            var h = '<span>' + esc(i18n('ticket.need_ask')) + '</span>';
            for (var k = 2; k < n; k++) {
                h += '<button type="button" class="tneed-b' + (k === need ? ' is-active' : '') + '" data-need="' + k + '" aria-pressed="' + (k === need) + '">' + k + '</button>';
            }
            needEl.innerHTML = h + '<span>' + esc(i18n('ticket.need_on', { n: n })) + '</span>';
        }
    }

    function renderTicket() {
        var ticket = draftTicket();
        var list = document.getElementById('ticketList');
        var empty = document.getElementById('ticketEmpty');
        var footer = document.getElementById('ticketFooter');
        var countEl = document.getElementById('ticketCount');
        var gainEl = document.getElementById('ticketGain');
        var validateBtn = document.getElementById('ticketValidate');
        if (!list) return;

        var problem = ticketProblem(ticket);
        renderModes(ticket, problem);

        list.innerHTML = '';
        ticket.forEach(function (item) {
            var li = document.createElement('li');
            li.className = 'ticket-item ticket-item-draft' + (item.clash ? ' is-clash' : '');
            li.dataset.marketId = item.market_id;
            li.innerHTML =
                '<div class="ticket-item-top">' +
                    '<span class="ticket-match">' + esc(item.home) + ' – ' + esc(item.away) + '</span>' +
                    '<span class="ticket-cote-i">' + (item.cote === null ? '' : coteText(item.cote)) + '</span>' +
                '</div>' +
                '<div class="ticket-pick">' +
                    '<span class="ticket-type">' + esc(item.market_label) + '</span> ' +
                    '<strong>' + esc(item.pick_label) + '</strong>' +
                    (mode === 'simple' ? ' <span class="ticket-pts">+' + item.points + '</span>' : '') +
                '</div>' +
                '<button type="button" class="ticket-remove" data-market="' + item.market_id + '" title="' + esc(i18n('js.remove')) + '" aria-label="' + esc(i18n('js.remove_aria')) + '">&times;</button>';
            list.appendChild(li);
        });

        var n = ticket.length;
        var cotes = ticket.map(function (i) { return i.cote || 1; });
        var g = mode === 'simple' ? ticketGain(ticket) : (problem ? 0 : ticketPoints(cotes, mode === 'combine' ? n : need));
        var coteRow = document.getElementById('ticketCoteRow');
        if (coteRow) {
            coteRow.hidden = mode !== 'combine' || !!problem;
            document.getElementById('ticketCote').textContent = coteText(cotes.reduce(function (a, b) { return a * b; }, 1)) + ' × ' + n;
        }
        if (countEl) countEl.textContent = n;
        if (gainEl) gainEl.textContent = problem ? '–' : '+' + g + ' ' + (g > 1 ? i18n('js.pts') : i18n('js.pt'));
        if (empty) empty.hidden = n > 0;
        if (footer) footer.hidden = n === 0;
        if (validateBtn) {
            validateBtn.classList.toggle('is-hidden', n === 0);
            validateBtn.classList.toggle('is-off', !!problem);
            if (validateBtn.tagName === 'BUTTON') validateBtn.disabled = !!problem;
        }
        var summary = document.getElementById('ticketHeadSummary');
        if (summary) {
            if (n > 0) {
                summary.textContent = i18n('js.to_validate', { n: n, g: g, pts: (g > 1 ? i18n('js.pts') : i18n('js.pt')) });
                summary.hidden = false;
            } else {
                summary.hidden = true;
                summary.textContent = '';
            }
        }
        list.hidden = n === 0;
        updateMoreCounts();
        updateMobileTicketSpace();
    }

    /* ---------- Écran « Plus de paris » d'un match, construit à l'ouverture ---------- */
    var byMatch = {};
    Object.keys(markets).forEach(function (k) {
        (byMatch[markets[k].match] = byMatch[markets[k].match] || []).push(k);
    });
    var CATS = ['resultat', 'buts', 'points', 'mitemps', 'score', 'bonus'];

    function buildBets(card) {
        var extra = card.querySelector('.match-markets-extra');
        if (!extra || extra.dataset.built) return;
        extra.dataset.built = '1';
        var panes = {};
        function pane(cat) {
            if (!panes[cat]) {
                panes[cat] = document.createElement('div');
                panes[cat].className = 'bets-pane';
                panes[cat].dataset.cat = cat;
            }
            return panes[cat];
        }
        (byMatch[card.dataset.matchId] || []).forEach(function (k) {
            var meta = markets[k];
            if (!meta.cat) return;
            var box = document.createElement('div');
            box.className = 'bet';
            box.innerHTML = '<div class="market-label">' + esc(meta.label) + '</div><div class="pick-row bet-row bet-row--' + meta.type + '" data-market="' + k + '">' +
                meta.choices.map(function (c) {
                    return '<button type="button" class="pick-btn bet-btn" data-pick="' + esc(c[0]) + '"><span class="pick-val">' + esc(c[1]) + '</span><span class="pick-prob">' + coteText(c[2]) + '</span></button>';
                }).join('') + '</div>';
            pane(meta.cat).appendChild(box);
        });
        extra.querySelectorAll('[data-bet-cat]').forEach(function (el) { pane(el.dataset.betCat).appendChild(el); });
        var order = CATS.filter(function (c) { return panes[c]; });
        var tabs = document.createElement('div');
        tabs.className = 'bets-tabs';
        tabs.setAttribute('role', 'group');
        order.forEach(function (c, i) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'bets-tab' + (i === 0 ? ' is-active' : '');
            b.dataset.cat = c;
            b.textContent = i18n('bet.cat_' + c);
            b.setAttribute('aria-pressed', i === 0 ? 'true' : 'false');
            tabs.appendChild(b);
        });
        extra.textContent = '';
        extra.appendChild(tabs);
        order.forEach(function (c, i) { panes[c].hidden = i > 0; extra.appendChild(panes[c]); });
        tabs.addEventListener('click', function (e) {
            var b = closestEl(e.target, '.bets-tab');
            if (!b) return;
            tabs.querySelectorAll('.bets-tab').forEach(function (x) {
                x.classList.toggle('is-active', x === b);
                x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
            });
            order.forEach(function (c) { panes[c].hidden = c !== b.dataset.cat; });
        });
        var picks = loadDraftPicks();
        (byMatch[card.dataset.matchId] || []).forEach(function (k) {
            if (isValidatedMarket(k)) updateMarketUI(parseInt(k, 10), validated[k], { locked: true });
            else if (picks[k]) updateMarketUI(parseInt(k, 10), picks[k].reponse, { locked: false });
        });
    }

    /** Nombre de paris, ou de paris joués, sur le bouton de chaque match. */
    function updateMoreCounts() {
        var picks = loadDraftPicks();
        document.querySelectorAll('.match-card .match-markets-toggle').forEach(function (btn) {
            var b = btn.querySelector('[data-more-count]');
            if (!b) return;
            var n = (byMatch[closestEl(btn, '.match-card').dataset.matchId] || []).filter(function (k) {
                return markets[k].type !== '1x2' && (isValidatedMarket(k) || picks[k]);
            }).length;
            btn.classList.toggle('has-picks', n > 0);
            b.textContent = n > 0 ? i18n(n > 1 ? 'bet.placed_other' : 'bet.placed', { n: n }) : '+' + b.dataset.moreCount;
        });
    }

    function initMatchMarketToggles() {
        document.querySelectorAll('.match-markets-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var card = closestEl(btn, '.match-card');
                var extra = card ? card.querySelector('.match-markets-extra') : null;
                if (!card || !extra) {
                    return;
                }
                buildBets(card);
                var open = !card.classList.contains('is-markets-open');
                card.classList.toggle('is-markets-open', open);
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                extra.hidden = !open;
            });
        });
    }

    function updateMarketUI(marketId, pick, options) {
        options = options || {};
        var locked = options.locked || isValidatedMarket(marketId);
        var row = document.querySelector('.pick-row[data-market="' + marketId + '"]');
        if (row && row.classList.contains('fav-team-picks') && (pick === 'W' || pick === 'L')) {
            var supported = row.dataset.favSupported || '';
            if (supported) {
                pick = pick + ':' + supported;
            }
        }
        if (row) {
            row.classList.toggle('pick-row-locked', locked);
            var favMatch = String(pick || '').match(/^([WL]):(.+)$/);
            if (favMatch) {
                applyFavSupport(row, favMatch[2], locked);
            }
            row.querySelectorAll('.pick-btn').forEach(function (b) {
                b.classList.toggle('selected', !!pick && b.dataset.pick === pick);
                b.classList.toggle('pick-locked', locked);
                var noPick = !b.dataset.pick;
                b.disabled = locked || (noPick && !!b.dataset.favOutcome);
            });
        }
        document.querySelectorAll('.score-entry[data-market="' + marketId + '"]').forEach(function (wrap) {
            var homeIn = wrap.querySelector('.score-entry-home');
            var awayIn = wrap.querySelector('.score-entry-away');
            var clearBtn = wrap.querySelector('.score-entry-clear');
            var hasPick = !!(pick && /^\d+-\d+$/.test(pick));
            if (hasPick) {
                var parts = pick.split('-');
                if (homeIn) homeIn.value = parts[0];
                if (awayIn) awayIn.value = parts[1];
            } else {
                if (homeIn) homeIn.value = '';
                if (awayIn) awayIn.value = '';
            }
            wrap.classList.toggle('selected', hasPick);
            wrap.classList.toggle('pick-locked', locked);
            var tag = document.querySelector('[data-score-cote="' + marketId + '"]');
            if (tag) tag.textContent = hasPick && markets[String(marketId)] ? coteText(coteOf(markets[String(marketId)], pick) || 0) : '';
            wrap.querySelectorAll('.score-step, .score-entry-input, .score-entry-clear').forEach(function (el) {
                el.disabled = locked;
            });
            if (clearBtn) {
                if (hasPick && !locked) {
                    clearBtn.hidden = false;
                } else {
                    clearBtn.hidden = true;
                }
            }
        });
        document.querySelectorAll('.scorer-grid[data-market="' + marketId + '"] .scorer-btn').forEach(function (b) {
            b.classList.toggle('selected', !!pick && b.dataset.pick === pick);
            b.classList.toggle('pick-locked', locked);
            b.disabled = locked;
        });
        var sel = document.querySelector('select.pick-select[data-market="' + marketId + '"]');
        if (sel) {
            sel.value = pick || '';
            sel.disabled = locked;
            sel.classList.toggle('pick-locked', locked);
        }
    }

    function applyFavSupport(pickRow, team, locked) {
        if (!pickRow || !team) return;
        pickRow.dataset.favSupported = team;
        pickRow.querySelectorAll('.pick-btn[data-fav-outcome]').forEach(function (b) {
            var outcome = b.dataset.favOutcome;
            if (!outcome) return;
            b.dataset.pick = outcome + ':' + team;
            b.disabled = !!locked;
        });
        var block = closestEl(pickRow, '.market-block-fav');
        if (!block) return;
        block.querySelectorAll('.fav-support-btn').forEach(function (btn) {
            var on = btn.dataset.supportTeam === team;
            btn.classList.toggle('selected', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            btn.disabled = !!locked;
        });
    }

    function initFavSupportPickers() {
        document.querySelectorAll('.fav-support-row[data-fav-support-for]').forEach(function (row) {
            var marketId = parseInt(row.dataset.favSupportFor, 10);
            row.querySelectorAll('.fav-support-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (isValidatedMarket(marketId)) {
                        showFlash(i18n('js.already_validated'), false);
                        return;
                    }
                    var team = btn.dataset.supportTeam || '';
                    if (!team) return;
                    var pickRow = document.querySelector('.pick-row[data-market="' + marketId + '"]');
                    applyFavSupport(pickRow, team, false);
                    // Clear draft if previous pick was for the other team
                    var picks = loadDraftPicks();
                    var cur = picks[String(marketId)];
                    if (cur && cur.reponse) {
                        var m = String(cur.reponse).match(/^([WL]):(.+)$/);
                        if (m && m[2] !== team) {
                            handlePick(marketId, null, true);
                        }
                    }
                });
            });
        });
    }

    function pruneDraftPicks() {
        var picks = loadDraftPicks();
        var changed = false;
        Object.keys(picks).forEach(function (k) {
            if (!markets[String(k)]) {
                delete picks[k];
                changed = true;
            }
        });
        if (changed) {
            saveDraftPicks(picks);
        }
        return picks;
    }

    function restoreUI() {
        pruneDraftPicks();
        Object.keys(validated).forEach(function (k) {
            updateMarketUI(parseInt(k, 10), validated[k], { locked: true });
        });
        var picks = loadDraftPicks();
        Object.keys(picks).forEach(function (k) {
            var marketId = parseInt(k, 10);
            if (isValidatedMarket(marketId)) {
                return;
            }
            updateMarketUI(marketId, picks[k].reponse, { locked: false });
        });
        renderTicket();
    }

    function parseJsonResponse(r) {
        return r.text().then(function (text) {
            try {
                return JSON.parse(text);
            } catch (e) {
                throw new Error(i18n('js.invalid_response'));
            }
        });
    }

    function removeDraftPick(marketId) {
        if (isValidatedMarket(marketId)) {
            return;
        }
        var picks = loadDraftPicks();
        delete picks[String(marketId)];
        saveDraftPicks(picks);
        updateMarketUI(marketId, null, { locked: false });
        renderTicket();
    }

    function addOrToggleDraftPick(marketId, pick) {
        if (isValidatedMarket(marketId)) {
            showFlash(i18n('js.already_validated'), false);
            return;
        }
        var picks = loadDraftPicks();
        var key = String(marketId);
        if (picks[key] && picks[key].reponse === pick) {
            delete picks[key];
            saveDraftPicks(picks);
            updateMarketUI(marketId, null, { locked: false });
        } else {
            picks[key] = { reponse: pick };
            saveDraftPicks(picks);
            updateMarketUI(marketId, pick, { locked: false });
            if (isMobileTicket()) {
                var panel = document.getElementById('pronosTicket');
                if (panel && panel.classList.contains('is-collapsed')) {
                    panel.classList.add('is-count-pulse');
                    setTimeout(function () {
                        panel.classList.remove('is-count-pulse');
                    }, 520);
                }
            }
        }
        renderTicket();
    }

    function handlePick(marketId, pick, isCancel) {
        if (isValidatedMarket(marketId)) {
            showFlash(i18n('js.already_validated'), false);
            return;
        }
        if (isCancel) {
            removeDraftPick(marketId);
        } else {
            addOrToggleDraftPick(marketId, pick);
        }
    }

    function syncValidatedFromServer(ticket) {
        validated = {};
        (ticket || []).forEach(function (item) {
            validated[String(item.market_id)] = item.reponse;
        });
        window.PRONO_VALIDATED = validated;
    }

    function validateTicket() {
        var picks = loadDraftPicks();
        var list = [];
        Object.keys(picks).forEach(function (k) {
            var marketId = parseInt(k, 10);
            if (isValidatedMarket(marketId)) {
                return;
            }
            list.push({ market_id: marketId, reponse: picks[k].reponse });
        });

        if (list.length === 0) {
            showFlash(i18n('js.no_picks'), false);
            return Promise.resolve();
        }

        if (!window.PRONO_USER) {
            window.location.href = window.PRONO_LOGIN_URL || 'auth/login?redirect=index.php';
            return Promise.resolve();
        }

        var validateBtn = document.getElementById('ticketValidate');
        var defaultLabel = i18n('js.validate');
        function restoreValidateBtn() {
            if (!validateBtn) return;
            validateBtn.textContent = defaultLabel;
            validateBtn.disabled = !!ticketProblem(draftTicket());
            validateBtn.classList.toggle('is-hidden', draftCount() === 0);
        }

        if (validateBtn) {
            validateBtn.disabled = true;
            validateBtn.textContent = i18n('js.validating');
        }

        var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var timeoutId = null;
        if (ctrl) {
            timeoutId = setTimeout(function () {
                try { ctrl.abort(); } catch (e) { /* ignore */ }
            }, 20000);
        }

        var fetchOpts = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ picks: list, mode: mode, need: need, csrf_token: window.PRONO_CSRF })
        };
        if (ctrl) {
            fetchOpts.signal = ctrl.signal;
        }

        return fetch(apiUrl('validate_ticket'), fetchOpts)
        .then(function (r) { return parseJsonResponse(r); })
        .then(function (data) {
            if (!data || !data.ok) {
                throw new Error((data && data.error) || i18n('js.validate_impossible'));
            }

            syncValidatedFromServer(data.ticket);

            Object.keys(validated).forEach(function (k) {
                updateMarketUI(parseInt(k, 10), validated[k], { locked: true });
            });

            return playTicketStamp(function () {
                var remaining = loadDraftPicks();
                list.forEach(function (p) {
                    delete remaining[String(p.market_id)];
                });
                saveDraftPicks(remaining);
                renderTicket();
                var msg = data.points_max ? i18n('ticket.saved', { n: data.points_max }) : data.saved > 1 ? i18n('js.saved_other', { n: data.saved }) : i18n('js.saved_one', { n: data.saved });
                showFlash(msg, true);
            });
        })
        .catch(function (err) {
            var msg = (err && err.name === 'AbortError')
                ? i18n('js.network_error')
                : ((err && err.message) || i18n('js.network_error'));
            showFlash(msg, false);
        })
        .then(function () {
            if (timeoutId) clearTimeout(timeoutId);
            restoreValidateBtn();
        }, function () {
            if (timeoutId) clearTimeout(timeoutId);
            restoreValidateBtn();
        });
    }

    document.addEventListener('click', function (e) {
        var btn = closestEl(e.target, '.pick-row[data-market] .pick-btn');
        if (!btn || btn.disabled) return;
        var marketId = parseInt(closestEl(btn, '.pick-row').dataset.market, 10);
        if (isValidatedMarket(marketId)) {
            showFlash(i18n('js.already_validated'), false);
            return;
        }
        var pick = btn.dataset.pick || '';
        if (btn.dataset.favOutcome && !pick) {
            showFlash(i18n('js.fav_support_required'), false);
            return;
        }
        handlePick(marketId, pick, btn.classList.contains('selected'));
    });

    var modesEl = document.getElementById('ticketModes');
    if (modesEl) {
        modesEl.addEventListener('click', function (e) {
            var b = closestEl(e.target, '.tmode');
            if (!b) return;
            mode = b.dataset.mode;
            try { sessionStorage.setItem('prognoz_ticket_mode', mode); } catch (err) { /* ignore */ }
            renderTicket();
        });
        document.getElementById('ticketNeed').addEventListener('click', function (e) {
            var b = closestEl(e.target, '.tneed-b');
            if (!b) return;
            need = parseInt(b.dataset.need, 10);
            renderTicket();
        });
    }

    document.querySelectorAll('.score-entry[data-market]').forEach(function (wrap) {
        var marketId = parseInt(wrap.dataset.market, 10);
        var maxGoals = parseInt(wrap.dataset.max || '20', 10);
        if (isNaN(maxGoals) || maxGoals < 0) {
            maxGoals = 20;
        }
        var homeIn = wrap.querySelector('.score-entry-home');
        var awayIn = wrap.querySelector('.score-entry-away');
        var clearBtn = wrap.querySelector('.score-entry-clear');

        function readSide(input) {
            if (!input) return null;
            var raw = String(input.value).trim();
            if (raw === '') return null;
            var n = parseInt(raw, 10);
            if (isNaN(n) || n < 0 || n > maxGoals) return undefined;
            return n;
        }

        function commitScore(forceClear) {
            if (isValidatedMarket(marketId)) {
                showFlash(i18n('js.already_validated'), false);
                return;
            }
            if (forceClear) {
                handlePick(marketId, null, true);
                return;
            }
            var h = readSide(homeIn);
            var a = readSide(awayIn);
            if (h === undefined || a === undefined) {
                showFlash(i18n('js.score_custom_invalid', { max: maxGoals }), false);
                return;
            }
            if (h === null || a === null) {
                var picks = loadDraftPicks();
                if (picks[String(marketId)]) {
                    handlePick(marketId, null, true);
                }
                return;
            }
            var score = String(h) + '-' + String(a);
            var current = loadDraftPicks()[String(marketId)];
            if (current && current.reponse === score) {
                updateMarketUI(marketId, score, { locked: false });
                return;
            }
            handlePick(marketId, score, false);
        }

        function stepSide(side, delta) {
            if (isValidatedMarket(marketId)) {
                showFlash(i18n('js.already_validated'), false);
                return;
            }
            var input = side === 'away' ? awayIn : homeIn;
            var other = side === 'away' ? homeIn : awayIn;
            if (!input) return;
            var cur = readSide(input);
            if (cur === undefined) {
                showFlash(i18n('js.score_custom_invalid', { max: maxGoals }), false);
                return;
            }
            if (cur === null) {
                cur = 0;
            }
            var next = cur + delta;
            if (next < 0) next = 0;
            if (next > maxGoals) next = maxGoals;
            input.value = String(next);
            if (other && String(other.value).trim() === '') {
                other.value = '0';
            }
            commitScore(false);
        }

        wrap.querySelectorAll('.score-step').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var delta = parseInt(btn.dataset.delta || '0', 10);
                stepSide(btn.dataset.side === 'away' ? 'away' : 'home', delta);
            });
        });

        [homeIn, awayIn].forEach(function (inp) {
            if (!inp) return;
            inp.addEventListener('change', function () {
                commitScore(false);
            });
            inp.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    commitScore(false);
                }
            });
        });

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                commitScore(true);
            });
        }
    });

    document.querySelectorAll('.scorer-grid[data-market]').forEach(function (grid) {
        var marketId = parseInt(grid.dataset.market, 10);
        grid.querySelectorAll('.scorer-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (isValidatedMarket(marketId)) {
                    showFlash(i18n('js.already_validated'), false);
                    return;
                }
                if (btn.classList.contains('selected')) {
                    handlePick(marketId, btn.dataset.pick, true);
                } else {
                    handlePick(marketId, btn.dataset.pick, false);
                }
            });
        });
    });

    document.querySelectorAll('select.pick-select[data-market]').forEach(function (sel) {
        var marketId = parseInt(sel.dataset.market, 10);
        sel.addEventListener('change', function () {
            if (isValidatedMarket(marketId)) {
                sel.value = validated[String(marketId)] || '';
                showFlash(i18n('js.already_validated'), false);
                return;
            }
            if (!sel.value) {
                handlePick(marketId, null, true);
            } else {
                handlePick(marketId, sel.value, false);
            }
        });
    });

    var ticketListEl = document.getElementById('ticketList');
    if (ticketListEl) {
        ticketListEl.addEventListener('click', function (e) {
            var btn = closestEl(e.target, '.ticket-remove');
            if (!btn) return;
            e.preventDefault();
            e.stopPropagation();
            var marketId = parseInt(btn.getAttribute('data-market'), 10);
            if (marketId > 0) {
                removeDraftPick(marketId);
            }
        });
    }

    var validateEl = document.getElementById('ticketValidate');
    if (validateEl && validateEl.tagName === 'BUTTON') {
        validateEl.addEventListener('click', function (e) {
            e.preventDefault();
            try {
                validateTicket();
            } catch (err) {
                validateEl.disabled = false;
                validateEl.textContent = i18n('js.validate');
                showFlash((err && err.message) || i18n('js.validate_impossible'), false);
            }
        });
    }

    initMobileTicket();
    initMatchMarketToggles();
    initFavSupportPickers();
    restoreUI();
})();
