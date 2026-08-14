<?php
declare(strict_types=1);

/*
 * Simple PHP traffic router.
 *
 * /      Check filters, log request, redirect.
 * /admin Visual Chinese admin page.
 */

session_start();
date_default_timezone_set('Asia/Shanghai');

$ADMIN_PASSWORD = 'change-this-password';
$CONFIG_FILE = __DIR__ . '/data/config.json';
$LOG_FILE = __DIR__ . '/logs/access-' . date('Y-m-d') . '.log';

$DEFAULT_CONFIG = [
    'match_url' => 'https://example.com/matched',
    'miss_url' => 'https://example.com/default',

    // all = every filled filter group must match.
    // any = any filled filter group can match.
    'condition_mode' => 'all',

    // If you use CDN/reverse proxy, add proxy IP/CIDR here.
    'trusted_proxies' => ['127.0.0.1/32', '::1/128'],

    'condition' => [
        // 'ip' => ['1.2.3.4', '8.8.8.0/24'],
        // 'device' => ['mobile'],
        // 'os' => ['android'],
    ],
];

$config = load_config($CONFIG_FILE, $DEFAULT_CONFIG);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/admin') {
    show_admin($CONFIG_FILE, $LOG_FILE, $ADMIN_PASSWORD, $config);
    exit;
}

$request = request_info($config['trusted_proxies'] ?? []);
$matched = condition_matches($request, $config['condition'] ?? [], (string) ($config['condition_mode'] ?? 'all'));
$target = $matched ? ($config['match_url'] ?? '') : ($config['miss_url'] ?? '');

write_log($LOG_FILE, [
    'time' => date('c'),
    'ip' => $request['ip'],
    'remote_addr' => $request['remote_addr'],
    'x_forwarded_for' => $request['x_forwarded_for'],
    'cf_connecting_ip' => $request['cf_connecting_ip'],
    'device' => $request['device'],
    'os' => $request['os'],
    'browser' => $request['browser'],
    'uri' => $request['uri'],
    'referer' => $request['referer'],
    'ua' => $request['ua'],
    'mode' => $config['condition_mode'] ?? 'all',
    'result' => $matched ? 'matched' : 'missed',
    'target' => $target,
]);

redirect_to($target);

