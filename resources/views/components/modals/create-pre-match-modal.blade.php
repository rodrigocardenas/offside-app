{{--
    T107: modal "Crear desafio Pre Match" como hoja inferior (mismo lenguaje que las hojas .pmh/.pms de Pre Match).
    Misma API publica que antes: window.openCreatePreMatchModal(groupId) y window.closeCreatePreMatchModal().
    Mismo envio: POST /api/pre-matches {football_match_id, group_id, penalty_type, penalty_points, penalty_description}.
    Los colores salen de las variables .pmh (claro/oscuro con .pmh--dark); los props de color ya no hacen falta.
    El boton atras de Android lo cierra via window.OffsideLayers (resources/js/layers.js).
--}}
@props(['isDark' => false, 'myGroupPoints' => null])
@php
    $t = trans('views.pre_match_create');
    $tPoints = trans('views.pre_match_list.penalty_type_points');
@endphp

<div id="createPreMatchModal" class="pmh pmc {{ $isDark ? 'pmh--dark' : '' }}" style="display: none;">
    <div class="pmh__sheet pms__sheet pmc__sheet" role="dialog" aria-modal="true" aria-labelledby="pmcTitle">
        <span class="pmh__grabber" aria-hidden="true"></span>
        <header class="pmh__header">
            <h2 id="pmcTitle" class="pmh__title">🔥 {{ $t['title'] }}</h2>
            <button type="button" class="pmh__close" id="pmcClose" aria-label="{{ $t['close'] }}">
                <i class="fas fa-xmark" aria-hidden="true"></i>
            </button>
        </header>

        <div class="pms__body pmc__body">
            {{-- 1. Partido --}}
            <section class="pmc__section" aria-labelledby="pmcMatchLabel">
                <h3 class="pmc__label" id="pmcMatchLabel">{{ $t['match_label'] }}</h3>

                <div id="pmcSelected" class="pmc__selected" hidden>
                    <div class="pmc__match-body" id="pmcSelectedBody"></div>
                    <button type="button" class="pmc__link" id="pmcChange">{{ $t['change'] }}</button>
                </div>

                <div id="pmcPicker">
                    <div class="pmc__search">
                        <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="preMatchSearchInput" class="pmc__input" autocomplete="off"
                               placeholder="{{ $t['search_placeholder'] }}" aria-label="{{ $t['search_placeholder'] }}" aria-controls="pmcResults">
                    </div>
                    <ul id="pmcResults" class="pmc__results" role="listbox" aria-label="{{ $t['match_label'] }}"></ul>
                    <p id="pmcStatus" class="pmc__hint" role="status" aria-live="polite"></p>
                    <p class="pmc__hint">{{ $t['only_7_days'] }}</p>
                </div>
                <input type="hidden" id="preMatchMatchSelect" value="">
            </section>

            {{-- 2. Tipo de penitencia --}}
            <section class="pmc__section" aria-labelledby="pmcTypeLabel">
                <h3 class="pmc__label" id="pmcTypeLabel">{{ $t['penalty_label'] }}</h3>
                <div class="pmc__segmented" role="radiogroup" aria-labelledby="pmcTypeLabel">
                    <label class="pmc__seg">
                        <input type="radio" name="penaltyType" value="POINTS" checked>
                        <span>💰 {{ $tPoints }}</span>
                    </label>
                    <label class="pmc__seg">
                        <input type="radio" name="penaltyType" value="SOCIAL">
                        <span>📝 {{ $t['type_social'] }}</span>
                    </label>
                </div>
            </section>

            {{-- 3. Detalle --}}
            <section class="pmc__section" id="pointsDetails" aria-labelledby="pmcPointsLabel">
                <h3 class="pmc__label" id="pmcPointsLabel">{{ $t['points_label'] }}</h3>
                <div class="pmc__chips" role="radiogroup" aria-labelledby="pmcPointsLabel">
                    @foreach ([100, 500, 1000, 2000] as $points)
                        <button type="button" class="pmc__chip" role="radio" data-points="{{ $points }}" aria-checked="{{ $points === 1000 ? 'true' : 'false' }}">-{{ $points }}</button>
                    @endforeach
                    <button type="button" class="pmc__chip" role="radio" data-points="ALL" aria-checked="false">🔥 {{ $t['all'] }}</button>
                </div>
                <p class="pmc__hint">{{ $t['selected'] }}: <strong id="selectedPointsText">-1000</strong></p>
                @if ($myGroupPoints !== null)
                    <p class="pmc__hint" id="pmcMyPoints">{{ str_replace(':points', (int) $myGroupPoints, $t['my_points']) }}</p>
                @endif
                <p class="pmc__hint" id="pmcNoPoints" role="status" hidden>{{ $t['not_enough_points_min'] }}</p>
            </section>

            <section class="pmc__section" id="customPenaltyDetails" hidden>
                <label class="pmc__label" for="penaltyDescription">{{ $t['social_label'] }}</label>
                <textarea id="penaltyDescription" class="pmc__input pmc__textarea" maxlength="500" rows="4" placeholder="{{ $t['social_placeholder'] }}"></textarea>
                <p class="pmc__hint"><span id="charCount">0</span>/500</p>
            </section>

            {{-- Como funciona --}}
            <details class="pmc__how">
                <summary>{{ $t['how_title'] }}</summary>
                <ol>
                    <li>{{ $t['how_1'] }}</li>
                    <li>{{ $t['how_2'] }}</li>
                    <li>{{ $t['how_3'] }}</li>
                    <li>{{ $t['how_4'] }}</li>
                </ol>
            </details>

            <div id="preMatchError" class="pmc__error" role="alert" hidden></div>
        </div>

        <footer class="pms__footer">
            <button type="button" class="pmh__btn pmh__btn--primary" id="createPreMatchBtn">🚀 {{ $t['create'] }}</button>
        </footer>
    </div>
