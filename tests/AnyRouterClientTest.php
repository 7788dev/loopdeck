<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use anyrouter\Client;
use anyrouter\WafCookie;
use app\service\AnyRouterAccountInfo;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

function anyCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function anyJson(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
}

function anyClient(array $responses, array &$history): Client
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new Client(new HttpClient(['handler' => $stack]), 'http://proxy-user:proxy-secret@8.8.8.8:8080');
}

$token = 'nap_fixture_access_token_123456';
$probe = anyJson(['success' => true, 'data' => ['system_name' => 'AnyRouter', 'quota_per_unit' => 500000,
    'display_in_currency' => true]]);
$selfBefore = anyJson(['success' => true, 'data' => ['id' => 42, 'username' => 'fixture-user', 'display_name' => '',
    'quota' => 62500000, 'used_quota' => 1750000, 'request_count' => 321, 'group' => 'default',
    'password' => 'never-render-password', 'access_token' => 'never-render-token', 'email' => 'private@example.com']]);
$selfAfter = anyJson(['success' => true, 'data' => ['id' => 42, 'username' => 'fixture-user',
    'quota' => 63000000, 'used_quota' => 1750000, 'request_count' => 322, 'group' => 'default']]);
$statsFresh = anyJson(['success' => true, 'data' => ['stats' => ['checked_in_today' => false]]]);
$statsDone = anyJson(['success' => true, 'data' => ['stats' => ['checked_in_today' => true]]]);
$checkinOk = anyJson(['success' => true, 'data' => ['quota_awarded' => 500000]]);

// Binding only reads the profile: exactly one GET after the anonymous probe.
$history = [];
$client = anyClient([$probe, $selfBefore], $history);
anyCheck($client->probeAsync(microtime(true) + 5)->wait(), 'Anonymous probe failed');
$auth = $client->authenticate($token);
anyCheck($auth['success'] && $auth['profile']['id'] === '42' && $auth['profile']['nickname'] === 'fixture-user',
    'Personal access token did not authenticate');
anyCheck($auth['profile']['quota'] === 62500000.0 && $auth['profile']['quota_per_unit'] === 500000.0,
    'Profile balance or site conversion unit missing');
anyCheck(!str_contains(json_encode($auth['profile']), 'never-render') && !isset($auth['profile']['email']),
    'Sensitive self response fields leaked into the account profile');
anyCheck(count($history) === 2 && count(array_filter($history, static fn($e) => $e['request']->getMethod() === 'POST')) === 0,
    'Binding submitted a check-in POST');
anyCheck($history[1]['request']->getHeaderLine('Authorization') === 'Bearer ' . $token,
    'Profile request did not use the Bearer token');
anyCheck(!str_contains($history[1]['request']->getHeaderLine('Cookie'), 'session='), 'Token mode sent a session cookie');
$presented = AnyRouterAccountInfo::present($auth['profile'], '', '42');
anyCheck($presented['balance'] === '$125.00' && $presented['used'] === '$3.50' && $presented['requests'] === '321',
    'Profile display did not use the site quota conversion unit');
$unknown = AnyRouterAccountInfo::present([], '已保存的名称', '42');
anyCheck($unknown['balance'] === '暂不可用' && $unknown['used'] === '暂不可用'
    && $unknown['requests'] === '暂不可用', 'Missing account metrics were presented as zero');

