<?php
// HTTP-клиент api.poiskkino.dev. Только cURL (SSL-верификация включена, фолбэков нет),
// заголовки X-API-KEY и User-Agent: poiskkino-dle/<версия>. Ретраи: 1 повтор на 5xx/сеть,
// на 429 — по Retry-After (максимум 2), на 403 (исчерпан лимит) — без ретраев, наружу.

namespace Poiskkino\Dle;

class ApiClient
{
    /** @var array Конфиг модуля (api_base_url, api_key, таймауты, лимиты кэша). */
    private $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? poiskkino_config();
    }

    /** Полная карточка фильма: GET /v1.4/movie/{id}. */
    public function movie(int $kpId): array
    {
        return $this->get('/v1.4/movie/' . $kpId);
    }

    /**
     * Сезоны и эпизоды сериала: GET /v1.4/season?movieId=…&limit=250 — одна страница.
     * Эпизоды встроены в каждый season-док (episodes[]); отдельной пагинации по эпизодам нет,
     * limit=250 (документированный максимум роута) ≥ числа сезонов любого сериала → 10-страничный
     * гейт бесплатного тарифа не задевается. Списывает 1 единицу лимита, как любой роут.
     */
    public function seasons(int $movieId): array
    {
        if ($movieId <= 0) {
            // Пустой/некорректный movieId — ошибка вызывающего кода, а не повод дёргать /season
            // без фильтра (вернул бы чужие сезоны и списал единицу впустую).
            throw new \InvalidArgumentException('seasons: некорректный movieId');
        }

        $data = $this->get('/v1.4/season', [
            'movieId' => $movieId,
            'limit' => 250,
        ]);

        return $this->extractDocs($data);
    }

    /** Поиск по названию: GET /v1.4/movie/search?query=&page=1&limit=10 — одна страница. */
    public function search(string $query): array
    {
        $data = $this->get('/v1.4/movie/search', [
            'query' => $query,
            'page' => 1,
            'limit' => (int) ($this->config['search_limit'] ?? 10),
        ]);

        return $this->extractDocs($data);
    }

    /** Батч по списку ID: GET /v1.4/movie?id=…&limit=250&selectFields=…. */
    public function moviesByIds(array $kpIds, array $selectFields): array
    {
        if (empty($kpIds)) {
            // Пустой батч — ошибка вызывающего кода (Import должен резать список на непустые
            // куски), а не повод молча дёргать API без фильтра по id.
            throw new \InvalidArgumentException('moviesByIds: пустой список kpId');
        }

        $params = [
            'id' => array_map('intval', $kpIds),
            // 250 — задокументированный максимум страницы этого роута API, а не настраиваемая
            // величина; порезка списка на батчи ≤250 — забота вызывающего (Import, config import_batch).
            'limit' => 250,
        ];
        if (!empty($selectFields)) {
            $params['selectFields'] = implode(',', $selectFields);
        }

        $data = $this->get('/v1.4/movie', $params);

        return $this->extractDocs($data);
    }

    /** Статус ключа: GET /v1.5/token — лимит не списывает. */
    public function tokenInfo(): array
    {
        return $this->get('/v1.5/token');
    }

    /**
     * Статус ключа с коротким локальным кэшем (сек), чтобы навигация между страницами
     * админки модуля не ждала /v1.5/token на КАЖДЫЙ рендер виджета. Кэшируем ТОЛЬКО успешный
     * ответ — ошибки (401/лимит/сеть) не кэшируются, следующий рендер их перепробует. Файл кэша
     * привязан к hash(api_key): смена ключа автоматически инвалидирует старый кэш. Явные действия
     * («Проверить», «Обновить показания») зовут с $forceFresh=true — берут живой ответ и перезаписывают кэш.
     */
    public function tokenInfoCached(bool $forceFresh = false): array
    {
        $file = $this->tokenStatusCacheFile();
        $ttlSeconds = (int) ($this->config['token_status_cache_seconds'] ?? 120);

        if (!$forceFresh && $ttlSeconds > 0) {
            $cached = $this->readJsonCache($file, $ttlSeconds);
            if ($cached !== null) {
                return $cached;
            }
        }

        $info = $this->tokenInfo(); // бросает при 401/403/сети — до записи кэша не доходит
        $this->writeJsonCache($file, $info);

        return $info;
    }

    /** Справочник значений поля (genres.name / countries.name), локальный кэш 24 ч. */
    public function possibleValues(string $field): array
    {
        $cacheFile = $this->possibleValuesCacheFile($field);
        $ttlHours = (float) ($this->config['possible_values_cache_hours'] ?? 24);

        $cached = $this->readJsonCache($cacheFile, (int) round($ttlHours * 3600));
        if ($cached !== null) {
            return $cached;
        }

        // Роут отдаёт плоский JSON-массив {name,slug}[], а не {docs:[...]}.
        $values = $this->get('/v1/movie/possible-values-by-field', ['field' => $field]);
        $this->writeJsonCache($cacheFile, $values);

        return $values;
    }

    // ---- Кэш 1 час для редактора/пакета (§8.3 contract) ---------------------------
    // Каталог публичный и стабилен в пределах часа — подсказки, навигатор сезонов и карточку
    // серии для пакетного импорта кэшируем файлово (TTL из конфига), чтобы повторный заход шёл
    // мгновенно и БЕЗ расхода лимита. Крон-обновление (Updater) эти методы НЕ использует —
    // ему нужна свежесть, он зовёт movie()/seasons() напрямую.

    /** Поиск с кэшем (живые подсказки редактора): TTL search_cache_seconds. */
    public function searchCached(string $query): array
    {
        $ttl = (int) ($this->config['search_cache_seconds'] ?? 3600);
        $file = __DIR__ . '/../data/cache_search_' . sha1(mb_strtolower(trim($query))) . '.json';

        if ($ttl > 0) {
            $cached = $this->readJsonCache($file, $ttl);
            if ($cached !== null) {
                return $cached;
            }
        }

        $docs = $this->search($query);
        if ($ttl > 0) {
            $this->pruneCache('cache_search_', $ttl);
            $this->writeJsonCache($file, $docs);
        }

        return $docs;
    }

    /** Сезоны/эпизоды с кэшем (навигатор редактора + пакетный импорт): TTL seasons_cache_seconds. */
    public function seasonsCached(int $movieId): array
    {
        $ttl = (int) ($this->config['seasons_cache_seconds'] ?? 3600);
        $file = __DIR__ . '/../data/cache_seasons_' . (int) $movieId . '.json';

        if ($ttl > 0) {
            $cached = $this->readJsonCache($file, $ttl);
            if ($cached !== null) {
                return $cached;
            }
        }

        $docs = $this->seasons($movieId);
        if ($ttl > 0) {
            $this->pruneCache('cache_seasons_', $ttl);
            $this->writeJsonCache($file, $docs);
        }

        return $docs;
    }

    /** Карточка фильма/серии с кэшем (редактор + пакетный импорт): TTL movie_cache_seconds. */
    public function movieCached(int $kpId): array
    {
        $ttl = (int) ($this->config['movie_cache_seconds'] ?? 3600);
        $file = __DIR__ . '/../data/cache_movie_' . (int) $kpId . '.json';

        if ($ttl > 0) {
            $cached = $this->readJsonCache($file, $ttl);
            if ($cached !== null) {
                return $cached;
            }
        }

        $movie = $this->movie($kpId);
        if ($ttl > 0) {
            $this->pruneCache('cache_movie_', $ttl);
            $this->writeJsonCache($file, $movie);
        }

        return $movie;
    }

    /**
     * Удаляет протухшие файлы кэша указанного namespace (mtime старше ttl), чтобы data/ не рос
     * бесконечно от разных запросов/сериалов. Best-effort, кэш некритичен — ошибки игнорируем.
     */
    private function pruneCache(string $prefix, int $ttl): void
    {
        $now = time();
        foreach (glob(__DIR__ . '/../data/' . $prefix . '*.json') ?: [] as $file) {
            if ($now - (int) @filemtime($file) > $ttl) {
                @unlink($file);
            }
        }
    }

    // ---- HTTP-транспорт -----------------------------------------------------------

    /** Собирает URL, проверяет предпосылки, выполняет запрос с ретраями, декодирует ответ. */
    private function get(string $path, array $query = []): array
    {
        $this->assertReady();
        $url = $this->buildUrl($path, $query);
        $response = $this->executeWithRetries($url);

        return $this->decode($response);
    }

    /** Пустой ключ и отсутствие cURL — честные ошибки до похода в сеть, не тихая деградация. */
    private function assertReady(): void
    {
        if (empty($this->config['api_key'])) {
            throw new ApiAuthException('API-ключ не задан в настройках модуля', 0);
        }
        if (!function_exists('curl_init')) {
            throw new ApiTransportException('Расширение PHP cURL недоступно — обращение к API невозможно', 0);
        }
    }

    private function buildUrl(string $path, array $query): string
    {
        $base = rtrim((string) ($this->config['api_base_url'] ?? ''), '/');
        $url = $base . $path;
        $qs = $this->buildQueryString($query);

        return $qs === '' ? $url : $url . '?' . $qs;
    }

    /**
     * Ручная сборка query-строки вместо http_build_query: для повторяющегося параметра
     * (id=1&id=2…) нужен именно этот формат, без индексов в квадратных скобках.
     */
    private function buildQueryString(array $params): string
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $item);
                }
                continue;
            }
            $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
        }

        return implode('&', $pairs);
    }

    /** Цикл ретраев: 1 повтор на сеть/5xx, до 2 повторов на 429 по Retry-After. 403/401 не ретраятся. */
    private function executeWithRetries(string $url): array
    {
        $networkRetriesLeft = 1;
        $rateLimitRetriesLeft = 2;

        $response = $this->performRequest($url);

        while (true) {
            $isNetworkOrServerError = $response['error'] !== null || $response['status'] >= 500;
            if ($isNetworkOrServerError && $networkRetriesLeft > 0) {
                $networkRetriesLeft--;
                $response = $this->performRequest($url);
                continue;
            }

            if ($response['status'] === 429 && $rateLimitRetriesLeft > 0) {
                $rateLimitRetriesLeft--;
                sleep($this->retryAfterSeconds($response['headers']));
                $response = $this->performRequest($url);
                continue;
            }

            break;
        }

        return $response;
    }

    /** Один HTTP-запрос. Возвращает status=0 + error≠null при сетевой ошибке (не бросает сама). */
    private function performRequest(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_CONNECTTIMEOUT => (int) ($this->config['http_connect_timeout'] ?? 10),
            CURLOPT_TIMEOUT => (int) ($this->config['http_total_timeout'] ?? 30),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'X-API-KEY: ' . $this->config['api_key'],
                'User-Agent: poiskkino-dle/' . POISKKINO_DLE_VERSION,
                'Accept: application/json',
            ],
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);

        if ($raw === false || $errno !== 0) {
            curl_close($ch);

            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => $error !== '' ? $error : ('cURL error #' . $errno)];
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        return [
            'status' => $status,
            'headers' => $this->parseHeaders(substr($raw, 0, $headerSize)),
            'body' => substr($raw, $headerSize),
            'error' => null,
        ];
    }

    private function parseHeaders(string $raw): array
    {
        $headers = [];
        foreach (preg_split('/\r\n|\n|\r/', trim($raw)) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }

        return $headers;
    }

    private function retryAfterSeconds(array $headers): int
    {
        // Потолок из конфига: Retry-After приходит из ВНЕШНЕГО ответа API и уходит в sleep(),
        // синхронно блокируя PHP-воркер. Без верхней границы аномальное значение (баг апстрима,
        // кривой прокси перед API) заморозило бы воркер надолго — вплоть до исчерпания пула на
        // живом сайте. Время из недоверенного источника не должно управлять длительностью блокировки.
        $cap = max(1, (int) ($this->config['http_max_retry_after'] ?? 30));

        $value = $headers['retry-after'] ?? null;
        if ($value === null || trim($value) === '') {
            return 1;
        }
        if (ctype_digit(trim($value))) {
            return min($cap, max(1, (int) $value));
        }
        $ts = strtotime($value);

        return $ts !== false ? min($cap, max(1, $ts - time())) : 1;
    }

    // ---- Декодирование ответа / типизированные ошибки -----------------------------

    private function decode(array $response): array
    {
        if ($response['error'] !== null) {
            throw new ApiTransportException('Сетевая ошибка при обращении к API ПоискКино: ' . $response['error'], 0);
        }

        $status = $response['status'];

        if ($status === 401) {
            throw new ApiAuthException($this->errorMessage($response, 'Ключ недействителен или отозван'), 401);
        }
        if ($status === 403) {
            throw new ApiLimitException(
                $this->errorMessage($response, 'Дневной лимит запросов исчерпан'),
                403,
                $this->extractResetAt($response)
            );
        }
        if ($status === 404) {
            throw new ApiException($this->errorMessage($response, 'Не найдено'), 404);
        }
        if ($status < 200 || $status >= 300) {
            throw new ApiTransportException($this->errorMessage($response, 'Ответ API ПоискКино со статусом ' . $status), $status);
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new ApiTransportException('Некорректный JSON в ответе API ПоискКино', $status);
        }

        return $decoded;
    }

    /** Достаёт docs[] из ответа список-эндпоинтов; если API вернул плоский массив — отдаёт как есть. */
    private function extractDocs(array $data): array
    {
        if (isset($data['docs']) && is_array($data['docs'])) {
            return $data['docs'];
        }

        return $data;
    }

    private function errorMessage(array $response, string $fallback): string
    {
        $decoded = json_decode($response['body'], true);
        if (is_array($decoded) && !empty($decoded['message']) && is_string($decoded['message'])) {
            return $decoded['message'];
        }

        return $fallback;
    }

    /** resetAt для 403: сперва тело ответа, затем заголовки — что найдётся первым. */
    private function extractResetAt(array $response): ?string
    {
        $decoded = json_decode($response['body'], true);
        if (is_array($decoded) && !empty($decoded['resetAt']) && is_string($decoded['resetAt'])) {
            return $decoded['resetAt'];
        }

        foreach (['x-ratelimit-reset', 'retry-after'] as $header) {
            if (!empty($response['headers'][$header])) {
                $normalized = $this->normalizeResetHeader($response['headers'][$header]);
                if ($normalized !== null) {
                    return $normalized;
                }
            }
        }

        return null;
    }

    private function normalizeResetHeader(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return gmdate('c', time() + (int) $value);
        }
        $ts = strtotime($value);

        return $ts !== false ? gmdate('c', $ts) : null;
    }

    // ---- Локальный файловый кэш (справочники possibleValues + статус ключа) --------

    private function possibleValuesCacheFile(string $field): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_.]/', '_', $field);

        return __DIR__ . '/../data/possible_values_' . $safe . '.json';
    }

    /** Файл кэша статуса ключа, привязанный к самому ключу: смена ключа = автоинвалидация. */
    private function tokenStatusCacheFile(): string
    {
        return __DIR__ . '/../data/token_status_' . sha1((string) ($this->config['api_key'] ?? '')) . '.json';
    }

    private function readJsonCache(string $file, int $ttlSeconds): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        if (time() - (int) filemtime($file) > $ttlSeconds) {
            return null;
        }

        $raw = file_get_contents($file);
        $decoded = $raw !== false ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** Атомарная запись (tmp+rename); кэш — не критичный путь, ошибка записи не фатальна. */
    private function writeJsonCache(string $file, array $data): void
    {
        $tmp = $file . '.' . uniqid('', true) . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) === false) {
            return;
        }
        rename($tmp, $file);
    }
}
