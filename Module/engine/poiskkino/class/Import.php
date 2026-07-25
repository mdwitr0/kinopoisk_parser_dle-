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
