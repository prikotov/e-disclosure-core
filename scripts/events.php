<?php
/**
 * events.php — существенные факты эмитента за год (api/events/page?companyId=N&year=YYYY).
 *
 *   php events.php --id 4834 [--year 2026] [--from DD.MM.YYYY] [--to DD.MM.YYYY] [--type "собрания"] [--limit 50]
 *
 * stdout: {ok, id, year, count, events: [{id, type, pub_date, event_date, corrected, has_file, url}]}
 * Типы — полные названия сайта, например «Созыв общего собрания участников (акционеров)»,
 * «Решения совета директоров (наблюдательного совета)», «Выплаченные доходы или иные выплаты…».
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$id = (int)EDClient::opt($args, 'id', 0);
if ($id <= 0) {
    EDClient::fail('нужен --id (код эмитента, см. search.php)', ['example' => 'php events.php --id 4834 --year 2026']);
}
$year = (int)EDClient::opt($args, 'year', (int)date('Y'));
$from = EDClient::opt($args, 'from') ? EDClient::isoDate((string)$args['from']) : null;
$to = EDClient::opt($args, 'to') ? EDClient::isoDate((string)$args['to']) : null;
$type = EDClient::opt($args, 'type') ? mb_strtolower((string)$args['type']) : null;
$limit = (int)EDClient::opt($args, 'limit', 100);
try {
    $j = EDClient::api('/api/events/page', ['companyId' => (string)$id, 'year' => (string)$year], null, true);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$events = EDClient::normalizeEvents(is_array($j) ? $j : []);
$total = count($events);
$events = array_values(array_filter($events, static function (array $e) use ($from, $to, $type): bool {
    $d = (string)($e['pub_date'] ?? '');
    if ($from !== null && strcmp(substr($d, 0, 10), substr($from, 0, 10)) < 0) {
        return false;
    }
    if ($to !== null && strcmp(substr($d, 0, 10), substr($to, 0, 10)) > 0) {
        return false;
    }
    if ($type !== null && $type !== '' && !str_contains(mb_strtolower((string)$e['type']), $type)) {
        return false;
    }
    return true;
}));
if ($limit > 0 && count($events) > $limit) {
    $events = array_slice($events, 0, $limit);
}
EDClient::out([
    'id' => $id,
    'year' => $year,
    'total_in_year' => $total,
    'count' => count($events),
    'filters' => array_filter(['from' => $from, 'to' => $to, 'type' => $type], static fn($v) => $v !== null && $v !== ''),
    'events' => $events,
    'next' => 'event.php --id <pseudoGUID> — текст и вложения сообщения',
]);
