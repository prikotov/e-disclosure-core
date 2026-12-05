<?php
/**
 * Офлайн-тест cdp-lib.cjs runRequest (режим page): ожидание капчи не перезагружает
 * страницу — goto ровно один раз, вкладка вперёд один раз, после прохождения content.
 * Регрессия на баг бесконечного refresh капчи (наблюдение пользователя 04.12.2026).
 * Запуск: php tests/scripts/cdp-lib.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/EDClient.php';

$node = EDClient::nodeBin();
$modules = EDClient::playwrightModules(null, dirname(__DIR__, 2));
if ($node !== null && $modules !== null) {
    $fixture = dirname(__DIR__) . '/fixtures/cdp-runrequest.cjs';
    $cmd = 'NODE_PATH=' . escapeshellarg($modules) . ' ' . escapeshellarg($node) . ' ' . escapeshellarg($fixture) . ' 2>/dev/null';
    $out = [];
    exec($cmd, $out, $rc);
    $j = json_decode((string)($out[0] ?? ''), true) ?: [];
    check($rc === 0, 'cdp-lib runRequest: код 0');
    check(($j['gotoCount'] ?? -1) === 1, 'ожидание капчи: goto ровно один раз (капча не перезагружается)');
    check(($j['toFrontCount'] ?? -1) === 1, 'вкладка выведена вперёд ровно один раз');
    check(($j['state'] ?? '') === 'content' && ($j['ok'] ?? false) === true, 'после прохождения капчи — content');
} else {
    fwrite(STDERR, "SKIP: cdp-lib runRequest (нет node/playwright)\n");
}
testFinish('e-disclosure-core cdp-lib');
