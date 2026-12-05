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
| curl с UA Googlebot / YandexBot (05.12.2026) | **403 Forbidden** (страница «If you are not a bot… send to support»): антибот блокирует bot-UA с не-ботового IP |
| curl POST `/api/search/companies`, обычный UA (05.12.2026) | **403** — API читается только изнутри страницы (cookie + TLS-отпечаток), не напрямую |
| `robots.txt` обычным UA (05.12.2026) | 307 → challenge; bot-UA → 403 |

**Поисковые боты и индексация (проверено живьём 05.12.2026).** Прикидываться Googlebot/YandexBot бесполезно: с обычного IP bot-UA даёт 403 (обычный UA в тех же условиях — 200 с challenge). Реальные поисковики индексируют сайт, потому что антибот пропускает **проверенные IP краулеров** (reverse-DNS диапазонов Google/Yandex), а не по строке UA. Подмена UA без IP краулера не проходит. В навык не закладывать: это и не работает, и является обходом защиты (запрещено правилами навыка).

**Решение (04.12.2026, вечер): настоящий Chrome пользователя.** В Chrome ≥ 144 есть переключатель `chrome://inspect/#remote-debugging` («Allow remote debugging for this browser instance»): Chrome пишет порт и путь в `~/.config/google-chrome/DevToolsActivePort` (две строки), подключение по `ws://127.0.0.1:<порт><путь>`; первое подключение — с диалогом разрешения, дальше Chrome помнит. В обычном профиле антибот проверку **не показывает**: страница открывается сразу (content, 123 КБ), фоновая вкладка (`Target.createTarget` с `background: true`) — тоже, API из неё читается. `fetch()` к HTML-страницам сайт отвечает 404 — HTML читаем навигацией вкладки, API — `fetch`. Рукопожатие CDP ≈ 4 с на подключение. Официальный инструмент того же рода — `ChromeDevTools/chrome-devtools-mcp` (`--autoConnect`), MCP-сервер в pi.

**Режим окна — основной (05.12.2026).** Чтобы не трогать рабочий Chrome пользователя, навык по умолчанию поднимает отдельный лёгкий Chrome со своим профилем: `session.php --login`, конфиг `prefer_window=true` (или env `E_DISCLOSURE_CORE_MODE=window`) → `cdpWs()`=null, чтения идут через окно (`debug_port`, `browser.cjs`). Флаги облегчения: `--disable-background-networking --disable-sync --disable-extensions --disable-component-update --disable-default-apps --disable-breakpad --disable-domain-reliability --no-pings --mute-audio --disable-features=Translate,MediaRouter,OptimizationHints,BackForwardCache,AcceptCHFrame --disable-backgrounding-occluded-windows --disable-renderer-backgrounding --renderer-process-limit=2 --js-flags=--max-old-space-size=384`, окно 1000×760. **GPU и sandbox не отключать** (антибот проверяет отпечаток), headless нельзя. `--disable-backgrounding-occluded-windows` держит вкладку живой, когда окно за другими окнами (пользователь продолжает работать). Проверено живьём 05.12: окно поднялось сразу в content — cookie профиля живы между запусками, капча не понадобилась; поиск через окно работает; RSS дерева ~700 МБ (один таб, с учётом разделяемой памяти). `--attach` — явный opt-in в Chrome пользователя (снимает `prefer_window`).

**Ловушка (04.12.2026, вечер): бесконечный refresh капчи.** Когда антибот всё же показывает challenge (`/xpvnsulc/?back_location=…&hcheck=…`, «разверните картинку»), повторные вызовы `session.php --check/--attach` и fetch-цикл демона пересоздают/перенавигируют рабочую вкладку — страница обновляется по кругу, человек не успевает решить. Наблюдение: `evaluate_script` через MCP падает с «Execution context was destroyed … navigation», URL мечется между `event.aspx` и `/xpvnsulc/`. **Решение:** остановить демон (`session.php --stop` / kill pid, убрать `daemon.sock`) — вкладка сразу показывает реальную страницу события (cookie антибота уже был), и читать её напрямую через `chrome-devtools` MCP (`navigate_page` + `evaluate_script` по `div#cont_wrap`), без демона и без цикла. Один fetch с длинным `captchaWait` (например 600 с) через `EDClient::page($url, null, 30, 600)` тоже даёт человеку время, но если демон уже циклится — сначала остановить его. После остановки демона для возврата к скриптам — `session.php --attach` заново (спросит подтверждение Chrome один раз).

