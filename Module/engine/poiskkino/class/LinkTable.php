<?php
// Доступ к таблице {prefix}_poiskkino_news — связка постов с Kinopoisk ID и состояние
// обновлений (last_check_at/completed/fail_count/снапшот сезонов). Все запросы через
// $db DLE с safesql/prepared-подходом; состояние в БД, не в файлах — переживает чистку кеша.

namespace Poiskkino\Dle;

class LinkTable
{
    /** Связка по news_id (null — поста нет в таблице). */
    public function byNewsId(int $newsId): ?array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_poiskkino_news WHERE news_id = ' . (int)$newsId . ' LIMIT 1');

        return $row ?: null;
    }

    /** Связка по kp_id — дедуп при импорте (первая по id, если дублей быть не должно). */
    public function byKpId(int $kpId): ?array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_poiskkino_news WHERE kp_id = ' . (int)$kpId . ' ORDER BY id ASC LIMIT 1');

        return $row ?: null;
    }

    /**
     * Создать/обновить связку после заполнения или импорта (INSERT .. ON DUPLICATE KEY UPDATE
     * по UNIQUE news_id). created_at пишется только при вставке, updated_at — всегда time().
     */
    public function upsert(int $newsId, int $kpId, array $state): void
    {
        global $db;

        $now = time();
        $isSeries = !empty($state['is_series']) ? 1 : 0;
        $status = "'" . $db->safesql((string)($state['status'] ?? '')) . "'";
        $seasonsJson = array_key_exists('seasons_json', $state) && $state['seasons_json'] !== null
            ? "'" . $db->safesql((string)$state['seasons_json']) . "'"
            : 'NULL';
        $completed = !empty($state['completed']) ? 1 : 0;
        $lastCheckAt = (int)($state['last_check_at'] ?? 0);
        $failCount = (int)($state['fail_count'] ?? 0);

        $sql = 'INSERT INTO ' . PREFIX . '_poiskkino_news
            (news_id, kp_id, is_series, status, seasons_json, completed, last_check_at, fail_count, created_at, updated_at)
            VALUES (' . (int)$newsId . ', ' . (int)$kpId . ', ' . $isSeries . ', ' . $status . ', ' . $seasonsJson . ', '
            . $completed . ', ' . $lastCheckAt . ', ' . $failCount . ', ' . $now . ', ' . $now . ')
            ON DUPLICATE KEY UPDATE
                kp_id = VALUES(kp_id),
                is_series = VALUES(is_series),
                status = VALUES(status),
                seasons_json = VALUES(seasons_json),
                completed = VALUES(completed),
                last_check_at = VALUES(last_check_at),
                fail_count = VALUES(fail_count),
                updated_at = VALUES(updated_at)';

        $db->query($sql);
    }

    /**
     * Частичное обновление: любые из last_check_at/status/seasons_json/completed/fail_count.
     * updated_at обновляется всегда. Пустой $changes — no-op, без ошибки.
     */
    public function markChecked(int $newsId, array $changes): void
    {
        global $db;

        $sets = [];

        if (array_key_exists('last_check_at', $changes)) {
            $sets[] = 'last_check_at = ' . (int)$changes['last_check_at'];
        }
        if (array_key_exists('status', $changes)) {
            $sets[] = "status = '" . $db->safesql((string)$changes['status']) . "'";
        }
        if (array_key_exists('seasons_json', $changes)) {
            $sets[] = $changes['seasons_json'] === null
                ? 'seasons_json = NULL'
                : "seasons_json = '" . $db->safesql((string)$changes['seasons_json']) . "'";
        }
        if (array_key_exists('completed', $changes)) {
            $sets[] = 'completed = ' . (!empty($changes['completed']) ? 1 : 0);
        }
        if (array_key_exists('fail_count', $changes)) {
            $sets[] = 'fail_count = ' . (int)$changes['fail_count'];
        }

        if (empty($sets)) {
            return;
        }

        $sets[] = 'updated_at = ' . time();

        $db->query('UPDATE ' . PREFIX . '_poiskkino_news SET ' . implode(', ', $sets) . ' WHERE news_id = ' . (int)$newsId);
    }

    /**
     * Атомарный клейм поста под проверку: единым UPDATE и проверяем зрелость по TTL
     * (last_check_at < now - time_check), и сразу пишем last_check_at. Возвращает true только
     * тому процессу, чей UPDATE реально изменил строку (get_affected_rows() === 1). При
     * параллельных просмотрах ОДНОГО news_id через публичный ajax.php (без аутентификации/
     * rate-limit) клейм выигрывает ровно один процесс — остальные видят 0 изменённых строк и
     * в API НЕ идут. Это закрывает TOCTOU-гонку прежнего read-then-write (SELECT last_check_at
     * → отдельный безусловный UPDATE): без атомарности N одновременных запросов читали один и
     * тот же устаревший last_check_at, все проходили гейт и множили запросы к платному API.
     * completed/fail_count в WHERE — та же защита от гонок со сменой этих полей. Порог строгий
     * (<), чтобы точно совпасть с гейтом «созрел iff now-last_check_at > time_check».
     */
    public function claimForCheck(int $newsId, int $now, int $timeCheckSeconds, int $maxFail): bool
    {
        global $db;

        $threshold = (int)$now - (int)$timeCheckSeconds;
        $db->query(
            'UPDATE ' . PREFIX . '_poiskkino_news'
            . ' SET last_check_at = ' . (int)$now . ', updated_at = ' . time()
            . ' WHERE news_id = ' . (int)$newsId
            . ' AND completed = 0'
            . ' AND fail_count < ' . (int)$maxFail
            . ' AND last_check_at < ' . $threshold
        );

        return $db->get_affected_rows() === 1;
    }

    /**
     * Батч самых старых незавершённых для крона (idx_due: completed ASC, last_check_at ASC).
     * Приостановленные связки (fail_count >= max_fail_count) исключаем здесь же, чтобы битые
     * посты не занимали слоты батча и не заслоняли живые — тот же порог, что и в гейте checkNews.
     */
    public function dueBatch(int $limit): array
    {
        global $db;

        $limit = max(0, $limit);
        $maxFail = max(1, (int)(poiskkino_config()['max_fail_count'] ?? 3));
        $rows = $db->super_query(
            'SELECT * FROM ' . PREFIX . '_poiskkino_news WHERE completed = 0 AND fail_count < ' . $maxFail
            . ' ORDER BY completed ASC, last_check_at ASC LIMIT ' . $limit,
            true
        );

        return is_array($rows) ? $rows : [];
    }
}
