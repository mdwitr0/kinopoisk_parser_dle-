<?php
// Главная: виджет лимита ключа (TokenStatus::widgetData — бесплатный вызов /v1.5/token),
// версия модуля и плашка самообновления (SelfUpdater). Без тихих фолбэков: 401/403/пустой
// ключ/сетевая ошибка показываются явными предупреждениями, «Обновить тариф» — всегда в виджете.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

/** Полоска навигации по экранам модуля — идентична на всех страницах админки. */
function poiskkino_admin_nav_tabs(string $active): string
{
    $pages = [
        'main' => 'Главная',
        'settings' => 'Настройки',
        'import' => 'Импорт',
        'log' => 'Журнал',
    ];

    $html = '<ul class="nav nav-tabs pk-page-nav">';
    foreach ($pages as $slug => $title) {
        $liClass = $slug === $active ? ' class="active"' : '';
        $html .= '<li' . $liClass . '><a href="?mod=poiskkino&amp;pk_page=' . $slug . '">' . $title . '</a></li>';
    }
    $html .= '</ul>';

    return $html;
}

/** htmlspecialchars-обёртка для значений из API/конфига, попадающих в вёрстку. */
function poiskkino_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * URL для печати в href: пропускаем ТОЛЬКО http(s). manifest['url'] приходит из внешнего
 * update_manifest_url, и без allowlist схемы подменённый/скомпрометированный манифест мог бы
 * подсунуть javascript:-ссылку — при клике админа она выполнила бы код в origin админки DLE.
 * htmlspecialchars от этого не защищает (кавычки не при чём). Недопустимая схема → '' (ссылку
 * не рендерим, показываем честную ошибку манифеста, а не молча небезопасный href).
 */
function poiskkino_safe_url(string $url): string
{
    return preg_match('~^https?://~i', $url) === 1 ? $url : '';
}

/** Тело виджета лимита по состоянию из TokenStatus::widgetData(). Зеркалится в JS (pkRenderTokenWidgetBody). */
function poiskkino_token_widget_html(array $w): string
{
    $state = (string) ($w['state'] ?? 'error');
    $dashboardBtn = '<a href="' . poiskkino_h($w['dashboard_url'] ?? '') . '" target="_blank" class="btn btn-primary">'
        . '<i class="fa fa-arrow-circle-up"></i> Обновить тариф</a>';

    if ($state === 'ok' || $state === 'warn') {
        $resetHuman = (string) ($w['reset_human'] ?? '');

        // Безлимитный тариф: не показываем 12-значное requestsLimit и полосу «остатка» —
        // просто «Безлимит», чтобы виджет читался (иначе «99999998398 / 100000000000»).
        if (!empty($w['unlimited'])) {
            return '<div class="pk-limit-big"><span class="pk-limit-remaining">Безлимит</span></div>'
                . '<p>' . poiskkino_h($w['message'] ?? '') . '</p>'
                . $dashboardBtn;
        }

        $limit = (int) ($w['limit'] ?? 0);
        $remaining = (int) ($w['remaining'] ?? 0);
        $percent = $limit > 0 ? max(0, min(100, (int) round($remaining / $limit * 100))) : 0;
        $barClass = $state === 'ok' ? 'progress-bar-success' : 'progress-bar-warning';

        return '<div class="pk-limit-big"><span class="pk-limit-remaining">' . $remaining . '</span>'
            . '<span class="pk-limit-sep">/</span><span class="pk-limit-total">' . $limit . '</span>'
            . '<span class="pk-limit-label">запросов осталось</span></div>'
            . '<div class="progress"><div class="progress-bar ' . $barClass . '" style="width:' . $percent . '%"></div></div>'
            . '<p>' . poiskkino_h($w['message'] ?? '') . '</p>'
            . '<p>Лимит обновится: ' . poiskkino_h($resetHuman !== '' ? $resetHuman : 'неизвестно') . '</p>'
            . $dashboardBtn;
    }

    $alertClass = ($state === 'nokey' || $state === 'error') ? 'alert-warning' : 'alert-danger';
    $titles = [
        'nokey' => 'Ключ не задан',
        'dead' => 'Ключ не работает',
        'bad' => 'Лимит исчерпан',
        'error' => 'Нет связи с ПоискКино',
    ];
    $title = $titles[$state] ?? 'Статус неизвестен';
    $resetHuman = (string) ($w['reset_human'] ?? '');
    $resetLine = $resetHuman !== '' ? ('<p>Лимит обновится: ' . poiskkino_h($resetHuman) . '</p>') : '';

    // Ключа нет / не работает — главное действие «Получить ключ» (регистрация + выпуск токена),
    // а не «Обновить тариф» (управление тарифом бессмысленно без ключа). Показываем обе.
    $getKeyBtn = '';
    if (($state === 'nokey' || $state === 'dead') && !empty($w['get_key_url'])) {
        $getKeyBtn = '<a href="' . poiskkino_h($w['get_key_url']) . '" target="_blank" class="btn btn-success">'
            . '<i class="fa fa-key"></i> Получить ключ</a>';
    }

    return '<div class="alert ' . $alertClass . '"><h4>' . poiskkino_h($title) . '</h4>'
        . '<p>' . poiskkino_h($w['message'] ?? '') . '</p></div>' . $resetLine
        . '<div class="pk-actions">' . $getKeyBtn . $dashboardBtn . '</div>';
}

