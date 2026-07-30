<?php
// Настройки модуля: API-ключ (+бесплатная проверка через /v1.5/token), маппинг полей API на
// xfields сайта (с автопредложением при первом заходе), genre_map (жанр API → категория DLE),
// отключённые категории, поведение обновлений (time_check/update_completed/
// poster_download), крон (секрет + пример команды). Форма POST → ConfigStore::save().
//
// ВАЖНО про порядок: poiskkino_config() (используется всюду через ConfigStore::current(),
// ApiClient, Mapper, TokenStatus) кэширует результат в статической переменной на весь запрос.
// Поэтому при сохранении сначала пишем data/config.php, и только ПОТОМ первый раз в этом
// запросе читаем конфиг для отрисовки — иначе после сохранения страница показала бы старые
// значения. Переменная $config уже занята ядром DLE (echoheader/echofooter/msg её используют
// глобально) — весь свой стейт держим в переменных с префиксом pk, чтобы не затереть глобалы.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

use Poiskkino\Dle\ApiClient;
use Poiskkino\Dle\ConfigStore;
use Poiskkino\Dle\Mapper;
use Poiskkino\Dle\TokenStatus;
use Poiskkino\Dle\Xfields;

// --- Живые справочники сайта (не завязаны на кэш poiskkino_config(), можно читать сразу). ----

// Справочник доп-полей — под защитой: сбой чтения (нет прав на файл, битый xfields.json на DLE 19+)
// не должен ронять страницу настроек модуля в белый экран. При сбое честно логируем и продолжаем с
// пустым списком (в <select> маппинга полей не будет — но страница откроется, ошибка видна в журнале).
try {
    $pkXfields = \Poiskkino\Dle\Xfields::definitions();
} catch (\Throwable $pkXfErr) {
    $pkXfields = [];
    (new \Poiskkino\Dle\Logger('api'))->error('настройки: справочник доп-полей не прочитан: ' . $pkXfErr->getMessage());
}
$pkXfieldLabels = []; // имя xfield => подпись, для проверки допустимости маппинга и для <select>
foreach ($pkXfields as $pkXfieldDef) {
    if (is_array($pkXfieldDef) && isset($pkXfieldDef[0]) && (string)$pkXfieldDef[0] !== '') {
        $pkName = (string)$pkXfieldDef[0];
        $pkXfieldLabels[$pkName] = isset($pkXfieldDef[1]) && $pkXfieldDef[1] !== '' ? (string)$pkXfieldDef[1] : $pkName;
    }
}

$pkCategories = $db->super_query('SELECT id, name FROM ' . PREFIX . '_category ORDER BY posi, id', true);
if (!is_array($pkCategories)) {
    $pkCategories = [];
}

// --- Обработка POST (сохранение настроек ИЛИ разовая проверка ключа) — до первого чтения
// конфига через poiskkino_config(). -----------------------------------------------------------

