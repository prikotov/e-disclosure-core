<?php
/**
 * event.php — сообщение о существенном факте (portal/event.aspx?EventId=<pseudoGUID>).
 *
 *   php event.php --id -Cp4FHiDXEUCkbiptKEYX-Cg-B-B [--out /path/to/file.txt]
 *
 * stdout: {ok, id, guid, code, company, type, pub_date, event_date, title, text, attachments, url, print_url}
 * Текст — целиком, без правки; при --out — также в файл (data/{источник}/{дата}/…).
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$id = (string)EDClient::opt($args, 'id', '');
$id = urldecode($id);
if ($id === '' || !preg_match('~^[A-Za-z0-9_\-]{10,}$~', $id)) {
    EDClient::fail('нужен --id <pseudoGUID> (из events.php; начинается с дефиса — пишите --id=-Cp4…)', ['example' => 'php event.php --id=-Cp4FHiDXEUCkbiptKEYX-Cg-B-B']);
}
try {
    $html = EDClient::page(EDClient::BASE . '/portal/event.aspx?EventId=' . urlencode($id));
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$e = EDClient::parseEvent($html);
if ($e['text'] === '' && $e['type'] === null) {
    EDClient::fail('сообщение не разобрано: id не существует или разметка изменилась', ['id' => $id, 'bytes' => strlen($html)]);
}
$e['id'] = $id;
$e['url'] = EDClient::BASE . '/portal/event.aspx?EventId=' . $id;
$out = EDClient::opt($args, 'out');
if (is_string($out) && $out !== '') {
    if (!is_dir(dirname($out))) {
        mkdir(dirname($out), 0775, true);
    }
    file_put_contents($out, ($e['type'] ?? '') . "\n" . ($e['company'] ?? '') . " · " . ($e['pub_date'] ?? '') . " · код " . ($e['code'] ?? '') . "\n" . str_repeat('-', 60) . "\n" . $e['text'] . "\n");
    unset($e['text']);
    $e['text_file'] = $out;
}
EDClient::out($e);
