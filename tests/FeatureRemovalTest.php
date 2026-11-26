<?php

declare(strict_types=1);

require __DIR__ . '/FunctionalDatabaseBootstrap.php';

use app\admin\controller\Ajax as AdminAjax;
use app\admin\controller\System;
use app\admin\model\Weblist;
use app\index\controller\Ajax;
use app\index\controller\Console;
use app\index\model\Kms;
use app\service\NotificationSite;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;

function removalCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
removalCheck(!is_dir($root . '/public/static/tubiao/fontawesome-free-5.15.4-web'),
    'The unused legacy icon package is present in the public tree');
removalCheck(is_file($root . '/public/static/ruoyi/fonts/fontawesome-webfont.woff2'),
    'The RuoYi icon font is missing');
$cache = sys_get_temp_dir() . '/loopdeck-removal-test-' . bin2hex(random_bytes(6)) . '/';
$app->setRuntimePath($cache);
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});

// The cancelled GLaDOS/Railgun integration and its experimental resources must
// leave no auto-routable actions, executable tasks or deployment services.
removalCheck(!method_exists(Console::class, 'glados') && !method_exists(Ajax::class, 'glados'),
    'Cancelled GLaDOS controller actions remain auto-routable');
foreach ([
    app\index\controller\Glados::class,
    glados\Client::class,
    app\service\GladosAccountInfo::class,
    app\service\GladosProxyPool::class,
    app\service\GladosTaskExecutor::class,
    app\service\TaskBrowserClient::class,
    app\service\TaskProviderRegistry::class,
    app\service\TaskResourcePool::class,
    app\service\TaskResourceUnavailable::class,
    app\service\TaskDeferredResult::class,
    app\service\FairTaskQueue::class,
] as $removedClass) {
    removalCheck(!class_exists($removedClass), 'Cancelled platform or resource class remains: ' . $removedClass);
}
foreach (['app/index/view/console/glados', 'extend/glados', 'docker/task-browser',
    'public/static/js/glados.js', 'docs/TASK-RESOURCE-FRAMEWORK.md'] as $removedPath) {
    removalCheck(!file_exists($root . '/' . $removedPath), 'Cancelled platform asset remains: ' . $removedPath);
}
$schedulerClass = new ReflectionClass(app\cron\controller\Task::class);
$scheduler = $schedulerClass->newInstanceWithoutConstructor();
$supportsTask = $schedulerClass->getMethod('supports');
foreach (['glados', 'railgun'] as $platform) {
    removalCheck(!$supportsTask->invoke($scheduler, $platform, 'sign_in'),
        'Cancelled platform remains schedulable: ' . $platform);
}
removalCheck($supportsTask->invoke($scheduler, 'agentrouter', 'sign_in'),
    'Cancelling GLaDOS removed the retained AgentRouter task');
removalCheck(!$supportsTask->invoke($scheduler, 'anyrouter', 'sign_in'),
    'Retired AnyRouter remains schedulable');
$builtinTasks = (new ReflectionClass(app\index\model\Tasks::class))->getConstant('BUILTIN_TASKS');
removalCheck(!isset($builtinTasks['glados']) && !isset($builtinTasks['railgun']) && !isset($builtinTasks['anyrouter']),
    'Cancelled platform remains in the built-in task catalog');
foreach (['app/index/route/app.php', 'app/cron/route/app.php', 'app/install/install.sql',
    '.env.example', 'compose.yaml', 'docker/deploy.sh', 'docker/tune-env.sh'] as $sourcePath) {
    $source = (string)file_get_contents($root . '/' . $sourcePath);
    removalCheck(!preg_match('/glados|railgun|TASK_BROWSER_|SCHEDULER_RESOURCE_HTTP_SLOTS/i', $source),
        'Cancelled platform route, seed or configuration remains: ' . $sourcePath);
}
removalCheck(!preg_match('/^  browser:/m', (string)file_get_contents($root . '/compose.yaml')),
    'Cancelled browser service remains in Compose');

// AnyRouter was removed completely: no auto-routable actions, classes, views,
// SDK, assets, task definitions, proxy settings or installation seeds remain.
removalCheck(!method_exists(Console::class, 'anyrouter') && !method_exists(Ajax::class, 'anyrouter'),
    'Retired AnyRouter controller actions remain auto-routable');