$pkSaveNotice = null;        // ['type'=>'success'|'warning'|'danger','text'=>...] — плашка результата сохранения
$pkCheckedKeyStatus = null;  // widgetData() для явно проверенного (возможно ещё не сохранённого) ключа
$pkCheckedKeyValue = null;   // что именно проверяли — чтобы не потерять ввод пользователя в поле

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['pk_save']) || isset($_POST['pk_check_key']))) {
    // CSRF: форма мутирует конфиг либо дёргает внешний API — токен сессии обязателен.
    if (($_POST['user_hash'] ?? '') !== $dle_login_hash) {
        msg('info', 'Ошибка', 'Страница устарела. Обновите её и повторите.', 'admin.php?mod=poiskkino&pk_page=settings');
    }

    if (isset($_POST['pk_check_key'])) {
        // Только проверка ключа из поля формы — ничего не пишем на диск. /v1.5/token
        // бесплатный (не списывает лимит), поэтому дёргать его по кнопке безопасно.
        $pkCheckedKeyValue = trim((string)($_POST['api_key'] ?? ''));
        $pkCheckConfig = array_merge(ConfigStore::current(), ['api_key' => $pkCheckedKeyValue]);
        // Передаём $pkCheckConfig и в TokenStatus, и в ApiClient — оба должны сверяться с
        // проверяемым ключом, а не с сохранённым (иначе gate «ключ не задан» врал бы).
        $pkCheckedKeyStatus = (new TokenStatus(new ApiClient($pkCheckConfig), $pkCheckConfig))->widgetData(true);
    } else {
        // Маппинг полей: берём только известные ключи Mapper::availableApiFields(), а
        // выбранный xfield обязан существовать среди живых xfields сайта — иначе не молчим,
        // сбрасываем в «не заполнять», а не сохраняем произвольную строку из POST.
        $pkFieldMapPost = isset($_POST['field_map']) && is_array($_POST['field_map']) ? $_POST['field_map'] : [];
        $pkFieldMap = [];
        foreach (Mapper::availableApiFields() as $pkApiKey => $pkLabel) {
            $pkTarget = isset($pkFieldMapPost[$pkApiKey]) ? trim((string)$pkFieldMapPost[$pkApiKey]) : '';
            if ($pkTarget !== '' && !isset($pkXfieldLabels[$pkTarget])) {
                $pkTarget = '';
            }
            $pkFieldMap[$pkApiKey] = $pkTarget;
        }

        // genre_map: пары «жанр (строкой) → id категории», пустые строки и нулевые категории
        // пропускаем (не заполнено — не мусорим в конфиг).
        $pkGenreKeys = isset($_POST['genre_map_key']) && is_array($_POST['genre_map_key']) ? $_POST['genre_map_key'] : [];
        $pkGenreVals = isset($_POST['genre_map_val']) && is_array($_POST['genre_map_val']) ? $_POST['genre_map_val'] : [];
        $pkGenreMap = [];
        foreach ($pkGenreKeys as $pkGenreIdx => $pkGenreName) {
            $pkGenreName = trim((string)$pkGenreName);
            $pkCatId = isset($pkGenreVals[$pkGenreIdx]) ? (int)$pkGenreVals[$pkGenreIdx] : 0;
            if ($pkGenreName === '' || $pkCatId <= 0) {
                continue;
            }
            $pkGenreMap[$pkGenreName] = $pkCatId;
        }

        // Крон-секрет: пользователь его не вводит руками — генерируем при первом сохранении
        // (пуст) либо по явному запросу «сгенерировать заново». Читаем ТЕКУЩЕЕ значение
        // напрямую из файла (не через poiskkino_config()), чтобы не прогреть кэш конфига
        // раньше записи.
        $pkRawUserConfigFile = __DIR__ . '/../data/config.php';
        $pkRawUserConfig = is_file($pkRawUserConfigFile) ? include $pkRawUserConfigFile : [];
        if (!is_array($pkRawUserConfig)) {
            $pkRawUserConfig = [];
        }
        $pkExistingCronSecret = isset($pkRawUserConfig['cron_secret']) ? (string)$pkRawUserConfig['cron_secret'] : '';
        $pkRegenerateSecret = isset($_POST['cron_regenerate']);
        $pkCronSecret = ($pkExistingCronSecret === '' || $pkRegenerateSecret)
            ? bin2hex(random_bytes(32))
            : $pkExistingCronSecret;

        $pkValues = [
            'api_key' => trim((string)($_POST['api_key'] ?? '')),
            'field_map' => $pkFieldMap,
            // id_kp_field/id_season_field/id_episode_field (§8.5, связь постов) — СЛУЖЕБНЫЕ, из формы их не
            // задаём: модуль сам создаёт и заполняет эти поля (дефолты poiskkino_kp_id/season/episode в
            // config.defaults.php), «Синхронизировать связи» читает их оттуда, а навигация сезонов/серий
            // строится из связок динамически на show.full. Отдельного блока в UI нет — те же поля уже
            // настраиваются в маппинге выше. ConfigStore::save мёржит поверх существующего — отсутствие
            // ключей не затирает дефолты.
            'genre_map' => $pkGenreMap,
            'update_completed' => isset($_POST['update_completed']),
            'poster_download' => isset($_POST['poster_download']),
            'time_check' => max(1, (int)($_POST['time_check'] ?? 1)),
            'cron_batch' => max(1, (int)($_POST['cron_batch'] ?? 1)),
            'cron_secret' => $pkCronSecret,
        ];

        if (ConfigStore::save($pkValues)) {
            // Ключ мог смениться → сбрасываем короткий кэш статуса токена, чтобы виджет на всех
            // страницах модуля СРАЗУ показал данные нового ключа, а не ждал TTL (иначе «в настройках
            // поменялось, на главной нет»). Кэш перезапишется живым ответом при следующем рендере.
            foreach (glob(__DIR__ . '/../data/token_status_*.json') ?: [] as $pkStaleTokenCache) {
                @unlink($pkStaleTokenCache);
            }

            // Заводим управляемые модулем доп-поля (ID-поля связи §8.5), если их ещё нет — чтобы они
            // появились в форме новости и работала синхронизация связей; заодно чистим устаревшие поля
            // прошлых версий (списки ссылок сезонов/серий — навигация стала динамической). Поле, заведённое
            // владельцем вручную, не трогаем. Ошибку (напр. DLE 19+, где автосоздание недоступно) показываем
            // честно, не тихо.
            $pkFieldsEnsure = Xfields::ensureConfiguredFields(ConfigStore::current());
            if (!empty($pkFieldsEnsure['created']) || !empty($pkFieldsEnsure['updated']) || !empty($pkFieldsEnsure['removed'])) {
                // Справочник xfields изменился в этом же запросе (заведены/удалены поля и/или переписаны
                // подписи) — обновляем снимок, иначе список маппинга ниже покажет старую подпись или уже
                // удалённое поле (противоречило бы плашке над ним). До следующей загрузки.
                $pkXfields = Xfields::definitions();
                $pkXfieldLabels = [];
                foreach ($pkXfields as $pkXfieldDef) {
                    if (is_array($pkXfieldDef) && isset($pkXfieldDef[0]) && (string)$pkXfieldDef[0] !== '') {
                        $pkName = (string)$pkXfieldDef[0];
                        $pkXfieldLabels[$pkName] = isset($pkXfieldDef[1]) && $pkXfieldDef[1] !== '' ? (string)$pkXfieldDef[1] : $pkName;
                    }
                }
            }
            $pkSaveText = 'Настройки сохранены.';
            if (!empty($pkFieldsEnsure['created'])) {
                $pkSaveText .= ' Модуль создал доп. поля: ' . implode(', ', $pkFieldsEnsure['created']) . '.';
            }
            if (!empty($pkFieldsEnsure['updated'])) {
                $pkSaveText .= ' Обновлены подписи доп. полей: ' . implode(', ', $pkFieldsEnsure['updated']) . '.';
            }
            if (!empty($pkFieldsEnsure['removed'])) {
                $pkSaveText .= ' Удалены устаревшие доп. поля: ' . implode(', ', $pkFieldsEnsure['removed']) . '.';
            }
            if (!empty($pkFieldsEnsure['errors'])) {
                $pkFieldErrParts = [];
                foreach ($pkFieldsEnsure['errors'] as $pkErrField => $pkErrText) {
                    $pkFieldErrParts[] = $pkErrField . ' (' . $pkErrText . ')';
                }
                $pkSaveNotice = ['type' => 'warning', 'text' => $pkSaveText
                    . ' Но обновить доп. поля не удалось: ' . implode('; ', $pkFieldErrParts)
                    . '. Приведите их в порядок вручную в разделе «Доп. поля» админки DLE — иначе не заработает синхронизация связей.'];
            } else {
                $pkSaveNotice = ['type' => 'success', 'text' => $pkSaveText];
            }
        } else {
            $pkSaveNotice = ['type' => 'danger', 'text' => 'Не удалось сохранить: нет прав на запись в файл engine/poiskkino/data/config.php. Выдайте права на запись и повторите. Подробности — на вкладке «Журнал».'];
        }
    }
}