</div>

<script>
(function () {
    var T = @json($t);
    var LANG = document.documentElement.lang || 'es';
    var modal = document.getElementById('createPreMatchModal');
    if (!modal) { return; }

    var el = function (id) { return document.getElementById(id); };
    var groupId = null;
    var MY_POINTS = @json($myGroupPoints === null ? null : (int) $myGroupPoints);
    var MIN_POINTS = 100;
    var points = '1000';
    var matches = [];
    var loadState = 'idle'; // idle | loading | ready | error
    var previousFocus = null;
    var unregisterLayer = null;
    var sending = false;
    var loadedAt = 0;

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function whenText(match) {
        if (!match.kick_off_timestamp) { return match.kick_off_time || ''; }
        var d = new Date(match.kick_off_timestamp * 1000);
        return d.toLocaleDateString(LANG, { weekday: 'short', day: 'numeric', month: 'short' }) + ' · ' +
            d.toLocaleTimeString(LANG, { hour: '2-digit', minute: '2-digit' });
    }

    function crest(team) {
        return team && team.crest_url
            ? '<img class="pmc__crest" src="' + esc(team.crest_url) + '" alt="" loading="lazy" width="28" height="28">'
            : '<span class="pmc__crest pmc__crest--empty" aria-hidden="true">⚽</span>';
    }

    function matchBody(match) {
        var home = (match.home_team && match.home_team.name) || '—';
        var away = (match.away_team && match.away_team.name) || '—';
        var comp = match.competition && match.competition.name ? ' · ' + esc(match.competition.name) : '';
        return '<span class="pmc__crests">' + crest(match.home_team) + crest(match.away_team) + '</span>' +
            '<span class="pmc__match-text"><strong>' + esc(home) + ' ' + esc(T.vs) + ' ' + esc(away) + '</strong>' +
            '<small>' + esc(whenText(match)) + comp + '</small></span>';
    }

    function setError(message) {
        var box = el('preMatchError');
        box.textContent = message || '';
        box.hidden = !message;
    }

    function renderResults() {
        var list = el('pmcResults');
        var status = el('pmcStatus');
        var query = el('preMatchSearchInput').value.toLowerCase().trim();
        list.innerHTML = '';
        status.innerHTML = '';
        if (loadState === 'loading') { status.textContent = T.loading; return; }
        if (loadState === 'error') {
            status.innerHTML = esc(T.load_error) + ' <button type="button" class="pmc__link" id="pmcRetry">' + esc(T.retry) + '</button>';
            el('pmcRetry').addEventListener('click', function () { load(true); });
            return;
        }
        if (matches.length === 0) { status.textContent = T.empty; return; }
        var filtered = matches.filter(function (m) {
            if (!query) { return true; }
            var text = [m.home_team && m.home_team.name, m.away_team && m.away_team.name, m.competition && m.competition.name, whenText(m)].join(' ').toLowerCase();
            return text.indexOf(query) !== -1;
        });
        if (filtered.length === 0) { status.textContent = T.none_found; return; }
        filtered.forEach(function (m) {
            var li = document.createElement('li');
            li.setAttribute('role', 'presentation');
            li.innerHTML = '<button type="button" class="pmc__match" role="option" aria-selected="false" data-id="' + esc(m.id) + '">' + matchBody(m) + '</button>';
            list.appendChild(li);
        });
    }

    function selectMatch(id) {
        var match = matches.filter(function (m) { return String(m.id) === String(id); })[0];
        if (!match || !match.id) { return; }
        el('preMatchMatchSelect').value = match.id;
        el('pmcSelectedBody').innerHTML = matchBody(match);
        el('pmcSelected').hidden = false;
        el('pmcPicker').hidden = true;
        setError('');
        el('pmcChange').focus();
    }

    function clearMatch() {
        el('preMatchMatchSelect').value = '';
        el('pmcSelected').hidden = true;
        el('pmcPicker').hidden = false;
        el('preMatchSearchInput').focus();
    }

    function load(force) {
        // Evita pedir la lista en cada apertura: se reutiliza durante 60 s
        if (force !== true && loadState === 'ready' && Date.now() - loadedAt < 60000) { renderResults(); return Promise.resolve(); }
        loadState = 'loading';
        renderResults();
        return fetch('/api/matches/upcoming', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
            .then(function (response) {
                matches = (Array.isArray(response) ? response : (response.data || [])).filter(function (m) { return m && m.id; });
                loadState = 'ready';
                loadedAt = Date.now();
                renderResults();
            })
            .catch(function () { loadState = 'error'; renderResults(); });
    }

    function penaltyType() {
        var checked = modal.querySelector('input[name="penaltyType"]:checked');
        return checked ? checked.value : 'POINTS';
    }

    function updateType() {
        var social = penaltyType() === 'SOCIAL';
        el('pointsDetails').hidden = social;
        el('customPenaltyDetails').hidden = !social;
    }

    // C21: solo se pueden elegir importes que el creador tiene en este grupo
    function applyPointsLimit() {
        var pointsRadio = modal.querySelector('input[name="penaltyType"][value="POINTS"]');
        var none = MY_POINTS !== null && MY_POINTS < MIN_POINTS;
        modal.querySelectorAll('.pmc__chip').forEach(function (chip) {
            var v = chip.getAttribute('data-points');
            var amount = v === 'ALL' ? 5000 : parseInt(v, 10);
            var blocked = MY_POINTS !== null && amount > MY_POINTS;
            chip.disabled = blocked;
            chip.classList.toggle('is-disabled', blocked);
        });
        el('pmcNoPoints').hidden = !none;
        pointsRadio.disabled = none;
        if (none) {
            modal.querySelector('input[name="penaltyType"][value="SOCIAL"]').checked = true;
            updateType();
        }
    }

    function defaultPoints() {
        if (MY_POINTS === null) { return '1000'; }
        var options = [1000, 500, 100];
        for (var i = 0; i < options.length; i++) { if (options[i] <= MY_POINTS) { return String(options[i]); } }
        return '100';
    }

    function selectPoints(value) {
        points = String(value);
        el('selectedPointsText').textContent = points === 'ALL' ? T.all : '-' + points;
        modal.querySelectorAll('.pmc__chip').forEach(function (chip) {
            chip.setAttribute('aria-checked', chip.getAttribute('data-points') === points ? 'true' : 'false');
        });
    }

    function focusables() {
        return Array.prototype.filter.call(
            modal.querySelectorAll('button:not([disabled]), input:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])'),
            function (node) { return node.offsetParent !== null; }
        );
    }

    function onKeydown(event) {
        if (event.key === 'Escape') { event.preventDefault(); close(); return; }
        if (event.key !== 'Tab') { return; }
        var items = focusables();
        if (!items.length) { return; }
        var first = items[0], last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }

    function close() {
        if (modal.style.display === 'none' || sending) { return; }
        modal.style.display = 'none';
        document.documentElement.classList.remove('pmh-lock');
        document.removeEventListener('keydown', onKeydown);
        if (unregisterLayer) { unregisterLayer(); unregisterLayer = null; }
        if (previousFocus && previousFocus.focus) { previousFocus.focus(); }
    }

    function open(id) {
        groupId = id;
        previousFocus = document.activeElement;
        el('preMatchSearchInput').value = '';
        el('penaltyDescription').value = '';
        el('charCount').textContent = '0';
        modal.querySelector('input[name="penaltyType"][value="POINTS"]').checked = true;
        updateType();
        selectPoints(defaultPoints());
        applyPointsLimit();
        clearMatch();
        setError('');
        modal.style.display = 'flex';
        document.documentElement.classList.add('pmh-lock');
        document.addEventListener('keydown', onKeydown);
        if (window.OffsideLayers && !unregisterLayer) { unregisterLayer = window.OffsideLayers.registerLayer(close); }
        load();
    }

    function submit() {
        if (sending) { return; }
        var matchId = el('preMatchMatchSelect').value;
        var type = penaltyType();
        var description = el('penaltyDescription').value.trim();
        if (!matchId) { setError(T.err_match); return; }
        if (type === 'POINTS' && MY_POINTS !== null && (points === 'ALL' ? 5000 : parseInt(points, 10)) > MY_POINTS) {
            setError(T.not_enough_points.replace(':required', points === 'ALL' ? '5000' : points).replace(':current', String(MY_POINTS)));
            return;
        }
        if (type === 'SOCIAL' && !description) { setError(T.err_social); el('penaltyDescription').focus(); return; }
        setError('');

        var payload = {
            football_match_id: parseInt(matchId, 10),
            group_id: parseInt(groupId, 10),
            penalty_type: type,
            penalty_points: type === 'POINTS' ? (points === 'ALL' ? 5000 : parseInt(points, 10)) : null,
            penalty_description: type === 'SOCIAL' ? el('penaltyDescription').value : null
        };

        var btn = el('createPreMatchBtn');
        var label = btn.innerHTML;
        sending = true;
        btn.disabled = true;
        btn.textContent = T.creating;

        fetch('/api/pre-matches', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content') },
            credentials: 'include',
            body: JSON.stringify(payload)
        })
            .then(function (r) {
                return r.json().catch(function () { return null; }).then(function (data) { return { r: r, data: data }; });
            })
            .then(function (res) {
                if (res.r.status === 401 || res.r.status === 419) { throw new Error(T.err_session); }
                if (res.r.status === 422 && res.data && res.data.error === 'not_enough_points') {
                    throw new Error(T.not_enough_points.replace(':required', String(res.data.required)).replace(':current', String(res.data.current)));
                }
                if (!res.r.ok) { throw new Error((res.data && res.data.message) || T.err_generic); }
                var id = res.data && (res.data.id || res.data.pre_match_id);
                sending = false;
                close();
                window.location.href = id ? '/groups/' + groupId + '/pre-matches/' + id : '/groups/' + groupId + '/pre-matches';
            })
            .catch(function (err) {
                sending = false;
                btn.disabled = false;
                btn.innerHTML = label;
                var message = err && err.message && !/^(Failed to fetch|NetworkError|Load failed)/i.test(err.message) ? err.message : T.err_network;
                setError(message);
            });
    }

    // Eventos
    el('pmcClose').addEventListener('click', close);
    modal.addEventListener('click', function (event) { if (event.target === modal) { close(); } });
    el('pmcChange').addEventListener('click', clearMatch);
    el('createPreMatchBtn').addEventListener('click', submit);
    el('preMatchSearchInput').addEventListener('input', renderResults);
    el('pmcResults').addEventListener('click', function (event) {
        var button = event.target.closest('.pmc__match');
        if (button) { selectMatch(button.getAttribute('data-id')); }
    });
    modal.querySelectorAll('input[name="penaltyType"]').forEach(function (radio) { radio.addEventListener('change', updateType); });
    modal.querySelectorAll('.pmc__chip').forEach(function (chip) {
        chip.addEventListener('click', function () { selectPoints(chip.getAttribute('data-points')); });
    });
    el('penaltyDescription').addEventListener('input', function () { el('charCount').textContent = this.value.length; });

    window.openCreatePreMatchModal = open;
    window.closeCreatePreMatchModal = close;
})();
</script>
