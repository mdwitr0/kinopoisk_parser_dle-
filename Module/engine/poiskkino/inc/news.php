<?php
// Хук addnews/editnews: строка поиска ПоискКино в редакторе новости (название или KP ID)
// + JS автозаполнения полей по маппингу из конфига.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// Каркас (этап 4): UI поиска и заполнения появится на этапе 5 (inc/js/poiskkino.js).
