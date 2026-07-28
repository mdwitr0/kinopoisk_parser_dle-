# Локальный стенд: DLE 19 + MariaDB

Два стенда:
- **Чистый DLE 19** (этот файл) — установка с нуля через инсталлятор.
- **Реальный сайт** (DLE 16, боевые данные и доп.поля) — [REALSITE.md](REALSITE.md),
  быстрее всего для проверки маппинга/дизайна.

Модуль ходит в живой `api.poiskkino.dev` — нужен реальный API-ключ (бесплатный тариф).

## Подготовка

Распакуйте дистрибутив DLE 19 в `.dle-test/www` (каталог в .gitignore):

```bash
mkdir -p .dle-test/www
unzip /путь/к/dle19_0.zip -d .dle-test/www   # так, чтобы index.php лежал в корне www
```

## Запуск

```bash
docker compose -f docker-test/docker-compose.yml up -d --build
```

- Сайт: <http://localhost:58020> — пройдите установку DLE.
- БД для инсталлятора: host `db`, база `dle`, пользователь `dle`, пароль `dle`.

## Модуль

- Файлы модуля копируются из `Module/` в webroot **на каждом старте контейнера**
  (`docker compose restart web` после правок).
- Хуки и SQL ставятся один раз: админка DLE → Управление плагинами →
  загрузить `Module/poiskkino.xml`.
- Ключ API: админка → ПоискКино → Настройки.