foreach ([
    app\index\controller\Anyrouter::class,
    anyrouter\Client::class,
    anyrouter\WafCookie::class,
    anyrouter\ProxyEndpoint::class,
    app\service\AnyRouterAccountInfo::class,
    app\service\AnyRouterProxyPool::class,
    app\service\AnyRouterProxySettings::class,
    app\service\AnyRouterTaskExecutor::class,
] as $retiredAnyRouterClass) {
    removalCheck(!class_exists($retiredAnyRouterClass),
        'Retired AnyRouter class remains: ' . $retiredAnyRouterClass);
}
removalCheck(class_exists(agentrouter\ProxyEndpoint::class),
    'Removing AnyRouter also removed the shared AgentRouter proxy endpoint helper');
foreach (['app/index/view/console/anyrouter', 'extend/anyrouter', 'public/static/js/anyrouter.js',
    'public/static/js/anyrouter-admin.js'] as $retiredAnyRouterPath) {
    removalCheck(!file_exists($root . '/' . $retiredAnyRouterPath),
        'Retired AnyRouter asset remains: ' . $retiredAnyRouterPath);
}
foreach (['app/index/route/app.php', 'app/cron/route/app.php', 'app/install/install.sql',
    '.env.example', 'compose.yaml'] as $anyRouterSourcePath) {
    removalCheck(!preg_match('/anyrouter|ANYROUTER/i', (string)file_get_contents($root . '/' . $anyRouterSourcePath)),
        'Retired AnyRouter route, seed or configuration remains: ' . $anyRouterSourcePath);
}

foreach (['agent', 'site', 'vip', 'quota', 'money', 'unknown'] as $shop) {
    removalCheck((new Console())->shop($shop)->getCode() === 404, 'Retired shop page remains reachable');
}
removalCheck((new Ajax())->shop('buy')->getCode() === 404, 'Purchase action remains reachable');
removalCheck((new Ajax())->sport('add')->getCode() === 404, 'Retired sport AJAX action remains reachable');
removalCheck((new Console())->sport('add', '1')->getCode() === 404, 'Retired sport console remains reachable');
removalCheck((new Ajax())->heybox('add')->getCode() === 404, 'Retired Heybox import remains reachable');
removalCheck((new Console())->heybox('info', '1')->getCode() === 404, 'Retired Heybox console remains reachable');
foreach (['app/cron/controller/Heybox.php', 'extend/xiaoheihe/BlackBox.php', 'extend/xiaoheihe/Hkeyencode.php',
    'app/index/view/console/heybox/add.html', 'app/index/view/console/heybox/list.html',
    'app/index/view/console/heybox/info.html'] as $removedPath) {
    removalCheck(!is_file($root . '/' . $removedPath), 'Retired Heybox implementation remains: ' . $removedPath);
}
foreach (['globalroom', 'dailybag', 'doubleheart', 'groupsignIn', 'giftheart', 'dailytask', 'shareAid',
    'dailyBagPC', 'dailyBagAPP', 'webHeart', 'appHeart', 'getGroupList', 'signInGroup', 'gift_heart',
    'check_daily', 'sign_info'] as $method) {
    removalCheck(!method_exists(bilibili\BiliHelper::class, $method), 'Retired Bilibili protocol remains: ' . $method);
}
foreach (['shareVideo', 'liveDailyBagPc', 'liveDailyBagApp', 'liveWebHeart', 'liveAppHeart',
    'liveGroupList', 'liveGroupSign', 'liveGiftHeart', 'liveTaskInfo', 'liveSignInfo', 'liveSign'] as $method) {
    removalCheck(!method_exists(bilibili\sdk\Client::class, $method), 'Retired SDK protocol remains: ' . $method);
}
removalCheck(!method_exists(System::class, 'pay') && !method_exists(AdminAjax::class, 'pay'),
    'Payment settings or order actions remain auto-routable');
