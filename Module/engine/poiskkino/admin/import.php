<?php
// Импорт: textarea со списком Kinopoisk ID/ссылок, AJAX-цикл шагов Import::step с прогрессом,
// отчёт запрошено/создано/не найдено, остановка на 403 с кнопкой «продолжить» и «Обновить тариф».
// Гейт квоты — внутри Import::step (quotaSufficient перед каждым батчем + стоп на ApiLimitException),
// поэтому отдельного предрасчёта бюджета в UI нет: импорт сам не пробьёт суточный лимит.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

$pkConfig = poiskkino_config();
$pkActivePage = 'import';
$pkNavItems = ['main' => 'Главная', 'settings' => 'Настройки', 'import' => 'Импорт', 'log' => 'Журнал'];

$pkNav = '<ul class="nav nav-tabs pk-page-nav">';
foreach ($pkNavItems as $pkSlug => $pkLabel) {
    $pkNav .= '<li class="' . ($pkSlug === $pkActivePage ? 'active' : '') . '">'
        . '<a href="?mod=poiskkino&amp;pk_page=' . $pkSlug . '">' . $pkLabel . '</a></li>';
}
$pkNav .= '</ul>';

$pkAjaxUrl = rtrim((string)$config['http_home_url'], '/') . '/admin.php?mod=poiskkino&pk_ajax=1';

$content = $pkNav . '
<div class="panel panel-default pk-import-box">
    <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-cloud-download"></i> Импорт по списку ID Кинопоиска</h3>
    </div>
    <div class="panel-body">
        <p class="pk-series-hint">Модуль создаст пост на каждый ID, а уже импортированные обновит.</p>
        <div class="form-group">
            <label for="pk-import-ids">ID или ссылки на Кинопоиск — по одному в строке</label>
            <textarea id="pk-import-ids" class="form-control" rows="6"
                placeholder="301&#10;258687&#10;https://www.kinopoisk.ru/film/301/"></textarea>
        </div>
        <div class="pk-import-actions">
            <button type="button" id="pk-import-start" class="btn btn-primary">
                <i class="fa fa-play"></i> Начать импорт
            </button>
            <button type="button" id="pk-import-continue" class="btn btn-primary" style="display:none;">
                <i class="fa fa-play-circle"></i> Продолжить
            </button>
        </div>

        <div id="pk-import-error" class="alert alert-danger" style="display:none;"></div>
        <div id="pk-import-limited" class="alert alert-warning" style="display:none;">
            <p id="pk-import-limited-text"></p>
            <a id="pk-import-dashboard-link" class="btn btn-warning btn-sm" href="#" target="_blank" rel="noopener">
                <i class="fa fa-arrow-up"></i> Обновить тариф
            </a>
        </div>

        <div id="pk-import-progress-wrap" style="display:none;">
            <div class="progress">
                <div id="pk-import-progress-bar" class="progress-bar progress-bar-primary" role="progressbar"
                    style="width:0%;">0%</div>
            </div>
            <table class="table table-bordered pk-import-report">
                <tbody>
                    <tr>
                        <td>Обработано</td>
                        <td id="pk-import-report-processed">0 / 0</td>
                    </tr>
                    <tr>
                        <td>Создано</td>
                        <td id="pk-import-report-created">0</td>
                    </tr>
                    <tr>
                        <td>Обновлено</td>
                        <td id="pk-import-report-updated">0</td>
                    </tr>
                    <tr>
                        <td>Не найдено на Кинопоиске</td>
                        <td id="pk-import-report-missing">—</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div id="pk-import-done" class="alert alert-success" style="display:none;"></div>
    </div>
</div>

