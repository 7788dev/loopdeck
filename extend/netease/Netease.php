<?php

namespace netease;

use app\service\TaskMessage;
use netease\sdk\Client as CloudMusicClient;
use netease\sdk\Ncbl;
use Throwable;

/**
 * NetEase Cloud Music client.
 *
 * The protocol implementation follows NeteaseCloudMusicApiEnhanced/api-enhanced
 * (version 4.41.1, commit 2db6684453297ee86dec0492842f2320b08182d9).  The public methods intentionally
 * retain the legacy class API because the scheduler and the web console call
 * them directly.
 */
class Netease
{
    /**
     * Official chart playlists used as the last-resort candidate pool for the
     * daily task: 热歌榜, 飙升榜, 新歌榜 and 原创榜. 热歌榜 alone carries more
     * tracks than a full 300-song day.
     */
    protected const DAKA_CHART_PLAYLISTS = [3778678, 19723756, 3779629, 2884035];

    public $cookiezt = false;

    protected $musician_song_id;
    protected $_MINI_MODE = false;

    protected $userId;
    protected $csrf;
    protected $musicu;
    protected $config = [];
    protected $cookie;
    protected $sdk;
    protected $lastScrobbleStarts = 0;
    protected $lastScrobbleSeconds = 0;
    protected $lastScrobbleSongIds = [];
    protected $lastScrobbleElapsedSeconds = 0.0;
    protected $lastScrobbleRejections = [];

    /** @var array<int,array<int,array{id:int,time:int}>> */
    protected $dakaTrackCache = [];

    /** @var array<int,true>|null */
    protected $dakaHistoryCache = null;

    /**
     * True when the initial play-record history could not be completely
     * persisted. A partial seed is unsafe for a lifetime-unheard filter, so
     * the daily task must wait for a later retry instead of reporting songs
     * whose prior listening history is unknown.
     */
    protected bool $dakaHistorySeedIncomplete = false;

    private const DAKA_COMPLETION_WINDOW_SECONDS = 1800;
    protected ?int $dakaDeadlineAt = null;
    protected bool $dakaPreferSearch = false;

    protected $resourceTypeMap = [
        0 => 'R_SO_4_',
        1 => 'R_MV_5_',
        2 => 'A_PL_0_',
        3 => 'R_AL_3_',
        4 => 'A_DJ_1_',
        5 => 'R_VI_62_',
        6 => 'A_EV_2_',
        7 => 'A_DR_14_',
    ];

    public function __construct($userId = null, $csrf = null, $musicu = null, $config = [], $sdkClient = null)
    {
        $this->userId = $userId;
        $this->csrf = (string)($csrf ?? '');
        $this->musicu = (string)($musicu ?? '');
        $this->config = is_array($config) ? $config : [];
        $sdkConfig = is_array($this->config['sdk'] ?? null) ? $this->config['sdk'] : [];
        if (function_exists('config') && config('sys.is_netease_proxy') == 1) {
            $sdkConfig['proxy_url'] = 'http://forward.xdaili.cn:80';
            $sdkConfig['proxy_order_no'] = (string)config('sys.netease_proxy_orderno');
            $sdkConfig['proxy_secret'] = (string)config('sys.netease_proxy_secret');
        }
        $this->sdk = $sdkClient instanceof CloudMusicClient
            ? $sdkClient
            : new CloudMusicClient([
                'user_id' => $userId,
                'csrf' => $this->csrf,
                'music_u' => $this->musicu,
            ], $sdkConfig);
        $this->cookie = $this->sdk->sessionCookie();
    }

    /**
     * Backward-compatible raw HTTP helper.
     */
    protected function curl(
        string $method = '',
        string $url = '',
        array $params = [],
        string $cookie = null,
        string $os = null,
        bool $proxy = false,
        array $header = [],
        array $json = [],
        array $multipart = []
    ): array {
        return $this->rawRequest($method ?: 'GET', $url, [
            'params' => $params,
            'cookie' => $cookie,
            'os' => $os,
            'proxy' => $proxy,
            'headers' => $header,
            'json' => $json,
            'multipart' => $multipart,
        ]);
    }

    protected function rawRequest(string $method, string $url, array $options = []): array
    {
        return $this->sdk->rawRequest($method, $url, $options);
    }

    protected function requestApi(
        string $uri,
        array $data = [],
        string $crypto = 'eapi',
        array $options = []
    ): array {
        return $this->sdk->request($uri, $data, $crypto, $options);
    }

    protected function responseCookies(array $response): array
    {
        $cookies = [];
        foreach ($response['set_cookie'] ?? [] as $line) {
            if (preg_match('/^([^=;]+)=([^;]*)/', $line, $match)) {
                $cookies[$match[1]] = $match[2];
            }
        }
        return $cookies;
    }

    protected function decodeBody(array $response): array
    {
        $body = json_decode((string)($response['body'] ?? ''), true);
        return is_array($body) ? $body : [];
    }

    protected function jsonEncode($value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '{}' : $json;
    }