removalCheck(!method_exists(app\index\model\Users::class, 'spendBalance'), 'Balance spending logic remains');
removalCheck(!method_exists(app\cron\controller\Common::class, 'curl'), 'Dead scheduler self-invocation curl helper remains');
removalCheck(!method_exists(app\cron\controller\Common::class, 'curl_mulit'), 'Dead parallel self-invocation helper remains');
removalCheck(!method_exists(app\cron\controller\Common::class, 'applyTlsOptions'), 'Dead TLS loopback helper remains');
removalCheck(!method_exists(app\index\model\TaskLogs::class, 'deleteLogsById'), 'Misleading deleteLogsById helper remains');
foreach (['app/index/controller/Epay.php', 'app/index/controller/Alipay.php',
    'app/index/model/Pays.php', 'app/service/PaymentSettlement.php', 'app/admin/model/Order.php',
    'app/index/view/common/alipay.html', 'public/static/js/admin_order_datatables.js',
    'app/index/view/console/shop/vip.html',
    'app/index/view/console/shop/quota.html', 'app/index/view/console/shop/money.html'] as $path) {
    removalCheck(!is_file($root . '/' . $path), 'Payment implementation remains: ' . $path);
}
foreach (['extend/epay', 'extend/alipay', 'app/admin/view/system/pay'] as $directory) {
    removalCheck(glob($root . '/' . $directory . '/*') === [], 'Payment SDK or settings remain');
}
removalCheck((new System())->set('template')->getCode() === 404, 'Template chooser remains reachable');
foreach (['app/index/view/index/default', 'app/index/view/login/default', 'public/static/template',
    'public/static/css/themes', 'public/static/js/codebase.app.min-5.0.js',
    'app/admin/view/system/set/template.html'] as $path) {
    removalCheck(!file_exists($root . '/' . $path), 'Original template remains: ' . $path);
}
$schema = file_get_contents($root . '/app/install/install.sql');
removalCheck(!str_contains($schema, "'heybox'"), 'Fresh installations still create Heybox tasks');
removalCheck(!str_contains($schema, "'reg_iplimit'"), 'Fresh installations still seed registration IP restrictions');
foreach (['0', '1'] as $legacyIpLimit) {
    fixtureRequest(['reg_iplimit' => $legacyIpLimit]);
    $removedSetting = (new AdminAjax())->set('config')->getData();
    removalCheck($removedSetting['code'] === 0 && str_contains($removedSetting['message'], '已移除'),
        'The retired registration IP setting is still writable');
}

// Stored legacy settings must not restore the shared-network rejection path.
Config::set(['reg_iplimit' => '1', 'reg_close' => '0'], 'sys');
think\Validate::maker(static function ($validator): void {
    $validator->extend('captcha', static fn($value): bool => $value === 'fixture-captcha');
});
$previousServer = $_SERVER;
try {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.90';
    unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    foreach (['removalnetwork1' => '1234901', 'removalnetwork2' => '1234902'] as $username => $qq) {
        $registration = app\index\model\Users::reg([
            'username' => $username, 'password' => 'fixture-password', 'qq' => $qq, 'captcha' => 'fixture-captcha',
        ])->getData();
        removalCheck($registration['code'] === 1, 'Legacy settings restored registration IP rejection');
    }
} finally {
    $_SERVER = $previousServer;
}

removalCheck(!preg_match('/cloud_(?:pays|order)|vip_price_|quota_price_|OrderPlacementMethod|`money`/', $schema),
    'Fresh installation recreates payment schema or settings');
removalCheck((new System())->data('sites')->getCode() === 404, 'Retired site management page remains reachable');
foreach (['list' => 'sites', 'add' => 'site', 'delete' => 'site', 'set' => 'site', 'info' => 'site'] as $act => $action) {
    removalCheck((new AdminAjax())->data($act, $action)->getCode() === 404, 'Retired management operation remains reachable');
}
removalCheck(!method_exists(Console::class, 'agent') && !method_exists(Ajax::class, 'agent'), 'Reseller controller action remains');
removalCheck(!method_exists(Console::class, 'douyin'), 'Retired platform console remains');
removalCheck(!method_exists(Kms::class, 'agent_add'), 'Resellers can still issue cards');
removalCheck(Kms::admin_add(['type' => 'agent'])->getData()['code'] === 0, 'Administrator can issue a retired card');
removalCheck(!Weblist::updateByWebid(2, ['webname' => 'Archived']), 'Archived site settings can still be changed');
removalCheck(!(new NotificationSite())->get(2)['exists'], 'Archived site still provides notification configuration');

