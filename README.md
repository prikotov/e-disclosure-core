# e-disclosure-core

Навык для ИИ-агентов: чтение официальных корпоративных событий эмитентов с **e-disclosure.ru** — Центра раскрытия корпоративной информации Интерфакса, уполномоченного Банком России. Новости и форумы пересказывают; сайт эмитента и ЦРКИ — первоисточник: сообщение о существенном факте с датой публикации и кодом.

## Зачем

- Новость или форум говорят «выкуп по 710,20» — первоисточник нужен, чтобы цитировать с кодом сообщения и датой: цена, дата собрания, фиксация реестра, повестка.
- Агенту нужны предстоящие события по эмитенту: собрания, выплаты, оферты, делистинг — списком с датами.
- Нужны отчёт эмитента за период, устав, материалы собрания — файлы.
- Сайт закрыт антиботом: curl, headless Chrome и чужие cookie не работают. Навык знает единственный рабочий путь — окно Chrome, где человек один раз прошёл проверку.

## Что вы получите

После установки агент сможет:

- найти эмитента по названию и получить его код, ИНН, ОГРН, регистратор;
- вывести существенные факты эмитента за год с фильтром по типу и периоду;
- прочитать сообщение целиком с датой публикации, кодом и вложениями;
- листать разделы документов (устав, отчётность, собрания акционеров, ст. 91 ФЗ об АО) и скачивать файлы;
- читать ленту сообщений всех эмитентов за день.

## Зависимости

- PHP 8.1+ (ext-curl, ext-mbstring, ext-posix), без composer.
- Chrome пользователя (≥ 144) с включённой отладкой `chrome://inspect/#remote-debugging`, node и модуль `playwright`. Модуль ищется в `node_modules` проекта, затем в `~/.npm/_npx/*/node_modules`; задать явно — `E_DISCLOSURE_CORE_PLAYWRIGHT_MODULES`.
- Запасной режим: google-chrome/chromium и рабочий стол (`$DISPLAY`) — отдельное окно, проверку антибота проходит человек.
- Другие навыки не обязательны. Тикер → название эмитента дают `tinvest-core`/`moex-iss-core`.

## Установка

Каталог навыка — симлинком в `.agents/skills/` проекта:

```bash
ln -s /path/to/e-disclosure-core /path/to/project/.agents/skills/e-disclosure-core
```

Конфиг навыка — дотфайл в корне проекта (в `.gitignore`), пример — `.e-disclosure-core.config.example.json`:

```json
{
  "debug_port": 9335,
  "browser_pid": 12345,
  "user_agent": "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36",
  "session_profile": "/home/user/.cache/e-disclosure-core/chrome-profile",
  "worker_target_id": "54FAF51164F2262C7D8AA8000E8C4269",
  "saved_at": "2026-12-04 02:38:17 UTC"
}
```

Файл пишет `session.php --login`; права 0600. Секретов в нём нет: порт отладки локального Chrome и путь профиля. Профиль Chrome — `~/.cache/e-disclosure-core/chrome-profile` (env `E_DISCLOSURE_CORE_PROFILE`).

## Использование

```bash
# один раз: в Chrome включить chrome://inspect/#remote-debugging (Allow remote debugging), затем
php .agents/skills/e-disclosure-core/scripts/session.php --attach   # фоновая вкладка в твоем Chrome
php .agents/skills/e-disclosure-core/scripts/search.php --query "Группа ЛСР"
php .agents/skills/e-disclosure-core/scripts/events.php --id 4834 --year 2026 --type "собрани"
php .agents/skills/e-disclosure-core/scripts/event.php --id=-Cp4FhiDXEUCkbiptKEYX-Cg-B-B --out /path/to/project/data/e-disclosure/2026-12-04/egm.txt
php .agents/skills/e-disclosure-core/scripts/documents.php --id 4834 --type 5
php .agents/skills/e-disclosure-core/scripts/download.php --file-id 1946061 --out /path/to/project/data/e-disclosure/2026-12-04/report.zip
php .agents/skills/e-disclosure-core/scripts/session.php --check
```

Запросы пользователю, которые агент выполняет навыком: «подтверди по первоисточнику цену выкупа ЛСР», «когда собрание и фиксация реестра», «скачай отчёт эмитента за 1 полугодие», «что раскрыли сегодня».

## Конфиг и секреты

- `.e-disclosure-core.config.json` в корне проекта — порт открытого окна Chrome и путь профиля; пишет только `session.php`. В `.gitignore`, права 0600.
- `E_DISCLOSURE_CORE_CONFIG` — путь к конфигу; `E_DISCLOSURE_CDP_PORT` — порт окна без конфига; `E_DISCLOSURE_CORE_CHROME` — путь к Chrome.
- Токенов, паролей и ключей у навыка нет. Вход на сайт с логином не используется.

## Как устроено

```
e-disclosure-core/
├── SKILL.md              # агенту: когда и как читать сайт
├── scripts/
│   ├── session.php       # --attach / --check / --detach (Chrome пользователя); --login / --close (запасное окно)
│   ├── browser.cjs       # чтение страницы/API/файла через CDP из одной вкладки окна (node, playwright)
│   ├── search.php        # эмитенты по названию (api/search/companies)
│   ├── company.php       # карточка эмитента и разделы
│   ├── events.php        # события за год (api/events/page)
│   ├── event.php         # текст сообщения
│   ├── documents.php     # раздел документов
│   ├── download.php      # скачать файл
│   └── today.php         # лента событий дня
├── shared/EDClient.php   # конфиг, чтение через окно или curl, распознавание заглушек, парсеры
├── references/site.md    # антибот, URL, API, разметка, ловушки
└── tests/                # php tests/run.php: фикстуры живого сайта 2026-12-04
```

Антибот сайта не доверяет головным браузерам и запросам вне браузера, но доверяет обычному Chrome пользователя. Навык подключается к нему по CDP (отладка `chrome://inspect/#remote-debugging`), создаёт одну фоновую рабочую вкладку и читает из неё страницы (навигацией) и API (`fetch`) — без проверок, новых вкладок и смены фокуса. Скрипты — тонкие: `EDClient`-fetch → чистые функции разбора → JSON. Запасной режим — отдельное окно Chrome (`--login`), где проверку проходит человек.

## Правила

- Навык только читает. Вход с логином, подписки и платные сервисы сайта не использует.
- Навык трогает только свою рабочую вкладку в Chrome пользователя: другие вкладки не читает и не активирует. Отладку Chrome пользователь включает и выключает сам.
- Проверку антибота навык не разгадывает и не обходит; в обычном профиле она не появляется.
- Один источник — один навык: только e-disclosure.ru. Поиск по текстам сообщений всех эмитентов (`/poisk-po-soobshheniyam`) и вторая площадка раскрытия (plus.rts.ru) не покрыты.

## Лицензия

MIT.
