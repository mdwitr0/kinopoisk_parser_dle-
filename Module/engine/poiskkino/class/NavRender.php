<?php
// Рендер навигации по шаблону вебмастера (план 2026-08-03 §4.2). Разметка живёт в
// templates/<скин>/poiskkino/nav.tpl — файл в скине, куда самообновление модуля не пишет по
// конструкции (SelfUpdater трогает только engine/poiskkino/*), поэтому вёрстка переживает
// обновления. Нет файла в скине — берём дефолт из пакета (engine/poiskkino/tpl/nav.tpl).
//
// Мини-движок намеренно узкий: повторяющиеся блоки [seasons]/[episodes], условные блоки из
// фиксированного набора и подстановка значений. Никаких выражений и вложенности одноимённых
// блоков — расширяемость закрыта свободными {xf:имя_поля}, а не ростом синтаксиса.
//
// Экранируем ВСЕ подставляемые значения (htmlspecialchars): шаблон — файл вебмастера и доверен,
// данные из БД — нет. Неизвестный плейсхолдер основного набора остаётся в выводе как есть, чтобы
// опечатка в шаблоне была видна; {xf:поле} наоборот всегда разрешается (пустое поле — норма).

namespace Poiskkino\Dle;

final class NavRender
{
    /** Кэш прочитанных шаблонов на запрос: путь => содержимое. */
    private static $cache = [];

    /** Пустые данные (одиночный фильм) → пустая строка, блок не выводится. */
    public static function render(array $data, ?string $tplPath = null): string
    {
        if (empty($data)) {
            return '';
        }

        $tpl = self::template($tplPath !== null ? $tplPath : self::templatePath());

        $tpl = self::stripComments($tpl);
        $tpl = self::repeat($tpl, 'seasons', isset($data['seasons']) ? $data['seasons'] : [], 'season');
        $tpl = self::repeat($tpl, 'episodes', isset($data['episodes']) ? $data['episodes'] : [], 'episode');
        $tpl = self::conditions($tpl, self::flags($data));
        $tpl = self::placeholders($tpl, self::topValues($data));

        return self::tidy($tpl);
    }

    /**
     * Комментарий шаблона [* … *] — для заметок вебмастера, в HTML страницы не попадает
     * (обычный <!-- --> попал бы). Вырезаем до всех подстановок.
     */
    private static function stripComments(string $tpl): string
    {
        return (string)preg_replace('~\[\*.*?\*\]~s', '', $tpl);
    }

    /**
     * Убираем строки, ставшие пустыми после вырезания условных блоков: иначе каждый скрытый блок
     * оставлял бы в вёрстке пустую строку. Значимого пробела в блоке навигации нет (это не <pre>),
     * содержимое строк не трогаем.
     */
    private static function tidy(string $html): string
    {
        return trim((string)preg_replace('~^[ \t]*\R~m', '', $html));
    }

    /**
     * Путь к шаблону: сначала скин сайта, потом дефолт из пакета. TEMPLATE_DIR ядра DLE уже
     * указывает на действующий скин (в т.ч. мобильный), поэтому берём его, а не $config['skin'].
     * Нет ни того ни другого — честная ошибка: рендерить нечем (её ловит хук show.full и пишет
     * в журнал, страница новости не падает).
     */
    public static function templatePath(): string
    {
        $skin = self::skinTemplate();
        if ($skin !== '' && is_readable($skin)) {
            return $skin;
        }

        $default = __DIR__ . '/../tpl/nav.tpl';
        if (is_readable($default)) {
            return $default;
        }

        throw new \RuntimeException('шаблон навигации не найден: ни в скине, ни в пакете модуля (' . $default . ')');
    }

