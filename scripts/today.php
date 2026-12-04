<?php
/**
 * today.php — лента сообщений эмитентов за день (главная страница сайта, блок «сегодняшние события»).
 *
 *   php today.php
 *
 * stdout: {ok, date, count, events: [{id, title, url}]}
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

try {
    $html = EDClient::page(EDClient::BASE . '/');
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$events = EDClient::parseTodayEvents($html);
EDClient::out(['date' => date('Y-m-d'), 'count' => count($events), 'events' => $events, 'next' => 'event.php --id <EventId>']);