function show_admin(string $configFile, string $logFile, string $password, array $config): void
{
    $error = '';
    $ok = '';

    if (isset($_GET['logout'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: /admin');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'login') {
            if (hash_equals($password, (string) ($_POST['password'] ?? ''))) {
                $_SESSION['router_admin'] = true;
                header('Location: /admin');
                exit;
            }
            $error = '密码错误';
        } elseif (!empty($_SESSION['router_admin']) && $action === 'save') {
            $newConfig = [
                'match_url' => trim((string) ($_POST['match_url'] ?? '')),
                'miss_url' => trim((string) ($_POST['miss_url'] ?? '')),
                'condition_mode' => in_array(($_POST['condition_mode'] ?? 'all'), ['all', 'any'], true) ? $_POST['condition_mode'] : 'all',
                'trusted_proxies' => text_lines((string) ($_POST['trusted_proxies'] ?? '')),
                'condition' => form_condition($_POST),
            ];

            if (!filter_var($newConfig['match_url'], FILTER_VALIDATE_URL)) {
                $error = '符合条件跳转地址不是有效 URL';
            } elseif (!filter_var($newConfig['miss_url'], FILTER_VALIDATE_URL)) {
                $error = '不符合条件跳转地址不是有效 URL';
            } else {
                save_config($configFile, $newConfig);
                $config = $newConfig;
                $ok = '已保存';
            }
        }
    }

    html_head('分流管理');

    if (empty($_SESSION['router_admin'])) {
        echo '<main class="box small"><h1>后台登录</h1>';
        if ($error !== '') echo '<p class="err">' . e($error) . '</p>';
        echo '<form method="post">
            <input type="hidden" name="action" value="login">
            <input type="password" name="password" placeholder="请输入密码" autofocus>
            <button>登录</button>
        </form></main></body></html>';
        return;
    }

    $condition = $config['condition'] ?? [];
    $mode = (string) ($config['condition_mode'] ?? 'all');

    echo '<header><h1>分流管理</h1><a href="/admin?logout=1">退出</a></header><main>';
    if ($ok !== '') echo '<p class="ok">' . e($ok) . '</p>';
    if ($error !== '') echo '<p class="err">' . e($error) . '</p>';

    echo '<section class="flow">
        <div class="node">流量进入</div>
        <div class="arrow">→</div>
        <div class="node">规则过滤<br><span>' . e($mode === 'all' ? '全部已填条件都满足' : '任意已填条件满足') . '</span></div>
        <div class="split">
            <div><div class="branch good">符合条件</div><div class="url">' . e($config['match_url'] ?? '') . '</div></div>
            <div><div class="branch bad">不符合条件</div><div class="url">' . e($config['miss_url'] ?? '') . '</div></div>
        </div>
    </section>';

    echo '<form method="post" class="box">
        <input type="hidden" name="action" value="save">
        <h2>跳转地址</h2>
        <label>符合条件跳转到</label>
        <input name="match_url" value="' . e($config['match_url'] ?? '') . '" placeholder="https://example.com/a">
        <label>不符合条件跳转到</label>
        <input name="miss_url" value="' . e($config['miss_url'] ?? '') . '" placeholder="https://example.com/b">

        <h2>过滤条件</h2>
        <p class="hint">留空表示不限制。每个输入框一行一个值。IP 支持单个 IP 和 CIDR，例如 8.8.8.0/24。</p>
        <label>匹配方式</label>
        <select name="condition_mode">
            <option value="all"' . ($mode === 'all' ? ' selected' : '') . '>全部已填写条件都满足才算符合</option>
            <option value="any"' . ($mode === 'any' ? ' selected' : '') . '>任意一个已填写条件满足就算符合</option>
        </select>

        <div class="grid">
            ' . area('ip', 'IP / IP 段', $condition['ip'] ?? [], "1.2.3.4\n8.8.8.0/24") . '
            ' . area('device', '设备类型', $condition['device'] ?? [], "desktop\nmobile\ntablet") . '
            ' . area('os', '系统', $condition['os'] ?? [], "ios\nandroid\nwindows\nmacos\nlinux") . '
            ' . area('browser', '浏览器', $condition['browser'] ?? [], "chrome\nsafari\nfirefox\nedge\nwechat") . '
            ' . area('ua_contains', 'User-Agent 包含', $condition['ua_contains'] ?? [], 'MicroMessenger') . '
            ' . area('referer_contains', '来源 Referer 包含', $condition['referer_contains'] ?? [], 'google.') . '
            ' . area('path_contains', '访问路径包含', $condition['path_contains'] ?? [], '/go') . '
            ' . area('trusted_proxies', '可信代理 IP / CIDR', $config['trusted_proxies'] ?? [], "127.0.0.1/32\n172.16.0.0/12") . '
        </div>

        <div class="grid two">
            ' . kv_area('query', 'URL 参数', $condition['query'] ?? [], 'channel=ads') . '
            ' . kv_area('header', '请求头 Header', $condition['header'] ?? [], 'cf-ipcountry=US') . '
        </div>

        <button>保存配置</button>
    </form>';

    echo '<section class="box"><h2>最近日志</h2><p class="hint">如果 IP 段没命中，先看“匹配 IP”是不是你预期的访客 IP；如果用了 CDN，通常要把 CDN 出口 IP 段填到“可信代理”。</p><table><tr><th>时间</th><th>匹配 IP</th><th>REMOTE_ADDR</th><th>XFF</th><th>CF IP</th><th>设备</th><th>结果</th><th>跳转</th></tr>';
    foreach (recent_logs($logFile, 50) as $row) {
        echo '<tr><td>' . e($row['time'] ?? '') . '</td><td>' . e($row['ip'] ?? '') . '</td><td>' . e($row['remote_addr'] ?? '') . '</td><td>' . e($row['x_forwarded_for'] ?? '') . '</td><td>' . e($row['cf_connecting_ip'] ?? '') . '</td><td>' . e(($row['device'] ?? '') . '/' . ($row['os'] ?? '') . '/' . ($row['browser'] ?? '')) . '</td><td>' . e(($row['result'] ?? '') === 'matched' ? '符合' : '不符合') . '</td><td>' . e($row['target'] ?? '') . '</td></tr>';
    }
    echo '</table></section></main></body></html>';
}

function form_condition(array $post): array
{
    $condition = [];

    foreach (['ip', 'device', 'os', 'browser', 'ua_contains', 'referer_contains', 'path_contains'] as $key) {
        $values = text_lines((string) ($post[$key] ?? ''));
        if ($values !== []) {
            $condition[$key] = $values;
        }
    }

    $query = kv_lines((string) ($post['query'] ?? ''));
    if ($query !== []) {
        $condition['query'] = $query;
    }

    $header = kv_lines((string) ($post['header'] ?? ''));
    if ($header !== []) {
        $condition['header'] = $header;
    }

    return $condition;
}

function area(string $name, string $label, array $value, string $placeholder): string
{
    return '<label>' . e($label) . '<textarea name="' . e($name) . '" placeholder="' . e($placeholder) . '">' . e(implode("\n", $value)) . '</textarea></label>';
}

function kv_area(string $name, string $label, array $value, string $placeholder): string
{
    return '<label>' . e($label) . '<textarea name="' . e($name) . '" placeholder="' . e($placeholder) . '">' . e(kv_to_text($value)) . '</textarea><span class="hint">格式：名称=值，一行一个</span></label>';
}

function request_info(array $trustedProxies): array
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $uri = $_SERVER['REQUEST_URI'] ?? '/';

    return [
        'ip' => client_ip($trustedProxies),
        'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? '',
        'x_forwarded_for' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
        'cf_connecting_ip' => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        'uri' => $uri,
        'path' => parse_url($uri, PHP_URL_PATH) ?: '/',
        'query' => $_GET,
        'referer' => $_SERVER['HTTP_REFERER'] ?? '',
        'ua' => $ua,
        'device' => detect_device($ua),
        'os' => detect_os($ua),
        'browser' => detect_browser($ua),
        'headers' => headers_lower(),
    ];
}

