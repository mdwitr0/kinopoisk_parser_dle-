// UI редактора новости (§8.1 contract): живые подсказки поиска (debounce, без обязательной
// кнопки), выбор результата, навигатор сезонов/эпизодов сериала (вкладки сезонов + список
// эпизодов, заменяет собой подсказки), заполнение полей ТЕКУЩЕГО поста по маппингу. Единица
// заполнения — серия (клик по серии = инфо о серии) либо фильм/инфо о сериале. Пакетное создание
// отдельных страниц всех сезонов и серий — отдельный экран «Импорт», не здесь.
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

    function pkMovieIsSeries(movie) {
        return !!(movie.is_series || movie.isSeries);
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

    // ---- поиск (живые подсказки) ---------------------------------------------------

    function pkSpinner(on) {
        var el = document.getElementById('pk-search-spinner');
        if (el) {
            el.style.display = on ? 'block' : 'none';
        }
    }

    function pkRenderResults(list) {
        var container = document.getElementById('pk-search-results');
        if (!container) {
            return;
        }
        container.innerHTML = '';
        pkClearSeasons(); // новые подсказки заменяют собой открытый навигатор

        list.forEach(function (movie) {
            var id = pkMovieId(movie);
            if (!id) {
                return;
            }

            var poster = pkMoviePoster(movie);
            var posterHtml = poster
                ? '<img class="pk-result-poster" src="' + pkEscapeHtml(poster) + '" alt="">'
                : '<div class="pk-result-poster"></div>';

            var isSeries = pkMovieIsSeries(movie);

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

            // Сериалам подсказываем прямо в результате, что клик откроет сезоны/эпизоды.
            var seriesHint = isSeries
                ? '<span class="pk-result-badge">сериал · сезоны и эпизоды</span>'
                : '';

            var item = document.createElement('div');
            item.className = 'pk-result-item';
            item.innerHTML = posterHtml +
                '<div class="pk-result-info">' +
                '<div class="pk-result-title">' + pkEscapeHtml(pkMovieName(movie)) + seriesHint + '</div>' +
                '<div class="pk-result-meta">' + pkEscapeHtml(metaParts.join(' · ')) + '</div>' +
                '</div>';
            item.addEventListener('click', function () {
                if (isSeries) {
                    // Сериал: открываем навигатор сезонов/эпизодов вместо подсказок.
                    pkOpenNavigator(id, pkMovieName(movie));
                } else {
                    pkClearResults();
                    pkClearSeasons();
                    pkDoFill(id);
                }
            });

            container.appendChild(item);
        });
    }

    // Ввод числа — тоже подсказка (карточка-действие), а не молчаливый автозалив: клик
    // подтверждает намерение (сериал откроет навигатор, фильм заполнит пост).
    function pkRenderIdSuggestion(id) {
        var container = document.getElementById('pk-search-results');
        if (!container) {
            return;
        }
        container.innerHTML = '';
        pkClearSeasons();

        var item = document.createElement('div');
        item.className = 'pk-result-item';
        item.innerHTML = '<div class="pk-result-poster"></div>' +
            '<div class="pk-result-info">' +
            '<div class="pk-result-title">Открыть Kinopoisk ID ' + pkEscapeHtml(id) + '</div>' +
            '<div class="pk-result-meta">Заполнить пост по этому ID</div>' +
            '</div>';
        item.addEventListener('click', function () {
            pkClearResults();
            pkClearSeasons();
            pkDoFill(String(id));
        });
        container.appendChild(item);
    }

    function pkDoSearch(query) {
        if (pkBusy) {
            return;
        }
        pkBusy = true;
        pkSpinner(true);
        pkSetStatus('', '');

        pkRequest('search', { q: query })
            .then(function (data) {
                pkBusy = false;
                pkSpinner(false);
                if (pkHandleApiError(data)) {
                    return;
                }
                var results = (data && (data.results || data.docs)) || [];
                if (!results.length) {
                    pkClearResults();
                    pkSetStatus('Ничего не найдено по запросу «' + pkEscapeHtml(query) + '».', 'info');
                    return;
                }
                pkSetStatus('', '');
                pkRenderResults(results);
            })
            .catch(function (err) {
                pkBusy = false;
                pkSpinner(false);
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

    // Плоский текст (описание из API) → HTML для визуального редактора: экранируем и переносы в <br>.
    function pkTextToHtml(text) {
        return pkEscapeHtml(text).replace(/\r\n|\r|\n/g, '<br>');
    }

    // Запись в поле текста поста (short_story/full_story). Просто выставить textarea.value НЕ
    // работает, когда включён визуальный редактор DLE: textarea скрыта, а на submit редактор
    // перезаписывает её своим буфером — наше значение пропадало (описание не сохранялось). Поэтому
    // пишем И в textarea (режим «исходник/BBCode» + персистируемое поле), И в буфер редактора, если
    // инстанс есть. DLE 14–20 использует Froala 2 (jQuery) ЛИБО TinyMCE — какой включён в настройках;
    // поддерживаем оба (+ CKEditor на случай иной сборки). Нет ни одного инстанса (визуальный
    // редактор выключен) — работает только textarea, и этого достаточно.
    function pkSetEditorText(name, value) {
        if (value === undefined || value === null) {
            return;
        }
        var text = String(value);
        var els = document.getElementsByName(name);
        for (var i = 0; i < els.length; i++) {
            els[i].value = text;
        }

        var htmlValue = pkTextToHtml(text);

        // TinyMCE (4/5): инстанс по id textarea.
        var tiny = window.tinymce || window.tinyMCE;
        if (tiny && typeof tiny.get === 'function') {
            for (var j = 0; j < els.length; j++) {
                var ed = els[j].id ? tiny.get(els[j].id) : null;
                if (ed && typeof ed.setContent === 'function') {
                    ed.setContent(htmlValue);
                }
            }
        }

        // Froala 2 (jQuery-плагин DLE): активный редактор новостей нередко Froala. Инстанс —
        // $(el).data('froala.editor'); контент ставим через html.set. jQuery на странице
        // редактора DLE всегда есть (Froala от него зависит); используем его оппортунистически.
        if (window.jQuery) {
            for (var f = 0; f < els.length; f++) {
                try {
                    var $el = window.jQuery(els[f]);
                    if ($el.data && $el.data('froala.editor') && typeof $el.froalaEditor === 'function') {
                        $el.froalaEditor('html.set', htmlValue);
                    }
                } catch (e) {
                    // Расхождение версии Froala не должно ронять заполнение — textarea уже выставлена.
                }
            }
        }

        // CKEditor (иные сборки DLE): инстанс по id.
        if (window.CKEDITOR && window.CKEDITOR.instances) {
            for (var k = 0; k < els.length; k++) {
                var inst = els[k].id ? window.CKEDITOR.instances[els[k].id] : null;
                if (inst && typeof inst.setData === 'function') {
                    inst.setData(htmlValue);
                }
            }
        }
    }

    function pkSetXfieldValue(fieldName, value) {
        if (value === undefined || value === null) {
            return;
        }
        // DLE-паттерн, подтверждённый по engine/inc/xfields.php: name="xfield[<имя>]" (НЕ "xf[...]").
        var els = document.getElementsByName('xfield[' + fieldName + ']');
        if (els.length === 0) {
            // Настроенного доп-поля нет в форме: поле удалено или отключено в админке DLE
            // (с DLE 19.1 доп-поле можно скрыть из формы, не удаляя). Значение НЕ запишется —
            // не молчим об этом: иначе связка с Кинопоиском тихо потерялась бы без следа.
            if (window.console && console.warn) {
                console.warn('PoiskkinoDle: доп-поле «' + fieldName + '» отсутствует в форме новости (удалено или скрыто в админке DLE) — значение не записано');
            }
            return;
        }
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
        pkSetEditorText('short_story', fill.short_story);
        pkSetEditorText('full_story', fill.full_story);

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

    function pkApplyFillDone(fill, kpId) {
        pkApplyFill(fill);
        pkClearResults();
        pkClearSeasons();
        pkSetStatus('Поля заполнены из КП ' + pkEscapeHtml(kpId) + ' «' + pkEscapeHtml(fill.title || '') + '».', 'info');
    }

    // Фильм → заполняем пост сразу. Сериал → открываем навигатор (вкладки сезонов + эпизоды);
    // карточку сериала держим для кнопки «Заполнить информацию о сериале» (без повторного запроса).
    // forceWhole=true — заполнить пост данными сериала целиком (кнопка в навигаторе).
    function pkDoFill(kpId, forceWhole) {
        if (pkBusy) {
            return;
        }
        pkBusy = true;
        pkSpinner(true);
        pkSetStatus('Загрузка карточки КП ' + pkEscapeHtml(kpId) + '…', 'info');

        pkRequest('fill', { kp_id: kpId })
            .then(function (data) {
                pkBusy = false;
                pkSpinner(false);
                if (pkHandleApiError(data)) {
                    return;
                }
                var fill = data && data.fill;
                if (!fill) {
                    pkSetStatus('Пустой ответ ПоискКино при заполнении.', 'error');
                    return;
                }
                if (data.is_series && !forceWhole) {
                    pkClearResults();
                    pkOpenNavigator(kpId, fill.title, fill);
                    return;
                }
                pkApplyFillDone(fill, kpId);
            })
            .catch(function (err) {
                pkBusy = false;
                pkSpinner(false);
                pkHandleTransportError(err);
            });
    }

    // ---- навигатор сезонов/эпизодов (§8.1 contract) -------------------------------
    // Открывается кликом по сериалу и ЗАМЕНЯЕТ собой список подсказок. Один запрос /v1.4/season
    // (кэш 1ч) отдаёт все сезоны с готовым fill каждого эпизода; переключение вкладок и клик по
    // серии — из памяти, без новых запросов. Заполняет пост серия (или инфо о сериале), не сезон.

    function pkSeasonsContainer() {
        return document.getElementById('pk-seasons');
    }

    function pkClearSeasons() {
        var c = pkSeasonsContainer();
        if (c) {
            c.innerHTML = '';
        }
    }

    // Скелетон на время запроса /season — видимый прогресс, чтобы не казалось, что зависло.
    function pkNavSkeleton() {
        var c = pkSeasonsContainer();
        if (!c) {
            return;
        }
        c.innerHTML = '<div class="pk-nav"><div class="pk-skeleton">' +
            '<div class="pk-skel-bar w60"></div><div class="pk-skel-bar w80"></div>' +
            '<div class="pk-skel-bar w40"></div><div class="pk-skel-bar w80"></div>' +
            '<div class="pk-skel-bar w60"></div></div></div>';
    }

    function pkOpenNavigator(kpId, name, wholeFill) {
        if (pkBusy) {
            return;
        }
        pkBusy = true;
        pkClearResults();
        pkNavSkeleton();
        pkSetStatus('Сериал «' + pkEscapeHtml(name || ('KP ' + kpId)) + '»: загрузка сезонов…', 'info');

        pkRequest('seasons', { kp_id: kpId })
            .then(function (data) {
                pkBusy = false;
                if (pkHandleApiError(data)) {
                    // Ошибка (401/лимит/сеть) уже показана в статусе — навигатор прячем.
                    pkClearSeasons();
                    return;
                }
                pkRenderNavigator(kpId, name, wholeFill, (data && data.seasons) || []);
            })
            .catch(function (err) {
                pkBusy = false;
                pkClearSeasons();
                pkHandleTransportError(err);
            });
    }

    function pkRenderNavigator(kpId, name, wholeFill, seasons) {
        var c = pkSeasonsContainer();
        if (!c) {
            return;
        }

        if (!seasons.length) {
            c.innerHTML = '<div class="pk-nav"><div class="pk-nav-status">По этому сериалу нет данных о сезонах.</div></div>';
            pkSetStatus('', '');
            return;
        }

        c.innerHTML = '';
        var nav = document.createElement('div');
        nav.className = 'pk-nav';

        // Шапка: назад к поиску, название, «Заполнить информацию о сериале».
        var head = document.createElement('div');
        head.className = 'pk-nav-head';

        var back = document.createElement('button');
        back.type = 'button';
        back.className = 'pk-nav-back';
        back.innerHTML = '<i class="fa fa-arrow-left"></i> Поиск';
        back.addEventListener('click', function () {
            pkClearSeasons();
            pkSetStatus('', '');
            var input = document.getElementById('pk-search-input');
            if (input) {
                input.focus();
            }
        });
        head.appendChild(back);

        var title = document.createElement('div');
        title.className = 'pk-nav-title';
        title.textContent = '«' + (name || ('KP ' + kpId)) + '» — сериал';
        head.appendChild(title);

        var wholeBtn = document.createElement('button');
        wholeBtn.type = 'button';
        wholeBtn.className = 'btn btn-default btn-xs';
        wholeBtn.innerHTML = '<i class="fa fa-film position-left"></i>Заполнить информацию о сериале';
        wholeBtn.addEventListener('click', function () {
            if (wholeFill) {
                pkApplyFillDone(wholeFill, kpId); // карточка уже загружена — без запроса
            } else {
                pkDoFill(kpId, true); // дозагрузить карточку сериала и залить инфо о сериале
            }
        });
        head.appendChild(wholeBtn);
        nav.appendChild(head);

        // Вкладки сезонов — только навигация (не заполняют пост).
        var tabs = document.createElement('div');
        tabs.className = 'pk-nav-tabs';
        var epWrap = document.createElement('div');
        epWrap.className = 'pk-nav-episodes';

        var tabEls = [];
        seasons.forEach(function (season, idx) {
            var tab = document.createElement('button');
            tab.type = 'button';
            tab.className = 'pk-tab' + (idx === 0 ? ' is-active' : '');
            var count = season.episodes_count || (season.episodes ? season.episodes.length : 0);
            tab.textContent = 'Сезон ' + season.number + ' · ' + count;
            tab.addEventListener('click', function () {
                for (var k = 0; k < tabEls.length; k++) {
                    tabEls[k].className = 'pk-tab';
                }
                tab.className = 'pk-tab is-active';
                pkRenderEpisodeList(epWrap, season);
            });
            tabEls.push(tab);
            tabs.appendChild(tab);
        });
        nav.appendChild(tabs);
        nav.appendChild(epWrap);
        c.appendChild(nav);

        pkRenderEpisodeList(epWrap, seasons[0]);
        pkSetStatus('Сериал «' + pkEscapeHtml(name || ('KP ' + kpId)) + '»: «Заполнить информацию о сериале» — данные шоу в этот пост; клик по серии — информация об этой серии.', 'info');
    }

    function pkRenderEpisodeList(wrap, season) {
        wrap.innerHTML = '';
        var eps = season.episodes || [];
        if (!eps.length) {
            wrap.innerHTML = '<div class="pk-nav-status">В этом сезоне нет серий.</div>';
            return;
        }
        var cap = document.createElement('div');
        cap.className = 'pk-ep-label';
        cap.textContent = 'Заполнить информацию о серии — выберите серию:';
        wrap.appendChild(cap);
        eps.forEach(function (ep) {
            var row = document.createElement('div');
            row.className = 'pk-episode';
            row.title = 'Заполнить информацию о серии ' + season.number + '·' + ep.number;

            var num = document.createElement('span');
            num.className = 'pk-ep-num';
            num.textContent = season.number + '·' + ep.number;

            var nm = document.createElement('span');
            nm.className = 'pk-ep-name' + (ep.name ? '' : ' pk-ep-empty');
            nm.textContent = ep.name || 'без названия';

            var act = document.createElement('span');
            act.className = 'pk-ep-fill';
            act.textContent = 'Заполнить';

            row.appendChild(num);
            row.appendChild(nm);
            row.appendChild(act);
            row.addEventListener('click', function () {
                pkPickFill(ep.fill, 'Серия ' + season.number + '·' + ep.number + (ep.name ? ' «' + ep.name + '»' : ''));
            });
            wrap.appendChild(row);
        });
    }

    function pkFillIsEmpty(fill) {
        if (fill.title || fill.short_story || fill.full_story) {
            return false;
        }
        if (fill.xfields && Object.keys(fill.xfields).length) {
            return false;
        }
        if (Array.isArray(fill.categories) && fill.categories.length) {
            return false;
        }
        return true;
    }

    // Применение fill эпизода/сериала из уже загруженного дерева — без запроса к API.
    function pkPickFill(fill, label) {
        if (!fill) {
            pkSetStatus('Нет данных для «' + pkEscapeHtml(label) + '».', 'error');
            return;
        }
        // Без тихого no-op: пустой выбор (нечего писать) — честно сообщаем, что мапить нечего.
        if (pkFillIsEmpty(fill)) {
            pkSetStatus('У «' + pkEscapeHtml(label) + '» нет данных для заполнения — проверьте маппинг доп. полей эпизода в настройках.', 'info');
            return;
        }
        pkApplyFill(fill);
        pkSetStatus('Заполнено: ' + pkEscapeHtml(label) + '.', 'info');
    }

    // ---- триггеры: живые подсказки при вводе + Enter/кнопка --------------------------

    var pkSearchTimer = null;
    var PK_DEBOUNCE_MS = 350;
    var PK_MIN_CHARS = 2;

    function pkTriggerSearch() {
        var input = document.getElementById('pk-search-input');
        if (!input) {
            return;
        }
        var raw = input.value.trim();
        if (!raw) {
            pkClearResults();
            pkClearSeasons();
            pkSetStatus('Введите название или ID Кинопоиска.', 'info');
            return;
        }
        if (/^\d+$/.test(raw)) {
            // Целиком число — сразу заполняем по id (у сериала откроется навигатор).
            pkClearResults();
            pkClearSeasons();
            pkDoFill(raw);
        } else {
            pkDoSearch(raw);
        }
    }

    // Живые подсказки: debounce; число — карточка-действие (без автозалива), текст — поиск.
    function pkOnInput() {
        var input = document.getElementById('pk-search-input');
        if (!input) {
            return;
        }
        var raw = input.value.trim();

        if (pkSearchTimer) {
            clearTimeout(pkSearchTimer);
        }

        if (raw.length < PK_MIN_CHARS) {
            pkClearResults();
            pkClearSeasons();
            pkSetStatus('', '');
            return;
        }

        pkSearchTimer = setTimeout(function () {
            if (/^\d+$/.test(raw)) {
                pkRenderIdSuggestion(raw);
            } else {
                pkDoSearch(raw);
            }
        }, PK_DEBOUNCE_MS);
    }

    var pkInput = document.getElementById('pk-search-input');
    var pkBtn = document.getElementById('pk-search-btn');

    if (pkBtn) {
        pkBtn.addEventListener('click', pkTriggerSearch);
    }
    if (pkInput) {
        pkInput.addEventListener('input', pkOnInput);
        pkInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.keyCode === 13) {
                e.preventDefault();
                if (pkSearchTimer) {
                    clearTimeout(pkSearchTimer);
                }
                pkTriggerSearch();
            }
        });
    }
})();
