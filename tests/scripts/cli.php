<?php
/**
 * Офлайн-тесты CLI e-disclosure-core: отказы без аргументов (код 1, JSON ok=false), отказ без окна
 * браузера (no-browser, без сети). Запуск: php tests/scripts/cli.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

$scripts = dirname(__DIR__, 2) . '/scripts';
$run = static function (string $script, string $args = '', array $env = []) use ($scripts): array {
    $o = [];
    $e = '';
    foreach ($env as $k => $v) {
        $e .= $k . '=' . escapeshellarg($v) . ' ';
    }
    exec($e . 'php ' . escapeshellarg($scripts . '/' . $script) . ' ' . $args . ' 2>/dev/null', $o, $rc);
    // stdout может быть многострочным (PRETTY_PRINT): берём от первой «{» до конца
    $txt = implode("\n", $o);
    $k = strpos($txt, '{');
    $j = $k === false ? null : json_decode(substr($txt, $k), true);
    return [$rc, is_array($j) ? $j : null];
};
$noNet = ['E_DISCLOSURE_CORE_CONFIG' => '/nonexistent/e-disclosure.json', 'E_DISCLOSURE_COOKIE' => '', 'E_DISCLOSURE_CDP_PORT' => '1', 'E_DISCLOSURE_DEVTOOLS_ACTIVE_PORT' => '/nonexistent/DevToolsActivePort']; // порт 1 и нет файла отладки — без браузера и без сети

foreach ([
    ['search.php', '--query ""', 'нужен --query'],
    ['company.php', '', 'нужен --id'],
    ['events.php', '', 'нужен --id'],
    ['event.php', '--id "bad id!"', 'нужен --id <pseudoGUID>'],
    ['documents.php', '', 'нужен --id'],
    ['download.php', '--file-id 1', 'нужны --file-id'],
    ['search-messages.php', '--query ""', 'нужен --query'],
] as [$script, $args, $needle]) {
    [$rc, $j] = $run($script, $args, $noNet);
    check($rc === 1 && ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), $needle), "{$script}: без аргументов → код 1, «{$needle}»");
}

// без окна браузера: запросы не выходят в сеть, отвечают no-browser
foreach (['company.php --id 4834', 'event.php --id=-Cp4FHiDXEUCkbiptKEYX-Cg-B-B', 'today.php', 'session.php --check'] as $cmd) {
    [$script, $args] = array_pad(explode(' ', $cmd, 2), 2, '');
    [$rc, $j] = $run($script, $args, $noNet);
    check($rc === 1 && (($j['state'] ?? '') === 'no-browser' || str_contains((string)($j['error'] ?? ''), 'no-browser')), "{$cmd}: без окна → no-browser, код 1");
}
[$rc, $j] = $run('search.php', '--query "ЛСР"', $noNet);
check($rc === 1 && str_contains((string)($j['error'] ?? ''), 'no-browser') && str_contains((string)($j['hint'] ?? ''), '--login'), 'search.php: no-browser с подсказкой --login');
[$rc, $j] = $run('search-messages.php', '--query "дивиденд" --from 2026-01-01', $noNet);
check($rc === 1 && str_contains((string)($j['error'] ?? ''), 'DD.MM.YYYY'), 'search-messages.php: плохой формат даты → отказ');
[$rc, $j] = $run('search-messages.php', '--query "дивиденд"', $noNet);
check($rc === 1 && (($j['state'] ?? '') === 'no-browser' || str_contains((string)($j['error'] ?? ''), 'окно навыка')), 'search-messages.php: без окна → отказ');
[$rc, $j] = $run('events.php', '--id 4834', $noNet);
check($rc === 1 && str_contains((string)($j['error'] ?? ''), 'no-browser'), 'events.php: no-browser');
[$rc, $j] = $run('session.php', '--close', $noNet);
check($rc === 0 && ($j['mode'] ?? '') === 'close', 'session.php --close: код 0 и closed');
[$rc, $j] = $run('session.php', '--attach', $noNet);
check($rc === 1 && str_contains((string)($j['error'] ?? ''), 'явной просьбе') && str_contains((string)($j['hint'] ?? ''), '--login'), 'session.php --attach без флага: отказ (защита от случайного attach суб-агентом)');
[$rc, $j] = $run('session.php', '--attach --allow-user-chrome', $noNet);
check($rc === 1 && ($j['state'] ?? '') === 'no-browser' && str_contains((string)($j['hint'] ?? ''), 'chrome://inspect'), 'session.php --attach --allow-user-chrome без отладки: no-browser с подсказкой chrome://inspect');
[$rc, $j] = $run('session.php', '--detach', $noNet);
check($rc === 0 && ($j['mode'] ?? '') === 'detach', 'session.php --detach: код 0');

testFinish('e-disclosure-core scripts');