// --- Конфиг для отрисовки — первое чтение poiskkino_config() в этом запросе (после
// возможной записи выше, поэтому значения всегда актуальны). ----------------------------------

$pkConfig = ConfigStore::current();

$pkFieldMapCurrent = $pkConfig['field_map'] ?? [];
if (empty($pkFieldMapCurrent)) {
    // Первый заход, маппинг ещё не сохранён — предлагаем автомаппинг по типичным именам.
    $pkFieldMapCurrent = (new Mapper($pkConfig))->suggestFieldMap($pkXfields);
}

$pkGenreMapCurrent = $pkConfig['genre_map'] ?? [];

$pkTokenWidget = $pkCheckedKeyStatus !== null
    ? $pkCheckedKeyStatus
    : (new TokenStatus(new ApiClient($pkConfig), $pkConfig))->widgetData();
$pkApiKeyFieldValue = $pkCheckedKeyValue !== null ? $pkCheckedKeyValue : (string)($pkConfig['api_key'] ?? '');

$pkCalloutByState = [
    'ok' => 'alert-success',
    'warn' => 'alert-warning',
    'bad' => 'alert-danger',
    'dead' => 'alert-danger',
    'nokey' => 'alert-warning',
    'error' => 'alert-danger',
];
$pkTokenCalloutClass = $pkCalloutByState[$pkTokenWidget['state']] ?? 'alert-info';