/**
 * CSS-модификатор панели виджета по состоянию — держим в паре с JS pkStatePanelClass().
 * Реальная админка DLE 19 на этом стенде собрана на Bootstrap/Limitless (.panel/.alert),
 * НЕ AdminLTE — классов .box/.callout в её CSS нет (проверено по application.css).
 */
function poiskkino_token_panel_class(string $state): string
{
    $map = [
        'ok' => 'panel-success',
        'warn' => 'panel-warning',
        'bad' => 'panel-danger',
        'dead' => 'panel-danger',
        'nokey' => 'panel-warning',
        'error' => 'panel-default',
    ];

    return $map[$state] ?? 'panel-default';
}

/**
 * Плашка самообновления. $manifest — свежепойманный ответ checkForUpdate() в ЭТОМ запросе
 * (сеть не дёргаем повторно в рендере), либо null, если проверка сейчас не подошла по сроку —
 * тогда известен только hasUpdate(). Зеркалится в JS (pkRenderSelfUpdateBanner) для кнопки
 * «Проверить обновления».
 */
function poiskkino_selfupdate_banner_html(?array $manifest, bool $hasUpdate, ?string $checkError, string $localVersion): string
{
    if ($checkError !== null) {
        return '<div class="alert alert-warning"><p>Не удалось проверить обновления: ' . poiskkino_h($checkError) . '</p></div>';
    }

    if ($manifest !== null) {
        $remoteVersion = (string) ($manifest['version'] ?? '');
        $isNewer = $remoteVersion !== '' && version_compare($remoteVersion, $localVersion, '>');

        if (!$isNewer) {
            return '<div class="alert alert-success"><p>Установлена последняя версия ' . poiskkino_h($localVersion) . '.</p></div>';
        }

        if (!empty($manifest['requires_reinstall'])) {
            $url = poiskkino_safe_url((string) ($manifest['url'] ?? ''));
            if ($url === '') {
                return '<div class="alert alert-danger"><h4>Требуется переустановка</h4>'
                    . '<p>Версию ' . poiskkino_h($remoteVersion) . ' нельзя скачать: в файле обновлений нет правильной '
                    . 'ссылки на архив. Скачайте новую версию на poiskkino.dev.</p></div>';
            }

            return '<div class="alert alert-warning"><h4>Требуется переустановка</h4>'
                . '<p>Версия ' . poiskkino_h($remoteVersion) . ' ставится только через менеджер плагинов DLE — '
                . 'автоматическое обновление её не поставит. Скачайте архив и установите его: <a href="' . poiskkino_h($url) . '" target="_blank">'
                . poiskkino_h($url) . '</a>.</p></div>';
        }

        $notes = is_array($manifest['notes'] ?? null) ? $manifest['notes'] : [];
        $notesHtml = '';
        if (!empty($notes)) {
            $notesHtml = '<ul>';
            foreach ($notes as $note) {
                $notesHtml .= '<li>' . poiskkino_h((string) $note) . '</li>';
            }
            $notesHtml .= '</ul>';
        }

        return '<div class="alert alert-info"><h4>Доступна версия ' . poiskkino_h($remoteVersion) . '</h4>' . $notesHtml . '</div>';
    }

    if ($hasUpdate) {
        return '<div class="alert alert-info"><p>Доступна новая версия. Нажмите «Проверить обновления» для подробностей.</p></div>';
    }

    return '<div class="alert alert-success"><p>Установлена последняя версия ' . poiskkino_h($localVersion) . '.</p></div>';
}

