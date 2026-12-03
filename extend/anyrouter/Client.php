<?php

declare(strict_types=1);

namespace anyrouter;

use agentrouter\ProxyEndpoint;
use Closure;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Promise\PromiseInterface;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * AnyRouter speaks the new-api protocol. A personal access token is sent as a
 * Bearer credential, so account passwords and session cookies are never stored.
 * A check-in is an explicit POST after read-only status and profile reads;
 * saving an account only reads the profile and never checks in. Every run
 * stays on one explicitly selected proxy exit.
 */
final class Client
{
    public const ORIGIN = 'https://anyrouter.top';
    public const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36';
    public const QUOTA_PER_USD = 500000.0;

    private ClientInterface $http;
    private CookieJar $cookies;
    private readonly string $proxy;
    private bool $ready = false;
    private array $secrets = [];
    private array $site = [];
    private array $cleanup = [];

    public function __construct(?ClientInterface $http = null, string $proxy = '')
    {
        $this->http = $http ?? new HttpClient();
        $this->cookies = new CookieJar();
        $this->proxy = trim($proxy) === '' ? '' : ProxyEndpoint::normalize($proxy, false);
        $parts = parse_url($this->proxy);
        $this->secrets = array_values(array_filter([
            $this->proxy,
            is_array($parts) ? rawurldecode((string)($parts['pass'] ?? '')) : '',
        ], static fn(string $value): bool => $value !== ''));
    }