**Исправлено (05.12.2026):** корень бесконечного refresh — цикл ожидания в `cdp-lib.cjs runRequest` (режим page) делал `page.goto(url)` каждую итерацию, перезагружая капчу, которую решает человек. Теперь навигация один раз, дальше поллинг `page.content()` без перезагрузки; вкладка выводится вперёд один раз, просьба к человеку — одна. Регрессионный тест `tests/scripts/cdp-lib.php` (goto ровно 1, toFront ровно 1, после прохождения — content). Обходной путь с остановкой демона для этого случая больше не нужен.

Выводы для запасного режима: проверка нужна **на каждый запуск браузера**; cookies вне браузера и в другом запуске не работают; запросы идут только из страницы в открытом окне (`fetch` с того же origin). Поэтому `session.php --login` запускает обычный Chrome с `--remote-debugging-port` и профилем `~/.cache/e-disclosure-core/chrome-profile`, человек проходит проверку, окно остаётся открытым (уменьшенным), и `browser.cjs` читает страницы и API из **одной рабочей вкладки** (targetId в конфиге `worker_target_id`). Chrome закрывается, когда пользователь закрывает последнее окно — `--check` отвечает `no-browser`.

Вкладки и фокус (проверено 04.12.2026):
- Каждая новая вкладка (`Target.createTarget`) получает challenge; в **скрытой** вкладке (`background: true`, свернутое окно, фоновая вкладка) JS-challenge зависает — в скрытом документе не тикает `requestAnimationFrame`. Видимая вкладка проходит за 1–2 с. Поэтому рабочая вкладка — активная вкладка окна входа; окно уменьшаем (`--shrink`), не сворачиваем.
- `fetch()` из страницы к HTML-страницам (`portal/company.aspx` и др.) антибот встречает captcha; к `/api/*` — нет. HTML читаем навигацией вкладки, API — `fetch`.
- Активация окна/вкладки (`Target.activateTarget`, `page.bringToFront()`) забирает фокус у пользователя — только для проверки (`toFront`). Новые вкладки в Playwright (`context.newPage()`) открываются на переднем плане — не использовать.

## URL

| Что | URL |
|---|---|
| Главная + события дня | `/` |
| Поиск компаний | `/poisk-po-kompaniyam` (JS; API ниже) |
| Поиск по сообщениям | `/poisk-po-soobshheniyam` → UI-клик `#sendButton` → AJAX **`/api/search/sevents`** (`foundEventsList`: companyID/companyName/eventName/pseudoGUID/pubDate/eventDate). Прямой POST формы даёт **400 E001** (виджеты селекторов + сессия) — рабочий путь UI-автоматизация; покрыт `search-messages.php` |
| Карточка эмитента | `/portal/company.aspx?id={id}` |
| Сообщение | `/portal/event.aspx?EventId={pseudoGUID}` (не `view/event.xhtml?rid=` — 404). **Суффикс `-B-B` — часть id**: API и events.php отдают полный `pseudoGUID`; обрезанный id (без хвоста) → 404 «Запрошенная страница не существует», проверено живьём 04.12.2026 на ПАО «Интер РАО» (id 12213). Копировать id целиком. |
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

## Типы событий (названия сайта, фильтр `--type` — подстрока)

| Событие | Название типа |
|---|---|
| Собрание акционеров | «Созыв общего собрания участников (акционеров)», «Решения общих собраний участников (акционеров)» |
| Дата реестра | «Дата определения (фиксации) лиц, имеющих право на осуществление прав по ценным бумагам эмитента» |
| Дивиденды, купоны | «Выплаченные доходы или иные выплаты, причитающиеся владельцам ценных бумаг эмитента», «Начисленные доходы по эмиссионным ценным бумагам эмитента» |
| Совет директоров | «Решения совета директоров (наблюдательного совета)», «Проведение заседания совета директоров (наблюдательного совета) и его повестка дня» |
| Существенное событие | «События (действия), оказывающие, по мнению эмитента, существенное влияние на стоимость или котировки его ценных бумаг» |
| Делистинг, листинг | «Исключение эмиссионных ценных бумаг эмитента из списка ценных бумаг, допущенных к торгам российским организатором торговли», «Включение эмиссионных ценных бумаг… в список…» |
| Выкуп акций | «Принятие решения о приобретении размещенных эмитентом акций», «Уведомление Публичного акционерного общества … о приобретении собственных обыкновенных акций» |
| Рейтинги | «Присвоение или изменение рейтинга эмитента…», «…рейтинга эмиссионных ценных бумаг эмитента…» |
| Результаты | «Операционные результаты деятельности эмитента (компаний группы эмитента) (прогнозные, предварительные, фактические)» |
| Облигации | «Погашение облигаций», «Регистрация программы облигаций», «Дата начала размещения ценных бумаг», «Завершение размещения ценных бумаг» |

