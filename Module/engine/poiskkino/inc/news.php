<?php
// Хук addnews/editnews: строка поиска ПоискКино в редакторе новости (название или KP ID)
// + JS автозаполнения полей по маппингу из конфига.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// poiskkino.xml вклеивает этот файл напрямую в engine/inc/addnews.php/editnews.php,
// ДО нашего собственного admin.php — автозагрузка классов и poiskkino_config() тут
// ещё не подключены, грузим сами.
include_once ENGINE_DIR . '/poiskkino/loader.php';

$pkConfig = poiskkino_config();
$pkAjaxUrl = $config['http_home_url'] . 'admin.php?mod=poiskkino&pk_ajax=1';
// ?v=<версия>: cache-buster, чтобы после самообновления модуля браузер редактора не тянул
// старый закэшированный poiskkino.js (URL файла статичен, меняется только версия).
$pkJsUrl = $config['http_home_url'] . 'engine/poiskkino/inc/js/poiskkino.js?v=' . rawurlencode(POISKKINO_DLE_VERSION);
?>
<div class="panel panel-default pk-search-panel">
    <div class="panel-heading"><i class="fa fa-film position-left"></i>Заполнить из ПоискКино</div>
    <div class="panel-body">
        <p class="pk-search-hint">Введите название или ID Кинопоиска.</p>
        <div class="form-group pk-search-row">
            <input type="text" class="form-control" id="pk-search-input" placeholder="Форсаж 2001">
            <button type="button" id="pk-search-btn" class="btn bg-teal btn-sm btn-raised"><i class="fa fa-search position-left"></i>Найти</button>
        </div>
        <div id="pk-search-status" class="pk-search-status"></div>
        <div id="pk-search-results" class="pk-search-results"></div>
    </div>
</div>
<style>
/* Скоуп pk- специально, чтобы не задеть нативные стили админки DLE.
   input гибкий (min-width:0 → может сжиматься), кнопка фиксированной ширины и не переносится —
   так текст кнопки не обрезается на узкой колонке формы новости (была кривая раскладка). */
.pk-search-hint { color: #777777; margin-bottom: 10px; }
.pk-search-row { display: flex; flex-wrap: nowrap; gap: 8px; align-items: center; max-width: 560px; }
.pk-search-row .form-control { flex: 1 1 auto; min-width: 0; }
.pk-search-row .btn { flex: 0 0 auto; white-space: nowrap; }
.pk-search-status { margin-top: 8px; }
.pk-search-status.pk-status-error { color: #d9534f; }
.pk-search-status.pk-status-info { color: #777777; }
.pk-search-results { margin-top: 10px; display: flex; flex-direction: column; gap: 6px; max-height: 420px; overflow-y: auto; }
.pk-result-item { display: flex; align-items: center; gap: 10px; padding: 6px; border: 1px solid #e5e5e5; border-radius: 4px; cursor: pointer; }
.pk-result-item:hover { background: #f5f5f5; }
.pk-result-poster { width: 40px; height: 56px; object-fit: cover; background: #eeeeee; flex: 0 0 auto; }
.pk-result-info { flex: 1 1 auto; font-size: 13px; line-height: 1.4; }
.pk-result-title { font-weight: 600; }
.pk-result-meta { color: #888888; }
</style>
<script>
window.PoiskkinoDle = {
    ajaxUrl: <?= json_encode($pkAjaxUrl, JSON_UNESCAPED_UNICODE) ?>,
    userHash: <?= json_encode((string) $dle_login_hash, JSON_UNESCAPED_UNICODE) ?>,
    dashboardUrl: <?= json_encode((string) $pkConfig['dashboard_url'], JSON_UNESCAPED_UNICODE) ?>
};
</script>
<script src="<?= htmlspecialchars($pkJsUrl, ENT_QUOTES, $config['charset']) ?>"></script>
