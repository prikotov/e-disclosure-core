<?php
/**
 * Раннер тестов e-disclosure-core: запускает тестовые файлы, сводит код выхода.
 * Один тестовый файл — на один тестируемый: scripts/xxx.php → tests/xxx.php.
 * Новый скрипт — новый tests/xxx.php и строка в списке $tests.
 * Запуск: php tests/run.php. Код выхода 0/1.
 */
declare(strict_types=1);

$tests = ['docs/skill-md.php', 'shared/client.php', 'scripts/cli.php', 'scripts/daemon.php', 'scripts/cdp-lib.php'];
$fail = [];
foreach ($tests as $t) {
    $o = [];
    exec('php ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $o, $rc);
    echo ($rc === 0 ? 'OK  ' : 'FAIL ') . $t . "
";
    if ($rc !== 0) {
        $fail[] = $t;
        echo implode("
", $o), "
";
    }
}
if ($fail !== []) {
    exit(1);
}