// Legacy stored card values remain redeemable; generation no longer accepts product IDs.
foreach (['vip' => [3, 7, 30, 90, 180, 365], 'quota' => [1, 3, 5, 10]] as $type => $values) {
    foreach ($values as $value) {
        removalCheck(app\service\RedemptionPlan::fromCard($type, (string)$value) !== null, 'A supported card cannot be redeemed');
    }
    foreach (['', '0', '-1', '2', '9999', '1.5', 'abc'] as $value) {
        removalCheck(app\service\RedemptionPlan::fromCard($type, $value) === null, 'An invalid card value is accepted');
    }
    removalCheck(Kms::admin_add(['type' => $type, 'value' => '9999', 'num' => 1])->getData()['code'] === 0,
        'Invalid card product reaches issuance');
}
removalCheck(app\service\RedemptionPlan::fromCard('agent', '3') === null, 'Legacy reseller card still grants access');
foreach (['vip', 'quota'] as $type) {
    removalCheck(Kms::admin_add(['type' => $type, 'value' => '1', 'num' => '1'])->getData()['code'] === 0,
        'Split card generation is still reachable');
}
removalCheck(!is_file($root . '/app/index/validate/Kms.php'), 'Obsolete product-ID validator remains');

foreach ([
    'app/index/controller/Douyin.php', 'app/admin/validate/Weblist.php',
    'app/index/view/console/douyin/login.html', 'app/index/view/console/douyin/list.html',
    'app/index/view/console/agent/index.html', 'app/index/view/console/shop/agent.html',
    'app/index/view/console/shop/site.html', 'app/admin/view/system/data/sites.html',
    'app/admin/view/system/pay/agent.html', 'app/admin/view/system/pay/site.html',
    'extend/douyin/sdk/Client.php', 'extend/douyin/runtime/worker.cjs',
    'extend/douyin/runtime/vendor/bdms.js', 'extend/douyin/runtime/vendor/dtrait.js',
    'public/static/js/douyin-captcha-runtime.js', 'public/static/site.sql',
] as $path) {
    removalCheck(!is_file($root . '/' . $path), 'Retired feature file remains: ' . $path);
}

// The retired per-platform shells (sport/iqiyi/tieba/mihoyo) must stay gone,
// and their URL surface must keep its explicit 404 mapping in both shells.
foreach (['app/command/Sport.php', 'app/cron/controller/Sport.php', 'extend/sport/Step.php',
    'app/index/validate/Sport.php', 'app/index/model/Order.php'] as $path) {
    removalCheck(!is_file($root . '/' . $path), 'Retired platform file remains: ' . $path);
}
removalCheck(glob($root . '/extend/sport/*') === [], 'Retired sport SDK remains');
removalCheck(!method_exists(app\index\model\Jobs::class, 'addSportJob'), 'Retired sport job factory remains');
foreach (['app/cron/route/app.php', 'app/index/route/app.php'] as $routeFile) {
    $routeSource = file_get_contents($root . '/' . $routeFile);
    removalCheck(is_string($routeSource), 'Unable to inspect route file: ' . $routeFile);
    removalCheck(preg_match("/\[\s*'iqiyi'\s*,\s*'tieba'\s*,\s*'mihoyo'\s*,\s*'sport'\s*,\s*'heybox'\s*\]/", $routeSource) === 1,
        'Retired platform URLs lost their 404 mapping: ' . $routeFile);
}
$consoleCommands = file_get_contents($root . '/config/console.php');
removalCheck(!preg_match('/[\'"]sport[\'"]/i', $consoleCommands), 'Retired sport command remains registered');

define('PJAX', false);
$_SERVER['HTTP_USER_AGENT'] = 'LoopDeck offline test';
Config::set(['webname' => 'LoopDeck', 'title' => '测试面板', 'user_qq' => '10000'], 'web');
Config::set(['OrderPlacementMethod' => 1, 'is_alipay' => 1, 'is_wxpay' => 1, 'epay_url' => 'https://pay.example/', 'is_site' => 1, 'reg_free_agent' => 1], 'sys');

