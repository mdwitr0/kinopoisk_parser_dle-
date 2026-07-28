<?php
// Admin-AJAX обработчик модуля: поиск/заполнение для редактора, шаг импорта, самообновление,
// статус ключа. Вызывается из admin/admin.php при ?pk_ajax=1, то есть в УЖЕ аутентифицированном
// контексте admin.php: engine/inc/include/init.php уже поднял $is_logged/$member_id/$dle_login_hash
// и сам отсёк не-админов (user_group != 1 → die()). Поэтому свой boot/сессию НЕ поднимаем —
// standalone-эндпоинт этого сделать не может (dle_session() лишь стартует сессию, а идентификацию
// участника выполняет sitelogin.php внутри admin-init). Отдаём строго JSON.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// Гасим весь вывод, накопленный admin.php/скином до этой точки — ответ строго JSON, без чрома.
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');

// Явный admin-гард (в дополнение к user_group!=1 die() в admin-init — защита в глубину).
// Признак входа берём из константы LOGGED_IN admin-init: переменная $is_logged в область
// подключения модуля не протягивается, а LOGGED_IN и $member_id (группа) — доступны.
if (!defined('LOGGED_IN') || !LOGGED_IN || (int) ($member_id['user_group'] ?? 0) !== 1) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden', 'message' => 'Требуется вход администратора DLE'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = (string) ($_REQUEST['action'] ?? '');
// CSRF (user_hash) требуется для действий, которые ЛИБО пишут в БД, ЛИБО тратят платную квоту
// API — не только для мутаций. search/fill стоят по 1 запросу к лимитированному API, поэтому
// тоже под CSRF: иначе GET-ссылка admin.php?...&action=fill&kp_id=N от залогиненного админа
// (top-level переход переживает SameSite=Lax) молча жгла бы квоту чужими руками. Легитимный
// фронт (inc/js/poiskkino.js) уже шлёт user_hash для всех этих действий.
$csrfRequired = ['import_step', 'import_series_step', 'sync_links', 'selfupdate_run', 'search', 'fill', 'seasons'];
if (in_array($action, $csrfRequired, true)) {
    if (($_REQUEST['user_hash'] ?? '') !== $dle_login_hash) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'csrf', 'message' => 'Неверный токен сессии'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// Конфиг модуля (dashboard_url для кнопки «Обновить тариф» в ответах об ошибках 401/403).
$pkConfig = poiskkino_config();

/** HTTP-статус ответа по типу структурной ошибки: auth→401, limit→403, всё остальное→500. */
function pkAjaxStatusFor(string $errorType): int
{
    if ($errorType === 'auth') {
        return 401;
    }
    if ($errorType === 'limit') {
        return 403;
    }

    return 500;
}

/** ISO8601 resetAt → 'HH:MM МСК' для сообщения о лимите; неизвестно/не парсится — пустая строка. */
function pkAjaxResetHuman(?string $resetAtIso): string
{
    if ($resetAtIso === null || $resetAtIso === '') {
        return '';
    }
    try {
        $dt = new DateTime($resetAtIso);
        $dt->setTimezone(new DateTimeZone('Europe/Moscow'));

        return $dt->format('H:i') . ' МСК';
    } catch (Exception $e) {
        return '';
    }
}

/**
 * Единая раскладка исключений API в структурный JSON-ответ (§6 contract.md, §8 impl-spec):
 * 401 → auth (+dashboard_url), 403 → limit (+reset_human/dashboard_url), прочее → server.
 * Никогда не отдаём пустой 200 с проглоченной ошибкой.
 */
function pkAjaxExceptionResponse(Throwable $e, array $pkConfig): array
{
    if ($e instanceof \Poiskkino\Dle\ApiAuthException) {
        return [
            'ok' => false,
            'error' => 'auth',
            'message' => $e->getMessage(),
            'dashboard_url' => (string) ($pkConfig['dashboard_url'] ?? ''),
        ];
    }
    if ($e instanceof \Poiskkino\Dle\ApiLimitException) {
        return [
            'ok' => false,
            'error' => 'limit',
            'message' => $e->getMessage(),
            'reset_human' => pkAjaxResetHuman($e->resetAt()),
            'dashboard_url' => (string) ($pkConfig['dashboard_url'] ?? ''),
        ];
    }

    return [
        'ok' => false,
        'error' => 'server',
        'message' => $e->getMessage(),
    ];
}

/** Отдаёт JSON и завершает запрос — единая точка выхода, чтобы не забыть exit после echo. */
function pkAjaxRespond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Отдаёт структурную ошибку по пойманному исключению — статус выводится из типа ошибки. */
function pkAjaxRespondException(Throwable $e, array $pkConfig): void
{
    $payload = pkAjaxExceptionResponse($e, $pkConfig);
    pkAjaxRespond($payload, pkAjaxStatusFor($payload['error']));
}

switch ($action) {
    case 'token':
        // Бесплатный вызов (не списывает лимит) — виджет статуса ключа. Кнопка «Обновить
        // показания» — явное действие пользователя, поэтому берём живой ответ (forceFresh),
        // минуя короткий кэш, и заодно освежаем его. Сам widgetData() по контракту никогда
        // не бросает, но оборачиваем на случай непредвиденной ошибки.
        try {
            $data = (new \Poiskkino\Dle\TokenStatus())->widgetData(true);
            pkAjaxRespond(['ok' => true, 'data' => $data]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'search':
        try {
            $q = trim((string) ($_REQUEST['q'] ?? ''));
            if ($q === '') {
                pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Пустой поисковый запрос'], 400);
            }

            // Кэш 1ч: подсказки поиска дёргаются на каждый ввод — не жжём квоту на повтор одного запроса.
            $docs = (new \Poiskkino\Dle\ApiClient())->searchCached($q);

            $results = [];
            foreach ($docs as $doc) {
                $poster = is_array($doc['poster'] ?? null) ? $doc['poster'] : [];
                $results[] = [
                    'id' => isset($doc['id']) ? (int) $doc['id'] : 0,
                    'name' => $doc['name'] ?? null,
                    'alternativeName' => $doc['alternativeName'] ?? null,
                    'year' => $doc['year'] ?? null,
                    'type' => $doc['type'] ?? null,
                    'rating_kp' => $doc['rating']['kp'] ?? null,
                    'poster' => $poster['previewUrl'] ?? ($poster['url'] ?? null),
                    // Сериал → клик по результату открывает навигатор сезонов/серий (инфо о сериале
                    // или инфо о серии), а не заполняет пост сразу. Фильм → заполняется как есть.
                    'is_series' => (bool) ($doc['isSeries'] ?? false),
                ];
            }

            pkAjaxRespond(['ok' => true, 'results' => $results]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'fill':
        try {
            $kpId = (int) ($_REQUEST['kp_id'] ?? 0);
            if ($kpId <= 0) {
                pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Не указан или некорректен kp_id'], 400);
            }

            $movie = (new \Poiskkino\Dle\ApiClient())->movieCached($kpId);
            $changes = (new \Poiskkino\Dle\Mapper())->applyToPost($movie, []);

            pkAjaxRespond(['ok' => true, 'fill' => [
                'title' => $changes['title'],
                'short_story' => $changes['short_story'],
                'full_story' => $changes['full_story'],
                'xfields' => $changes['xfields'],
                'categories' => $changes['categories'],
            // is_series — сигнал клиенту открыть навигатор сезонов/серий («Заполнить информацию о
            // сериале» + клик по серии), работает и для ввода по числовому id, и для выбора из поиска.
            ], 'is_series' => (bool) $changes['is_series']]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'seasons':
        // Навигатор сезонов/эпизодов редактора (§8.1 contract). Карточка серии + все сезоны с
        // эпизодами — обе из кэша 1ч (реальные запросы к API только на холодном кэше). Эпизоды
        // несут готовый fill = мердж серия+эпизод; сезон — только навигация. Выбор узла применяется
        // клиентом из дерева, без новых запросов. Открывается по клику на сериал в подсказках.
        try {
            $kpId = (int) ($_REQUEST['kp_id'] ?? 0);
            if ($kpId <= 0) {
                pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Не указан или некорректен kp_id'], 400);
            }

            $api = new \Poiskkino\Dle\ApiClient();
            $movie = $api->movieCached($kpId);
            $docs = $api->seasonsCached($kpId);
            $seasons = (new \Poiskkino\Dle\Mapper())->seasonsTree($movie, $docs);

            pkAjaxRespond(['ok' => true, 'seasons' => $seasons]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'import_step':
        try {
            $import = new \Poiskkino\Dle\Import();

            $rawState = (string) ($_REQUEST['state'] ?? '');
            if ($rawState !== '') {
                $state = json_decode($rawState, true);
                if (!is_array($state)) {
                    pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Некорректный state импорта'], 400);
                }
            } else {
                // Первый шаг — state ещё нет, собираем ids из сырого текста textarea.
                $ids = $import->parseIds((string) ($_REQUEST['ids'] ?? ''));
                if (empty($ids)) {
                    pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Список ID пуст или не распознан'], 400);
                }
                $state = ['ids' => $ids];
            }

            $result = $import->step($state);
            pkAjaxRespond(['ok' => true, 'state' => $result]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'import_series_step':
        // Пакетный импорт сериала: три уровня постов (сериал + сезоны + эпизоды); связь уровней несут
        // якоря постов + таблица связей, навигация строится динамически на show.full (§8.2 contract).
        // Шаг = один сезон. Первый шаг задаёт series_id, далее переносится весь state (season_cursor/
        // seasons_total/created/updated/failed). Как и обычный импорт — цикл шагов в браузере со стопом
        // на лимите и «Продолжить».
        try {
            $import = new \Poiskkino\Dle\Import();

            $rawState = (string) ($_REQUEST['state'] ?? '');
            if ($rawState !== '') {
                $state = json_decode($rawState, true);
                if (!is_array($state)) {
                    pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Некорректный state импорта'], 400);
                }
            } else {
                $seriesId = (int) ($_REQUEST['series_id'] ?? 0);
                if ($seriesId <= 0) {
                    pkAjaxRespond(['ok' => false, 'error' => 'bad_request', 'message' => 'Не указан ID сериала'], 400);
                }
                $state = ['series_id' => $seriesId];
            }

            $result = $import->importSeriesStep($state);
            pkAjaxRespond(['ok' => true, 'state' => $result]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'sync_links':
        // Пересборка связей сериала из ID-полей постов (§8.5 contract). БЕЗ запросов к API — только
        // скан _post по ID-полям и пересборка связок _poiskkino_news + навигации. Разовое действие
        // (не цикл шагов): один вызов проходит весь каталог. Пустое ID-поле KP → честный отказ.
        try {
            $report = (new \Poiskkino\Dle\LinkSync())->run();
            if (empty($report['ok'])) {
                pkAjaxRespond(['ok' => false, 'error' => 'bad_config', 'message' => (string) ($report['error'] ?? 'Синхронизация невозможна')], 400);
            }
            pkAjaxRespond(['ok' => true, 'report' => $report]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'selfupdate_check':
        try {
            $updater = new \Poiskkino\Dle\SelfUpdater();
            $manifest = $updater->checkForUpdate();

            pkAjaxRespond(['ok' => true, 'manifest' => $manifest, 'has_update' => $updater->hasUpdate()]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    case 'selfupdate_run':
        try {
            $result = (new \Poiskkino\Dle\SelfUpdater())->runUpdate();
            pkAjaxRespond(['ok' => true, 'result' => $result]);
        } catch (Throwable $e) {
            pkAjaxRespondException($e, $pkConfig);
        }
        break;

    default:
        pkAjaxRespond(['ok' => false, 'error' => 'unknown_action'], 400);
}
