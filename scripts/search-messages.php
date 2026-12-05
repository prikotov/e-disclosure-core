<?php
/**
 * search-messages.php — поиск по текстам сообщений всех эмитентов (существенные факты).
 * UI-автоматизация страницы /poisk-po-soobshheniyam в окне навыка (перехват /api/search/sevents).
 *
 *   php search-messages.php --query "дивиденд" [--company "ФосАгро"] [--size 20] [--page 1]
 *       [--from 01.01.2026 --to 05.12.2026]
 *
 * stdout: {ok, query, total, page, events: [{company_id, company_name, event_name, guid,
 *          pub_date, event_date, agency, url}]}. Даты --from/--to в формате DD.MM.YYYY.
 * Требует окно навыка (session.php --login); Chrome пользователя не трогает.
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$q = trim((string)EDClient::opt($args, 'query', EDClient::opt($args, 'q', '')));
$company = trim((string)EDClient::opt($args, 'company', ''));
if ($q === '' && $company === '') {
    EDClient::fail('нужен --query "текст сообщения" и/или --company "эмитент"', ['example' => 'php search-messages.php --query "дивиденд"']);
}
$page = max(1, (int)EDClient::opt($args, 'page', 1));
$size = min(100, max(1, (int)EDClient::opt($args, 'size', 20)));
$from = (string)EDClient::opt($args, 'from', '');
$to = (string)EDClient::opt($args, 'to', '');
foreach (['from' => $from, 'to' => $to] as $k => $v) {
    if ($v !== '' && preg_match('~^\d{2}\.\d{2}\.\d{4}$~', $v) !== 1) {
        EDClient::fail("--{$k}: дата в формате DD.MM.YYYY, получено «{$v}»");
    }
}
try {
    $j = EDClient::seventsSearch($q, $company, $size, $page, $from, $to);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$events = [];
foreach ($j['foundEventsList'] ?? [] as $e) {
    $guid = (string)($e['pseudoGUID'] ?? '');
    $events[] = [
        'company_id' => (int)($e['companyID'] ?? 0),
        'company_name' => EDClient::text((string)($e['companyName'] ?? '')),
        'event_name' => EDClient::text((string)($e['eventName'] ?? $e['highlighted'] ?? '')),
        'guid' => $guid,
        'pub_date' => EDClient::isoDateTime((string)($e['pubDate'] ?? '')),
        'event_date' => EDClient::isoDateTime((string)($e['eventDate'] ?? '')),
        'agency' => $e['agency'] ?? null,
        'corrected_by_another' => (bool)($e['isCorrectedByAnotherEvent'] ?? false),
        'url' => $guid !== '' ? EDClient::BASE . '/portal/event.aspx?Id=' . $guid : null,
    ];
}
EDClient::out([
    'query' => $q,
    'company' => $company,
    'page' => $page,
    'size' => $size,
    'total' => (int)($j['pagingInfo']['totalItems'] ?? count($events)),
    'pages' => (int)($j['pagingInfo']['totalPages'] ?? 1),
    'events' => $events,
]);