// Cron endpoints authenticate exclusively through the middleware: the env
// credential and the installed key are both accepted, nothing else is.
$previousCronKey = getenv('CRON_KEY');
try {
    putenv('CRON_KEY');
    Config::set(['cronkey' => 'installed-cron-key'], 'sys');
    $guard = new app\middleware\CheckCronAccess();
    $credential = new class {
        public string $headerValue = '';
        public string $queryValue = '';
        public function header(string $name, string $default = '') { return $this->headerValue; }
        public function get(string $name, $default = '') { return $this->queryValue; }
    };
    $pass = static fn() => 'allowed';
    $credential->queryValue = 'installed-cron-key';
    removalCheck($guard->handle($credential, $pass) === 'allowed', 'The installed cron key was rejected without env');
    $credential->queryValue = '';
    $credential->headerValue = 'installed-cron-key';
    removalCheck($guard->handle($credential, $pass) === 'allowed', 'The installed cron key was rejected via header');
    $credential->headerValue = 'wrong-key';
    removalCheck($guard->handle($credential, $pass)->getCode() === 403, 'A wrong cron credential was accepted');
    putenv('CRON_KEY=rotated-env-key');
    $credential->headerValue = 'rotated-env-key';
    removalCheck($guard->handle($credential, $pass) === 'allowed', 'The rotated env cron key was rejected');
    $credential->headerValue = 'installed-cron-key';
    removalCheck($guard->handle($credential, $pass) === 'allowed', 'Rotating the env key locked out the installed key');
} finally {
    putenv($previousCronKey === false ? 'CRON_KEY' : 'CRON_KEY=' . $previousCronKey);
}

Session::set('user', ['uid' => 1, 'web_id' => 1, 'power' => 6, 'agent' => 3, 'nickname' => '测试用户',
    'qq' => '10000', 'mail' => 'qa@example.invalid', 'money' => 10, 'quota' => 5, 'vip_start' => null, 'vip_end' => null]);
$data = ['redemption_presets' => app\service\RedemptionPlan::presets(), 'webTitle' => '测试页面', 'notice' => [], 'notices' => [], 'user_count' => 1,
    'redemption_max_days' => app\service\RedemptionPlan::MAX_DAYS,
    'redemption_max_accounts' => app\service\RedemptionPlan::MAX_ACCOUNTS,
    'redemption_max_batch' => app\service\RedemptionPlan::MAX_BATCH,
    'quota_used' => 0, 'account_count' => 0, 'job_count' => 0, 'execute_count' => 0];
