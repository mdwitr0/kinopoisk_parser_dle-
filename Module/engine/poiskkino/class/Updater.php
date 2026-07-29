<?php
// Обновление данных поста кроном: гейты по цене ДО похода в API, по порядку — пост в таблице
// связок → не completed → fail_count < max_fail_count (не на паузе) → TTL time_check истёк
// (last_check_at пишется до запроса — защита от наложения крон-прогонов). Сериалы: сравнение
// seasonsInfo (максимум по number/episodesCount) и status со снапшотом; status=completed →
// completed=1 (если update_completed выкл). fail_count: не-лимитные провалы подряд копятся, по
// достижении max_fail_count пост ставится на паузу (см. гейт выше) до ручного сброса (повторный
// импорт); 403 (лимит) и 401 (ключ) fail_count не увеличивают — это не вина поста.

namespace Poiskkino\Dle;

class Updater
{
    /** @var ApiClient */
    private $api;

    /** @var Mapper */
    private $mapper;

    /** @var NewsWriter */
    private $newsWriter;

    /** @var LinkTable */
    private $linkTable;

    /** @var PosterStore */
    private $posterStore;

    /** @var Logger */
    private $logger;

    public function __construct(
        ?ApiClient $api = null,
        ?Mapper $mapper = null,
        ?NewsWriter $newsWriter = null,
        ?LinkTable $linkTable = null,
        ?PosterStore $posterStore = null
    ) {
        $this->api = $api ?? new ApiClient();
        $this->mapper = $mapper ?? new Mapper();
        $this->newsWriter = $newsWriter ?? new NewsWriter();
        $this->linkTable = $linkTable ?? new LinkTable();
        $this->posterStore = $posterStore ?? new PosterStore();
        $this->logger = new Logger('update');
    }

    /** Проверка и обновление одного поста по news_id (вызывается крон-прогоном). */
    public function checkNews(int $newsId): array
    {
        $config = \poiskkino_config();

        // Гейты по цене — все дешёвые (конфиг/таблица связок), до похода в API.
        $link = $this->linkTable->byNewsId($newsId);
        if ($link === null) {
            return ['action' => 'skipped', 'reason' => 'not_linked'];
        }

        if ((int)$link['completed'] !== 0) {
            return ['action' => 'skipped', 'reason' => 'completed'];
        }

        // Пауза после серии сбоев (max_fail_count) — отдельная причина skip от «завершён»,
        // чтобы в логе/отчётах не путать «досмотрено» с «битая связка». Снимается ре-импортом
        // (Import::upsert сбрасывает fail_count в 0), руками через админку — не наш файл.
        $maxFail = max(1, (int)($config['max_fail_count'] ?? 3));
        if ((int)$link['fail_count'] >= $maxFail) {
            $this->logger->info('пост на паузе после серии сбоев, проверка пропущена', [
                'news_id' => $newsId,
                'kp_id' => (int)$link['kp_id'],
                'fail_count' => (int)$link['fail_count'],
            ]);
            return ['action' => 'skipped', 'reason' => 'failed_paused'];
        }

        $now = time();
        $timeCheckSeconds = (int)($config['time_check'] ?? 0) * 3600;

        // Атомарный клейм: и проверка зрелости по TTL, и запись last_check_at — одним UPDATE
        // с affected-rows. Крон дёргается по расписанию хостинга; при слишком частом расписании
        // прогоны могут наложиться. Клейм гарантирует, что созревший пост обновит ровно один
        // прогон — остальные (и ещё не созревшие посты) получают too_soon и в API не идут, не
        // умножая расход платной квоты.
        if (!$this->linkTable->claimForCheck($newsId, $now, $timeCheckSeconds, $maxFail)) {
            return ['action' => 'skipped', 'reason' => 'too_soon'];
        }

        $kpId = (int)$link['kp_id'];

        try {
            $post = $this->fetchPost($newsId);
            if ($post === null) {
                // Связка есть, а поста в _post нет — рассинхрон данных, не тихий no-op.
                throw new \RuntimeException('пост не найден в _post для news_id=' . $newsId);
            }

            $movie = $this->api->movie($kpId);
            $changes = $this->mapper->applyToPost($movie, $post);

            // Контракт Mapper: фолбэк short_story ← обрезка description не замалчиваем.
            if (!empty($changes['short_from_desc'])) {
                $this->logger->info('short_story получен обрезкой description (нет shortDescription у API)', [
                    'news_id' => $newsId,
                    'kp_id' => $kpId,
                ]);
            }

            $isSeries = !empty($changes['is_series']);
            $newStatus = (string)($changes['status'] ?? '');
            $newSeasons = $isSeries ? $this->seasonsSnapshot($changes['seasons'] ?? []) : null;
            $newSeasonsJson = $newSeasons !== null ? json_encode($newSeasons, JSON_UNESCAPED_UNICODE) : null;

            $oldStatus = (string)($link['status'] ?? '');
            $oldSeasonsJson = $link['seasons_json'] ?? null;
            $stateChanged = ($newStatus !== $oldStatus) || ($newSeasonsJson !== $oldSeasonsJson);

            // Постер — в доп-поле постера локальным веб-путём при «сохранять на свой сайт»: берём
            // уже скачанный импортом файл без повторной загрузки; если файла нет (настройку включили
            // позже) — скачиваем один раз. Иначе крон затирал бы локальный постер remote-URL Mapper.
            $posterWebPath = null;
            if (!empty($config['poster_download']) && !empty($changes['poster_url'])) {
                $posterWebPath = $this->posterStore->localWebPath($kpId)
                    ?? $this->posterStore->download($kpId, (string)$changes['poster_url']);
            }
            $this->newsWriter->update($newsId, $changes, $posterWebPath);

            $snapshot = [
                'last_check_at' => $now,
                'status' => $newStatus,
                'seasons_json' => $newSeasonsJson,
                'fail_count' => 0,
            ];
            if ($newStatus === 'completed' && empty($config['update_completed'])) {
                $snapshot['completed'] = 1;
            }
            $this->linkTable->markChecked($newsId, $snapshot);

            $this->logger->info($stateChanged ? 'пост обновлён' : 'изменений не найдено', [
                'news_id' => $newsId,
                'kp_id' => $kpId,
            ]);

            return ['action' => $stateChanged ? 'updated' : 'unchanged', 'reason' => null];
        } catch (ApiLimitException $e) {
            // Суточный лимит — не вина поста и не ошибка: откладываем молча для пользователя,
            // но лог обязателен (§6 контракта).
            $this->logger->info('достигнут суточный лимит API, проверка отложена', [
                'news_id' => $newsId,
                'kp_id' => $kpId,
                'reset_at' => $e->resetAt(),
            ]);
            return ['action' => 'limited', 'reason' => null];
        } catch (ApiAuthException $e) {
            // Ключ не работает — это не про конкретный пост, fail_count не трогаем.
            $this->logger->error('ключ API не работает', [
                'news_id' => $newsId,
                'kp_id' => $kpId,
            ]);
            return ['action' => 'error', 'reason' => 'auth'];
        } catch (\Throwable $e) {
            $failCount = (int)($link['fail_count'] ?? 0) + 1;
            $this->linkTable->markChecked($newsId, ['fail_count' => $failCount]);

            $message = $failCount >= 3
                ? 'пост приостановлен: 3 неудачные проверки подряд'
                : 'проверка поста завершилась ошибкой';
            $this->logger->error($message, [
                'news_id' => $newsId,
                'kp_id' => $kpId,
                'fail_count' => $failCount,
                'error' => $e->getMessage(),
            ]);

            return ['action' => 'error', 'reason' => 'fetch_failed'];
        }
    }

