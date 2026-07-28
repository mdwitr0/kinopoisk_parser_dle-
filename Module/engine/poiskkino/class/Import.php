<?php
// Импорт набора Kinopoisk ID: парсинг списка, проверка квоты до старта, батчи по
// import_batch (250) через moviesByIds, создание/заполнение постов, отчёт
// запрошено/создано/не найдено. При 403 (лимит) импорт останавливается и продолжается
// кнопкой «Продолжить» в ТОЙ ЖЕ вкладке — состояние ($state) держится в браузере, на сервере
// НЕ персистится. Перезагрузка/закрытие вкладки теряет прогресс: повторный запуск идёт с
// начала списка (дубли постов не создаются — дедуп по kp_id в LinkTable, — но квота на уже
// пройденные id тратится заново).

namespace Poiskkino\Dle;

class Import
{
    /** @var ApiClient */
    private $api;

    /** @var Mapper */
    private $mapper;

    /** @var NewsWriter */
    private $writer;

    /** @var LinkTable */
    private $linkTable;

    /** @var PosterStore */
    private $posterStore;

    /** @var TokenStatus */
    private $tokenStatus;

    /** @var Logger */
    private $logger;

    public function __construct(
        ?ApiClient $api = null,
        ?Mapper $mapper = null,
        ?NewsWriter $writer = null,
        ?LinkTable $linkTable = null,
        ?PosterStore $posterStore = null
    ) {
        $this->api = $api ?? new ApiClient();
        $this->mapper = $mapper ?? new Mapper();
        $this->writer = $writer ?? new NewsWriter();
        $this->linkTable = $linkTable ?? new LinkTable();
        $this->posterStore = $posterStore ?? new PosterStore();
        // Квота проверяется тем же ключом, что и сам импорт — используем переданный/дефолтный ApiClient.
        $this->tokenStatus = new TokenStatus($this->api);
        $this->logger = new Logger('import');
    }

