<?php
// Пересборка связей сериала из ID-полей постов (§8.5). Родство поста (какой сериал/сезон/серия)
// дублируется в сам пост доп-полями id_kp_field/id_season_field/id_episode_field (пишет Mapper при
// импорте И при автозаполнении из редактора). «Синхронизировать связи» сканирует _post по этим полям
// и ПЕРЕСОБИРАЕТ связки _poiskkino_news — на них и строится ДИНАМИЧЕСКАЯ навигация (сезоны/серии/
// пагинация) на show.full, хранимых полей-списков ссылок нет. БЕЗ запросов к API. Идемпотентно. Так
// после ручных правок/переносов не приходится расставлять связи руками.
//
// Инварианты, важные для корректности (проверены адверсариальным ревью 2026-07-28):
//  - Значения ID-полей — текстовые доп-поля, редактируемые владельцем руками. Приводим к числу только
//    через ctype_digit: нечисловой мусор НЕ приводим молча к 0/усечённому id (иначе пост прилип бы к
//    чужой связке или к валидному сезону 0). Непарсящееся значение → аномалия + skip, не тихий дефолт.
//  - Существующую связку чиним ТОЛЬКО в структурных полях (relinkStructure): поля трекинга и completed
//    поста-сериала принадлежат крон-Updater'у — синк их не перезаписывает (иначе гонка/откат
//    TTL-гейта и повторное списание платной квоты).
//  - Скан _post идёт чанками по возрастанию id — весь каталог не грузим в память одним запросом.

namespace Poiskkino\Dle;

class LinkSync
{
    /** @var array */
    private $config;

    /** @var LinkTable */
    private $linkTable;

    /** @var NewsWriter */
    private $writer;

    /** @var Logger */
    private $logger;

    public function __construct(?array $config = null, ?LinkTable $linkTable = null, ?NewsWriter $writer = null)
    {
        $this->config = $config ?? ConfigStore::current();
        $this->linkTable = $linkTable ?? new LinkTable();
        $this->writer = $writer ?? new NewsWriter();
        $this->logger = new Logger('import');
    }

    /**
     * Сканирует посты по ID-полям, группирует по kp_id и пересобирает связки. Навигация из этих связок
     * строится динамически на show.full — тут её НЕ пишем. Возвращает отчёт (['ok'=>bool, ...] со
     * счётчиками и списком аномалий/ошибок). Пустое id_kp_field — честный отказ (['ok'=>false,'error'=>
     * ...]), не тихое «0 связей».
     */
    public function run(): array
    {
        $kpField = trim((string)($this->config['id_kp_field'] ?? ''));
        $seasonField = trim((string)($this->config['id_season_field'] ?? ''));
        $episodeField = trim((string)($this->config['id_episode_field'] ?? ''));

        if ($kpField === '') {
            return [
                'ok' => false,
                'error' => 'ID-поле KP не задано (настройки → «ID-поля связи»). Задайте его и заново заполните/импортируйте посты, затем повторите синхронизацию.',
            ];
        }

        $report = [
            'ok' => true,
            'scanned' => 0,
            'recognized' => 0,
            'skipped' => 0,
            'series' => 0,
            'link_created' => 0,
            'link_updated' => 0,
            'anomalies' => [],
            'errors' => [],
        ];

        // --- Скан чанками + группировка по kp_id. --------------------------------------------
        $groups = [];
        $batch = max(50, (int)($this->config['sync_scan_batch'] ?? 500));
        $lastId = 0;
        while (true) {
            $rows = $this->fetchChunk($kpField, $lastId, $batch);
            if (empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $lastId = (int)$row['id'];
                $report['scanned']++;
                $this->placePost($row, $kpField, $seasonField, $episodeField, $groups, $report);
            }
            if (count($rows) < $batch) {
                break;
            }
        }

        // --- Пересборка связок. -------------------------------------------------------------
        foreach ($groups as $kp => $group) {
            $hasChildren = !empty($group['seasons']) || !empty($group['episodes']);
            if ($hasChildren) {
                $report['series']++;
            }
            ksort($group['seasons']);

            // Пост-сериал/фильм = show (completed сохраняем), сезоны/серии = статичные.
            if ($group['show'] !== null) {
                $this->rebuildLink($report, (int)$group['show']['id'], $kp, null, null, $hasChildren);
            }
            foreach ($group['seasons'] as $seasonNum => $seasonPost) {
                $this->rebuildLink($report, (int)$seasonPost['id'], $kp, (int)$seasonNum, null, false);
            }
            foreach ($group['episodes'] as $seasonNum => $episodes) {
                foreach ($episodes as $episodeNum => $episodePost) {
                    $this->rebuildLink($report, (int)$episodePost['id'], $kp, (int)$seasonNum, (int)$episodeNum, false);
                }
            }

            // Серии есть, а поста-сезона нет — структурная аномалия: в динамической навигации у такого
            // сезона не будет пункта-сезона (серии видны, «К сезону» вести некуда). Не молча.
            foreach ($group['episodes'] as $seasonNum => $episodes) {
                if (!isset($group['seasons'][$seasonNum])) {
                    $report['anomalies'][] = 'серии сезона s' . $seasonNum . ' (kp=' . $kp . ') есть, а поста-сезона нет';
                }
            }
        }

        $this->logger->info('синхронизация связей: пересборка завершена', [
            'scanned' => $report['scanned'], 'series' => $report['series'],
            'link_created' => $report['link_created'], 'link_updated' => $report['link_updated'],
            'skipped' => $report['skipped'],
            'anomalies' => count($report['anomalies']), 'errors' => count($report['errors']),
        ]);

        return $report;
    }

