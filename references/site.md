# e-disclosure.ru: URL, антибот, API, разметка

Справка по устройству сайта. Обновлять при изменении разметки и API. Проверено живьём 2026-12-04.

## Антибот

Система «sp» (cookies `spid`, `spjs`, `spsc`, `spca`, `spcajs`, `rndcaptcha`; заглушка — `id_spinner`, `/exhkqyad`; captcha — `sp_rotated_captcha`, «Разверните картинку»).

| Способ | Результат 04.12.2026 |
|---|---|
| curl (с cookie прошедшей сессии и без; полные заголовки браузера; HTTP/2) | challenge-заглушка (460 КБ обфусцированного JS) |
| `curl_cffi` с имитацией Chrome 124/131 + cookie сессии | challenge |
| headless Chrome, полный UA | `Forbidden` |
| headless Chrome + stealth-флаги | captcha |
| headed Chrome под Xvfb (в т.ч. с аппаратным WebGL `--use-angle=gl-egl`) | captcha |
| headed Chrome под Xvfb/на рабочем столе + cookie прошедшей сессии в профиле | captcha при каждом новом запуске |
| Playwright `launchPersistentContext` на рабочем столе | captcha → человек проходит → контент |
| **Обычный Chrome на рабочем столе + remote-debugging** | captcha → человек проходит → **контент, дальше без проверок** |
| запросы мимо сетевого стека страницы (`context.request`, Node fetch) с cookie | 403 / challenge — другой отпечаток TLS |
| Wayback | копии — тоже заглушки |

Выводы: проверка нужна **на каждый запуск браузера**; cookies вне браузера и в другом запуске не работают; запросы идут только из страницы в открытом окне (`fetch` с того же origin). Поэтому `session.php --login` запускает обычный Chrome с `--remote-debugging-port` и профилем `~/.cache/e-disclosure-core/chrome-profile`, человек проходит проверку, окно остаётся открытым, а `browser.cjs` открывает вкладки через CDP и читает страницы/API из них. Chrome закрывается, когда пользователь закрывает последнее окно — `--check` отвечает `no-browser`.

## URL

| Что | URL |
|---|---|
| Главная + события дня | `/` |
| Поиск компаний | `/poisk-po-kompaniyam` (JS; API ниже) |
| Поиск по сообщениям | `/poisk-po-soobshheniyam` (POST `/search/newsfeed`, поля `query`, `branches`, `eventGroups`) — навыком не покрыт |
| Карточка эмитента | `/portal/company.aspx?id={id}` |
| Сообщение | `/portal/event.aspx?EventId={pseudoGUID}` (не `view/event.xhtml?rid=` — 404) |
| Раздел документов | `/portal/files.aspx?id={id}&type={N}` |
| Файл | `/portal/FileLoad.ashx?Fileid={N}` |
| Версия для печати | `/Event/Print?guid={guid}&source=Newsfeed` |

## API (изнутри страницы, `Accept: application/json`, `X-Requested-With: XMLHttpRequest`)

- `POST /api/search/companies` — поля формы поиска: `textfield`, `query`, `radReg=FederalDistricts`, `districtsCheckboxGroup=-1`, `regionsCheckboxGroup=-1`, `branchesCheckboxGroup=-1`, `lastPageSize`, `lastPageNumber`. Ответ: `{foundCompaniesList: [{id, name, district, region, branch, lastActivity, docCount}], pagingInfo: {totalItems, itemsPerPage, currentPage, totalPages}, allFoundCompanies, maxFoundCompaniesToShow: 400}`. Без обязательных полей — `400 {"errors":["E001"]}`. GET вместо POST отдаёт HTML.
- `GET /api/events/page?companyId={id}&year={YYYY}` — массив событий года: `[{eventName, pseudoGUID, pubDate, eventDate, isCorrectedByAnotherEvent, fileIconName, agency, companyID, companyName}]`. Время — МСК, `pubDate` с миллисекундами.
- `api/files/page` — не существует (404).

## Разметка

- **Карточка**: `div.infoblock h2` — название; `div#cont_wrap.company-table` — `tr > td.field-name + td` (полное наименование, ИНН, ОГРН, адрес, руководитель); блок `Сведения о регистраторе` — текстом; разделы — `a[href*="files.aspx?id=…&type=N"]`.
- **Сообщение**: `event-id="{guid}"`; `span.date` — дата публикации; `код сообщeния:&nbsp;{code}`; `h2` — эмитент; `h4` — тип; `div#cont_wrap` — текст (`white-space: pre-wrap`), вложения — `a[href*="FileLoad.ashx?Fileid=N"]`.
- **Раздел документов**: группы `div.title_middle` (например, «Годовое общее собрание… по итогам 2023 года») → `table.files-table` с `th`-заголовками (мягкие переносы `&shy;` в заголовках) и строками: `td.type-cell`, ячейки, `a.file-link` (`FileLoad.ashx?Fileid=N`, текст «zip, 11 МБ»). Между группами — `div.pagingblock`.
- **Главная**: события дня — `a[href*="/portal/event.aspx?EventId="]`, дубли (название + эмитент) — дедупликация по `EventId`.

## Типы разделов документов

1 Устав и внутренние документы · 2 Годовая · 3 Бухгалтерская (финансовая) · 4 Консолидированная · 5 Отчеты эмитента · 6 Аффилированные лица · 7 Эмиссионные документы · 10 Прочие документы · 15 Уведомления ПАО · 16 Собрания акционеров · 18 Документы по ст. 91 ФЗ об АО. У эмитента могут быть не все — `documents.php --list`.

## Ловушки

- **PHP 8.5.12 (собственный PCRE2 10.47)**: шаблон вида `([^x]*(B)` — группа, затем отрицательный класс с `*`, затем вложенная группа — даёт «Internal error» (системный PCRE2 компилирует). Не писать `]*(`: внутреннюю группу заменять на `[0-9]+` и извлекать из общего захвата.
- `exec()` в PHP обрезает строку stdout около 73 КБ — тело страницы передавать файлом (`--out`), не stdout.
- `--id` сообщения начинается с дефиса: только `--id=-Cp4…` (парсер понимает `--key=value`).
- `event_date` — дата наступления факта; даты собрания/фиксации — в тексте (поля «2.6», «2.7», «3.»).
- Сайт и API отдают МСК; `pub_date` уже в МСК, без смещения.
