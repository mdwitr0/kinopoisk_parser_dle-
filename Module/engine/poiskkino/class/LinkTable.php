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

    /**
     * Всё дерево одного сериала (по kp_id) с заголовками постов — источник ДИНАМИЧЕСКОЙ навигации
     * (Nav::render на show.full): один индексированный запрос отдаёт сериал + все сезоны + все серии,
     * навигация строится на лету, хранимых полей-списков нет. INNER JOIN к _post отсекает удалённые
     * посты, `p.approve = 1` — неопубликованные (черновик серии не должен попадать в публичную
     * навигацию; ядро DLE фильтрует свои переходы «пред./след. новость» так же). Порядок —
     * пре-обход дерева: сериал (season_num NULL) → по каждому сезону сначала пост-сезон
     * (episode_num NULL), затем его серии по возрастанию.
     *
     * Контракт строки (документирован в GUIDE «Данные навигации»): news_id, is_series, season_num,
     * episode_num, title, xfields. `p.xfields` — СЫРАЯ колонка допполей поста (формат name|value||…,
     * разбирается через Xfields::parseData): из неё вёрстка навигации берёт кадр эпизода и
     * длительность для карточек серий. Тянем её всем деревом, а не отдельным запросом на карточку:
     * иначе на сериале из N серий получилось бы N+1 запросов. Цена — по одной TEXT-колонке на пост
     * дерева в памяти рендера; на реальных сериалах это десятки-сотни КБ, и это единственный способ
     * отдать карточкам данные ОДНИМ запросом.
     */
    public function allByKpId(int $kpId): array
    {
        global $db;

        $rows = $db->super_query(
            'SELECT n.news_id, n.is_series, n.season_num, n.episode_num, p.title, p.xfields'
            . ' FROM ' . PREFIX . '_poiskkino_news n'
            . ' INNER JOIN ' . PREFIX . '_post p ON p.id = n.news_id'
            . ' WHERE n.kp_id = ' . (int)$kpId
            . ' AND p.approve = 1'
            . ' ORDER BY (n.season_num IS NULL) DESC, n.season_num ASC, (n.episode_num IS NULL) DESC, n.episode_num ASC',
            true
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Связка по kp_id уровня фильма/серии — дедуп при обычном импорте (первая по id). Строки
     * постов-эпизодов (season_num IS NOT NULL) исключаем: у них тот же kp_id (id сериала), но это
     * отдельные посты — их находит только byEpisode(). Иначе импорт сериала одним постом или
     * обновление кроном зацепило бы случайную строку эпизода.
     */
    public function byKpId(int $kpId): ?array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_poiskkino_news WHERE kp_id = ' . (int)$kpId
            . ' AND season_num IS NULL ORDER BY id ASC LIMIT 1');

        return $row ?: null;
    }

    /**
     * Связка поста-эпизода по (kp_id сериала, номер сезона, номер серии) — дедуп пакетного
     * импорта сериала: повторный прогон обновляет тот же пост, а не плодит дубли. Возвращает
     * первую по id (дублей быть не должно; при аномалии берём старейшую).
     */
    public function byEpisode(int $kpId, int $seasonNum, int $episodeNum): ?array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_poiskkino_news'
            . ' WHERE kp_id = ' . (int)$kpId
            . ' AND season_num = ' . (int)$seasonNum
            . ' AND episode_num = ' . (int)$episodeNum
            . ' ORDER BY id ASC LIMIT 1');

        return $row ?: null;
    }

    /**
     * Связка поста-СЕЗОНА по (kp_id сериала, номер сезона) — дедуп пакетного импорта сериала.
     * Пост-сезон = `season_num`=S И `episode_num` IS NULL (эпизод-посты того же сезона имеют
     * episode_num заданным и сюда не попадают; пост-сериал имеет season_num NULL и тоже мимо).
     */
    public function bySeason(int $kpId, int $seasonNum): ?array
    {
        global $db;

        $row = $db->super_query('SELECT * FROM ' . PREFIX . '_poiskkino_news'
            . ' WHERE kp_id = ' . (int)$kpId
            . ' AND season_num = ' . (int)$seasonNum
            . ' AND episode_num IS NULL'
            . ' ORDER BY id ASC LIMIT 1');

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
        // season_num/episode_num — только у постов-эпизодов пакетного импорта. NULL = пост
        // фильма/серии (обычный импорт/заполнение): по нему работают byKpId и обновление кроном.
        $seasonNum = array_key_exists('season_num', $state) && $state['season_num'] !== null
            ? (string)(int)$state['season_num'] : 'NULL';
        $episodeNum = array_key_exists('episode_num', $state) && $state['episode_num'] !== null
            ? (string)(int)$state['episode_num'] : 'NULL';

        $sql = 'INSERT INTO ' . PREFIX . '_poiskkino_news
            (news_id, kp_id, is_series, season_num, episode_num, status, seasons_json, completed, last_check_at, fail_count, created_at, updated_at)
            VALUES (' . (int)$newsId . ', ' . (int)$kpId . ', ' . $isSeries . ', ' . $seasonNum . ', ' . $episodeNum . ', '
            . $status . ', ' . $seasonsJson . ', '
            . $completed . ', ' . $lastCheckAt . ', ' . $failCount . ', ' . $now . ', ' . $now . ')
            ON DUPLICATE KEY UPDATE
                kp_id = VALUES(kp_id),
                is_series = VALUES(is_series),
                season_num = VALUES(season_num),
                episode_num = VALUES(episode_num),
                status = VALUES(status),
                seasons_json = VALUES(seasons_json),
                completed = VALUES(completed),
                last_check_at = VALUES(last_check_at),
                fail_count = VALUES(fail_count),
                updated_at = VALUES(updated_at)';

        $db->query($sql);
    }

    /**
     * Пересборка СТРУКТУРНЫХ полей существующей связки синхронизацией (§8.5): kp_id/is_series/
     * season_num/episode_num (+ completed, только если передан не-null). Поля ТРЕКИНГА
     * (last_check_at/status/seasons_json/fail_count) НЕ трогаем — их владелец крон-Updater
     * (claimForCheck/markChecked). Это устраняет гонку read-modify-write: синк не перезаписывает
     * значения, которые параллельный просмотр поста мог только что обновить (иначе откат last_check_at
     * заново открыл бы TTL-гейт и множил платные запросы). completed для поста-СЕРИАЛА передаётся null
     * (динамический флаг Updater'а «сериал завершён, не проверять» — синк его сохраняет); для
     * поста-сезона/серии — true (статичный уровень, синк вправе починить).
     */
    public function relinkStructure(int $newsId, int $kpId, bool $isSeries, ?int $seasonNum, ?int $episodeNum, ?bool $completed): void
    {
        global $db;

        $sets = [
            'kp_id = ' . (int)$kpId,
            'is_series = ' . ($isSeries ? 1 : 0),
            'season_num = ' . ($seasonNum === null ? 'NULL' : (int)$seasonNum),
            'episode_num = ' . ($episodeNum === null ? 'NULL' : (int)$episodeNum),
        ];
        if ($completed !== null) {
            $sets[] = 'completed = ' . ($completed ? 1 : 0);
        }
        $sets[] = 'updated_at = ' . time();

        $db->query('UPDATE ' . PREFIX . '_poiskkino_news SET ' . implode(', ', $sets) . ' WHERE news_id = ' . (int)$newsId);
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
     * тому процессу, чей UPDATE реально изменил строку (get_affected_rows() === 1). Крон
     * запускается по расписанию хостинга; при слишком частом расписании прогоны могут
     * наложиться. Клейм гарантирует, что созревший пост обновит ровно один прогон — остальные
     * видят 0 изменённых строк и в API НЕ идут, не умножая расход платной квоты (TOCTOU-гонка
     * прежнего read-then-write: без атомарности наложившиеся прогоны читали один устаревший
     * last_check_at и оба шли в API). completed/fail_count в WHERE — та же защита от гонок со
     * сменой этих полей. Порог строгий (<), чтобы совпасть с гейтом «зрелости iff
     * now-last_check_at > time_check».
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