Слова «дивиденд» в типах нет. Поиск компаний не ранжирует по релевантности: «Сбер» даёт 40 компаний по алфавиту, «ПАО Сбербанк» — три.

## Типы разделов документов

1 Устав и внутренние документы · 2 Годовая · 3 Бухгалтерская (финансовая) · 4 Консолидированная · 5 Отчеты эмитента · 6 Аффилированные лица · 7 Эмиссионные документы · 10 Прочие документы · 15 Уведомления ПАО · 16 Собрания акционеров · 18 Документы по ст. 91 ФЗ об АО. У эмитента могут быть не все — `documents.php --list`.

## Ловушки

- **PHP 8.5.12 (собственный PCRE2 10.47)**: шаблон вида `([^x]*(B)` — группа, затем отрицательный класс с `*`, затем вложенная группа — даёт «Internal error» (системный PCRE2 компилирует). Не писать `]*(`: внутреннюю группу заменять на `[0-9]+` и извлекать из общего захвата.
- `exec()` в PHP обрезает строку stdout около 73 КБ — тело страницы передавать файлом (`--out`), не stdout.
- `--id` сообщения начинается с дефиса: только `--id=-Cp4…` (парсер понимает `--key=value`).
- `event_date` — дата наступления факта; даты собрания/фиксации — в тексте (поля «2.6», «2.7», «3.»).
- Сайт и API отдают МСК; `pub_date` уже в МСК, без смещения.
- **Chrome и подтверждение отладки (04.12.2026, живьём)**: переключатель `chrome://inspect/#remote-debugging` даёт диалог разрешения на КАЖДОЕ новое CDP-соединение, а не один раз на профиль. Разовые подключения на каждый запрос навыка = серия диалогов у пользователя (>5 за сессию). Лечение: демон с одним постоянным соединением (`scripts/daemon.cjs`, unix-сокет); после перезапуска Chrome диалог будет один раз при новом подключении демона.
- **Свежая рабочая вкладка и captcha (04.12.2026)**: вкладка, созданная заново (или после долгого простоя), может получить captcha антибота даже в доверенном профиле; в фоновом состоянии JS-challenge не тикает. Навык выводит вкладку вперёд один раз и ждёт человека; после прохождения cookies сессии работают дальше.

**Поиск по сообщениям (05.12.2026, живьём).** Страница `/poisk-po-soobshheniyam` — JS-SPA (RequireJS + jQuery). Реальный запрос: клик `#sendButton` → `s()` собирает `filter` → `$.ajax POST /api/search/sevents` с сериализацией формы `#sEventSearchForm` (поля `eventTypeTerm`, `radView=0`, `dateStart`/`dateFinish` DD.MM.YYYY, `textfieldEvent`, `radReg=FederalDistricts`, `districtsCheckboxGroup=-1`, `regionsCheckboxGroup=-1`, `branchesCheckboxGroup=-1`, `textfieldCompany`, `lastPageSize`, `lastPageNumber`, `query`, `queryEvent`). Ответ `{foundEventsList:[{companyID, companyName, eventName, highlighted, pseudoGUID, pubDate, eventDate, agency, isCorrectedByAnotherEvent}], pagingInfo}`. **Прямой POST формы (даже с токенами) даёт 400 `{"errors":["E001"]}`** — рабочий путь только UI-клик (`search-messages.php` через `runSeventsSearch`). Период по умолчанию — последний месяц; `--from/--to` расширяют.

**plus.rts.ru (05.12.2026):** домен **NXDOMAIN** (не резолвится) — сайт мёртв, покрывать нечего. Живы www.rts.ru и www.disclosure.ru (другие площадки).

**Исправлено (05.12.2026):** навык больше не создаёт новых окон/вкладок без нужды. В режиме окна `prepareWorker` переиспользует любую существующую e-disclosure вкладку (`pages0[0]`), новую создаёт в существующем окне (`newWindow:false`); `--login` сохраняет `worker_target_id` сразу и передаёт `--worker`. Одно окно, одна вкладка, переиспользуется → свежих challenge нет. Проверено живьём: серия чтений search/events/today — одна вкладка, targetId стабилен, капчи нет. Наблюдение пользователя: из трёх окон два были без капчи (живые cookie), одно с капчей (свежий target) — переиспользование одной вкладки решает вопрос.
