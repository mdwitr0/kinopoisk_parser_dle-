<?php
// Маппинг карточки API на пост DLE: заголовок, xfields по field_map из конфига,
// категории по genre_map, тексты (description → full_story, shortDescription →
// short_story с описанным в доке фолбэком-обрезкой). Постер — через PosterStore.
//
// Решения по неоднозначным местам field_map (зафиксировано для остальных агентов/ревью):
// - 'name' и 'poster.url' в field_map — необязательное ДОПОЛНИТЕЛЬНОЕ зеркалирование
//   значения в xfield; заголовок (title) и poster_url в изменениях заполняются ВСЕГДА,
//   независимо от того, замаплены ли эти ключи.
// - 'actors' — топ-N актёров (actors_top_n) в xfield, замапленный на ключ 'actors'.
// - seasonsInfo раскладывается на два ключа по образцу rating.kp/rating.imdb:
//   'seasonsInfo.number' (кол-во сезонов, максимум number) и 'seasonsInfo.episodesCount'
//   (эпизодов в сезоне, максимум episodesCount). Массив 'seasons' в изменениях заполняется
//   всегда — он нужен Updater/LinkTable для снапшота независимо от xfield-маппинга.

namespace Poiskkino\Dle;

class Mapper
{
    /** @var array */
    private $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? poiskkino_config();
    }

    /** Список полей API для selectFields импорта: замапленные + обязательный базовый набор. */
    public function selectFields(): array
    {
        // name/description/shortDescription/poster нужны всегда — заголовок, тексты и постер
        // поста заполняются независимо от field_map; id/isSeries/status/seasonsInfo — контрактный
        // обязательный минимум (§3 contract.md).
        $always = ['id', 'name', 'description', 'shortDescription', 'poster', 'isSeries', 'status', 'seasonsInfo'];

        $fieldMap = $this->config['field_map'] ?? [];
        $fields = $always;

        foreach (self::apiFieldSources() as $mapKey => $apiField) {
            if (!empty($fieldMap[$mapKey])) {
                $fields[] = $apiField;
            }
        }

        return array_values(array_unique($fields));
    }

    /** Собирает изменения поста (title, xfields, категории, тексты) из карточки API. */
    public function applyToPost(array $movie, array $post): array
    {
        // $post (текущее состояние поста) принят по замороженной сигнатуре. Правила маппинга
        // этапа 5 (§3 contract.md) не описывают решений на основе текущего поста внутри Mapper —
        // слияние xfields с уже существующими значениями делает NewsWriter при записи в БД.
        unset($post);

        $fieldMap = $this->config['field_map'] ?? [];
        $genreMap = $this->config['genre_map'] ?? [];

        [$description, $shortDescription, $shortFromDesc] = $this->resolveStory(
            $movie['description'] ?? null,
            $movie['shortDescription'] ?? null
        );

        $xfields = [];
        $this->fillScalarXfields($xfields, $fieldMap, $movie);
        $this->fillPersonXfields($xfields, $fieldMap, $movie);
        $seasons = $this->fillSeasonsXfields($xfields, $fieldMap, $movie);

        $posterUrl = $this->dig($movie, 'poster.url');
        $this->setXfield($xfields, $fieldMap, 'poster.url', $posterUrl);

        $kpId = (int)($movie['id'] ?? 0);
        $this->setXfield($xfields, $fieldMap, 'id', $kpId > 0 ? $kpId : null);
        $this->setXfield($xfields, $fieldMap, 'name', $movie['name'] ?? null);

        // ID-поле связи (§8.5): уровень фильма/сериала — только KP-id (сезон/серия null). Пост-сезона и
        // пост-эпизода наследуют эти xfields и добавляют свои season/episode в season/episodePostChanges.
        $this->setIdentityXfields($xfields, $kpId, null, null);

        $categories = $this->mapCategories($movie['genres'] ?? [], $genreMap);

        return [
            'title' => isset($movie['name']) && $movie['name'] !== '' ? (string)$movie['name'] : null,
            'short_story' => $shortDescription,
            'full_story' => $description,
            'xfields' => $xfields,
            'categories' => $categories,
            'poster_url' => $posterUrl !== null && $posterUrl !== '' ? (string)$posterUrl : null,
            'kp_id' => $kpId,
            'is_series' => (bool)($movie['isSeries'] ?? false),
            'status' => isset($movie['status']) ? (string)$movie['status'] : '',
            'seasons' => $seasons,
            // Не молчим про фолбэк short_story ← description (§0 impl-spec): вызывающий
            // (Import/Updater) обязан залогировать при true.
            'short_from_desc' => $shortFromDesc,
        ];
    }

    /**
     * Дерево сезонов/эпизодов для навигатора редактора (ajax `seasons`, §8.1 contract).
     * Вход — карточка серии (movie) + docs[] ответа /v1.4/season. СЕЗОН — только навигация
     * (без fill). У каждого ЭПИЗОДА готовый fill = мердж серия+эпизод (episodePostChanges):
     * жанры/актёры/рейтинг серии + название/описание/дата/кадр эпизода + заголовок по шаблону.
     * Series-база считается один раз (не на каждый эпизод). Клиент применяет fill из памяти.
     */
    public function seasonsTree(array $movie, array $seasonDocs): array
    {
        $seriesBase = $this->applyToPost($movie, []);

        $seasons = [];
        foreach ($seasonDocs as $doc) {
            if (!is_array($doc) || !isset($doc['number'])) {
                continue;
            }
            $seasonNumber = (int)$doc['number'];

            $episodes = [];
            foreach ($doc['episodes'] ?? [] as $ep) {
                if (!is_array($ep) || !isset($ep['number'])) {
                    continue;
                }
                $changes = $this->episodePostChanges($seriesBase, $movie, $seasonNumber, $ep);
                $episodes[] = [
                    'number' => (int)$ep['number'],
                    'name' => isset($ep['name']) && $ep['name'] !== '' ? (string)$ep['name'] : null,
                    // Клиенту — только то, что применяется в форму (без still_url/season_num и пр.).
                    'fill' => [
                        'title' => $changes['title'],
                        'short_story' => $changes['short_story'],
                        'full_story' => $changes['full_story'],
                        'xfields' => $changes['xfields'],
                        'categories' => $changes['categories'],
                    ],
                ];
            }
            // Порядок эпизодов/сезонов из API идёт по _id, не по номеру — сортируем сами.
            usort($episodes, static function ($a, $b) {
                return $a['number'] <=> $b['number'];
            });

            $seasons[] = [
                'number' => $seasonNumber,
                'name' => isset($doc['name']) && $doc['name'] !== '' ? (string)$doc['name'] : null,
                'episodes_count' => isset($doc['episodesCount']) ? (int)$doc['episodesCount'] : count($episodes),
                'episodes' => $episodes,
            ];
        }

        usort($seasons, static function ($a, $b) {
            return $a['number'] <=> $b['number'];
        });

        return $seasons;
    }

    /**
     * Изменения поста-ЭПИЗОДА (§8.2 contract) — общий метод для навигатора редактора и пакетного
     * импорта. Мердж: серия-уровневые xfields/категории/постер (готовый $seriesBase =
     * applyToPost(movie)) + эпизод-уровневые (номер сезона/серии, название/оригинал/дата/кадр) +
     * тексты из описания ЭПИЗОДА (пусто→пусто, не дублируем описание серии) + заголовок по шаблону
     * import_episode_title_template. Возвращает поля для NewsWriter + still_url/season_num/episode_num
     * для Import (скачивание кадра, трекинг). $seriesBase считается вызывающим один раз на серию.
     */
    public function episodePostChanges(array $seriesBase, array $movie, int $seasonNumber, array $episode): array
    {
        $fieldMap = $this->config['field_map'] ?? [];

        // Серия-уровневые xfields (актёры/рейтинг/жанры/kinopoisk_id серии…), поверх — эпизод.
        $xfields = is_array($seriesBase['xfields'] ?? null) ? $seriesBase['xfields'] : [];

        $episodeNumber = isset($episode['number']) ? (int)$episode['number'] : 0;

        // season/episode переопределяют movie-уровневые максимумы в тех же site-полях.
        $this->setXfield($xfields, $fieldMap, 'seasonsInfo.number', $seasonNumber > 0 ? $seasonNumber : null);
        $this->setXfield($xfields, $fieldMap, 'seasonsInfo.episodesCount', $episodeNumber > 0 ? $episodeNumber : null);
        $this->setXfield($xfields, $fieldMap, 'episode.name', $episode['name'] ?? null);
        $this->setXfield($xfields, $fieldMap, 'episode.enName', $episode['enName'] ?? null);
        $this->setXfield($xfields, $fieldMap, 'episode.airDate', $this->formatDate($episode['airDate'] ?? null));

        $still = $this->dig($episode, 'still.url');
        if ($still === null || $still === '') {
            $still = $this->dig($episode, 'still.previewUrl');
        }
        $this->setXfield($xfields, $fieldMap, 'episode.still', $still);

        // ID-поле связи (§8.5): уровень серии — KP-id сериала + номер сезона + номер серии.
        $this->setIdentityXfields($xfields, (int)($movie['id'] ?? 0), $seasonNumber, $episodeNumber);

        // Тексты — из эпизода (не из серии): иначе одно описание серии на всех эпизодах.
        [$full, $short, $shortFromDesc] = $this->resolveStory($episode['description'] ?? null, null);

        $seriesName = isset($movie['name']) ? (string)$movie['name'] : '';
        $episodeName = isset($episode['name']) ? (string)$episode['name'] : '';

        return [
            'title' => $this->episodeTitle($seriesName, $seasonNumber, $episodeNumber, $episodeName),
            'short_story' => $short,
            'full_story' => $full,
            'xfields' => $xfields,
            'categories' => is_array($seriesBase['categories'] ?? null) ? $seriesBase['categories'] : [],
            // Для Import: кадр эпизода (скачать отдельным файлом), постер серии (фолбэк), трекинг.
            'still_url' => ($still !== null && $still !== '') ? (string)$still : null,
            'poster_url' => $seriesBase['poster_url'] ?? null,
            'kp_id' => (int)($movie['id'] ?? 0),
            'season_num' => $seasonNumber,
            'episode_num' => $episodeNumber,
            'is_series' => false,
            'status' => '',
            'seasons' => [],
            'short_from_desc' => $shortFromDesc,
        ];
    }

    /**
     * Заголовок поста-эпизода по шаблону import_episode_title_template. Плейсхолдеры {series},
     * {season}, {episode}, {episode_name}. Нет имени эпизода → срезаем висячий хвост «: …».
     * Заголовок обязан быть непустым (NewsWriter требует title) — номера это гарантируют.
     */
    private function episodeTitle(string $series, int $season, int $episode, string $episodeName): string
    {
        $template = (string)($this->config['import_episode_title_template']
            ?? '{series} — Сезон {season}, серия {episode}: {episode_name}');

        $title = strtr($template, [
            '{series}' => $series,
            '{season}' => (string)$season,
            '{episode}' => (string)$episode,
            '{episode_name}' => $episodeName,
        ]);

        if ($episodeName === '') {
            // «…серия 5: {episode_name}» → «…серия 5: » — срезаем хвостовую пунктуацию/пробелы.
            $title = rtrim($title, " \t:–—-");
        }

        return trim($title);
    }

    /**
     * Изменения поста-СЕЗОНА (§8.2 contract) для пакетного импорта сериала. Мердж серия-уровневых
     * xfields/категорий (готовый $seriesBase = applyToPost(movie)) + номер сезона; тексты — из
     * описания СЕЗОНА (season.description), пусто→пусто; заголовок по import_season_title_template.
     * Возвращает поля для NewsWriter + season_num/kp_id/poster_url для Import. episode_num=null —
     * это уровень сезона, не эпизода (LinkTable.upsert пишет NULL).
     */
    public function seasonPostChanges(array $seriesBase, array $movie, array $seasonDoc): array
    {
        $fieldMap = $this->config['field_map'] ?? [];

        $xfields = is_array($seriesBase['xfields'] ?? null) ? $seriesBase['xfields'] : [];

        $seasonNumber = isset($seasonDoc['number']) ? (int)$seasonDoc['number'] : 0;
        $episodesCount = isset($seasonDoc['episodesCount'])
            ? (int)$seasonDoc['episodesCount']
            : (isset($seasonDoc['episodes']) && is_array($seasonDoc['episodes']) ? count($seasonDoc['episodes']) : 0);

        // На посте-сезоне seasonsInfo.number = номер этого сезона, episodesCount = число серий в нём.
        $this->setXfield($xfields, $fieldMap, 'seasonsInfo.number', $seasonNumber > 0 ? $seasonNumber : null);
        $this->setXfield($xfields, $fieldMap, 'seasonsInfo.episodesCount', $episodesCount > 0 ? $episodesCount : null);

        // ID-поле связи (§8.5): уровень сезона — KP-id сериала + номер сезона (серия null).
        $this->setIdentityXfields($xfields, (int)($movie['id'] ?? 0), $seasonNumber, null);

        [$full, $short, $shortFromDesc] = $this->resolveStory($seasonDoc['description'] ?? null, null);

        $seriesName = isset($movie['name']) ? (string)$movie['name'] : '';

        return [
            'title' => $this->seasonTitle($seriesName, $seasonNumber),
            'short_story' => $short,
            'full_story' => $full,
            'xfields' => $xfields,
            'categories' => is_array($seriesBase['categories'] ?? null) ? $seriesBase['categories'] : [],
            'poster_url' => $seriesBase['poster_url'] ?? null,
            'kp_id' => (int)($movie['id'] ?? 0),
            'season_num' => $seasonNumber,
            'episode_num' => null,
            'is_series' => false,
            'status' => '',
            'seasons' => [],
            'short_from_desc' => $shortFromDesc,
        ];
    }

    /** Заголовок поста-сезона по шаблону import_season_title_template. Плейсхолдеры {series} {season}. */
    private function seasonTitle(string $series, int $season): string
    {
        $template = (string)($this->config['import_season_title_template'] ?? '{series} — Сезон {season}');

        return trim(strtr($template, ['{series}' => $series, '{season}' => (string)$season]));
    }

    /** Автопредложение маппинга по типичным именам существующих xfields сайта (§9 impl-spec). */
    public function suggestFieldMap(array $siteXfields): array
    {
        $available = $this->normalizeXfieldNames($siteXfields);

        $suggested = [];
        foreach (self::candidateNames() as $apiKey => $candidates) {
            foreach ($candidates as $name) {
                if (in_array($name, $available, true)) {
                    $suggested[$apiKey] = $name;
                    break;
                }
            }
        }

        return $suggested;
    }

    /** @return array Ключ API => человекочитаемая метка, для селектов настроек. */
    public static function availableApiFields(): array
    {
        return [
            'name' => 'Название — копия в поле (заголовок поста заполняется всегда)',
            'alternativeName' => 'Оригинальное название',
            'year' => 'Год выпуска',
            'rating.kp' => 'Рейтинг Кинопоиска',
            'rating.imdb' => 'Рейтинг IMDb',
            'genres.name' => 'Жанры (через запятую)',
            'countries.name' => 'Страны (через запятую)',
            'director' => 'Режиссёры (через запятую)',
            'actors' => 'Актёры, первые 10 (через запятую)',
            'composer' => 'Композиторы (через запятую)',
            'writer' => 'Сценаристы (через запятую)',
            'movieLength' => 'Длительность, минут',
            'ageRating' => 'Возрастное ограничение (16, 18…)',
            'poster.url' => 'Ссылка на постер (сохранение постера включается в блоке «Обновление данных»)',
            'videos.trailers' => 'Ссылка на трейлер (первый из списка)',
            'externalId.imdb' => 'ID на IMDb',
            'id' => 'ID на Кинопоиске — копия в ваше поле (необязательно)',
            'seasonsInfo.number' => 'Сезонов всего (в посте сезона — его номер)',
            'seasonsInfo.episodesCount' => 'Серий в сезоне (в посте серии — её номер)',
            // Поля уровня эпизода — заполняются при выборе эпизода в навигаторе редактора и при
            // пакетном импорте (данные из /v1.4/season). На movie-заполнение серии не влияют:
            // их нет в apiFieldSources(), значит и в selectFields импорта серии одним постом.
            'episode.name' => 'Серия: название',
            'episode.enName' => 'Серия: оригинальное название',
            'episode.airDate' => 'Серия: дата выхода',
            'episode.still' => 'Серия: ссылка на кадр (в поле — ссылка на Кинопоиск)',
        ];
    }

    /** Ключ field_map => исходное верхнеуровневое поле API (для selectFields). */
    private static function apiFieldSources(): array
    {
        return [
            'name' => 'name',
            'alternativeName' => 'alternativeName',
            'year' => 'year',
            'rating.kp' => 'rating',
            'rating.imdb' => 'rating',
            'genres.name' => 'genres',
            'countries.name' => 'countries',
            'director' => 'persons',
            'actors' => 'persons',
            'composer' => 'persons',
            'writer' => 'persons',
            'movieLength' => 'movieLength',
            'ageRating' => 'ageRating',
            'poster.url' => 'poster',
            'videos.trailers' => 'videos',
            'externalId.imdb' => 'externalId',
            'id' => 'id',
            'seasonsInfo.number' => 'seasonsInfo',
            'seasonsInfo.episodesCount' => 'seasonsInfo',
        ];
    }

    /** Типичные имена xfields для автопредложения, по ключу API. */
    private static function candidateNames(): array
    {
        return [
            'alternativeName' => ['other_names', 'origname', 'alt_name'],
            'director' => ['rezhisser', 'director'],
            'actors' => ['aktery', 'actors'],
            'id' => ['cvh_kinopoisk_id', 'kinopoisk_id', 'kp_id'],
            'composer' => ['composer', 'kompozitor'],
            'writer' => ['scenarist', 'stsenarist', 'writer'],
            'year' => ['year', 'god'],
            'rating.kp' => ['rating_kp', 'rating', 'kp_rating'],
            'rating.imdb' => ['rating_imdb', 'imdb_rating'],
            'countries.name' => ['country', 'strana'],
            'genres.name' => ['genres', 'zhanr', 'zhanry'],
            'movieLength' => ['length', 'dlitelnost', 'movielength'],
            'ageRating' => ['age_rating', 'agerating', 'age'],
            'videos.trailers' => ['trailer'],
            'externalId.imdb' => ['imdb_id', 'imdb'],
            'seasonsInfo.number' => ['season', 'sezon'],
            'seasonsInfo.episodesCount' => ['episode', 'seriya', 'serii'],
            'episode.name' => ['episode_name', 'seriya_name', 'nazvanie_serii'],
            'episode.enName' => ['episode_enname', 'episode_original', 'seriya_origname'],
            'episode.airDate' => ['episode_date', 'seriya_data', 'air_date'],
            'episode.still' => ['episode_still', 'kadr', 'still'],
        ];
    }

    /** Простые скалярные/списочные xfields без выборки по персонам/сезонам. */
    private function fillScalarXfields(array &$xfields, array $fieldMap, array $movie): void
    {
        $this->setXfield($xfields, $fieldMap, 'alternativeName', $movie['alternativeName'] ?? null);
        $this->setXfield($xfields, $fieldMap, 'year', $movie['year'] ?? null);
        $this->setXfield($xfields, $fieldMap, 'rating.kp', $this->dig($movie, 'rating.kp'));
        $this->setXfield($xfields, $fieldMap, 'rating.imdb', $this->dig($movie, 'rating.imdb'));
        $this->setXfield($xfields, $fieldMap, 'movieLength', $movie['movieLength'] ?? null);
        $this->setXfield($xfields, $fieldMap, 'ageRating', $movie['ageRating'] ?? null);
        $this->setXfield($xfields, $fieldMap, 'externalId.imdb', $this->dig($movie, 'externalId.imdb'));

        $genreNames = $this->joinNames(array_column($movie['genres'] ?? [], 'name'));
        $this->setXfield($xfields, $fieldMap, 'genres.name', $genreNames);

        $countryNames = $this->joinNames(array_column($movie['countries'] ?? [], 'name'));
        $this->setXfield($xfields, $fieldMap, 'countries.name', $countryNames);

        $trailers = $this->dig($movie, 'videos.trailers');
        $trailerUrl = is_array($trailers) && isset($trailers[0]['url']) ? $trailers[0]['url'] : null;
        $this->setXfield($xfields, $fieldMap, 'videos.trailers', $trailerUrl);
    }

    /**
     * Режиссёр/актёры/композитор/сценарист из persons[]. RU profession: 'режиссеры','актеры',
     * 'сценаристы','композиторы'; enProfession: 'director','actor','writer','composer'.
     * Актёры — топ-10 по порядку в ответе API.
     */
    private function fillPersonXfields(array &$xfields, array $fieldMap, array $movie): void
    {
        $persons = $movie['persons'] ?? [];

        $directors = $this->personsByProfession($persons, ['режиссеры'], ['director']);
        $this->setXfield($xfields, $fieldMap, 'director', $this->joinNames($directors));

        $topN = max(1, (int)($this->config['actors_top_n'] ?? 10));
        $actors = array_slice($this->personsByProfession($persons, ['актеры'], ['actor']), 0, $topN);
        $this->setXfield($xfields, $fieldMap, 'actors', $this->joinNames($actors));

        $composers = $this->personsByProfession($persons, ['композиторы'], ['composer']);
        $this->setXfield($xfields, $fieldMap, 'composer', $this->joinNames($composers));

        $writers = $this->personsByProfession($persons, ['сценаристы'], ['writer']);
        $this->setXfield($xfields, $fieldMap, 'writer', $this->joinNames($writers));
    }

    /** @return string[] Имена персон с заданной RU/EN профессией, в порядке ответа API. */
    private function personsByProfession(array $persons, array $ruProfessions, array $enProfessions): array
    {
        $names = [];
        foreach ($persons as $person) {
            $profession = isset($person['profession']) ? mb_strtolower(trim((string)$person['profession'])) : '';
            $enProfession = isset($person['enProfession']) ? mb_strtolower(trim((string)$person['enProfession'])) : '';

            if (!in_array($profession, $ruProfessions, true) && !in_array($enProfession, $enProfessions, true)) {
                continue;
            }

            $name = $person['name'] ?? ($person['enName'] ?? null);
            if ($name !== null && $name !== '') {
                $names[] = (string)$name;
            }
        }

        return $names;
    }

    /**
     * seasonsInfo → xfields season/episode (максимум number/episodesCount) + список сезонов
     * для снапшота LinkTable/Updater (заполняется всегда, независимо от field_map).
     */
    private function fillSeasonsXfields(array &$xfields, array $fieldMap, array $movie): array
    {
        $seasons = [];
        $maxNumber = null;
        $maxEpisodes = null;

        foreach ($movie['seasonsInfo'] ?? [] as $entry) {
            if (!isset($entry['number'])) {
                continue;
            }
            $number = (int)$entry['number'];
            $episodesCount = isset($entry['episodesCount']) ? (int)$entry['episodesCount'] : 0;

            $seasons[] = ['number' => $number, 'episodesCount' => $episodesCount];
            $maxNumber = $maxNumber === null ? $number : max($maxNumber, $number);
            $maxEpisodes = $maxEpisodes === null ? $episodesCount : max($maxEpisodes, $episodesCount);
        }

        $this->setXfield($xfields, $fieldMap, 'seasonsInfo.number', $maxNumber);
        $this->setXfield($xfields, $fieldMap, 'seasonsInfo.episodesCount', $maxEpisodes);

        return $seasons;
    }

    /** Категории DLE по genres[].name через genre_map; нет соответствий — []. */
    private function mapCategories(array $genres, array $genreMap): array
    {
        $categories = [];
        foreach ($genres as $genre) {
            $name = $genre['name'] ?? null;
            if ($name !== null && isset($genreMap[$name])) {
                $categories[] = (int)$genreMap[$name];
            }
        }

        return array_values(array_unique($categories));
    }

    /** Пишет xfield, только если ключ замаплен (непусто в field_map) и значение непусто. */
    private function setXfield(array &$xfields, array $fieldMap, string $key, $value): void
    {
        $name = $fieldMap[$key] ?? '';
        if ($name === '' || $value === null || $value === '') {
            return;
        }

        $xfields[$name] = (string)$value;
    }

    /**
     * ID-поля связи (§8.5) в xfields поста: KP-id сериала/фильма + опц. номер сезона/серии. Имена полей
     * из конфига (id_kp_field/id_season_field/id_episode_field). Пишутся и импортом, и автозаполнением из
     * редактора — чтобы «Синхронизировать связи» пересобрал связи из самих постов. Сезон/серию пишем и
     * при значении 0 (сезон 0 — спецвыпуски, это контент): наличие поля = уровень поста, поэтому важна
     * заданность (!== null), а не «непусто» — иначе пост сезона 0 не отличить от поста-сериала. KP-id
     * ниже 1 не пишем (0 = нет id). Пустое имя поля в конфиге = идентификатор не пишем.
     */
    private function setIdentityXfields(array &$xfields, int $kpId, ?int $season, ?int $episode): void
    {
        $kpField = trim((string)($this->config['id_kp_field'] ?? ''));
        $seasonField = trim((string)($this->config['id_season_field'] ?? ''));
        $episodeField = trim((string)($this->config['id_episode_field'] ?? ''));

        if ($kpField !== '' && $kpId > 0) {
            $xfields[$kpField] = (string)$kpId;
        }
        if ($seasonField !== '' && $season !== null) {
            $xfields[$seasonField] = (string)$season;
        }
        if ($episodeField !== '' && $episode !== null) {
            $xfields[$episodeField] = (string)$episode;
        }
    }

    /** Непустые значения через ', '; пусто — null (чтобы setXfield не затёр xfield пустышкой). */
    private function joinNames(array $names): ?string
    {
        $names = array_values(array_filter(array_map('strval', $names), static function ($name) {
            return $name !== '';
        }));

        return $names ? implode(', ', $names) : null;
    }

    /** Достаёт вложенное значение по пути вида 'rating.kp'; отсутствие — null. */
    private function dig(array $data, string $path)
    {
        $value = $data;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Разложение описания на full_story/short_story с документированным фолбэком: нет короткого
     * → обрезка длинного с многоточием (§0 impl-spec, НЕ тихий фолбэк — short_from_desc возвращаем
     * наружу). Возвращает [full, short, shortFromDesc]. Общая логика movie/season/episode.
     */
    private function resolveStory($description, $shortDescription): array
    {
        $full = is_string($description) && $description !== '' ? $description : null;
        $short = is_string($shortDescription) && $shortDescription !== '' ? $shortDescription : null;

        $shortFromDesc = false;
        if ($short === null && $full !== null) {
            $short = $this->truncateDescription($full, (int)($this->config['short_story_truncate_limit'] ?? 300));
            $shortFromDesc = true;
        }

        return [$full, $short, $shortFromDesc];
    }

    /**
     * ISO-дата эфира сезона/эпизода → 'dd.MM.yyyy' для xfield. Берём дату из префикса строки
     * (без strtotime/date — те применили бы часовой пояс сервера и могли сдвинуть день у
     * UTC-полуночи). Не распознаётся — как есть; пусто/не строка — null (не затираем поле).
     */
    private function formatDate($value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})~', $value, $m)) {
            return $m[3] . '.' . $m[2] . '.' . $m[1];
        }

        return $value;
    }

    /** Обрезка description до ~300 символов + многоточие (фолбэк short_story, документирован). */
    private function truncateDescription(string $text, int $limit = 300): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $limit)) . '…';
    }

    /** Приводит вход (формат xfieldsload() либо простой список строк) к плоскому списку имён. */
    private function normalizeXfieldNames(array $siteXfields): array
    {
        $names = [];
        foreach ($siteXfields as $key => $item) {
            if (is_array($item) && isset($item[0])) {
                $names[] = (string)$item[0];
            } elseif (is_string($item)) {
                $names[] = $item;
            } elseif (is_string($key)) {
                $names[] = $key;
            }
        }

        return $names;
    }
}
