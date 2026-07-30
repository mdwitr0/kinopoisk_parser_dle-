<?php
// Совместимость с DLE по допполям (xfields) для DLE 14–18 И DLE 19+.
// Определения допполей ядро DLE хранит в РАЗНЫХ файлах в зависимости от версии:
//   • DLE 14–18 — engine/data/xfields.txt (пайп-разделённый), глобальные xfieldsload()/xfieldsdataload();
//   • DLE 19.0+ — engine/data/xfields.json (JSON, класс DLEXFields), глобальные функции убраны.
// Версию определяем по $config['version_id'] (как само ядро DLE и референс-модуль), а не по наличию
// функции — на новом DLE читаем json НАПРЯМУЮ (не через DLEXFields), на старом — родные функции с
// фолбэком на разбор xfields.txt. Формат колонки _post.xfields (name|value||…) между версиями НЕ
// менялся. Пустой/нечитаемый справочник за «полей нет» не выдаём — это разные вещи (канон: никаких
// тихих фолбэков); битый json/txt и поломку окружения бросаем исключением.

namespace Poiskkino\Dle;

final class Xfields
{
    /**
     * Определения допполей сайта в формате xfieldsload(): [idx => [0=>name, 1=>title, 3=>type, …]].
     * DLE 19+ — собственный разбор engine/data/xfields.json (приведён к той же структуре); DLE 14–18 —
     * родная xfieldsload(), а без неё — собственный разбор engine/data/xfields.txt.
     */
    public static function definitions(): array
    {
        if (self::isNewXfieldsFormat()) {
            return self::parseDefinitionsJson();
        }

        if (\function_exists('xfieldsload')) {
            $fields = \xfieldsload();

            return \is_array($fields) ? $fields : [];
        }

        return self::parseDefinitionsFile();
    }

    /**
     * DLE 19.0+ хранит определения допполей в engine/data/xfields.json (ранее — xfields.txt). Признак —
     * $config['version_id'] (строка вида "19.0"), как в ядре DLE и референс-модуле. Если версия почему-то
     * не прочиталась — не гадаем «старый формат» молча: наличие engine/data/xfields.json (его создаёт
     * только новый DLE) или отсутствие родной xfieldsload() тоже считаем новым форматом.
     */
    private static function isNewXfieldsFormat(): bool
    {
        global $config;

        $version = isset($config['version_id']) ? (float) $config['version_id'] : 0.0;
        if ($version >= 19.0) {
            return true;
        }
        if ($version > 0.0) {
            return false; // версия известна и < 19 — точно старый формат (xfields.txt)
        }

        // Версия не прочиталась — определяем по окружению, но без тихого фолбэка «полей нет».
        if (\defined('ENGINE_DIR') && \is_file(ENGINE_DIR . '/data/xfields.json')) {
            return true;
        }

        return !\function_exists('xfieldsload');
    }

    /**
     * Разбор engine/data/xfields.json (DLE 19+) в структуру xfieldsload(): [idx => [0=>name,
     * 1=>title, 3=>type]]. Схема ядра: {"fields": {"<name>": {"name","description","type",…}}, …} —
     * подпись поля лежит в "description", тип в "type", имя = ключ (и дублируется в "name"). Берём только
     * то, что нужно остальному коду (name/title/type); остальные ~40 ключей поля не трогаем. Значения в
     * json уже без эскейпа &#124;/__NEWL__ (это эскейп txt-формата) — декодировать не нужно.
     */
    private static function parseDefinitionsJson(): array
    {
        if (!\defined('ENGINE_DIR')) {
            throw new \RuntimeException('Xfields: ENGINE_DIR не определён — модуль загружен вне DLE');
        }

        $path = ENGINE_DIR . '/data/xfields.json';
        if (!\is_file($path)) {
            // Файла нет — на сайте (DLE 19+) не заведено ни одного допполя. Валидное пустое состояние.
            return [];
        }

        $raw = \file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Xfields: не удалось прочитать ' . $path);
        }
        if (\trim($raw) === '') {
            return [];
        }

        $decoded = \json_decode($raw, true);
        if (!\is_array($decoded)) {
            // Битый xfields.json НЕ выдаём за «полей нет» (тихая потеря справочника) — поломка окружения.
            throw new \RuntimeException('Xfields: engine/data/xfields.json повреждён (не JSON-объект)');
        }

        $fields = isset($decoded['fields']) && \is_array($decoded['fields']) ? $decoded['fields'] : [];

