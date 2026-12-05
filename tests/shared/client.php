<?php
/**
 * Офлайн-тесты e-disclosure-core: распознавание заглушек антибота, разбор карточки, события,
 * списка событий, раздела документов, главной — на фикстурах живого сайта (2026-12-04).
 * Сеть и браузер не трогают. Запуск: php tests/shared/client.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require dirname(__DIR__, 2) . '/shared/EDClient.php';

$fx = static fn(string $n): string => (string)file_get_contents(dirname(__DIR__, 2) . '/tests/fixtures/' . $n);
$json = static fn(string $n): array => json_decode($fx($n), true) ?: [];

// --- state(): заглушки антибота ---
check(EDClient::state(['body' => $fx('challenge.html'), 'status' => 200]) === 'challenge', 'state: JS-challenge-заглушка');
check(EDClient::state(['body' => $fx('captcha.html'), 'status' => 200]) === 'captcha', 'state: captcha «разверните картинку»');
check(EDClient::state(['body' => $fx('forbidden.html'), 'status' => 200]) === 'forbidden', 'state: Forbidden');
check(EDClient::state(['body' => $fx('company-4834.html'), 'status' => 200]) === 'content', 'state: настоящая страница');
check(EDClient::state(['body' => '', 'status' => 200]) === 'empty', 'state: пустое тело');
check(EDClient::state(['body' => $fx('company-4834.html'), 'status' => 404]) === 'http_404', 'state: HTTP-код');
check(EDClient::state(['body' => '', 'status' => 0, 'state' => 'no-browser']) === 'no-browser', 'state: no-browser из browser.cjs');

// --- args(): --key value, --key=value, флаги, значения с дефиса ---
$a = EDClient::args(['x', 'pos', '--id=-Cp4FhiDXEUCkbiptKEYX-Cg-B-B', '--year', '2026', '--list']);
check(($a['id'] ?? '') === '-Cp4FhiDXEUCkbiptKEYX-Cg-B-B', 'args: --key=value с дефисом в значении');
check(($a['year'] ?? '') === '2026' && ($a['list'] ?? false) === true && $a['_'] === ['pos'], 'args: позиционные, --key value, флаг в конце');
$a2 = EDClient::args(['x', '--id', '-Cp4FhiDXEUCkbiptKEYX-Cg-B-B']);
check(($a2['id'] ?? '') === '-Cp4FhiDXEUCkbiptKEYX-Cg-B-B', 'args: значение, начинающееся с одного дефиса');

// --- текст, даты ---
check(EDClient::text('<p>От&nbsp;чет&nbsp;<b>2026</b></p>') === 'От чет 2026', 'text: NBSP и теги');
check(EDClient::text("Дата раз\xC2\xADме\xC2\xADще\xC2\xADния") === 'Дата размещения', 'text: мягкий перенос убран');
check(EDClient::isoDate('03.12.2026 17:15') === '2026-12-03 17:15:00', 'isoDate: дата и время');
check(EDClient::isoDate('28.12.2026') === '2026-12-28', 'isoDate: дата');
check(EDClient::isoDate('нет даты') === null, 'isoDate: нет даты → null');
check(EDClient::isoDateTime('2026-12-03T17:15:00.063') === '2026-12-03 17:15:00', 'isoDateTime: ISO с миллисекундами');

// --- карточка компании ---
$card = EDClient::parseCompanyCard($fx('company-4834.html'));
check(($card['Название'] ?? '') === 'ПАО "Группа ЛСР"', 'parseCompanyCard: название');
check(($card['ИНН'] ?? '') === '7838360491', 'parseCompanyCard: ИНН');
check(($card['Номер Государственной регистрации (ОГРН)'] ?? '') === '5067847227300', 'parseCompanyCard: ОГРН');
check(str_contains($card['Регистратор'] ?? '', 'ВТБ Регистратор'), 'parseCompanyCard: регистратор');
check(($card['Разделы'][16] ?? '') === 'Собрания акционеров' && count($card['Разделы']) === 11, 'parseCompanyCard: 11 разделов, type 16 — собрания');
check(EDClient::parseCompanyCard('<html></html>') === ['Разделы' => []], 'parseCompanyCard: пустая страница → без полей');

// --- разделы ---
$sec = EDClient::parseSections($fx('company-4834.html'));
check(($sec[5] ?? '') === 'Отчеты эмитента' && ($sec[18] ?? '') === 'Документы по ст. 91 ФЗ об АО', 'parseSections: отчёты эмитента и ст. 91');

// --- событие (сообщение) ---
$ev = EDClient::parseEvent($fx('event-egm.html'));
check(($ev['guid'] ?? '') === '1e059efa-d720-4011-a46e-2a6d284617fa', 'parseEvent: guid');
check(($ev['code'] ?? 0) === 3829077, 'parseEvent: код сообщения');
check(($ev['company'] ?? '') === 'ПАО "Группа ЛСР"', 'parseEvent: компания');
check(($ev['type'] ?? '') === 'Созыв общего собрания участников (акционеров)', 'parseEvent: тип');
check(($ev['pub_date'] ?? '') === '2026-11-24 18:25:00', 'parseEvent: дата публикации');
check(str_contains($ev['text'] ?? '', '710 (семьсот десять) руб. 20 коп.'), 'parseEvent: цена выкупа 710,20 в тексте');
check(str_contains($ev['text'] ?? '', '28.12.2026') && str_contains($ev['text'] ?? '', '06.12.2026'), 'parseEvent: даты собрания и фиксации в тексте');
check(mb_strlen($ev['text'] ?? '') > 14000, 'parseEvent: текст целиком (' . mb_strlen($ev['text'] ?? '') . ')');
check(($ev['event_date'] ?? '') === '2026-11-24', 'parseEvent: дата наступления события');
check(str_ends_with($ev['print_url'] ?? '', 'source=Newsfeed'), 'parseEvent: ссылка версии для печати');
check(($ev['title'] ?? '') !== null && str_starts_with($ev['title'], 'СООБЩЕНИЕ О СУЩЕСТВЕННОМ ФАКТЕ'), 'parseEvent: первая строка — заголовок');

// --- список событий из API ---
$events = EDClient::normalizeEvents($json('events-4834-2026.json'));
check(count($events) === 136, 'normalizeEvents: 136 событий 2026');
check($events[0]['pub_date'] === '2026-12-03 17:15:00', 'normalizeEvents: отсортировано по дате (убыв.)');
check(str_starts_with((string)$events[0]['url'], 'https://e-disclosure.ru/portal/event.aspx?EventId='), 'normalizeEvents: url из pseudoGUID');
check(isset($events[0]['corrected']) && isset($events[0]['has_file']), 'normalizeEvents: corrected и has_file');
$egm = array_values(array_filter($events, static fn(array $e): bool => ($e['id'] ?? '') === '-Cp4FHiDXEUCkbiptKEYX-Cg-B-B'));
check(count($egm) === 1 && $egm[0]['type'] === 'Созыв общего собрания участников (акционеров)', 'normalizeEvents: созыв ВСО 24.11 на месте');
check(EDClient::normalizeEvents(['x', ['pseudoGUID' => 'abc']])[0]['pub_date'] === null, 'normalizeEvents: мусор и пустые даты не ломают');

// --- раздел документов ---
$docs = EDClient::parseDocuments($fx('files-5.html'));
check(count($docs) === 1 && count($docs[0]['documents']) === 10, 'parseDocuments: отчёты эмитента — 10 документов');
$d0 = $docs[0]['documents'][0];
check(($d0['type'] ?? '') === 'Отчет эмитента' && ($d0['cells']['Отчетный период'] ?? '') === '2026, 6 месяцев', 'parseDocuments: тип и период');
check(($d0['file']['file_id'] ?? 0) === 1946061 && str_ends_with($d0['file']['url'] ?? '', 'FileLoad.ashx?Fileid=1946061'), 'parseDocuments: файл и Fileid');
check(($d0['file']['label'] ?? '') === 'zip, 698.46 КБ', 'parseDocuments: размер и тип файла');
check(($d0['cells']['Дата размещения'] ?? '') === '25.09.2026', 'parseDocuments: дата размещения (заголовок без мягких переносов)');
$docs16 = EDClient::parseDocuments($fx('files-16.html'));
check(count($docs16) === 3 && count($docs16[2]['documents']) === 7, 'parseDocuments: собрания акционеров — 3 группы, в последней 7 документов');
check(str_starts_with($docs16[0]['title'] ?? '', 'Годовое общее собрание акционеров по итогам 2023'), 'parseDocuments: заголовок группы');
check(EDClient::parseDocuments($fx('company-4834.html')) === [], 'parseDocuments: карточка без таблиц → пусто');

// --- главная: события дня ---
$today = EDClient::parseTodayEvents($fx('home.html'));
check(count($today) >= 40, 'parseTodayEvents: ≥ 40 событий дня (' . count($today) . ')');
check(str_starts_with($today[0]['url'], 'https://e-disclosure.ru/portal/event.aspx?EventId=') && $today[0]['title'] !== '', 'parseTodayEvents: url и заголовок');
$urls = array_column($today, 'url');
check(count($urls) === count(array_unique($urls)), 'parseTodayEvents: без дублей');

// --- поиск компаний (ответ API) ---
$j = $json('search-companies.json');
check(($j['foundCompaniesList'][0]['id'] ?? 0) === 4834 && ($j['allFoundCompanies'] ?? 0) === 1, 'fixture search: ПАО «Группа ЛСР» = 4834');

// --- abs() ---
check(EDClient::abs('/portal/files.aspx?id=1&type=2') === 'https://e-disclosure.ru/portal/files.aspx?id=1&type=2', 'abs: относительный URL');
check(EDClient::abs('https://www.e-disclosure.ru/portal/FileLoad.ashx?Fileid=5') === 'https://www.e-disclosure.ru/portal/FileLoad.ashx?Fileid=5', 'abs: абсолютный www');
check(EDClient::abs('https://evil.example/x') === '', 'abs: чужой домен → пусто');

// --- режим окна: prefer_window / cdpWs (Chrome пользователя не трогаем) ---
$tmpCfg = sys_get_temp_dir() . '/ed-test-cfg-' . getmypid() . '.json';
putenv('E_DISCLOSURE_CORE_CONFIG=' . $tmpCfg);
putenv('E_DISCLOSURE_CORE_MODE');
EDClient::saveConfig(['prefer_window' => true], $tmpCfg);
check(EDClient::preferWindow() === true, 'preferWindow: конфиг prefer_window=true');
check(EDClient::cdpWs() === null, 'cdpWs: режим окна → null (Chrome пользователя не детектится)');
EDClient::saveConfig(['prefer_window' => false], $tmpCfg);
check(EDClient::preferWindow() === false, 'preferWindow: prefer_window=false → обычный режим');
putenv('E_DISCLOSURE_CORE_MODE=window');
check(EDClient::preferWindow() === true, 'preferWindow: env E_DISCLOSURE_CORE_MODE=window');
check(EDClient::cdpWs() === null, 'cdpWs: env window → null');
putenv('E_DISCLOSURE_CORE_MODE');
putenv('E_DISCLOSURE_CORE_CONFIG');
@unlink($tmpCfg);

testFinish('e-disclosure-core shared');