    /**
     * Разбирает один пост и кладёт в группу по kp_id. Уровень — по заполненности ID-полей: сериал/фильм =
     * только kp; сезон = kp+season; серия = kp+season+episode. Значения валидируем через ctype_digit —
     * нечисловой мусор в редактируемом руками поле НЕ приводим молча (аномалия + skip). Посты идут по
     * id ASC, первый в слоте — канонический, повторный = дубль.
     */
    private function placePost(array $post, string $kpField, string $seasonField, string $episodeField, array &$groups, array &$report): void
    {
        $id = (int)$post['id'];
        $data = Xfields::parseData((string)($post['xfields'] ?? ''));

        if (!array_key_exists($kpField, $data)) {
            return; // поля реально нет — не наш пост (LIKE — лишь пре-фильтр)
        }
        $rawKp = trim((string)$data[$kpField]);
        if ($rawKp === '') {
            return; // пустое значение — считаем, что поле не заполнено, пост не наш
        }
        if (!ctype_digit($rawKp)) {
            $report['skipped']++;
            $report['anomalies'][] = 'пост news_id ' . $id . ': нечисловой KP ID «' . $this->clip($rawKp) . '» — пропущен';
            return;
        }
        $kp = (int)$rawKp;
        if ($kp <= 0) {
            $report['skipped']++;
            return;
        }

        $season = $this->parseLevel($data, $seasonField, $id, 'сезона', $report);
        if ($season === false) {
            return; // нечисловой номер сезона — пост уже отбракован (аномалия записана)
        }
        $episode = $this->parseLevel($data, $episodeField, $id, 'серии', $report);
        if ($episode === false) {
            return;
        }

        // Серия без сезона — невозможный уровень (эпизод-пост всегда несёт и сезон). Не молча.
        if ($season === null && $episode !== null) {
            $report['skipped']++;
            $report['anomalies'][] = 'пост news_id ' . $id . ': серия ' . $episode . ' без номера сезона — пропущен';
            return;
        }

        $report['recognized']++;

        if (!isset($groups[$kp])) {
            $groups[$kp] = ['show' => null, 'seasons' => [], 'episodes' => []];
        }

        if ($season === null) {
            // Пост-сериал/фильм.
            if ($groups[$kp]['show'] === null) {
                $groups[$kp]['show'] = ['id' => $id];
            } else {
                $report['anomalies'][] = 'дубль поста-сериала kp=' . $kp . ' (news_id ' . $id . ')';
            }
        } elseif ($episode === null) {
            // Пост-сезон.
            if (!isset($groups[$kp]['seasons'][$season])) {
                $groups[$kp]['seasons'][$season] = ['id' => $id];
            } else {
                $report['anomalies'][] = 'дубль поста-сезона kp=' . $kp . ' s' . $season . ' (news_id ' . $id . ')';
            }
        } else {
            if (!isset($groups[$kp]['episodes'][$season][$episode])) {
                $groups[$kp]['episodes'][$season][$episode] = ['id' => $id];
            } else {
                $report['anomalies'][] = 'дубль поста-серии kp=' . $kp . ' s' . $season . 'e' . $episode . ' (news_id ' . $id . ')';
            }
        }
    }

