<?php
// Нормализованные данные навигации сериала (план 2026-08-03 §4.1). Из дерева связок
// (LinkTable::allByKpId) собирает готовую структуру для шаблона: сезоны со счётчиками, серии
// сезона в фокусе, соседние серии, ссылки, признак «текущий». Всё, что зависит от устройства
// модуля — имена доп-полей сайта (field_map), формат колонки xfields, правило выбора кадра —
// разрешается ЗДЕСЬ. Наружу уходят только готовые значения; шаблон про xfields не знает.
//
// Разбор доп-полей поста остаётся в строке под ключом 'fields' (имя_поля => значение) — это
// источник для свободных плейсхолдеров {xf:имя} в шаблоне (решение владельца §9.1: список полей
// не курируем, вебмастер берёт любое своё поле без релиза модуля).

namespace Poiskkino\Dle;

final class NavData
{
    /**
     * Строит структуру навигации. $current — связка ТЕКУЩЕГО поста (news_id/kp_id/season_num/
     * episode_num), $tree — дерево сериала из LinkTable::allByKpId, $config — конфиг модуля
     * (field_map, episode_still_subdir), $homeUrl — {http_home_url} DLE.
     *
     * Возвращает пустой массив для одиночного фильма (в дереве нет ни сезонов, ни серий) —
     * навигация в этом случае не выводится вообще.
     */
    public static function build(array $current, array $tree, array $config, string $homeUrl): array
    {
        $kpId = (int)($current['kp_id'] ?? 0);
        $curNews = (int)($current['news_id'] ?? 0);
        $curSeason = isset($current['season_num']) && $current['season_num'] !== null ? (int)$current['season_num'] : null;
        $curEpisode = isset($current['episode_num']) && $current['episode_num'] !== null ? (int)$current['episode_num'] : null;

        $fieldMap = isset($config['field_map']) && is_array($config['field_map']) ? $config['field_map'] : [];
        $stillSubdir = trim((string)($config['episode_still_subdir'] ?? ''), '/');

        $seriesPost = null;
        $seasonPosts = [];       // season_num => строка поста-сезона
        $episodesBySeason = [];  // season_num => [строки серий]

        foreach ($tree as $row) {
            $newsId = (int)($row['news_id'] ?? 0);
            if ($newsId <= 0) {
                continue;
            }

            $season = isset($row['season_num']) && $row['season_num'] !== null ? (int)$row['season_num'] : null;
            $episode = isset($row['episode_num']) && $row['episode_num'] !== null ? (int)$row['episode_num'] : null;
            $postTitle = (string)($row['title'] ?? '');
            $fields = Xfields::parseData((string)($row['xfields'] ?? ''));

            if ($season === null && $episode === null) {
                $seriesPost = [
                    'news_id' => $newsId,
                    'title' => $postTitle,
                    'url' => Nav::url($newsId, $homeUrl),
                    'is_current' => $newsId === $curNews,
                    'fields' => $fields,
                ];
            } elseif ($episode === null) {
                $seasonPosts[$season] = [
                    'news_id' => $newsId,
                    'title' => $postTitle,
                    'fields' => $fields,
                ];
            } else {
                $episodesBySeason[$season][] = self::episodeRow(
                    $newsId,
                    $season,
                    $episode,
                    $postTitle,
                    $fields,
                    $kpId,
                    $fieldMap,
                    $stillSubdir,
                    $homeUrl,
                    $curNews
                );
            }
        }

        if (empty($seasonPosts) && empty($episodesBySeason)) {
            return [];
        }

        // Сезон существует, если есть его пост ИЛИ хотя бы одна его серия: сериал, у которого
        // импортированы серии, но не заведены посты-сезоны, тоже должен показывать сезоны.
        $seasonNums = array_unique(array_merge(array_keys($seasonPosts), array_keys($episodesBySeason)));
        sort($seasonNums);

        $seasons = [];
        $flatEpisodes = [];
        $episodesTotal = 0;
        foreach ($seasonNums as $num) {
            if (isset($episodesBySeason[$num])) {
                usort($episodesBySeason[$num], static function (array $a, array $b) {
                    return $a['episode_num'] <=> $b['episode_num'];
                });
                foreach ($episodesBySeason[$num] as $ep) {
                    $flatEpisodes[] = $ep;
                }
                $episodesTotal += count($episodesBySeason[$num]);
            }

            $post = isset($seasonPosts[$num]) ? $seasonPosts[$num] : null;
            $seasons[] = [
                'season_num' => $num,
                'news_id' => $post !== null ? $post['news_id'] : 0,
                'title' => $post !== null ? $post['title'] : '',
                'url' => $post !== null ? Nav::url($post['news_id'], $homeUrl) : '',
                'is_current' => $curSeason !== null && $curSeason === $num,
                'episodes_count' => isset($episodesBySeason[$num]) ? count($episodesBySeason[$num]) : 0,
                'fields' => $post !== null ? $post['fields'] : [],
            ];
        }

        $focusSeason = self::focusSeason($curSeason, $seasons, $episodesBySeason);
        $focusEpisodes = ($focusSeason !== null && isset($episodesBySeason[$focusSeason]))
            ? $episodesBySeason[$focusSeason]
            : [];

        [$prev, $next] = self::neighbours($flatEpisodes, $curNews, $curEpisode);

        $currentSeasonPost = null;
        foreach ($seasons as $season) {
            if ($curSeason !== null && $season['season_num'] === $curSeason && $season['news_id'] > 0) {
                $currentSeasonPost = $season;
                break;
            }
        }

        return [
            'kp_id' => $kpId,
            'level' => $curEpisode !== null ? 'episode' : ($curSeason !== null ? 'season' : 'series'),
            'counts' => ['seasons' => count($seasons), 'episodes' => $episodesTotal],
            'series' => $seriesPost,
            'seasons' => $seasons,
            'focus_season' => $focusSeason,
            'episodes' => $focusEpisodes,
            'current' => [
                'news_id' => $curNews,
                'season_num' => $curSeason,
                'episode_num' => $curEpisode,
            ],
            'current_season_post' => $currentSeasonPost,
            'prev' => $prev,
            'next' => $next,
        ];
    }

