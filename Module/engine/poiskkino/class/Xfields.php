<?php
// Совместимость с DLE по допполям (xfields) для DLE 14–19 И DLE 2026.
// В DLE 2026 удалены глобальные функции xfieldsload()/xfieldsdataload() (допполя теперь через
// класс DLEXFields) — прямой вызов роняет модуль фаталом. Мы НЕ завязываемся на API DLEXFields:
// на старых DLE зовём родные функции, на новых — сами разбираем те же СТАБИЛЬНЫЕ форматы, которые
// модуль и так знает (engine/data/xfields.txt и колонку _post.xfields; NewsWriter::serializeXfields
// пишет ровно этот формат). Пустой/нечитаемый справочник на новых DLE не выдаём за «полей нет» —
// это разные вещи (канон: никаких тихих фолбэков); поломку окружения бросаем исключением.

namespace Poiskkino\Dle;

final class Xfields
{
    /**
     * Определения допполей сайта в формате xfieldsload(): [lineIdx => [0=>name, 1=>title, 2=>type, …]].
     * DLE 14–19 — родная xfieldsload(); DLE 2026 — собственный разбор engine/data/xfields.txt.
     */
    public static function definitions(): array
    {
        if (\function_exists('xfieldsload')) {
            $fields = \xfieldsload();

            return \is_array($fields) ? $fields : [];
        }

        return self::parseDefinitionsFile();
    }

    /**
     * Разбор значения колонки _post.xfields в [name => value] — формат xfieldsdataload().
     * DLE 14–19 — родная xfieldsdataload(); DLE 2026 — собственный разбор. Всегда массив (пустой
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
}
