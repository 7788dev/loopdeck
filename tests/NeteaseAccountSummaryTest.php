<?php

declare(strict_types=1);

$fixtureRuntimePath = sys_get_temp_dir() . '/loopdeck-netease-summary-' . bin2hex(random_bytes(6)) . '/';
require __DIR__ . '/FunctionalDatabaseBootstrap.php';

use app\index\controller\Console;
use app\index\controller\Netease as NeteasePage;
use app\index\model\Accounts;
use app\service\NeteaseAccountSummary;
use netease\Netease;
use think\facade\Db;
use think\facade\Session;

$app->instance('cache', new think\cache\driver\File($app, ['path' => $fixtureRuntimePath . 'cache/']));
$view = require dirname(__DIR__) . '/config/view.php';
$app->config->set(array_replace($view, [
    'view_path' => dirname(__DIR__) . '/app/index/view/',
    'cache_path' => $fixtureRuntimePath . 'view/',
]), 'view');
fixtureTable('accounts', 'id INTEGER PRIMARY KEY, uid INTEGER, type TEXT, user_id TEXT, state INTEGER, timing TEXT, data TEXT');
fixtureTable('jobs', 'id INTEGER PRIMARY KEY, uid INTEGER, type TEXT, user_id TEXT, do TEXT, state INTEGER,
    nextExecute INTEGER, lastExecute TEXT, data TEXT');
fixtureTable('tasks', 'id INTEGER PRIMARY KEY, type TEXT, execute_name TEXT, state INTEGER, vip INTEGER, name TEXT,
    describe TEXT, icon TEXT, execute_url TEXT, execute_rate TEXT, more INTEGER, time TEXT, "order" INTEGER');
Db::name('accounts')->insert(['id' => 1, 'uid' => 1, 'type' => 'netease', 'user_id' => '42', 'state' => 1,
    'data' => serialize(['csrf' => 'fixture', 'musicu' => 'session-one'])]);
$client = new class extends Netease {
    public int $reads = 0;
    public bool $detailAvailable = true;
    public bool $levelAvailable = false;
    public function __construct() {}
    public function detail($uid)
    {
        $this->reads++;
        if (!$this->detailAvailable) {
            throw new RuntimeException('detail unavailable');
        }
        return ['body' => '{"code":200,"listenSongs":82011,"profile":{"signature":"fixture signature"}}'];
    }
    public function level()
    {
        $this->reads++;
        return ['body' => $this->levelAvailable
            ? '{"code":200,"data":{"level":9,"nowLoginCount":0,"nextLoginCount":3,"nextPlayCount":42}}'
            : '{"code":503}'];
    }
};

try {
    $account = Accounts::findByUserId('netease', '42');
    $cold = (new Console())->netease('info', '42')->getVars();
    functionalCheck($cold['profile_pending'] && $cold['details'] === [],
        'The cold account page tried to resolve the upstream profile during rendering');
    $first = NeteaseAccountSummary::load($account, $client);
    functionalCheck($first['listenSongs'] === 82011 && $first['level_now'] === null,
        'A level failure suppressed the lifetime counter or invented a level');
    $warm = (new Console())->netease('info', '42')->getVars();
    functionalCheck(!$warm['profile_pending'] && $warm['details'] === $first
        && NeteaseAccountSummary::load($account, $client) === $first && $client->reads === 2,
        'Revisiting the account fetched its profile again');
    fixtureRequest(['user_id' => '42']);
    $endpoint = new NeteasePage();
    $result = $endpoint->handle('profile')->getData();
    functionalCheck($result['code'] === 1 && str_contains($result['data']['html'], '82011 首')
        && str_contains($result['data']['html'], '暂未获取') && $result['data']['signature'] === 'fixture signature',
        'The profile endpoint lost an independently confirmed counter');
    functionalCheck(!str_contains(json_encode($result), 'session-one'), 'Profile response contains credentials');

    $account->save(['data' => serialize(['csrf' => 'fixture', 'musicu' => 'session-two'])]);
    functionalCheck(NeteaseAccountSummary::cached($account) === null, 'Rebinding reused the previous session snapshot');
    $client->detailAvailable = false;
    $client->levelAvailable = true;
    $partial = NeteaseAccountSummary::load($account, $client);
    functionalCheck($partial['level_now'] === 9 && $partial['listenSongs'] === null
        && $partial['loginnum'] === 3 && $partial['listennum'] === null,
        'An incomplete response turned unread counters into zero');
    Session::set('user.uid', 2);
    functionalCheck($endpoint->handle('profile')->getData()['code'] === 0, 'Another owner could read a cached profile');
    Session::set('user.uid', 1);
    $account->save(['state' => 0]);
    functionalCheck($endpoint->handle('profile')->getData()['code'] === 0, 'An inactive account exposed its profile');
    echo "NetEase account rendering, partial counters and scoped profile cache passed\n";
} finally {
    if (is_dir($fixtureRuntimePath)) {
        $files = new RecursiveDirectoryIterator($fixtureRuntimePath, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($fixtureRuntimePath);
    }
}