function condition_matches(array $request, array $condition, string $mode): bool
{
    $checks = [];

    foreach ($condition as $type => $values) {
        if ($type === 'ip') $checks[] = ip_in_list($request['ip'], (array) $values);
        if ($type === 'device') $checks[] = same($request['device'], (array) $values);
        if ($type === 'os') $checks[] = same($request['os'], (array) $values);
        if ($type === 'browser') $checks[] = same($request['browser'], (array) $values);
        if ($type === 'ua_contains') $checks[] = contains_any($request['ua'], (array) $values);
        if ($type === 'referer_contains') $checks[] = contains_any($request['referer'], (array) $values);
        if ($type === 'path_contains') $checks[] = contains_any($request['path'], (array) $values);
        if ($type === 'query') $checks[] = map_matches($request['query'], (array) $values);
        if ($type === 'header') $checks[] = map_matches($request['headers'], (array) $values, true);
    }

    if ($checks === []) {
        return false;
    }

    return $mode === 'any' ? in_array(true, $checks, true) : !in_array(false, $checks, true);
}

function map_matches(array $actualMap, array $expectedMap, bool $lowerKeys = false): bool
{
    if ($expectedMap === []) {
        return false;
    }

    foreach ($expectedMap as $key => $expected) {
        $lookupKey = $lowerKeys ? strtolower((string) $key) : (string) $key;
        if (!isset($actualMap[$lookupKey])) {
            return false;
        }
        if (!contains_or_same((string) $actualMap[$lookupKey], (array) $expected)) {
            return false;
        }
    }

    return true;
}

function client_ip(array $trustedProxies): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';

    if (ip_in_list($remote, $trustedProxies)) {
        foreach ([($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''), first_ip($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''), ($_SERVER['HTTP_X_REAL_IP'] ?? '')] as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }

    return $remote;
}

function detect_device(string $ua): string
{
    if (preg_match('/ipad|tablet|kindle|playbook|silk/i', $ua)) return 'tablet';
    if (preg_match('/mobile|iphone|ipod|android.*mobile|windows phone/i', $ua)) return 'mobile';
    return 'desktop';
}

function detect_os(string $ua): string
{
    foreach (['ios' => '/iphone|ipad|ipod/i', 'android' => '/android/i', 'windows' => '/windows nt/i', 'macos' => '/macintosh|mac os x/i', 'linux' => '/linux/i'] as $name => $pattern) {
        if (preg_match($pattern, $ua)) return $name;
    }
    return 'unknown';
}

function detect_browser(string $ua): string
{
    foreach (['wechat' => '/micromessenger/i', 'edge' => '/edg\//i', 'opera' => '/opr\//i', 'chrome' => '/chrome|crios/i', 'firefox' => '/firefox|fxios/i', 'safari' => '/safari/i'] as $name => $pattern) {
        if (preg_match($pattern, $ua)) return $name;
    }
    return 'unknown';
}

function headers_lower(): array
{
    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (strpos($key, 'HTTP_') === 0) {
            $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
        }
    }
    return $headers;
}

function ip_in_list(string $ip, array $list): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;

    foreach ($list as $rule) {
        $rule = trim((string) $rule);
        if ($rule === '') continue;
        if (strpos($rule, '/') === false && $ip === $rule) return true;
        if (strpos($rule, '/') !== false && cidr_match($ip, $rule)) return true;
    }

    return false;
}

function cidr_match(string $ip, string $cidr): bool
{
    [$subnet, $bitsRaw] = array_pad(explode('/', trim($cidr), 2), 2, null);
    if ($bitsRaw === null || !ctype_digit((string) $bitsRaw)) return false;

    $ipBin = inet_pton($ip);
    $subnetBin = inet_pton((string) $subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) return false;

    $bits = (int) $bitsRaw;
    $maxBits = strlen($ipBin) * 8;
    if ($bits < 0 || $bits > $maxBits) return false;

    $bytes = intdiv($bits, 8);
    $remain = $bits % 8;

    if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) return false;
    if ($remain === 0) return true;

    $mask = ~(255 >> $remain) & 255;
    return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
}