$config = $config ?? [];
$pkAjaxUrl = rtrim((string) ($config['http_home_url'] ?? ''), '/') . '/admin.php?mod=poiskkino&pk_ajax=1';

$pkTokenStatus = new \Poiskkino\Dle\TokenStatus();
$pkWidget = $pkTokenStatus->widgetData();

// Самообновление: НЕ дёргаем сеть на каждый рендер. Если подошёл срок (dueForCheck) — один
// запрос манифеста прямо тут (может бросить — сеть/битый JSON — ловим мягко, не роняем страницу).
// Иначе показываем то, что уже известно из сохранённого состояния (hasUpdate()).
$pkSelfUpdater = new \Poiskkino\Dle\SelfUpdater();
$pkUpdateManifest = null;
$pkUpdateCheckError = null;
if ($pkSelfUpdater->dueForCheck()) {
    try {
        $pkUpdateManifest = $pkSelfUpdater->checkForUpdate();
    } catch (\Throwable $e) {
        $pkUpdateCheckError = $e->getMessage();
    }
}
$pkHasUpdate = $pkSelfUpdater->hasUpdate();
$pkLocalVersion = \Poiskkino\Dle\SelfUpdater::currentVersion();

// Кнопку «Обновить» прячем только когда точно знаем (по свежему манифесту), что версия
// требует переустановки через менеджер плагинов — runUpdate() всё равно откажет сам,
// но так честнее сразу не предлагать недоступное действие.
$pkKnownRequiresReinstall = $pkUpdateManifest !== null && !empty($pkUpdateManifest['requires_reinstall'])
    && (string) ($pkUpdateManifest['version'] ?? '') !== ''
    && version_compare((string) $pkUpdateManifest['version'], $pkLocalVersion, '>');
$pkShowUpdateButton = $pkHasUpdate && !$pkKnownRequiresReinstall;

ob_start();
?>
<style>
/* Табы модуля со своими явными цветами: на скинах DLE 19/2026 (Limitless) нативный .nav-tabs
   красит ссылки белым по светлому фону → текст пропадал. !important и scope по .pk-page-nav
   держат читаемость на любом хост-скине, не задевая другие табы админки. */