    /** templates/<скин>/poiskkino/nav.tpl или '' — если каталог скина определить нечем. */
    private static function skinTemplate(): string
    {
        $dir = '';
        if (defined('TEMPLATE_DIR')) {
            $dir = (string)TEMPLATE_DIR;
        } elseif (defined('ROOT_DIR')) {
            global $config;
            $skin = isset($config['skin']) ? trim((string)$config['skin']) : '';
            // Имя скина приходит из конфига DLE, но в путь пускаем только безопасное:
            // никаких слэшей и точек, иначе '..' увёл бы чтение за пределы templates/.
            if ($skin !== '' && preg_match('~^[A-Za-z0-9_-]+$~', $skin)) {
                $dir = rtrim((string)ROOT_DIR, '/') . '/templates/' . $skin;
            }
        }

        return $dir === '' ? '' : rtrim($dir, '/') . '/poiskkino/nav.tpl';
    }

    private static function template(string $path): string
    {
        if (!array_key_exists($path, self::$cache)) {
            $content = file_get_contents($path);
            if ($content === false) {
                throw new \RuntimeException('не удалось прочитать шаблон навигации: ' . $path);
            }
            self::$cache[$path] = $content;
        }

        return self::$cache[$path];
    }

    /** Повторяющийся блок [name]…[/name] — по одной итерации на строку данных. */
    private static function repeat(string $tpl, string $block, array $rows, string $kind): string
    {
        $pattern = '~\[' . $block . '\](.*?)\[/' . $block . '\]~s';

        return (string)preg_replace_callback($pattern, static function (array $m) use ($rows, $kind) {
            $out = '';
            foreach ($rows as $row) {
                $out .= self::row($m[1], $row, $kind);
            }

            return $out;
        }, $tpl);
    }

    /** Одна итерация: условные блоки строки, свободные {xf:…}, затем значения. */
    private static function row(string $chunk, array $row, string $kind): string
    {
        $fields = isset($row['fields']) && is_array($row['fields']) ? $row['fields'] : [];

        $hasStill = trim((string)($row['episode_still'] ?? '')) !== '';
        $chunk = self::conditions($chunk, [
            'current' => !empty($row['is_current']),
            'has-post' => (int)($row['news_id'] ?? 0) > 0,
            'still' => $hasStill,
            // Читаемый синоним [not-still]: разметку «плейсхолдер вместо кадра» пишут именно так.
            'no-still' => !$hasStill,
            'air-date' => trim((string)($row['air_date'] ?? '')) !== '',
        ]);
        $chunk = self::fieldConditions($chunk, $fields);

        $values = $kind === 'season'
            ? [
                'season' => $row['season_num'],
                'url' => $row['url'],
                'title' => $row['title'],
                'news_id' => $row['news_id'],
                'episodes_count' => $row['episodes_count'],
            ]
            : [
                'episode' => $row['episode_num'],
                'season' => $row['season_num'],
                'url' => $row['url'],
                'title' => $row['title'],
                'post_title' => $row['post_title'],
                'still' => $row['episode_still'],
                'still_local' => $row['still_local'],
                'still_remote' => $row['still_remote'],
                'air_date' => $row['air_date'],
                'news_id' => $row['news_id'],
            ];

        $chunk = self::fieldValues($chunk, $fields);

        return self::placeholders($chunk, $values);
    }

    /** Флаги верхнего уровня для условных блоков. */
    private static function flags(array $data): array
    {
        $level = (string)($data['level'] ?? 'series');
        // Есть ли вообще что показывать в блоке пагинации — чтобы шаблон не выводил пустой
        // контейнер на посте сериала, где ни соседних серий, ни ссылок «вверх» нет.
        $hasPager = !empty($data['prev']) || !empty($data['next'])
            || ($level === 'episode' && !empty($data['current_season_post']))
            || ($level !== 'series' && !empty($data['series']));

        return [
            'has-pager' => $hasPager,
            'is-series' => $level === 'series',
            'is-season' => $level === 'season',
            'is-episode' => $level === 'episode',
            'has-seasons' => !empty($data['seasons']),
            'has-episodes' => !empty($data['episodes']),
            'has-prev' => !empty($data['prev']),
            'has-next' => !empty($data['next']),
            'has-series-post' => !empty($data['series']),
            'has-season-post' => !empty($data['current_season_post']),
        ];
    }