    public static function normalizeToken(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) < 8 || strlen($value) > 4096
            || preg_match('/[\x00-\x20\x7f]/', $value)) {
            throw new InvalidArgumentException('请填写有效的 AnyRouter 访问令牌');
        }
        return $value;
    }

    /** Read-only probe, with no account credentials attached. */
    public function probeAsync(float $deadline): PromiseInterface
    {
        return $this->getAsync('/api/status', $deadline)->then(function (ResponseInterface $response): bool {
            $body = self::payload($response);
            $this->ready = $response->getStatusCode() === 200 && ($body['success'] ?? null) === true
                && is_array($body['data'] ?? null)
                && (isset($body['data']['system_name']) || isset($body['data']['version']));
            if ($this->ready) {
                $this->site = array_intersect_key($body['data'], array_flip(['quota_per_unit', 'display_in_currency']));
            }
            return $this->ready;
        }, static fn(): bool => false);
    }

    /** Read-only profile lookup used when binding or updating an account. */
    public function authenticate(string $token): array
    {
        if (!$this->ready) {
            throw new RuntimeException('代理尚未通过 AnyRouter 连通性验证');
        }
        $token = self::normalizeToken($token);
        $this->secrets[] = $token;
        return $this->fetchProfile($token);
    }

    /** One explicit check-in: read profile, inspect monthly status, POST once, read profile. */
    public function checkIn(string $token): array
    {
        if (!$this->ready) {
            throw new RuntimeException('代理尚未通过 AnyRouter 连通性验证');
        }
        $token = self::normalizeToken($token);
        $this->secrets[] = $token;
        $before = $this->fetchProfile($token);
        if (empty($before['success'])) {
            return $before;
        }
        $stats = $this->fetchStats($token);
        if (is_array($stats) && !empty($stats['checked_in_today'])) {
            return ['success' => true, 'already' => true, 'account_invalid' => false, 'retryable' => false,
                'reason' => '', 'reward' => null, 'profile' => $before['profile']];
        }
        $outcome = $this->submitCheckIn($token);
        if (empty($outcome['success'])) {
            $outcome['profile'] = $before['profile'];
            return $outcome;
        }
        $after = $this->fetchProfile($token);
        $outcome['profile'] = $after['success'] ? $after['profile'] : $before['profile'];
        return $outcome;
    }

    /** Keep a selected relay and its pool lease alive through the completed run. */
    public function onCompletion(Closure $completion): void
    {
        $this->cleanup[] = $completion;
    }

    public function close(?array $result = null): void
    {
        if ($this->cleanup === []) {
            return;
        }
        $cleanup = $this->cleanup;
        $this->cleanup = [];
        foreach ($cleanup as $callback) {
            try {
                $callback($result);
            } catch (Throwable $exception) {
                // Every owner must still get its cleanup, including the shared lock.
            }
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function fetchProfile(string $token): array
    {
        try {
            $response = $this->getAsync('/api/user/self', microtime(true) + 15, 0, $this->authHeaders($token))->wait();
            $body = self::payload($response);
            $error = $this->responseError($response, $body);
            if ($error !== null) {
                return $error;
            }
            if (($body['success'] ?? null) !== true || !is_array($body['data'] ?? null)) {
                return $this->failure($this->message($body), false, true);
            }
            $data = $body['data'];
            $id = trim((string)($data['id'] ?? ''));
            if (preg_match('/\A[1-9]\d{0,18}\z/', $id) !== 1) {
                return $this->failure('账号资料缺少有效的用户 ID', false, true);
            }
            $name = self::profileText($data['display_name'] ?? '')
                ?: (self::profileText($data['username'] ?? '') ?: $id);
            $unit = self::number($this->site['quota_per_unit'] ?? null);
            $requests = self::number($data['request_count'] ?? null);
            // /self also contains tokens and private account fields. Never retain the full payload.
            return ['success' => true, 'account_invalid' => false, 'retryable' => false, 'reason' => '',
                'profile' => ['id' => $id, 'nickname' => $name,
                    'username' => self::profileText($data['username'] ?? '') ?: $id,
                    'quota' => self::number($data['quota'] ?? null),
                    'used_quota' => self::number($data['used_quota'] ?? null),
                    'request_count' => $requests !== null && $requests >= 0 && floor($requests) === $requests ? (int)$requests : null,
                    'group' => self::profileText($data['group'] ?? ''),
                    'quota_per_unit' => $unit !== null && $unit > 0 ? $unit : null,
                    'display_in_currency' => is_bool($this->site['display_in_currency'] ?? null)
                        ? $this->site['display_in_currency'] : null]];
        } catch (Throwable $exception) {
            return $this->failure('代理连接中断或响应超时，请稍后重试', false, true, true);
        }
    }

    /** Monthly status is advisory; an unsupported or failed read falls through to one POST. */
    private function fetchStats(string $token): ?array
    {
        try {
            $response = $this->getAsync('/api/user/checkin?month=' . date('Y-m'),
                microtime(true) + 12, 0, $this->authHeaders($token))->wait();
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $body = self::payload($response);
            $data = is_array($body) && ($body['success'] ?? null) === true ? ($body['data'] ?? null) : null;
            $stats = is_array($data) ? ($data['stats'] ?? null) : null;
            return is_array($stats) ? $stats : null;
        } catch (Throwable $exception) {
            return null;
        }
    }

    /** Exactly one POST per execution. A WAF challenge on POST is never replayed. */
    private function submitCheckIn(string $token): array
    {
        try {
            $response = $this->http->request('POST', self::ORIGIN . '/api/user/checkin',
                $this->options(microtime(true) + 15, $this->authHeaders($token)) + ['body' => '']);
            $text = (string)$response->getBody();
            $status = $response->getStatusCode();
            if (stripos($text, 'aliyun_waf') !== false || str_contains($text, 'acw_sc__v2')) {
                return $this->failure('网站验证未通过，请稍后重试', false, true, true);
            }
            $body = self::payload($response);
            if ($status === 401) {
                return $this->failure('访问令牌无效或已失效，请更新账号令牌', true, false);
            }
            if ($body === null) {
                if ($status === 200 && str_contains(strtolower(str_replace(' ', '', $text)), '"success":true')) {
                    return ['success' => true, 'already' => false, 'account_invalid' => false,
                        'retryable' => false, 'reason' => '', 'reward' => null];
                }
                return $this->failure('签到响应未确认，请稍后重试', false, true, true);
            }
            if ($status !== 200) {
                $network = $status === 403 || $status === 429 || $status >= 500;
                return $this->failure('AnyRouter 暂时无法访问（HTTP ' . $status . '）', false, $network, $network);
            }
            $message = $this->message($body);
            $already = preg_match('/已经签到|已签到|重复签到|already (?:checked|signed)|checked in today/iu', $message) === 1;
            // A contradictory explicit failure wins over a generic code=0 field.
            $success = array_key_exists('success', $body) ? $body['success'] === true
                : (($body['ret'] ?? null) === 1 || ($body['code'] ?? null) === 0);
            $reward = null;
            if ($success && !$already && is_array($body['data'] ?? null)) {
                $quota = self::number($body['data']['quota_awarded'] ?? null);
                if ($quota !== null && $quota > 0) {
                    $reward = $quota / self::QUOTA_PER_USD;
                }
            }
            return ['success' => $success || $already, 'already' => $already, 'account_invalid' => false,
                'retryable' => false, 'reason' => $success || $already ? '' : $message, 'reward' => $reward];
        } catch (Throwable $exception) {
            return $this->failure('签到响应未确认，请稍后重试', false, true, true);
        }
    }

    private function getAsync(string $path, float $deadline, int $attempt = 0, array $extraHeaders = []): PromiseInterface
    {
        return $this->http->requestAsync('GET', self::ORIGIN . $path, $this->options($deadline, $extraHeaders))->then(
            function (ResponseInterface $response) use ($path, $deadline, $attempt, $extraHeaders) {
                $body = (string)$response->getBody();
                $cookie = strlen($body) <= 1048576 ? WafCookie::fromHtml($body) : null;
                if ($cookie !== null && $attempt < 2 && microtime(true) < $deadline) {
                    $this->cookies->setCookie(new SetCookie(['Name' => 'acw_sc__v2', 'Value' => $cookie,
                        'Domain' => 'anyrouter.top', 'Path' => '/', 'Secure' => true, 'Expires' => time() + 3600]));
                    return $this->getAsync($path, $deadline, $attempt + 1, $extraHeaders);
                }
                return $response;
            }
        );
    }

    private function authHeaders(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    private function options(float $deadline, array $extraHeaders = []): array
    {
        $remaining = max(0.05, $deadline - microtime(true));
        $headers = ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json',
            'Content-Type' => 'application/json', 'Origin' => self::ORIGIN, 'Referer' => self::ORIGIN . '/console',
            'X-Requested-With' => 'XMLHttpRequest'] + $extraHeaders;
        return ['headers' => $headers, 'cookies' => $this->cookies,
            'proxy' => $this->proxy,
            // Explicit curl options also defeat ALL_PROXY / NO_PROXY on the host.
            'curl' => [CURLOPT_PROXY => $this->proxy, CURLOPT_NOPROXY => $this->proxy === '' ? '*' : ''],
            'verify' => true, 'http_errors' => false, 'allow_redirects' => false,
            'connect_timeout' => min(2.5, $remaining), 'timeout' => min(8.0, $remaining),
            'progress' => static function ($total, $downloaded): void {
                if ($total > 1048576 || $downloaded > 1048576) {
                    throw new RuntimeException('上游响应过大');
                }
            }];
    }

    private static function payload(ResponseInterface $response): ?array
    {
        $text = (string)$response->getBody();
        $body = strlen($text) <= 1048576 ? json_decode($text, true) : null;
        return is_array($body) ? $body : null;
    }

    private function responseError(ResponseInterface $response, ?array $body): ?array
    {
        $status = $response->getStatusCode();
        if ($status === 401 || ($body !== null && ($body['success'] ?? null) === false
            && preg_match('/未登录|登录已过期|登录.*失效|无权进行此操作.*登录|令牌.*(?:无效|失效)|invalid (?:session|token)|not logged in|unauthorized/iu', $this->message($body)))) {
            return $this->failure('访问令牌无效或已失效，请更新账号令牌', true, false);
        }
        if ($body === null) {
            return $this->failure('网站验证未通过，请稍后重试', false, true, true);
        }
        if ($status !== 200) {
            $network = $status === 403 || $status === 429 || $status >= 500;
            return $this->failure('AnyRouter 暂时无法访问（HTTP ' . $status . '）', false, $network, $network);
        }
        return null;
    }

    private function message(array $body): string
    {
        foreach (['message', 'msg', 'message_key', 'error'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $message = trim(strip_tags($value));
                foreach ($this->secrets as $secret) {
                    if ($secret !== '') {
                        $message = str_replace($secret, '[已隐藏]', $message);
                    }
                }
                $message = preg_replace('/[\x00-\x1f\x7f]|(?:https?|socks5h?):\/\/\S+/i', '', $message) ?? '';
                return $message !== '' ? mb_substr($message, 0, 180) : '网站未返回有效的签到结果';
            }
        }
        return '网站未返回有效的签到结果';
    }

    private function failure(string $reason, bool $invalid, bool $retryable, bool $proxyFailure = false): array
    {
        return ['success' => false, 'account_invalid' => $invalid, 'retryable' => $retryable,
            'proxy_failure' => $proxyFailure, 'reason' => $reason];
    }

    private static function number($value): ?float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            return null;
        }
        $number = (float)$value;
        return is_finite($number) && abs($number) <= 1.0e18 ? $number : null;
    }

    private static function profileText($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', '', strip_tags($value)) ?? ''), 0, 80);
    }
}