    /**
     * Значение уровневого ID-поля (сезон/серия): null — поле пусто/не задано (уровень не применяется);
     * int — валидное число (в т.ч. 0 — спецвыпуски, поэтому нельзя проверять «непусто» вместо числа);
     * false — поле непусто, но НЕ число: пост отбраковываем, пишем аномалию (не приводим молча к 0).
     *
     * @return int|null|false
     */
    private function parseLevel(array $data, string $field, int $newsId, string $label, array &$report)
    {
        if ($field === '' || !array_key_exists($field, $data)) {
            return null;
        }
        $raw = trim((string)$data[$field]);
        if ($raw === '') {
            return null;
        }
        if (!ctype_digit($raw)) {
            $report['skipped']++;
            $report['anomalies'][] = 'пост news_id ' . $newsId . ': нечисловой номер ' . $label . ' «' . $this->clip($raw) . '» — пропущен';
            return false;
        }

        return (int)$raw;
    }

    /**
     * Чинит СТРУКТУРУ связки _poiskkino_news поста (kp_id/season_num/episode_num/is_series + completed
     * по уровню). Существующую строку правим relinkStructure — поля трекинга и completed поста-сериала
     * НЕ трогаем (владелец — Updater; иначе гонка и повторное списание квоты). Новую вставляем с
     * дефолтами уровня. is_series поста-сериала = есть дети ИЛИ уже был сериалом (не понижаем при
     * временно удалённых детях). Пост-сериал/фильм: completed сохраняем/по умолчанию 0 (обновляется кроном);
     * сезон/серия: completed=1 (статичны).
     */
    private function rebuildLink(array &$report, int $newsId, int $kp, ?int $season, ?int $episode, bool $isSeriesHint): void
    {
        try {
            $existing = $this->linkTable->byNewsId($newsId);
            if ($existing) {
                $isSeries = $season === null
                    ? ($isSeriesHint || !empty($existing['is_series']))
                    : false;
                // Пост-сериал: completed — динамический флаг Updater'а, сохраняем (null = не трогать).
                // Сезон/серия: статичный уровень, чиним в 1.
                $completed = $season === null ? null : true;
                $this->linkTable->relinkStructure($newsId, $kp, $isSeries, $season, $episode, $completed);
                $report['link_updated']++;
            } else {
                $isSeries = $season === null ? $isSeriesHint : false;
                $this->linkTable->upsert($newsId, $kp, [
                    'is_series' => $isSeries,
                    'season_num' => $season,
                    'episode_num' => $episode,
                    'status' => '',
                    'seasons_json' => null,
                    'completed' => $season !== null, // сериал/фильм 0 (обновляется кроном), сезон/серия 1
                    'last_check_at' => 0,
                    'fail_count' => 0,
                ]);
                $report['link_created']++;
            }
        } catch (\Throwable $e) {
            $report['errors'][] = 'связка news_id ' . $newsId . ': ' . $e->getMessage();
        }
    }

    /** Обрезка значения для сообщения об аномалии (не тащим огромную строку в отчёт/лог). */
    private function clip(string $value): string
    {
        $value = preg_replace('/\s+/u', ' ', $value);

        return mb_strlen($value) > 40 ? mb_substr($value, 0, 40) . '…' : $value;
    }

    /**
     * Чанк постов с ID-полем KP в колонке xfields, id > $afterId, по возрастанию id, не больше $limit.
     * LIKE по имени поля — лишь ПРЕ-ФИЛЬТР ('_' в имени работает как одиночный wildcard, но совпадает и
     * с реальным '_', поэтому валидных постов не теряет; лишние кандидаты отсеивает точная проверка
     * parseData). Чанкинг по PRIMARY KEY (id) держит каждый запрос ограниченным — весь каталог не
     * грузится в память разом (защита от OOM/таймаута одного запроса на больших _post).
     */
    private function fetchChunk(string $kpField, int $afterId, int $limit): array
    {
        global $db;

        $like = "'%" . $db->safesql($kpField) . "|%'";
        $rows = $db->super_query(
            'SELECT id, xfields FROM ' . PREFIX . '_post'
            . ' WHERE id > ' . (int)$afterId . ' AND xfields LIKE ' . $like
            . ' ORDER BY id ASC LIMIT ' . (int)$limit,
            true
        );

        return is_array($rows) ? $rows : [];
    }
}
