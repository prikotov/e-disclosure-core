---
name: e-disclosure-core
description: e-disclosure.ru — Центр раскрытия корпоративной информации (Интерфакс, уполномочен Банком России): поиск эмитента, существенные факты (созыв и итоги собраний, дивиденды, крупные сделки, выкуп и делистинг), сообщения эмитентов, отчётность, документы. Применяй, когда нужны официальные корпоративные события по эмитенту с датой публикации. Сайт под антиботом: данные читаются через сессию, прошедшую проверку человеком — session.php --login.
license: MIT
# необязательное поле; нет зависимостей — удали строку
depends_on: []
package: https://github.com/prikotov/e-disclosure-core
version: 0.1.0
updated: 2026-12-04 02:30 UTC
# pending; пересчитай после заполнения плейсхолдеров
hash: 6c67d59e88e64a8c223b89c8849c2797e3b764f80b909458f4bcc0b2c0d54817
---

# E-Disclosure Core

Этот навык для {{for-whom}}.

## Когда использовать

- {{situation-1}}
- {{situation-2}}
- {{situation-3}}

## Как использовать

`<skill-dir>` — каталог этого SKILL.md, подставь его в команду.

**Шаг 1: {{step-1}}**

{{instruction-1}}

```bash
php <skill-dir>/scripts/{{script-1}}.php --{{option-1}} {{option-1-value}}
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--{{option-1}}` | {{option-1-desc}} | {{option-1-values}} | {{option-1-default}} |

Результат шага: {{step-1-result}}.

```bash
# {{example-1-comment}}
php <skill-dir>/scripts/{{script-1}}.php {{example-1-args}}
```

**Шаг 2: {{step-2}}**

{{instruction-2}}

## Результат

stdout — JSON; прогресс и предупреждения — в stderr. Код выхода 0/1.
Что и где получаем: {{result}}.

| Поле | Что значит |
|------|------------|
| {{field-1}} | {{field-1-desc}} |

## Правила для агента

- {{rule-1}}
- Действия при выходе за границы навыка: {{rule-out-of-bounds}}.
