<?php
/**
 * Общий клиент e-disclosure-core: конфиг сессии, HTTP через curl, распознавание
 * заглушек антибота, разбор HTML. PHP 8.1+, ext-curl, ext-mbstring. Без composer.
 *
 * Сайт защищён антиботом (JS-challenge + captcha «разверните картинку»), который
 * распознаёт headless-браузеры. Данные читаются с cookies сессии, прошедшей
 * проверку человеком (scripts/session.php --login). Токенов и ключей нет.
 */
declare(strict_types=1);

final class EDClient
{
    public const BASE = 'https://e-disclosure.ru';
    public const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    public const CONFIG_NAME = '.e-disclosure-core.config.json';
    public const ENV_CONFIG = 'E_DISCLOSURE_CORE_CONFIG';
    public const ENV_COOKIE = 'E_DISCLOSURE_COOKIE';
    public const ENV_PLAYWRIGHT_MODULES = 'E_DISCLOSURE_CORE_PLAYWRIGHT_MODULES';

    /** @var array<string,mixed>|null */
    private static ?array $config = null;
    private static ?string $configPath = null;

    // ------------------------------------------------------------------
    // Конфиг
    // ------------------------------------------------------------------

    /** Путь к конфигу: env, затем дотфайл в каталоге запуска и его родителях (до 4 уровней). */
    public static function configPath(?string $cwd = null): ?string
    {
        if (self::$configPath !== null) {
            return self::$configPath;
        }
        $env = getenv(self::ENV_CONFIG);
        if (is_string($env) && $env !== '') {
            return self::$configPath = $env;
        }
        $dir = realpath($cwd ?? getcwd() ?: '.') ?: '/';
        for ($i = 0; $i < 5; $i++) {
            $p = $dir . '/' . self::CONFIG_NAME;
            if (is_file($p)) {
                return self::$configPath = $p;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return self::$configPath = null;
    }

    /** Конфиг навыка: {cookie: "name=value; …", user_agent: "…"}. Пустой массив — конфига нет. */
    public static function config(?string $path = null): array
    {
        if (self::$config !== null && $path === null) {
            return self::$config;
        }
        $path ??= self::configPath();
        if ($path === null || !is_file($path)) {
            return self::$config = [];
        }
        $j = json_decode((string)file_get_contents($path), true);
        return self::$config = is_array($j) ? $j : [];
    }

    public static function saveConfig(array $cfg, ?string $path = null): string
    {
        $path ??= self::configPath() ?? ((getcwd() ?: '.') . '/' . self::CONFIG_NAME);
        file_put_contents($path, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        chmod($path, 0600);
        self::$config = null;
        self::$configPath = null;
        return $path;
    }

    /** Cookie-строка: env E_DISCLOSURE_COOKIE важнее конфига. Null — сессии нет. */
    public static function cookie(): ?string
    {
        $env = getenv(self::ENV_COOKIE);
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }
        $c = (string)(self::config()['cookie'] ?? '');
        return trim($c) !== '' ? trim($c) : null;
    }

    public static function userAgent(): string
    {
        $ua = (string)(self::config()['user_agent'] ?? '');
        return trim($ua) !== '' ? trim($ua) : self::UA;
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    /**
     * GET или POST (form-urlencoded). Возвращает status/body/url/content_type.
     * Бросает EDException только по транспорту; заглушки проверяет state()/page().
     *
     * @param array<string,string>|null $form
     */
    public static function fetch(string $url, ?array $form = null, int $timeout = 30, array $headers = []): array
    {
        $ch = curl_init($url);
        $h = array_merge([
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: ru-RU,ru;q=0.9,en;q=0.8',
            'Cache-Control: no-cache',
            'Pragma: no-cache',
        ], $headers);
        $cookie = self::cookie();
        if ($cookie !== null) {
            $h[] = 'Cookie: ' . $cookie;
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => self::userAgent(),
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($form !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($form);
        }
        if ($form !== null) {
            $opts[CURLOPT_HTTPHEADER][] = 'X-Requested-With: XMLHttpRequest';
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            throw new EDException("curl: {$err}", 'transport', ['errno' => $errno, 'url' => $url]);
        }
        $r = [
            'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => (string)$body,
            'url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'content_type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
        ];
        curl_close($ch);
        return $r;
    }

    // ------------------------------------------------------------------
    // Состояние ответа
    // ------------------------------------------------------------------

    /** Чем ответил сайт: content | challenge | captcha | forbidden | empty. */
    public static function state(array $r): string
    {
        $b = (string)($r['body'] ?? '');
        if ($b === '') {
            return 'empty';
        }
        if (str_contains($b, 'id_spinner') || str_contains($b, '/exhkqyad')) {
            return 'challenge';
        }
        if (str_contains($b, 'sp_rotated_captcha') || str_contains($b, 'Разверните картинку') || str_contains($b, 'id_captcha_frame_div')) {
            return 'captcha';
        }
        if (str_contains($b, '<h1>Forbidden</h1>') || str_contains($b, 'REQUEST-ID')) {
            return 'forbidden';
        }
        if (($r['status'] ?? 200) !== 200) {
            return 'http_' . (int)($r['status'] ?? 0);
        }
        if (mb_strlen($b) < 1500 && !str_contains($b, '<title>')) {
            return 'empty';
        }
        return 'content';
    }

    /** Страница с гарантией содержимого; заглушка — исключение с подсказкой. */
    public static function page(string $url, ?array $form = null, int $timeout = 30): string
    {
        $r = self::fetch($url, $form, $timeout);
        $s = self::state($r);
        if ($s !== 'content') {
            throw new EDException("e-disclosure: {$s} ({$r['status']}, " . strlen((string)$r['body']) . ' Б)', $s, [
                'url' => $r['url'],
                'hint' => match ($s) {
                    'challenge', 'captcha' => 'сессия истекла или не создана: php <skill-dir>/scripts/session.php --login (откроет окно Chrome — пройди проверку руками)',
                    'forbidden' => 'IP отклонён антиботом: подожди 10–15 минут, не повторяй запросы сериями; при повторе — прокси (web-research-fallback)',
                    default => 'проверь доступ к сайту и сессию: session.php --check',
                },
            ]);
        }
        return (string)$r['body'];
    }

    // ------------------------------------------------------------------
    // Разбор (чистые функции)
    // ------------------------------------------------------------------

    /** Текст без тегов, с нормализацией пробелов и неразрывных пробелов. */
    public static function text(string $s): string
    {
        $s = preg_replace('~<script\b[^>]*>.*?</script>~ius', ' ', $s) ?? $s;
        $s = preg_replace('~<style\b[^>]*>.*?</style>~ius', ' ', $s) ?? $s;
        $s = preg_replace('~<br\s*/?>~i', ' ', $s) ?? $s;
        $s = preg_replace('~</(p|div|li|tr|h\d)>~i', ' ', $s) ?? $s;
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', $s);
        return trim(preg_replace('~\s+~u', ' ', $s) ?? $s);
    }

    /** Число из строки: «1 234,56» → 1234.56; пустое — null. */
    public static function num(string $s): ?float
    {
        $s = trim(str_replace(["\xC2\xA0", ' '], '', $s));
        if ($s === '' || $s === '-') {
            return null;
        }
        $s = str_replace(',', '.', $s);
        return is_numeric($s) ? (float)$s : null;
    }

    /** Дата ДД.ММ.ГГГГ (и время) → ISO ГГГГ-ММ-ДД[ ЧЧ:ММ:СС]; иначе null. */
    public static function isoDate(string $s): ?string
    {
        if (preg_match('~(\d{2})\.(\d{2})\.(\d{4})(?:\s+(\d{2}):(\d{2})(?::(\d{2}))?)?~u', $s, $m)) {
            $out = "{$m[3]}-{$m[2]}-{$m[1]}";
            if (isset($m[4])) {
                $out .= ' ' . $m[4] . ':' . ($m[5] ?? '00') . ':' . ($m[6] ?? '00');
            }
            return $out;
        }
        return null;
    }

    /** Абсолютный URL из href. */
    public static function abs(string $href): string
    {
        $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $p = parse_url($href);
        if (isset($p['scheme'])) {
            return str_starts_with($href, self::BASE) || str_starts_with($href, 'https://www.e-disclosure.ru') ? $href : '';
        }
        return self::BASE . ($href !== '' && $href[0] !== '/' ? '/' : '') . $href;
    }

    // ------------------------------------------------------------------
    // CLI
    // ------------------------------------------------------------------

    /** Успех: JSON в stdout, код 0. */
    public static function out(array $j): never
    {
        echo json_encode($j + ['ok' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
        exit(0);
    }

    /** Отказ: JSON с ok=false в stdout, код 1. */
    public static function fail(string $error, array $extra = [], int $code = 1): never
    {
        fwrite(STDERR, "ОШИБКА: {$error}\n");
        echo json_encode(['ok' => false, 'error' => $error] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit($code);
    }

    /** Аргументы CLI: --key value | --flag; позиционные — в '_'. */
    public static function args(array $argv): array
    {
        $o = ['_' => []];
        for ($i = 1; $i < count($argv); $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--')) {
                $k = substr($a, 2);
                $v = ($argv[$i + 1] ?? null);
                if ($v !== null && !str_starts_with($v, '--')) {
                    $o[$k] = $v;
                    $i++;
                } else {
                    $o[$k] = true;
                }
            } else {
                $o['_'][] = $a;
            }
        }
        return $o;
    }

    public static function opt(array $args, string $key, $default = null)
    {
        return $args[$key] ?? $default;
    }

    // ------------------------------------------------------------------
    // Playwright (для session.php)
    // ------------------------------------------------------------------

    public static function nodeBin(): ?string
    {
        $out = [];
        exec('command -v node 2>/dev/null', $out, $rc);
        return $rc === 0 && isset($out[0]) && trim($out[0]) !== '' ? trim($out[0]) : null;
    }

    /** Каталог node_modules с playwright: env, затем дотфайл-каталоги проекта, затем кэш npx. */
    public static function playwrightModules(?string $cwd = null, ?string $skillDir = null, ?string $home = null): ?string
    {
        $env = getenv(self::ENV_PLAYWRIGHT_MODULES);
        if (is_string($env) && $env !== '') {
            return is_dir(rtrim($env, '/') . '/playwright') ? rtrim($env, '/') : null;
        }
        $dir = realpath($cwd ?? getcwd() ?: '.') ?: '/';
        for ($i = 0; $i < 5; $i++, $dir = dirname($dir)) {
            if (is_dir($dir . '/node_modules/playwright')) {
                return $dir . '/node_modules';
            }
            if (dirname($dir) === $dir) {
                break;
            }
        }
        if ($skillDir !== null && is_dir($skillDir . '/node_modules/playwright')) {
            return $skillDir . '/node_modules';
        }
        $home = $home ?? (getenv('HOME') ?: null);
        if (is_string($home) && $home !== '') {
            foreach (glob($home . '/.npm/_npx/*/node_modules/playwright', GLOB_ONLYDIR) ?: [] as $hit) {
                return dirname($hit);
            }
        }
        return null;
    }
}

final class EDException extends RuntimeException
{
    public function __construct(string $message, public readonly string $state, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