    protected function makeResult(int $code, string $message, $data = null): array
    {
        if (function_exists('resultArray')) {
            return resultArray($code, $message, $data);
        }
        $result = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $result['data'] = $data;
        }
        return $result;
    }

    public function randIP()
    {
        return random_int(36, 223) . '.' . random_int(1, 254) . '.' . random_int(1, 254) . '.' . random_int(1, 254);
    }

    private function generateRandomString($length = 4, string $alphabet = '0123456789abcdef')
    {
        $value = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < $length; $i++) {
            $value .= $alphabet[random_int(0, $max)];
        }
        return $value;
    }

    public function getRandNumber($start = 0, $end = 9, $length = 8)
    {
        $numbers = range($start, $end);
        shuffle($numbers);
        return implode('', array_slice($numbers, 0, $length));
    }

    public function login(string $cell, string $pwd, string $countrycode = '86')
    {
        $response = $this->requestApi('/api/w/login/cellphone', [
            'type' => '1',
            'https' => 'true',
            'phone' => $cell,
            'countrycode' => $countrycode,
            'password' => $pwd,
            'remember' => 'true',
            'secureCaptcha' => '',
        ], 'weapi', ['cookie' => '', 'os' => 'android', 'proxy' => true]);
        return $this->loginResult($response);
    }

    public function loginByEmail(string $cell, string $pwd): array
    {
        $response = $this->requestApi('/api/w/login', [
            'type' => '0',
            'https' => 'true',
            'username' => $cell,
            'password' => $pwd,
            'rememberLogin' => 'true',
        ], 'eapi', ['cookie' => '', 'proxy' => true]);
        return $this->loginResult($response);
    }

    protected function loginResult(array $response): array
    {
        $body = $this->decodeBody($response);
        if (($body['code'] ?? 0) !== 200) {
            return $this->makeResult(202, (string)($body['message'] ?? $body['msg'] ?? '登录失败'));
        }
        $cookies = $this->responseCookies($response);
        $profile = $body['profile'] ?? [];
        if (empty($profile)) {
            $sessionCookie = $this->sdk->serializeCookie($cookies);
            $status = $this->decodeBody($this->getInfo($sessionCookie));
            $profile = $status['profile'] ?? [];
        }
        if (empty($profile['userId']) || empty($cookies['MUSIC_U'])) {
            return $this->makeResult(201, '登录成功，但未获取到完整会话信息');
        }
        return $this->makeResult(200, '登录成功', [
            'user_id' => $profile['userId'],
            'nickname' => $profile['nickname'] ?? '',
            'avatar' => $profile['avatarUrl'] ?? '',
            'musicu' => $cookies['MUSIC_U'],
            'csrf' => $cookies['__csrf'] ?? '',
        ]);
    }

    protected function get_curl(
        string $url,
        $data = null,
        string $cookie = null,
        string $os = 'pc',
        bool $proxy = false,
        array $header = []
    ) {
        $options = [
            'params' => is_array($data) ? $data : [],
            'cookie' => $cookie,
            'os' => $os,
            'proxy' => $proxy,
            'headers' => $header,
        ];
        if (is_string($data)) {
            $options['body'] = $data;
        }
        return $this->rawRequest($data === null ? 'GET' : 'POST', $url, $options);
    }

    public function get_qr_key()
    {
        $body = $this->decodeBody($this->requestApi('/api/login/qrcode/unikey', ['type' => 3], 'eapi', ['cookie' => '']));
        return $body['unikey'] ?? ($body['data']['unikey'] ?? '');
    }

    public function qrLogin($key)
    {
        $response = $this->requestApi('/api/login/qrcode/client/login', [
            'key' => $key,
            'type' => 3,
        ], 'eapi', ['cookie' => '']);
        return $this->resolveQrResponse($response, false);
    }

    /**
     * Poll the 8810 security-verify QR. Same endpoint as qrLogin, but the unikey
     * comes from the risk-control `toast` of a prior 8810 response. The app must
     * already be logged into the account being verified.
     *
     * Mirrors yun_tool's `qr_check` against `/api/login/qrcode/client/login`:
     * 801 waiting -> 802 scanned -> 803 success; 800 expired.
     */
    public function qrCheckVerify($verifyUnikey)
    {
        $response = $this->requestApi('/api/login/qrcode/client/login', [
            'key' => (string)$verifyUnikey,
            'type' => 3,
        ], 'eapi', ['cookie' => '']);
        return $this->resolveQrResponse($response, true);
    }

    /**
     * Shared resolver for the qrcode/client/login endpoint.
     *
     * $isVerify switches the waiting/scanned copy so the verify flow tells the
     * user to scan the *verify* QR (already-logged-in app) rather than the login QR.
     */
    protected function resolveQrResponse(array $response, bool $isVerify): array
    {
        $body = $this->decodeBody($response);
        $code = (int)($body['code'] ?? 0);

        // 8810 risk control: "您当前的网络环境存在安全风险". When toast.type==1 the
        // toast carries a `unikey` for a second security-verify QR — scanning it
        // with an already-logged-in app clears the gate (yun_tool raise_phone_security_error).
        if ($code === 8810) {
            $toast = is_array($body['toast'] ?? null) ? $body['toast'] : [];
            $verifyUnikey = (string)($toast['unikey'] ?? '');
            if ($verifyUnikey !== '' && (int)($toast['type'] ?? 0) === 1) {
                return $this->makeResult(8810, (string)($body['message'] ?? '当前网络环境存在风险，请扫码完成安全验证'), [
                    'verify_unikey' => $verifyUnikey,
                    'verify_qrurl' => 'https://music.163.com/login?codekey=' . rawurlencode($verifyUnikey),
                    'nickname' => (string)($toast['nickname'] ?? ''),
                ]);
            }
            // 8810 without a verify unikey cannot be auto-resolved server-side.
            return $this->makeResult(8810, (string)($body['message'] ?? '当前网络环境存在风险，请稍后重试或更换网络'));
        }

        if ($code === 803) {
            $cookies = $this->responseCookies($response);
            $cookie = $this->sdk->serializeCookie($cookies);
            $status = $this->decodeBody($this->getInfo($cookie));
            $profile = $status['profile'] ?? ($status['account'] ?? []);
            if (!empty($profile['userId']) && !empty($cookies['MUSIC_U'])) {
                return $this->makeResult(200, '登录成功', [
                    'user_id' => $profile['userId'],
                    'nickname' => $profile['nickname'] ?? '',
                    'avatar' => $profile['avatarUrl'] ?? '',
                    'musicu' => $cookies['MUSIC_U'],
                    'csrf' => $cookies['__csrf'] ?? '',
                ]);
            }
            return $this->makeResult(0, '获取用户个人信息失败');
        }
        if ($code === 801) {
            return $this->makeResult(-1, $isVerify
                ? '请使用网易云音乐APP扫描验证二维码'
                : '请使用网易云音乐APP扫描二维码');
        }
        if ($code === 802) {
            return $this->makeResult(-1, $isVerify
                ? '验证二维码已扫描，请在APP中确认'
                : '二维码已扫描，请在APP中确认登录');
        }
        if ($code === 800) {
            return $this->makeResult(800, $isVerify ? '验证二维码已过期，请重新获取' : '请重新获取二维码');
        }
        return $this->makeResult($code, (string)($body['message'] ?? '二维码登录失败'));
    }

    public function getInfo($cookie)
    {
        return $this->requestApi('/api/w/nuser/account/get', [], 'weapi', ['cookie' => (string)$cookie]);
    }

    public function detail($uid)
    {
        return $this->requestApi('/api/v1/user/detail/' . (string)$uid, [], 'weapi');
    }

    public function level()
    {
        return $this->requestApi('/api/user/level', [], 'weapi');
    }

    public function getMusicUserInfo()
    {
        // The lifetime counter and the level breakdown can fail independently.
        try {
            $detail = $this->decodeBody($this->detail($this->userId));
        } catch (Throwable) {
            $detail = [];
        }
        $musicInfo = (int)($detail['code'] ?? 0) === 200 ? $detail : [];
        try {
            $level = $this->decodeBody($this->level());
        } catch (Throwable) {
            $level = [];
        }
        if ((int)($level['code'] ?? 0) === 200 && is_array($level['data'] ?? null)) {
            foreach (['nextLoginCount', 'nowLoginCount', 'nextPlayCount', 'nowPlayCount'] as $key) {
                if (isset($level['data'][$key])) {
                    $musicInfo[$key] = $level['data'][$key];
                }
            }
            $musicInfo['level'] ??= $level['data']['level'] ?? null;
        }
        return $musicInfo ?: false;
    }

    public function login_work()
    {
        $status = $this->decodeBody($this->getInfo($this->cookie));
        $code = (int)($status['code'] ?? 0);
        // An expired MUSIC_U gets HTTP 200 with a null account here (or code 301).
        // Only those two shapes prove logout; transport failures must not
        // invalidate a healthy account.
        if ($code === 301 || $code === 401 || ($code === 200 && !is_array($status['account'] ?? null))) {
            $this->cookiezt = true;
            return $this->makeResult(201, '登录已失效，请重新扫码登录');
        }
        if ($code !== 200) {
            return $this->makeResult(201, '登录状态检查失败');
        }
        return $this->makeResult(200, '登录成功' . $this->loginLevelSuffix());
    }

    /**
     * Best-effort level progress appended to the daily-login success copy.
     * The login itself already succeeded, so any failure of this decorative
     * read (transport exception, non-200, missing fields) falls back to the
     * plain message and must never downgrade the result or trigger a retry.
     * Remaining days reuse the console metric: nextLoginCount is the total
     * login days the next level requires, nowLoginCount the days already
     * accumulated, so the difference is the login days still missing.
     */
    private function loginLevelSuffix(): string
    {
        try {
            $level = $this->decodeBody($this->level());
        } catch (Throwable) {
            return '';
        }
        if ((int)($level['code'] ?? 0) !== 200 || !is_array($level['data'] ?? null)) {
            return '';
        }
        $loginCounts = [];
        foreach (['nextLoginCount', 'nowLoginCount'] as $key) {
            $value = $level['data'][$key] ?? null;
            if (!is_int($value) && !is_string($value)) {
                return '';
            }
            $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($count === false) {
                return '';
            }
            $loginCounts[$key] = $count;
        }
        $days = max(0, $loginCounts['nextLoginCount'] - $loginCounts['nowLoginCount']);
        return $days > 0 ? '，' . $days . '天后升级' : '';
    }

    public function sign()
    {
        $body = $this->decodeBody($this->requestApi('/api/point/dailyTask', ['type' => 1], 'eapi', ['os' => 'pc']));
        if (($body['code'] ?? 0) === 301) {
            $this->cookiezt = true;
            return $this->makeResult(201, '登录已失效，请重新扫码登录');
        }
        if (($body['code'] ?? 0) === -2) {
            return $this->makeResult(200, '今日已签到');
        }
        return $this->makeResult(($body['code'] ?? 0) === 200 ? 200 : 201, ($body['code'] ?? 0) === 200 ? '签到成功' : '签到失败');
    }

    public function personalized($limit)
    {
        $body = $this->decodeBody($this->requestApi('/api/personalized/playlist', [
            'limit' => (int)$limit,
            'total' => true,
            'n' => 1000,
        ], 'weapi'));
        $ids = [];
        foreach ($body['result'] ?? [] as $playlist) {
            if (isset($playlist['id'])) {
                $ids[] = $playlist['id'];
            }
        }
        return $ids;
    }

    public function getsongid($playlist_id)
    {
        $body = $this->playlist_detail($playlist_id);
        return $body['playlist']['trackIds'] ?? [];
    }

    public function get_search_playlist($keywords = '冷门', $type = 1000, $limit = 100)
    {
        $terms = ['冷门', '小众', '没人听的', '高级感vlog', '无人', '器乐', '后摇', '独立'];
        $keyword = $keywords === '冷门' ? $terms[array_rand($terms)] : $keywords;
        $body = $this->decodeBody($this->requestApi('/api/cloudsearch/pc', [
            's' => $keyword,
            'type' => $type,
            'limit' => $limit,
            'offset' => random_int(0, 10) * max(1, (int)$limit),
            'total' => true,
        ], 'eapi'));
        return $this->playlistIdsFromSearch($body);
    }

    public function get_search_playlist2($keywords = '冷门', $type = 1000, $limit = 50): array
    {
        // A short random hexadecimal query often returns no useful playlists.
        // Rotate through long-tail terms instead, while keeping a little
        // randomness so consecutive accounts do not walk the same results.
        $terms = [
            '冷门', '小众', '宝藏歌曲', '独立音乐', '器乐', '后摇', '古典',
            '氛围音乐', '影视原声', 'ACG', '粤语', '日语', '民谣', '翻唱',
        ];
        $keyword = $keywords === '冷门'
            ? $terms[array_rand($terms)]
            : (string)$keywords;
        $body = $this->decodeBody($this->requestApi('/api/cloudsearch/pc', [
            's' => $keyword,
            'type' => $type,
            'limit' => $limit,
            'offset' => random_int(0, 4) * max(1, (int)$limit),
            'total' => true,
        ], 'eapi'));
        $ids = $this->playlistIdsFromSearch($body);
        return $ids ?: $this->personalized($limit);
    }

    /** @return array<int,array{id:int,sourceId:int,time:int}> */
    public function search_songs(
        string $keywords,
        int $limit = 100,
        int $offset = 0,
        ?string $preferredArtist = null
    ): array
    {
        $body = $this->decodeBody($this->requestApi('/api/cloudsearch/pc', [
            's' => $keywords,
            'type' => 1,
            'limit' => max(1, min(100, $limit)),
            'offset' => max(0, $offset),
            'total' => true,
        ], 'eapi'));
        $songs = [];
        foreach ($body['result']['songs'] ?? [] as $song) {
            $id = (int)($song['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($preferredArtist !== null) {
                $matched = false;
                foreach (($song['ar'] ?? $song['artists'] ?? []) as $artist) {
                    $name = trim((string)($artist['name'] ?? ''));
                    if ($name !== '' && str_contains($name, $preferredArtist)) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
            }
            $songs[] = [
                'id' => $id,
                'sourceId' => 0,
                'time' => max(30, (int)ceil(($song['dt'] ?? $song['duration'] ?? 240000) / 1000)),
            ];
        }
        return $songs;
    }

    protected function playlistIdsFromSearch(array $body): array
    {
        $ids = [];
        foreach ($body['result']['playlists'] ?? [] as $playlist) {
            if (isset($playlist['id'])) {
                $ids[] = $playlist['id'];
            }
        }
        return $ids;
    }

    public function get_highquality_playlist($limit, $before = 0)
    {
        $tags = ['全部', '华语', '欧美', '韩语', '日语', '粤语', '小语种', '运动', 'ACG', '影视原声', '流行', '摇滚', '后摇', '古风', '民谣', '轻音乐', '电子', '器乐', '说唱', '古典', '爵士'];
        $body = $this->decodeBody($this->requestApi('/api/playlist/highquality/list', [
            'cat' => $tags[array_rand($tags)],
            'limit' => (int)$limit,
            'lasttime' => (int)$before,
            'total' => true,
        ], 'weapi'));
        $ids = [];
        foreach ($body['playlists'] ?? [] as $playlist) {
            if (isset($playlist['id'])) {
                $ids[] = $playlist['id'];
            }
        }
        return $ids;
    }

    /**
     * `n` used to be 100000, which pulls every track of a large playlist and
     * can be several megabytes of JSON. The daily task never needs more than a
     * few hundred, so ask for a bounded slice.
     */
    public function playlist_detail($playlist_id)
    {
        $trackLimit = max(1, min(100000, (int)($this->config['playlist_track_limit'] ?? 600)));
        return $this->decodeBody($this->requestApi('/api/v6/playlist/detail', [
            'id' => $playlist_id,
            'n' => $trackLimit,
            's' => 8,
        ], 'eapi'));
    }

    public function getCacheKey($params)
    {
        $keys = array_keys($params);
        sort($keys, SORT_STRING);
        $record = [];
        foreach ($keys as $key) {
            $record[$key] = $params[$key];
        }
        $plain = http_build_query($record);
        $block = 16 - (strlen($plain) % 16);
        $plain .= str_repeat("\0", $block === 16 ? 0 : $block);
        return base64_encode(openssl_encrypt($plain, 'AES-128-ECB', ')(13daqP@ssw0rd~', OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));
    }

    public function recommand_songs()
    {
        return $this->decodeBody($this->requestApi('/api/v3/discovery/recommend/songs', [], 'weapi'));
    }

    /** @return array<int,array{id:int,sourceId:int,time:int}> */
    public function daily_recommend_songs(): array
    {
        $body = $this->recommand_songs();
        $items = $body['data']['dailySongs'] ?? ($body['recommend'] ?? []);
        $songs = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $song = is_array($item['song'] ?? null) ? $item['song'] : $item;
            $id = (int)($song['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $songs[] = [
                'id' => $id,
                'sourceId' => 0,
                'time' => max(30, (int)ceil(($song['dt'] ?? $song['duration'] ?? 240000) / 1000)),
            ];
        }
        return $songs;
    }

    public function recommend_playlist()
    {
        $body = $this->decodeBody($this->requestApi('/api/v1/discovery/recommend/resource', [], 'weapi'));
        $ids = [];
        foreach ($body['recommend'] ?? [] as $playlist) {
            if (isset($playlist['id'])) {
                $ids[] = $playlist['id'];
            }
        }
        return $ids;
    }

    public function personalized_playlist($limit)
    {
        $body = $this->decodeBody($this->requestApi('/api/personalized/playlist', [
            'limit' => (int)$limit,
            'total' => true,
            'n' => 1000,
        ], 'weapi'));
        return $body['result'] ?? [];
    }

    public function get_new_songs()
    {
        $body = $this->decodeBody($this->requestApi('/api/personalized/newsong', [
            'type' => 'recommend',
            'limit' => 100,
            'areaId' => 0,
        ], 'weapi'));
        return $body['result'] ?? ($body['data'] ?? []);
    }

    public function get_songs_detail($songids)
    {
        $ids = preg_split('/\s*,\s*/', (string)$songids, -1, PREG_SPLIT_NO_EMPTY);
        $items = [];
        foreach ($ids as $id) {
            $items[] = ['id' => (int)$id];
        }
        return $this->requestApi('/api/v3/song/detail', ['c' => $this->jsonEncode($items)], 'weapi');
    }

    protected function scrobbleSong($songId, $sourceId, $time): bool
    {
        return $this->scrobbleBatch([[
            'id' => (int)$songId,
            'sourceId' => (int)$sourceId,
            'time' => max(1, (int)$time),
        ]]) === 1;
    }

    /**
     * Apply the current desktop-client PLV/PLD protocol. Each phase is uploaded
     * as an encrypted NCBL file, and a phase counts only when the response names
     * that exact file in data.successfiles.
     */
    protected function scrobbleBatch(array $songs): int
    {
        $startedAt = microtime(true);
        $this->lastScrobbleStarts = 0;
        $this->lastScrobbleSeconds = 0;
        $this->lastScrobbleSongIds = [];
        $this->lastScrobbleElapsedSeconds = 0.0;
        $songs = array_values(array_filter($songs, static fn($song): bool =>
            is_array($song) && (int)($song['id'] ?? 0) > 0
        ));
        if ($songs === []) {
            return 0;
        }

        $context = $this->sdk->desktopLogContext();
        if ((string)($context['auth']['token'] ?? '') === '') {
            $this->cookiezt = true;
            return 0;
        }
        $metaJson = Ncbl::buildMetaJson($context);
        $concurrency = max(1, min(16, (int)($this->config['daka_concurrency'] ?? 8)));
        $success = 0;
        foreach (array_chunk($songs, $concurrency, true) as $chunk) {
            $plvRequests = [];
            $plvFiles = [];
            $preparedSongs = [];
            foreach ($chunk as $index => $song) {
                $songId = (int)$song['id'];
                $duration = max(1, (int)($song['time'] ?? 240));
                $sourceId = (int)($song['sourceId'] ?? 0) > 0
                    ? (string)(int)$song['sourceId']
                    : (string)$songId;
                $logSong = [
                    'id' => $songId,
                    'bitrate' => max(1, (int)($song['bitrate'] ?? 320)),
                    'level' => (string)($song['level'] ?? 'exhigh'),
                    'vip' => !empty($song['vip']),
                    'time' => $duration,
                ];
                $source = [
                    'id' => $sourceId,
                    'type' => 'track',
                    'name' => (string)($song['source'] ?? 'list'),
                ];
                $timestamp = time();
                $nowMs = (int)round(microtime(true) * 1000);
                $plvBody = Ncbl::buildRecords([[
                    'time' => $timestamp,
                    'action' => '_plv',
                    'data' => Ncbl::buildPlv($context, $logSong, $source, $nowMs),
                ]]);
                $upload = $this->prepareNcblUpload($context, $metaJson, $plvBody);
                $plvRequests[$index] = $upload['request'];
                $plvFiles[$index] = $upload['fileName'];
                $preparedSongs[$index] = [
                    'song' => $logSong,
                    'source' => $source,
                    'timestamp' => $timestamp,
                    'nowMs' => $nowMs,
                ];
            }

            $plvResponses = $this->sdk->rawRequestMany($plvRequests, $concurrency);
            $pldRequests = [];
            $pldFiles = [];
            foreach ($preparedSongs as $index => $prepared) {
                $response = $plvResponses[$index] ?? [];
                $this->captureNcblAuthFailure($response);
                if (!Ncbl::uploadAccepted($response, (string)$plvFiles[$index])) {
                    continue;
                }
                $this->lastScrobbleStarts++;
                $logSong = $prepared['song'];
                $source = $prepared['source'];
                $duration = max(1, (int)$logSong['time']);
                $pldBody = Ncbl::buildRecords([[
                    'time' => (int)$prepared['timestamp'],
                    'action' => '_pld',
                    'data' => Ncbl::buildPld(
                        $context,
                        $logSong,
                        $source,
                        $duration,
                        (int)round(microtime(true) * 1000)
                    ),
                ]]);
                $upload = $this->prepareNcblUpload($context, $metaJson, $pldBody);
                $pldRequests[$index] = $upload['request'];
                $pldFiles[$index] = $upload['fileName'];
            }

            if ($pldRequests === []) {
                continue;
            }
            $pldResponses = $this->sdk->rawRequestMany($pldRequests, $concurrency);
            foreach ($pldRequests as $index => $_request) {
                $response = $pldResponses[$index] ?? [];
                $this->captureNcblAuthFailure($response);
                if (!Ncbl::uploadAccepted($response, (string)$pldFiles[$index])) {
                    continue;
                }
                $song = $preparedSongs[$index]['song'];
                $success++;
                $this->lastScrobbleSeconds += max(1, (int)($song['time'] ?? 240));
                $this->lastScrobbleSongIds[] = (int)$song['id'];
            }
        }
        $this->lastScrobbleElapsedSeconds = microtime(true) - $startedAt;
        return $success;
    }

    /**
     * Reproduce api-enhanced/module/scrobble.js for the daily unique-song task.
     * The two weblog phases are submitted immediately; the `time` value is only
     * a protocol field and this method never waits for real playback.
     *
     * api-enhanced submits exactly one log per request. Keep that wire shape for
     * compatibility, but send the independent requests concurrently so a normal
     * 300-song run reports immediately instead of simulating playback time.
     */
    protected function weblogScrobbleBatch(array $songs): int
    {
        $startedAt = microtime(true);
        $this->lastScrobbleStarts = 0;
        $this->lastScrobbleSeconds = 0;
        $this->lastScrobbleSongIds = [];
        $this->lastScrobbleElapsedSeconds = 0.0;
        $this->lastScrobbleRejections = [];
        $songs = array_values(array_filter($songs, static fn($song): bool =>
            is_array($song) && (int)($song['id'] ?? 0) > 0
        ));
        if ($songs === []) {
            return 0;
        }

        $concurrency = max(1, min(16, (int)($this->config['daka_concurrency'] ?? 12)));
        $options = [
            'domain' => 'https://clientlog.music.163.com',
            'os' => 'osx',
            'timeout' => max(2.0, min(30.0, (float)($this->config['daka_timeout'] ?? 8.0))),
            'connect_timeout' => max(1.0, min(15.0, (float)($this->config['daka_connect_timeout'] ?? 4.0))),
        ];
        $success = 0;
        foreach (array_chunk($songs, $concurrency, true) as $chunk) {
            if ($this->dakaTimeRemaining() <= 45) {
                break;
            }
            $startRequests = [];
            $playRequests = [];
            foreach ($chunk as $index => $song) {
                // api-enhanced receives HTTP query values, so these identifiers
                // are strings in the upstream JSON payload as well.
                $songId = (string)(int)$song['id'];
                $sourceId = (string)(int)($song['sourceId'] ?? 0);
                $playedSeconds = max(1, (int)($song['time'] ?? 240));
                $startRequests[$index] = [
                    'uri' => '/api/feedback/weblog',
                    'data' => [
                        'logs' => $this->jsonEncode([[
                            'action' => 'startplay',
                            'json' => [
                                'id' => $songId,
                                'type' => 'song',
                                'mainsite' => '1',
                                'mainsiteWeb' => '1',
                                'content' => 'id=' . $sourceId,
                            ],
                        ]]),
                    ],
                    'crypto' => 'eapi',
                    'options' => $options,
                ];
                $playRequests[$index] = [
                    'uri' => '/api/feedback/weblog',
                    'data' => [
                        'logs' => $this->jsonEncode([[
                            'action' => 'play',
                            'json' => [
                                'download' => 0,
                                'end' => 'playend',
                                'id' => $songId,
                                'sourceId' => $sourceId,
                                'time' => (string)$playedSeconds,
                                'type' => 'song',
                                'wifi' => 0,
                                'source' => 'list',
                                'mainsite' => '1',
                                'mainsiteWeb' => '1',
                                'content' => 'id=' . $sourceId,
                            ],
                        ]]),
                    ],
                    'crypto' => 'eapi',
                    'options' => $options,
                ];
            }

            $startResponses = $this->sendDakaWeblogMany($startRequests, $concurrency);
            foreach ($startResponses as $response) {
                if ($this->isDakaWeblogAccepted($response)) {
                    $this->lastScrobbleStarts++;
                } else {
                    $this->recordDakaRejection('startplay', $response);
                }
            }

            // Upstream always sends play after startplay, even if the first
            // response is rejected. Preserve that behavior for compatibility.
            $playResponses = $this->sendDakaWeblogMany($playRequests, $concurrency);
            foreach ($chunk as $index => $song) {
                if (!$this->isDakaWeblogAccepted($playResponses[$index] ?? [])) {
                    $this->recordDakaRejection('play', $playResponses[$index] ?? []);
                    continue;
                }
                $success++;
                $this->lastScrobbleSeconds += max(1, (int)($song['time'] ?? 240));
                $this->lastScrobbleSongIds[] = (int)$song['id'];
            }

            if ($this->cookiezt) {
                break;
            }
        }

        $this->lastScrobbleElapsedSeconds = microtime(true) - $startedAt;
        return $success;
    }

    /**
     * @param array<int|string,array{uri:string,data:array,crypto:string,options:array}> $requests
     * @return array<int|string,array>
     */
    private function sendDakaWeblogMany(array $requests, int $concurrency): array
    {
        $responses = $this->sdk->requestMany($requests, $concurrency);
        $retryRequests = [];
        foreach ($requests as $index => $request) {
            $body = $this->decodeBody($responses[$index] ?? []);
            $code = (int)($body['code'] ?? 0);
            if (in_array($code, [301, 401], true)) {
                $this->cookiezt = true;
            } elseif ($code !== 200) {
                $retryRequests[$index] = $request;
            }
        }

        if ($retryRequests !== []) {
            $retried = $this->sdk->requestMany($retryRequests, $concurrency);
            foreach ($retryRequests as $index => $_request) {
                $responses[$index] = $retried[$index] ?? [];
                $code = (int)($this->decodeBody($responses[$index])['code'] ?? 0);
                if (in_array($code, [301, 401], true)) {
                    $this->cookiezt = true;
                }
            }
        }

        return $responses;
    }

    private function isDakaWeblogAccepted(array $response): bool
    {
        return (int)($this->decodeBody($response)['code'] ?? 0) === 200;
    }

    /**
     * Keep a tally of the codes NetEase answered with so an operator can tell
     * "reported but not counted" apart from "the request was refused".
     */
    private function recordDakaRejection(string $phase, array $response): void
    {
        $code = (int)($this->decodeBody($response)['code'] ?? 0);
        $key = $phase . ':' . $code;
        $this->lastScrobbleRejections[$key] = ($this->lastScrobbleRejections[$key] ?? 0) + 1;
    }

    protected function dakaRejectionSummary(): string
    {
        if ($this->lastScrobbleRejections === []) {
            return '';
        }
        $parts = [];
        foreach ($this->lastScrobbleRejections as $key => $count) {
            $parts[] = $key . '×' . $count;
        }
        return implode(' ', $parts);
    }

    /**
     * Read the account's cumulative listen counter without allowing a broken
     * verification request to abort the whole daily task.
     *
     * @return array{code:int,listen_songs:int}
     */
    protected function dakaListenSongs(int $fallback): array
    {
        try {
            $body = $this->decodeBody($this->detail($this->userId));
        } catch (Throwable $exception) {
            return ['code' => 0, 'listen_songs' => $fallback];
        }

        $code = (int)($body['code'] ?? 0);
        if (in_array($code, [301, 401], true)) {
            $this->cookiezt = true;
        }

        $counter = $body['listenSongs'] ?? null;
        if ($code === 200 && !(is_int($counter) && $counter >= 0)
            && !(is_string($counter) && ctype_digit($counter))) {
            // A missing counter is not zero: persisting zero as the baseline
            // would count the account's entire history as today's progress.
            $code = 0;
        }

        return [
            'code' => $code,
            'listen_songs' => $code === 200
                ? (int)$counter
                : $fallback,
        ];
    }

    protected function dakaNow(): int
    {
        return time();
    }

    /** Leave a whole scheduler minute for the final read before the deadline. */
    protected function dakaRetryDelay(int $seconds): int
    {
        $now = $this->dakaNow();
        $deadline = $this->dakaDeadlineAt ?? (int)strtotime('tomorrow', $now);
        $lastVerification = (int)(floor(($deadline - 60) / 60) * 60);
        $remaining = $lastVerification - $now;
        return $remaining >= 60 ? min(max(60, $seconds), $remaining) : 0;
    }

    protected function dakaTimeRemaining(): int
    {
        return $this->dakaDeadlineAt === null ? PHP_INT_MAX
            : max(0, $this->dakaDeadlineAt - $this->dakaNow());
    }

    /**
     * Give NetEase's asynchronous listen counter a short, bounded settlement
     * window before submitting a replacement batch. Tests can override this
     * hook to keep their transport fully deterministic.
     */
    protected function waitDakaSettlement(int $seconds): void
    {
        $seconds = max(0, min(60, $seconds));
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    /**
     * @param array<string,mixed> $context
     * @return array{request:array{method:string,url:string,options:array},fileName:string}
     */
    private function prepareNcblUpload(array $context, string $metaJson, string $body): array
    {
        $payload = Ncbl::encrypt($metaJson, $body);
        $multipart = Ncbl::buildMultipart($payload);
        return [
            'request' => [
                'method' => 'POST',
                'url' => Ncbl::UPLOAD_URL,
                'options' => [
                    'cookie' => '',
                    'headers' => Ncbl::uploadHeaders($context, $multipart['boundary']),
                    'body' => $multipart['body'],
                    'timeout' => (float)($this->config['daka_timeout'] ?? 15.0),
                    'connect_timeout' => (float)($this->config['daka_connect_timeout'] ?? 8.0),
                ],
            ],
            'fileName' => $multipart['fileName'],
        ];
    }

    private function captureNcblAuthFailure(array $response): void
    {
        $body = json_decode((string)($response['body'] ?? ''), true);
        $code = is_array($body) ? (int)($body['code'] ?? 0) : 0;
        if (in_array($code, [301, 401], true)) {
            $this->cookiezt = true;
        }
    }

    /**
     * Ordered playlist pools for the daily task.
     *
     * Upstream reports `sourceid=<playlist>`, so every candidate has to come
     * from a real playlist. Search is only used to discover whole playlists;
     * the songs themselves still come from `playlist_detail` so they always
     * name a real source. The personalised new-song feed cannot name one and
     * stays excluded.
     *
     * Only songs the account has never heard count towards the daily tally,
     * so the pool order follows fresh-song supply: the account's own
     * playlists first (cheap, personalised), then random-keyword search
     * playlists — the long tail where an account that already heard the
     * popular catalog still finds unheard songs — and the official charts
     * last, since hot charts are exactly what everyone has already heard.
     * Each search round uses a fresh random keyword; every pool is resolved
     * lazily, so an earlier pool that fills the quota never triggers the
     * later ones.
     *
     * @return array<int,callable():array<int,int>>
     */
    protected function dakaPlaylistPools(string $source): array
    {
        $pools = [];
        $configured = $this->configuredDakaPlaylistIds();
        if ($configured !== []) {
            $pools[] = static fn(): array => $configured;
        }

        if ($source === 'highquality') {
            $preferred = fn(): array => $this->get_highquality_playlist(50);
        } elseif ($source === 'personalized') {
            $preferred = fn(): array => $this->personalized(50);
        } else {
            $preferred = fn(): array => $this->recommend_playlist();
        }
        if (!$this->dakaPreferSearch) {
            $pools[] = $preferred;
        }
        // Search is the long-tail source. Keep every configured search round
        // ahead of the hot charts: popular chart tracks are the least likely
        // to be fresh for an account with a large listening history.
        $searchRounds = max(1, min(8, (int)($this->config['daka_search_rounds'] ?? 4)));
        $searchPlaylistLimit = max(
            1,
            min(50, (int)($this->config['daka_search_playlists_per_round'] ?? 12))
        );
        for ($round = 0; $round < $searchRounds; $round++) {
            $pools[] = function () use ($searchPlaylistLimit): array {
                $ids = $this->normalizePlaylistIds($this->get_search_playlist2());
                shuffle($ids);
                return array_slice($ids, 0, $searchPlaylistLimit);
            };
        }
        // The play-record API is only a sample of lifetime listening. If the
        // selected feed was accepted but barely counted, try different pools
        // before consuming another batch on that same recommendation feed.
        if ($this->dakaPreferSearch) {
            $pools[] = $preferred;
        }
        // Official charts are the final safety net, not the first deep pool.
        $pools[] = static fn(): array => self::DAKA_CHART_PLAYLISTS;

        return $pools;
    }

    /**
     * @param mixed $playlists
     * @return array<int,int>
     */
    protected function normalizePlaylistIds($playlists): array
    {
        $ids = [];
        foreach (is_array($playlists) ? $playlists : [] as $playlistId) {
            $playlistId = (int)$playlistId;
            if ($playlistId > 0 && !in_array($playlistId, $ids, true)) {
                $ids[] = $playlistId;
            }
        }
        return $ids;
    }

    /** @return array<int,int> */
    protected function configuredDakaPlaylistIds(): array
    {
        $raw = trim((string)($this->config['daka_playlist_ids'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $ids = [];
        foreach (preg_split('/[^0-9]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $value) {
            $id = (int)$value;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return array_slice($ids, 0, 10);
    }

    /**
     * Collect candidates for one batch.
     *
     * `$limit` is a fresh-song quota: NetEase only counts songs the account
     * has never heard, so candidates are collected until that many unheard
     * songs are found, digging into progressively deeper pools, and songs
     * already in the per-account history (or in `$exclude`, submitted earlier
     * today) are skipped entirely instead of padding the batch with plays
     * that cannot count.
     *
     * @param array<int,true> $exclude
     * @return array<int,array{id:int,sourceId:int,time:int}>
     */
    protected function dakaCandidates(string $source, array $exclude, int $limit): array
    {
        $pools = $this->dakaPlaylistPools($source);
        $resolved = [];
        $songs = [];
        // Lifetime-heard songs can never count again, so they are excluded
        // during collection instead of only being ranked last: the quota is
        // spent on songs that can actually add to today's tally.
        $history = $this->dakaHistory();
        if ($this->dakaHistorySeedIncomplete) {
            return [];
        }
        $floors = [$this->dakaMinimumSongSeconds()];
        $relaxed = 30;
        if ($relaxed < $floors[0]) {
            // Second pass only widens the duration filter; the track cache
            // means it costs no additional requests.
            $floors[] = $relaxed;
        }
        foreach ($floors as $minimumSeconds) {
            foreach ($pools as $index => $pool) {
                if ($this->dakaTimeRemaining() <= 90) {
                    return $songs;
                }
                if (!array_key_exists($index, $resolved)) {
                    try {
                        $resolved[$index] = $this->normalizePlaylistIds($pool());
                    } catch (Throwable $exception) {
                        $resolved[$index] = [];
                    }
                }
                $this->appendPlaylistSongs($songs, $resolved[$index], $exclude, $history, $limit, $minimumSeconds);
                if (count($songs) >= $limit) {
                    return $songs;
                }
            }
        }
        return $songs;
    }

    /**
     * Playlist tracks, fetched at most once per run.
     *
     * Public playlist track lists are the same for every account, so they are
     * cached process-independently (6 hours): with N accounts per day a chart
     * or discovered long-tail playlist costs one upstream request instead of
     * N. The cache is best-effort — selection works without it.
     *
     * @return array<int,array{id:int,time:int}>
     */
    protected function dakaPlaylistTracks(int $playlistId): array
    {
        if (isset($this->dakaTrackCache[$playlistId])) {
            return $this->dakaTrackCache[$playlistId];
        }
        $trackLimit = max(1, min(100000, (int)($this->config['playlist_track_limit'] ?? 600)));
        // A configured playlist may be private. Never put its track list in a
        // process-wide cache, and use a versioned key so entries written by an
        // older release (before this isolation) cannot be reused.
        $sharedKey = $playlistId > 0
            && !in_array($playlistId, $this->configuredDakaPlaylistIds(), true)
            ? 'daka_public_playlist_tracks_v2_' . $playlistId . '_' . $trackLimit
            : null;
        if ($sharedKey !== null) {
            $cached = $this->dakaSharedCacheGet($sharedKey);
            if ($cached !== null) {
                $validCached = [];
                foreach ($cached as $track) {
                    if (!is_array($track)) {
                        continue;
                    }
                    $id = (int)($track['id'] ?? 0);
                    if ($id <= 0) {
                        continue;
                    }
                    $validCached[] = [
                        'id' => $id,
                        'time' => max(1, (int)($track['time'] ?? 240)),
                    ];
                }
                if ($validCached !== []) {
                    // Cache the public data, not the selection order. Each
                    // account/run should get an independent shuffle.
                    shuffle($validCached);
                    return $this->dakaTrackCache[$playlistId] = $validCached;
                }
            }
        }
        try {
            $playlist = $this->playlist_detail($playlistId);
        } catch (Throwable $exception) {
            return $this->dakaTrackCache[$playlistId] = [];
        }
        $playlistCode = (int)($playlist['code'] ?? 0);
        if (in_array($playlistCode, [301, 401], true)) {
            $this->cookiezt = true;
            return $this->dakaTrackCache[$playlistId] = [];
        }
        $tracks = [];
        foreach (is_array($playlist['playlist']['tracks'] ?? null) ? $playlist['playlist']['tracks'] : [] as $song) {
            $id = (int)($song['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $tracks[] = [
                'id' => $id,
                'time' => max(1, (int)ceil(($song['dt'] ?? $song['duration'] ?? 240000) / 1000)),
            ];
        }
        shuffle($tracks);
        if ($sharedKey !== null && $tracks !== []) {
            $this->dakaSharedCacheSet($sharedKey, $tracks, 21600);
        }
        return $this->dakaTrackCache[$playlistId] = $tracks;
    }

    /** Best-effort cross-account cache read; null when unavailable. */
    protected function dakaSharedCacheGet(string $key): ?array
    {
        try {
            $cached = \think\facade\Cache::get($key);
        } catch (Throwable $exception) {
            // No bootstrapped cache container (offline tests, bare CLI runs):
            // behave as a cache miss.
            return null;
        }
        return is_array($cached) ? $cached : null;
    }

    /** @param array<int,array{id:int,time:int>> $value */
    protected function dakaSharedCacheSet(string $key, array $value, int $ttlSeconds): void
    {
        try {
            \think\facade\Cache::set($key, $value, $ttlSeconds);
        } catch (Throwable $exception) {
            // Cache is an optimization; failures must not break selection.
        }
    }

    protected function dakaMinimumSongSeconds(): int
    {
        // Plays shorter than a minute are not counted by NetEase. Upstream
        // applies no filter at all, so stay just above that floor instead of
        // shrinking the candidate pool.
        return max(30, min(600, (int)($this->config['daka_min_song_seconds'] ?? 60)));
    }

    protected function isDakaSongDurationEligible(int $duration): bool
    {
        return $duration >= $this->dakaMinimumSongSeconds();
    }

    /**
     * @param array<int,array{id:int,sourceId:int,time:int}> $songs
     * @param array<int,int> $playlists
     * @param array<int,true> $exclude
     * @param array<int,true> $history
     */
    protected function appendPlaylistSongs(
        array &$songs,
        array $playlists,
        array $exclude,
        array $history,
        int $limit,
        ?int $minimumSeconds = null
    ): void {
        if (count($songs) >= $limit) {
            return;
        }
        $minimumSeconds ??= $this->dakaMinimumSongSeconds();
        shuffle($playlists);
        foreach ($playlists as $playlistId) {
            if ($this->dakaTimeRemaining() <= 75) {
                return;
            }
            $playlistId = (int)$playlistId;
            if ($playlistId <= 0) {
                continue;
            }
            foreach ($this->dakaPlaylistTracks($playlistId) as $track) {
                $id = (int)$track['id'];
                $duration = (int)$track['time'];
                if (isset($songs[$id])
                    || isset($exclude[$id])
                    || isset($history[$id])
                    || $duration < $minimumSeconds) {
                    continue;
                }
                $songs[$id] = [
                    'id' => $id,
                    'sourceId' => $playlistId,
                    'time' => $duration,
                ];
                if (count($songs) >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * Lifetime-reported songs. A play only counts towards the daily tally
     * the first time this account plays it, so this set is the exclusion
     * filter during candidate collection.
     *
     * On the first run the account's play-record charts (all-time + weekly)
     * seed the set with the songs NetEase itself reports as already played,
     * so songs heard before the tool existed are not treated as fresh. The
     * seed marker persists next to the history file; a failing fetch leaves
     * the marker unset and is retried on a later day.
     *
     * @return array<int,true>
     */
    protected function dakaHistory(): array
    {
        if ($this->dakaHistoryCache === null) {
            $this->dakaHistoryCache = $this->loadDakaHistory();
            if (!$this->dakaPlayRecordSeeded()) {
                $this->seedDakaHistoryFromPlayRecord();
            }
        }
        return $this->dakaHistoryCache;
    }

    /** @return array<int,true> */
    protected function loadDakaHistory(): array
    {
        $path = $this->dakaHistoryPath();
        if ($path === null || !is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)@file_get_contents($path), true);
        if (!is_array($decoded)) {
            return [];
        }
        $history = [];
        foreach ($decoded as $songId) {
            $id = (int)$songId;
            if ($id > 0) {
                $history[$id] = true;
            }
        }
        return $history;
    }

    protected function dakaPlayRecordSeeded(): bool
    {
        $historyPath = $this->dakaHistoryPath();
        $path = $this->dakaPlayRecordSeedPath();
        if ($historyPath === null || $path === null) {
            return true;
        }
        if (!is_file($path) || !is_file($historyPath)) {
            return false;
        }
        // A marker without a valid history array can be left behind by an
        // interrupted deployment or a failed write. Re-seed rather than
        // silently treating every song as fresh. JSON `null` is syntactically
        // valid, but it is not a usable history document.
        $decoded = json_decode((string)@file_get_contents($historyPath), true);
        return is_array($decoded) && json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Merge the account's play-record charts into the history set and mark
     * the seed as done. The api-enhanced `/api/v1/play/record` wrapper mirrors
     * NetEase's response (`allData` for type 0 and `weekData` for type 1), not
     * a generic `list` field. A failing endpoint is left unmarked so the next
     * run can retry; a valid empty response is still a successful seed for a
     * new account.
     */
    protected function seedDakaHistoryFromPlayRecord(): void
    {
        $this->dakaHistorySeedIncomplete = false;
        $seededIds = [];
        $failed = false;
        foreach ([0, 1] as $type) {
            try {
                $body = $this->decodeBody($this->requestApi('/api/v1/play/record', [
                    // api-enhanced's user_record module requires uid
                    // explicitly; the SDK session cookie does not inject it.
                    'uid' => $this->userId,
                    'type' => $type,
                ], 'weapi'));
            } catch (Throwable $exception) {
                $body = [];
            }
            if ((int)($body['code'] ?? 0) !== 200) {
                if (in_array((int)($body['code'] ?? 0), [301, 401], true)) {
                    $this->cookiezt = true;
                }
                $failed = true;
                continue;
            }
            $records = $type === 0
                ? ($body['allData'] ?? $body['list'] ?? $body['data'] ?? [])
                : ($body['weekData'] ?? $body['list'] ?? $body['data'] ?? []);
            foreach (is_array($records) ? $records : [] as $entry) {
                $this->collectDakaPlayRecordIds($entry, $seededIds);
            }
        }

        $history = $this->dakaHistoryCache ?? $this->loadDakaHistory();
        foreach (array_keys($seededIds) as $id) {
            $history[(int)$id] = true;
        }
        $this->dakaHistoryCache = $history;
        $historyPersisted = $this->rememberDakaHistoryIds(array_keys($history));

        // Do not create a permanent marker after a transient/network failure.
        // Partial IDs are persisted for diagnostics and the next run, but the
        // current daka run remains fail-closed until both charts are known.
        if ($failed || !$historyPersisted) {
            $this->dakaHistorySeedIncomplete = true;
            return;
        }

        $marker = $this->dakaPlayRecordSeedPath();
        if ($marker !== null) {
            if (!$this->writeDakaStateFile($marker, date('c'))) {
                $this->dakaHistorySeedIncomplete = true;
            }
        }
    }

    /**
     * Extract IDs from both the current API response and older compatible
     * response variants. A record normally contains `song.id`, while some
     * deployments expose `songId` or `id` directly.
     *
     * @param mixed $entry
     * @param array<int,true> $ids
     */
    protected function collectDakaPlayRecordIds($entry, array &$ids): void
    {
        if (!is_array($entry)) {
            return;
        }
        $id = (int)($entry['songId'] ?? $entry['song']['id'] ?? $entry['id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = true;
        }
    }

    /** Persist the history set without touching the cache. */
    protected function rememberDakaHistoryIds(array $songIds): bool
    {
        $path = $this->dakaHistoryPath();
        if ($path === null) {
            return false;
        }
        $ids = [];
        foreach ($songIds as $songId) {
            $id = (int)$songId;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        return $this->writeDakaStateFile($path, json_encode(
            array_keys($ids),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '[]');
    }

    protected function dakaPlayRecordSeedPath(): ?string
    {
        $historyPath = $this->dakaHistoryPath();
        if ($historyPath === null) {
            return null;
        }
        return substr($historyPath, 0, -5) . '.seeded';
    }

    protected function rememberDakaSongs(array $songIds): void
    {
        $history = $this->dakaHistory();
        foreach ($songIds as $songId) {
            $id = (int)$songId;
            if ($id > 0) {
                $history[$id] = true;
            }
        }
        $this->dakaHistoryCache = $history;

        $path = $this->dakaHistoryPath();
        if ($path === null) {
            return;
        }
        // Never truncate this set: dropping old IDs would allow a lifetime
        // repeat to be submitted again after an account passes 30,000 songs.
        $persisted = $this->writeDakaStateFile($path, json_encode(
            array_keys($history),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '[]');
        if (!$persisted) {
            // Force the next process to rebuild from NetEase's play record.
            // Keeping a seeded marker beside a stale history file could allow
            // these accepted songs to be selected again on a later day.
            $marker = $this->dakaPlayRecordSeedPath();
            if ($marker !== null && is_file($marker)) {
                @unlink($marker);
            }
            $this->dakaHistorySeedIncomplete = true;
        }
    }

    /**
     * Replace a state file atomically. Readers may run in another scheduler
     * process, so writing directly to the destination could expose a partial
     * JSON document even when file_put_contents uses LOCK_EX.
     */
    protected function writeDakaStateFile(string $path, string $contents): bool
    {
        $temporary = '';
        try {
            $temporary = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
                @unlink($temporary);
                return false;
            }
            @chmod($temporary, 0660);
            if (!@rename($temporary, $path)) {
                @unlink($temporary);
                return false;
            }
            return true;
        } catch (Throwable $exception) {
            if ($temporary !== '') {
                @unlink($temporary);
            }
            return false;
        }
    }

    /** @return array<string,mixed> */
    protected function loadDakaDailyState(): array
    {
        $path = $this->dakaDailyStatePath();
        if ($path === null || !is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)@file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string,mixed> $state */
    protected function rememberDakaDailyState(array $state): bool
    {
        $path = $this->dakaDailyStatePath();
        if ($path === null) {
            // Explicitly disabling persistence is supported by offline tools.
            // A directory creation failure must not silently disable it.
            return array_key_exists('daka_history_dir', $this->config)
                && trim((string)$this->config['daka_history_dir']) === '';
        }
        return $this->writeDakaStateFile(
            $path,
            json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'
        );
    }

    protected function dakaDailyStatePath(): ?string
    {
        $historyPath = $this->dakaHistoryPath();
        if ($historyPath === null) {
            return null;
        }
        return substr($historyPath, 0, -5) . '.daily.json';
    }

    /**
     * Remove the per-account state files. Account deletion used to leave both
     * JSON files behind forever.
     */
    public function forgetDakaState(): void
    {
        $path = $this->dakaHistoryPath();
        if ($path === null) {
            return;
        }
        $this->dakaHistoryCache = [];
        $this->dakaTrackCache = [];
        foreach ([$path, substr($path, 0, -5) . '.daily.json', substr($path, 0, -5) . '.seeded'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    protected function dakaHistoryPath(): ?string
    {
        if (array_key_exists('daka_history_dir', $this->config)
            && trim((string)$this->config['daka_history_dir']) === '') {
            return null;
        }
        $configured = trim((string)($this->config['daka_history_dir'] ?? ''));
        $directory = $configured !== ''
            ? $configured
            : (function_exists('runtime_path')
                ? rtrim((string)runtime_path(), '/\\') . DIRECTORY_SEPARATOR . 'netease-daka'
                : rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'loopdeck-netease-daka');
        if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
            return null;
        }
        return $directory . DIRECTORY_SEPARATOR . hash('sha256', (string)$this->userId) . '.json';
    }

    public function _listen($songid, $times)
    {
        $songs = [];
        for ($i = 0; $i < (int)$times; $i++) {
            $songs[] = ['id' => $songid, 'sourceId' => 0, 'time' => 240];
        }
        $count = $this->scrobbleBatch($songs);
        return $this->jsonEncode(['code' => 200, 'count' => $count]);
    }

    public function listen()
    {
        $songId = $this->config['songid'] ?? '';
        $times = max(1, (int)($this->config['times'] ?? 1));
        if ($songId === '') {
            return $this->makeResult(201, '歌曲ID不能为空');
        }
        $detail = $this->decodeBody($this->get_songs_detail($songId));
        if (empty($detail['songs'][0]['id'])) {
            return $this->makeResult(201, '歌曲ID：' . $songId . ' 不存在或暂时无法读取');
        }
        $duration = (int)ceil(($detail['songs'][0]['dt'] ?? 240000) / 1000);
        $songs = [];
        for ($i = 0; $i < $times; $i++) {
            $songs[] = ['id' => $songId, 'sourceId' => 0, 'time' => $duration];
        }
        $success = $this->scrobbleBatch($songs);
        if ($success <= 0) {
            return $this->makeResult(201, '歌曲 ' . $songId . ' 的播放上报未被确认，请稍后重试');
        }
        return $this->makeResult(
            200,
            '歌曲 ' . $songId . ' 已提交完播上报 ' . $success . '/' . $times . ' 次，提交时长约 '
            . (int)ceil($this->lastScrobbleSeconds / 60) . ' 分钟；实际计数以网易云入账为准',
            [
                'plv_confirmed' => $this->lastScrobbleStarts,
                'pld_confirmed' => $success,
                'submitted_seconds' => $this->lastScrobbleSeconds,
                'elapsed_seconds' => round($this->lastScrobbleElapsedSeconds, 3),
            ]
        );
    }

    public function _daka_new()
    {
        return $this->daka_new();
    }

    public function daka_new()
    {
        $startedAt = microtime(true);
        $now = $this->dakaNow();
        $today = date('Y-m-d', $now);
        $dailyState = $this->loadDakaDailyState();
        $stateDate = (string)($dailyState['date'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $stateDate) && $stateDate < $today
            && empty($dailyState['completed']) && empty($dailyState['sealed'])
            && !empty($dailyState['next_verification_at'])) {
            // A delayed scheduler must finish yesterday before starting a new
            // baseline. Otherwise the only visible final result is lost.
            $target = max(1, min(300, (int)($dailyState['target'] ?? 300)));
            $progress = min($target, max(0, (int)($dailyState['actual_progress'] ?? 0)));
            $dailyState['sealed'] = true;
            $dailyState['next_verification_at'] = 0;
            $dailyState['reason'] = '上次任务的核验窗口已结束';
            $dailyState['updated_at'] = date('c', $now);
            $this->rememberDakaDailyState($dailyState);
            return $this->makeResult(201, $stateDate . ' 已完成 ' . $progress . '/' . $target
                . '，上次任务的核验窗口已结束', [
                    'submitted' => 0, 'retry_after_seconds' => 0, 'run_date' => $stateDate,
                    'daily_actual_progress' => $progress, 'daily_target' => $target,
                ]);
        }
        $sameDay = $stateDate === $today;
        $windowStartedAt = $sameDay ? (int)($dailyState['window_started_at'] ?? $now) : $now;
        $windowStartedAt = min($now, max(1, $windowStartedAt));
        $this->dakaDeadlineAt = min($windowStartedAt + self::DAKA_COMPLETION_WINDOW_SECONDS,
            (int)strtotime($today . ' +1 day'));
        $dailyState = array_replace($sameDay ? $dailyState : [], [
            'date' => $today, 'window_started_at' => $windowStartedAt,
            'deadline_at' => $this->dakaDeadlineAt,
        ]);
        if (!$this->rememberDakaDailyState($dailyState)) {
            return $this->makeResult(201, '保存打卡进度失败，本次未上报', ['submitted' => 0, 'retry_after_seconds' => 0]);
        }
        // Six default batches can now settle and be replaced within 30 minutes.
        $retrySeconds = max(60, min(120, (int)($this->config['daka_retry_seconds'] ?? 60)));
        $before = $this->dakaListenSongs(0);
        $beforeCode = $before['code'];
        $listenSongs = $before['listen_songs'];
        if (in_array($beforeCode, [301, 401], true)) {
            $this->cookiezt = true;
            return $this->makeResult(201, '登录状态已失效', [
                'submitted' => 0,
                'retry_after_seconds' => 0,
            ]);
        }
        if ($beforeCode !== 200) {
            $retryAfter = $this->dakaRetryDelay($retrySeconds);
            $dailyState['next_verification_at'] = $retryAfter > 0 ? $this->dakaNow() + $retryAfter : 0;
            $dailyState['sealed'] = $retryAfter === 0;
            $dailyState['reason'] = '网易云听歌数据读取失败';
            $dailyState['updated_at'] = date('c', $this->dakaNow());
            $this->rememberDakaDailyState($dailyState);
            return $this->makeResult(201, $retryAfter > 0 ? '网易云听歌数据读取失败，稍后自动重试'
                : '网易云听歌数据读取失败，本轮核验已结束（限时30分钟）', [
                'submitted' => 0,
                'retry_after_seconds' => $retryAfter,
                'next_verification_at' => $dailyState['next_verification_at'],
                'deadline_at' => $this->dakaDeadlineAt,
                'run_date' => $today,
                'target_reached' => false,
            ]);
        }

        $source = (string)($this->config['daka_music_from'] ?? 'daily_recommend');
        $target = max(1, min(300, (int)($this->config['daka_limit'] ?? 300)));
        $baseline = $sameDay
            ? (int)($dailyState['listen_songs_baseline']
                ?? $dailyState['listen_songs_before']
                ?? $listenSongs)
            : $listenSongs;
        $observedBefore = max(
            $listenSongs,
            $sameDay ? (int)($dailyState['listen_songs_observed']
                ?? $dailyState['listen_songs_after']
                ?? $listenSongs) : $listenSongs
        );
        $baseline = min($baseline, $observedBefore);
        $actualProgressBefore = min($target, max(0, $observedBefore - $baseline));
        $remainingBefore = max(0, $target - $actualProgressBefore);
        $submittedTotal = $sameDay ? max(0, (int)($dailyState['submitted_total']
            ?? $dailyState['submitted']
            ?? 0)) : 0;
        $startAcceptedTotal = $sameDay ? max(0, (int)($dailyState['startplay_accepted_total']
            ?? $dailyState['plv_confirmed']
            ?? 0)) : 0;
        $playAcceptedTotal = $sameDay ? max(0, (int)($dailyState['play_accepted_total']
            ?? $dailyState['pld_confirmed']
            ?? 0)) : 0;
        $reportedSecondsTotal = $sameDay ? max(0, (int)($dailyState['reported_play_seconds']
            ?? $dailyState['submitted_seconds']
            ?? 0)) : 0;
        $repeatSubmittedTotal = $sameDay ? max(0, (int)($dailyState['repeat_submitted_total'] ?? 0)) : 0;
        $attempts = $sameDay
            ? max(0, (int)($dailyState['attempts'] ?? ($submittedTotal > 0 ? 1 : 0)))
            : 0;
        $stalledRuns = $sameDay ? max(0, (int)($dailyState['stalled_runs'] ?? 0)) : 0;
        $topupsUsed = $sameDay ? max(0, (int)($dailyState['topups_used'] ?? 0)) : 0;
        $verifications = $sameDay ? max(0, (int)($dailyState['verifications'] ?? 0)) : 0;
        $submittedToday = [];
        if ($sameDay && is_array($dailyState['submitted_song_ids'] ?? null)) {
            foreach ($dailyState['submitted_song_ids'] as $songId) {
                $songId = (int)$songId;
                if ($songId > 0) {
                    $submittedToday[$songId] = true;
                }
            }
        }

        $maxBatches = max(1, min(30, (int)($this->config['daka_max_batches_per_day'] ?? 6)));
        $settlementChecks = max(1, min(2, (int)($this->config['daka_max_verification_runs'] ?? 2)));
        $settlementWait = max(0, min(60, (int)($this->config['daka_internal_wait_seconds'] ?? 15)));
        $lastSubmittedAt = $sameDay ? max(0, (int)($dailyState['last_submitted_at'] ?? 0)) : 0;
        if ($lastSubmittedAt === 0 && $sameDay && $submittedTotal > 0) {
            $lastSubmittedAt = max(0, (int)strtotime((string)($dailyState['updated_at'] ?? '')));
        }
        $nextVerificationAt = $sameDay ? max(0, (int)($dailyState['next_verification_at'] ?? 0)) : 0;
        $nextVerificationAt = min($nextVerificationAt, $now + $retrySeconds);
        // The profile counter commonly settles minutes after weblog accepts
        // a batch. Preserve replacement capacity while that batch is pending.
        $canSubmit = $this->dakaTimeRemaining() > 90 && $attempts < $maxBatches && $now >= $nextVerificationAt
            && ($lastSubmittedAt === 0 || $now >= $lastSubmittedAt + $retrySeconds * $settlementChecks);
        // Keep a small replacement cushion for accepted weblogs that NetEase
        // declines to count. This is a submission ceiling, not a new quota;
        // candidates remain lifetime- and same-day-unique.
        $submissionCushion = max(4, min(60, (int)ceil($target * 0.2)));
        $maxSubmittedPerDay = $maxBatches * ($target + $submissionCushion);
        $canSubmit = $canSubmit && $submittedTotal < $maxSubmittedPerDay;
        // Reserve one cushion for the first batch and one more for bounded
        // replacements.  The old ceiling only covered the target plus one
        // cushion, which meant that once the first batch consumed that
        // cushion there was no room left to replace songs that the upstream
        // accepted but did not add to listenSongs.
        $submissionCeiling = min($maxSubmittedPerDay, max(
            $target + ($submissionCushion * 2),
            $submittedTotal + $remainingBefore + $submissionCushion
        ));

        $currentListenSongs = $listenSongs;
        $remaining = $remainingBefore;
        $submittedThisRun = 0;
        $startAcceptedThisRun = 0;
        $playAcceptedThisRun = 0;
        $reportedSecondsThisRun = 0;
        $candidateCountTotal = 0;
        $internalBatches = 0;
        $protocolWaitSeconds = 0;
        $lastDelta = 0;
        $reason = '';
        $runRejections = [];

        $persist = function (bool $completed, bool $sealed) use (
            &$observedBefore,
            &$actualProgressBefore,
            &$remaining,
            &$submittedTotal,
            &$submittedToday,
            &$startAcceptedTotal,
            &$playAcceptedTotal,
            &$reportedSecondsTotal,
            &$repeatSubmittedTotal,
            &$topupsUsed,
            &$attempts,
            &$stalledRuns,
            &$verifications,
            $today,
            $target,
            $baseline,
            &$currentListenSongs,
            &$internalBatches,
            &$protocolWaitSeconds,
            &$lastSubmittedAt,
            &$nextVerificationAt,
            &$reason,
            $windowStartedAt
        ): bool {
            return $this->rememberDakaDailyState([
                'date' => $today,
                'window_started_at' => $windowStartedAt,
                'deadline_at' => $this->dakaDeadlineAt,
                'reason' => $reason,
                'target' => $target,
                'listen_songs_baseline' => $baseline,
                'listen_songs_observed' => $observedBefore,
                'actual_progress' => $actualProgressBefore,
                'submitted_total' => $submittedTotal,
                'submitted_song_ids' => array_keys($submittedToday),
                'startplay_accepted_total' => $startAcceptedTotal,
                'play_accepted_total' => $playAcceptedTotal,
                'reported_play_seconds' => $reportedSecondsTotal,
                'repeat_submitted_total' => $repeatSubmittedTotal,
                'topups_used' => $topupsUsed,
                'attempts' => $attempts,
                'stalled_runs' => $stalledRuns,
                'verifications' => $verifications,
                'completed' => $completed,
                'sealed' => $sealed,
                'internal_batches' => $internalBatches,
                'last_submitted_at' => $lastSubmittedAt,
                'next_verification_at' => $nextVerificationAt,
                // Keep legacy fields readable during a rolling deployment.
                'submitted' => $submittedTotal,
                'plv_confirmed' => $startAcceptedTotal,
                'pld_confirmed' => $playAcceptedTotal,
                'submitted_seconds' => $reportedSecondsTotal,
                'listen_songs_before' => $baseline,
                'listen_songs_after' => $currentListenSongs,
                'listen_songs_delta' => $actualProgressBefore,
                'protocol_wait_seconds' => $protocolWaitSeconds,
                'updated_at' => date('c', $this->dakaNow()),
            ]);
        };

        if ($actualProgressBefore >= $target) {
            $nextVerificationAt = 0;
            // A same-day state that is not yet completed means a previous run
            // submitted its batches and left settlement to the scheduler; this
            // run only confirms the settled counter and must report the day's
            // real totals. The duplicate notice stays for post-completion runs.
            $alreadyCompleted = $sameDay && !empty($dailyState['completed']);
            if ($alreadyCompleted) {
                $confirmedBefore = $listenSongs;
                $confirmedDelta = 0;
                $message = '今日已完成，无需重复打卡';
            } else {
                $confirmedBefore = $baseline;
                $confirmedDelta = max(0, $observedBefore - $baseline);
                $message = '本次已听歌 ' . $confirmedDelta . ' 首，累计听歌总数由 '
                    . $confirmedBefore . ' 首变更为 ' . $observedBefore . ' 首';
            }
            $persist(true, true);
            return $this->makeResult(200, $message,
                [
                    'submitted' => 0,
                    'daily_target' => $target,
                    'daily_confirmed' => $actualProgressBefore,
                    'daily_actual_progress' => $actualProgressBefore,
                    'daily_remaining' => 0,
                    'target_reached' => true,
                    'skipped_duplicate' => $alreadyCompleted,
                    'verification_only' => !$alreadyCompleted,
                    'attempts' => $attempts,
                    'internal_batches' => 0,
                    'retry_after_seconds' => 0,
                    'run_date' => $today,
                    'deadline_at' => $this->dakaDeadlineAt,
                    'protocol_wait_seconds' => 0,
                    'listen_songs_before' => $confirmedBefore,
                    'listen_songs_after' => $observedBefore,
                    'listen_songs_delta' => $confirmedDelta,
                ]
            );
        }

        // Old releases sealed accepted-but-unsettled batches as failures.
        // Resume verification of those states; only the actual counter can
        // establish completion. The persisted attempt count still bounds sends.

        $refresh = function () use (
            &$currentListenSongs,
            &$observedBefore,
            &$actualProgressBefore,
            &$remaining,
            &$lastDelta,
            $baseline,
            $target
        ): int {
            $previous = $currentListenSongs;
            $probe = $this->dakaListenSongs($currentListenSongs);
            if ($probe['code'] !== 200) {
                return $probe['code'];
            }
            $currentListenSongs = max($currentListenSongs, $probe['listen_songs']);
            $lastDelta = max(0, $currentListenSongs - $previous);
            $observedBefore = max($observedBefore, $currentListenSongs);
            $actualProgressBefore = min($target, max(0, $observedBefore - $baseline));
            $remaining = max(0, $target - $actualProgressBefore);
            return 200;
        };

        while ($canSubmit && $this->dakaTimeRemaining() > 90 && $attempts < $maxBatches && $remaining > 0) {
            $available = max(0, $submissionCeiling - $submittedTotal);
            if ($available <= 0) {
                $reason = '已达到本次补齐安全上限';
                break;
            }
            // Ask for a few extra fresh songs in every batch.  A successful
            // weblog response is not proof that the daily counter will move,
            // so taking only `$remaining` candidates reproduces the 296/300
            // dead-end: the next batch can only repeat the same shortfall.
            $batchCushion = min(
                $submissionCushion,
                max(4, (int)ceil($remaining * 0.2))
            );
            $candidateLimit = min(
                1000,
                max(1, min($remaining + $batchCushion, $available))
            );
            $this->dakaPreferSearch = $submittedTotal > 0 && $actualProgressBefore * 5 < $submittedTotal * 4;
            if ($this->dakaPreferSearch && $remaining > 10) {
                // Low-yield batches need enough genuinely different candidates;
                // shrinking every replacement to the shortfall repeats the stall.
                $candidateLimit = min($target + $submissionCushion, $maxSubmittedPerDay - $submittedTotal,
                    max($candidateLimit, (int)ceil($remaining * $submittedTotal / max(1, $actualProgressBefore))));
            }
            $candidates = $this->dakaCandidates($source, $submittedToday, $candidateLimit);
            $candidateCountTotal += count($candidates);
            if ($this->dakaTimeRemaining() <= 90) {
                $reason = '本轮核验时间已用尽';
                break;
            }
            if ($this->cookiezt) {
                $reason = '登录状态已失效';
                break;
            }
            if ($this->dakaHistorySeedIncomplete) {
                $reason = '读取历史听歌记录失败';
                break;
            }
            $songs = array_slice($candidates, 0, $candidateLimit, true);
            if ($songs === []) {
                $reason = '未获取到可用于补齐的新歌曲';
                break;
            }

            $hadSubmitted = $submittedTotal > 0;
            $submitted = count($songs);
            $submittedTotal += $submitted;
            $attempts++;
            if ($hadSubmitted && $submitted > 0) {
                $topupsUsed++;
            }
            foreach ($songs as $song) {
                $songId = (int)($song['id'] ?? 0);
                if ($songId > 0) {
                    $submittedToday[$songId] = true;
                }
            }
            // Journal before network I/O. If the worker dies after NetEase
            // accepts a request, its next lease keeps the original baseline
            // and does not replay the reserved song IDs.
            $previousSubmittedAt = $lastSubmittedAt;
            $previousVerificationAt = $nextVerificationAt;
            $lastSubmittedAt = $this->dakaNow();
            $nextVerificationAt = $lastSubmittedAt + $retrySeconds;
            if (!$persist(false, false)) {
                $submittedTotal -= $submitted;
                $attempts--;
                if ($hadSubmitted) {
                    $topupsUsed--;
                }
                foreach ($songs as $song) {
                    unset($submittedToday[(int)$song['id']]);
                }
                $lastSubmittedAt = $previousSubmittedAt;
                $nextVerificationAt = $previousVerificationAt;
                $reason = '保存打卡进度失败，本次未上报';
                break;
            }
            $internalBatches++;
            $submittedThisRun += $submitted;
            try {
                $success = max(0, (int)$this->weblogScrobbleBatch($songs));
            } catch (Throwable $exception) {
                $reason = '播放上报异常，等待核验后重试';
                break;
            }
            $startAcceptedThisRun += (int)$this->lastScrobbleStarts;
            $playAcceptedThisRun += $success;
            $reportedSecondsThisRun += (int)$this->lastScrobbleSeconds;
            $startAcceptedTotal += (int)$this->lastScrobbleStarts;
            $playAcceptedTotal += $success;
            $reportedSecondsTotal += (int)$this->lastScrobbleSeconds;
            if ($success > 0) {
                $this->rememberDakaSongs($this->lastScrobbleSongIds);
            }
            foreach ($this->lastScrobbleRejections as $key => $count) {
                $runRejections[$key] = ($runRejections[$key] ?? 0) + (int)$count;
            }

            $probeCode = $refresh();
            if ($probeCode !== 200) {
                $reason = $this->cookiezt ? '登录状态已失效' : '累计听歌核验失败';
                $lastDelta = 0;
            } elseif ($lastDelta > 0) {
                $stalledRuns = 0;
            } else {
                $stalledRuns++;
            }
            $verifications++;
            $persist(false, false);

            if ($this->cookiezt || $probeCode !== 200 || $remaining === 0) {
                break;
            }
            if ($lastDelta <= 0) {
                $reason = '等待网易云累计听歌入账';
                break;
            }
        }

        // One last bounded settlement check catches the common case where the
        // endpoint acknowledges the batch before the profile counter catches
        // up. Longer settlement waits are handed back to the scheduler so a
        // pending account does not occupy a PHP worker for several minutes.
        $settlementWait = min($settlementWait, max(0, $this->dakaTimeRemaining() - 30));
        if ($remaining > 0 && $internalBatches > 0 && !$this->cookiezt
            && $lastDelta <= 0 && $settlementWait > 0) {
            $this->waitDakaSettlement($settlementWait);
            $protocolWaitSeconds += $settlementWait;
            $probeCode = $refresh();
            if ($probeCode !== 200) {
                $reason = $this->cookiezt ? '登录状态已失效' : '累计听歌核验失败';
            } elseif ($remaining === 0) {
                $reason = '';
            }
        }

        $completed = $remaining === 0;
        $retryAfter = 0;
        if (!$completed && !$this->cookiezt) {
            $delay = $nextVerificationAt > $this->dakaNow()
                ? $nextVerificationAt - $this->dakaNow()
                : $retrySeconds;
            $retryAfter = $this->dakaRetryDelay($delay);
        }
        $nextVerificationAt = $retryAfter > 0 ? $this->dakaNow() + $retryAfter : 0;
        if (!$completed && $reason === '') {
            $reason = $attempts >= $maxBatches || $submittedTotal >= $maxSubmittedPerDay
                ? '已达到每日上报批次上限，仅核验已上报歌曲'
                : '等待网易云累计听歌入账';
        }
        if (!$completed && !$this->cookiezt && $retryAfter === 0) {
            $reason = '本轮核验已结束（限时30分钟），网易云实际计数未达到目标';
        }
        $persist($completed, $retryAfter === 0);

        $delta = max(0, $currentListenSongs - $listenSongs);
        if ($completed) {
            $message = '本次已听歌 ' . $delta . ' 首，累计听歌总数由 ' . $listenSongs
                . ' 首变更为 ' . $currentListenSongs . ' 首';
        } elseif ($retryAfter > 0) {
            $capped = str_contains($reason, '上限');
            $message = '已确认 ' . $actualProgressBefore . '/' . $target . '，'
                . ($capped ? '本次上报已达上限' : '其余待网易云入账')
                . '，' . (int)ceil($retryAfter / 60) . ' 分钟后自动重试';
        } else {
            $message = '已完成 ' . $actualProgressBefore . '/' . $target . '，' . $reason;
        }

        return $this->makeResult($completed ? 200 : 201, $message, [
            'submitted' => $submittedThisRun,
            'candidate_count' => $candidateCountTotal,
            'plv_confirmed' => $startAcceptedThisRun,
            'pld_confirmed' => $playAcceptedThisRun,
            'startplay_accepted' => $startAcceptedThisRun,
            'play_accepted' => $playAcceptedThisRun,
            'submitted_seconds' => $reportedSecondsThisRun,
            'reported_play_seconds' => $reportedSecondsThisRun,
            'elapsed_seconds' => round(microtime(true) - $startedAt, 3),
            'protocol_wait_seconds' => $protocolWaitSeconds,
            'report_mode' => 'api-enhanced-scrobble',
            'listen_songs_before' => $listenSongs,
            'listen_songs_after' => $currentListenSongs,
            'listen_songs_delta' => max(0, $currentListenSongs - $listenSongs),
            'daily_target' => $target,
            'daily_confirmed' => $actualProgressBefore,
            'daily_actual_progress' => $actualProgressBefore,
            'daily_remaining' => $remaining,
            'daily_submitted_total' => $submittedTotal,
            'repeat_submitted' => 0,
            'repeat_submitted_total' => $repeatSubmittedTotal,
            'topups_used' => $topupsUsed,
            'rejections' => $runRejections,
            'reason' => $reason,
            'target_reached' => $completed,
            'attempts' => $attempts,
            'stalled_runs' => $stalledRuns,
            'internal_batches' => $internalBatches,
            'sealed' => $retryAfter === 0,
            'verification_only' => $submittedThisRun === 0,
            'next_verification_at' => $nextVerificationAt,
            'retry_after_seconds' => $retryAfter,
            'run_date' => $today,
            'deadline_at' => $this->dakaDeadlineAt,
            'skipped_duplicate' => false,
        ]);
    }

    public function evaluate()
    {
        $body = $this->partnerDailyTask();
        return (int)($body['code'] ?? 0) === 200
            ? $this->evaluate_Execute($body)
            : $this->musicTaskFailure($body, '合伙人任务获取失败', true);
    }

    protected function partnerDailyTask(): array
    {
        // ACAne0320/ncmp: daily.py GET + signer.py WEAPI (0517539, 2026-05-05).
        return $this->musicTaskBody($this->rawRequest(
            'GET',
            'https://interface.music.163.com/api/music/partner/daily/task/get',
            ['referer' => 'https://mp.music.163.com/']
        ));
    }

    protected function partnerTaskComplete(array $task): bool
    {
        // Counts take precedence over a stale/inconsistent completed flag.
        if (array_key_exists('count', $task) || array_key_exists('completedCount', $task)) {
            return isset($task['count'], $task['completedCount'])
                && is_scalar($task['count']) && is_scalar($task['completedCount'])
                && !is_bool($task['count']) && !is_bool($task['completedCount'])
                && ctype_digit((string)$task['count']) && ctype_digit((string)$task['completedCount'])
                && (int)$task['count'] > 0 && (int)$task['completedCount'] >= (int)$task['count'];
        }
        if (in_array($task['completed'] ?? null, [true, 1, '1', 'true'], true)) {
            return true;
        }
        if (!is_array($task['works'] ?? null) || $task['works'] === []) {
            return false;
        }
        foreach ($task['works'] as $work) {
            if (!is_array($work) || !in_array($work['completed'] ?? null, [true, 1, '1', 'true'], true)) {
                return false;
            }
        }
        return true;
    }

    protected function waitPartnerEvaluation(): void
    {
        // Match the upstream pacing; the next scheduled run re-reads completed works.
        sleep(random_int(15, 20));
    }

    public function evaluate_Execute($data)
    {
        if (!is_array($data) || (isset($data['code']) && (int)$data['code'] !== 200)) {
            return $this->musicTaskFailure(is_array($data) ? $data : [], '合伙人任务获取失败', true);
        }
        $task = $data['data'] ?? null;
        if (!is_array($task)) {
            return $this->makeResult(201, '今日暂无待评分作品');
        }
        if ($this->partnerTaskComplete($task)) {
            return $this->makeResult(200, '今日评分已完成', ['submitted' => 0]);
        }
        if (!is_array($task['works'] ?? null) || $task['works'] === []
            || !is_scalar($task['id'] ?? null) || is_bool($task['id'])
            || trim((string)$task['id']) === '' || (string)$task['id'] === '0') {
            return $this->makeResult(201, '今日暂无待评分作品');
        }

        $range = array_values(array_filter(explode(',', (string)($this->config['evaluate_star'] ?? '2,3')), 'strlen'));
        $min = isset($range[0]) ? max(1, min(5, (int)$range[0])) : 2;
        $max = isset($range[1]) ? max($min, min(5, (int)$range[1])) : $min;
        $done = 0;
        $failed = [];
        $seen = [];
        $retryable = false;
        foreach ($task['works'] as $work) {
            if (is_array($work) && in_array($work['completed'] ?? null, [true, 1, '1', 'true'], true)) {
                continue;
            }
            $workId = is_array($work) ? ($work['work']['id'] ?? null) : null;
            if (!is_scalar($workId) || is_bool($workId) || trim((string)$workId) === '' || (string)$workId === '0') {
                $failed[] = ['label' => '作品评分失败', 'code' => null, 'reason' => '作品ID缺失'];
                continue;
            }
            if (isset($seen[(string)$workId])) {
                continue;
            }
            $seen[(string)$workId] = true;
            $this->waitPartnerEvaluation();
            $star = $min === $max ? $min : random_int($min, $max);
            $body = $this->musicTaskBody($this->requestApi('/api/music/partner/work/evaluate', [
                'taskId' => $task['id'],
                'score' => (string)$star,
                'tags' => $star . '-A-1',
                'workId' => $workId,
                'customTags' => '%5B%5D',
                'comment' => '',
                'syncYunCircle' => 'false',
            ], 'weapi', ['domain' => 'https://interface.music.163.com']));
            if ((int)($body['code'] ?? 0) === 200) {
                $done++;
            } else {
                $failed[] = [
                    'label' => '作品评分失败',
                    'code' => (int)($body['code'] ?? 0),
                    'reason' => (string)($body['message'] ?? $body['msg'] ?? ''),
                ];
                $retryable = $retryable || $this->musicTaskRetryable($body);
                // Do not continue submitting after authentication or rate-limit errors.
                if (in_array((int)($body['code'] ?? 0), [301, 401, 403, 429, 509], true)
                    || str_contains((string)($body['message'] ?? $body['msg'] ?? ''), '频繁')) {
                    break;
                }
            }
        }

        $verified = $this->partnerDailyTask();
        $current = $verified['data'] ?? null;
        $sameTask = is_array($current)
            && (!isset($current['id']) || (is_scalar($current['id']) && (string)$current['id'] === (string)$task['id']));
        if ((int)($verified['code'] ?? 0) === 200 && $sameTask && $this->partnerTaskComplete($current)) {
            return $this->makeResult(200, '已提交 ' . $done . ' 个作品的评分', [
                'submitted' => $done,
                'completed' => true,
            ]);
        }
        if ((int)($verified['code'] ?? 0) !== 200) {
            $failed[] = [
                'label' => '评分进度核验失败',
                'code' => (int)($verified['code'] ?? 0),
                'reason' => (string)($verified['message'] ?? $verified['msg'] ?? ''),
            ];
            $retryable = $retryable || $this->musicTaskRetryable($verified);
        }
        $retry = $retryable || $failed === [];
        return $this->makeResult(201, '已提交 ' . $done . ' 个，剩余评分未确认' . ($retry ? '，将自动重试' : ''), [
                'submitted' => $done,
                'completed' => false,
                'failures' => $failed,
                'retry_after_seconds' => $retryable || !$failed ? 300 : 0,
            ]);
    }

    protected function musicTaskBody(array $response): array
    {
        $body = $this->decodeBody($response);
        $status = (int)($response['status'] ?? 200);
        if (($status < 200 || $status >= 300) && (int)($body['code'] ?? 200) === 200) {
            return ['code' => $status ?: -1, 'message' => 'HTTP请求失败'];
        }
        return $body;
    }

    protected function musicTaskRetryable(array $body): bool
    {
        $code = (int)($body['code'] ?? 0);
        return $code <= 0 || $code === 408 || $code === 429 || ($code >= 500 && $code < 600)
            || str_contains((string)($body['message'] ?? $body['msg'] ?? ''), '频繁');
    }

    protected function musicTaskFailure(array $body, string $label, bool $allowRetry = false): array
    {
        $code = (int)($body['code'] ?? 0);
        if (in_array($code, [301, 401], true)) {
            $this->cookiezt = true;
            return $this->makeResult(201, '登录已失效，请重新扫码登录');
        }
        $reason = (string)($body['message'] ?? $body['msg'] ?? '接口未返回有效结果');
        return $this->makeResult(201, $label . '失败', [
            'upstream_code' => $code,
            'upstream_reason' => $reason,
            'retry_after_seconds' => $allowRetry && $this->musicTaskRetryable($body) ? 300 : 0,
        ]);
    }

    public function get_evaluate_star()
    {
        return random_int(1, 10) <= 4 ? 2 : 3;
    }

    public function yunbei_task()
    {
        $messages = [];
        foreach ([
            $this->yunbei_sign(),
            $this->visit_mall(),
            $this->vipcenter_task_external(),
            $this->yunbei_rcmd_submit(),
        ] as $result) {
            if (is_array($result) && isset($result['message'])) {
                $messages[] = $result['message'];
            }
        }
        $this->yunbei_tasks();
        $this->livetask();
        $reward = $this->yunbei_finished_task();
        if (isset($reward['message'])) {
            $messages[] = $reward['message'];
        }
        return $this->makeResult(200, TaskMessage::join($messages));
    }

    public function yunbei_sign()
    {
        $status = $this->decodeBody($this->requestApi('/api/point/signed/get', [], 'weapi'));
        if (in_array((int)($status['code'] ?? 0), [301, 401], true)) {
            $this->cookiezt = true;
            return $this->makeResult(201, '登录已失效，请重新扫码登录');
        }
        if (!empty($status['data']['signed']) || !empty($status['data']['todaySignedIn'])) {
            return $this->makeResult(200, '云贝今日已签到');
        }
        $body = $this->decodeBody($this->requestApi('/api/pointmall/user/sign', [], 'weapi'));
        $code = (int)($body['code'] ?? 0);
        if ($code === 200 || $code === -2) {
            $point = $body['data']['point'] ?? ($body['point'] ?? 0);
            return $this->makeResult(200, $point ? '签到成功，云贝+' . $point : '签到成功');
        }
        return $this->makeResult(201, (string)($body['message'] ?? '云贝签到失败'));
    }

    public function yunbei_signin_progress($moduleId)
    {
        $body = $this->decodeBody($this->requestApi('/api/act/modules/signin/v2/progress', [
            'moduleId' => $moduleId ?: '1207signin-1207signin',
        ], 'weapi'));
        return ($body['code'] ?? 0) === 200 ? $body : $this->makeResult(201, '签到进度获取失败');
    }

    public function visit_mall()
    {
        $body = $this->decodeBody($this->requestApi('/api/yunbei/task/visit/mall', [], 'weapi'));
        return $this->makeResult(
            ($body['code'] ?? 0) === 200 ? 200 : 201,
            ($body['code'] ?? 0) === 200 ? '浏览商城已完成' : (string)($body['message'] ?? '浏览商城失败')
        );
    }

    public function vipcenter_task_external()
    {
        $body = $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/task/external', ['type' => 1], 'eapi'));
        $success = ($body['code'] ?? 0) === 200 && (($body['data']['code'] ?? 200) === 200);
        return $this->makeResult($success ? 200 : 201, $success ? '浏览会员中心已完成' : '浏览会员中心失败');
    }

    public function yunbei_rcmd_submit(
        $yunbeiNum = 10,
        $reason = '有些美好会迟到，但音乐能带你找到',
        $scene = '',
        $fromUserId = -1,
        $songid = ''
    ) {
        if ($songid === '') {
            $songid = $this->pickLocalSongId();
        }
        if ($songid === '') {
            return $this->makeResult(201, '暂无可推荐的歌曲');
        }
        $body = $this->decodeBody($this->requestApi('/api/yunbei/rcmd/song/submit', [
            'songId' => $songid,
            'reason' => $reason,
            'scene' => $scene,
            'yunbeiNum' => (int)$yunbeiNum,
            'fromUserId' => $fromUserId,
        ], 'weapi'));
        return $this->makeResult(
            ($body['code'] ?? 0) === 200 ? 200 : 201,
            ($body['code'] ?? 0) === 200 ? '云贝推歌已完成' : (string)($body['message'] ?? '云贝推歌失败')
        );
    }

    protected function pickLocalSongId()
    {
        $recommend = $this->recommand_songs();
        $songs = $recommend['data']['dailySongs'] ?? ($recommend['recommend'] ?? []);
        if (!empty($songs)) {
            $song = $songs[array_rand($songs)];
            return $song['id'] ?? '';
        }
        $songs = $this->get_new_songs();
        if (!empty($songs)) {
            $song = $songs[array_rand($songs)];
            return $song['id'] ?? ($song['song']['id'] ?? '');
        }
        return '';
    }

    public function yunbei_share()
    {
        $body = $this->decodeBody($this->requestApi('/api/point/dailyTask', ['type' => 3], 'eapi', ['os' => 'android']));
        return $this->makeResult(
            in_array((int)($body['code'] ?? 0), [200, -2], true) ? 200 : 201,
            in_array((int)($body['code'] ?? 0), [200, -2], true) ? '分享歌曲已完成' : '分享歌曲失败'
        );
    }

    public function yunbei_finished_task()
    {
        $body = $this->decodeBody($this->requestApi('/api/usertool/task/todo/query', [], 'weapi'));
        $count = 0;
        foreach ($body['data'] ?? [] as $task) {
            if (empty($task['completed']) || empty($task['userTaskId'])) {
                continue;
            }
            $claimed = $this->decodeBody($this->requestApi('/api/usertool/task/point/receive', [
                'userTaskId' => $task['userTaskId'],
                'depositCode' => $task['depositCode'] ?? '0',
            ], 'weapi'));
            if (($claimed['code'] ?? 0) === 200) {
                $count += (int)($task['taskPoint'] ?? 0);
            }
        }
        return $this->makeResult($count > 0 ? 200 : 201, $count > 0 ? '已领取' . $count . '云贝' : '暂无可领取的云贝奖励');
    }

    public function musician_task()
    {
        // The workbench, not the localized profile badge, decides eligibility.
        $missions = $this->musicianMissions();
        if ((int)($missions['code'] ?? 0) !== 200) {
            return $missions;
        }
        if ($this->musicianSongId() === '') {
            foreach ($this->musician_album_list() as $album) {
                if (!is_array($album) || empty($album['id'])) {
                    continue;
                }
                foreach ($this->album($album['id']) as $songId) {
                    if (is_scalar($songId) && ctype_digit((string)$songId) && (float)$songId > 0) {
                        $this->musician_song_id = $songId;
                        break 2;
                    }
                }
            }
        }

        $results = [];
        $items = [];
        $success = true;
        foreach ([
            'musician_sign' => '登录音乐人中心',
            'watch_teaching_video' => '观看课程',
            'share_resource' => '分享歌曲',
            'musician_publishComment' => '发布主创说',
            'musician_sendPrivateMsg' => '回复粉丝私信',
            'shareyourself' => '歌曲分享上报',
            'musician_finished_task' => '领取音乐人云豆',
        ] as $method => $label) {
            try {
                $result = $this->{$method}();
                $raw = is_array($result) && array_key_exists('body', $result);
                $body = $raw
                    ? $this->musicTaskBody($result)
                    : (is_array($result) ? $result : []);
                if (!$raw && isset($body['code'], $body['message'])) {
                    $results[$method] = $body;
                } else {
                    $results[$method] = (int)($body['code'] ?? 0) === 200
                        ? $this->makeResult(200, $label . '已完成')
                        : $this->musicTaskFailure($body, $label);
                }
            } catch (Throwable $exception) {
                $results[$method] = $this->makeResult(201, $label . '失败');
            }
            $ok = (int)$results[$method]['code'] === 200;
            $success = $success && $ok;
            $items[] = [
                'label' => $label,
                'status' => $ok ? TaskMessage::DONE : TaskMessage::FAILED,
            ];
        }

        return $this->makeResult($success ? 200 : 201, TaskMessage::compose($items), ['steps' => $results]);
    }

    protected function musicianSongId(): string
    {
        $configured = $this->config['musician_song_id'] ?? '';
        $songId = is_scalar($configured) ? trim((string)$configured) : '';
        if ($songId === '' || $songId === '0') {
            $songId = (string)($this->musician_song_id ?? '');
        }
        return ctype_digit($songId) && (float)$songId > 0 ? $songId : '';
    }

    public function musician_tasks(): array
    {
        return $this->musicTaskBody($this->requestApi('/api/nmusician/workbench/mission/cycle/list', [], 'weapi'));
    }

    public function musician_tasks_new(): array
    {
        return $this->musicTaskBody($this->requestApi('/api/nmusician/workbench/mission/stage/list', [], 'weapi'));
    }

    protected function musicianMissions(): array
    {
        $tasks = [];
        foreach (['musician_tasks' => '周期任务', 'musician_tasks_new' => '阶段任务'] as $method => $label) {
            $body = $this->{$method}();
            if ((int)($body['code'] ?? 0) !== 200) {
                return $this->musicTaskFailure($body, '音乐人任务列表获取');
            }
            if (!is_array($body['data']['list'] ?? null)) {
                return $this->makeResult(201, '音乐人任务列表获取失败');
            }
            foreach ($body['data']['list'] as $mission) {
                if (!is_array($mission)) {
                    return $this->makeResult(201, '音乐人任务列表获取失败');
                }
                if ($method === 'musician_tasks') {
                    if (!isset($mission['status']) || !is_scalar($mission['status']) || !ctype_digit((string)$mission['status'])) {
                        return $this->makeResult(201, '音乐人任务列表获取失败');
                    }
                    $tasks[] = $mission;
                    continue;
                }
                if (!is_array($mission['userStageTargetList'] ?? null)) {
                    return $this->makeResult(201, '音乐人任务列表获取失败');
                }
                foreach ($mission['userStageTargetList'] as $target) {
                    if (!is_array($target) || !isset($target['status']) || !is_scalar($target['status'])
                        || !ctype_digit((string)$target['status'])) {
                        return $this->makeResult(201, '音乐人任务列表获取失败');
                    }
                    $tasks[] = array_replace($mission, $target, ['userMissionId' => $target['userMissionId'] ?? null]);
                }
            }
        }
        return $this->makeResult(200, '音乐人任务列表获取成功', ['tasks' => $tasks]);
    }

    public function musician_album_list(): array
    {
        $body = $this->musicTaskBody($this->requestApi('/api/nmusician/production/common/artist/album/item/list/get', [], 'weapi'));
        return (int)($body['code'] ?? 0) === 200 && is_array($body['data']['list'] ?? null)
            ? $body['data']['list'] : [];
    }

    public function album($id): array
    {
        $body = $this->musicTaskBody($this->requestApi('/api/v1/album/' . (string)$id, [], 'weapi'));
        if ((int)($body['code'] ?? 0) !== 200 || !is_array($body['songs'] ?? null)) {
            return [];
        }
        $ids = [];
        foreach ($body['songs'] ?? [] as $song) {
            if (isset($song['id'])) {
                $ids[] = $song['id'];
            }
        }
        return $ids;
    }

    public function musician_sign()
    {
        return $this->requestApi('/api/creator/user/access', [], 'weapi');
    }

    public function artist_homepage($artistId)
    {
        if (!$artistId) {
            return null;
        }
        $body = $this->decodeBody($this->requestApi('/api/personal/home/page/artist', ['artistId' => $artistId], 'weapi'));
        foreach ($body['data']['blocks'] ?? [] as $block) {
            foreach ($block['creatives'] ?? [] as $creative) {
                foreach ($creative['resources'] ?? [] as $resource) {
                    if (($resource['resourceType'] ?? '') === 'CIRCLE' && !empty($resource['resourceId'])) {
                        return $this->circle_get($resource['resourceId']);
                    }
                }
            }
        }
        return null;
    }

    public function circle_get($circleId)
    {
        return $this->requestApi('/api/circle/get', ['circleId' => $circleId], 'weapi');
    }

    public function watch_teaching_video()
    {
        $last = [];
        for ($i = 0; $i < 2; $i++) {
            $last = $this->requestApi('/api/nmusician/workbench/creator/watch/college/lesson', [], 'weapi');
            if ((int)($this->musicTaskBody($last)['code'] ?? 0) !== 200) {
                return $last;
            }
        }
        return $last;
    }

    public function share_resource()
    {
        $songId = $this->musicianSongId();
        if (!$songId) {
            return $this->makeResult(201, '暂无可分享的歌曲');
        }
        $message = '我真想拉起你的手，逃向初晴的天空和田野不畏缩也不回顾。';
        $body = $this->musicTaskBody($this->requestApi('/api/share/friends/resource', [
            'type' => 'song',
            'msg' => $message,
            'id' => $songId,
        ], 'xeapi', ['os' => 'android', 'check_token' => 'v3']));
        if ((int)($body['code'] ?? 0) !== 200) {
            return $this->musicTaskFailure($body, '分享歌曲');
        }
        $failed = [];
        $threadId = $body['event']['threadId'] ?? null;
        $eventId = $body['id'] ?? ($body['event']['id'] ?? null);
        if ($threadId) {
            $comment = $this->musicTaskBody($this->comments_add(null, $message, 6, $threadId));
            if ((int)($comment['code'] ?? 0) === 200 && !empty($comment['comment']['commentId'])) {
                $deleted = $this->musicTaskBody($this->comments_delete(null, $comment['comment']['commentId'], 6, $threadId));
                if ((int)($deleted['code'] ?? 0) !== 200) {
                    $failed[] = '动态评论清理失败';
                }
            } else {
                $failed[] = '动态评论失败';
            }
        }
        if ($eventId) {
            if ((int)($this->event_delete($eventId)['code'] ?? 0) !== 200) {
                $failed[] = '分享动态清理失败';
            }
        }
        if ($failed) {
            return $this->makeResult(201, '分享歌曲失败', ['failures' => $failed]);
        }
        return $this->makeResult(200, '分享歌曲已完成');
    }

    protected function threadId($songId, $type, $threadId = null)
    {
        return (int)$type === 6 ? $threadId : (($this->resourceTypeMap[$type] ?? '') . $songId);
    }

    public function comments_add($song_id, $content, $type, $threadId = null)
    {
        return $this->requestApi('/api/resource/comments/add', [
            'threadId' => $this->threadId($song_id, $type, $threadId),
            'content' => $content,
            'resourceType' => '0',
            'expressionPicId' => '-1',
            'bubbleId' => '-1',
        ], 'xeapi', ['os' => 'android', 'check_token' => 'v3']);
    }

    public function comments_delete($song_id, $commentId, $type, $threadId = null)
    {
        return $this->requestApi('/api/resource/comments/delete', [
            'threadId' => $this->threadId($song_id, $type, $threadId),
            'commentId' => $commentId,
        ], 'xeapi', ['os' => 'android']);
    }

    public function comments_reply($song_id, $commentId, $content, $type, $threadId = null)
    {
        return $this->requestApi('/api/v1/resource/comments/reply', [
            'threadId' => $this->threadId($song_id, $type, $threadId),
            'commentId' => $commentId,
            'content' => $content,
            'resourceType' => '0',
        ], 'xeapi', ['os' => 'android', 'check_token' => 'v3']);
    }

    public function event_delete($id)
    {
        $body = $this->musicTaskBody($this->requestApi('/api/event/delete', ['id' => $id], 'weapi'));
        return $this->makeResult((int)($body['code'] ?? 0) === 200 ? 200 : 201, (int)($body['code'] ?? 0) === 200 ? '删除动态成功' : '删除动态失败');
    }

    public function _event_delete($id): array
    {
        return $this->event_delete($id);
    }

    public function musician_publishComment($content = '好听')
    {
        $songId = $this->musicianSongId();
        if (!$songId) {
            return $this->makeResult(201, '暂无可评论的歌曲');
        }
        $content = date('Y年m月d日') . '，希望你可以开心';
        $commentIds = [];
        $failed = [];
        for ($i = 0; $i < 2; $i++) {
            $body = $this->musicTaskBody($this->comments_add($songId, $content, 0));
            if ((int)($body['code'] ?? 0) === 200 && !empty($body['comment']['commentId'])) {
                $commentIds[] = $body['comment']['commentId'];
            } else {
                $failed[] = $this->musicTaskFailure($body, '主创说发布失败')['message'];
            }
        }
        foreach ($commentIds as $commentId) {
            $deleted = $this->musicTaskBody($this->comments_delete($songId, $commentId, 0));
            if ((int)($deleted['code'] ?? 0) !== 200) {
                $failed[] = $this->musicTaskFailure($deleted, '主创说清理失败')['message'];
            }
        }
        return $this->makeResult($failed ? 201 : 200,
            $failed ? '发布主创说失败' : '发布主创说已完成',
            $failed ? ['failures' => array_values(array_unique($failed))] : null
        );
    }

    public function musician_sendPrivateMsg($type = 'text'): array
    {
        $configured = $this->config['musician_follows_id'] ?? '';
        $userId = is_scalar($configured) ? trim((string)$configured) : '';
        if (!ctype_digit($userId) || (float)$userId <= 0) {
            return $this->makeResult(201, '暂未配置私信对象');
        }
        $message = $this->config['musician_follows_msg'] ?? '';
        if ($message === '') {
            $message = date('Y年m月d日') . '，希望你可以开心';
        }
        $body = $this->musicTaskBody($this->requestApi('/api/msg/private/send', [
            'type' => $type,
            'msg' => $message,
            'userIds' => '[' . $userId . ']',
        ], 'eapi', ['os' => 'pc']));
        return (int)($body['code'] ?? 0) === 200
            ? $this->makeResult(200, '回复粉丝私信已完成')
            : $this->musicTaskFailure($body, '回复粉丝私信');
    }

    public function shareyourself()
    {
        $songId = $this->musicianSongId();
        if (!$songId) {
            return $this->makeResult(201, '暂无可上报分享的歌曲');
        }
        return $this->requestApi('/api/music/songshare/share/property', ['songId' => $songId], 'eapi', ['os' => 'pc']);
    }

    public function publishMlog()
    {
        $songId = $this->pickLocalSongId();
        if (!$songId) {
            return $this->makeResult(201, '歌曲信息获取失败');
        }
        $detail = $this->decodeBody($this->get_songs_detail($songId));
        $song = $detail['songs'][0] ?? [];
        $picture = $song['al']['picUrl'] ?? '';
        if ($picture === '') {
            return $this->makeResult(201, '专辑图片获取失败');
        }
        $image = $this->rawRequest('GET', $picture . '?param=500y500')['body'];
        if (!function_exists('putRuntimeCache')) {
            return $this->makeResult(201, '运行时缓存函数不可用');
        }
        $path = putRuntimeCache('netease', 'album_' . $this->userId . '.jpg', $image);
        $token = $this->mlog_nos_token($path);
        if (empty($token['token']) || empty($token['objectKey'])) {
            return $this->makeResult(201, '图片上传凭证获取失败');
        }
        $this->upload_file($path, $token);
        $artists = $song['ar'] ?? [];
        $artist = $artists[0]['name'] ?? '未知';
        $result = $this->mlog_pub($token, 500, 500, $songId, $song['name'] ?? '', '分享歌曲：' . ($song['name'] ?? '') . ' - ' . $artist);
        if (($result['code'] ?? 0) === 200 && !empty($result['data']['event']['id'])) {
            $this->event_delete($result['data']['event']['id']);
        }
        if (is_file($path)) {
            @unlink($path);
        }
        return $result;
    }

    public function mlog_nos_token($filepath)
    {
        $body = $this->decodeBody($this->requestApi('/api/nos/token/whalealloc', [
            'bizKey' => substr(md5((string)random_int(1, PHP_INT_MAX)), 0, 8),
            'filename' => basename($filepath),
            'bucket' => 'yyimgs',
            'md5' => md5_file($filepath),
            'type' => 'image',
            'fileSize' => filesize($filepath),
        ], 'weapi'));
        return $body['data'] ?? [];
    }

    public function upload_file($filepath, $token)
    {
        $objectKey = str_replace('/', '%2F', (string)($token['objectKey'] ?? ''));
        $url = $token['uploadUrl'] ?? ('https://nosup-hz1.127.net/' . ($token['bucket'] ?? 'yyimgs') . '/' . $objectKey . '?offset=0&complete=true&version=1.0');
        return $this->rawRequest('POST', $url, [
            'headers' => [
                'x-nos-token' => $token['token'] ?? '',
                'Content-Type' => 'image/jpeg',
            ],
            'body' => fopen($filepath, 'rb'),
            'cookie' => '',
        ]);
    }

    public function mlog_pub($token, $height, $width, $songid, $songname, $text)
    {
        $content = [
            'image' => [[
                'height' => $height,
                'width' => $width,
                'more' => false,
                'nosKey' => ($token['bucket'] ?? 'yyimgs') . '/' . ($token['objectKey'] ?? ''),
                'picKey' => $token['resourceId'] ?? '',
            ]],
            'needAudio' => false,
            'song' => ['endTime' => 0, 'name' => $songname, 'songId' => $songid, 'startTime' => 30000],
            'text' => $text,
        ];
        return $this->decodeBody($this->requestApi('/api/mlog/publish/v1', [
            'type' => 1,
            'mlog' => $this->jsonEncode(['content' => $content, 'from' => 0, 'type' => 1]),
        ], 'eapi', ['os' => 'pc']));
    }

    public function musician_finished_task()
    {
        $missions = $this->musicianMissions();
        if ((int)($missions['code'] ?? 0) !== 200) {
            return $missions;
        }
        $tasks = array_values(array_filter($missions['data']['tasks'], static function (array $task): bool {
            return (int)($task['status'] ?? 0) === 20;
        }));
        return $this->musician_cloudbean_obtain($tasks);
    }

    public function musician_cloudbean_obtain($task)
    {
        if (!is_array($task)) {
            return $this->makeResult(201, '音乐人云豆奖励领取失败');
        }
        $count = 0;
        $failed = [];
        $seen = [];
        foreach ($task as $item) {
            if (!is_array($item) || !is_scalar($item['userMissionId'] ?? null)
                || is_bool($item['userMissionId']) || trim((string)$item['userMissionId']) === ''
                || (string)$item['userMissionId'] === '0' || !is_scalar($item['period'] ?? null)
                || is_bool($item['period']) || !ctype_digit((string)$item['period'])) {
                $failed[] = '奖励任务缺少userMissionId或period';
                continue;
            }
            $key = (string)$item['userMissionId'] . ':' . (string)$item['period'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $body = $this->musicTaskBody($this->requestApi('/api/nmusician/workbench/mission/reward/obtain/new', [
                'userMissionId' => $item['userMissionId'],
                'period' => $item['period'],
            ], 'weapi'));
            if ((int)($body['code'] ?? 0) === 200) {
                $count++;
            } else {
                $failed[] = $this->musicTaskFailure($body, '云豆领取失败')['message'];
            }
        }
        return $this->makeResult($failed ? 201 : 200,
            $failed
                ? '云豆领取 ' . $count . ' 项成功，其余领取失败'
                : ($count ? '云豆奖励已领取（' . $count . ' 项）' : '暂无可领取的云豆奖励'),
            ['claimed' => $count, 'failures' => $failed]
        );
    }

    /**
     * Complete the currently automatable VIP growth actions.
     *
     * Black Vinyl LeQian is part of this workflow. Actions that change the
     * user's library, such as liking VIP songs, are intentionally excluded.
     */
    public function vip_growth_task()
    {
        $before = $this->vip_growthpoint();
        $userLevel = $before['data']['userLevel'] ?? null;
        if ((int)($before['code'] ?? 0) !== 200 || !is_array($userLevel)) {
            return $this->makeResult(201, (string)($before['message'] ?? '未检测到有效的黑胶会员'));
        }
        if (array_key_exists('userId', $userLevel) && (int)$userLevel['userId'] === 0) {
            // A dead session still gets this endpoint's anonymous level template
            // (userId 0, vipType -1), so a zero userId means the cookie expired.
            $this->cookiezt = true;
            return $this->makeResult(201, '登录已失效，请重新扫码登录');
        }
        $active = !array_key_exists('normal', $userLevel) || !empty($userLevel['normal']);
        $expireTime = (int)($userLevel['expireTime'] ?? 0);
        if (!$active || ($expireTime > 0 && $expireTime < (int)round(microtime(true) * 1000))) {
            return $this->makeResult(201, '黑胶会员已过期，任务已跳过');
        }

        $messages = [];
        $success = true;
        $rewardErrors = [];
        $rewardFailure = function (string $label, array $response) use (&$messages, &$success, &$rewardErrors): void {
            $success = false;
            if (in_array((int)($response['code'] ?? 0), [301, 401], true)) {
                $this->cookiezt = true;
            }
            $messages[] = TaskMessage::compose([['label' => $label, 'status' => TaskMessage::FAILED]]);
            $rewardErrors[] = ['stage' => $label, 'code' => (int)($response['code'] ?? 0),
                'reason' => (string)($response['message'] ?? $response['msg'] ?? '接口未返回有效结果')];
        };
        $beforePoint = (int)($userLevel['growthPoint'] ?? 0);

        $sign = $this->vip_sign();
        $messages[] = (string)($sign['message'] ?? '黑胶乐签执行失败');
        if (empty($sign['signed'])) {
            $success = false;
        }

        $timeMachine = $this->vip_timemachine();
        if ((int)($timeMachine['code'] ?? 0) === 200) {
            $messages[] = '黑胶时光机已完成';
        } else {
            $messages[] = '黑胶时光机浏览失败';
            $success = false;
        }

        $listen = $this->listen_vip_songs();
        $messages[] = (string)($listen['message'] ?? 'VIP歌曲听歌上报失败');
        if ((int)($listen['code'] ?? 0) !== 200) {
            $success = false;
        }

        $legacyTasks = $this->get_vip_tasks();
        $legacyValid = (int)($legacyTasks['code'] ?? 0) === 200 && is_array($legacyTasks['data']['taskList'] ?? null);
        if (!$legacyValid) {
            $rewardFailure('成长值任务读取', $legacyTasks);
        }
        $unclaimedIds = $legacyValid ? $this->vipUnclaimedTaskIds($legacyTasks) : [];
        if ($unclaimedIds) {
            $claim = $this->vip_growthpoint_get($unclaimedIds);
            if ((int)($claim['code'] ?? 0) === 200) {
                $messages[] = '已领取成长值';
            } else {
                $messages[] = (string)($claim['message'] ?? '成长值领取失败');
                $success = false;
            }
        }

        $newTasks = $this->vip_tasks_v1();
        $newValid = (int)($newTasks['code'] ?? 0) === 200 && is_array($newTasks['data'] ?? null);
        $unclaimedWorth = $newValid ? $this->vipUnclaimedWorth($newTasks) : 0;
        $remainingWorth = $unclaimedWorth;
        $claimedWorth = 0;
        if (!$newValid) {
            $rewardFailure('待领取成长值读取', $newTasks);
        } elseif ($unclaimedWorth > 0) {
            $claimAll = $this->vip_growthpoint_getall();
            if ((int)($claimAll['code'] ?? 0) !== 200) {
                $rewardFailure('成长值领取', $claimAll);
            } else {
                $verification = $this->vip_tasks_v1();
                if ((int)($verification['code'] ?? 0) !== 200 || !is_array($verification['data'] ?? null)) {
                    $rewardFailure('成长值到账核验', $verification);
                } else {
                    $remainingWorth = $this->vipUnclaimedWorth($verification);
                    $claimedWorth = max(0, $unclaimedWorth - $remainingWorth);
                    if ($remainingWorth === 0) {
                        $messages[] = '已领取' . $claimedWorth . '成长值';
                    } else {
                        $success = false;
                        $messages[] = TaskMessage::join([
                            '已提交领取，剩余' . $remainingWorth . '成长值待入账',
                            TaskMessage::compose([['label' => '成长值到账核验', 'status' => TaskMessage::FAILED]]),
                        ]);
                    }
                }
            }
        } else {
            $messages[] = TaskMessage::compose([['label' => '待领取成长值奖励', 'status' => TaskMessage::NONE]]);
        }

        $after = $this->vip_growthpoint();
        if ((int)($after['code'] ?? 0) !== 200 || !is_array($after['data']['userLevel'] ?? null)) {
            $rewardFailure('当前成长值读取', $after);
        }
        $afterPoint = (int)($after['data']['userLevel']['growthPoint'] ?? $beforePoint);
        $delta = max(0, $afterPoint - $beforePoint);
        $messages[] = $delta > 0 ? '成长值+' . $delta . '（当前' . $afterPoint . '）' : '当前成长值' . $afterPoint;

        return $this->makeResult($success ? 200 : 201, TaskMessage::join($messages), [
            'upstream_errors' => $rewardErrors,
            'signed' => !empty($sign['signed']),
            'listened' => (int)($listen['data']['reported'] ?? 0),
            'unclaimed_worth_before' => $unclaimedWorth,
            'claimed_worth' => $claimedWorth,
            'unclaimed_worth_after' => $remainingWorth,
            'growth_before' => $beforePoint,
            'growth_after' => $afterPoint,
            'growth_delta' => $delta,
        ]);
    }

    public function vip_growthpoint()
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/growhpoint/basic', [], 'weapi'));
    }

    public function vip_growthpoint_details($limit = 20, $offset = 0)
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/growth/details', [
            'limit' => max(1, (int)$limit),
            'offset' => max(0, (int)$offset),
        ], 'weapi'));
    }

    public function get_vip_tasks()
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/task/list', [], 'weapi'));
    }

    public function vip_tasks_v1($userId = null)
    {
        return $this->decodeBody($this->requestApi('/api/middle/vip/mission/user/progress/list', [
            'taskType' => 'app_vip_task_center',
            'userId' => (string)($userId ?? $this->userId),
        ], 'xeapi'));
    }

    public function vip_growthpoint_get($taskIds)
    {
        if (is_array($taskIds)) {
            $taskIds = implode(',', array_values(array_filter(array_map('strval', $taskIds), 'strlen')));
        }
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/task/reward/get', [
            'taskIds' => (string)$taskIds,
        ], 'weapi'));
    }

    public function vip_growthpoint_getall()
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/task/reward/getall', [], 'xeapi'));
    }

    public function vip_sign()
    {
        $taskSign = $this->decodeBody($this->requestApi('/api/vip-center-bff/task/sign', [], 'weapi'));
        $checkinDetail = $this->vip_sign_detail();
        $signed = (int)($taskSign['code'] ?? 0) === 200
            && (int)($checkinDetail['code'] ?? 0) === 200;

        return [
            'code' => 200,
            'taskSign' => $taskSign,
            'checkinDetail' => $checkinDetail,
            'signed' => $signed,
            'message' => $signed ? '乐签已打卡' : '乐签打卡失败',
        ];
    }

    public function vip_sign_detail($timestamp = null)
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/level/user/checkin/history/detail', [
            'signDayTime' => $timestamp === null ? (int)round(microtime(true) * 1000) : (int)$timestamp,
            'type' => 1,
        ], 'eapi'));
    }

    public function vip_sign_history($type = 0)
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/minidesk/music/sign/pc', [
            'type' => (string)$type,
        ], 'eapi'));
    }

    public function vip_sign_info()
    {
        return $this->decodeBody($this->requestApi('/api/vipnewcenter/app/user/sign/info', [], 'weapi'));
    }

    public function vip_timemachine($startTime = null, $endTime = null, $limit = 60)
    {
        $data = [];
        if ($startTime !== null && $endTime !== null) {
            $data = [
                'startTime' => $startTime,
                'endTime' => $endTime,
                'type' => 1,
                'limit' => max(1, (int)$limit),
            ];
        }
        return $this->decodeBody($this->requestApi('/api/vipmusic/newrecord/weekflow', $data, 'weapi'));
    }

    public function listen_vip_songs()
    {
        $result = [];
        $reported = 0;
        foreach ([205342, 174944, 416700305] as $songId) {
            $detail = $this->decodeBody($this->get_songs_detail($songId));
            $duration = (int)ceil(($detail['songs'][0]['dt'] ?? 240000) / 1000);
            $result[$songId] = $this->scrobbleSong($songId, 0, $duration);
            if ($result[$songId]) {
                $reported++;
            }
        }
        return $this->makeResult(
            $reported === 3 ? 200 : 201,
            $reported === 3 ? 'VIP 听歌 3/3' : 'VIP 听歌 ' . $reported . '/3',
            ['reported' => $reported, 'songs' => $result]
        );
    }

    protected function vipUnclaimedTaskIds(array $tasks): array
    {
        $ids = [];
        foreach ($tasks['data']['taskList'] ?? [] as $group) {
            foreach ($group['taskItems'] ?? [] as $task) {
                $value = $task['unGetIds'] ?? null;
                $values = is_array($value) ? $value : preg_split('/\s*,\s*/', (string)$value, -1, PREG_SPLIT_NO_EMPTY);
                foreach ($values ?: [] as $id) {
                    if ((string)$id !== '') {
                        $ids[] = (string)$id;
                    }
                }
            }
        }
        return array_values(array_unique($ids));
    }

    protected function vipUnclaimedWorth(array $tasks): int
    {
        $worth = 0;
        foreach ($tasks['data'] ?? [] as $task) {
            $worth += max(0, (int)($task['historyUnObtainRewardWorth'] ?? 0));
            foreach ($task['children'] ?? [] as $child) {
                $worth += max(0, (int)($child['historyUnObtainRewardWorth'] ?? 0));
            }
        }
        return $worth;
    }

    public function yunbei_tasks()
    {
        $all = $this->decodeBody($this->requestApi('/api/usertool/task/list/all', [], 'weapi'));
        $legacy = [];
        foreach ([648, 647, 601, 624, 626, 614] as $taskCode) {
            $legacy[$taskCode] = $this->decodeBody($this->requestApi('/api/task/podcast/complete/report', [
                'taskCode' => $taskCode,
                'verifyId' => 1,
            ], 'eapi', ['domain' => 'https://interface3.music.163.com', 'os' => 'pc']));
        }
        return ['code' => 200, 'data' => $all['data'] ?? [], 'legacy' => $legacy];
    }

    public function livetask()
    {
        return $this->requestApi('/api/livestream/yunbeitask/finish', [], 'eapi', [
            'domain' => 'https://api.iplay.163.com',
            'os' => 'android',
        ]);
    }

    public function rlogin()
    {
        return null;
    }
}
