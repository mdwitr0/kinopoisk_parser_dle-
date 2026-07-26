<?php
// Запись новостей DLE: создание поста при импорте/заполнении из редактора (_post +
// _post_extras + _post_extras_cats) и обновление данных при ленивой проверке/кроне
// (_post.xfields, короткий/полный текст). Общий слой для Import и Updater.
//
// xfields хранятся в колонке _post.xfields парами name|value через '||' (см.
// engine/inc/xfields.php): внутри значения '|' → '&#124;', "\r\n" → '__NEWL__'.
// При обновлении текущие значения читаются через Xfields::parseData() (совместимость DLE 14–19 и
// DLE 2026, где нет xfieldsdataload()) и мержатся с новыми — немапленные поля сайта (заведённые
// руками в админке) никогда не стираются.

namespace Poiskkino\Dle;

class NewsWriter
{
    /** @var array */
    private $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? ConfigStore::current();
    }

    /**
     * Создаёт новость из изменений, собранных Mapper::applyToPost, и возвращает news_id.
     * Категории таблицы _post_extras_cats и колонка category берутся из $changes['categories'],
     * при их отсутствии — из import_default_category (0 = без категории).
     */
    public function create(array $changes, ?string $posterWebPath = null): int
    {
        global $db, $member_id;

        $title = trim((string)($changes['title'] ?? ''));
        if ($title === '') {
            // Заголовок — обязательное поле поста DLE; без него это ошибка данных, не молчим.
            throw new \RuntimeException('NewsWriter::create: пустой title в $changes');
        }

        $shortStory = (string)($changes['short_story'] ?? '');
        if ($posterWebPath !== null && !empty($this->config['poster_download'])) {
            $shortStory = '[img]' . $posterWebPath . "[/img]\r\n" . $shortStory;
        }
        $fullStory = (string)($changes['full_story'] ?? '');

        $xfieldsMap = is_array($changes['xfields'] ?? null) ? $changes['xfields'] : [];
        $xfieldsString = $this->serializeXfields($xfieldsMap);

        $categoryIds = $this->resolveCategoryIds($changes['categories'] ?? []);
        $categoryColumn = implode(',', $categoryIds);

        $date = date('Y-m-d H:i:s');
        $autor = !empty($member_id['name']) ? (string)$member_id['name'] : 'admin';
        $altName = totranslit($title, true, false);

        $allowComm = (int)!empty($this->config['import_allow_comm']);
        $approve = (int)!empty($this->config['import_approve']);
        $allowMain = (int)!empty($this->config['import_allow_main']);

        $sql = "INSERT INTO " . PREFIX . "_post
            (date, autor, short_story, full_story, xfields, title, category, alt_name, allow_comm, approve, allow_main)
            VALUES (
                '" . $db->safesql($date) . "',
                '" . $db->safesql($autor) . "',
                '" . $db->safesql($shortStory) . "',
                '" . $db->safesql($fullStory) . "',
                '" . $db->safesql($xfieldsString) . "',
                '" . $db->safesql($title) . "',
                '" . $db->safesql($categoryColumn) . "',
                '" . $db->safesql($altName) . "',
                '" . $allowComm . "',
                '" . $approve . "',
                '" . $allowMain . "'
            )";
        $db->query($sql);

        $newsId = (int)$db->insert_id();

        $userId = !empty($member_id['user_id']) ? (int)$member_id['user_id'] : 1;
        $db->query(
            "INSERT INTO " . PREFIX . "_post_extras (news_id, user_id) VALUES ('" . $newsId . "', '" . $userId . "')"
        );

        if ($categoryIds) {
            $rows = [];
            foreach ($categoryIds as $catId) {
                $rows[] = "('" . $newsId . "', '" . (int)$catId . "')";
            }
            $db->query("INSERT INTO " . PREFIX . "_post_extras_cats (news_id, cat_id) VALUES " . implode(', ', $rows));
        }

        clear_cache(['news_', 'full_', 'allnews', 'sitemap']);

        return $newsId;
    }

    /**
     * Обновляет пост данными из Mapper::applyToPost: xfields мержится поверх текущих
     * (немапленные поля сайта сохраняются), short_story/full_story — только если переданы
     * явно (не null; отсутствие ключа или null = "не трогаем").
     */
    public function update(int $newsId, array $changes, ?string $posterWebPath = null): void
    {
        global $db;

        $row = $db->super_query('SELECT xfields, short_story, full_story FROM ' . PREFIX . '_post WHERE id = ' . (int)$newsId);
        if (!$row) {
            // Пост исчез между чтением связки и обновлением (удалён руками) — честная ошибка.
            throw new \RuntimeException('NewsWriter::update: пост id=' . $newsId . ' не найден');
        }

        $existingXfields = Xfields::parseData((string)($row['xfields'] ?? ''));
        $newXfields = is_array($changes['xfields'] ?? null) ? $changes['xfields'] : [];
        $mergedXfields = array_merge($existingXfields, $newXfields);
        $xfieldsString = $this->serializeXfields($mergedXfields);

        $sets = ["xfields = '" . $db->safesql($xfieldsString) . "'"];

        if (array_key_exists('short_story', $changes) && $changes['short_story'] !== null) {
            $shortStory = (string)$changes['short_story'];
            if ($posterWebPath !== null && !empty($this->config['poster_download'])
                && strpos($shortStory, $posterWebPath) === false
            ) {
                $shortStory = '[img]' . $posterWebPath . "[/img]\r\n" . $shortStory;
            }
            $sets[] = "short_story = '" . $db->safesql($shortStory) . "'";
        }

        if (array_key_exists('full_story', $changes) && $changes['full_story'] !== null) {
            $sets[] = "full_story = '" . $db->safesql((string)$changes['full_story']) . "'";
        }

        $db->query('UPDATE ' . PREFIX . '_post SET ' . implode(', ', $sets) . ' WHERE id = ' . (int)$newsId);

        clear_cache(['news_', 'full_', 'allnews', 'sitemap']);
    }

    /**
     * Список id категорий поста: явные из $changes['categories'], при их отсутствии —
     * import_default_category (0 = без категории, тогда результат пуст).
     */
    private function resolveCategoryIds($categories): array
    {
        $ids = [];
        if (is_array($categories)) {
            foreach ($categories as $catId) {
                $catId = (int)$catId;
                if ($catId > 0) {
                    $ids[] = $catId;
                }
            }
            $ids = array_values(array_unique($ids));
        }

        if (!$ids) {
            $default = (int)($this->config['import_default_category'] ?? 0);
            if ($default > 0) {
                $ids = [$default];
            }
        }

        return $ids;
    }

    /**
     * Сериализация xfields в формат колонки _post.xfields (пары через '||', имя|значение
     * через '|', эскейп значения по правилу engine/inc/xfields.php). Пустые значения не
     * пишутся — отсутствие пары при разборе xfieldsdataload() равнозначно пустому полю.
     */
    private function serializeXfields(array $map): string
    {
        $parts = [];
        foreach ($map as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $name = str_replace(['|', "\r\n"], ['&#124;', '__NEWL__'], (string)$name);
            $value = str_replace(['|', "\r\n"], ['&#124;', '__NEWL__'], (string)$value);
            $parts[] = $name . '|' . $value;
        }

        return implode('||', $parts);
    }
}