// Справочник жанров API: /v1/movie/possible-values-by-field?field=genres.name, кэш 24 ч
// (реальный вызов не чаще раза в сутки). Сбой (нет ключа/сеть/декод) НЕ роняет страницу и НЕ
// прячется молча — ставим $pkGenreListError, в UI показываем предупреждение и откатываемся на
// ручной режим (текстовый ввод имени), чтобы уже настроенный маппинг остался редактируемым.
$pkGenreOptions = [];
$pkGenreListError = null;
try {
    foreach ((new ApiClient($pkConfig))->possibleValues('genres.name') as $pkGv) {
        $pkGvName = is_array($pkGv) ? trim((string)($pkGv['name'] ?? '')) : trim((string)$pkGv);
        if ($pkGvName !== '') {
            $pkGenreOptions[$pkGvName] = true; // ключ = имя → дедуп
        }
    }
    $pkGenreOptions = array_keys($pkGenreOptions);
    sort($pkGenreOptions, SORT_NATURAL | SORT_FLAG_CASE);
} catch (\Throwable $pkGenreEx) {
    $pkGenreOptions = [];
    $pkGenreListError = $pkGenreEx->getMessage();
}

// genre_map: строка на КАЖДЫЙ жанр справочника — чтобы были видны ВСЕ жанры и каждому можно
// назначить категорию (маппинг по имени, имя фиксировано в строке). Сохранённая категория
// предвыбирается; жанры без категории просто не сохраняются. Сохранённые жанры, которых уже нет
// в справочнике (устарели/переименованы), добавляем отдельными строками — не теряем маппинг.
$pkGenreMapRows = [];
if (!empty($pkGenreOptions)) {
    foreach ($pkGenreOptions as $pkGenreName) {
        $pkGenreMapRows[] = ['name' => $pkGenreName, 'cat_id' => (int)($pkGenreMapCurrent[$pkGenreName] ?? 0), 'fixed' => true];
    }
    foreach ($pkGenreMapCurrent as $pkGenreName => $pkGenreCatId) {
        if (!in_array((string)$pkGenreName, $pkGenreOptions, true)) {
            $pkGenreMapRows[] = ['name' => (string)$pkGenreName, 'cat_id' => (int)$pkGenreCatId, 'fixed' => true];
        }
    }
} else {
    // API недоступен — ручной режим: существующие пары + пустые строки для ввода имени вручную.
    foreach ($pkGenreMapCurrent as $pkGenreName => $pkGenreCatId) {
        $pkGenreMapRows[] = ['name' => (string)$pkGenreName, 'cat_id' => (int)$pkGenreCatId, 'fixed' => false];
    }
    $pkManualRows = max(1, (int)($pkConfig['genre_manual_rows'] ?? 5));
    for ($pkI = 0; $pkI < $pkManualRows; $pkI++) {
        $pkGenreMapRows[] = ['name' => '', 'cat_id' => 0, 'fixed' => false];
    }
}

$pkPages = [
    'main' => ['fa-sliders', 'Главная'],
    'settings' => ['fa-cog', 'Настройки'],
    'import' => ['fa-cloud-download', 'Импорт'],
    'log' => ['fa-file-text-o', 'Журнал'],
];

// --- Рендер. -----------------------------------------------------------------------------------

ob_start();
?>
<style>
/* Табы модуля со своими явными цветами (см. main.php): нативный .nav-tabs на скинах DLE 19/2026
   красит текст белым по светлому фону → пропадал. Scope по .pk-page-nav + !important. */
