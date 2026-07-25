// UI редактора новости: поиск (Enter/кнопка, не на каждый символ; число = сразу by-id),
// выбор результата, заполнение полей формы по маппингу.
// Ванильный JS: jQuery на странице addnews/editnews есть, но не используем — модуль
// не должен зависеть от порядка загрузки чужих скриптов.
(function () {
    'use strict';

    if (!window.PoiskkinoDle || !window.PoiskkinoDle.ajaxUrl) {
        // Конфиг не выведен inc/news.php — честно молчим в консоль, а не падаем на fetch(undefined).
        console.error('PoiskkinoDle: конфигурация не найдена, поиск ПоискКино недоступен');
        return;
    }

    var pkBusy = false;

    // ---- запрос к adminajax.php --------------------------------------------------

    function pkRequest(action, params) {
        var body = new FormData();
        body.append('action', action);
        body.append('user_hash', window.PoiskkinoDle.userHash);
        for (var key in params) {
            if (Object.prototype.hasOwnProperty.call(params, key)) {
                body.append(key, params[key]);
            }
        }

        return fetch(window.PoiskkinoDle.ajaxUrl, {
            method: 'POST',
            body: body,
            credentials: 'same-origin'
        }).then(function (resp) {
            if (!resp.ok) {
                throw new Error('HTTP ' + resp.status);
            }
            return resp.json();
        });
    }

    // ---- статус/ошибки -------------------------------------------------------------

    function pkEscapeHtml(str) {
        return String(str === null || str === undefined ? '' : str).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
        });
    }

    function pkSetStatus(html, type) {
        var el = document.getElementById('pk-search-status');
        if (!el) {
            return;
        }
        el.innerHTML = html;
        el.className = 'pk-search-status' + (type ? ' pk-status-' + type : '');
    }

    function pkClearResults() {
        var el = document.getElementById('pk-search-results');
        if (el) {
            el.innerHTML = '';
        }
    }

    // Без тихих фолбэков: 401/403/прочие ошибки API — явное сообщение в UI, не no-op.
    function pkHandleApiError(data) {
        if (!data || data.ok !== false) {
            return false;
        }

        if (data.error === 'auth') {
            pkSetStatus(
                'Ключ не работает. <a href="' + pkEscapeHtml(window.PoiskkinoDle.dashboardUrl) + '" target="_blank" rel="noopener">Открыть дашборд</a>',
                'error'
            );
        } else if (data.error === 'limit') {
            var resetText = data.reset_human ? (' Сброс ' + pkEscapeHtml(data.reset_human) + '.') : '';
            pkSetStatus(
                'Суточный лимит исчерпан.' + resetText +
                ' <a class="btn bg-teal btn-xs btn-raised" href="' + pkEscapeHtml(window.PoiskkinoDle.dashboardUrl) + '" target="_blank" rel="noopener">Обновить тариф</a>',
                'error'
            );
        } else {
            pkSetStatus(pkEscapeHtml(data.message || 'Не удалось выполнить запрос к ПоискКино.'), 'error');
        }

        return true;
    }

    function pkHandleTransportError(err) {
        pkSetStatus('Ошибка запроса к ПоискКино: ' + pkEscapeHtml(err && err.message ? err.message : String(err)), 'error');
    }

    // ---- чтение полей карточки фильма (устойчиво к разным именам от adminajax) -----

    function pkMovieId(movie) {
        return movie.id || movie.kpId || movie.kp_id || null;
    }

    function pkMovieName(movie) {
        return movie.name || movie.alternativeName || movie.enName || ('KP ' + pkMovieId(movie));
    }

    function pkMovieRating(movie) {
        // adminajax отдаёт плоский rating_kp (тонкий DTO) — читаем его первым; вложенные
        // формы (rating.kp / rating-число) оставлены запасными, если источник изменится.
        if (movie.rating_kp || movie.rating_kp === 0) {
            return movie.rating_kp;
        }
        if (movie.rating && (movie.rating.kp || movie.rating.kp === 0)) {
            return movie.rating.kp;
        }
        if (typeof movie.rating === 'number') {
            return movie.rating;
        }
        return null;
    }

    function pkMoviePoster(movie) {
        // adminajax отдаёт poster уже строкой (previewUrl||url) — строку проверяем ПЕРВОЙ,
        // иначе ветка объекта поглотила бы строку и вернула '' (string.previewUrl === undefined).
        if (typeof movie.poster === 'string') {
            return movie.poster;
        }
        if (movie.poster && typeof movie.poster === 'object') {
            return movie.poster.previewUrl || movie.poster.url || '';
        }
        return '';
    }

    // ---- поиск ----------------------------------------------------------------------

    function pkRenderResults(list) {
        var container = document.getElementById('pk-search-results');
        if (!container) {
            return;
        }
        container.innerHTML = '';

        list.forEach(function (movie) {
            var id = pkMovieId(movie);
            if (!id) {
                return;
            }

            var poster = pkMoviePoster(movie);
            var posterHtml = poster
                ? '<img class="pk-result-poster" src="' + pkEscapeHtml(poster) + '" alt="">'
                : '<div class="pk-result-poster"></div>';

            var metaParts = [];
            if (movie.year) {
                metaParts.push(movie.year);
            }
            if (movie.type) {
                metaParts.push(movie.type);
            }
            metaParts.push('KP ' + id);
            var rating = pkMovieRating(movie);
            if (rating !== null && rating !== undefined && rating !== '') {
                metaParts.push('★ ' + rating);
            }

            var item = document.createElement('div');
            item.className = 'pk-result-item';
            item.innerHTML = posterHtml +
                '<div class="pk-result-info">' +
                '<div class="pk-result-title">' + pkEscapeHtml(pkMovieName(movie)) + '</div>' +
                '<div class="pk-result-meta">' + pkEscapeHtml(metaParts.join(' · ')) + '</div>' +
                '</div>';
            item.addEventListener('click', function () {
                pkDoFill(id);
            });

            container.appendChild(item);
        });
    }

    function pkDoSearch(query) {
        if (pkBusy) {
            return;
        }
        pkBusy = true;
        pkClearResults();
        pkSetStatus('Поиск…', 'info');

        pkRequest('search', { q: query })
            .then(function (data) {
                pkBusy = false;
                if (pkHandleApiError(data)) {
                    return;
                }
                var results = (data && (data.results || data.docs)) || [];
                if (!results.length) {
                    pkSetStatus('Ничего не найдено по запросу «' + pkEscapeHtml(query) + '».', 'info');
                    return;
                }
                pkSetStatus('', '');
                pkRenderResults(results);
            })
            .catch(function (err) {
                pkBusy = false;
                pkHandleTransportError(err);
            });
    }

    // ---- заполнение -----------------------------------------------------------------

    function pkSetFieldValue(name, value) {
        if (value === undefined || value === null) {
            return;
        }
        var els = document.getElementsByName(name);
        for (var i = 0; i < els.length; i++) {
            els[i].value = value;
        }
    }

    function pkSetXfieldValue(fieldName, value) {
        if (value === undefined || value === null) {
            return;
        }
        // DLE-паттерн, подтверждённый по engine/inc/xfields.php: name="xfield[<имя>]" (НЕ "xf[...]").
        var els = document.getElementsByName('xfield[' + fieldName + ']');
        for (var i = 0; i < els.length; i++) {
            els[i].value = value;
        }
    }

    function pkApplyCategories(ids) {
        if (!ids || !ids.length) {
            return;
        }
        var idSet = ids.map(function (v) { return String(v); });
        // name="category[]" — в форме DLE это <select multiple>, но пробуем и чекбоксы
        // на случай другой сборки формы (best-effort, без падения при иной структуре).
        var els = document.getElementsByName('category[]');
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            if (el.tagName === 'SELECT') {
                var applied = false;
                for (var j = 0; j < el.options.length; j++) {
                    if (idSet.indexOf(el.options[j].value) !== -1) {
                        el.options[j].selected = true;
                        applied = true;
                    }
                }
                if (applied) {
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                }
            } else if (el.type === 'checkbox' && idSet.indexOf(el.value) !== -1) {
                el.checked = true;
                el.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
    }

    function pkApplyFill(fill) {
        pkSetFieldValue('title', fill.title);
        pkSetFieldValue('short_story', fill.short_story);
        pkSetFieldValue('full_story', fill.full_story);

        if (fill.xfields && typeof fill.xfields === 'object') {
            for (var name in fill.xfields) {
                if (Object.prototype.hasOwnProperty.call(fill.xfields, name)) {
                    pkSetXfieldValue(name, fill.xfields[name]);
                }
            }
        }

        if (Array.isArray(fill.categories)) {
            pkApplyCategories(fill.categories);
        }
    }

    function pkDoFill(kpId) {
        if (pkBusy) {
            return;
        }
        pkBusy = true;
        pkSetStatus('Загрузка карточки КП ' + pkEscapeHtml(kpId) + '…', 'info');

        pkRequest('fill', { kp_id: kpId })
            .then(function (data) {
                pkBusy = false;
                if (pkHandleApiError(data)) {
                    return;
                }
                var fill = data && data.fill;
                if (!fill) {
                    pkSetStatus('Пустой ответ ПоискКино при заполнении.', 'error');
                    return;
                }
                pkApplyFill(fill);
                pkClearResults();
                pkSetStatus('Поля заполнены из КП ' + pkEscapeHtml(kpId) + ' «' + pkEscapeHtml(fill.title || '') + '».', 'info');
            })
            .catch(function (err) {
                pkBusy = false;
                pkHandleTransportError(err);
            });
    }

    // ---- триггер: Enter/кнопка, без автопоиска по символам ---------------------------

    function pkTriggerSearch() {
        var input = document.getElementById('pk-search-input');
        if (!input) {
            return;
        }
        var raw = input.value.trim();
        if (!raw) {
            pkSetStatus('Введите название или ID Кинопоиска.', 'info');
            return;
        }
        if (/^\d+$/.test(raw)) {
            // Целиком число — сразу заполняем по id, отдельного шага поиска не нужно.
            pkClearResults();
            pkDoFill(raw);
        } else {
            pkDoSearch(raw);
        }
    }

    var pkInput = document.getElementById('pk-search-input');
    var pkBtn = document.getElementById('pk-search-btn');

    if (pkBtn) {
        pkBtn.addEventListener('click', pkTriggerSearch);
    }
    if (pkInput) {
        pkInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.keyCode === 13) {
                e.preventDefault();
                pkTriggerSearch();
            }
        });
    }
})();