    /**
     * Строка серии. `title` — название эпизода из доп-поля (episode.name); поле не замаплено или
     * пусто → заголовок поста, чтобы карточка не осталась без подписи (оба значения доступны
     * шаблону отдельно: {title} и {post_title}).
     */
    private static function episodeRow(
        int $newsId,
        int $season,
        int $episode,
        string $postTitle,
        array $fields,
        int $kpId,
        array $fieldMap,
        string $stillSubdir,
        string $homeUrl,
        int $curNews
    ): array {
        $name = self::mapped($fields, $fieldMap, 'episode.name');
        $stillLocal = self::localStill($fields, $fieldMap, $kpId, $season, $episode, $stillSubdir);
        $stillRemote = self::mapped($fields, $fieldMap, 'episode.still');

        return [
            'news_id' => $newsId,
            'season_num' => $season,
            'episode_num' => $episode,
            'title' => $name !== '' ? $name : $postTitle,
            'post_title' => $postTitle,
            'episode_still' => $stillLocal !== '' ? $stillLocal : $stillRemote,
            'still_local' => $stillLocal,
            'still_remote' => $stillRemote,
            'air_date' => self::mapped($fields, $fieldMap, 'episode.airDate'),
            'url' => Nav::url($newsId, $homeUrl),
            'is_current' => $newsId === $curNews,
            'fields' => $fields,
        ];
    }

    /**
     * Локальная копия кадра (план §4.4). В поле постера у поста-эпизода лежит либо скачанный кадр
     * (PosterStore::downloadStill, имя файла `<kp_id>_s<сезон>e<серия>`), либо — когда кадра не
     * было или скачивание выключено — постер СЕРИАЛА, одинаковый на всех сериях. Отличить можно
     * только по имени файла, поэтому значение принимается лишь при точном совпадении со slug'ом.
     * Иначе '' — и вызывающий уйдёт на ссылку episode.still. Никакой подмены кадра постером.
     */
    private static function localStill(array $fields, array $fieldMap, int $kpId, int $season, int $episode, string $stillSubdir): string
    {
        $value = self::mapped($fields, $fieldMap, 'poster.url');
        if ($value === '' || $stillSubdir === '') {
            return '';
        }

        $path = parse_url($value, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = $value;
        }

        $base = basename($path);
        $dot = strrpos($base, '.');
        $name = $dot === false ? $base : substr($base, 0, $dot);

        return $name === $kpId . '_s' . $season . 'e' . $episode ? $value : '';
    }

    /** Значение доп-поля сайта, замапленного на ключ API ($fieldMap['episode.still'] и т.п.). */
    private static function mapped(array $fields, array $fieldMap, string $apiKey): string
    {
        $name = trim((string)($fieldMap[$apiKey] ?? ''));
        if ($name === '') {
            return '';
        }

        return trim((string)($fields[$name] ?? ''));
    }

    /**
     * Сезон, серии которого уходят в шаблон: текущий, а на посте-сериале — первый, у которого
     * серии вообще есть (иначе первый по номеру). Шаблон сам решает, показывать ли этот блок на
     * корне сериала — данные есть всегда.
     */
    private static function focusSeason(?int $curSeason, array $seasons, array $episodesBySeason): ?int
    {
        if ($curSeason !== null) {
            return $curSeason;
        }
        foreach ($seasons as $season) {
            if (!empty($episodesBySeason[$season['season_num']])) {
                return $season['season_num'];
            }
        }

        return isset($seasons[0]) ? $seasons[0]['season_num'] : null;
    }

    /**
     * Соседние серии по плоскому списку (сезон↑, серия↑) — пагинация перешагивает границу сезона:
     * последняя серия сезона ведёт на первую серию следующего. Только для поста-серии.
     */
    private static function neighbours(array $flatEpisodes, int $curNews, ?int $curEpisode): array
    {
        if ($curEpisode === null || empty($flatEpisodes)) {
            return [null, null];
        }

        $idx = -1;
        foreach ($flatEpisodes as $i => $ep) {
            if ($ep['news_id'] === $curNews) {
                $idx = $i;
                break;
            }
        }
        if ($idx === -1) {
            return [null, null];
        }

        return [
            $idx > 0 ? $flatEpisodes[$idx - 1] : null,
            $idx < count($flatEpisodes) - 1 ? $flatEpisodes[$idx + 1] : null,
        ];
    }
}
