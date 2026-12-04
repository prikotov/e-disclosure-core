<?php
/**
 * company.php — карточка эмитента и разделы документов (portal/company.aspx?id=N).
 *
 *   php company.php --id 4834
 *
 * stdout: {ok, id, name, card: {поле: значение}, sections: {type: название}, events_hint}
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$id = (int)EDClient::opt($args, 'id', 0);
if ($id <= 0) {
    EDClient::fail('нужен --id (числовой код эмитента, см. search.php)', ['example' => 'php company.php --id 4834']);
}
try {
    $html = EDClient::page(EDClient::BASE . '/portal/company.aspx?id=' . $id);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
}
$card = EDClient::parseCompanyCard($html);
if ($card === [] || empty($card['Название'])) {
    EDClient::fail('карточка не разобрана: эмитент с id ' . $id . ' не существует или разметка изменилась', ['id' => $id, 'bytes' => strlen($html)]);
}
EDClient::out([
    'id' => $id,
    'name' => $card['Название'],
    'inn' => preg_replace('~\D~', '', (string)($card['ИНН'] ?? '')) ?: null,
    'ogrn' => preg_replace('~\D~', '', (string)($card['Номер Государственной регистрации (ОГРН)'] ?? '')) ?: null,
    'card' => $card,
    'sections' => $card['Разделы'],
    'url' => EDClient::BASE . '/portal/company.aspx?id=' . $id,
    'next' => ['events.php --id ' . $id, 'documents.php --id ' . $id . ' --type <раздел>'],
]);
