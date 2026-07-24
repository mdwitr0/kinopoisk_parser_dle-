<?php
// Импорт: textarea со списком Kinopoisk ID/ссылок, предрасчёт квоты («нужно X, осталось Y»),
// AJAX-цикл шагов Import::step с прогрессом, отчёт запрошено/создано/не найдено,
// остановка на 403 с кнопкой «продолжить» и кнопкой «Обновить тариф».
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

echo '<div class="box"><div class="box-body">Импорт: в разработке (этап 5).</div></div>';
