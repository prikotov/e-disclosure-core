<?php
/**
 * session.php — сессия e-disclosure.ru: вход руками, проверка, выход.
 *
 *   php session.php --login [--timeout 300]   открыть окно Chrome, дождаться проверки, сохранить cookies, проверить curl
 *   php session.php --check                   жива ли сессия (stdout: {ok, state, http, bytes})
 *   php session.php --logout                  удалить cookie из конфига
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$mode = $args['_'][0] ?? null;
foreach (['login', 'check', 'logout'] as $m) {
    if (($args[$m] ?? false) === true) {
        $mode = $m;
    }
}
$mode ??= 'check';

if ($mode === 'logout') {
    $cfg = EDClient::config();
    unset($cfg['cookie'], $cfg['user_agent'], $cfg['saved_at']);
    $p = EDClient::saveConfig($cfg);
    EDClient::out(['mode' => 'logout', 'config' => $p, 'note' => 'cookie удалён']);
}

if ($mode === 'check') {
    try {
        $r = EDClient::fetch(EDClient::BASE . '/');
    } catch (EDException $e) {
        EDClient::fail($e->getMessage(), ['state' => $e->state] + $e->extra);
    }
    $s = EDClient::state($r);
    $info = [
        'mode' => 'check',
        'state' => $s,
        'http' => $r['status'],
        'bytes' => strlen((string)$r['body']),
        'has_cookie' => EDClient::cookie() !== null,
    ];
    if ($s !== 'content') {
        EDClient::fail("сессия не работает: {$s}", $info + ['hint' => $s === 'challenge' || $s === 'captcha' ? 'сессия истекла или не создана: --login' : 'см. state']);
    }
    EDClient::out($info);
}

// -- login: реальный Chrome на рабочем столе, человек проходит проверку
$timeout = (int)EDClient::opt($args, 'timeout', 300);
$node = EDClient::nodeBin();
$modules = EDClient::playwrightModules(null, dirname(__DIR__));
if ($node === null || $modules === null) {
    EDClient::fail('нужен node и модуль playwright (npm i -g playwright или npx playwright)', ['hint' => 'задай E_DISCLOSURE_CORE_PLAYWRIGHT_MODULES=<каталог node_modules с playwright>']);
}
$display = getenv('DISPLAY');
if (!is_string($display) || $display === '') {
    EDClient::fail('нет $DISPLAY: окно Chrome открыть некуда', ['hint' => 'запусти на рабочем столе пользователя (не в cron/ssh без X)']);
}
$profile = (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache/e-disclosure-core/chrome-profile';
if (!is_dir($profile)) {
    mkdir($profile, 0700, true);
}
$tmp = sys_get_temp_dir() . '/ed-login-' . getmypid() . '.json';
$cmd = implode(' ', [
    'NODE_PATH=' . escapeshellarg($modules),
    escapeshellarg($node), escapeshellarg(__DIR__ . '/login.cjs'),
    '--url', escapeshellarg(EDClient::BASE . '/'),
    '--out', escapeshellarg($tmp),
    '--profile', escapeshellarg($profile),
    '--timeout', $timeout,
]);
fwrite(STDERR, "Открываю Chrome (профиль {$profile}). Если появится проверка — пройди её в окне, ждём до {$timeout} с.\n");
$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($proc)) {
    EDClient::fail('не удалось запустить node/playwright');
}
stream_set_blocking($pipes[2], false);
while (proc_get_status($proc)['running']) {
    $err = fread($pipes[2], 8192);
    if (is_string($err) && $err !== '') {
        fwrite(STDERR, $err);
    }
    usleep(200000);
}
$out = stream_get_contents($pipes[1]);
proc_close($proc);
$j = json_decode((string)file_get_contents($tmp), true) ?: [];
@unlink($tmp);
if (empty($j['cookies']) || ($j['state'] ?? '') !== 'content') {
    EDClient::fail('проверка не пройдена: ' . ($j['state'] ?? 'нет ответа'), [
        'state' => $j['state'] ?? null,
        'hint' => 'повтори --login и пройди проверку в окне Chrome; окно закрывается само после успеха',
    ]);
}
$cfg = EDClient::config();
$cfg['cookie'] = implode('; ', array_map(static fn(array $c): string => $c['name'] . '=' . $c['value'], $j['cookies']));
if (!empty($j['user_agent'])) {
    $cfg['user_agent'] = $j['user_agent'];
}
$cfg['saved_at'] = gmdate('Y-m-d H:i:s') . ' UTC';
$cfg['session_profile'] = $profile;
$path = EDClient::saveConfig($cfg);
try {
    $r = EDClient::fetch(EDClient::BASE . '/');
    $s = EDClient::state($r);
} catch (EDException $e) {
    EDClient::fail($e->getMessage(), $e->extra);
}
EDClient::out([
    'mode' => 'login',
    'state' => 'content',
    'title' => $j['title'] ?? null,
    'user_agent' => $cfg['user_agent'],
    'cookie_names' => array_column($j['cookies'], 'name'),
    'cookie_expires' => array_map(static fn(array $c): array => [$c['name'] => $c['expires']], $j['cookies']),
    'config' => $path,
    'curl_ok' => $s === 'content',
    'curl_state' => $s,
    'elapsed_s' => round(($j['elapsed_ms'] ?? 0) / 1000, 1),
    'note' => $s === 'content'
        ? 'curl работает с cookie сессии: скрипты навыка читают сайт без браузера'
        : 'cookie привязана к браузеру (антибот узнаёт curl): сайт читается только через окно Chrome — режим browser (в разработке)',
]);
