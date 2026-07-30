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

// На PHP ниже 7.1 модуль не активируется (loader.php выставил флаг). Классы/функции модуля на
// таком PHP не определены — молча выходим, не показывая панель ПоискКино: форма новости DLE
// остаётся рабочей. Это не тихий фолбэк функциональности — причина записана в error_log сервера.
if (!defined('POISKKINO_DLE_ACTIVE') || !POISKKINO_DLE_ACTIVE) {
    return;
}

// Этот файл вклеен в форму add/editnews ЛЮБОЙ новости сайта. Сбой чтения конфига модуля не должен
// ронять весь редактор в белый экран — честно логируем и просто не показываем панель ПоискКино
// (форма новости DLE продолжает работать). Это не тихий фолбэк: ошибка видна в журнале.
try {
    $pkConfig = poiskkino_config();
} catch (\Throwable $pkConfigErr) {
    try {
        (new \Poiskkino\Dle\Logger('api'))->error('редактор: конфиг модуля не прочитан, панель ПоискКино скрыта: ' . $pkConfigErr->getMessage());
    } catch (\Throwable $pkConfigIgnore) {
    }
    return; // выходим из включённого файла — редактор новости остаётся рабочим
}

// ID-поля связи должны быть в форме новости ВСЕГДА — чтобы пост сериала/сезона/серии можно было
// создать/связать руками, не запуская импорт; заодно чистим устаревшие поля прошлых версий. Дешёвый
// идемпотентный гейт: заводит/чистит недостающее, если всё на месте — только один разбор справочника,
// без записи. Гейт может бросить (сбой чтения/блокировки xfields.txt) — этот файл вклеен в редактор
// ЛЮБОЙ новости сайта, поэтому исключение уронило бы всю форму add/editnews, а не только карточки
// ПоискКино. Ловим и честно логируем (не тихо): редактор остаётся рабочим, ошибка видна в журнале.
try {
    $pkFieldsResult = \Poiskkino\Dle\Xfields::ensureConfiguredFieldsIfMissing($pkConfig);
    if (!empty($pkFieldsResult['errors'])) {
        (new \Poiskkino\Dle\Logger('api'))->warn('провижен полей модуля в редакторе: ' . implode('; ', $pkFieldsResult['errors']));
    }
} catch (\Throwable $pkFieldsErr) {
    (new \Poiskkino\Dle\Logger('api'))->error('провижен полей модуля в редакторе провален: ' . $pkFieldsErr->getMessage());
}
$pkAjaxUrl = $config['http_home_url'] . 'admin.php?mod=poiskkino&pk_ajax=1';
?>
<div class="panel panel-default pk-search-panel">
    <div class="panel-heading"><i class="fa fa-film position-left"></i>Заполнить из ПоискКино</div>
    <div class="panel-body">
        <p class="pk-search-hint">Начните вводить название или ID Кинопоиска — подсказки появятся сами. Фильм заполняет пост как есть. У сериала откроется навигатор: кнопка «Заполнить информацию о сериале» зальёт в этот пост данные шоу, а клик по серии — информацию об этой серии. Создать отдельные страницы всех сезонов и серий сразу — на вкладке «Импорт».</p>
        <div class="pk-search-row">
            <div class="pk-search-field">
                <input type="text" class="form-control" id="pk-search-input" placeholder="Форсаж 2001" autocomplete="off">
                <span class="pk-spinner" id="pk-search-spinner" style="display:none;"></span>
            </div>
            <button type="button" id="pk-search-btn" class="btn bg-teal btn-sm btn-raised"><i class="fa fa-search position-left"></i>Найти</button>
        </div>
        <div id="pk-search-status" class="pk-search-status"></div>
        <div id="pk-search-results" class="pk-search-results"></div>
        <div id="pk-seasons" class="pk-seasons"></div>
    </div>
</div>
<style>
/* Скоуп pk- специально, чтобы не задеть нативные стили админки DLE.
   input гибкий (min-width:0 → может сжиматься), кнопка фиксированной ширины и не переносится —
   так текст кнопки не обрезается на узкой колонке формы новости (была кривая раскладка). */