<div class="panel panel-default pk-series-box">
    <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-sitemap"></i> Импорт сериала</h3>
    </div>
    <div class="panel-body">
        <p class="pk-series-hint">Укажите сериал — модуль создаст пост на сам сериал, на каждый сезон и на каждую
            серию, заполнит их данными и свяжет ссылками. Запросы к ПоискКино тратятся один раз на сериал, а не на
            каждую серию.</p>
        <div class="form-group">
            <label for="pk-series-id">ID сериала или ссылка на Кинопоиск</label>
            <input type="text" id="pk-series-id" class="form-control"
                placeholder="Например: 404900 или https://www.kinopoisk.ru/series/404900/">
        </div>
        <div class="pk-import-actions">
            <button type="button" id="pk-series-start" class="btn btn-primary">
                <i class="fa fa-play"></i> Создать посты сезонов и серий
            </button>
            <button type="button" id="pk-series-continue" class="btn btn-primary" style="display:none;">
                <i class="fa fa-play-circle"></i> Продолжить
            </button>
        </div>

        <div id="pk-series-error" class="alert alert-danger" style="display:none;"></div>
        <div id="pk-series-limited" class="alert alert-warning" style="display:none;">
            <p id="pk-series-limited-text"></p>
            <a id="pk-series-dashboard-link" class="btn btn-warning btn-sm" href="#" target="_blank" rel="noopener">
                <i class="fa fa-arrow-up"></i> Обновить тариф
            </a>
        </div>

        <div id="pk-series-progress-wrap" style="display:none;">
            <div class="progress">
                <div id="pk-series-progress-bar" class="progress-bar progress-bar-primary" role="progressbar"
                    style="width:0%;">0%</div>
            </div>
            <table class="table table-bordered pk-import-report">
                <tbody>
                    <tr>
                        <td>Сезонов обработано</td>
                        <td id="pk-series-report-processed">0 / 0</td>
                    </tr>
                    <tr>
                        <td>Постов создано (сериал, сезоны, серии)</td>
                        <td id="pk-series-report-created">0</td>
                    </tr>
                    <tr>
                        <td>Постов обновлено</td>
                        <td id="pk-series-report-updated">0</td>
                    </tr>
                    <tr>
                        <td>Не создано</td>
                        <td id="pk-series-report-failed">—</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div id="pk-series-done" class="alert alert-success" style="display:none;"></div>
    </div>
</div>

<div class="panel panel-default pk-sync-box">
    <div class="panel-heading">
        <h3 class="panel-title"><i class="fa fa-link"></i> Синхронизировать связи</h3>
    </div>
    <div class="panel-body">
        <p class="pk-series-hint">Восстанавливает ссылки между постами сериала, сезонов и серий по номерам, которые
            модуль хранит в самих постах. Запросы к ПоискКино не тратятся, повторный запуск не навредит. Пригодится,
            если вы создавали посты вручную, переносили сайт или восстанавливали его из резервной копии.</p>
        <div class="pk-import-actions">
            <button type="button" id="pk-sync-start" class="btn btn-primary">
                <i class="fa fa-refresh"></i> Синхронизировать связи
            </button>
        </div>

        <div id="pk-sync-error" class="alert alert-danger" style="display:none;"></div>

        <div id="pk-sync-progress-wrap" style="display:none;">
            <table class="table table-bordered pk-import-report">
                <tbody>
                    <tr>
                        <td>Просмотрено постов</td>
                        <td id="pk-sync-report-scanned">0</td>
                    </tr>
                    <tr>
                        <td>Распознано постов модуля</td>
                        <td id="pk-sync-report-recognized">0</td>
                    </tr>
                    <tr>
                        <td>Сериалов</td>
                        <td id="pk-sync-report-series">0</td>
                    </tr>
                    <tr>
                        <td>Связей создано / обновлено</td>
                        <td id="pk-sync-report-links">0 / 0</td>
                    </tr>
                    <tr>
                        <td>Предупреждения</td>
                        <td id="pk-sync-report-anomalies">—</td>
                    </tr>
                    <tr>
                        <td>Ошибки</td>
                        <td id="pk-sync-report-errors">—</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div id="pk-sync-done" class="alert alert-success" style="display:none;"></div>
    </div>
</div>

<style>
/* Табы модуля со своими явными цветами (см. main.php): нативный .nav-tabs на скинах DLE 19/2026
   красит текст белым по светлому фону → пропадал. Scope по .pk-page-nav + !important. */