foreach ([
    'index' => ['console/index', 'console/user/faq', 'console/shop/card'],
    'admin' => ['system/index', 'system/set/reg', 'system/data/users', 'system/data/kms'],
] as $application => $views) {
    $engine = new think\Template(['view_path' => $root . '/app/' . $application . '/view/',
        'cache_path' => $cache . 'templates/' . $application . '/']);
    foreach ($views as $view) {
        ob_start();
        try {
            $engine->fetch($view, $data);
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
        removalCheck($html !== '', 'Remaining page failed to render: ' . $view);
        removalCheck(!preg_match('/glados|railgun/i', $html),
            'Cancelled platform reappeared in a rendered page: ' . $view);
        removalCheck(!str_contains($html, '/admin/system/set/template'), 'Template chooser navigation remains');
        // Account help documents upstream network proxies; only navigation must exclude the retired reseller label.
        preg_match_all('/<nav\b[^>]*>.*?<\/nav>/is', $html, $navigation);
        removalCheck($navigation[0] !== [], 'Navigation is missing from the rendered page: ' . $view);
        removalCheck(!preg_match('/分站|代理|抖音|\/console\/douyin|\/shop\/(?:agent|site)/u', implode('', $navigation[0])),
            'Retired navigation reappeared with legacy settings: ' . $view);
        removalCheck(!preg_match('/分站|抖音|\/console\/douyin|\/shop\/(?:agent|site)/u', $html),
            'Retired content or links reappeared with legacy settings: ' . $view);
        removalCheck(!preg_match('/AnyRouter|\/console\/anyrouter|\/ajax\/anyrouter/u', $html),
            'Retired AnyRouter content or links reappeared: ' . $view);
        // Platform help may explain upstream balances; site wallets and payment entry points remain retired.
        removalCheck(!preg_match('/购买|充值|支付配置|价格设置|(?:本站|站内|站点|钱包)余额|\/shop\/(?:vip|quota|money)|\/system\/pay/u', $html),
            'Payment UI reappeared with legacy settings: ' . $view);
        removalCheck(!str_contains(implode('', $navigation[0]), '余额'), 'A wallet entry reappeared in navigation: ' . $view);
        removalCheck(!preg_match('/直播间|globalroom|global_room/u', $html),
            'Retired live-room configuration reappeared: ' . $view);
        if ($application === 'admin' && $view === 'system/set/reg') {
            removalCheck(!str_contains($html, 'reg_iplimit') && !str_contains($html, '>IP限制<'),
                'Legacy settings restored the registration IP control');
            removalCheck(str_contains($html, '同一网络下的不同用户可以分别注册'),
                'Registration settings lost the shared-network explanation');
        }
        if ($application === 'index') {
            removalCheck(str_contains($html, '/index/console/shop/card'), 'Legacy settings hid redemption');
        }
    }
}

$retiredLiveTasks = ['dailybag', 'doubleheart', 'groupsignIn', 'giftheart', 'globalroom'];
$factoryCalls = 0;
$executor = new app\service\BilibiliTaskExecutor(static function () use (&$factoryCalls) {
    $factoryCalls++;
    throw new RuntimeException('Retired task reached an adapter');
});
foreach ($retiredLiveTasks as $task) {
    removalCheck(!app\service\BilibiliTaskExecutor::supports($task), 'Retired live task is supported: ' . $task);
    removalCheck(!in_array($task, app\service\BilibiliTaskExecutor::executableTasks(), true), 'Retired live task is schedulable');
    $result = $executor->execute($task, []);
    removalCheck($result['code'] === 0 && str_contains($result['message'], '已停用'), 'Retired task is not rejected clearly');
}
removalCheck($factoryCalls === 0, 'Retired live tasks reached upstream adapters');
removalCheck(app\service\BilibiliTaskExecutor::executableTasks() ===
    ['manga', 'silver2coin', 'watchaid', 'coinadd', 'dailyexperience', 'vipexperience', 'vippoints'],
    'Retiring live tasks changed the retained task set');
removalCheck(!str_contains((string)$schema, "'globalroom'"),
    'A fresh installation still seeds the retired global live-room task');

// Existing installations retain retired task definitions. Exercise the actual
// user/admin list queries, including disabled supported tasks and names shared
// with another platform, before rendering their presentation data.
fixtureTable('tasks', 'id INTEGER PRIMARY KEY, type TEXT, execute_name TEXT, name TEXT, describe TEXT,
    icon TEXT, execute_rate INTEGER, execute_url TEXT, more INTEGER, state INTEGER, vip INTEGER, time TEXT, "order" INTEGER');
removalCheck(app\index\model\Tasks::getTaskList('glados')->toArray() === [],
    'Querying the cancelled platform recreated its task definitions');
removalCheck(app\index\model\Tasks::getTaskList('anyrouter')->toArray() === [],
    'Querying the retired AnyRouter platform recreated its task definitions');
$supportedNames = [
    'manga' => '漫画签到', 'silver2coin' => '银瓜子兑换硬币', 'watchaid' => '每日观看',
    'coinadd' => '每日投币', 'dailyexperience' => '每日经验任务', 'vipexperience' => '大会员每日经验',
    'vippoints' => '大会员积分任务',
];
foreach ($supportedNames as $taskName => $displayName) {
    Db::name('tasks')->insert([
        'type' => 'bilibili', 'execute_name' => $taskName, 'name' => $displayName,
        'describe' => $taskName === 'dailyexperience'
            ? '登录、观看、投币经验状态与经验日志核验（分享功能已下架）' : '当前任务说明',
        'icon' => 'fa-check', 'state' => 1, 'vip' => 0, 'more' => $taskName === 'coinadd' ? 1 : 0,
        'order' => 1,
    ]);
}
$retiredDefinitionIds = [];
foreach (app\service\BilibiliTaskExecutor::OFFLINE_TASKS as $taskName => $reason) {
    $retiredDefinitionIds[] = (int)Db::name('tasks')->insertGetId([
        'type' => 'bilibili', 'execute_name' => $taskName, 'name' => '旧功能-' . $taskName,
        'describe' => $reason, 'icon' => 'fa-ban', 'state' => 1, 'vip' => 0, 'more' => 1, 'order' => 0,
    ]);
}
foreach (['douyin', 'iqiyi', 'tieba', 'mihoyo', 'sport', 'heybox', 'anyrouter'] as $platform) {
    $retiredDefinitionIds[] = (int)Db::name('tasks')->insertGetId([
        'type' => $platform, 'execute_name' => 'sign', 'name' => '旧平台-' . $platform,
        'describe' => '旧任务记录', 'state' => 0, 'vip' => 0, 'more' => 0,
    ]);
}
$sameNameId = (int)Db::name('tasks')->insertGetId([
    'type' => 'netease', 'execute_name' => 'dailytask', 'name' => '另一平台自定义任务',
    'state' => 1, 'vip' => 0,
]);
$pausedTaskId = (int)Db::name('tasks')->insertGetId([
    'type' => 'netease', 'execute_name' => 'sign', 'name' => '管理员关闭的有效任务',
    'state' => 0, 'vip' => 0,
]);
$retiredBefore = Db::name('tasks')->whereIn('id', $retiredDefinitionIds)->order('id')->select()->toArray();
$adminTasks = (new AdminAjax())->task('list')->toArray();
removalCheck(!str_contains(json_encode($adminTasks, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), '分享功能已下架'),
    'Opening the admin list before an account page still shows retired share copy');
$visibleTasks = app\index\model\Tasks::getTaskList('bilibili')->toArray();
$visibleNames = array_column($visibleTasks, 'execute_name');
removalCheck(count($visibleNames) === count($supportedNames)
    && array_diff($visibleNames, array_keys($supportedNames)) === [],
    'The user task list still exposes retired Bilibili definitions');
$adminIds = array_column($adminTasks, 'id');
removalCheck(array_intersect($adminIds, $retiredDefinitionIds) === [],
    'The admin task list still exposes retired task definitions');
removalCheck(in_array($sameNameId, $adminIds, true) && in_array($pausedTaskId, $adminIds, true),
    'Retired task filtering hid a supported platform or an administrator-disabled task');
foreach ($retiredDefinitionIds as $id) {
    fixtureRequest(['id' => $id]);
    removalCheck((new AdminAjax())->task('getInfo') === false,
        'A stale admin edit entry can still load a retired definition');
}
fixtureRequest(['id' => $pausedTaskId]);
removalCheck((int)(new AdminAjax())->task('getInfo')['id'] === $pausedTaskId,
    'The admin cannot inspect a supported task it disabled');
removalCheck(Db::name('tasks')->whereIn('id', $retiredDefinitionIds)->order('id')->select()->toArray() === $retiredBefore,
    'Hiding retired functionality modified its stored history');
$taskRows = array_map(static fn(array $task): array => [
    'execute_name' => $task['execute_name'], 'name' => $task['name'], 'describe' => $task['describe'],
    'icon' => $task['icon'], 'more' => (bool)$task['more'],
    'last_execute' => '--', 'job_state' => 1, 'user_id' => '42', 'config_json' => '{}',
], $visibleTasks);

// Render the real Bilibili page using the same task catalog as the controller.
$engine = new think\Template(['view_path' => $root . '/app/index/view/',
    'cache_path' => $cache . 'templates/bilibili/']);
ob_start();
try {
    $engine->fetch('console/bilibili/info', $data + [
        'data' => ['user_id' => '42', 'mid' => '42', 'state' => 1],
        'a_data' => ['mid' => '42', 'nickname' => '测试账号'],
        'timing' => '09:00',
        'level_info' => [],
        'info_warning' => '',
        'task_rows' => $taskRows,
    ]);
    $bilibiliHtml = (string)ob_get_contents();
} finally {
    ob_end_clean();
}
removalCheck($bilibiliHtml !== '', 'The Bilibili console page failed to render');
removalCheck(!preg_match('/globalRoom|global_room|is_global/u', $bilibiliHtml),
    'Live-room configuration markup remains in the Bilibili console page');
removalCheck(!str_contains($bilibiliHtml, 'data-execute-name="globalroom"'),
    'The retired live-room row still offers a configuration dialog');
removalCheck(!preg_match('/旧功能-|已停用|已下线|已下架|旧平台-/u', $bilibiliHtml),
    'Retired rows or placeholder explanations remain in the Bilibili page');
foreach ($supportedNames as $taskName => $displayName) {
    removalCheck(str_contains($bilibiliHtml, $displayName)
        && str_contains($bilibiliHtml, 'data-task-toggle="' . $taskName . '"'),
        'A supported task disappeared from the Bilibili page: ' . $taskName);
}
removalCheck(str_contains($bilibiliHtml, 'data-execute-name="coinadd"'),
    'Retiring live tasks removed the configuration dialog of a retained task');
$previewDirectory = getenv('LOOPDECK_REMOVAL_PREVIEW_DIR');
if ($previewDirectory && is_dir($previewDirectory)) {
    file_put_contents($previewDirectory . '/bilibili.html', $bilibiliHtml);
    file_put_contents($previewDirectory . '/admin-tasks.json', json_encode($adminTasks, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

// R2: app/provider.php binds a single exception handler. The never-resolved
// legacy app\ExceptionHandle class must stay deleted so edits to it cannot
// silently do nothing.
removalCheck(!is_file($root . '/app/ExceptionHandle.php'), 'The never-wired legacy exception handler file remains');
$providerSource = (string)file_get_contents($root . '/app/provider.php');
removalCheck(str_contains($providerSource, app\exception\handler\AppExceptionHandler::class)
    && !str_contains($providerSource, "'app\\ExceptionHandle'"),
    'The exception handler binding is not the single AppExceptionHandler');

// R3: the always-empty IP-geolocation pretense is gone: the stub helper is
// removed and no login/registration path writes an empty login_city any more.
removalCheck(!function_exists('get_ip_city'), 'The dead get_ip_city() helper remains');
removalCheck(!str_contains((string)file_get_contents($root . '/app/index/model/Users.php'), 'get_ip_city'),
    'login_city is still written from the removed geolocation stub');

// R4: the unscoped admin delete helper (which skipped jobs, logs and the
// per-account daka state file) is removed so it cannot be wired into a
// user-delete flow later and orphan state.
removalCheck(!method_exists(app\admin\model\Accounts::class, 'delByUserid'),
    'The unscoped admin account delete helper remains');

// R5: dead scaffolding, the obsolete second webscan copy and unreferenced
// controller-less helpers must stay deleted so they cannot be revived as an
// accidental entry point or a second source of truth.
foreach ([
    'app/BaseController.php',
    'app/index/validate/Qrcode.php',
    'extend/safe/360webscan.php',
    'extend/safe/webscan_cache.php',
    'public/static/css/geetest.css',
    'public/static/css/loopdeck.css',
    'public/static/js/pages',
    'public/static/js/plugins/ckeditor5-classic',
    'public/static/fonts',
] as $removedPath) {
    removalCheck(!file_exists($root . '/' . $removedPath), 'Dead code or unreferenced asset remains: ' . $removedPath);
}
foreach ([
    [app\admin\model\Accounts::class, 'getAllAccountList'],
    [app\admin\model\Jobs::class, 'turnOffTask'],
    [app\admin\model\Jobs::class, 'delByUserid'],
    [app\index\model\Jobs::class, 'addNeteaseJob'],
    [app\index\model\Jobs::class, 'addBilibiliJob'],
    [app\index\model\Jobs::class, 'findByUserId'],
    [app\index\model\Captcha::class, 'check_captcha'],
    [app\index\model\Kms::class, 'AdminDelNotUse'],
    [app\index\model\Notice::class, 'updateByid'],
    [app\index\model\TaskLogs::class, 'deleteLogs'],
    [app\index\model\Tasks::class, 'taskCount'],
    [app\index\model\Users::class, 'delByUid'],
    [app\service\UserNotificationSettings::class, 'barkToken'],
] as [$removedClass, $removedMethod]) {
    removalCheck(!method_exists($removedClass, $removedMethod),
        'Dead method remains: ' . $removedClass . '::' . $removedMethod);
}

foreach (['compose.yaml', '.env.example', 'app/service/AgentRouterConnection.php'] as $agConfigurationPath) {
    $source = (string)file_get_contents($root . '/' . $agConfigurationPath);
    removalCheck(!str_contains($source, 'AGENTROUTER_PROXY') && !str_contains($source, 'AGENTROUTER_ORIGIN'),
        'AgentRouter shared environment configuration remains reachable: ' . $agConfigurationPath);
}

echo "Feature removal and retained entitlement view tests passed\n";
