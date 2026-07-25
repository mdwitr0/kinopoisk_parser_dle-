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

        $description = isset($movie['description']) && $movie['description'] !== ''
            ? (string)$movie['description']
            : null;
        $shortDescription = isset($movie['shortDescription']) && $movie['shortDescription'] !== ''
            ? (string)$movie['shortDescription']
            : null;

        $shortFromDesc = false;
        if ($shortDescription === null && $description !== null) {
            $shortDescription = $this->truncateDescription($description, (int)($this->config['short_story_truncate_limit'] ?? 300));
            $shortFromDesc = true;
        }

        $xfields = [];
        $this->fillScalarXfields($xfields, $fieldMap, $movie);
        $this->fillPersonXfields($xfields, $fieldMap, $movie);
        $seasons = $this->fillSeasonsXfields($xfields, $fieldMap, $movie);

        $posterUrl = $this->dig($movie, 'poster.url');
        $this->setXfield($xfields, $fieldMap, 'poster.url', $posterUrl);

        $kpId = (int)($movie['id'] ?? 0);
        $this->setXfield($xfields, $fieldMap, 'id', $kpId > 0 ? $kpId : null);
        $this->setXfield($xfields, $fieldMap, 'name', $movie['name'] ?? null);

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
            'name' => 'Название (доп. xfield; заголовок поста заполняется всегда)',
            'alternativeName' => 'Альтернативное/оригинальное название',
            'year' => 'Год выпуска',
            'rating.kp' => 'Рейтинг КП',
            'rating.imdb' => 'Рейтинг IMDb',
            'genres.name' => 'Жанры (через запятую)',
            'countries.name' => 'Страны (через запятую)',
            'director' => 'Режиссёр(ы)',
            'actors' => 'Актёры (топ-10)',
            'composer' => 'Композитор(ы)',
            'writer' => 'Сценарист(ы)',
            'movieLength' => 'Длительность, мин',
            'ageRating' => 'Возрастной рейтинг',
            'poster.url' => 'URL постера (доп. xfield; загрузка — переключатель poster_download)',
            'videos.trailers' => 'Ссылка на трейлер',
            'externalId.imdb' => 'IMDb ID',
            'id' => 'Kinopoisk ID (якорь, обязателен для обновлений)',
            'seasonsInfo.number' => 'Количество сезонов (максимум номера)',
            'seasonsInfo.episodesCount' => 'Эпизодов в сезоне (максимум)',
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