.pk-page-nav{margin:0 0 15px;padding:0;list-style:none;border-bottom:1px solid #ddd;overflow:hidden;background:none !important;box-shadow:none !important}
.pk-page-nav>li{float:left;margin:0 4px -1px 0}
.pk-page-nav>li>a{display:block;padding:8px 15px;color:#333 !important;background:#fafafa !important;border:1px solid #ddd;border-bottom:0;border-radius:4px 4px 0 0;text-decoration:none;font-weight:400;line-height:20px}
.pk-page-nav>li>a:hover,.pk-page-nav>li>a:focus{color:#23527c !important;background:#eef3f7 !important}
.pk-page-nav>li.active>a,.pk-page-nav>li.active>a:hover{color:#23527c !important;background:#fff !important;font-weight:600;cursor:default}

/* Сворачиваемые блоки настроек: заголовок кликабелен, тело прячется по классу pk-collapsed. Большие
   таблицы (маппинг/жанры) свёрнуты по умолчанию, чтобы страница не растягивалась и было видно, что ниже. */
#pk-settings-form .panel-heading{cursor:pointer;user-select:none;-webkit-user-select:none}
#pk-settings-form .panel-heading .pk-caret{float:right;transition:transform .15s ease;opacity:.6}
#pk-settings-form .panel.pk-collapsed>.panel-body{display:none}
#pk-settings-form .panel.pk-collapsed .pk-caret{transform:rotate(-90deg)}
</style>
<ul class="nav nav-tabs pk-page-nav">
    <?php foreach ($pkPages as $pkPageKey => $pkPageMeta): ?>
        <li class="<?= $pkPageKey === 'settings' ? 'active' : '' ?>">
            <a href="?mod=poiskkino&amp;pk_page=<?= htmlspecialchars($pkPageKey, ENT_QUOTES) ?>">
                <i class="fa <?= htmlspecialchars($pkPageMeta[0], ENT_QUOTES) ?>"></i> <?= htmlspecialchars($pkPageMeta[1], ENT_QUOTES) ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($pkSaveNotice !== null):
    $pkNoticeClass = in_array($pkSaveNotice['type'], ['success', 'warning', 'danger'], true) ? $pkSaveNotice['type'] : 'info'; ?>
    <div class="alert alert-<?= $pkNoticeClass ?>">
        <?= htmlspecialchars($pkSaveNotice['text'], ENT_QUOTES) ?>
    </div>
<?php endif; ?>

<form id="pk-settings-form" action="?mod=poiskkino&amp;pk_page=settings" method="post">
    <input type="hidden" name="user_hash" value="<?= htmlspecialchars($dle_login_hash, ENT_QUOTES) ?>">

    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-key"></i> Ключ доступа</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>Ключ ПоискКино</label>
                <input type="password" class="form-control" name="api_key" value="<?= htmlspecialchars($pkApiKeyFieldValue, ENT_QUOTES) ?>" autocomplete="off">
                <p class="help-block">Скопируйте ключ из личного кабинета ПоискКино. Без ключа модуль не заполняет и не обновляет посты.</p>
            </div>
            <button type="submit" name="pk_check_key" value="1" class="btn btn-default"><i class="fa fa-refresh"></i> Проверить</button>
            <a class="btn btn-default" href="<?= htmlspecialchars($pkConfig['get_key_url'] ?? $pkConfig['dashboard_url'] ?? '', ENT_QUOTES) ?>" target="_blank" rel="noopener">
                <i class="fa fa-external-link"></i> Получить / продлить ключ
            </a>
            <?php if ($pkCheckedKeyStatus !== null): ?>
                <p class="help-block">Проверен ключ из поля выше. Чтобы он заработал, нажмите «Сохранить настройки».</p>
            <?php endif; ?>
            <div class="alert <?= $pkTokenCalloutClass ?>" style="margin-top:15px;">
                <?= htmlspecialchars($pkTokenWidget['message'], ENT_QUOTES) ?>
                <?php if (!empty($pkTokenWidget['unlimited'])): ?>
                    <br>Запросов: без ограничений
                <?php elseif ($pkTokenWidget['ok']): ?>
                    <br>Осталось запросов: <?= (int)$pkTokenWidget['remaining'] ?> из <?= (int)$pkTokenWidget['limit'] ?>
                    <?php if ($pkTokenWidget['reset_human'] !== ''): ?>, сброс в <?= htmlspecialchars($pkTokenWidget['reset_human'], ENT_QUOTES) ?><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-random"></i> Данные ПоискКино → доп. поля сайта</h3></div>
        <div class="panel-body table-responsive">
            <p class="help-block">Выберите, в какое доп. поле сайта класть каждое значение. Что не выбрано — модуль не заполняет.</p>
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Данные ПоискКино</th>
                        <th>Доп. поле сайта</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (Mapper::availableApiFields() as $pkApiKey => $pkApiLabel): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($pkApiLabel, ENT_QUOTES) ?>
                            </td>
                            <td>
                                <select name="field_map[<?= htmlspecialchars($pkApiKey, ENT_QUOTES) ?>]" class="form-control">
                                    <option value="">— не заполнять —</option>
                                    <?php foreach ($pkXfieldLabels as $pkXfieldName => $pkXfieldLabel): ?>
                                        <option value="<?= htmlspecialchars($pkXfieldName, ENT_QUOTES) ?>" <?= (($pkFieldMapCurrent[$pkApiKey] ?? '') === $pkXfieldName) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($pkXfieldLabel, ENT_QUOTES) ?> (<?= htmlspecialchars($pkXfieldName, ENT_QUOTES) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (empty($pkXfieldLabels)): ?>
                <div class="alert alert-warning">На сайте нет доп. полей. Создайте их в разделе «Доп. поля» админки DLE — тогда сюда будет что записывать.</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-th-large"></i> Жанры → категории</h3></div>
        <div class="panel-body table-responsive">
            <?php if ($pkGenreListError !== null): ?>
                <div class="alert alert-warning">Не удалось загрузить список жанров (<?= htmlspecialchars($pkGenreListError, ENT_QUOTES) ?>). Впишите жанр вручную — так, как он пишется на Кинопоиске, например «драма».</div>
            <?php else: ?>
                <p class="help-block">Выберите категорию для нужных жанров — модуль положит фильм или сериал в неё. Жанры без категории просто не используются.</p>
            <?php endif; ?>
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Жанр</th>
                        <th>Категория сайта</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pkGenreMapRows as $pkGenreRow): ?>
                        <tr>
                            <td>
                                <?php if (!empty($pkGenreRow['fixed'])): ?>
                                    <?= htmlspecialchars($pkGenreRow['name'], ENT_QUOTES) ?>
                                    <input type="hidden" name="genre_map_key[]" value="<?= htmlspecialchars($pkGenreRow['name'], ENT_QUOTES) ?>">
                                <?php else: ?>
                                    <input type="text" class="form-control" name="genre_map_key[]" value="<?= htmlspecialchars($pkGenreRow['name'], ENT_QUOTES) ?>">
                                <?php endif; ?>
                            </td>
                            <td>
                                <select name="genre_map_val[]" class="form-control">
                                    <option value="0">— выберите категорию —</option>
                                    <?php foreach ($pkCategories as $pkCatRow): ?>
                                        <option value="<?= (int)$pkCatRow['id'] ?>" <?= ((int)$pkCatRow['id'] === (int)$pkGenreRow['cat_id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($pkCatRow['name'], ENT_QUOTES) ?> (ID <?= (int)$pkCatRow['id'] ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-sliders"></i> Обновление данных</h3></div>
        <div class="panel-body">
            <div class="checkbox">
                <label><input type="checkbox" name="update_completed" <?= !empty($pkConfig['update_completed']) ? 'checked' : '' ?>> Обновлять и завершённые сериалы (по умолчанию пропускаются)</label>
            </div>
            <div class="checkbox">
                <label><input type="checkbox" name="poster_download" <?= !empty($pkConfig['poster_download']) ? 'checked' : '' ?>> Сохранять постеры на свой сайт (папка uploads)</label>
            </div>

            <div class="form-group" style="margin-top:15px;">
                <label>Как часто проверять один пост, часов</label>
                <input type="number" min="1" class="form-control" style="max-width:150px;" name="time_check" value="<?= (int)($pkConfig['time_check'] ?? 1) ?>">
                <p class="help-block">Чем чаще, тем больше расход запросов. По умолчанию 24.</p>
            </div>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title"><i class="fa fa-clock-o"></i> Обновление по расписанию</h3></div>
        <div class="panel-body">
            <div class="form-group">
                <label>Секрет запуска</label>
                <input type="text" class="form-control" style="max-width:500px;" value="<?= htmlspecialchars((string)($pkConfig['cron_secret'] ?? ''), ENT_QUOTES) ?>" readonly>
                <?php if (empty($pkConfig['cron_secret'])): ?>
                    <p class="help-block">Нажмите «Сохранить настройки» — модуль создаст секрет сам, и здесь появится готовая команда.</p>
                <?php else: ?>
                    <p class="help-block">Он уже вставлен в команду ниже. Никому не показывайте.</p>
                <?php endif; ?>
            </div>
            <div class="checkbox">
                <label><input type="checkbox" name="cron_regenerate"> Создать новый секрет (старая команда перестанет работать — замените её в задании cron)</label>
            </div>
            <div class="form-group" style="margin-top:15px;">
                <label>Сколько постов обновлять за один запуск</label>
                <input type="number" min="1" class="form-control" style="max-width:150px;" name="cron_batch" value="<?= (int)($pkConfig['cron_batch'] ?? 1) ?>">
                <p class="help-block">По умолчанию 50.</p>
            </div>
            <?php if (!empty($pkConfig['cron_secret'])): ?>
                <label>Команда для планировщика (cron) на хостинге</label>
                <pre>curl -X POST -d "secret=<?= htmlspecialchars((string)$pkConfig['cron_secret'], ENT_QUOTES) ?>" <?= htmlspecialchars(rtrim((string)($config['http_home_url'] ?? ''), '/'), ENT_QUOTES) ?>/engine/ajax/poiskkino_cron.php</pre>
                <p class="help-block">Добавьте её в cron на сервере (через crontab или раздел «Cron» в панели управления хостингом).</p>
            <?php endif; ?>
        </div>
    </div>

    <button type="submit" name="pk_save" value="1" class="btn btn-primary btn-lg"><i class="fa fa-floppy-o"></i> Сохранить настройки</button>
</form>
<script>
(function () {
    "use strict";
    // Сворачиваемые блоки настроек. Заголовок панели переключает её тело; состояние (открыт/свёрнут)
    // на каждый блок запоминается в localStorage по тексту заголовка. Большие таблицы свёрнуты по
    // умолчанию, чтобы страница не растягивалась и было видно нижние блоки. Ставим форму в submit
    // без разворачивания — скрытые чекбоксы/инпуты внутри свёрнутых панелей всё равно отправляются.
    var form = document.getElementById("pk-settings-form");
    if (!form) { return; }
    var STORE = "pk_settings_panels_v1";
    var DEFAULT_COLLAPSED = ["Данные ПоискКино → доп. поля сайта", "Жанры → категории"];

    function loadState() {
        try { return JSON.parse(localStorage.getItem(STORE) || "{}") || {}; } catch (e) { return {}; }
    }
    function saveState(s) {
        try { localStorage.setItem(STORE, JSON.stringify(s)); } catch (e) { /* приватный режим — просто без памяти */ }
    }

    var state = loadState();
    var panels = form.querySelectorAll(".panel.panel-default");

    Array.prototype.forEach.call(panels, function (panel) {
        var heading = panel.querySelector(".panel-heading");
        if (!heading) { return; }
        var key = (heading.textContent || "").replace(/\s+/g, " ").trim();
        if (!key) { return; }

        // Каретка-индикатор.
        var caret = document.createElement("i");
        caret.className = "fa fa-chevron-down pk-caret";
        heading.appendChild(caret);

        // Начальное состояние: память → иначе дефолт для крупных таблиц → иначе открыт.
        var collapsed = Object.prototype.hasOwnProperty.call(state, key)
            ? !!state[key]
            : DEFAULT_COLLAPSED.indexOf(key) !== -1;
        panel.classList.toggle("pk-collapsed", collapsed);

        heading.addEventListener("click", function () {
            var nowCollapsed = panel.classList.toggle("pk-collapsed");
            state[key] = nowCollapsed;
            saveState(state);
        });
    });
})();
</script>
<?php
$pkContent = ob_get_clean();

echoheader('<i class="fa fa-cog"></i> ПоискКино — настройки', '');
echo $pkContent;
echofooter();
