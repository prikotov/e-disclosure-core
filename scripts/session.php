<?php
/**
 * session.php — доступ навыка к браузеру.
 *
 * Основной режим — настоящий Chrome пользователя с включённой отладкой
 * (chrome://inspect/#remote-debugging): антибот сайта доверяет обычному профилю, проверка
 * не появляется, рабочая вкладка фоновая, фокус не забирается.
 *
 *   php session.php --attach    подключиться к Chrome пользователя (демон, одно соединение), создать рабочую вкладку
 *   php session.php --check     жив ли доступ (stdout: {ok, state, mode})
 *   php session.php --detach    закрыть рабочую вкладку
 *   php session.php --stop      остановить демон (закрыть CDP-соединение с Chrome)
 *
 * Запасной режим — отдельное окно Chrome с remote-debugging-port (машина без переключателя
 * отладки): антибот требует прохождения проверки при каждом запуске окна, её проходит человек.
 *
 *   php session.php --login [--timeout 300]   открыть окно, дождаться проверки, уменьшить
 *   php session.php --close                   закрыть окно
 */
declare(strict_types=1);

require_once __DIR__ . '/../shared/EDClient.php';

$args = EDClient::args($argv);
$mode = $args['_'][0] ?? null;
foreach (['attach', 'detach', 'check', 'login', 'close', 'stop'] as $m) {
    if (($args[$m] ?? false) === true) {
        $mode = $m;
    }
}
$mode ??= 'check';

if ($mode === 'detach') {
    EDClient::out(['mode' => 'detach'] + EDClient::detach());
}
if ($mode === 'stop') {
    EDClient::out(['mode' => 'stop'] + EDClient::stopDaemon());
}
if ($mode === 'close') {
    EDClient::out(['mode' => 'close'] + EDClient::closeBrowser());
}

if ($mode === 'attach') {
    // защита от случайного attach (суб-агентом по подсказке): нужен явный флаг
    if (($args['allow-user-chrome'] ?? false) !== true) {
        EDClient::fail('Chrome пользователя — только по явной просьбе пользователя; по умолчанию окно навыка', ['mode' => 'attach', 'hint' => 'php <skill-dir>/scripts/session.php --login (окно, основной режим). --attach --allow-user-chrome — только если пользователь явно просит свой Chrome']);
    }
    // явный opt-in в Chrome пользователя: снимаем режим отдельного окна
    $cfg = EDClient::config();
    if (!empty($cfg['prefer_window'])) {
        $cfg['prefer_window'] = false;
        EDClient::saveConfig($cfg);
    }
    $r = EDClient::attach();
    if (!$r['ok']) {
        EDClient::fail('Chrome пользователя не доступен: ' . ($r['state'] ?? '?'), ['mode' => 'attach'] + $r);
    }
    EDClient::out(['mode' => 'attach'] + $r + ['note' => 'навык читает сайт из фоновой вкладки твоего Chrome; окно и фокус не трогает. Демон держит ОДНО соединение с Chrome: подтверждение доступа спрашивается один раз, повторных диалогов на каждый запрос нет. Выключить отладку или закрыть вкладку можно в любой момент — --check покажет; --stop останавливает демон.']);
}

if ($mode === 'check') {
    $real = EDClient::cdpWs() !== null;
    $r = EDClient::browserState(EDClient::BASE . '/');
    $st = $r['state'] ?? 'no-browser';
    if ($st !== 'content') {
        EDClient::fail('браузер не читает сайт: ' . $st, ['mode' => 'check', 'browser' => $real ? 'user-chrome' : (EDClient::debugPort() !== null ? 'window' : null)] + $r + [
            'hint' => $real ? 'рабочая вкладка создана/проверена, сайт ответил ' . $st . ': пройди проверку в Chrome' : ($st === 'no-browser' ? 'php <skill-dir>/scripts/session.php --login (окно, основной режим); --attach --allow-user-chrome — только по явной просьбе пользователя' : 'пройди проверку или перезапусти --login'),
        ]);
    }
    EDClient::out(['mode' => 'check', 'browser' => $real ? 'user-chrome' : 'window'] + $r);
}

// -- login (запасной режим): отдельное окно Chrome, проверку проходит человек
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
    // лёгкий режим: чистый профиль, одна вкладка, без фоновых сервисов и отчётов.
    // GPU и sandbox НЕ отключаем — антибот проверяет отпечаток; headless тоже нельзя.
    '--disable-background-networking', '--disable-sync', '--disable-extensions',
    '--disable-component-update', '--disable-default-apps', '--disable-breakpad',
    '--disable-domain-reliability', '--no-pings', '--mute-audio',
    '--disable-features=Translate,MediaRouter,OptimizationHints,BackForwardCache,AcceptCHFrame',
    // вкладка живёт, даже когда окно за другими окнами (пользователь продолжает работать)
    '--disable-backgrounding-occluded-windows', '--disable-renderer-backgrounding',
    '--renderer-process-limit=2', '--js-flags=--max-old-space-size=384',
    '--user-data-dir=' . escapeshellarg($profile),
    '--remote-debugging-port=' . $port,
    '--window-size=1000,760', '--window-position=300,150',
    escapeshellarg(EDClient::BASE . '/'),
    '> /dev/null 2>&1 & echo $!',
]);
fwrite(STDERR, "Открываю Chrome (порт {$port}, профиль {$profile}). Если появится проверка — пройди её в окне; жду до {$timeout} с, затем окно уменьшится само.\n");
$pid = (int)trim((string)shell_exec($cmd));
$tmp = sys_get_temp_dir() . '/ed-state-' . getmypid() . '.json';
$deadline = microtime(true) + $timeout;
$state = 'starting';
while (microtime(true) < $deadline) {
    usleep(1000000);
    $cmdArr = ['NODE_PATH=' . escapeshellarg($modules), escapeshellarg($node), escapeshellarg(__DIR__ . '/browser.cjs'), '--port', $port, '--url', escapeshellarg(EDClient::BASE . '/'), '--wait', '1', '--out', escapeshellarg($tmp)];
    $wid0 = EDClient::config()['worker_target_id'] ?? '';
    if ($wid0 !== '') { $cmdArr[] = '--worker'; $cmdArr[] = escapeshellarg($wid0); }
    $out = [];
    exec(implode(' ', $cmdArr) . ' 2>/dev/null', $out, $rc);
    $j = json_decode((string)(end($out) ?: ''), true) ?: [];
    $state = $j['state'] ?? 'starting';
    // сохраняем рабочую вкладку сразу: следующие вызовы переиспользуют её и не плодят окон/вкладок
    if (!empty($j['worker_target_id']) && (EDClient::config()['worker_target_id'] ?? null) !== $j['worker_target_id']) {
        $cfg0 = EDClient::config();
        $cfg0['worker_target_id'] = (string)$j['worker_target_id'];
        EDClient::saveConfig($cfg0);
    }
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
$cfg['prefer_window'] = true; // окно — основной режим: Chrome пользователя не трогаем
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
    'note' => 'режим окна (основной): отдельный лёгкий Chrome со своим профилем, окно уменьшено. Не закрывай и не сворачивай его (можно убрать за другие окна). Chrome пользователя навык не трогает. Вернуться к нему — явный --attach.',
]);
