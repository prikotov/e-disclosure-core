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
    public const ENV_CHROME = 'E_DISCLOSURE_CORE_CHROME';
    public const ENV_CDP_PORT = 'E_DISCLOSURE_CDP_PORT';
    public const ENV_MODE = 'E_DISCLOSURE_CORE_MODE';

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
     * GET или POST (form-urlencoded). Возвращает status/body/url/content_type/state.
     * Через окно Chrome (debug_port в конфиге или env E_DISCLOSURE_CDP_PORT) — браузерный режим,
     * иначе curl с cookie (для сайтов без антибота и тестов). Бросает EDException только по транспорту.
     *
     * @param array<string,string>|null $form
     */
    public static function fetch(string $url, ?array $form = null, int $timeout = 30, array $headers = [], ?int $captchaWait = null): array
    {
        if (self::cdpWs() !== null || self::debugPort() !== null) {
            return self::browserFetch($url, $form, $timeout, $captchaWait);
        }
        return self::fetchCurl($url, $form, $timeout, $headers);
    }

    /** curl с cookie (для сайтов без антибота и офлайн-тестов). */
    public static function fetchCurl(string $url, ?array $form = null, int $timeout = 30, array $headers = []): array
    {
        if (getenv('E_DISCLOSURE_BASE_URL')) {
            $url = preg_replace('~^https://(www\.)?e-disclosure\.ru~', rtrim(getenv('E_DISCLOSURE_BASE_URL'), '/'), $url) ?? $url;
        }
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
            /* curl_close: no-op с PHP 8.0; убрано — deprecated в 8.5 */
            throw new EDException("curl: {$err}", 'transport', ['errno' => $errno, 'url' => $url]);
        }
        $r = [
            'status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => (string)$body,
            'url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
            'content_type' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
        ];
        /* curl_close: no-op с PHP 8.0; убрано — deprecated в 8.5 */
        return $r;
    }

    // ------------------------------------------------------------------
    // Состояние ответа
    // ------------------------------------------------------------------

    /** Чем ответил сайт: content | challenge | captcha | forbidden | empty. */
    public static function state(array $r): string
    {
        if (str_starts_with((string)($r['state'] ?? ''), 'no-browser')) {
            return 'no-browser';
        }
        $b = (string)($r['body'] ?? '');
        if ($b === '') {
            // браузерный режим уже классифицировал ответ (captcha/challenge/short), тела нет
            return isset($r['state']) && is_string($r['state']) && $r['state'] !== '' ? $r['state'] : 'empty';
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
    public static function page(string $url, ?array $form = null, int $timeout = 30, ?int $captchaWait = null): string
    {
        $r = self::fetch($url, $form, $timeout, [], $captchaWait);
        $s = self::state($r);
        if ($s !== 'content') {
            throw new EDException("e-disclosure: {$s} (" . ($r['status'] ?? '-') . ', ' . strlen((string)($r['body'] ?? '')) . ' Б)', $s, [
                'url' => $r['url'] ?? $url,
                'hint' => match ($s) {
                    'no-browser' => self::debugPort() === null ? 'Chrome пользователя не доступен: включи chrome://inspect/#remote-debugging (разреши подключение) и выполни session.php --attach; либо запасной режим --login' : 'окно Chrome навыка не открыто: php <skill-dir>/scripts/session.php --login',
                    'challenge', 'captcha' => 'проверка антибота не пройдена: пройди её в окне Chrome навыка (session.php --check покажет состояние); если окно закрыто — --login',
                    'forbidden' => 'IP отклонён антиботом: подожди 10–15 минут, не повторяй запросы сериями; при повторе — прокси (web-research-fallback)',
                    default => 'проверь окно и сессию: session.php --check',
                },
            ]);
        }
        return (string)$r['body'];
    }

    // ------------------------------------------------------------------
    // Окно Chrome (браузерный режим)
    // ------------------------------------------------------------------

    public const ENV_DEVTOOLS_PORT_FILE = 'E_DISCLOSURE_DEVTOOLS_ACTIVE_PORT';

    /**
     * WebSocket отладки настоящего Chrome пользователя (chrome://inspect/#remote-debugging):
     * env E_DISCLOSURE_CDP_WS, затем файл DevToolsActivePort профиля (две строки: порт и путь).
     * Null — отладка не включена или Chrome закрыт.
     */
    /** Режим отдельного окна (свой профиль, не трогать Chrome пользователя): env E_DISCLOSURE_CORE_MODE=window или конфиг prefer_window=true. */
    public static function preferWindow(): bool
    {
        $env = getenv(self::ENV_MODE);
        if (is_string($env) && strtolower($env) === 'window') {
            return true;
        }
        return (bool)(self::config()['prefer_window'] ?? false);
    }

    public static function cdpWs(): ?string
    {
        if (self::preferWindow()) {
            return null; // режим окна: Chrome пользователя не детектим и не трогаем
        }
        $env = getenv('E_DISCLOSURE_CDP_WS');
        if (is_string($env) && str_starts_with($env, 'ws://')) {
            return $env;
        }
        $file = getenv(self::ENV_DEVTOOLS_PORT_FILE) ?: (getenv('HOME') ?: '') . '/.config/google-chrome/DevToolsActivePort';
        if (!is_string($file) || !is_file($file)) {
            return null;
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string)file_get_contents($file))), static fn(string $l): bool => $l !== ''));
        if (count($lines) < 2 || !ctype_digit($lines[0])) {
            return null;
        }
        $port = (int)$lines[0];
        $path = str_starts_with($lines[1], '/') ? $lines[1] : '/devtools/browser/' . $lines[1];
        // порт жив?
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
        if ($sock === false) {
            return null;
        }
        fclose($sock);
        return "ws://127.0.0.1:{$port}{$path}";
    }

    /** Порт CDP открытого окна (запасной режим): env E_DISCLOSURE_CDP_PORT, затем конфиг debug_port. Null — окно не настроено. */
    public static function debugPort(): ?int
    {
        $env = getenv(self::ENV_CDP_PORT);
        if (is_string($env) && $env !== '' && ctype_digit($env)) {
            return (int)$env;
        }
        $p = self::config()['debug_port'] ?? null;
        return is_numeric($p) && (int)$p > 0 ? (int)$p : null;
    }

    // ------------------------------------------------------------------
    // Демон (настоящий Chrome пользователя): одно CDP-соединение на сессию
    // ------------------------------------------------------------------

    /**
     * Unix-сокет демона. Chrome с chrome://inspect/#remote-debugging спрашивает подтверждение
     * на КАЖДОЕ новое CDP-соединение, поэтому scripts/daemon.cjs держит одно соединение и
     * обслуживает вызовы через сокет; PHP-скрипты новых соединений не открывают.
     */
    public static function daemonSock(): string
    {
        $env = getenv('E_DISCLOSURE_CORE_SOCK');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache/e-disclosure-core/daemon.sock';
    }

    /** Запрос демону (NDJSON через unix-сокет). Null — демон не отвечает. */
    public static function daemonRequest(array $req, float $timeout = 30): ?array
    {
        $fp = @stream_socket_client('unix://' . self::daemonSock(), $errno, $errstr, 2);
        if ($fp === false) {
            return null;
        }
        stream_set_timeout($fp, (int)ceil($timeout));
        $req['id'] = uniqid('ed', true);
        fwrite($fp, json_encode($req, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $line = fgets($fp);
        fclose($fp);
        $j = is_string($line) ? json_decode(trim($line), true) : null;
        return is_array($j) ? $j : null;
    }

    /** Демон жив и отвечает на ping? */
    public static function daemonAlive(): bool
    {
        $r = self::daemonRequest(['op' => 'ping'], 3);
        return $r !== null && ($r['ok'] ?? false) === true;
    }

    /**
     * Поднять демон, если не запущен: одно подключение к Chrome (одно подтверждение доступа).
     * Живой демон не трогается. Мёртвый сокет демон убирает сам при старте.
     */
    public static function ensureDaemon(int $waitSec = 130): array
    {
        if (self::daemonAlive()) {
            return ['ok' => true, 'fresh' => false];
        }
        $ws = self::cdpWs();
        if ($ws === null) {
            return ['ok' => false, 'error' => 'no-browser'];
        }
        $node = self::nodeBin();
        $modules = self::playwrightModules(null, dirname(__DIR__));
        if ($node === null || $modules === null) {
            return ['ok' => false, 'error' => 'node/playwright не найдены'];
        }
        $sock = self::daemonSock();
        $dir = dirname($sock);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $log = $dir . '/daemon.log';
        $idle = (int)(getenv('E_DISCLOSURE_CORE_DAEMON_IDLE') ?: 1800);
        $wid = self::config()['worker_target_id'] ?? null;
        $cmd = 'NODE_PATH=' . escapeshellarg($modules) . ' ' . escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/daemon.cjs')
            . ' --ws ' . escapeshellarg($ws) . ' --sock ' . escapeshellarg($sock) . ' --idle ' . $idle . ' --timeout ' . ($waitSec * 1000)
            . (is_string($wid) && $wid !== '' ? ' --worker ' . escapeshellarg($wid) : '')
            . ' >> ' . escapeshellarg($log) . ' 2>&1 & echo $!';
        $pid = (int)trim((string)shell_exec($cmd));
        $deadline = microtime(true) + $waitSec;
        while (microtime(true) < $deadline) {
            usleep(300000);
            if (self::daemonAlive()) {
                return ['ok' => true, 'fresh' => true, 'pid' => $pid];
            }
            if ($pid > 0 && !posix_kill($pid, 0)) {
                break; // демон умер (отказ подключения) — дальше не ждём
            }
        }
        $tail = is_file($log) ? trim(implode("\n", array_slice(file($log) ?: [], -3))) : '';
        return ['ok' => false, 'error' => 'демон не поднялся: ' . ($tail !== '' ? $tail : 'таймаут'), 'pid' => $pid];
    }

    /** Остановить демон (session.php --stop). Соединение с Chrome закрывается. */
    public static function stopDaemon(): array
    {
        $r = self::daemonRequest(['op' => 'shutdown'], 5);
        return ['ok' => $r !== null && ($r['ok'] ?? false) === true, 'running' => $r !== null, 'response' => $r];
    }

    /** Chrome отвечает на порту? (CDP /json/version). */
    public static function browserAlive(?int $port = null): bool
    {
        $port ??= self::debugPort();
        if ($port === null) {
            return false;
        }
        $ch = curl_init("http://127.0.0.1:{$port}/json/version");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
        $b = curl_exec($ch);
        return is_string($b) && str_contains($b, 'Browser');
    }

    /** User-Agent открытого Chrome (из CDP /json/version) или null. */
    public static function browserUserAgent(?int $port = null): ?string
    {
        $port ??= self::debugPort();
        if ($port === null) {
            return null;
        }
        $ch = curl_init("http://127.0.0.1:{$port}/json/version");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
        $b = curl_exec($ch);
        $j = is_string($b) ? json_decode($b, true) : null;
        $ua = is_array($j) ? ($j['User-Agent'] ?? null) : null;
        return is_string($ua) && $ua !== '' ? $ua : null;
    }

    public static function chromeBin(): ?string
    {
        $env = getenv(self::ENV_CHROME);
        if (is_string($env) && is_string($env) && $env !== '' && is_executable($env)) {
            return $env;
        }
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $bin) {
            $out = [];
            exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null', $out, $rc);
            if ($rc === 0 && isset($out[0]) && $out[0] !== '') {
                return $out[0];
            }
        }
        return null;
    }

    public static function profileDir(): string
    {
        $env = getenv('E_DISCLOSURE_CORE_PROFILE');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return (getenv('HOME') ?: sys_get_temp_dir()) . '/.cache/e-disclosure-core/chrome-profile';
    }

    /** Свободный TCP-порт localhost. */
    public static function freePort(): int
    {
        for ($i = 0; $i < 20; $i++) {
            $sock = @fsockopen('127.0.0.1', 0, $errno, $errstr, 1);
            if ($sock === false) {
                break;
            }
            $name = stream_socket_get_name($sock, false) ?: ':0';
            fclose($sock);
            $port = (int)substr(strrchr($name, ':'), 1);
            if ($port > 0) {
                return $port;
            }
        }
        return 9335;
    }

    /**
     * Чтение через окно Chrome: GET или POST формы. Возвращает массив как fetch() + state.
     * captchaWait — сколько секунд ждать, пока человек пройдёт проверку (null — 180; 0 — не ждать).
     *
     * @param array<string,string>|null $form
     */
    public static function browserFetch(string $url, ?array $form = null, int $timeout = 30, ?int $captchaWait = null, string $mode = 'page'): array
    {
        $mode = in_array($mode, ['page', 'api', 'download'], true) ? $mode : 'page';
        $ws = self::cdpWs();
        $port = self::debugPort();
        $node = self::nodeBin();
        $modules = self::playwrightModules(null, dirname(__DIR__));
        if (($ws === null && $port === null) || $node === null || $modules === null) {
            return ['status' => 0, 'body' => '', 'url' => $url, 'content_type' => '', 'state' => 'no-browser'];
        }
        if ($ws === null && !self::browserAlive($port)) {
            return ['status' => 0, 'body' => '', 'url' => $url, 'content_type' => '', 'state' => 'no-browser'];
        }
        // тело страницы — через файл: exec() обрезает строку stdout ~73 КБ, HTML больше
        $tmp = sys_get_temp_dir() . '/ed-page-' . getmypid() . '-' . substr(md5($url), 0, 8) . '.html';
        @unlink($tmp);
        $wait = $captchaWait ?? 180;
        $wid = self::config()['worker_target_id'] ?? null;
        if ($ws !== null) {
            // настоящий Chrome: только через демон — одно CDP-соединение, без повторных подтверждений;
            // разовый browser.cjs здесь не используем: каждое его подключение = новый диалог доступа
            $d = self::ensureDaemon(130);
            if (!$d['ok']) {
                return ['status' => 0, 'body' => '', 'url' => $url, 'content_type' => '', 'state' => 'no-browser', 'hint' => 'демон не подключился к Chrome: ' . ($d['error'] ?? '?') . '; php <skill-dir>/scripts/session.php --attach'];
            }
            $j = self::daemonRequest(['op' => 'fetch', 'url' => $url, 'form' => $form, 'mode' => $mode, 'wait' => $wait, 'out' => $tmp, 'worker' => $wid], $wait + 90);
            if (!is_array($j)) {
                return ['status' => 0, 'body' => '', 'url' => $url, 'content_type' => '', 'state' => 'no-browser', 'hint' => 'демон не ответил; php <skill-dir>/scripts/session.php --check'];
            }
        } else {
            // запасное окно: своё, подтверждений доступа нет — разовый вызов допустим
            $cmd = [
                'NODE_PATH=' . escapeshellarg($modules),
                escapeshellarg($node), escapeshellarg(dirname(__DIR__) . '/scripts/browser.cjs'),
                '--port', escapeshellarg((string)$port), '--url', escapeshellarg($url), '--out', escapeshellarg($tmp),
                '--wait', (string)$wait,
            ];
            if ($mode !== 'page') {
                $cmd[] = '--' . $mode;
            }
            foreach ($form ?? [] as $k => $v) {
                $cmd[] = '--form';
                $cmd[] = escapeshellarg($k . '=' . $v);
            }
            if (is_string($wid) && $wid !== '') {
                $cmd[] = '--worker';
                $cmd[] = escapeshellarg($wid);
            }
            $out = [];
            exec(implode(' ', $cmd) . ' 2>/dev/null', $out, $rc);
            $j = json_decode((string)(end($out) ?: ''), true);
        }
        if (is_array($j) && !empty($j['worker_target_id']) && $j['worker_target_id'] !== $wid) {
            $cfg = self::config();
            $cfg['worker_target_id'] = (string)$j['worker_target_id'];
            self::saveConfig($cfg);
        }
        if ($mode === 'download') {
            $body = is_file($tmp) ? $tmp : ''; // путь к скачанному файлу; rename() делает download()
            $r0 = ['status' => (int)($j['status'] ?? 0), 'body' => $body, 'url' => $url, 'content_type' => (string)($j['content_type'] ?? ''), 'state' => (string)($j['state'] ?? 'empty'), 'elapsed_ms' => $j['elapsed_ms'] ?? null];
            if (!is_array($j)) {
                $r0['state'] = 'no-browser';
            }
            return $r0;
        }
        $body = is_file($tmp) ? (string)file_get_contents($tmp) : '';
        @unlink($tmp);
        if (!is_array($j)) {
            return ['status' => 0, 'body' => '', 'url' => $url, 'content_type' => '', 'state' => 'no-browser'];
        }
        return [
            'status' => (int)($j['status'] ?? 0),
            'body' => $body,
            'url' => (string)($j['url'] ?? $url),
            'content_type' => 'text/html',
            'state' => (string)($j['state'] ?? 'empty'),
            'elapsed_ms' => $j['elapsed_ms'] ?? null,
        ];
    }

    /**
     * JSON-API сайта внутри окна браузера: GET или POST формы. Возвращает разобранный JSON
     * или бросает EDException (state, http_N). Вызовы мимо сетевого стека страницы получают 403.
     *
     * @param array<string,string>|null $form
     */
    /** Поиск по сообщениям всех эмитентов (UI-автоматизация /poisk-po-soobshheniyam, окно навыка). */
    public static function seventsSearch(string $query, string $company = '', int $size = 20, int $page = 1, string $from = '', string $to = '', int $wait = 90): array
    {
        $port = self::debugPort();
        $node = self::nodeBin();
        $modules = self::playwrightModules(null, dirname(__DIR__));
        if ($port === null || $node === null || $modules === null) {
            throw new EDException('поиск сообщений требует окно навыка: php <skill-dir>/scripts/session.php --login', 'no-browser');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'ed-sevents-');
        $wid = (string)(self::config()['worker_target_id'] ?? '');
        $cmd = [
            'NODE_PATH=' . escapeshellarg($modules),
            escapeshellarg($node), escapeshellarg(dirname(__DIR__) . '/scripts/browser.cjs'),
            '--port', escapeshellarg((string)$port), '--sevents', '--out', escapeshellarg($tmp), '--wait', (string)$wait,
            '--query', escapeshellarg($query), '--company', escapeshellarg($company), '--size', (string)$size, '--page', (string)$page,
        ];
        if ($from !== '') { $cmd[] = '--from'; $cmd[] = escapeshellarg($from); }
        if ($to !== '') { $cmd[] = '--to'; $cmd[] = escapeshellarg($to); }
        if ($wid !== '') { $cmd[] = '--worker'; $cmd[] = escapeshellarg($wid); }
        $out = [];
        exec(implode(' ', $cmd) . ' 2>/dev/null', $out, $rc);
        $j = json_decode((string)(end($out) ?: ''), true);
        if (is_array($j) && !empty($j['worker_target_id']) && $j['worker_target_id'] !== $wid) {
            $cfg = self::config();
            $cfg['worker_target_id'] = (string)$j['worker_target_id'];
            self::saveConfig($cfg);
        }
        $body = is_file($tmp) ? (string)file_get_contents($tmp) : '';
        @unlink($tmp);
        if (!is_array($j) || empty($j['ok'])) {
            throw new EDException('поиск сообщений: ' . ($j['state'] ?? 'no-browser'), (string)($j['state'] ?? 'no-browser'), ['hint' => 'окно навыка: php <skill-dir>/scripts/session.php --login']);
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : [];
    }

    public static function api(string $pathOrUrl, ?array $form = null, ?int $captchaWait = null, bool $get = false): mixed
    {
        $url = str_starts_with($pathOrUrl, 'http') ? $pathOrUrl : self::BASE . (str_starts_with($pathOrUrl, '/') ? '' : '/') . $pathOrUrl;
        if ($get) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($form ?? []);
            $form = null;
        }
        $r = self::browserFetch($url, $form, 60, $captchaWait, 'api');
        if (self::cdpWs() === null && self::debugPort() === null) {
            // окно не настроено вовсе: curl (для сайтов без антибота и офлайн-тестов через env E_DISCLOSURE_BASE_URL);
            // настроено, но закрыто — остаёмся в no-browser, в сеть не идём
            $r = self::fetchCurl($url, $form, 60, ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']);
        }
        $st = (string)($r['state'] ?? 'content'); // браузерный режим уже классифицировал JSON; curl-режим проверяет декодирование
        if (!in_array($st, ['content', 'empty'], true) || ($st === 'content' && trim((string)$r['body']) === '')) {
            throw new EDException("e-disclosure api: {$st} ({$r['status']})", $st, ['url' => $url] + ($st === 'no-browser' ? ['hint' => 'окно Chrome навыка не открыто: php <skill-dir>/scripts/session.php --login'] : []));
        }
        $j = json_decode((string)$r['body'], true);
        if (!is_array($j)) {
            throw new EDException('e-disclosure api: ответ не JSON (' . substr((string)$r['body'], 0, 120) . ')', 'not_json', ['url' => $url]);
        }
        return $j;
    }

    /** Скачать файл (FileLoad.ashx?Fileid=N) в $target через окно браузера. Возвращает [bytes, content_type]. */
    public static function download(string $url, string $target, ?int $captchaWait = null): array
    {
        $url = self::abs($url);
        $r = self::browserFetch($url, null, 120, $captchaWait, 'download');
        $st = (string)($r['state'] ?? 'no-browser');
        if ($st !== 'content') {
            throw new EDException("e-disclosure download: {$st} ({$r['status']})", $st, ['url' => $url] + ($st === 'no-browser' ? ['hint' => 'окно Chrome навыка не открыто: php <skill-dir>/scripts/session.php --login'] : []));
        }
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        $tmp = (string)($r['body'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new EDException('e-disclosure download: файл не получен', 'empty', ['url' => $url]);
        }
        rename($tmp, $target);
        return ['bytes' => filesize($target), 'content_type' => (string)($r['content_type'] ?? '')];
    }

    /** Служебная команда browser.cjs: minimize | window-state. Настоящий Chrome — через демон, без нового соединения. */
    public static function windowCommand(string $command): array
    {
        $ws = self::cdpWs();
        $port = self::debugPort();
        $node = self::nodeBin();
        $modules = self::playwrightModules(null, dirname(__DIR__));
        if (($ws === null && $port === null) || $node === null || $modules === null || ($ws === null && !self::browserAlive($port))) {
            return ['ok' => false, 'state' => 'no-browser'];
        }
        $wid = self::config()['worker_target_id'] ?? null;
        if ($ws !== null) {
            if (!self::daemonAlive()) {
                return ['ok' => false, 'state' => 'no-browser', 'hint' => 'демон не запущен: session.php --attach'];
            }
            $j = self::daemonRequest(['op' => $command === 'minimize' ? 'shrink' : $command, 'worker' => $wid], 30);
            return is_array($j) ? $j : ['ok' => false, 'state' => 'no-browser'];
        }
        $cmd = ['NODE_PATH=' . escapeshellarg($modules), escapeshellarg($node), escapeshellarg(dirname(__DIR__) . '/scripts/browser.cjs'), '--port', escapeshellarg((string)$port), '--' . $command];
        if (is_string($wid) && $wid !== '') {
            $cmd[] = '--worker';
            $cmd[] = escapeshellarg($wid);
        }
        $out = [];
        exec(implode(' ', $cmd) . ' 2>/dev/null', $out, $rc);
        $j = json_decode((string)(end($out) ?: ''), true);
        return is_array($j) ? $j : ['ok' => false, 'state' => 'no-browser', 'rc' => $rc];
    }

    /** Состояние чтения без ожидания проверки: state ∈ content|challenge|captcha|forbidden|no-browser. */
    public static function browserState(string $url): array
    {
        $r = self::browserFetch($url, null, 30, 1);
        unset($r['body']);
        return $r;
    }

    /** Подключиться к настоящему Chrome: поднять демон (одно соединение = одно подтверждение), создать рабочую вкладку, запомнить targetId. */
    public static function attach(): array
    {
        $ws = self::cdpWs();
        if ($ws === null) {
            return ['ok' => false, 'state' => 'no-browser', 'hint' => 'включи в Chrome chrome://inspect/#remote-debugging (галочка «Allow remote debugging») и разреши подключение в диалоге; если Chrome запущен с другим профилем — задай E_DISCLOSURE_DEVTOOLS_ACTIVE_PORT=<путь к DevToolsActivePort>'];
        }
        $d = self::ensureDaemon(130);
        if (!$d['ok']) {
            return ['ok' => false, 'state' => 'no-browser', 'hint' => 'демон не подключился: ' . ($d['error'] ?? '?') . '; разреши подключение в диалоге Chrome и повтори --attach'];
        }
        $r = self::browserFetch(self::BASE . '/poisk-po-kompaniyam', null, 60, 10, 'page');
        $st = self::state($r);
        return ['ok' => $st === 'content', 'state' => $st, 'ws' => preg_replace('~/devtools/browser/.*~', '/devtools/browser/…', $ws), 'worker_target_id' => self::config()['worker_target_id'] ?? null, 'bytes' => strlen((string)($r['body'] ?? '')), 'daemon' => true, 'daemon_pid' => $d['pid'] ?? null]
            + ($st === 'content' ? [] : ['hint' => 'рабочая вкладка создана, но сайт ответил ' . $st . ': посмотри вкладку «Интерфакс» в Chrome, при проверке пройди её']);
    }

    /** Закрыть рабочую вкладку в настоящем Chrome (конфиг очищается от worker_target_id). Через демон — без нового соединения и диалога. */
    public static function detach(): array
    {
        $ws = self::cdpWs();
        $wid = self::config()['worker_target_id'] ?? null;
        $closed = false;
        $note = null;
        if ($ws !== null) {
            if (self::daemonAlive()) {
                $r = self::daemonRequest(['op' => 'detach', 'worker' => $wid], 30);
                $closed = ($r['closed'] ?? false) === true;
            } else {
                $note = 'демон не запущен: вкладка оставлена в Chrome (закрой вручную), новое соединение не открываем';
            }
        }
        $cfg = self::config();
        unset($cfg['worker_target_id']);
        $path = self::saveConfig($cfg);
        return ['closed' => $closed, 'worker_target_id' => $wid, 'config' => $path] + ($note !== null ? ['note' => $note] : []);
    }

    /** Закрыть окно Chrome навыка (запасной режим). */
    public static function closeBrowser(): array
    {
        $cfg = self::config();
        $pid = (int)($cfg['browser_pid'] ?? 0);
        $port = (int)($cfg['debug_port'] ?? 0);
        $killed = false;
        if ($pid > 0 && posix_kill($pid, 0)) {
            posix_kill($pid, 15);
            $killed = true;
        } elseif ($port > 0 && self::browserAlive($port)) {
            $out = [];
            exec("fuser -k {$port}/tcp 2>/dev/null", $out, $rc);
            $killed = $rc === 0;
        }
        unset($cfg['debug_port'], $cfg['browser_pid'], $cfg['cookie']);
        $path = self::saveConfig($cfg);
        return ['closed' => $killed, 'pid' => $pid ?: null, 'port' => $port ?: null, 'config' => $path];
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
        $s = str_replace("\xC2\xAD", '', $s); // мягкий перенос: «От­чет­ный» → «Отчетный»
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
    // Разбор страниц e-disclosure (чистые функции)
    // ------------------------------------------------------------------

    /** Карточка компании (portal/company.aspx): поля таблицы «Общие сведения», регистратор, разделы документов. */
    public static function parseCompanyCard(string $html): array
    {
        $card = [];
        if (preg_match('~<div id="cont_wrap" class="company-card">(.*?)(?:<div class="title_middle">Сведения о регистраторе>|<div class="pagingblock"|\z)~is', $html, $m)) {
            if (preg_match_all('~<tr><td class="field-name">(.*?)</td><td[^>]*>(.*?)</td></tr>~is', $m[1], $rows, PREG_SET_ORDER)) {
                foreach ($rows as $row) {
                    $card[self::text($row[1])] = self::text($row[2]);
                }
            }
        }
        if (preg_match('~<div class="title_middle">Сведения о регистраторе</div>(.*?)(?:<div class="title_middle">|<div class="pagingblock"|\z)~is', $html, $m2)) {
            $card['Регистратор'] = self::text($m2[1]);
        }
        if (preg_match('~<div class="infoblock">\s*<h2>(.*?)</h2>~is', $html, $h)) {
            $card['Название'] = self::text($h[1]);
        }
        $card['Разделы'] = self::parseSections($html);
        return $card;
    }

    /** Разделы документов компании: type → название (Устав, отчётность, собрания…). */
    public static function parseSections(string $html): array
    {
        $sections = [];
        if (preg_match_all('~href="(?:https?://(?:www\.)?e-disclosure\.ru)?/portal/files\.aspx\?id=\d+(?:&amp;|&)type=(\d+)"[^>]*>(.*?)</a>~is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $sections[(int)$x[1]] = self::text($x[2]);
            }
        }
        ksort($sections);
        return $sections;
    }

    /**
     * Сообщение (portal/event.aspx?EventId=…): guid, код, компания, тип, дата публикации, текст.
     * Вложения — ссылки FileLoad.ashx внутри текста.
     */
    public static function parseEvent(string $html): array
    {
        $e = ['guid' => null, 'code' => null, 'company' => null, 'type' => null, 'pub_date' => null, 'event_date' => null, 'title' => null, 'text' => '', 'attachments' => [], 'print_url' => null];
        if (preg_match('~event-id="([0-9a-fA-F-]{36})"~', $html, $m)) {
            $e['guid'] = strtolower($m[1]);
        }
        if (preg_match('~код сообщeния:&nbsp;(\d+)~u', $html, $m)) {
            $e['code'] = (int)$m[1];
        }
        if (preg_match('~<span class="date"[^>]*>(.*?)</span>~is', $html, $m)) {
            $e['pub_date'] = self::isoDate(self::text($m[1]));
        }
        if (preg_match('~<h2>(.*?)</h2>~is', $html, $m)) {
            $e['company'] = self::text($m[1]);
        }
        if (preg_match('~<h4>(.*?)</h4>~is', $html, $m)) {
            $e['type'] = self::text($m[1]);
        }
        if (preg_match('~Event/Print\?guid=([0-9a-fA-F-]{36})&(?:amp;)?source=\w+~', $html, $m)) {
            $e['print_url'] = self::BASE . '/Event/Print?guid=' . $m[1] . '&source=Newsfeed';
        }
        if (preg_match('~<div id="cont_wrap">(.*?)(?:<div class="(?:pagingblock|print-footer)|</body>)~is', $html, $m)) {
            $body = $m[1];
            if (preg_match_all('~href="((?:https?://(?:www\.)?e-disclosure\.ru)?/portal/FileLoad\.ashx\?Fileid=\d+)"[^>]*>(.*?)</a>~is', $body, $a, PREG_SET_ORDER)) {
                foreach ($a as $x) {
                    $e['attachments'][] = ['url' => self::abs($x[1]), 'file_id' => (int)(preg_replace('~\D~', '', (string)parse_url(self::abs($x[1]), PHP_URL_QUERY)) ?: 0), 'label' => self::text($x[2])];
                }
            }
            $text = self::text($body);
            $e['text'] = $text;
            $lines = preg_split("~(?<=\.)\s+(?=[А-ЯA-Z«\"(])~u", $text) ?: [];
            $e['title'] = $lines[0] ?? null;
            if (preg_match('~Дата наступления события[^?]*?\s(\d{2}\.\d{2}\.\d{4})~u', $text, $d)) {
                $e['event_date'] = self::isoDate($d[1]);
            }
        }
        return $e;
    }

    /** Список событий из api/events/page: нормализованные поля, отсортировано по дате публикации (убыв.). */
    public static function normalizeEvents(array $json): array
    {
        $out = [];
        foreach ($json as $e) {
            if (!is_array($e)) {
                continue;
            }
            $id = (string)($e['pseudoGUID'] ?? '');
            $out[] = [
                'id' => $id,
                'type' => isset($e['eventName']) ? self::text((string)$e['eventName']) : null,
                'pub_date' => self::isoDateTime((string)($e['pubDate'] ?? '')),
                'event_date' => self::isoDateTime((string)($e['eventDate'] ?? '')),
                'corrected' => (bool)($e['isCorrectedByAnotherEvent'] ?? false),
                'has_file' => !empty($e['fileIconName']),
                'url' => $id !== '' ? self::BASE . '/portal/event.aspx?EventId=' . $id : null,
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string)($b['pub_date'] ?? ''), (string)($a['pub_date'] ?? '')));
        return $out;
    }

    /** ISO-дата-время «2026-12-03T17:15:00.063» → «2026-12-03 17:15:00» (сайт отдаёт МСК). */
    public static function isoDateTime(string $s): ?string
    {
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?~', $s, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:" . ($m[6] ?? '00');
        }
        return null;
    }

    /** Список сообщений компаний за день (главная, «сегодняшние события»): компания, тип, EventId. */
    public static function parseTodayEvents(string $html): array
    {
        $items = [];
        if (preg_match_all('~<a [^>]*href="(?:https?://(?:www\.)?e-disclosure\.ru)?/portal/event\.aspx\?EventId=([\w-]+)"[^>]*>(.*?)</a>~is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                if (isset($items[$x[1]])) {
                    continue;
                }
                $items[$x[1]] = ['id' => $x[1], 'title' => self::text($x[2]), 'url' => self::BASE . '/portal/event.aspx?EventId=' . $x[1]];
            }
        }
        return array_values($items);
    }

    /** Раздел документов (portal/files.aspx?type=N): группы (заголовок) → документы (тип, период, даты, файл). */
    public static function parseDocuments(string $html): array
    {
        $groups = [];
        if (!preg_match('~<div id="cont_wrap"[^>]*>(.*?)</body>~is', $html, $m)) {
            return $groups;
        }
        $body = $m[1];
        $title = null;
        if (preg_match('~<div class="title_middle">Общие сведения</div>~', $body)) {
            return $groups;
        }
        $parts = preg_split('~<div class="title_middle">~', $body) ?: [];
        foreach ($parts as $part) {
            if (preg_match('~^(.*?)</div>~is', $part, $t)) {
                $title = self::text($t[1]);
            }
            if (!preg_match('~(<table[^>]*files-table.*?</table>)~is', $part, $tm)) {
                continue;
            }
            $docs = [];
            $headers = [];
            if (preg_match_all('~<th\b[^>]*>(.*?)</th>~is', $tm[1], $th)) {
                $headers = array_map(static fn(string $x): string => self::text($x), $th[1]);
            }
            if (preg_match_all('~<tr>(.*?)</tr>~is', $tm[1], $rows)) {
                foreach ($rows[1] as $row) {
                    if (!preg_match('~class="type-cell"[^>]*>(.*?)</td>~is', $row, $type)) {
                        continue;
                    }
                    $cells = [];
                    if (preg_match_all('~<td[^>]*>(.*?)</td>~is', $row, $c)) {
                        foreach ($c[1] as $i => $cell) {
                            $key = $headers[$i] ?? (string)$i;
                            $cells[$key] = self::text($cell);
                        }
                    }
                    unset($cells['№'], $cells[$headers[0] ?? '0'], $cells[$headers[1] ?? '1'], $cells['']);
                    $file = ['url' => null, 'file_id' => null, 'label' => null];
                    if (preg_match('~href="([^"]*FileLoad\.ashx\?Fileid=[0-9]+)"[^>]*>(.*?)</a>~is', $row, $f)) {
                        $file = ['url' => self::abs($f[1]), 'file_id' => (int)(preg_replace('~\D~', '', (string)parse_url(self::abs($f[1]), PHP_URL_QUERY)) ?: 0), 'label' => self::text($f[2])];
                    }
                    $docs[] = ['type' => self::text($type[1]), 'cells' => $cells, 'file' => $file];
                }
            }
            if ($docs !== [] || $title !== null) {
                $groups[] = ['title' => $title, 'documents' => $docs];
                $title = null;
            }
        }
        return $groups;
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
                if (str_contains($k, '=')) { // --key=value
                    [$k, $v] = explode('=', $k, 2);
                    $o[$k] = $v;
                    continue;
                }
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