.pk-page-nav{margin:0 0 15px;padding:0;list-style:none;border-bottom:1px solid #ddd;overflow:hidden;background:none !important;box-shadow:none !important}
.pk-page-nav>li{float:left;margin:0 4px -1px 0}
.pk-page-nav>li>a{display:block;padding:8px 15px;color:#333 !important;background:#fafafa !important;border:1px solid #ddd;border-bottom:0;border-radius:4px 4px 0 0;text-decoration:none;font-weight:400;line-height:20px}
.pk-page-nav>li>a:hover,.pk-page-nav>li>a:focus{color:#23527c !important;background:#eef3f7 !important}
.pk-page-nav>li.active>a,.pk-page-nav>li.active>a:hover{color:#23527c !important;background:#fff !important;font-weight:600;cursor:default}
.pk-import-actions { margin-bottom: 15px; }
.pk-import-actions .btn { margin-right: 8px; }
.pk-import-report td:first-child { width: 220px; font-weight: bold; }
.pk-series-box { margin-top: 20px; }
.pk-sync-box { margin-top: 20px; }
.pk-series-hint { color: #555; margin-bottom: 15px; }
.pk-sync-anomalies { margin: 0; padding-left: 18px; }
.pk-sync-anomalies li { color: #8a6d3b; }
.pk-sync-errors li { color: #a94442; }
</style>

<script>
(function () {
    "use strict";

    var PK_AJAX_URL = ' . json_encode($pkAjaxUrl) . ';
    var PK_USER_HASH = ' . json_encode((string)$dle_login_hash) . ';
    var PK_DASHBOARD_URL = ' . json_encode((string)($pkConfig['dashboard_url'] ?? '')) . ';

    var idsEl = document.getElementById("pk-import-ids");
    var startBtn = document.getElementById("pk-import-start");
    var continueBtn = document.getElementById("pk-import-continue");
    var errorEl = document.getElementById("pk-import-error");
    var limitedEl = document.getElementById("pk-import-limited");
    var limitedTextEl = document.getElementById("pk-import-limited-text");
    var dashboardLinkEl = document.getElementById("pk-import-dashboard-link");
    var progressWrapEl = document.getElementById("pk-import-progress-wrap");
    var progressBarEl = document.getElementById("pk-import-progress-bar");
    var reportProcessedEl = document.getElementById("pk-import-report-processed");
    var reportCreatedEl = document.getElementById("pk-import-report-created");
    var reportUpdatedEl = document.getElementById("pk-import-report-updated");
    var reportMissingEl = document.getElementById("pk-import-report-missing");
    var doneEl = document.getElementById("pk-import-done");

    dashboardLinkEl.href = PK_DASHBOARD_URL;

    var lastState = null;
    var running = false;

    function hideCallouts() {
        errorEl.style.display = "none";
        limitedEl.style.display = "none";
        doneEl.style.display = "none";
    }

    function showError(message) {
        errorEl.textContent = message;
        errorEl.style.display = "block";
    }

    /** Структурная ошибка adminajax (auth/limit/csrf/forbidden/server/bad_request) → текст пользователю. */
    // Приписывает точку, если сообщение сервера ею не оканчивается — иначе фразы слипаются.
    function pkEndPunct(s) {
        s = (s || "").trim();
        return s && !/[.!?…]$/.test(s) ? s + "." : s;
    }

    function describeError(json) {
        if (json.error === "auth") {
            var reason = pkEndPunct(json.message);
            var head = reason ? ("Ключ не работает: " + reason) : "Ключ не работает.";
            return head + " Проверьте ключ в настройках или получите новый в личном кабинете ПоискКино.";
        }
        if (json.error === "limit") {
            // json.message уже сообщает про лимит (ответ API или фолбэк «Дневной лимит запросов
            // исчерпан») — не дублируем фразу, показываем как есть.
            return pkEndPunct(json.message) || "Дневной лимит запросов исчерпан.";
        }
        if (json.error === "csrf" || json.error === "forbidden") {
            return "Страница устарела. Обновите её и повторите.";
        }
        return json.message || ("Ошибка: " + json.error);
    }

    function pkPost(action, params, requireCsrf) {
        var body = new URLSearchParams(params || {});
        body.set("action", action);
        if (requireCsrf) {
            body.set("user_hash", PK_USER_HASH);
        }
        return fetch(PK_AJAX_URL, { method: "POST", body: body, credentials: "same-origin" })
            .then(function (res) {
                return res.json().catch(function () {
                    throw new Error("Сервер ответил непонятным образом. Повторите; если повторяется — посмотрите вкладку «Журнал».");
                });
            });
    }

    function updateProgress(state) {
        progressWrapEl.style.display = "block";
        var total = state.total || 0;
        var processed = state.processed || 0;
        var pct = total > 0 ? Math.round((processed / total) * 100) : 0;
        progressBarEl.style.width = pct + "%";
        progressBarEl.textContent = pct + "%";
        reportProcessedEl.textContent = processed + " / " + total;
        reportCreatedEl.textContent = state.created || 0;
        reportUpdatedEl.textContent = state.updated || 0;
        var missing = state.missing || [];
        reportMissingEl.textContent = missing.length > 0 ? missing.join(", ") : "—";
    }

    function showLimited(state) {
        limitedTextEl.textContent = "Дневной лимит запросов исчерпан, обновится в " + (state.reset_human || "неизвестно") + ". Нажмите «Продолжить» после этого времени — импорт пойдёт дальше с того же места.";
        limitedEl.style.display = "block";
        continueBtn.style.display = "inline-block";
    }

    function showDone(state) {
        doneEl.textContent = "Импорт завершён: создано " + (state.created || 0) + ", обновлено "
            + (state.updated || 0) + ", не найдено " + ((state.missing || []).length) + ".";
        doneEl.style.display = "block";
        continueBtn.style.display = "none";
    }

    function setRunning(isRunning) {
        running = isRunning;
        startBtn.disabled = isRunning;
        continueBtn.disabled = isRunning;
    }

    function runLoop(firstParams) {
        if (running) { return; }
        setRunning(true);
        hideCallouts();

        function step(params) {
            return pkPost("import_step", params, true).then(function (json) {
                if (!json.ok) {
                    showError(describeError(json));
                    setRunning(false);
                    return;
                }
                lastState = json.state;
                updateProgress(lastState);

                if (lastState.limited) {
                    showLimited(lastState);
                    setRunning(false);
                    return;
                }
                if (lastState.done) {
                    showDone(lastState);
                    setRunning(false);
                    return;
                }
                return step({ state: JSON.stringify(lastState) });
            }, function (err) {
                showError("Не удалось связаться с сервером: " + err.message);
                setRunning(false);
            });
        }

        step(firstParams);
    }

    startBtn.addEventListener("click", function () {
        var raw = idsEl.value;
        if (!raw.trim()) {
            showError("Список ID пуст — вставьте хотя бы один ID или ссылку.");
            return;
        }
        hideCallouts();
        runLoop({ ids: raw });
    });

    continueBtn.addEventListener("click", function () {
        if (!lastState) { return; }
        runLoop({ state: JSON.stringify(lastState) });
    });

    // --- Импорт сериала: пост на каждый эпизод (отдельный цикл, общие хелперы pkPost/describeError) ---

    var seriesIdEl = document.getElementById("pk-series-id");
    var seriesStartBtn = document.getElementById("pk-series-start");
    var seriesContinueBtn = document.getElementById("pk-series-continue");
    var seriesErrorEl = document.getElementById("pk-series-error");
    var seriesLimitedEl = document.getElementById("pk-series-limited");
    var seriesLimitedTextEl = document.getElementById("pk-series-limited-text");
    var seriesDashboardLinkEl = document.getElementById("pk-series-dashboard-link");
    var seriesProgressWrapEl = document.getElementById("pk-series-progress-wrap");
    var seriesProgressBarEl = document.getElementById("pk-series-progress-bar");
    var seriesReportProcessedEl = document.getElementById("pk-series-report-processed");
    var seriesReportCreatedEl = document.getElementById("pk-series-report-created");
    var seriesReportUpdatedEl = document.getElementById("pk-series-report-updated");
    var seriesReportFailedEl = document.getElementById("pk-series-report-failed");
    var seriesDoneEl = document.getElementById("pk-series-done");

    seriesDashboardLinkEl.href = PK_DASHBOARD_URL;

    var seriesLastState = null;
    var seriesRunning = false;

    /** Извлекает Kinopoisk ID из ввода: число после /film/ или /series/ в ссылке, либо чистое число. */
    function pkExtractSeriesId(raw) {
        var s = (raw || "").trim();
        var m = s.match(/\/(?:film|series)\/(\d+)/i);
        if (m) { return parseInt(m[1], 10); }
        if (/^\d+$/.test(s)) { return parseInt(s, 10); }
        return 0;
    }

    function seriesHideCallouts() {
        seriesErrorEl.style.display = "none";
        seriesLimitedEl.style.display = "none";
        seriesDoneEl.style.display = "none";
    }

    function seriesShowError(message) {
        seriesErrorEl.textContent = message;
        seriesErrorEl.style.display = "block";
    }

    function seriesUpdateProgress(state) {
        seriesProgressWrapEl.style.display = "block";
        var total = state.total || 0;
        var processed = state.processed || 0;
        var pct = total > 0 ? Math.round((processed / total) * 100) : 0;
        seriesProgressBarEl.style.width = pct + "%";
        seriesProgressBarEl.textContent = pct + "%";
        seriesReportProcessedEl.textContent = processed + " / " + total;
        seriesReportCreatedEl.textContent = state.created || 0;
        seriesReportUpdatedEl.textContent = state.updated || 0;
        var failed = state.failed || [];
        seriesReportFailedEl.textContent = failed.length > 0 ? failed.join(", ") : "—";
    }

    function seriesShowLimited(state) {
        seriesLimitedTextEl.textContent = "Дневной лимит запросов исчерпан"
            + (state.reset_human ? ", обновится в " + state.reset_human : "") + ". Нажмите «Продолжить» после этого времени.";
        seriesLimitedEl.style.display = "block";
        seriesContinueBtn.style.display = "inline-block";
    }

    function seriesShowDone(state) {
        if (state.not_series) {
            seriesShowError("У этого ID нет сезонов: это фильм или список серий отсутствует. "
                + "Фильм добавьте прямо в редакторе новости — блок «Заполнить из ПоискКино».");
            return;
        }
        if (state.total === 0) {
            seriesShowError("У этого сериала не нашлось сезонов.");
            return;
        }
        seriesDoneEl.textContent = "Готово: создано " + (state.created || 0) + " постов, обновлено "
            + (state.updated || 0) + ", не создано " + ((state.failed || []).length)
            + " (сезонов — " + (state.total || 0) + "). Сериал, сезоны и серии связаны ссылками.";
        seriesDoneEl.style.display = "block";
        seriesContinueBtn.style.display = "none";
    }

    function seriesSetRunning(isRunning) {
        seriesRunning = isRunning;
        seriesStartBtn.disabled = isRunning;
        seriesContinueBtn.disabled = isRunning;
    }

    function seriesRunLoop(firstParams) {
        if (seriesRunning) { return; }
        seriesSetRunning(true);
        seriesHideCallouts();

        function step(params) {
            return pkPost("import_series_step", params, true).then(function (json) {
                if (!json.ok) {
                    seriesShowError(describeError(json));
                    seriesSetRunning(false);
                    return;
                }
                seriesLastState = json.state;
                seriesUpdateProgress(seriesLastState);

                if (seriesLastState.error_message) {
                    seriesShowError(seriesLastState.error_message);
                    seriesSetRunning(false);
                    return;
                }
                if (seriesLastState.limited) {
                    seriesShowLimited(seriesLastState);
                    seriesSetRunning(false);
                    return;
                }
                if (seriesLastState.done) {
                    seriesShowDone(seriesLastState);
                    seriesSetRunning(false);
                    return;
                }
                return step({ state: JSON.stringify(seriesLastState) });
            }, function (err) {
                seriesShowError("Не удалось связаться с сервером: " + err.message);
                seriesSetRunning(false);
            });
        }

        step(firstParams);
    }

    seriesStartBtn.addEventListener("click", function () {
        var id = pkExtractSeriesId(seriesIdEl.value);
        if (id <= 0) {
            seriesHideCallouts();
            seriesShowError("Укажите числовой ID сериала или ссылку вида kinopoisk.ru/series/NNN/.");
            return;
        }
        seriesHideCallouts();
        seriesRunLoop({ series_id: String(id) });
    });

    seriesContinueBtn.addEventListener("click", function () {
        if (!seriesLastState) { return; }
        seriesRunLoop({ state: JSON.stringify(seriesLastState) });
    });

    // --- Синхронизация связей: разовый вызов (не цикл), без запросов к API. ---

    var syncStartBtn = document.getElementById("pk-sync-start");
    var syncErrorEl = document.getElementById("pk-sync-error");
    var syncProgressWrapEl = document.getElementById("pk-sync-progress-wrap");
    var syncScannedEl = document.getElementById("pk-sync-report-scanned");
    var syncRecognizedEl = document.getElementById("pk-sync-report-recognized");
    var syncSeriesEl = document.getElementById("pk-sync-report-series");
    var syncLinksEl = document.getElementById("pk-sync-report-links");
    var syncAnomaliesEl = document.getElementById("pk-sync-report-anomalies");
    var syncErrorsEl = document.getElementById("pk-sync-report-errors");
    var syncDoneEl = document.getElementById("pk-sync-done");

    var SYNC_LIST_CAP = 50; // не раздуваем таблицу на тысячах аномалий — показываем первые N + «ещё K»

    /** Рисует список строк (аномалии/ошибки) в ячейку с усечением; пустой — «—». */
    function syncRenderList(cell, items, cls) {
        if (!items || items.length === 0) {
            cell.textContent = "—";
            return;
        }
        var ul = document.createElement("ul");
        ul.className = "pk-sync-anomalies " + cls;
        var shown = items.slice(0, SYNC_LIST_CAP);
        for (var i = 0; i < shown.length; i++) {
            var li = document.createElement("li");
            li.textContent = shown[i];
            ul.appendChild(li);
        }
        cell.textContent = "";
        cell.appendChild(ul);
        if (items.length > shown.length) {
            var more = document.createElement("div");
            more.textContent = "…и ещё " + (items.length - shown.length);
            cell.appendChild(more);
        }
    }

    function syncSetRunning(isRunning) {
        syncStartBtn.disabled = isRunning;
    }

    syncStartBtn.addEventListener("click", function () {
        syncErrorEl.style.display = "none";
        syncDoneEl.style.display = "none";
        syncSetRunning(true);

        pkPost("sync_links", {}, true).then(function (json) {
            syncSetRunning(false);
            if (!json.ok) {
                syncErrorEl.textContent = describeError(json);
                syncErrorEl.style.display = "block";
                return;
            }
            var r = json.report || {};
            syncProgressWrapEl.style.display = "block";
            syncScannedEl.textContent = r.scanned || 0;
            syncRecognizedEl.textContent = (r.recognized || 0)
                + ((r.skipped || 0) > 0 ? " (пропущено " + r.skipped + ")" : "");
            syncSeriesEl.textContent = r.series || 0;
            syncLinksEl.textContent = (r.link_created || 0) + " / " + (r.link_updated || 0);
            syncRenderList(syncAnomaliesEl, r.anomalies || [], "");
            syncRenderList(syncErrorsEl, r.errors || [], "pk-sync-errors");

            syncDoneEl.textContent = "Готово: связей создано/обновлено — "
                + ((r.link_created || 0) + (r.link_updated || 0))
                + ". Навигация сериалов строится динамически на страницах — отдельная пересборка не нужна"
                + ((r.errors || []).length > 0 ? " (были ошибки — смотрите таблицу)" : "") + ".";
            syncDoneEl.style.display = "block";
        }, function (err) {
            syncSetRunning(false);
            syncErrorEl.textContent = "Не удалось связаться с сервером: " + err.message;
            syncErrorEl.style.display = "block";
        });
    });
})();
</script>
';

echoheader('<i class="fa fa-film"></i> ПоискКино', 'Импорт');
echo $content;
echofooter();
