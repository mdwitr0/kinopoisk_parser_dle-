<?php
// Рендер ДИНАМИЧЕСКОЙ навигации сериала на show.full (§8.2/§8.5): по дереву связок из таблицы
// _poiskkino_news (LinkTable::allByKpId) на лету строит блок «сезоны/серии/пагинация». Хранимых
// полей-списков ссылок нет — навигация всегда актуальна. Вызывается только из inc/view.php через
// тег {poiskkino-nav}. URL = {http_home_url}index.php?newsid=<id> (работает при любой ЧПУ).

namespace Poiskkino\Dle;

final class Nav
{
    /**
     * Абсолютный URL поста для навигации. Пустой http_home_url (в DLE задан всегда) → относительная
     * ссылка от корня.
     */
    public static function url(int $newsId, string $homeUrl): string
    {
        $homeUrl = \trim($homeUrl);
        if ($homeUrl === '') {
            return 'index.php?newsid=' . $newsId;
        }

        return \rtrim($homeUrl, '/') . '/index.php?newsid=' . $newsId;
    }

    /**
     * Собирает HTML-блок навигации сериала для поста из ДЕРЕВА связок (LinkTable::allByKpId) и связки
     * текущего поста ($current: kp_id/season_num/episode_num). Хранимых полей-списков нет — всё строится
     * на лету по индексам. Возвращает пустую строку для одиночного фильма (нет сезонов/серий).
     *
     * Блок: селектор сезонов (на всех уровнях) + селектор серий текущего сезона (на сезоне/эпизоде) +
     * пагинация «пред/след серия» (сквозь границы сезонов) + ссылки «к сезону/к сериалу». Текущий
     * пост подсвечен классом `pk-cur`. Только классы, без inline-стилей — вёрстку задаёт вебмастер.
     * Заголовки постов экранируем (htmlspecialchars) — идут в title=; DLE ещё раз это не парсит.
     *
     * Строки $tree несут ещё и `xfields` (сырая колонка допполей поста, Xfields::parseData) — базовый
     * рендер их не использует, они для карточек серий в кастомной вёрстке навигации. Контракт строки
     * описан в GUIDE «Данные навигации».
     */
    public static function render(array $current, array $tree, string $homeUrl): string
    {
        if (empty($tree)) {
            return '';
        }

        $curNews = (int) ($current['news_id'] ?? 0);
        $curSeason = isset($current['season_num']) && $current['season_num'] !== null ? (int) $current['season_num'] : null;
        $curEpisode = isset($current['episode_num']) && $current['episode_num'] !== null ? (int) $current['episode_num'] : null;

        // Разбираем дерево на уровни. $flatEpisodes — плоский список в порядке дерева (сезон↑, серия↑)
        // для пагинации «пред/след серия» сквозь границы сезонов.
        $seriesNews = 0;
        $seasonPosts = [];       // season_num => ['n'=>news_id, 't'=>title]
        $episodesBySeason = [];  // season_num => [ ['n'=>news_id, 'e'=>episode_num, 't'=>title], ... ]
        $flatEpisodes = [];
        foreach ($tree as $row) {
            $n = (int) ($row['news_id'] ?? 0);
            $s = isset($row['season_num']) && $row['season_num'] !== null ? (int) $row['season_num'] : null;
            $e = isset($row['episode_num']) && $row['episode_num'] !== null ? (int) $row['episode_num'] : null;
            $t = (string) ($row['title'] ?? '');
            if ($s === null && $e === null) {
                $seriesNews = $n;
            } elseif ($s !== null && $e === null) {
                $seasonPosts[$s] = ['n' => $n, 't' => $t];
            } elseif ($s !== null && $e !== null) {
                $episodesBySeason[$s][] = ['n' => $n, 'e' => $e, 't' => $t];
                $flatEpisodes[] = ['n' => $n, 's' => $s, 'e' => $e];
            }
        }

        // Одиночный фильм (ни сезонов, ни серий) — навигация не нужна.
        if (empty($seasonPosts) && empty($episodesBySeason)) {
            return '';
        }

        $h = static function (string $v): string {
            return \htmlspecialchars($v, \ENT_QUOTES, 'UTF-8');
        };

        $out = ['<div class="pk-nav">'];

        // 1) Селектор сезонов — на всех уровнях.
        if (!empty($seasonPosts)) {
            \ksort($seasonPosts);
            $out[] = '<div class="pk-nav-seasons"><span class="pk-nav-label">Сезоны:</span>';
            foreach ($seasonPosts as $s => $sp) {
                $cls = ($curSeason === (int) $s) ? 'pk-nav-item pk-cur' : 'pk-nav-item';
                $title = $sp['t'] !== '' ? ' title="' . $h($sp['t']) . '"' : '';
                $out[] = '<a class="' . $cls . '" href="' . $h(self::url((int) $sp['n'], $homeUrl)) . '"' . $title . '>' . (int) $s . '</a>';
            }
            $out[] = '</div>';
        }

        // 2) Селектор серий текущего сезона — когда открыт сезон или эпизод.
        if ($curSeason !== null && !empty($episodesBySeason[$curSeason])) {
            $eps = $episodesBySeason[$curSeason];
            \usort($eps, static function (array $a, array $b): int {
                return $a['e'] <=> $b['e'];
            });
            $out[] = '<div class="pk-nav-episodes"><span class="pk-nav-label">Серии:</span>';
            foreach ($eps as $ep) {
                $cls = ($curEpisode === (int) $ep['e']) ? 'pk-nav-item pk-cur' : 'pk-nav-item';
                $title = $ep['t'] !== '' ? ' title="' . $h($ep['t']) . '"' : '';
                $out[] = '<a class="' . $cls . '" href="' . $h(self::url((int) $ep['n'], $homeUrl)) . '"' . $title . '>' . (int) $ep['e'] . '</a>';
            }
            $out[] = '</div>';
        }

        // 3) Пагинация «пред/след серия» (по плоскому списку, сквозь сезоны) + ссылки вверх.
        $pager = [];
        if ($curEpisode !== null && $curSeason !== null && !empty($flatEpisodes)) {
            $idx = -1;
            foreach ($flatEpisodes as $i => $fe) {
                if ((int) $fe['n'] === $curNews) {
                    $idx = $i;
                    break;
                }
            }
            if ($idx > 0) {
                $out2 = $flatEpisodes[$idx - 1];
                $pager[] = '<a class="pk-nav-prev" href="' . $h(self::url((int) $out2['n'], $homeUrl)) . '">‹ Пред. серия</a>';
            }
            if ($idx !== -1 && $idx < \count($flatEpisodes) - 1) {
                $next = $flatEpisodes[$idx + 1];
                $pager[] = '<a class="pk-nav-next" href="' . $h(self::url((int) $next['n'], $homeUrl)) . '">След. серия ›</a>';
            }
        }
        if ($curEpisode !== null && $curSeason !== null && isset($seasonPosts[$curSeason])) {
            $pager[] = '<a class="pk-nav-up" href="' . $h(self::url((int) $seasonPosts[$curSeason]['n'], $homeUrl)) . '">К сезону ' . (int) $curSeason . '</a>';
        }
        if ($seriesNews > 0 && $seriesNews !== $curNews) {
            $pager[] = '<a class="pk-nav-up pk-nav-series" href="' . $h(self::url($seriesNews, $homeUrl)) . '">К сериалу</a>';
        }
        if (!empty($pager)) {
            $out[] = '<div class="pk-nav-pager">' . \implode(' ', $pager) . '</div>';
        }

        $out[] = '</div>';

        return \implode('', $out);
    }
}
