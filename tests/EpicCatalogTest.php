<?php

declare(strict_types=1);

$fixtureRuntimePath = sys_get_temp_dir() . '/loopdeck-epic-' . bin2hex(random_bytes(6)) . '/';
mkdir($fixtureRuntimePath, 0755, true);
require __DIR__ . '/FunctionalDatabaseBootstrap.php';

use epic\Epic;
use think\facade\Cache;

$app->config->set([
    'default' => 'file',
    'stores' => [
        'file' => [
            'type' => 'File',
            'path' => $fixtureRuntimePath . 'cache',
            'expire' => 0,
            'prefix' => '',
            'tag_prefix' => 'tag:',
            'serialize' => [],
        ],
    ],
], 'cache');

$root = dirname(__DIR__);
$epic = new class extends Epic {
    public int $requests = 0;
    public array $payload = [];

    public function curl(string $method, string $url, array $params = [], string $cookie = '', array $headers = [], bool $json = true)
    {
        $this->requests++;
        return $this->payload;
    }
};
$cacheKey = 'epic_weekly_free_games_v3';
$legacyKey = 'epic_weekly_free_games_v2';
$lockKey = 'epic_weekly_free_games_refreshing';
$retryKey = 'epic_weekly_free_games_retry';
foreach ([$cacheKey, $legacyKey, $lockKey, $retryKey] as $key) {
    Cache::delete($key);
}

$now = time();
$games = [[
    'title' => '测试周免游戏',
    'description' => '测试描述',
    'image' => 'https://cdn.example/game.jpg',
    'available' => true,
    'leftDay' => 3,
    'start_at' => $now - 3600,
    'end_at' => $now + 86400,
    'originalPrice' => '¥99.00',
    'productUrl' => 'https://store.epicgames.com/zh-CN/p/fixture',
]];

Cache::set($cacheKey, ['games' => $games, 'fetched_at' => $now - 7200], 600);
$stale = $epic->cachedPayload();
functionalCheck($stale !== null && $stale['games'] === $games, 'A stale snapshot was not available without contacting Epic');
functionalCheck(!$epic->isFresh($stale), 'A two-hour-old snapshot was treated as fresh');

Cache::set($retryKey, $now + 60, 60);
$cooldown = $epic->refreshCatalog();
functionalCheck($cooldown['stale'] && $cooldown['games'] === $games && $cooldown['error'] !== '',
    'A failed refresh did not keep the previous snapshot');
functionalCheck($epic->requests === 0, 'The retry cooldown still queried the Epic store');
Cache::delete($retryKey);

Cache::set($lockKey, 1, 30);
$locked = $epic->refreshCatalog();
functionalCheck($locked['refreshing'] && $locked['games'] === $games && $locked['stale'],
    'A concurrent refresh lock did not fall back to the local snapshot');
functionalCheck($epic->requests === 0, 'A concurrent refresh sent a second upstream request');
Cache::delete($lockKey);

Cache::set($cacheKey, ['games' => $games, 'fetched_at' => $now], 600);
$fresh = $epic->refreshCatalog();
functionalCheck($fresh['refreshed'] && !$fresh['stale'] && $fresh['games'] === $games,
    'A fresh snapshot was not reused');
functionalCheck($epic->requests === 0, 'A fresh snapshot still contacted the Epic store');
functionalCheck($epic->getWeeklyFreeGames() === $games,
    'Scheduled reminders could not reuse a fresh snapshot');
// A successful HTTP status can still contain a GraphQL error or an invalid
// envelope. Only a valid empty collection can replace the last good list.
$epic->payload = ['errors' => [['message' => 'temporary failure']]];
$bad = $epic->refreshCatalog(true);
functionalCheck($epic->requests === 1 && $bad['error'] !== '' && $epic->cachedPayload()['games'] === $games,
    'An error envelope erased the previous catalog');
$epic->payload = ['data' => ['Catalog' => ['searchStore' => ['elements' => []]]]];
$emptyRefresh = $epic->refreshCatalog(true);
functionalCheck($epic->requests === 2 && $emptyRefresh['refreshed'] && $epic->cachedPayload()['games'] === [],
    'A legitimate empty catalog did not replace the old games');

$empty = ['games' => [], 'fetched_at' => $now - 300];
functionalCheck($epic->isFresh($empty), 'An empty catalog should stay fresh for its shorter window');
$empty['fetched_at'] = $now - 700;
functionalCheck(!$epic->isFresh($empty), 'An empty catalog stayed fresh for the full hourly window');

Cache::delete($cacheKey);
Cache::set($legacyKey, $games, 60);
$legacy = $epic->cachedPayload();
functionalCheck($legacy !== null && $legacy['fetched_at'] === 0 && $legacy['games'] === $games,
    'The legacy catalog cache was not shown as a stale snapshot');
functionalCheck(!$epic->isFresh($legacy), 'The legacy catalog cache was treated as fresh');
Cache::delete($legacyKey);

$console = (string)file_get_contents($root . '/app/index/controller/Console.php');
$methodStart = strpos($console, 'public function epic(');
$methodEnd = strpos($console, 'public function qrcode(', (int)$methodStart);
functionalCheck($methodStart !== false && $methodEnd !== false, 'Unable to inspect the Epic console action');
$method = substr($console, (int)$methodStart, (int)$methodEnd - (int)$methodStart);
functionalCheck(str_contains($method, 'cachedPayload()'), 'The Epic page no longer reads the local snapshot');
functionalCheck(!str_contains($method, 'getWeeklyFreeGames()'),
    'The Epic page still blocks navigation on the upstream catalog request');

$route = (string)file_get_contents($root . '/app/index/route/app.php');
functionalCheck(str_contains($route, "'epic/act/[:act]', 'console/epic'"),
    'The Epic page route was not registered explicitly');

// Exercise the real async endpoint against a fresh local snapshot. It must
// render the shared card fragment and never touch the upstream store.
$viewConfig = require $root . '/config/view.php';
$app->config->set(array_replace($viewConfig, [
    'view_path' => $root . '/app/index/view/',
    'cache_path' => $fixtureRuntimePath . 'view-cache' . DIRECTORY_SEPARATOR,
]), 'view');
fixtureRequest([], []);
Cache::set($cacheKey, ['games' => $games, 'fetched_at' => time()], 600);
$response = (new \app\index\controller\Ajax())->epic('weeklygames');
$payload = json_decode((string)$response->getContent(), true);
functionalCheck(is_array($payload) && (int)($payload['code'] ?? 0) === 1,
    'The Epic async endpoint rejected a fresh local snapshot');
functionalCheck((int)($payload['data']['count'] ?? 0) === 1
    && str_contains((string)($payload['data']['html'] ?? ''), 'epic-card')
    && str_contains((string)($payload['data']['html'] ?? ''), '测试周免游戏'),
    'The Epic async endpoint did not render the shared card fragment');

echo "Epic catalog snapshot, async refresh and failure fallback tests passed\n";
