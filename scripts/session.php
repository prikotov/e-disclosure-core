<?php
/**
 * session.php — окно Chrome для чтения e-disclosure.ru: вход, проверка, закрытие.
 *
 * Антибот сайта требует прохождения проверки («разверните картинку») при каждом запуске
 * браузера и не принимает cookies вне браузера. Поэтому браузер запускается один раз,
 * человек проходит проверку один раз, окно остаётся открытым (уменьшенным, не свёрнутым), и все
 * запросы навык делает из его вкладки (scripts/browser.cjs по CDP) без открытия новых вкладок.
 *
 *   php session.php --login [--timeout 300]   открыть окно Chrome, дождаться прохождения проверки, запомнить порт
 *   php session.php --check                   жив ли браузер и проходит ли чтение (stdout: {ok, state, …})
 *   php session.php --close                   закрыть окно Chrome навыка
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$mode = $args['_'][0] ?? null;
foreach (['login', 'check', 'close'] as $m) {
    if (($args[$m] ?? false) === true) {
        $mode = $m;
    }
}
$mode ??= 'check';

if ($mode === 'close') {
    $r = EDClient::closeBrowser();
    EDClient::out(['mode' => 'close'] + $r);
}

if ($mode === 'check') {
    $r = EDClient::browserState(EDClient::BASE . '/');
    $ok = ($r['state'] ?? 'no-browser') === 'content';
    if (!$ok) {
        EDClient::fail('браузер не читает сайт: ' . ($r['state'] ?? 'no-browser'), ['mode' => 'check'] + $r + ['hint' => ($r['state'] ?? '') === 'no-browser' ? 'php <skill-dir>/scripts/session.php --login' : 'пройди проверку в окне Chrome или перезапусти --login']);
    }
    EDClient::out(['mode' => 'check'] + $r);
}

// -- login
$timeout = (int)EDClient::opt($args, 'timeout', 300);
$node = EDClient::nodeBin();
$modules = EDClient::playwrightModules(null, dirname(__DIR__));
$chrome = EDClient::chromeBin();
if ($node === null || $modules === null || $chrome === null) {
    EDClient::fail('нужны google-chrome, node и модуль playwright', ['hint' => 'E_DISCLOSURE_CORE_CHROME=<путь к chrome>, E_DISCLOSURE_CORE_PLAYWRIGHT_MODULES=<node_modules с playwright>']);
}
if (!is_string(getenv('DISPLAY')) || getenv('DISPLAY') === '') {
    EDClient::fail('нет $DISPLAY: окно Chrome открыть некуда', ['hint' => 'запускай на рабочем столе пользователя, не в cron/ssh без X']);
}
if (EDClient::debugPort() !== null && (EDClient::browserState(EDClient::BASE . '/')['state'] ?? '') !== 'no-browser') {
    EDClient::fail('окно Chrome уже открыто на порту ' . EDClient::debugPort(), ['hint' => '--check или --close']);
}
$port = EDClient::freePort();
$profile = EDClient::profileDir();
if (!is_dir($profile)) {
    mkdir($profile, 0700, true);
}
$cmd = implode(' ', [
    escapeshellarg($chrome),
    '--no-first-run', '--no-default-browser-check', '--disable-dev-shm-usage',
    '--user-data-dir=' . escapeshellarg($profile),
    '--remote-debugging-port=' . $port,
    '--window-size=1400,950', '--window-position=300,150',
    escapeshellarg(EDClient::BASE . '/'),
    '> /dev/null 2>&1 & echo $!',
]);
fwrite(STDERR, "Открываю Chrome (порт {$port}, профиль {$profile}). Если появится проверка — пройди её в окне; жду до {$timeout} с, затем окно свернётся само.\n");
$pid = (int)trim((string)shell_exec($cmd));
$tmp = sys_get_temp_dir() . '/ed-state-' . getmypid() . '.json';
$deadline = microtime(true) + $timeout;
$state = 'starting';
while (microtime(true) < $deadline) {
    usleep(1000000);
    $cmdState = implode(' ', ['NODE_PATH=' . escapeshellarg($modules), escapeshellarg($node), escapeshellarg(__DIR__ . '/browser.cjs'), '--port', $port, '--url', escapeshellarg(EDClient::BASE . '/'), '--wait', '1', '--out', escapeshellarg($tmp)]);
    $out = [];
    exec($cmdState . ' 2>/dev/null', $out, $rc);
    $j = json_decode((string)(end($out) ?: ''), true) ?: [];
    $state = $j['state'] ?? 'starting';
    if ($state === 'content') {
        break;
    }
}
if ($state !== 'content') {
    EDClient::fail('проверка не пройдена за ' . $timeout . ' с (state: ' . $state . ')', ['state' => $state, 'pid' => $pid, 'port' => $port, 'hint' => 'пройди проверку в открытом окне и повтори --check, либо --close и --login заново']);
}
$cfg = EDClient::config();
$cfg['debug_port'] = $port;
$cfg['browser_pid'] = $pid;
$cfg['session_profile'] = $profile;
$cfg['saved_at'] = gmdate('Y-m-d H:i:s') . ' UTC';
$ua = EDClient::browserUserAgent($port);
if (is_string($ua) && $ua !== '') {
    $cfg['user_agent'] = $ua;
}
$path = EDClient::saveConfig($cfg);
// рабочая вкладка — сама вкладка входа (видимая): всё читается из неё, окно уменьшаем, не сворачиваем
$probe = EDClient::browserFetch(EDClient::BASE . '/poisk-po-kompaniyam', null, 30, 5, 'page');
$min = EDClient::windowCommand('shrink');
EDClient::out([
    'mode' => 'login',
    'state' => 'content',
    'debug_port' => $port,
    'pid' => $pid,
    'title' => $j['title'] ?? null,
    'user_agent' => $cfg['user_agent'] ?? null,
    'worker_target_id' => EDClient::config()['worker_target_id'] ?? null,
    'window' => ['state' => $min['windowState'] ?? null, 'width' => $min['width'] ?? null, 'height' => $min['height'] ?? null],
    'config' => $path,
    'note' => 'окно Chrome оставлено открытым и уменьшено: не закрывай и не сворачивай его (можно убрать за другие окна или на другой рабочий стол). Навык читает из этой вкладки и фокус не забирает; при новой проверке выведет окно вперёд и попросит её пройти.',
]);