        $out = [];
        $idx = 0;
        foreach ($fields as $key => $def) {
            if (!\is_array($def)) {
                continue;
            }
            $name = isset($def['name']) && (string) $def['name'] !== '' ? (string) $def['name'] : (string) $key;
            if ($name === '') {
                continue;
            }
            $out[$idx++] = [
                0 => $name,
                1 => isset($def['description']) ? (string) $def['description'] : '',
                3 => isset($def['type']) ? (string) $def['type'] : '',
            ];
        }

        return $out;
    }

    /**
     * Разбор значения колонки _post.xfields в [name => value] — формат xfieldsdataload().
     * DLE 14–18 — родная xfieldsdataload(); DLE 19+ — собственный разбор. Всегда массив (пустой
     * вход → []), чтобы array_merge текущих и новых полей в NewsWriter::update не падал на null.
     */
    public static function parseData(string $raw): array
    {
        if (\function_exists('xfieldsdataload')) {
            $data = \xfieldsdataload($raw);

            return \is_array($data) ? $data : [];
        }

        return self::parseDataString($raw);
    }

    /** Разбор engine/data/xfields.txt один-в-один с родной xfieldsload() (тот же эскейп и структура). */
    private static function parseDefinitionsFile(): array
    {
        global $config;

        if (!\defined('ENGINE_DIR')) {
            // Модуль всегда грузится внутри DLE. Отсутствие ENGINE_DIR — не «нет полей», а поломка окружения.
            throw new \RuntimeException('Xfields: ENGINE_DIR не определён — модуль загружен вне DLE');
        }

        $path = ENGINE_DIR . '/data/xfields.txt';
        if (!\is_file($path)) {
            // Файла нет — на сайте не заведено ни одного допполя. Валидное пустое состояние.
            return [];
        }

        $lines = \file($path);
        if (!\is_array($lines)) {
            throw new \RuntimeException('Xfields: не удалось прочитать ' . $path);
        }

        $charset = isset($config['charset']) && $config['charset'] !== '' ? (string) $config['charset'] : 'utf-8';

        $fields = [];
        foreach ($lines as $lineIdx => $line) {
            if (\trim($line) === '') {
                continue;
            }
            $parts = \explode('|', \trim($line, "\t\n\r\0\x0B"));
            foreach ($parts as $partIdx => $value) {
                $value = \str_replace('&#124;', '|', $value);
                $value = \str_replace('__NEWL__', "\r\n", $value);
                $value = \html_entity_decode($value, \ENT_QUOTES, $charset);
                $fields[$lineIdx][$partIdx] = $value;
            }
        }

        return $fields;
    }

    /** Разбор строки _post.xfields один-в-один с родной xfieldsdataload() (тот же эскейп). */
    private static function parseDataString(string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        $data = [];
        foreach (\explode('||', $raw) as $pair) {
            $kv = \explode('|', $pair, 2);
            $name = \str_replace(['&#124;', '__NEWL__'], ['|', "\r\n"], $kv[0]);
            $value = \str_replace(['&#124;', '__NEWL__'], ['|', "\r\n"], $kv[1] ?? '');
            $data[$name] = $value;
        }

        return $data;
    }

    /** Заведено ли новостное доп-поле с таким именем (по первой колонке строк xfields.txt). */
    public static function newsFieldExists(string $name): bool
    {
        $name = \trim($name);
        if ($name === '') {
            return false;
        }
        foreach (self::definitions() as $def) {
            if (isset($def[0]) && (string) $def[0] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Гарантирует, что новостное доп-поле (xfield) существует И носит текущую подпись модуля. Сейчас модуль
     * заводит ID-поля связи (`text`, §8.5); тип `textarea` тоже поддержан (общий помощник). Без поля DLE не
     * показывает его в форме новости и шаблон не может вывести `[xfvalue_<name>]` — модуль писал бы «в
     * никуда». Создаём поле заданного `$type` (эталон формата — поле, заведённое самой DLE): необязательное,
     * без визуального редактора (хранит сырые строки), безопасный режим (значения из внешнего API не
     * инжектят HTML).
     *
     * Если поле УЖЕ есть — сверяем его подпись (колонка title) с текущей `$title`. Свою устаревшую подпись
     * (осталась от прошлых версий модуля — начинается с «ПоискКино»/«(ПоискКино») переписываем на текущую
     * прямо в строке, не трогая остальные 30 колонок — иначе старый «мусор» в доп-полях висел бы вечно на
     * уже установленных сайтах. Подпись, которую владелец задал вручную (не наш префикс), НЕ трогаем —
     * канон «поле владельца модуль не переписывает». Имя поля не меняем никогда.
     *
     * Пишем АТОМАРНО (и при создании, и при правке подписи): собранный справочник кладём во временный файл
     * и rename() поверх (тот же паттерн, что ConfigStore/PosterStore) — краш/переполнение диска посреди
     * записи НЕ обнуляет engine/data/xfields.txt всего сайта (в отличие от «ftruncate+fwrite на месте»), а
     * незалоченные читатели через file() видят либо старый, либо новый файл целиком. Взаимное исключение
     * наших параллельных писателей (cron-импорт + сохранение настроек) — через flock на стабильном
     * лок-файле модуля. DLE 19+ хранит определения в xfields.json — там модуль поле не создаёт (бросаем
     * честное исключение с инструкцией завести поле вручную), см. gate в начале метода.
     *
     * @return string '' — поле уже актуально (или чужую подпись не трогаем); 'created' — поле создано
     *                этим вызовом; 'updated' — переписана устаревшая подпись существующего поля
     */
    public static function ensureNewsField(string $name, string $title, string $type = 'textarea'): string
    {
        $name = \trim($name);
        if ($name === '') {
            throw new \RuntimeException('Xfields::ensureNewsField: пустое имя поля');
        }
        // Поддерживаем два типа: text (однострочные ID-поля §8.5, текущее использование) и textarea.
        // Оба хранятся строкой в _post.xfields; разница только в колонке [3] (виджет формы новости).
        if ($type !== 'textarea' && $type !== 'text') {
            throw new \RuntimeException('Xfields::ensureNewsField: неподдерживаемый тип поля «' . $type . '» (только textarea/text)');
        }
        // Имя доп-поля DLE — идентификатор [A-Za-z0-9_]. Ограничение закрывает инъекцию перевода
        // строки/пайпа в engine/data/xfields.txt (иначе одна запись расщепилась бы на две и сломала
        // список полей всего сайта) и коллизии эскейпа. Title не ограничиваем — там кириллица/пробелы.
        if (!\preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \RuntimeException('Xfields::ensureNewsField: недопустимое имя поля «' . $name . '» — разрешены латиница, цифры и _');
        }
        if (!\defined('ENGINE_DIR')) {
            throw new \RuntimeException('Xfields::ensureNewsField: ENGINE_DIR не определён — модуль вне DLE');
        }
        if (self::isNewXfieldsFormat()) {
            // DLE 19+: определения допполей — в engine/data/xfields.json (класс DLEXFields), запись в
            // xfields.txt ядро НЕ увидит, а собирать json-поле руками рискованно (можно испортить весь
            // справочник). Поэтому модуль такие поля ЧИТАЕТ, но не создаёт. КЛЮЧЕВОЕ: если поле уже есть
            // (владелец завёл вручную или оно было создано ранее) — это УСПЕХ, идемпотентный no-op, а НЕ
            // повод для ошибки. Ошибку с инструкцией завести вручную бросаем ТОЛЬКО когда поля реально
            // нет — иначе сохранение настроек ложно требовало бы создать уже существующее поле.
            if (self::newsFieldExists($name)) {
                return '';
            }
            throw new \RuntimeException('на этой версии DLE (19+) доп-поля хранятся в engine/data/xfields.json — заведите поле «' . $name . '» (тип ' . $type . ') вручную в админке DLE → «Дополнительные поля», после этого модуль его подхватит');
        }

        $path = ENGINE_DIR . '/data/xfields.txt';
        $charset = self::charset();
        $wantTitle = $title !== '' ? $title : $name;

        // Лок-файл в data/ модуля (стабильный inode — НЕ переименовывается, поэтому нельзя ловить лок
        // на самом xfields.txt: его inode уходит из-под ожидающего писателя при rename → потеря чужой
        // добавки). Синхронизирует только наших писателей; родной xfield-редактор DLE нам неподвластен.
        $lockPath = __DIR__ . '/../data/xfields.lock';
        $lockFh = @\fopen($lockPath, 'c');
        if ($lockFh === false) {
            throw new \RuntimeException('Xfields::ensureNewsField: не удалось открыть лок-файл ' . $lockPath);
        }

        try {
            if (!\flock($lockFh, \LOCK_EX)) {
                throw new \RuntimeException('Xfields::ensureNewsField: не удалось заблокировать ' . $lockPath);
            }

            // Читаем ТЕКУЩИЙ справочник под локом. Ошибку чтения не выдаём за «полей нет» — иначе
            // перезаписали бы файл всего сайта одной строкой (тихая потеря). Нет файла = пустой справочник.
            $raw = '';
            if (\is_file($path)) {
                $raw = \file_get_contents($path);
                if ($raw === false) {
                    throw new \RuntimeException('Xfields::ensureNewsField: не удалось прочитать ' . $path);
                }
            }

            // Ищем строку нашего поля под локом (TOCTOU-safe): имя = первая колонка, де-эскейп. Разбиваем
            // с СОХРАНЕНИЕМ разделителей (PREG_SPLIT_DELIM_CAPTURE): чётные части — содержимое строк,
            // нечётные — их концы (\r\n/\r/\n). Так правка одной подписи не переписывает концы строк и
            // содержимое остальных полей — файл меняется хирургически, ровно в одной колонке одной строки.
            $parts = ($raw === '') ? [] : \preg_split('/(\r\n|\r|\n)/', $raw, -1, \PREG_SPLIT_DELIM_CAPTURE);
            $targetPart = -1;
            for ($i = 0, $n = \count($parts); $i < $n; $i += 2) {
                $content = \trim($parts[$i], "\t\n\r\0\x0B");
                if ($content === '') {
                    continue;
                }
                $first = \explode('|', $content)[0];
                $first = \str_replace(['&#124;', '__NEWL__'], ['|', "\r\n"], $first);
                $first = \html_entity_decode($first, \ENT_QUOTES, $charset);
                if ($first === $name) {
                    $targetPart = $i;
                    break;
                }
            }

            if ($targetPart !== -1) {
                // Поле есть — решаем, переписать ли подпись. Колонки уже в хранимом (эскейпнутом) виде;
                // htmlspecialchars посимвольный, а реальные | внутри значений заменены на &#124;, поэтому
                // единственные литеральные | в строке — разделители: explode даёт ровно колонки. Режем
                // ТОЧНЫЕ байты строки (без trim), чтобы сборка вернула её 1:1, кроме колонки подписи.
                $segments = \explode('|', $parts[$targetPart]);
                $curTitleRaw = $segments[1] ?? '';
                $curTitle = \html_entity_decode(
                    \str_replace(['&#124;', '__NEWL__'], ['|', "\r\n"], $curTitleRaw),
                    \ENT_QUOTES,
                    $charset
                );

                if ($curTitle === $wantTitle) {
                    return ''; // подпись уже актуальна — no-op
                }
                if (!self::isModuleGeneratedTitle($curTitle)) {
                    return ''; // владелец задал свою подпись — модуль её не трогает
                }

                // Кодируем новую подпись как ОДНУ колонку тем же эскейпом, что и при создании, и вставляем
                // на место колонки [1]; остальные 30 колонок и все прочие строки остаются прежними байтами.
                $encTitle = \str_replace(['|', "\r\n", "\r", "\n"], ['&#124;', '__NEWL__', '__NEWL__', '__NEWL__'], $wantTitle);
                $encTitle = \htmlspecialchars($encTitle, \ENT_QUOTES, $charset);
                $encTitle = \str_replace('&amp;#124;', '&#124;', $encTitle);
                if (($segments[1] ?? '') === $encTitle) {
                    return ''; // байтово уже то же самое (подстраховка)
                }
                $segments[1] = $encTitle;
                $parts[$targetPart] = \implode('|', $segments);
                self::atomicWrite($path, \implode('', $parts));

                return 'updated';
            }

            // Поля нет — создаём эталонную строку textarea/text-поля DLE (31 колонка): [5]=1 необязательное,
            // [7]=0 без визуального редактора, [8]=1 безопасный режим (без BB/HTML). Остальные флаги — 0.
            $cols = \array_fill(0, 31, '');
            $cols[0] = $name;
            $cols[1] = $wantTitle;
            $cols[3] = $type;
            $cols[5] = '1';
            $cols[6] = '0';
            $cols[7] = '0';
            $cols[8] = '1';
            $cols[11] = '0';
            $cols[12] = '0';
            $cols[28] = '0';
            $cols[30] = '0';

            // Кодируем строку 1:1 как xfieldssave() DLE: | и ЛЮБОЙ перевод строки (\r\n, \r, одинокий \n)
            // внутри значения → &#124;/__NEWL__ (одинокий \n тоже — иначе он расщепит запись на две
            // строки при чтении через explode), затем htmlspecialchars всей строки и откат
            // &amp;#124; → &#124; (иначе двойной эскейп).
            $parts = [];
            foreach ($cols as $c) {
                $parts[] = \str_replace(['|', "\r\n", "\r", "\n"], ['&#124;', '__NEWL__', '__NEWL__', '__NEWL__'], (string) $c);
            }
            $newLine = \implode('|', $parts);
            $newLine = \htmlspecialchars($newLine, \ENT_QUOTES, $charset);
            $newLine = \str_replace('&amp;#124;', '&#124;', $newLine);

            $tail = \rtrim($raw, "\r\n");
            self::atomicWrite($path, ($tail === '' ? '' : $tail . "\r\n") . $newLine . "\r\n");

            return 'created';
        } finally {
            \flock($lockFh, \LOCK_UN);
            \fclose($lockFh);
        }
    }

    /**
     * Подпись доп-поля сгенерирована модулем (значит, её можно переписать на текущую, а устаревшее поле —
     * удалить) — строго по нашему префиксу «ПоискКино»/«(ПоискКино». Модуль ВСЕГДА заводит поле с непустой
     * подписью (`ensureNewsField`: при пустой подписи подставляет имя поля), поэтому наше поле не может
     * иметь пустую подпись. Значит пустая подпись = поле, у которого владелец вручную стёр название в
     * родном редакторе «Доп. поля» DLE → это НЕ наша подпись: возвращаем false (иначе removeObsoleteFields
     * молча удалил бы поле владельца вместе с его данными). Подпись, заданную владельцем (без префикса),
     * модуль не трогает и тем более не удаляет.
     */
    private static function isModuleGeneratedTitle(string $title): bool
    {
        return \preg_match('/^\(?\s*ПоискКино/u', \trim($title)) === 1;
    }

    /**
     * Атомарная замена $path содержимым $content: пишем во временный файл в том же каталоге и rename()
     * поверх. Частичную запись (переполнение диска/квоты) ловим сравнением с длиной — усечённый файл НЕ
     * уходит в rename (тихая порча). Права исходного файла сохраняем (tempnam создаёт 0600). fsync — для
     * durability на PHP 8.1+; на 7.4 функции нет, целостность держит сам rename. Звать только под flock.
     */
    private static function atomicWrite(string $path, string $content): void
    {
        $dir = \dirname($path);
        $tmp = @\tempnam($dir, 'pkxf_');
        if ($tmp === false) {
            throw new \RuntimeException('Xfields::atomicWrite: не удалось создать временный файл в ' . $dir);
        }
        $wfh = @\fopen($tmp, 'wb');
        if ($wfh === false) {
            @\unlink($tmp);
            throw new \RuntimeException('Xfields::atomicWrite: не удалось открыть временный файл');
        }
        // Полнота записи — по ВСЕЙ цепочке сброса, а не только по возврату fwrite. На ФС с отложенным
        // выделением блоков (ext4/XFS) и на сетевых ФС fwrite кладёт данные в буфер и честно возвращает
        // strlen, а реальный ENOSPC/квота вскрываются лишь на fflush (буфер PHP → write()), fsync (→
        // носитель) или fclose. Любой провал = усечённый временный файл — его НЕЛЬЗЯ rename поверх боевого
        // справочника (иначе тихо портим доп-поля всего сайта, а не только наше поле).
        $written = \fwrite($wfh, $content);
        $ok = ($written !== false && $written === \strlen($content));
        if ($ok && !\fflush($wfh)) {
            $ok = false;
        }
        if ($ok && \function_exists('fsync') && !@\fsync($wfh)) {
            $ok = false; // durability на PHP 8.1+; на 7.4 функции нет — целостность держит сам rename
        }
        // fclose закрываем ВСЕГДА (иначе течёт дескриптор), но и его провал — признак неполной записи.
        if (!\fclose($wfh)) {
            $ok = false;
        }
        if (!$ok) {
            @\unlink($tmp);
            throw new \RuntimeException('Xfields::atomicWrite: неполная запись во временный файл (диск/квота?)');
        }

        if (\is_file($path)) {
            $perms = @\fileperms($path);
            if ($perms !== false) {
                @\chmod($tmp, $perms & 0777);
            }
        }

        if (!@\rename($tmp, $path)) {
            @\unlink($tmp);
            throw new \RuntimeException('Xfields::atomicWrite: не удалось заменить ' . $path);
        }
    }

    /**
     * Удаляет из engine/data/xfields.txt устаревшие доп-поля модуля, которые прежние версии заводили, а
     * текущая больше не использует (nav-списки ссылок сезонов/серий: навигация стала ДИНАМИЧЕСКОЙ и строится
     * на show.full из таблицы связей — хранить списки не нужно). Удаляем строку поля ТОЛЬКО если её подпись
     * сгенерирована модулем (isModuleGeneratedTitle) — поле, переименованное/присвоенное владельцем своей
     * подписью, НЕ трогаем (канон «поле владельца модуль не переписывает» — тем более не удаляет). Пишем
     * АТОМАРНО (temp + rename) под тем же локом, что и ensureNewsField, вырезая ровно строку(и) поля и их
     * концы — остальные поля справочника остаются прежними байтами. DLE 19+ хранит определения в
     * xfields.json — модуль их не переписывает; сообщаем про реально висящие устаревшие поля в errors
     * (не притворяемся, что удалили, и не молчим), см. gate в начале метода.
     *
     * @param array $names Имена устаревших полей (config['obsolete_fields'])
     * @return array ['removed'=>[имена], 'errors'=>[имя=>текст]]
     */
    public static function removeObsoleteFields(array $names): array
    {
        $targets = [];
        foreach ($names as $n) {
            $n = \trim((string) $n);
            if ($n !== '') {
                $targets[$n] = true;
            }
        }
        if (empty($targets)) {
            return ['removed' => [], 'errors' => []];
        }

        if (!\defined('ENGINE_DIR')) {
            throw new \RuntimeException('Xfields::removeObsoleteFields: ENGINE_DIR не определён — модуль вне DLE');
        }
        if (self::isNewXfieldsFormat()) {
            // DLE 19+: определения — в engine/data/xfields.json, модуль их читает, но не переписывает
            // (как и референс-модуль; ручная сборка json-поля рискует испортить весь справочник сайта).
            // Наши устаревшие поля туда попасть не могли (прошлые версии в json не писали), поэтому
            // сообщаем ТОЛЬКО про реально висящие с нашей подписью — без ложных ошибок и без тихого пропуска.
            $titles = [];
            foreach (self::definitions() as $def) {
                if (isset($def[0])) {
                    $titles[(string) $def[0]] = isset($def[1]) ? (string) $def[1] : '';
                }
            }
            $errors = [];
            foreach ($targets as $n => $_) {
                if (isset($titles[$n]) && self::isModuleGeneratedTitle($titles[$n])) {
                    $errors[$n] = 'устаревшее доп-поле «' . $n . '» на DLE 19+ модуль автоматически не удаляет — удалите его вручную в админке DLE → «Дополнительные поля»';
                }
            }

            return ['removed' => [], 'errors' => $errors];
        }

        $path = ENGINE_DIR . '/data/xfields.txt';
        if (!\is_file($path)) {
            return ['removed' => [], 'errors' => []]; // справочника нет — удалять нечего
        }
        $charset = self::charset();

        $lockPath = __DIR__ . '/../data/xfields.lock';
        $lockFh = @\fopen($lockPath, 'c');
        if ($lockFh === false) {
            throw new \RuntimeException('Xfields::removeObsoleteFields: не удалось открыть лок-файл ' . $lockPath);
        }

        try {
            if (!\flock($lockFh, \LOCK_EX)) {
                throw new \RuntimeException('Xfields::removeObsoleteFields: не удалось заблокировать ' . $lockPath);
            }

            $raw = \file_get_contents($path);
            if ($raw === false) {
                throw new \RuntimeException('Xfields::removeObsoleteFields: не удалось прочитать ' . $path);
            }
            if ($raw === '') {
                return ['removed' => [], 'errors' => []];
            }

            // Разбиваем с СОХРАНЕНИЕМ концов строк (как в ensureNewsField): чётные части — содержимое строк,
            // нечётные — их концы. Строку удаляемого поля пропускаем вместе с её концом; прочие переносим 1:1.
            $parts = \preg_split('/(\r\n|\r|\n)/', $raw, -1, \PREG_SPLIT_DELIM_CAPTURE);
            $kept = [];
            $removed = [];
            for ($i = 0, $count = \count($parts); $i < $count; $i += 2) {
                $content = $parts[$i];
                $hasDelim = isset($parts[$i + 1]);
                if (\trim($content, "\t\n\r\0\x0B") === '') {
                    $kept[] = $content; // пустая строка — не наша, сохраняем как есть
                    if ($hasDelim) {
                        $kept[] = $parts[$i + 1];
                    }
                    continue;
                }

                $segments = \explode('|', $content);
                $first = \html_entity_decode(
                    \str_replace(['&#124;', '__NEWL__'], ['|', "\r\n"], $segments[0]),
                    \ENT_QUOTES,
                    $charset
                );
                if (isset($targets[$first])) {
                    $curTitle = \html_entity_decode(
                        \str_replace(['&#124;', '__NEWL__'], ['|', "\r\n"], $segments[1] ?? ''),
                        \ENT_QUOTES,
                        $charset
                    );
                    if (self::isModuleGeneratedTitle($curTitle)) {
                        $removed[] = $first; // удаляем: пропускаем и строку, и её конец
                        continue;
                    }
                    // подпись владельца — поле не наше, оставляем нетронутым
                }

                $kept[] = $content;
                if ($hasDelim) {
                    $kept[] = $parts[$i + 1];
                }
            }

            if (!empty($removed)) {
                self::atomicWrite($path, \implode('', $kept));
            }

            return ['removed' => $removed, 'errors' => []];
        } finally {
            \flock($lockFh, \LOCK_UN);
            \fclose($lockFh);
        }
    }

    /**
     * Заводит ID-поля связи (id_kp_field/id_season_field/id_episode_field, тип text, §8.5) — чтобы
     * идентификатор писался в сам пост и «Синхронизировать связи» пересобрал связи из постов. Пустое
     * имя = пропуск.
     */
    public static function ensureConfiguredIdFields(array $config): array
    {
        return self::ensureFieldList([
            [(string) ($config['id_kp_field'] ?? ''), (string) ($config['id_kp_field_title'] ?? ''), 'text'],
            [(string) ($config['id_season_field'] ?? ''), (string) ($config['id_season_field_title'] ?? ''), 'text'],
            [(string) ($config['id_episode_field'] ?? ''), (string) ($config['id_episode_field_title'] ?? ''), 'text'],
        ]);
    }

    /**
     * Дешёвый идемпотентный гейт «поля модуля всегда на месте И с текущей подписью, а устаревшие поля
     * вычищены»: зовётся на КАЖДОМ заходе в редактор новости и в админку модуля, чтобы ID-поля были в форме
     * без ручного импорта. Быстрый путь — один разбор справочника БЕЗ лока: все управляемые поля на месте и
     * с актуальной подписью И ни одного устаревшего поля с нашей подписью → no-op. Не хватает поля ИЛИ у
     * поля наша устаревшая подпись (осталась от прошлой версии модуля) ИЛИ висит устаревшее поле
     * (config['obsolete_fields']) с нашей подписью → полный ensureConfiguredFields (под flock), который
     * заведёт/перепишет/удалит. Так старый «мусор» в доп-полях вычищается сам при первом заходе после
     * обновления модуля, а не только на свежих установках. Чужую (не нашу) подпись гейт игнорирует —
     * незачем дёргать лок ради поля, которое всё равно не тронем. Возвращает
     * ['created','updated','removed','errors'] (при no-op — пустые).
     */
    public static function ensureConfiguredFieldsIfMissing(array $config): array
    {
        $noop = ['created' => [], 'updated' => [], 'removed' => [], 'errors' => []];

        $wanted = self::configuredFieldTitles($config);
        $obsolete = [];
        foreach ((array) ($config['obsolete_fields'] ?? []) as $o) {
            $o = \trim((string) $o);
            if ($o !== '') {
                $obsolete[$o] = true;
            }
        }
        if (empty($wanted) && empty($obsolete)) {
            return $noop;
        }

        $existing = [];
        foreach (self::definitions() as $def) {
            if (\is_array($def) && isset($def[0]) && (string) $def[0] !== '') {
                $existing[(string) $def[0]] = isset($def[1]) ? (string) $def[1] : '';
            }
        }

        // Не хватает управляемого поля ИЛИ у поля наша устаревшая подпись → полный проход под локом.
        foreach ($wanted as $name => $wantTitle) {
            if (!\array_key_exists($name, $existing)) {
                return self::ensureConfiguredFields($config);
            }
            $curTitle = $existing[$name];
            if ($curTitle !== $wantTitle && self::isModuleGeneratedTitle($curTitle)) {
                return self::ensureConfiguredFields($config);
            }
        }

        // Устаревшее поле прошлой версии всё ещё висит с нашей подписью → полный проход его удалит.
        foreach ($obsolete as $name => $_) {
            if (\array_key_exists($name, $existing) && self::isModuleGeneratedTitle($existing[$name])) {
                return self::ensureConfiguredFields($config);
            }
        }

        return $noop;
    }

    /** Управляемые модулем доп-поля (ID-поля связи) из конфига как [имя => нужная подпись]; пустые имена отброшены. */
    private static function configuredFieldTitles(array $config): array
    {
        $map = [];
        $pairs = [
            ['id_kp_field', 'id_kp_field_title'],
            ['id_season_field', 'id_season_field_title'],
            ['id_episode_field', 'id_episode_field_title'],
        ];
        foreach ($pairs as $pair) {
            $name = \trim((string) ($config[$pair[0]] ?? ''));
            if ($name === '') {
                continue;
            }
            $title = (string) ($config[$pair[1]] ?? '');
            $map[$name] = $title !== '' ? $title : $name;
        }

        return $map;
    }

    /**
     * Заводит управляемые модулем доп-поля (ID-поля связи §8.5), переписывает свои устаревшие подписи И
     * удаляет устаревшие поля прошлых версий (config['obsolete_fields'] — nav-списки ссылок, навигация
     * стала динамической) — зовётся при сохранении настроек и на шаге 0 импорта. Возвращает
     * ['created'=>[имена], 'updated'=>[имена], 'removed'=>[имена], 'errors'=>[имя=>текст]] — вызывающий
     * логирует/показывает.
     */
    public static function ensureConfiguredFields(array $config): array
    {
        $id = self::ensureConfiguredIdFields($config);

        // removeObsoleteFields может бросить (flock/чтение xfields.txt) — не даём исключению выйти наружу:
        // вызывающие (в т.ч. хук редактора новости) ждут массив с 'errors', а не фатал. Сбой удаления —
        // это ошибка в отчёте, не падение страницы.
        $errors = $id['errors'];
        $removed = [];
        try {
            $obsolete = self::removeObsoleteFields((array) ($config['obsolete_fields'] ?? []));
            $removed = $obsolete['removed'];
            // Ключи обоих массивов — имена полей; при совпадении имени (id-поле названо как устаревшее)
            // НЕ теряем ни одну причину: '+' сохранил бы только левую, поэтому склеиваем сообщения.
            foreach ($obsolete['errors'] as $name => $msg) {
                $errors[$name] = isset($errors[$name]) ? $errors[$name] . '; ' . $msg : $msg;
            }
        } catch (\Throwable $e) {
            $errors['obsolete_fields'] = $e->getMessage();
        }

        return [
            'created' => $id['created'],
            'updated' => $id['updated'],
            'removed' => $removed,
            'errors' => $errors,
        ];
    }

    /**
     * Заводит список доп-полей `[[name, title, type], ...]` и переписывает свои устаревшие подписи. Пустое
     * имя пропускаем (связка не пишется). Ошибку не глушим — собираем в errors[имя]=текст (напр. DLE 19+,
     * где модуль поле не создаёт). Актуальное поле или чужая подпись — no-op. Возвращает
     * ['created','updated','errors'].
     */
    private static function ensureFieldList(array $fields): array
    {
        $created = [];
        $updated = [];
        $errors = [];

        foreach ($fields as $field) {
            $name = \trim((string) ($field[0] ?? ''));
            if ($name === '') {
                continue;
            }
            $title = (string) ($field[1] ?? '');
            $type = (string) ($field[2] ?? 'textarea');
            try {
                $status = self::ensureNewsField($name, $title !== '' ? $title : $name, $type);
                if ($status === 'created') {
                    $created[] = $name;
                } elseif ($status === 'updated') {
                    $updated[] = $name;
                }
            } catch (\Throwable $e) {
                $errors[$name] = $e->getMessage();
            }
        }

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    /** Кодировка сайта из глобального DLE $config (дефолт utf-8) — для (де)эскейпа значений xfields. */
    private static function charset(): string
    {
        global $config;

        return isset($config['charset']) && $config['charset'] !== '' ? (string) $config['charset'] : 'utf-8';
    }
}
