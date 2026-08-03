[* Шаблон навигации по сериалу ПоискКино — ДЕФОЛТ ИЗ ПАКЕТА. Правьте не его: обновление модуля
   перезапишет этот файл. Скопируйте в templates/<ваш_скин>/poiskkino/nav.tpl и правьте там —
   в скин модуль не пишет никогда. Блоки и плейсхолдеры — в руководстве, раздел «Своя вёрстка
   навигации». Этот комментарий в HTML страницы не попадает. *]
<div class="pk-nav">
[has-seasons]<div class="pk-nav-seasons"><span class="pk-nav-label">Сезоны:</span>[seasons][has-post]<a class="pk-nav-item[current] pk-cur[/current]" href="{url}" title="{title}">{season}</a>[/has-post][not-has-post]<span class="pk-nav-item pk-nav-nolink">{season}</span>[/not-has-post][/seasons]</div>[/has-seasons]
[not-is-series][has-episodes]<div class="pk-nav-episodes"><span class="pk-nav-label">Серии:</span>[episodes]<a class="pk-nav-item[current] pk-cur[/current]" href="{url}" title="{post_title}">{episode}</a>[/episodes]</div>[/has-episodes][/not-is-series]
[has-pager]<div class="pk-nav-pager">[has-prev]<a class="pk-nav-prev" href="{prev_url}">&lsaquo; Пред. серия</a>[/has-prev][has-next]<a class="pk-nav-next" href="{next_url}">След. серия &rsaquo;</a>[/has-next][is-episode][has-season-post]<a class="pk-nav-up" href="{season_url}">К сезону {current_season}</a>[/has-season-post][/is-episode][has-series-post][not-is-series]<a class="pk-nav-up pk-nav-series" href="{series_url}">К сериалу</a>[/not-is-series][/has-series-post]</div>[/has-pager]
</div>
