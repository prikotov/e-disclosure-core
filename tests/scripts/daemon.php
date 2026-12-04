<?php
/**
 * Офлайн-тесты демона e-disclosure-core: мёртвый ws → отказ без сети и без сокета,
 * PHP-клиент демона не падает без демона, browserFetch в ws-режиме не открывает
 * разовых соединений (no-browser через демон). Запуск: php tests/scripts/daemon.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/EDClient.php';

$sock = sys_get_temp_dir() . '/ed-test-daemon-' . getmypid() . '.sock';
@unlink($sock);
putenv('E_DISCLOSURE_CORE_CONFIG=/nonexistent/e-disclosure.json');
putenv('E_DISCLOSURE_COOKIE=');
putenv('E_DISCLOSURE_CORE_SOCK=' . $sock);
putenv('E_DISCLOSURE_CDP_PORT=');
putenv('E_DISCLOSURE_DEVTOOLS_ACTIVE_PORT=/nonexistent/DevToolsActivePort');
putenv('E_DISCLOSURE_CDP_WS=ws://127.0.0.1:1/devtools/browser/test'); // порт 1: отказ сразу, без сети

// 1. Клиент демона без демона: null, без исключений
check(EDClient::daemonRequest(['op' => 'ping'], 2) === null, 'daemonRequest: мёртвый сокет → null');
check(EDClient::daemonAlive() === false, 'daemonAlive: без демона → false');
$r = EDClient::stopDaemon();
check($r['ok'] === false && $r['running'] === false, 'stopDaemon: без демона → ok=false, running=false');

// 2. ensureDaemon с мёртвым ws: демон умирает сразу, PHP не ждёт таймаут, сокет не остаётся
$t = microtime(true);
$d = EDClient::ensureDaemon(15);
$dt = microtime(true) - $t;
check($d['ok'] === false, 'ensureDaemon: мёртвый ws → ok=false');
check($dt < 14, 'ensureDaemon: отказ быстрый (<14 с), не висит до таймаута');
check(!file_exists($sock), 'ensureDaemon: после отказа сокета нет');

// 3. browserFetch в ws-режиме: только через демон, разовых соединений нет → no-browser
$r = EDClient::browserFetch('https://e-disclosure.ru/', null, 10, 0);
check(($r['state'] ?? '') === 'no-browser', 'browserFetch: мёртвый ws → no-browser через демон');
check(!file_exists($sock), 'browserFetch: сокет не создан при отказе');

// 4. windowCommand и detach без демона: не открывают новых соединений
$r = EDClient::windowCommand('window-state');
check(($r['state'] ?? '') === 'no-browser', 'windowCommand: без демона → no-browser');
$r = EDClient::detach();
check($r['closed'] === false && isset($r['note']), 'detach: без демона → closed=false с подсказкой, без нового соединения');

// 5. Сам daemon.cjs: мёртвый ws → код 1, JSON no-browser, сокет убран
$node = EDClient::nodeBin();
$modules = EDClient::playwrightModules(null, dirname(__DIR__, 2));
if ($node !== null && $modules !== null) {
    $cmd = 'NODE_PATH=' . escapeshellarg($modules) . ' ' . escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/daemon.cjs')
        . ' --ws ' . escapeshellarg('ws://127.0.0.1:1/devtools/browser/test') . ' --sock ' . escapeshellarg($sock) . ' --idle 5 2>/dev/null';
    $out = [];
    exec($cmd, $out, $rc);
    $j = json_decode((string)($out[0] ?? ''), true);
    check($rc === 1 && is_array($j) && ($j['ok'] ?? true) === false && ($j['state'] ?? '') === 'no-browser', 'daemon.cjs: мёртвый ws → код 1, no-browser');
    check(!file_exists($sock), 'daemon.cjs: после отказа сокета нет');
    // повторный запуск на том же сокете не должен мешать (stale-очистка)
    $out2 = [];
    exec($cmd, $out2, $rc2);
    check($rc2 === 1, 'daemon.cjs: повторный запуск после отказа — тоже код 1');
} else {
    fwrite(STDERR, "SKIP: daemon.cjs CLI (нет node/playwright)\n");
}

@unlink($sock);
testFinish('e-disclosure-core daemon');