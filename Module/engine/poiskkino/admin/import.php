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
        <h3 class="panel-title"><i class="fa fa-cloud-download"></i> Импорт по списку Kinopoisk ID</h3>
    </div>
    <div class="panel-body">
        <div class="form-group">
            <label for="pk-import-ids">Список ID или ссылок на Кинопоиск</label>
            <textarea id="pk-import-ids" class="form-control" rows="6"
                placeholder="Например: 301, 258687, https://www.kinopoisk.ru/film/301/, по одному на строку"></textarea>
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
                        <td>Не найдено</td>
                        <td id="pk-import-report-missing">—</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div id="pk-import-done" class="alert alert-success" style="display:none;"></div>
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
    function describeError(json) {
        if (json.error === "auth") {
            return "Ключ не работает: " + json.message + " Обновите ключ в настройках или на дашборде.";
        }
        if (json.error === "limit") {
            return "Суточный лимит исчерпан. " + json.message;
        }
        if (json.error === "csrf" || json.error === "forbidden") {
            return "Сессия устарела — обновите страницу и попробуйте снова. (" + json.message + ")";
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
                    throw new Error("Некорректный ответ сервера (не JSON)");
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
        limitedTextEl.textContent = "Суточный лимит API исчерпан, сброс в " + (state.reset_human || "неизвестно") + ".";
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
})();
</script>
';

echoheader('<i class="fa fa-film"></i> ПоискКино', 'Импорт по списку Kinopoisk ID');
echo $content;
echofooter();