    /** Значения верхнего уровня. */
    private static function topValues(array $data): array
    {
        $series = isset($data['series']) && is_array($data['series']) ? $data['series'] : [];
        $seasonPost = isset($data['current_season_post']) && is_array($data['current_season_post']) ? $data['current_season_post'] : [];
        $prev = isset($data['prev']) && is_array($data['prev']) ? $data['prev'] : [];
        $next = isset($data['next']) && is_array($data['next']) ? $data['next'] : [];
        $current = isset($data['current']) && is_array($data['current']) ? $data['current'] : [];

        return [
            'seasons_count' => $data['counts']['seasons'] ?? 0,
            'episodes_total' => $data['counts']['episodes'] ?? 0,
            'focus_season' => $data['focus_season'] ?? '',
            'focus_episodes_count' => count(isset($data['episodes']) && is_array($data['episodes']) ? $data['episodes'] : []),
            'series_title' => $series['title'] ?? '',
            'series_url' => $series['url'] ?? '',
            'season_title' => $seasonPost['title'] ?? '',
            'season_url' => $seasonPost['url'] ?? '',
            'current_season' => $current['season_num'] ?? '',
            'current_episode' => $current['episode_num'] ?? '',
            'prev_url' => $prev['url'] ?? '',
            'prev_title' => $prev['title'] ?? '',
            'next_url' => $next['url'] ?? '',
            'next_title' => $next['title'] ?? '',
        ];
    }

    /** [name]…[/name] оставляем при true, [not-name]…[/not-name] — при false. */
    private static function conditions(string $tpl, array $flags): string
    {
        foreach ($flags as $name => $on) {
            $tpl = self::cut($tpl, $name, (bool)$on);
            $tpl = self::cut($tpl, 'not-' . $name, !$on);
        }

        return $tpl;
    }

    private static function cut(string $tpl, string $name, bool $keep): string
    {
        $quoted = preg_quote($name, '~');
        $pattern = '~\[' . $quoted . '\](.*?)\[/' . $quoted . '\]~s';

        return (string)preg_replace_callback($pattern, static function (array $m) use ($keep) {
            return $keep ? $m[1] : '';
        }, $tpl);
    }

    /** [xf:поле]…[/xf:поле] и обратный [not-xf:поле] — по наличию непустого доп-поля поста. */
    private static function fieldConditions(string $chunk, array $fields): string
    {
        $chunk = (string)preg_replace_callback('~\[xf:([A-Za-z0-9_-]+)\](.*?)\[/xf:\1\]~s', static function (array $m) use ($fields) {
            return trim((string)($fields[$m[1]] ?? '')) !== '' ? $m[2] : '';
        }, $chunk);

        return (string)preg_replace_callback('~\[not-xf:([A-Za-z0-9_-]+)\](.*?)\[/not-xf:\1\]~s', static function (array $m) use ($fields) {
            return trim((string)($fields[$m[1]] ?? '')) === '' ? $m[2] : '';
        }, $chunk);
    }

    /** {xf:поле} — любое доп-поле поста; отсутствующее поле даёт пустую строку, не остаётся тегом. */
    private static function fieldValues(string $chunk, array $fields): string
    {
        return (string)preg_replace_callback('~\{xf:([A-Za-z0-9_-]+)\}~', static function (array $m) use ($fields) {
            return self::escape((string)($fields[$m[1]] ?? ''));
        }, $chunk);
    }

    /** Подстановка известных значений; неизвестный {плейсхолдер} strtr не трогает — так видно опечатку. */
    private static function placeholders(string $tpl, array $values): string
    {
        $map = [];
        foreach ($values as $key => $value) {
            $map['{' . $key . '}'] = self::escape((string)$value);
        }

        return strtr($tpl, $map);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars(trim($value), ENT_QUOTES, 'UTF-8');
    }
}
