<?php
// Точка входа навигации сериала на show.full (§8.6 контракта): по дереву связок из таблицы
// _poiskkino_news (LinkTable::allByKpId) на лету собирает блок «сезоны/серии/пагинация».
// Хранимых полей-списков ссылок нет — навигация всегда актуальна. Вызывается только из
// inc/view.php через тег {poiskkino-nav}.
//
// Разметки здесь НЕТ: данные готовит NavData, HTML собирает NavRender по шаблону
// templates/<скин>/poiskkino/nav.tpl (или дефолту из пакета). Так вёрстка вебмастера живёт в
// скине и переживает обновления модуля — раньше единственным способом её поменять была правка
// этого файла, которую перезаписывал ближайший релиз.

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
     * HTML блока навигации для текущего поста: $current — его связка (news_id/kp_id/season_num/
     * episode_num), $tree — дерево сериала из LinkTable::allByKpId, $homeUrl — {http_home_url}.
     * Пустая строка для одиночного фильма (в дереве нет ни сезонов, ни серий).
     */
    public static function render(array $current, array $tree, string $homeUrl, ?array $config = null): string
    {
        if (empty($tree)) {
            return '';
        }

        $config = $config !== null ? $config : ConfigStore::current();

        return NavRender::render(NavData::build($current, $tree, $config, $homeUrl));
    }
}
