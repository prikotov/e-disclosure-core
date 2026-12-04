<?php
/**
 * documents.php — раздел документов эмитента (portal/files.aspx?id=N&type=T): устав, отчётность,
 * собрания акционеров, документы по ст. 91 ФЗ об АО.
 *
 *   php documents.php --id 4834 --type 16          # один раздел
 *   php documents.php --id 4834 --list             # только список разделов (тип → название)
 *
 * stdout: {ok, id, type, section, groups: [{title, documents: [{type, cells, file: {url, file_id, label}}}]}
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$id = (int)EDClient::opt($args, 'id', 0);
if ($id <= 0) {
    EDClient::fail('нужен --id (код эмитента, см. search.php)', ['example' => 'php documents.php --id 4834 --type 16']);
}
$type = (int)EDClient::opt($args, 'type', 0);
try {
    if ($type <= 0 || ($args['list'] ?? false) === true) {
        $html = EDClient::page(EDClient::BASE . '/portal/company.aspx?id=' . $id);
        $sections = EDClient::parseSections($html);
        EDClient::out(['id' => $id, 'sections' => $sections, 'next' => 'documents.php --id ' . $id . ' --type <код>']);
    }
    $html = EDClient::page(EDClient::BASE . '/portal/files.aspx?id=' . $id . '&type=' . $type);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$groups = EDClient::parseDocuments($html);
if (preg_match('~<div class="title_middle">(.*?)</div>~is', $html, $m)) {
    $section = EDClient::text($m[1]);
} else {
    $section = null;
}
if ($groups === [] && $section === null) {
    EDClient::fail('раздел не разобран: неизвестный type или разметка изменилась', ['id' => $id, 'type' => $type]);
}
EDClient::out([
    'id' => $id,
    'type' => $type,
    'section' => $section,
    'groups' => $groups,
    'count' => array_sum(array_map(static fn(array $g): int => count($g['documents']), $groups)),
    'url' => EDClient::BASE . '/portal/files.aspx?id=' . $id . '&type=' . $type,
    'next' => 'download.php --file-id <id> --out <файл>',
]);
