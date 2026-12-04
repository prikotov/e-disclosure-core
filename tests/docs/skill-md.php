<?php
/**
 * Офлайн-тесты e-disclosure-core: структура SKILL.md. Сеть не трогают.
 * Запуск: php tests/docs/skill-md.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

// SKILL.md: frontmatter и обязательные разделы
$skill = (string)file_get_contents(dirname(__DIR__, 2) . '/SKILL.md');
$lines = explode("
", $skill);
check(($lines[0] ?? '') === '---', 'SKILL.md: frontmatter открывается');
check(str_starts_with($lines[1] ?? '', 'name: e-disclosure-core'), 'SKILL.md: name');
check(str_starts_with($lines[2] ?? '', 'description: "'), 'SKILL.md: description в кавычках (иначе «: » внутри ломает YAML, и pi навык не грузит)');
check(str_ends_with(rtrim($lines[2] ?? ''), '"') && substr_count($lines[2] ?? '', '"') === 2, 'SKILL.md: description — одна пара кавычек, без внутренних');
check(mb_strlen(trim(substr($lines[2] ?? '', 13), '"')) <= 1024, 'SKILL.md: description до 1024 символов');
check(array_search('---', array_slice($lines, 1, 20), true) !== false, 'SKILL.md: frontmatter закрывается');
foreach (['Когда использовать', 'Как использовать', 'Результат', 'Правила для агента'] as $h) {
    check(str_contains($skill, '## ' . $h), "SKILL.md: раздел {$h}");
}
check(substr_count($skill, "
") <= 500, 'SKILL.md: до 500 строк — рекомендация Agent Skills');
check((bool)preg_match('/^hash: [0-9a-f]{64}$/m', $skill), 'SKILL.md: hash заполнен');
check(!str_contains($skill, '{{'), 'SKILL.md: плейсхолдеры заполнены');

testFinish('docs');