    /** Крон-прогон: cron_batch самых старых по idx_due; при 403 — остановка прогона с логом. */
    public function cronRun(): array
    {
        $config = \poiskkino_config();
        $batchSize = (int)($config['cron_batch'] ?? 0);
        $rows = $this->linkTable->dueBatch($batchSize);

        $processed = 0;
        $updated = 0;
        $errors = 0;
        $limited = false;

        foreach ($rows as $row) {
            $result = $this->checkNews((int)$row['news_id']);
            $processed++;

            if ($result['action'] === 'limited') {
                $limited = true;
                // Лимит исчерпан — не долбим оставшиеся строки батча, ждём сброса.
                $this->logger->warn('прогон крона остановлен: достигнут суточный лимит API', [
                    'processed' => $processed,
                    'batch_size' => count($rows),
                ]);
                break;
            }

            if ($result['action'] === 'updated') {
                $updated++;
            } elseif ($result['action'] === 'error') {
                $errors++;
            }
        }

        return [
            'processed' => $processed,
            'updated' => $updated,
            'limited' => $limited,
            'errors' => $errors,
        ];
    }

    /** Текущая строка _post (для решений слияния в Mapper::applyToPost) или null, если удалена. */
    private function fetchPost(int $newsId): ?array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_post WHERE id = ' . (int)$newsId . ' LIMIT 1');

        return $row ?: null;
    }

    /**
     * Снапшот сезонов для сравнения между проверками: максимальный номер сезона и
     * максимальное число серий (независимо друг от друга) по списку seasonsInfo.
     */
    private function seasonsSnapshot(array $seasons): ?array
    {
        if (empty($seasons)) {
            return null;
        }

        $maxNumber = null;
        $maxEpisodes = null;
        foreach ($seasons as $season) {
            $number = (int)($season['number'] ?? 0);
            $episodes = (int)($season['episodesCount'] ?? 0);
            if ($maxNumber === null || $number > $maxNumber) {
                $maxNumber = $number;
            }
            if ($maxEpisodes === null || $episodes > $maxEpisodes) {
                $maxEpisodes = $episodes;
            }
        }

        return ['number' => $maxNumber, 'episodesCount' => $maxEpisodes];
    }
}