    /**
     * Разбор пользовательского ввода в список Kinopoisk ID: числа, разделённые пробелом,
     * запятой или переводом строки, а также ссылки вида kinopoisk.ru/film/NNN/ и /series/NNN/.
     * Дубликаты схлопываются, неположительные значения отбрасываются.
     */
    public function parseIds(string $raw): array
    {
        // Токенизация по пробелам/запятым/переводам строк, затем из каждого токена берём id
        // адресно: из ссылки КП — число после /film/ или /series/; иначе — только если токен
        // целиком число. Прочие токены пропускаем и НЕ выдумываем id из случайных чисел
        // (например из ?utm=2 в ссылке) — иначе молча создали бы пост не по тому id.
        $ids = [];
        foreach (preg_split('/[\s,]+/', trim($raw)) as $token) {
            if ($token === '') {
                continue;
            }
            if (preg_match('~/(?:film|series)/(\d+)~i', $token, $m)) {
                $id = (int)$m[1];
            } elseif (ctype_digit($token)) {
                $id = (int)$token;
            } else {
                continue;
            }
            if ($id > 0) {
                // Ключ массива = само значение — дедуп без потери порядка первого появления.
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Один батч импорта (вызывается AJAX-циклом админки, пока done=false). $state:
     * ids[], cursor, created, updated, missing[], done — переносятся между вызовами как есть,
     * поэтому прогресс не теряется даже при остановке по лимиту.
     */
    public function step(array $state): array
    {
        $state = $this->normalizeState($state);

        if ($state['done'] || empty($state['ids'])) {
            $state['done'] = true;
            return $this->progress($state);
        }

        // Шаг 0: заводим доп-поля модуля (в т.ч. ID-поля связи §8.5) до создания постов — Mapper пишет
        // идентификаторы и при обычном импорте по списку id, поэтому провижен нужен и здесь, не только у
        // импорта сериала. Идемпотентно; на «Продолжить» после лимита (cursor>0) не повторяется.
        if ($state['cursor'] === 0) {
            $this->ensureModuleFields();
        }

        $batchSize = $this->batchSize();
        $slice = array_slice($state['ids'], $state['cursor'], $batchSize);

        if (empty($slice)) {
            $state['done'] = true;
            return $this->progress($state);
        }

        // Отбраковываем id вне диапазона, который принимает /v1.4/movie (import_id_min..import_id_max):
        // один такой id роняет ВЕСЬ батч (HTTP 400) и теряет соседние. Мутацию $state откладываем
        // до успешного ответа API — иначе повтор батча (кнопка «Продолжить» после лимита) добавил
        // бы эти id в «не найдено» повторно.
        $idMin = (int)(ConfigStore::current()['import_id_min'] ?? 250);
        $idMax = (int)(ConfigStore::current()['import_id_max'] ?? 15000000);
        $validSlice = [];
        $outOfRange = [];
        foreach ($slice as $sliceId) {
            if ($sliceId >= $idMin && $sliceId <= $idMax) {
                $validSlice[] = $sliceId;
            } else {
                $outOfRange[] = $sliceId;
            }
        }

        // Весь батч вне диапазона — записываем в «не найдено» и двигаемся дальше без запроса к API.
        if (empty($validSlice)) {
            foreach ($outOfRange as $badId) {
                $state['missing'][] = $badId;
                $this->logger->warn('импорт: id вне диапазона API, пропущен', ['kp_id' => $badId, 'min' => $idMin, 'max' => $idMax]);
            }
            $state['cursor'] += count($slice);
            $state['done'] = $state['cursor'] >= count($state['ids']);

            return $this->progress($state);
        }

        // Бюджет проверяем ДО запроса — один батч всегда стоит 1 запрос к API, независимо от размера.
        if (!$this->tokenStatus->quotaSufficient(1)) {
            $this->logger->warn('импорт остановлен: квоты недостаточно на очередной батч', [
                'cursor' => $state['cursor'],
                'batch_size' => count($validSlice),
            ]);

            $result = $this->progress($state);
            $result['done'] = false;
            $result['limited'] = true;

            return $result;
        }

        try {
            $docs = $this->api->moviesByIds($validSlice, $this->mapper->selectFields());
        } catch (ApiLimitException $e) {
            // 403 — суточный лимит исчерпан прямо на этом батче. Прогресс уже накопленный
            // в $state не трогаем, импорт продолжится тем же cursor кнопкой «Продолжить».
            $this->logger->warn('импорт остановлен лимитом API (403)', [
                'cursor' => $state['cursor'],
                'batch_size' => count($validSlice),
                'reset_at' => $e->resetAt(),
            ]);

            $result = $this->progress($state);
            $result['done'] = false;
            $result['limited'] = true;
            $result['reset_human'] = $this->resetHuman($e->resetAt());

            return $result;
        }

        // Ответ получен — коммитим батч целиком: найденные импортируем, ненайденные и
        // отбракованные по диапазону пишем в «не найдено», курсор двигаем на весь slice.
        $found = [];
        foreach ($docs as $doc) {
            $kpId = isset($doc['id']) ? (int)$doc['id'] : 0;
            if ($kpId <= 0) {
                continue; // документ без опознаваемого id — считаем как не пришедший (см. ниже)
            }
            $found[$kpId] = true;

            $this->importOne($kpId, $doc, $state);
        }

        foreach ($validSlice as $requestedId) {
            if (!isset($found[$requestedId])) {
                $state['missing'][] = $requestedId;
            }
        }

        foreach ($outOfRange as $badId) {
            $state['missing'][] = $badId;
            $this->logger->warn('импорт: id вне диапазона API, пропущен', ['kp_id' => $badId, 'min' => $idMin, 'max' => $idMax]);
        }

        $state['cursor'] += count($slice);
        $state['done'] = $state['cursor'] >= count($state['ids']);

        $this->logger->info('импорт: батч обработан', [
            'cursor' => $state['cursor'],
            'total' => count($state['ids']),
            'created' => $state['created'],
            'updated' => $state['updated'],
            'missing_total' => count($state['missing']),
        ]);

        return $this->progress($state);
    }

    /** Создаёт или обновляет один пост по карточке API и фиксирует связку в LinkTable. */
    private function importOne(int $kpId, array $doc, array &$state): void
    {
        $existingLink = $this->linkTable->byKpId($kpId);
        $existingPost = $existingLink !== null ? $this->loadPost((int)$existingLink['news_id']) : [];

        $changes = $this->mapper->applyToPost($doc, $existingPost);

        // Контракт Mapper: фолбэк short_story ← обрезка description не замалчиваем.
        if (!empty($changes['short_from_desc'])) {
            $this->logger->info('импорт: short_story получен обрезкой description (нет shortDescription у API)', [
                'kp_id' => $kpId,
            ]);
        }

        $posterWebPath = null;
        // Качаем постер только когда это включено в конфиге. При poster_download=false
        // download() штатно вернёт null — это осознанный пропуск, а НЕ сбой, и WARN «не скачан»
        // тут ложный: иначе журнал забивается тревогой на каждый пост при выключенных постерах.
        if (!empty($changes['poster_url']) && !empty(ConfigStore::current()['poster_download'])) {
            $posterWebPath = $this->posterStore->download($kpId, $changes['poster_url']);
            if ($posterWebPath === null) {
                // Постер некритичен для импорта, но факт неудачи при ВКЛЮЧЁННОЙ загрузке не глотаем молча.
                $this->logger->warn('импорт: постер не скачан, пост создаётся/обновляется без него', [
                    'kp_id' => $kpId,
                ]);
            }
        }

        if ($existingLink === null) {
            $newsId = $this->writer->create($changes, $posterWebPath);
            $state['created']++;
        } else {
            $newsId = (int)$existingLink['news_id'];
            $this->writer->update($newsId, $changes, $posterWebPath);
            $state['updated']++;
        }

        $seasonsJson = !empty($changes['seasons']) ? json_encode($changes['seasons'], JSON_UNESCAPED_UNICODE) : null;

        $this->linkTable->upsert($newsId, $kpId, [
            'is_series' => !empty($changes['is_series']),
            'status' => (string)($changes['status'] ?? ''),
            'seasons_json' => $seasonsJson,
            'completed' => 0,
            'last_check_at' => time(),
            'fail_count' => 0,
        ]);
    }

    /**
     * Один шаг пакетного импорта СЕРИАЛА: три уровня отдельных постов (§8.2 contract) —
     * пост-сериал (шоу целиком), пост-сезон на каждый сезон, пост-эпизод на каждую серию. Связь
     * уровней между собой не хранится в полях: каждый пост несёт якоря (poiskkino_kp_id/season/
     * episode) + строку в таблице связей, а навигация сезонов/серий/пагинация строится ДИНАМИЧЕСКИ
     * на show.full (§8.2/§8.5). ШАГ = один сезон (его эпизод-посты + пост-сезон). Данные — карточка
     * серии (/movie) + все сезоны с эпизодами (/v1.4/season), обе из кэша 1ч: реальный запрос к API
     * уходит только на первом шаге (2 единицы), дальше шаги читают тёплый кэш (0 единиц). $state
     * (series_id, season_cursor, seasons_total, created, updated, failed[], done) переносится между
     * вызовами через браузер — прогресс не теряется при остановке. На первом шаге создаётся
     * пост-сериал, дальше по сезону за шаг: эпизод-посты, затем пост-сезон.
     */
    public function importSeriesStep(array $state): array
    {
        $state = $this->normalizeSeriesState($state);

        if ($state['done']) {
            return $this->seriesProgress($state);
        }

        $seriesId = $state['series_id'];
        $idMin = (int)(ConfigStore::current()['import_id_min'] ?? 250);
        $idMax = (int)(ConfigStore::current()['import_id_max'] ?? 15000000);
        if ($seriesId < $idMin || $seriesId > $idMax) {
            // id вне диапазона, принимаемого /v1.4/movie — заведомо битый запрос не шлём,
            // честно останавливаемся с сообщением (без тихого «ничего не найдено»).
            $state['done'] = true;
            $state['error_message'] = 'ID сериала вне диапазона API (' . $idMin . '–' . $idMax . ').';
            return $this->seriesProgress($state);
        }

        // Бюджет (карточка + сезоны = 2 запроса) проверяем только на первом шаге: тогда кэш
        // холодный и запрос реально уйдёт. Дальнейшие шаги бьют по тёплому кэшу (0 единиц), их
        // блокировать по остатку квоты нельзя — иначе резюме уже оплаченного импорта встало бы зря.
        if ($state['season_cursor'] === 0 && !$this->tokenStatus->quotaSufficient(2)) {
            $this->logger->warn('импорт сериала остановлен: квоты недостаточно на карточку+сезоны (2 запроса)', [
                'series_id' => $seriesId,
            ]);
            $result = $this->seriesProgress($state);
            $result['limited'] = true;
            return $result;
        }

        try {
            $movie = $this->api->movieCached($seriesId);
            $seasonDocs = $this->api->seasonsCached($seriesId);
        } catch (ApiLimitException $e) {
            // 403 на холодном кэше — суточный лимит исчерпан. Прогресс не трогаем, «Продолжить»
            // повторит тот же шаг, когда лимит сбросится.
            $this->logger->warn('импорт сериала остановлен лимитом API (403)', [
                'series_id' => $seriesId,
                'reset_at' => $e->resetAt(),
            ]);
            $result = $this->seriesProgress($state);
            $result['limited'] = true;
            $result['reset_human'] = $this->resetHuman($e->resetAt());
            return $result;
        }

        $seasons = $this->orderedSeasons($seasonDocs);
        $state['seasons_total'] = count($seasons);

        if (empty($seasons)) {
            // Нет сезонов: либо это фильм (не сериал), либо у сериала пустой список серий в API.
            // Не молчим — отдаём осмысленный признак, UI показывает понятное сообщение.
            $state['done'] = true;
            $state['not_series'] = !((bool)($movie['isSeries'] ?? false));
            $this->logger->info('импорт сериала: сезонов не найдено', [
                'series_id' => $seriesId,
                'is_series' => (bool)($movie['isSeries'] ?? false),
            ]);
            return $this->seriesProgress($state);
        }

        // Series-база (жанры/актёры/рейтинг/постер серии) считается один раз на шаг: эпизод- и
        // сезон-посты наследуют её xfields/категории. Existing-мердж для них не нужен — они
        // статические снимки (completed=1); данные серии всегда заполняются заново.
        $seriesBase = $this->mapper->applyToPost($movie, []);

        // Первый шаг: заводим служебные доп-поля модуля (id-поля связи, если их ещё нет) и создаём/
        // обновляем пост-сериал. Навигация по сезонам/сериям — динамическая (строится на show.full из
        // таблицы связей по kp_id), поэтому списки ссылок в посты не пишем.
        if ($state['season_cursor'] === 0) {
            $this->ensureModuleFields();
            $this->importShow($seriesId, $movie, $state);
        }

        // Шаг = seriesBatchSize() сезонов (дефолт 1). Для каждого сезона: эпизоды → пост-сезон.
        $slice = array_slice($seasons, $state['season_cursor'], $this->seriesBatchSize());
        foreach ($slice as $season) {
            $this->importSeasonWithEpisodes($seriesId, $movie, $seriesBase, $season, $state);
        }

        $state['season_cursor'] += count($slice);

        // Последний шаг: импорт сериала закрыт. Навигация динамическая — дописывать нечего.
        if ($state['season_cursor'] >= $state['seasons_total']) {
            $state['done'] = true;
        }

        $this->logger->info('импорт сериала: сезон-батч обработан', [
            'series_id' => $seriesId,
            'season_cursor' => $state['season_cursor'],
            'seasons_total' => $state['seasons_total'],
            'created' => $state['created'],
            'updated' => $state['updated'],
            'failed' => count($state['failed']),
        ]);

        return $this->seriesProgress($state);
    }

    /**
     * Пост-СЕРИАЛ (шоу целиком): обычный movie-маппинг серии (как ID-импорт одним постом),
     * дедуп по byKpId (фильтрует season_num IS NULL — не спутает с сезон/эпизод-постами того же
     * kp_id), связка completed=0 (крон обновляет его как обычный сериал).
     */
    private function importShow(int $seriesId, array $movie, array &$state): void
    {
        $existingLink = $this->linkTable->byKpId($seriesId);
        $existingPost = $existingLink !== null ? $this->loadPost((int)$existingLink['news_id']) : [];
        $changes = $this->mapper->applyToPost($movie, $existingPost);

        if (!empty($changes['short_from_desc'])) {
            $this->logger->info('импорт сериала: short_story сериала получен обрезкой description', [
                'kp_id' => $seriesId,
            ]);
        }

        $posterWebPath = null;
        if (!empty($changes['poster_url']) && !empty(ConfigStore::current()['poster_download'])) {
            $posterWebPath = $this->posterStore->download($seriesId, (string)$changes['poster_url']);
            if ($posterWebPath === null) {
                $this->logger->warn('импорт сериала: постер сериала не скачан, пост без него', ['kp_id' => $seriesId]);
            }
        }

        if ($existingLink === null) {
            $newsId = $this->writer->create($changes, $posterWebPath);
            $state['created']++;
        } else {
            $newsId = (int)$existingLink['news_id'];
            $this->writer->update($newsId, $changes, $posterWebPath);
            $state['updated']++;
        }

        $seasonsJson = !empty($changes['seasons']) ? json_encode($changes['seasons'], JSON_UNESCAPED_UNICODE) : null;
        $this->linkTable->upsert($newsId, $seriesId, [
            'is_series' => !empty($changes['is_series']),
            'status' => (string)($changes['status'] ?? ''),
            'seasons_json' => $seasonsJson,
            'completed' => 0,
            'last_check_at' => time(),
            'fail_count' => 0,
        ]);
    }

    /**
     * Один сезон: сначала все его эпизод-посты, затем пост-сезон. Каждый пост получает якоря связи
     * (poiskkino_kp_id/season/episode пишет Mapper) и строку в таблице связей — этого достаточно, чтобы
     * навигация построилась динамически на show.full. Списки ссылок в поля постов НЕ пишем.
     */
    private function importSeasonWithEpisodes(int $seriesId, array $movie, array $seriesBase, array $season, array &$state): void
    {
        $seasonNumber = (int)$season['number'];

        // 1. Эпизод-посты (дети).
        foreach ($season['episodes'] as $episode) {
            $changes = $this->mapper->episodePostChanges($seriesBase, $movie, $seasonNumber, $episode);
            $this->importEpisode($changes, $state);
        }

        // 2. Пост-сезон.
        $seasonChanges = $this->mapper->seasonPostChanges($seriesBase, $movie, $season);
        $this->importSeason($seasonChanges, $state);
    }

    /**
     * Создаёт/обновляет один пост-эпизод из изменений Mapper::episodePostChanges и фиксирует связку.
     * Возвращает news_id или null, если создание упало (битый эпизод не роняет весь импорт —
     * попадает в журнал и в отчёт «не создано»).
     * Картинка поста — кадр эпизода (уникальное имя файла) с фолбэком на постер серии. Связка:
     * kp_id = id сериала, season/episode заданы, completed=1 — статический снимок, который крон-
     * обновление (работает по /movie сериала) НЕ должно перезаписать данными всего сериала.
     */
    private function importEpisode(array $changes, array &$state): ?int
    {
        $seriesId = (int)$changes['kp_id'];
        $season = (int)$changes['season_num'];
        $episode = (int)$changes['episode_num'];

        // Контракт Mapper: фолбэк short_story ← обрезка описания эпизода не замалчиваем.
        if (!empty($changes['short_from_desc'])) {
            $this->logger->info('импорт сериала: short_story получен обрезкой description эпизода', [
                'kp_id' => $seriesId, 'season' => $season, 'episode' => $episode,
            ]);
        }

        $imageWebPath = null;
        if (!empty(ConfigStore::current()['poster_download'])) {
            if (!empty($changes['still_url'])) {
                $imageWebPath = $this->posterStore->downloadStill($seriesId, $season, $episode, (string)$changes['still_url']);
            }
            // Нет кадра эпизода (или не скачался) — берём постер серии как запасную картинку.
            if ($imageWebPath === null && !empty($changes['poster_url'])) {
                $imageWebPath = $this->posterStore->download($seriesId, (string)$changes['poster_url']);
            }
        }

        try {
            $existing = $this->linkTable->byEpisode($seriesId, $season, $episode);
            if ($existing === null) {
                $newsId = $this->writer->create($changes, $imageWebPath);
                $state['created']++;
            } else {
                $newsId = (int)$existing['news_id'];
                $this->writer->update($newsId, $changes, $imageWebPath);
                $state['updated']++;
            }
        } catch (\Throwable $e) {
            // Один битый эпизод не должен ронять весь импорт сериала — фиксируем и идём дальше,
            // но не молча: попадает в журнал и в отчёт «не создано».
            $this->logger->warn('импорт сериала: эпизод не создан', [
                'kp_id' => $seriesId, 'season' => $season, 'episode' => $episode, 'error' => $e->getMessage(),
            ]);
            $state['failed'][] = 's' . $season . 'e' . $episode;
            return null;
        }

        $this->linkTable->upsert($newsId, $seriesId, [
            'is_series' => false,
            'season_num' => $season,
            'episode_num' => $episode,
            'status' => (string)($changes['status'] ?? ''),
            'seasons_json' => null,
            'completed' => true,
            'last_check_at' => time(),
            'fail_count' => 0,
        ]);

        return $newsId;
    }

    /**
     * Создаёт/обновляет один пост-СЕЗОН из Mapper::seasonPostChanges и фиксирует связку. Дедуп
     * bySeason(series, season): повторный импорт обновляет тот же пост. completed=1 — статический
     * снимок, крон (по /movie сериала) его не трогает. Картинка — постер серии (своего
     * кадра у сезона нет). Возвращает news_id или null, если создание упало.
     */
    private function importSeason(array $changes, array &$state): ?int
    {
        $seriesId = (int)$changes['kp_id'];
        $season = (int)$changes['season_num'];

        if (!empty($changes['short_from_desc'])) {
            $this->logger->info('импорт сериала: short_story сезона получен обрезкой description', [
                'kp_id' => $seriesId, 'season' => $season,
            ]);
        }

        $imageWebPath = null;
        if (!empty(ConfigStore::current()['poster_download']) && !empty($changes['poster_url'])) {
            $imageWebPath = $this->posterStore->download($seriesId, (string)$changes['poster_url']);
        }

        try {
            $existing = $this->linkTable->bySeason($seriesId, $season);
            if ($existing === null) {
                $newsId = $this->writer->create($changes, $imageWebPath);
                $state['created']++;
            } else {
                $newsId = (int)$existing['news_id'];
                $this->writer->update($newsId, $changes, $imageWebPath);
                $state['updated']++;
            }
        } catch (\Throwable $e) {
            $this->logger->warn('импорт сериала: пост-сезон не создан', [
                'kp_id' => $seriesId, 'season' => $season, 'error' => $e->getMessage(),
            ]);
            $state['failed'][] = 's' . $season;
            return null;
        }

        $this->linkTable->upsert($newsId, $seriesId, [
            'is_series' => false,
            'season_num' => $season,
            'episode_num' => null,
            'status' => (string)($changes['status'] ?? ''),
            'seasons_json' => null,
            'completed' => true,
            'last_check_at' => time(),
            'fail_count' => 0,
        ]);

        return $newsId;
    }

    /**
     * Упорядоченный список сезонов из docs[] /v1.4/season, эпизоды внутри отсортированы по номеру
     * серии, сами сезоны — по номеру сезона (порядок из API идёт по _id, не по номеру). Сезон 0
     * (спецвыпуски) не отбрасываем — это контент. Форма дока сохраняется + нормализованный episodes[].
     */
    private function orderedSeasons(array $seasonDocs): array
    {
        $seasons = [];
        foreach ($seasonDocs as $doc) {
            if (!is_array($doc) || !isset($doc['number'])) {
                continue;
            }
            $episodes = [];
            foreach ($doc['episodes'] ?? [] as $ep) {
                if (!is_array($ep) || !isset($ep['number'])) {
                    continue;
                }
                $episodes[] = $ep;
            }
            usort($episodes, static function ($a, $b) {
                return (int)$a['number'] <=> (int)$b['number'];
            });
            $doc['episodes'] = $episodes;
            $seasons[] = $doc;
        }

        usort($seasons, static function ($a, $b) {
            return (int)$a['number'] <=> (int)$b['number'];
        });

        return $seasons;
    }

    /**
     * Заводит недостающие доп-поля модуля (ID-поля связи §8.5) на шаге 0 ЛЮБОГО импорта — иначе DLE не
     * покажет их в форме новости/шаблоне, а Mapper писал бы «в никуда» (значение осело бы в блобе
     * _post.xfields, но поле не видно и [xfvalue_*] не работает). Зовётся и пакетным импортом сериала,
     * и обычным импортом по списку id — ID-поля пишет Mapper в обоих путях. Заодно чистит устаревшие поля
     * прошлых версий (списки ссылок сезонов/серий — навигация стала динамической). Идемпотентно (поле,
     * заведённое владельцем вручную, не трогаем). Ошибку создания не глушим: WARN в журнал (напр.
     * DLE 2026 — автосоздание недоступно, владелец заведёт руками), но импорт продолжаем.
     */
    private function ensureModuleFields(): void
    {
        $result = Xfields::ensureConfiguredFields(ConfigStore::current());

        foreach ($result['created'] as $field) {
            $this->logger->info('импорт: заведено доп-поле модуля', ['field' => $field]);
        }
        foreach ($result['updated'] as $field) {
            $this->logger->info('импорт: обновлена подпись доп-поля модуля', ['field' => $field]);
        }
        foreach ($result['removed'] as $field) {
            $this->logger->info('импорт: удалено устаревшее доп-поле модуля', ['field' => $field]);
        }
        foreach ($result['errors'] as $field => $error) {
            $this->logger->warn('импорт: доп-поле модуля не заведено/не удалено — заведите/удалите вручную', [
                'field' => $field, 'error' => $error,
            ]);
        }
    }

    /** Размер батча импорта сериала — число СЕЗОНОВ за шаг, из конфига, зажатое в 1..200. */
    private function seriesBatchSize(): int
    {
        $configured = (int)(ConfigStore::current()['import_series_batch'] ?? 1);

        return max(1, min($configured, 200));
    }

    /** Дополняет $state импорта сериала недостающими ключами (на первом вызове задан только series_id). */
    private function normalizeSeriesState(array $state): array
    {
        return [
            'series_id' => (int)($state['series_id'] ?? 0),
            'season_cursor' => (int)($state['season_cursor'] ?? 0),
            'seasons_total' => (int)($state['seasons_total'] ?? 0),
            'created' => (int)($state['created'] ?? 0),
            'updated' => (int)($state['updated'] ?? 0),
            'failed' => array_values($state['failed'] ?? []),
            'done' => (bool)($state['done'] ?? false),
        ];
    }

    /** $state импорта сериала + сводка total/processed (по сезонам) для прогресс-бара UI. */
    private function seriesProgress(array $state): array
    {
        $state['total'] = $state['seasons_total'];
        $state['processed'] = min($state['season_cursor'], $state['seasons_total']);

        return $state;
    }

    /** Текущая строка _post для merge-решений Mapper::applyToPost (пусто при создании нового поста). */
    private function loadPost(int $newsId): array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_post WHERE id = ' . (int)$newsId . ' LIMIT 1');

        return is_array($row) ? $row : [];
    }

    /** Размер батча из конфига, зажатый в границы 1..250 (лимит /v1.4/movie подтверждён контрактом). */
    private function batchSize(): int
    {
        $configured = (int)(ConfigStore::current()['import_batch'] ?? 250);

        return max(1, min($configured, 250));
    }

    /** Дополняет $state недостающими ключами на первом вызове (когда заданы только ids). */
    private function normalizeState(array $state): array
    {
        return [
            'ids' => array_values($state['ids'] ?? []),
            'cursor' => (int)($state['cursor'] ?? 0),
            'created' => (int)($state['created'] ?? 0),
            'updated' => (int)($state['updated'] ?? 0),
            'missing' => array_values($state['missing'] ?? []),
            'done' => (bool)($state['done'] ?? false),
        ];
    }

    /** $state, дополненный сводкой прогресса (total/processed) для UI. */
    private function progress(array $state): array
    {
        $state['total'] = count($state['ids']);
        $state['processed'] = min($state['cursor'], $state['total']);

        return $state;
    }

    /** ISO 8601 resetAt из ApiLimitException → «HH:MM МСК» для сообщения пользователю. */
    private function resetHuman(?string $resetAtIso): ?string
    {
        if ($resetAtIso === null) {
            return null;
        }

        try {
            $dt = new \DateTime($resetAtIso);
            $dt->setTimezone(new \DateTimeZone('Europe/Moscow'));

            return $dt->format('H:i') . ' МСК';
        } catch (\Exception $e) {
            // Нераспознанный формат даты не должен ронять ответ импорта — сброс не критичен для progress.
            return null;
        }
    }
}