// A fresh day submits exactly one POST and reports the explicit awarded quota.
$history = [];
$client = anyClient([$probe, $selfBefore, $statsFresh, $checkinOk, $selfAfter], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->checkIn($token);
anyCheck($result['success'] && empty($result['already']) && $result['reward'] === 1.0,
    'Fresh check-in result is incorrect');
anyCheck($result['profile']['quota'] === 63000000.0, 'Check-in did not refresh the stored profile');
$posts = array_values(array_filter($history, static fn($e) => $e['request']->getMethod() === 'POST'));
anyCheck(count($posts) === 1 && (string)$posts[0]['request']->getUri()->getPath() === '/api/user/checkin'
    && $posts[0]['request']->getHeaderLine('Authorization') === 'Bearer ' . $token,
    'Check-in POST shape changed');
anyCheck((string)$history[2]['request']->getUri()->getQuery() === 'month=' . date('Y-m'),
    'Monthly status query did not include the current month');

// Already checked in today is detected before the POST.
$history = [];
$client = anyClient([$probe, $selfBefore, $statsDone], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->checkIn($token);
anyCheck($result['success'] && !empty($result['already']) && $result['reward'] === null,
    'Settled monthly status was not reported as already checked in');
anyCheck(count($history) === 3 && !array_filter($history, static fn($e) => $e['request']->getMethod() === 'POST'),
    'Already-checked status still submitted a POST');

// An "already checked" message from the POST is a success without a reward.
$history = [];
$client = anyClient([$probe, $selfBefore, $statsFresh, anyJson(['success' => false, 'message' => '今日已签到'])], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->checkIn($token);
anyCheck($result['success'] && !empty($result['already']) && $result['reward'] === null,
    'Already-checked message was not handled');

// Missing reward field stays unknown rather than being guessed from balances.
$history = [];
$client = anyClient([$probe, $selfBefore, $statsFresh, anyJson(['success' => true]), $selfBefore], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->checkIn($token);
anyCheck($result['success'] && !$result['already'] && $result['reward'] === null,
    'Missing quota_awarded generated a fabricated reward');

// Invalid token is an account error and never submits the check-in POST.
$history = [];
$client = anyClient([$probe, anyJson(['success' => false, 'message' => '未登录'], 401)], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->checkIn($token);
anyCheck(!$result['success'] && $result['account_invalid'] && count($history) === 2,
    'Invalid token was not stopped before the check-in POST');

// Transient HTTP and transport failures remain retryable and never expose secrets.
$history = [];
$client = anyClient([$probe, $selfBefore, $statsFresh, new Response(403)], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->checkIn($token);
anyCheck(!$result['success'] && !$result['account_invalid'] && $result['retryable'],
    'HTTP 403 was not treated as a network retry');
anyCheck(!str_contains($result['reason'], $token) && !str_contains($result['reason'], 'proxy-secret'),
    'Failure exposed the token or proxy password');

$history = [];
$client = anyClient([$probe, new ConnectException('token=' . $token . ' proxy-secret',
    new Request('GET', Client::ORIGIN . '/api/user/self'))], $history);
$client->probeAsync(microtime(true) + 5)->wait();
$result = $client->authenticate($token);
anyCheck(!$result['success'] && !$result['account_invalid'], 'Transport failure did not retry');
anyCheck(!str_contains(json_encode($result), $token) && !str_contains(json_encode($result), 'proxy-secret'),
    'Transport exception exposed credentials');

// A known ACW v2 challenge on a read-only GET is solved and replayed; the POST is never replayed.
$challenge = "<script>var arg1='0123456789ABCDEF0123456789ABCDEF01234567';document.cookie='acw_sc__v2=';</script>";
$history = [];
$client = anyClient([new Response(200, ['Set-Cookie' => ['acw_tc=tc; Path=/', 'cdn_sec_tc=cdn; Path=/']], $challenge),
    $probe, $selfBefore, $statsFresh, $checkinOk, $selfAfter], $history);
$client->probeAsync(microtime(true) + 10)->wait();
$result = $client->checkIn($token);
anyCheck($result['success'], 'Known WAF challenge prevented the check-in');
anyCheck(count($history) === 6, 'WAF or POST retry count changed');
anyCheck(str_contains($history[1]['request']->getHeaderLine('Cookie'), 'acw_sc__v2=')
    && str_contains($history[1]['request']->getHeaderLine('Cookie'), 'acw_tc='), 'WAF cookies were not reused');
anyCheck(count(array_filter($history, static fn($e) => $e['request']->getMethod() === 'POST')) === 1,
    'WAF handling replayed the check-in POST');
anyCheck(WafCookie::fromHtml("<script>var arg1='0123456789ABCDEF0123456789ABCDEF01234567';document.cookie='acw_sc__v2=';</script>")
    === 'd2c7186598ab1a508a4f6064e4fa746323ab17c6', 'WAF permutation/XOR vector changed');
anyCheck(WafCookie::fromHtml('<html>success</html>') === null, 'Unknown HTML was treated as a WAF challenge');

foreach (['', 'short', "bad token\r\n", str_repeat('a', 4097)] as $invalid) {
    try {
        Client::normalizeToken($invalid);
        throw new RuntimeException('Invalid access token accepted');
    } catch (InvalidArgumentException $expected) {
    }
}

echo "AnyRouter token client, profile projection, check-in semantics, WAF and credential isolation tests passed\n";