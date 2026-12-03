<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/loopdeck-anyrouter-http-' . bin2hex(random_bytes(6));
mkdir($temporary, 0700, true);
$socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if (!is_resource($socket)) {
    throw new RuntimeException('Cannot reserve a disposable HTTP port: ' . $errorMessage);
}
$address = (string)stream_socket_get_name($socket, false);
fclose($socket);
$base = 'http://' . $address;
$command = array_merge([PHP_BINARY], PHP_OS_FAMILY === 'Windows' ? ['-d', 'extension=pdo_sqlite'] : [],
    ['-S', $address, $root . '/tests/fixtures/webscan-router.php']);
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/server.log', 'a'],
    2 => ['file', $temporary . '/server.log', 'a']], $pipes, $temporary,
    array_replace(getenv(), ['LOOPDECK_WEBSCAN_TEST_DIRECTORY' => $temporary, 'LOOPDECK_ANYROUTER_HTTP_TEST' => '1',
        'LOOPDECK_ANYROUTER_ADMIN_HTTP_TEST' => '1']));
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start the disposable AnyRouter HTTP fixture');
}
fclose($pipes[0]);
$request = static function (string $path, ?string $body = null, string $type = 'application/x-www-form-urlencoded', string $role = 'user') use ($base): array {
    $curl = curl_init($base . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => ['Content-Type: ' . $type, 'X-Requested-With: XMLHttpRequest', 'Origin: ' . $base,
            'X-LoopDeck-Test-Role: ' . $role, 'Expect:']]);
    if ($body !== null) {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
    }
    $content = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if (!is_string($content)) {
        throw new RuntimeException('HTTP fixture request failed: ' . $error);
    }
    return ['status' => $status, 'body' => $content, 'json' => json_decode($content, true)];
};
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