.pk-page-nav{margin:0 0 15px;padding:0;list-style:none;border-bottom:1px solid #ddd;overflow:hidden;background:none !important;box-shadow:none !important}
.pk-page-nav>li{float:left;margin:0 4px -1px 0}
.pk-page-nav>li>a{display:block;padding:8px 15px;color:#333 !important;background:#fafafa !important;border:1px solid #ddd;border-bottom:0;border-radius:4px 4px 0 0;text-decoration:none;font-weight:400;line-height:20px}
.pk-page-nav>li>a:hover,.pk-page-nav>li>a:focus{color:#23527c !important;background:#eef3f7 !important}
.pk-page-nav>li.active>a,.pk-page-nav>li.active>a:hover{color:#23527c !important;background:#fff !important;font-weight:600;cursor:default}
.pk-limit-big{font-size:32px;font-weight:600;margin-bottom:10px}
.pk-limit-remaining{color:#3c8dbc}
.pk-limit-sep{margin:0 4px;color:#999}
.pk-limit-total{color:#999}
.pk-limit-label{font-size:14px;font-weight:400;color:#777;margin-left:8px}
.pk-actions{margin-top:10px}
.pk-actions .btn{margin-right:6px}
.pk-steps{margin:8px 0 0;padding-left:18px;font-size:12px;color:#666}
</style>
<?= poiskkino_admin_nav_tabs('main') ?>

<div class="panel <?= poiskkino_token_panel_class((string) ($pkWidget['state'] ?? 'error')) ?>" id="pk-token-box">
    <div class="panel-heading">
        <h3 class="panel-title">Статус ключа</h3>
        <div class="heading-elements">
            <button type="button" id="pk-token-refresh" class="btn btn-default btn-sm">
                <i class="fa fa-refresh"></i> Проверить ключ
            </button>
        </div>
    </div>
    <div class="panel-body" id="pk-token-widget-body"><?= poiskkino_token_widget_html($pkWidget) ?></div>
</div>

<div class="panel panel-default">
    <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-cube"></i> Версия модуля</h3></div>
    <div class="panel-body">
        <p>Установленная версия: <strong><?= poiskkino_h($pkLocalVersion) ?></strong></p>
        <div id="pk-selfupdate-banner"><?= poiskkino_selfupdate_banner_html($pkUpdateManifest, $pkHasUpdate, $pkUpdateCheckError, $pkLocalVersion) ?></div>
        <div id="pk-selfupdate-actions" class="pk-actions">
            <?php if ($pkShowUpdateButton) : ?>
            <button type="button" id="pk-selfupdate-run" class="btn btn-primary btn-sm"><i class="fa fa-download"></i> Обновить модуль</button>
            <?php endif; ?>
            <button type="button" id="pk-selfupdate-check" class="btn btn-default btn-sm"><i class="fa fa-refresh"></i> Проверить обновления</button>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    // Без JSON_UNESCAPED_SLASHES: дефолтное экранирование '/' → '\/' не даёт закрывающему
    // script-тегу в значении оборвать этот блок раньше времени (единый канон с inc/news.php).
    var PK_AJAX_URL = <?= json_encode($pkAjaxUrl, JSON_UNESCAPED_UNICODE) ?>;
    var PK_USER_HASH = <?= json_encode((string) ($dle_login_hash ?? ''), JSON_UNESCAPED_UNICODE) ?>;
    var PK_LOCAL_VERSION = <?= json_encode($pkLocalVersion, JSON_UNESCAPED_UNICODE) ?>;

    function pkEsc(s) {
        var d = document.createElement('div');
        d.textContent = s === null || s === undefined ? '' : String(s);
        return d.innerHTML;
    }

    // URL для href: пропускаем только http(s). manifest.url — из внешнего манифеста; без проверки
    // схемы подменённый манифест мог бы отдать javascript:-ссылку и выполнить код в origin админки
    // при клике. Недопустимая схема → '' (ссылку не рендерим).
    function pkSafeUrl(u) {
        return /^https?:\/\//i.test(String(u || '')) ? String(u) : '';
    }

    // Контракт adminajax.php: успех — {ok:true, <ключ>:payload} (data|manifest|result|...),
    // ошибка — {ok:false, error, message} с не-2xx статусом. Читаем тело ДАЖЕ при не-2xx,
    // чтобы показать человекочитаемое message, а не «HTTP 500». Возвращаем весь объект —
    // ключ payload выбирает вызывающий (json.data / json.manifest / json.result).
    function pkAjaxPost(action, extraParams) {
        var body = new FormData();
        body.append('action', action);
        body.append('user_hash', PK_USER_HASH);
        if (extraParams) {
            Object.keys(extraParams).forEach(function (k) { body.append(k, extraParams[k]); });
        }

        return fetch(PK_AJAX_URL, {method: 'POST', body: body, credentials: 'same-origin'})
            .then(function (resp) {
                return resp.json().catch(function () { throw new Error('HTTP ' + resp.status); });
            })
            .then(function (json) {
                if (json && json.ok === false) {
                    throw new Error(json.message || json.error || 'Ошибка запроса');
                }
                return json || {};
            });
    }

    function pkStatePanelClass(state) {
        var map = {ok: 'panel-success', warn: 'panel-warning', bad: 'panel-danger', dead: 'panel-danger', nokey: 'panel-warning', error: 'panel-default'};
        return map[state] || 'panel-default';
    }

    function pkRenderTokenWidgetBody(w) {
        var state = w.state || 'error';
        var dashboardBtn = '<a href="' + pkEsc(w.dashboard_url || '') + '" target="_blank" class="btn btn-primary">'
            + '<i class="fa fa-arrow-circle-up"></i> Обновить тариф</a>';

        if (state === 'ok' || state === 'warn') {
            if (w.unlimited) {
                return '<div class="pk-limit-big"><span class="pk-limit-remaining">Безлимит</span></div>'
                    + '<p>' + pkEsc(w.message || '') + '</p>'
                    + dashboardBtn;
            }

            var limit = parseInt(w.limit, 10) || 0;
            var remaining = parseInt(w.remaining, 10) || 0;
            var percent = limit > 0 ? Math.max(0, Math.min(100, Math.round(remaining / limit * 100))) : 0;
            var barClass = state === 'ok' ? 'progress-bar-success' : 'progress-bar-warning';

            return '<div class="pk-limit-big"><span class="pk-limit-remaining">' + remaining + '</span>'
                + '<span class="pk-limit-sep">/</span><span class="pk-limit-total">' + limit + '</span>'
                + '<span class="pk-limit-label">запросов осталось</span></div>'
                + '<div class="progress"><div class="progress-bar ' + barClass + '" style="width:' + percent + '%"></div></div>'
                + '<p>' + pkEsc(w.message || '') + '</p>'
                + '<p>Лимит обновится: ' + pkEsc(w.reset_human || 'неизвестно') + '</p>'
                + dashboardBtn;
        }

        var alertClass = (state === 'nokey' || state === 'error') ? 'alert-warning' : 'alert-danger';
        var titles = {nokey: 'Ключ не задан', dead: 'Ключ не работает', bad: 'Лимит исчерпан', error: 'Нет связи с ПоискКино'};
        var title = titles[state] || 'Статус неизвестен';
        var resetLine = w.reset_human ? ('<p>Лимит обновится: ' + pkEsc(w.reset_human) + '</p>') : '';
        var getKeyBtn = ((state === 'nokey' || state === 'dead') && w.get_key_url)
            ? '<a href="' + pkEsc(w.get_key_url) + '" target="_blank" class="btn btn-success"><i class="fa fa-key"></i> Получить ключ</a>'
            : '';

        return '<div class="alert ' + alertClass + '"><h4>' + pkEsc(title) + '</h4><p>' + pkEsc(w.message || '') + '</p></div>'
            + resetLine + '<div class="pk-actions">' + getKeyBtn + dashboardBtn + '</div>';
    }

    function pkRefreshTokenWidget() {
        var btn = document.getElementById('pk-token-refresh');
        var body = document.getElementById('pk-token-widget-body');
        var box = document.getElementById('pk-token-box');
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Обновление…'; }

        pkAjaxPost('token', {}).then(function (json) {
            var w = json.data || {};
            body.innerHTML = pkRenderTokenWidgetBody(w);
            if (box) { box.className = 'panel ' + pkStatePanelClass(w.state || 'error'); }
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa fa-refresh"></i> Проверить ключ'; }
        }).catch(function (err) {
            body.innerHTML = '<div class="alert alert-danger"><p>Не удалось проверить ключ: ' + pkEsc(err.message) + '</p></div>';
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa fa-refresh"></i> Проверить ключ'; }
        });
    }

    function pkVersionCompare(a, b) {
        var pa = String(a).split('.').map(Number);
        var pb = String(b).split('.').map(Number);
        var len = Math.max(pa.length, pb.length);
        for (var i = 0; i < len; i++) {
            var na = pa[i] || 0, nb = pb[i] || 0;
            if (na > nb) { return 1; }
            if (na < nb) { return -1; }
        }
        return 0;
    }

    function pkEnsureUpdateButton() {
        if (document.getElementById('pk-selfupdate-run')) { return; }
        var wrap = document.getElementById('pk-selfupdate-actions');
        var b = document.createElement('button');
        b.type = 'button';
        b.id = 'pk-selfupdate-run';
        b.className = 'btn btn-primary btn-sm';
        b.innerHTML = '<i class="fa fa-download"></i> Обновить модуль';
        b.addEventListener('click', pkRunSelfUpdate);
        wrap.insertBefore(b, wrap.firstChild);
    }

    function pkRemoveUpdateButton() {
        var b = document.getElementById('pk-selfupdate-run');
        if (b) { b.parentNode.removeChild(b); }
    }

    function pkRenderSelfUpdateBanner(manifest) {
        var container = document.getElementById('pk-selfupdate-banner');
        var remoteVersion = String(manifest.version || '');
        var isNewer = remoteVersion !== '' && pkVersionCompare(remoteVersion, PK_LOCAL_VERSION) > 0;

        if (!isNewer) {
            container.innerHTML = '<div class="alert alert-success"><p>Установлена последняя версия ' + pkEsc(PK_LOCAL_VERSION) + '.</p></div>';
            pkRemoveUpdateButton();
            return;
        }

        if (manifest.requires_reinstall) {
            var reinstallUrl = pkSafeUrl(manifest.url);
            if (reinstallUrl === '') {
                container.innerHTML = '<div class="alert alert-danger"><h4>Требуется переустановка</h4>'
                    + '<p>Версию ' + pkEsc(remoteVersion) + ' нельзя скачать: в файле обновлений нет правильной '
                    + 'ссылки на архив. Скачайте новую версию на poiskkino.dev.</p></div>';
                pkRemoveUpdateButton();
                return;
            }
            container.innerHTML = '<div class="alert alert-warning"><h4>Требуется переустановка</h4>'
                + '<p>Версия ' + pkEsc(remoteVersion) + ' ставится только через менеджер плагинов DLE — '
                + 'автоматическое обновление её не поставит. Скачайте архив и установите его: <a href="' + pkEsc(reinstallUrl) + '" target="_blank">'
                + pkEsc(reinstallUrl) + '</a>.</p></div>';
            pkRemoveUpdateButton();
            return;
        }

        var notes = Array.isArray(manifest.notes) ? manifest.notes : [];
        var notesHtml = notes.length ? ('<ul>' + notes.map(function (n) { return '<li>' + pkEsc(n) + '</li>'; }).join('') + '</ul>') : '';
        container.innerHTML = '<div class="alert alert-info"><h4>Доступна версия ' + pkEsc(remoteVersion) + '</h4>' + notesHtml + '</div>';
        pkEnsureUpdateButton();
    }

    function pkCheckSelfUpdateNow() {
        var btn = document.getElementById('pk-selfupdate-check');
        if (btn) { btn.disabled = true; }

        pkAjaxPost('selfupdate_check', {}).then(function (json) {
            if (btn) { btn.disabled = false; }
            pkRenderSelfUpdateBanner(json.manifest || {});
        }).catch(function (err) {
            if (btn) { btn.disabled = false; }
            document.getElementById('pk-selfupdate-banner').innerHTML = '<div class="alert alert-warning"><p>Не удалось проверить обновления: ' + pkEsc(err.message) + '</p></div>';
        });
    }

    function pkRunSelfUpdate() {
        var btn = document.getElementById('pk-selfupdate-run');
        var container = document.getElementById('pk-selfupdate-banner');
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Обновление…'; }

        pkAjaxPost('selfupdate_run', {}).then(function (json) {
            var data = json.result || {};
            var steps = Array.isArray(data.steps) ? data.steps : [];
            var stepsHtml = steps.length ? ('<ul class="pk-steps">' + steps.map(function (s) { return '<li>' + pkEsc(s) + '</li>'; }).join('') + '</ul>') : '';

            if (data.ok) {
                container.innerHTML = '<div class="alert alert-success"><p>' + pkEsc(data.message || 'Обновление установлено.') + '</p>' + stepsHtml + '<p>Обновите страницу, чтобы увидеть новую версию.</p></div>';
                pkRemoveUpdateButton();
            } else if (data.needs_reinstall) {
                container.innerHTML = '<div class="alert alert-warning"><p>' + pkEsc(data.message || 'Эту версию нужно установить через менеджер плагинов DLE.') + '</p>' + stepsHtml + '</div>';
                pkRemoveUpdateButton();
            } else {
                container.innerHTML = '<div class="alert alert-danger"><p>' + pkEsc(data.message || 'Обновление не удалось.') + '</p>' + stepsHtml + '</div>';
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa fa-download"></i> Обновить модуль'; }
            }
        }).catch(function (err) {
            container.innerHTML = '<div class="alert alert-danger"><p>Не удалось выполнить запрос: ' + pkEsc(err.message) + '</p></div>';
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa fa-download"></i> Обновить модуль'; }
        });
    }

    var refreshBtn = document.getElementById('pk-token-refresh');
    if (refreshBtn) { refreshBtn.addEventListener('click', pkRefreshTokenWidget); }

    var checkBtn = document.getElementById('pk-selfupdate-check');
    if (checkBtn) { checkBtn.addEventListener('click', pkCheckSelfUpdateNow); }

    var runBtn = document.getElementById('pk-selfupdate-run');
    if (runBtn) { runBtn.addEventListener('click', pkRunSelfUpdate); }
})();
</script>
<?php
$pkContent = ob_get_clean();

echoheader('<i class="fa fa-film"></i> ПоискКино', 'Главная');
echo $pkContent;
echofooter();