function same(string $actual, array $list): bool
{
    foreach ($list as $item) {
        if (strcasecmp($actual, (string) $item) === 0) return true;
    }
    return false;
}

function contains_any(string $actual, array $list): bool
{
    foreach ($list as $item) {
        $item = (string) $item;
        if ($item !== '' && stripos($actual, $item) !== false) return true;
    }
    return false;
}

function contains_or_same(string $actual, array $list): bool
{
    foreach ($list as $item) {
        $item = (string) $item;
        if ($item !== '' && (strcasecmp($actual, $item) === 0 || stripos($actual, $item) !== false)) return true;
    }
    return false;
}

function first_ip(string $value): string
{
    $parts = explode(',', $value);
    return trim($parts[0] ?? '');
}

function load_config(string $file, array $default): array
{
    if (!is_file($file)) {
        save_config($file, $default);
        return $default;
    }

    $loaded = json_decode((string) file_get_contents($file), true);
    return is_array($loaded) ? array_replace($default, $loaded) : $default;
}

function save_config(string $file, array $config): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function write_log(string $file, array $data): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    file_put_contents($file, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function recent_logs(string $file, int $limit): array
{
    if (!is_file($file)) return [];

    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return [];

    $rows = [];
    foreach (array_reverse(array_slice($lines, -$limit)) as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) $rows[] = $row;
    }

    return $rows;
}

function text_lines(string $text): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text);
    if ($lines === false) return [];

    $out = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '') $out[] = $line;
    }

    return array_values(array_unique($out));
}

function kv_lines(string $text): array
{
    $map = [];

    foreach (text_lines($text) as $line) {
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) continue;
        $key = strtolower(trim($parts[0]));
        $value = trim($parts[1]);
        if ($key === '' || $value === '') continue;
        $map[$key][] = $value;
    }

    return $map;
}

function kv_to_text(array $map): string
{
    $lines = [];
    foreach ($map as $key => $values) {
        foreach ((array) $values as $value) {
            $lines[] = $key . '=' . $value;
        }
    }
    return implode("\n", $lines);
}

function redirect_to(string $url): void
{
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        http_response_code(500);
        echo 'Invalid redirect URL';
        exit;
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Location: ' . $url, true, 302);
    exit;
}

function html_head(string $title): void
{
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title) . '</title><style>
body{margin:0;background:#f5f6f8;color:#17202a;font:14px Arial,"Microsoft YaHei",sans-serif}
header{display:flex;justify-content:space-between;align-items:center;background:#17202a;color:#fff;padding:14px 18px}
header h1{font-size:18px;margin:0}header a{color:#fff;text-decoration:none}
main{max-width:1160px;margin:18px auto;padding:0 14px}
.box{background:#fff;border:1px solid #d7dde3;border-radius:6px;padding:16px;margin-bottom:14px}
.small{max-width:360px}
.flow{display:grid;grid-template-columns:140px 40px 190px 1fr;gap:12px;align-items:center;margin-bottom:14px}
.node,.branch{border:1px solid #c9d2dc;border-radius:6px;background:#fff;padding:16px;text-align:center;font-weight:700}
.node span{display:block;font-size:12px;color:#657386;font-weight:400;margin-top:6px}.arrow{text-align:center;font-size:26px;color:#657386}
.split{display:grid;grid-template-columns:1fr 1fr;gap:12px}.good{border-color:#5ca36a;background:#edf8ef}.bad{border-color:#d08b8b;background:#fff0f0}
.url{margin-top:8px;background:#fff;border:1px dashed #cbd5df;border-radius:6px;padding:10px;word-break:break-all;color:#334155}
h2{margin:4px 0 12px;font-size:17px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.two{margin-top:12px}
label{display:block;font-weight:700}input,textarea,select,button{box-sizing:border-box;width:100%;padding:9px;margin-top:6px;border:1px solid #b8c1cc;border-radius:5px;font:14px Arial,"Microsoft YaHei",sans-serif}
textarea{min-height:78px}.hint{color:#657386;font-size:13px;font-weight:400}.ok{color:#14532d}.err{color:#b42318}
button{margin-top:16px;background:#14532d;color:#fff;border:0;cursor:pointer;font-weight:700}
table{width:100%;border-collapse:collapse}td,th{border-bottom:1px solid #e5e7eb;padding:8px;text-align:left;vertical-align:top}
@media(max-width:850px){.flow,.grid,.split{grid-template-columns:1fr}.arrow{display:none}}
</style></head><body>';
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