try {
    $ready = false;
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $connection = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        if (!proc_get_status($process)['running']) {
            break;
        }
        usleep(50000);
    }
    if (!$ready) {
        throw new RuntimeException('AnyRouter HTTP fixture did not start: ' . file_get_contents($temporary . '/server.log'));
    }
    $add = $request('/index/console/anyrouter/add');
    $check($add['status'] === 200 && str_contains($add['body'], 'data-anyrouter-form="save"')
        && str_contains($add['body'], 'name="access_token"'), 'The AnyRouter add URL did not dispatch and render the token form');
    $list = $request('/index/console/anyrouter/list');
    $check($list['status'] === 200 && str_contains($list['body'], '/index/console/anyrouter/info/42'),
        'The AnyRouter list URL did not render usable management links');
    $info = $request('/index/console/anyrouter/info/42');
    $check($info['status'] === 200 && str_contains($info['body'], '$125.00')
        && str_contains($info['body'], 'data-anyrouter-account="42"')
        && str_contains($info['body'], '/index/console/anyrouter/update/42'),
        'AnyRouter account detail did not render the stored profile or update link');
    $update = $request('/index/console/anyrouter/update/42');
    $check($update['status'] === 200 && str_contains($update['body'], 'data-anyrouter-form="save"')
        && str_contains($update['body'], 'value="42"') && !str_contains($update['body'], 'nap_fixture_http_token_123456'),
        'AnyRouter update dispatch failed or exposed the stored token');

    $credentials = ['user_id' => '42', 'access_token' => 'nap_fixture_http_token_123456',
        'nickname' => 'HTTP 测试账号', 'proxy_mode' => 'platform', 'proxy_url' => ''];
    foreach (['/index/ajax/anyrouter/save', '/index.php?s=/index/ajax/anyrouter/save',
        '/index/anyrouter/handle/act/save', '/index/anyrouter/handle?act=save'] as $path) {
        foreach (['application/x-www-form-urlencoded', 'application/json'] as $type) {
            $body = $type === 'application/json' ? json_encode($credentials) : http_build_query($credentials);
            $saved = $request($path, $body, $type);
            $check($saved['status'] === 200 && ($saved['json']['code'] ?? null) === 1
                && ($saved['json']['data']['url'] ?? null) === '/index/console/anyrouter/info/42',
                'A valid access_token save failed real HTTP parsing: ' . $path . ' (' . $type . ')');
        }
    }
    $wrong = $credentials;
    $wrong['access_token'] = 'nap_wrong_token_123456';
    $rejected = $request('/index/ajax/anyrouter/save', json_encode($wrong), 'application/json');
    $check($rejected['status'] === 200 && ($rejected['json']['code'] ?? null) === 0,
        'A wrong token was blocked by the firewall or accepted as valid');

    foreach ([
        ['/probe', ['access_token' => 'Blue-sleep(3)-token']],
        ['/index/ajax/anyrouter/save?s=/probe', ['access_token' => 'Blue-sleep(3)-token']],
        ['/index/ajax/anyrouter/save', ['access_token' => ['Blue-sleep(3)-token']]],
        ['/index/ajax/anyrouter/save', $credentials + ['extra' => 'sleep(3)']],
        ['/index/ajax/anyrouter/save', ['access_token' => 'nap_fixture_http_token_123456', 'nickname' => 'sleep(3)']],
    ] as [$path, $input]) {
        $blocked = $request($path, json_encode($input), 'application/json');
        $check($blocked['status'] === 403,
            'The access-token exemption leaked outside its exact field and effective route: ' . $path);
    }

    $plugin = $request('/admin/system/set/plugin', null, 'application/x-www-form-urlencoded', 'admin');
    $check($plugin['status'] === 200 && str_contains($plugin['body'], 'data-anyrouter-platform-form')
        && str_contains($plugin['body'], 'name="http_sources"') && str_contains($plugin['body'], 'name="socks5_sources"')
        && str_contains($plugin['body'], 'cdn.jsdelivr.net/gh/monosans/proxy-list')
        && !str_contains($plugin['body'], 'fixture-any-platform-secret') && !str_contains($plugin['body'], '127.0.0.1'),
        'The administrator form did not show editable sources or exposed private credentials');
    foreach ([['kind' => 'proxy', 'source' => 'http://fixture:Blue-sleep(3)-password@127.0.0.1:7890', 'clear' => ''],
        ['kind' => 'proxy', 'source' => '', 'clear' => ''],
        ['kind' => 'subscription', 'source' => 'https://8.8.8.8/list?token=Blue-sleep(3)-secret', 'clear' => ''],
        ['kind' => 'builtin', 'http_sources' => "https://8.8.8.8/http.txt\nhttps://8.8.4.4/list", 'socks5_sources' => '', 'clear' => ''],
        ['clear' => '1']] as $input) {
        foreach (['application/x-www-form-urlencoded', 'application/json'] as $type) {
            $body = $type === 'application/json' ? json_encode($input) : http_build_query($input);
            foreach (['/admin/ajax/set/anyrouterProxy', '/index.php?s=/admin/ajax/set/anyrouterProxy',
                '/admin/ajax/set/config/act/anyrouterProxy', '/admin/.ajax/set?act=anyrouterProxy'] as $path) {
                $saved = $request($path, $body, $type, 'admin');
                $check($saved['status'] === 200 && ($saved['json']['code'] ?? 0) === 1
                    && !str_contains($saved['body'], 'Blue-sleep(3)') && !str_contains($saved['body'], 'fixture-any-platform-secret'),
                    'A valid AnyRouter setting failed real HTTP parsing or exposed credentials: ' . $path . ' (' . $type . ')');
            }
        }
    }
    foreach (['guest', 'user'] as $role) {
        $denied = $request('/admin/system/set/plugin', null, 'application/x-www-form-urlencoded', $role);
        $check(!str_contains($denied['body'], 'data-anyrouter-platform-form'), 'A non-admin could view AnyRouter source configuration');
        $denied = $request('/admin/ajax/set/anyrouterProxy', http_build_query(['kind' => 'proxy', 'source' => 'http://8.8.8.8:8080']),
            'application/x-www-form-urlencoded', $role);
        $check(($denied['json']['code'] ?? 0) !== 1, 'A non-admin could save AnyRouter source configuration');
    }
    $check($request('/admin/ajax/set/anyrouterProxy', null, 'application/x-www-form-urlencoded', 'admin')['status'] === 405,
        'The AnyRouter setting endpoint accepted a GET mutation');
    foreach ([['/admin/ajax/set/config', ['source' => 'sleep(3)']],
        ['/admin/ajax/set/anyrouterProxy/act/config', ['source' => 'sleep(3)']],
        ['/admin/ajax/set/anyrouterProxy?s=/probe', ['source' => 'sleep(3)']],
        ['/admin/ajax/set/anyrouterProxy', ['source' => ['sleep(3)']]],
        ['/admin/ajax/set/anyrouterProxy', ['kind' => 'proxy', 'source' => 'http://8.8.8.8:8080', 'extra' => 'sleep(3)']]] as [$path, $input]) {
        $check($request($path, json_encode($input), 'application/json', 'admin')['status'] === 403,
            'The AnyRouter source exemption leaked outside its exact field: ' . $path);
    }
    $monitor = $request('/admin/system/set/cron', null, 'application/x-www-form-urlencoded', 'admin');
    $check($monitor['status'] === 200 && str_contains($monitor['body'], 'AnyRouter') && str_contains($monitor['body'], 'AgentRouter')
        && str_contains($monitor['body'], 'cron/task') && str_contains($monitor['body'], 'cron/notifications')
        && !str_contains($monitor['body'], 'cron/anyrouter') && !str_contains($monitor['body'], 'cron/agentrouter')
        && !str_contains($monitor['body'], 'cronkey='), 'Monitoring omitted AnyRouter or advertised unsafe/nonexistent endpoints');
} finally {
    proc_terminate($process);
    proc_close($process);
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $name) if ($name !== '.' && $name !== '..') $remove($path . '/' . $name);
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $remove($temporary);
}
if ($failures !== []) throw new RuntimeException(implode("\n", $failures));
echo "AnyRouter real HTTP routes, token credential exemption, administrator settings and monitoring tests passed\n";