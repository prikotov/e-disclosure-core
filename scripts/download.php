<?php
/**
 * download.php — скачать документ (portal/FileLoad.ashx?Fileid=N) через окно браузера.
 *
 *   php download.php --file-id 1946061 --out data/e-disclosure/2026-12-04/lsrg-report-h1-2026.zip
 *
 * stdout: {ok, file_id, out, bytes, content_type}
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$fileId = (int)EDClient::opt($args, 'file-id', 0);
$out = (string)EDClient::opt($args, 'out', '');
if ($fileId <= 0 || $out === '') {
    EDClient::fail('нужны --file-id (из documents.php / event.php) и --out <путь>', ['example' => 'php download.php --file-id 1946061 --out /path/to/file.zip']);
}
try {
    $r = EDClient::download(EDClient::BASE . '/portal/FileLoad.ashx?Fileid=' . $fileId, $out);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
EDClient::out(['file_id' => $fileId, 'out' => realpath($out) ?: $out] + $r);