.pk-search-hint { color: #777777; margin-bottom: 10px; }
.pk-search-row { display: flex; flex-wrap: nowrap; gap: 8px; align-items: center; max-width: 560px; }
.pk-search-field { position: relative; flex: 1 1 auto; min-width: 0; }
.pk-search-field .form-control { width: 100%; padding-right: 32px; }
.pk-search-row .btn { flex: 0 0 auto; white-space: nowrap; }
/* Спиннер поиска в поле ввода — видимый признак «идёт запрос», чтобы не казалось, что зависло. */
.pk-spinner { position: absolute; top: 50%; right: 10px; width: 16px; height: 16px; margin-top: -8px; border: 2px solid #cfe8e4; border-top-color: #16a394; border-radius: 50%; animation: pk-spin 0.7s linear infinite; }
@keyframes pk-spin { to { transform: rotate(360deg); } }
.pk-search-status { margin-top: 8px; }
.pk-search-status.pk-status-error { color: #d9534f; }
.pk-search-status.pk-status-info { color: #777777; }
.pk-search-results { margin-top: 10px; display: flex; flex-direction: column; gap: 6px; max-height: 420px; overflow-y: auto; }
.pk-result-item { display: flex; align-items: center; gap: 10px; padding: 6px; border: 1px solid #e5e5e5; border-radius: 4px; cursor: pointer; }
.pk-result-item:hover { background: #f0faf8; border-color: #16a394; }
.pk-result-poster { width: 40px; height: 56px; object-fit: cover; background: #eeeeee; flex: 0 0 auto; }
.pk-result-info { flex: 1 1 auto; font-size: 13px; line-height: 1.4; }
.pk-result-title { font-weight: 600; }
.pk-result-meta { color: #888888; }
.pk-result-badge { display: inline-block; margin-left: 8px; padding: 1px 6px; font-size: 11px; font-weight: 600; color: #ffffff; background: #16a394; border-radius: 3px; vertical-align: middle; }

/* Навигатор сезонов/эпизодов (§8.1 contract): заменяет собой список результатов. Сезон — только
   вкладка-навигация; заполняет ТЕКУЩИЙ пост клик по серии (инфо о серии) либо кнопка «Заполнить
   информацию о сериале» (инфо о шоу). Массовое создание постов — экран «Импорт», не здесь. */
.pk-seasons { margin-top: 10px; }
.pk-nav { border: 1px solid #d5d5d5; border-radius: 6px; overflow: hidden; }
.pk-nav-head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 8px 10px; background: #f0faf8; border-bottom: 1px solid #d5ebe7; }
.pk-nav-back { border: 0; background: none; color: #16a394; cursor: pointer; padding: 2px 4px; font-size: 13px; }
.pk-nav-back:hover { text-decoration: underline; }
.pk-nav-title { flex: 1 1 auto; font-weight: 600; font-size: 13px; min-width: 0; }
.pk-nav-head .btn { flex: 0 0 auto; }
.pk-nav-tabs { display: flex; gap: 4px; flex-wrap: wrap; padding: 8px 10px; border-bottom: 1px solid #eeeeee; }
.pk-tab { border: 1px solid #d5d5d5; background: #ffffff; border-radius: 14px; padding: 3px 12px; font-size: 12px; cursor: pointer; color: #444; }
.pk-tab:hover { border-color: #16a394; color: #16a394; }
.pk-tab.is-active { background: #16a394; border-color: #16a394; color: #ffffff; font-weight: 600; }
.pk-nav-episodes { max-height: 320px; overflow-y: auto; }
.pk-episode { display: flex; align-items: baseline; gap: 10px; padding: 7px 12px; font-size: 13px; cursor: pointer; border-bottom: 1px solid #f2f2f2; }
.pk-episode:last-child { border-bottom: 0; }
.pk-episode:hover { background: #f0faf8; }
.pk-ep-num { flex: 0 0 auto; min-width: 34px; color: #16a394; font-weight: 600; font-variant-numeric: tabular-nums; }
.pk-ep-name { flex: 1 1 auto; }
/* Подпись «Заполнить информацию о серии — выберите серию» над списком серий и компактная кнопка
   «Заполнить» в каждой строке: единица заполнения = серия (клик по строке), без слова «весь». */
.pk-ep-label { padding: 6px 12px; font-size: 12px; color: #777777; }
.pk-ep-fill { flex: 0 0 auto; margin-left: auto; border: 1px solid #16a394; background: #ffffff; color: #16a394; border-radius: 4px; padding: 1px 10px; font-size: 12px; white-space: nowrap; }
.pk-episode:hover .pk-ep-fill { background: #16a394; color: #ffffff; }
.pk-ep-empty { color: #aaaaaa; font-style: italic; }
.pk-nav-status { color: #777777; padding: 10px 12px; }

/* Скелетон-загрузка навигатора: видимый прогресс вместо «пустоты и ожидания». */
.pk-skeleton { padding: 12px; display: flex; flex-direction: column; gap: 8px; }
.pk-skel-bar { height: 14px; border-radius: 4px; background: linear-gradient(90deg, #eeeeee 25%, #f6f6f6 37%, #eeeeee 63%); background-size: 400% 100%; animation: pk-shimmer 1.2s ease infinite; }
.pk-skel-bar.w60 { width: 60%; } .pk-skel-bar.w40 { width: 40%; } .pk-skel-bar.w80 { width: 80%; }
@keyframes pk-shimmer { 0% { background-position: 100% 0; } 100% { background-position: 0 0; } }
</style>
<script>
window.PoiskkinoDle = {
    ajaxUrl: <?= json_encode($pkAjaxUrl, JSON_UNESCAPED_UNICODE) ?>,
    userHash: <?= json_encode((string) $dle_login_hash, JSON_UNESCAPED_UNICODE) ?>,
    dashboardUrl: <?= json_encode((string) $pkConfig['dashboard_url'], JSON_UNESCAPED_UNICODE) ?>
};
</script>
<script>
<?php
// JS редактора вклеиваем ПРЯМО в страницу, а не отдаём ссылкой <script src="…/engine/…">:
// начиная с DLE 19 каталог /engine/ закрыт от прямых HTTP-запросов (engine/.htaccess —
// «Require all denied»), и внешняя ссылка вернула бы 403 — панель поиска молча перестала бы
// работать. Инлайн работает на всех версиях DLE и любом веб-сервере. Файл наш, </script>
// внутри не встречается — экранирование не требуется.
$pkJsFile = ENGINE_DIR . '/poiskkino/inc/js/poiskkino.js';
$pkJs = is_file($pkJsFile) ? file_get_contents($pkJsFile) : false;
if ($pkJs !== false) {
    echo $pkJs;
} else {
    // Файл модуля недоступен (битая установка) — это не штатная деградация: панель без JS
    // не работает, поэтому громко пишем в журнал, а не молчим.
    try {
        (new \Poiskkino\Dle\Logger('api'))->error('редактор: не прочитан inc/js/poiskkino.js — панель поиска не работает');
    } catch (\Throwable $pkJsIgnore) {
    }
    echo '/* poiskkino: inc/js/poiskkino.js unreadable */';
}
?>
</script>
