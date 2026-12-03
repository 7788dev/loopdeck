<?php

declare(strict_types=1);

namespace app\cron\controller;

use app\index\model\Accounts;
use app\index\model\Info;
use app\index\model\Jobs;
use app\index\model\TaskLogs;
use app\index\model\Tasks;
use app\index\model\Users;
use app\service\AutomaticSchedule;
use app\service\NotificationService;
use app\service\EpicJobRunner;
use app\service\BilibiliTaskExecutor;

use app\service\AgentRouterTaskExecutor;
use app\service\AnyRouterTaskExecutor;
use app\service\NeteaseSchedule;
use app\service\SchemaMaintenance;
use app\service\SchedulerRetry;
use netease\Netease as NeteaseAPI;
use think\facade\Request;
use Throwable;

class Task extends Common
{
    private const NETEASE_JITTER_MIGRATION_MARKER = 'netease-schedule-jitter-v1.done';
    private const SCHEDULE_OPT_IN_MIGRATION_MARKER = 'schedule-opt-in-v1.done';

    private const NETEASE_TASKS = [
        'sign',
        'login_work',
        'musician_task',
        'evaluate',
        'daka_new',
        'yunbei_task',
        'vip_growth_task',
    ];

    private array $userCache = [];
    private array $taskCache = [];
    private array $accountCache = [];
    private array $suppressedAccounts = [];
    private ?NotificationService $notificationService = null;

    public function index()
    {
        $workerCount = max(1, min(16, (int)Request::get('workers', 1)));
        $workerIndex = (int)Request::get('worker', 0);
        if ($workerIndex < 0 || $workerIndex >= $workerCount) {
            return resultJson(-1004, 'Invalid scheduler worker');
        }

        $lockName = sprintf('cron-task-%d-%d.lock', $workerCount, $workerIndex);
        $runtimeDirectory = runtime_path();
        if (!is_dir($runtimeDirectory)
            && !@mkdir($runtimeDirectory, 0775, true)
            && !is_dir($runtimeDirectory)) {
            return resultJson(-1003, '无法创建任务调度目录');
        }

        $lockHandle = @fopen($runtimeDirectory . $lockName, 'c+');
        if (!is_resource($lockHandle)) {
            return resultJson(-1003, '无法创建任务调度锁');
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return resultJson(1001, '任务调度正在运行');
        }

        set_time_limit(0);
        $summary = [
            'worker' => $workerIndex,
            'workers' => $workerCount,
            'selected' => 0,
            'processed' => 0,
            'deferred' => 0,
            'attempted' => 0,
            'succeeded' => 0,
            'failed' => 0,
            'disabled' => 0,
            'unscheduled' => 0,
            'invalid_accounts' => 0,
            'vip_expired' => 0,
        ];

        try {
            $this->disableOfflineBilibiliJobs();
            $this->pauseLegacyUnscheduledJobs();
            $this->normalizeLegacyNeteaseSchedules();
            $configuredLimit = (int)config('sys.interval');
            $limit = $this->envInt('SCHEDULER_BATCH_SIZE', $configuredLimit ?: 50, 1, 500);
            $timeBudget = $this->envInt('SCHEDULER_TIME_BUDGET_SECONDS', 50, 0, 300);
            $deadline = $timeBudget > 0 ? hrtime(true) + ($timeBudget * 1_000_000_000) : 0;
            $jobs = $this->dueJobs($limit, $workerIndex, $workerCount);
            $summary['selected'] = count($jobs);

            foreach ($jobs as $job) {
                if ($summary['processed'] > 0 && $deadline > 0 && hrtime(true) >= $deadline) {
                    break;
                }

                $this->runJob($job, $summary);
                $summary['processed']++;
            }

            $summary['deferred'] = $summary['selected'] - $summary['processed'];
            $this->recordAttempts($summary['attempted']);
            $this->pruneLogsIfDue();
            $this->pruneDakaStateFilesIfDue();
            SchemaMaintenance::runIfDue();

            $message = $summary['selected'] === 0 ? '没有要执行的任务' : '任务调度完成';
            return resultJson(1000, $message, $summary);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function dueJobs(int $limit, int $workerIndex, int $workerCount): array
    {
        $jobs = [];
        $taskMap = [
            'netease' => self::NETEASE_TASKS,
            'bilibili' => BilibiliTaskExecutor::executableTasks(),

            'agentrouter' => ['sign_in'],
            'anyrouter' => ['sign_in'],
            'epic' => ['weeklyGameNotify'],
        ];
        $now = time();

        foreach ($taskMap as $type => $tasks) {
            $query = Jobs::where('type', $type)
                ->where('zid', 1)
                ->where('state', 1)
                ->where('nextExecute', '>', 0)
                ->where('nextExecute', '<=', $now)
                ->whereIn('do', $tasks);
            if ($workerCount > 1) {
                // Keep every task for the same third-party account on one
                // worker while distributing different accounts evenly.
                $query->whereRaw(sprintf(
                    "MOD(CRC32(CONCAT(`type`, '#', `user_id`)), %d) = %d",
                    $workerCount,
                    $workerIndex
                ));
            }
            $rows = $query
                ->field('id,uid,zid,type,user_id,do,data,nextExecute')
                ->order('nextExecute', 'asc')
                ->order('id', 'asc')
                ->limit($limit)
                ->select();
            foreach ($rows as $row) {
                $jobs[] = $row;
            }
        }

        usort($jobs, static function ($left, $right): int {
            $byTime = (int)$left['nextExecute'] <=> (int)$right['nextExecute'];
            return $byTime !== 0 ? $byTime : (int)$left['id'] <=> (int)$right['id'];
        });

        return array_slice($jobs, 0, $limit);
    }

    private function pauseLegacyUnscheduledJobs(): void
    {
        $marker = runtime_path() . self::SCHEDULE_OPT_IN_MIGRATION_MARKER;
        if (is_file($marker)) {
            return;
        }

        $lockHandle = @fopen($marker . '.lock', 'c+');
        if (!is_resource($lockHandle)) {
            return;
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return;
        }

        try {
            if (is_file($marker)) {
                return;
            }

            $accounts = Accounts::field('uid,type,user_id,timing')->select();
            foreach ($accounts as $account) {
                if (AutomaticSchedule::isConfigured((string)($account['timing'] ?? ''))) {
                    continue;
                }

                Jobs::where('uid', (int)($account['uid'] ?? 0))
                    ->where('type', (string)($account['type'] ?? ''))
                    ->where('user_id', (string)($account['user_id'] ?? ''))
                    ->where('nextExecute', '>', 0)
                    ->update(['nextExecute' => 0]);
            }

            @file_put_contents($marker, date(DATE_ATOM) . PHP_EOL, LOCK_EX);
        } catch (Throwable $exception) {
            // Retry on the next scheduler run if the migration is interrupted.
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function normalizeLegacyNeteaseSchedules(): void
    {
        $marker = runtime_path() . self::NETEASE_JITTER_MIGRATION_MARKER;
        if (is_file($marker)) {
            return;
        }

        $lockHandle = @fopen($marker . '.lock', 'c+');
        if (!is_resource($lockHandle)) {
            return;
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return;
        }

        try {
            if (is_file($marker)) {
                return;
            }

            $accounts = Accounts::where('type', 'netease')
                ->where('state', 1)
                ->whereNotNull('timing')
                ->where('timing', '<>', '')
                ->field('uid,user_id,timing')
                ->select();
            $now = time();

            foreach ($accounts as $account) {
                $userId = trim((string)($account['user_id'] ?? ''));
                if ($userId === '') {
                    continue;
                }

                $jobs = Jobs::where('type', 'netease')
                    ->where('uid', (int)($account['uid'] ?? 0))
                    ->where('user_id', $userId)
                    ->where('state', 1)
                    ->where('nextExecute', '>', 0)
                    ->field('id,nextExecute')
                    ->select();
                foreach ($jobs as $job) {
                    $scheduledAt = (int)($job['nextExecute'] ?? 0);
                    $deferred = NeteaseSchedule::deferredLegacyExecution(
                        (string)($account['timing'] ?? ''),
                        'netease:' . $userId,
                        $scheduledAt,
                        $now
                    );
                    if ($deferred === null) {
                        continue;
                    }

                    Jobs::where('id', (int)($job['id'] ?? 0))
                        ->where('nextExecute', $scheduledAt)
                        ->update(['nextExecute' => $deferred]);
                }
            }

            @file_put_contents($marker, date(DATE_ATOM) . PHP_EOL, LOCK_EX);
        } catch (Throwable $exception) {
            // Scheduling must continue; a failed migration is retried later.
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function runJob($job, array &$summary): void
    {
        $jobId = (int)($job['id'] ?? 0);
        $uid = (int)($job['uid'] ?? 0);
        $type = (string)($job['type'] ?? '');
        $userId = trim((string)($job['user_id'] ?? ''));
        $taskName = trim((string)($job['do'] ?? ''));
        $scheduledAt = (int)($job['nextExecute'] ?? 0);
        $accountKey = $this->accountKey($type, $uid, $userId);
        $claimed = false;

        try {
            if ($jobId <= 0 || $uid <= 0 || $userId === '' || !$this->supports($type, $taskName)) {
                $this->disableJob($jobId, $type, $userId, $taskName, '任务数据不完整或功能已停用');
                $summary['disabled']++;
                return;
            }
            if ($type === 'epic') {
                $status = (new EpicJobRunner())->run($job);
                if ($status !== 'skipped') {
                    $summary['attempted']++;
                    $summary[$status]++;
                }
                return;
            }
            if (!($claimed = Jobs::claimDueJob($jobId, $scheduledAt))) {
                return;
            }
            $job = Jobs::where('id', $jobId)->find();
            if (!$job) {
                return;
            }
            if (isset($this->suppressedAccounts[$accountKey])) {
                $summary['disabled']++;
                return;
            }

            $user = $this->user($uid);
            $task = $this->task($type, $taskName);
            $account = $this->account($type, $uid, $userId);

            if (!$user || !$task || !$account) {
                if (!$this->disableClaimedJob($jobId, $type, $userId, $taskName, '用户、账号或任务数据不存在，任务已停用')) {
                    return;
                }
                $summary['disabled']++;
                return;
            }
            if ((int)$account['state'] !== 1) {
                // Deactivate every remaining job of the account in one statement;
                // disabling only the current job left the rest to be re-claimed
                // and disabled one per lease-expiry cycle (~30 minutes each).
                // The claimed row is excluded so its own write still compares
                // the lease instead of clobbering a plan saved mid-run, and
                // only enabled rows flip to -1: `updateJob` resurrects -1 rows
                // on the next account save, which would silently re-enable a
                // job the user switched off by hand.
                Jobs::where('type', $type)
                    ->where('uid', $uid)
                    ->where('user_id', $userId)
                    ->where('state', 1)
                    ->where('id', '<>', $jobId)
                    ->update(['state' => -1]);
                Jobs::updateClaimedJob($jobId, ['state' => -1]);
                $this->writeLog($type, $userId, $taskName, '账号已停用，请重新登录后执行');
                $this->suppressedAccounts[$accountKey] = true;
                $summary['disabled']++;
                return;
            }
            if (!AutomaticSchedule::isConfigured((string)($account['timing'] ?? ''))) {
                Jobs::updateClaimedJob($jobId, ['nextExecute' => 0]);
                $summary['unscheduled']++;
                return;
            }
            if ((int)$task['vip'] === 1 && $this->vipExpiredAt($user)
                && $this->expireVip($type, $uid, $userId)) {
                $summary['vip_expired']++;
                return;
            }

            $accountData = $this->decodeArray((string)$account['data']);
            $jobConfig = $this->decodeArray((string)($job['data'] ?? ''));
            if ($accountData === null || $accountData === [] || $jobConfig === null) {
                if (!$this->disableClaimedJob($jobId, $type, $userId, $taskName, '账号或任务配置损坏，请重新登录后配置')) {
                    return;
                }
                $summary['disabled']++;
                return;
            }

            $storedJobConfig = $jobConfig;
            $summary['attempted']++;
            try {
                $result = match ($type) {
                    'netease' => $this->executeNetease($taskName, $userId, $accountData, $jobConfig),
                    'bilibili' => $this->executeBilibili($taskName, $accountData, $jobConfig),

                    'agentrouter' => $this->agentRouterExecutor()->execute($taskName, $accountData, $jobConfig),
                    'anyrouter' => $this->anyRouterExecutor()->execute($taskName, $accountData, $jobConfig),
                };
            } catch (Throwable $exception) {
                // When the retry budget is exhausted, retryJob has already
                // disabled the job and written its final [失败] record; the
                // interim "will retry" copy must not contradict it.
                if ($this->retryJob($jobId)) {
                    $this->notifications()->recordTask($user, $type, $userId, $taskName, (string)$task['name'],
                        ['success' => false, 'message' => '任务执行异常，已安排稍后重试', 'retry_after_seconds' => 300]);
                    $this->writeLog(
                        $type, $userId, $taskName, '任务执行异常，已安排稍后重试',
                        $this->statusTag(['retry_after_seconds' => 300])
                    );
                }
                $summary['failed']++;
                return;
            }

            $this->writeLog($type, $userId, $taskName, (string)$result['message'], $this->statusTag($result));
            $this->notifications()->recordTask($user, $type, $userId, $taskName, (string)$task['name'], $result);
            if ($result['account_invalid']) {
                $this->invalidateAccount($type, $uid, $userId);
                $summary['invalid_accounts']++;
                $summary['failed']++;
                return;
            }

            $nextExecute = $this->nextExecuteAt($account, $jobId);
            $retryAfter = max(0, (int)($result['retry_after_seconds'] ?? 0));
            if ($retryAfter > 0) {
                $nextExecute = time() + max(60, min(3600, $retryAfter));
            }
            if ($type === 'netease') {
                $nextExecute = NeteaseSchedule::nextAfterResult($userId, (string)$account['timing'], $result);
            }
            $updates = [
                'lastExecute' => date('Y-m-d H:i:s'),
                'nextExecute' => $nextExecute,
            ];
            if ($type === 'netease') {
                // A run that returned a result breaks the consecutive-failure
                // streak tracked in the payload.
                $updates['data'] = serialize(SchedulerRetry::dataAfterSuccess($jobConfig));
            }
            if ($type === 'bilibili') {
                $updates = BilibiliTaskExecutor::jobUpdates(
                    $result, $storedJobConfig, $userId, (string)$account['timing']
                );
            }

            if ($type === 'agentrouter') {
                $updates = AgentRouterTaskExecutor::jobUpdates($result, $userId, (string)$account['timing']);
                if (is_array($result['profile'] ?? null)) {
                    $this->storeAccountProfile($type, $uid, $userId, $result['profile']);
                }
            }
            if ($type === 'anyrouter') {
                $updates = AnyRouterTaskExecutor::jobUpdates($result, $userId, (string)$account['timing']);
                if (is_array($result['profile'] ?? null)) {
                    $this->storeAccountProfile($type, $uid, $userId, $result['profile']);
                }
            }
            Jobs::updateClaimedJob($jobId, $updates);
            $summary[$result['success'] ? 'succeeded' : 'failed']++;
        } catch (Throwable $exception) {
            if ($jobId > 0 && $this->retryJob($jobId)) {
                $this->writeLog(
                    $type, $userId, $taskName, '任务调度异常，已安排稍后重试',
                    $this->statusTag(['retry_after_seconds' => 300])
                );
            }
            $summary['failed']++;
        } finally {
            if ($claimed) {
                Jobs::releaseDueJob($jobId);
            }
        }
    }

    private function supports(string $type, string $task): bool
    {
        return ($type === 'netease' && in_array($task, self::NETEASE_TASKS, true))
            || ($type === 'bilibili' && BilibiliTaskExecutor::supports($task))

            || ($type === 'agentrouter' && $task === 'sign_in')
            || ($type === 'anyrouter' && $task === 'sign_in')
            || ($type === 'epic' && $task === 'weeklyGameNotify');
    }

    private function notifications(): NotificationService
    {
        return $this->notificationService ??= new NotificationService();
    }

    private function executeNetease(string $task, string $userId, array $account, array $config): array
    {
        $csrf = trim((string)($account['csrf'] ?? ''));
        $musicU = trim((string)($account['musicu'] ?? ''));
        $accountUserId = trim((string)($account['user_id'] ?? $userId));
        if ($accountUserId === '' || $csrf === '' || $musicU === '') {
            return [
                'success' => false,
                'message' => '网易云账号凭据不完整，请重新登录',
                'account_invalid' => true,
            ];
        }

        $client = new NeteaseAPI($accountUserId, $csrf, $musicU, $config);
        $response = $client->{$task}();
        if (!is_array($response)) {
            throw new \RuntimeException('Invalid NetEase task response');
        }

        return [
            'success' => (int)($response['code'] ?? 0) === 200,
            'message' => trim((string)($response['message'] ?? '')) ?: '网易云任务执行完成',
            'account_invalid' => !empty($client->cookiezt),
            // Accepted playback and counted playback are separate events.
            // Keep the adapter's delay so an unfinished day is verified again.
            'retry_after_seconds' => max(0, (int)($response['data']['retry_after_seconds'] ?? 0)),
            'data' => is_array($response['data'] ?? null) ? $response['data'] : [],
        ];
    }

    private function executeBilibili(string $task, array $account, array $config): array
    {
        $result = $this->bilibiliExecutor()->execute($task, $account, $config);
        return [
            'success' => (int)$result['code'] === 1,
            'message' => trim((string)$result['message']) ?: '哔哩哔哩任务执行完成',
            'account_invalid' => (bool)$result['account_invalid'],
        ] + $result;
    }

    protected function bilibiliExecutor(): BilibiliTaskExecutor
    {
        return new BilibiliTaskExecutor();
    }


    protected function agentRouterExecutor(): AgentRouterTaskExecutor
    {
        return new AgentRouterTaskExecutor();
    }

    protected function anyRouterExecutor(): AnyRouterTaskExecutor
    {
        return new AnyRouterTaskExecutor();
    }

    /**
     * Persist the balance captured by a successful bind or run so the
     * read-only account page can show it without contacting upstream.
     * Re-read the freshest payload and merge only the profile, never credentials.
     */
    private function storeAccountProfile(string $type, int $uid, string $userId, array $profile): void
    {
        try {
            $account = Accounts::where('type', $type)->where('uid', $uid)->where('user_id', $userId)->find();
            if (!$account) {
                return;
            }
            $payload = $this->decodeArray((string)$account['data']);
            if ($payload === null) {
                return;
            }
            $payload['profile'] = $profile;
            Accounts::where('type', $type)->where('uid', $uid)->where('user_id', $userId)
                ->update(['data' => serialize($payload)]);
        } catch (Throwable $exception) {
            // A display refresh must never affect the completed check-in.
        }
    }

    private function user(int $uid)
    {
        if (!array_key_exists($uid, $this->userCache)) {
            $this->userCache[$uid] = Users::where('uid', $uid)->where('web_id', 1)->where('state', 1)->find() ?: null;
        }

        return $this->userCache[$uid];
    }

    private function task(string $type, string $taskName)
    {
        $key = $type . '|' . $taskName;
        if (!array_key_exists($key, $this->taskCache)) {
            $this->taskCache[$key] = Tasks::where('type', $type)
                ->where('execute_name', $taskName)
                ->where('state', 1)
                ->find() ?: null;
        }

        return $this->taskCache[$key];
    }

    private function account(string $type, int $uid, string $userId)
    {
        $key = $this->accountKey($type, $uid, $userId);
        if (!array_key_exists($key, $this->accountCache)) {
            $this->accountCache[$key] = Accounts::where('type', $type)
                ->where('user_id', $userId)
                ->where('uid', $uid)
                ->find() ?: null;
        }

        return $this->accountCache[$key];
    }

    private function accountKey(string $type, int $uid, string $userId): string
    {
        return $type . '|' . $uid . '|' . $userId;
    }

    private function decodeArray(string $payload): ?array
    {
        if (trim($payload) === '') {
            return [];
        }

        try {
            $value = @unserialize($payload, ['allowed_classes' => false]);
        } catch (Throwable $exception) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    private function vipExpiredAt($user): bool
    {
        $expiresAt = strtotime((string)($user['vip_end'] ?? ''));
        return $expiresAt === false || $expiresAt < time();
    }

    private function nextExecuteAt($account, int $jobId): int
    {
        $type = (string)($account['type'] ?? '');
        $userId = (string)($account['user_id'] ?? $jobId);
        $next = AutomaticSchedule::nextExecution(
            $type,
            $userId,
            (string)($account['timing'] ?? '')
        );
        if ($next === null) {
            return 0;
        }

        return $next;
    }

    /**
     * Reschedule a failed claimed job. Returns true only when a retry was
     * actually scheduled — the write landed and `nextExecute` points minutes
     * ahead. Returns false when the retry budget was exhausted and the job
     * was finalized (disabled with one final `[失败]` record), when the
     * account no longer has a schedule (the job is paused instead), or when
     * the lease-guarded write landed nowhere — callers must not promise
     * another retry afterwards.
     */
    private function retryJob(int $jobId): bool
    {
        if ($jobId <= 0) {
            return false;
        }

        try {
            $nextExecute = 0;
            $job = Jobs::where('id', $jobId)->field('uid,type,user_id,do,data')->find();
            $jobData = $job ? $this->decodeArray((string)($job['data'] ?? '')) : null;
            if ($job) {
                $timing = $job['type'] === 'epic'
                    ? ($jobData['timing'] ?? '')
                    : Accounts::where('type', (string)$job['type'])
                        ->where('uid', (int)$job['uid'])
                        ->where('user_id', (string)$job['user_id'])
                        ->value('timing');
                if (AutomaticSchedule::isConfigured(is_string($timing) ? $timing : null)) {
                    $cooldown = max(60, (int)(config('sys.reExecute_time') ?: 300));
                    $jitter = $this->envInt('SCHEDULER_RETRY_JITTER_SECONDS', 60, 0, 300);
                    $nextExecute = time() + $cooldown
                        + $this->stableJitter($jobId + intdiv(time(), 60), $jitter);
                }
            }

            $updates = [
                'lastExecute' => date('Y-m-d H:i:s'),
                'nextExecute' => $nextExecute,
            ];
            if ($nextExecute > 0) {
                // Bounded retries: a payload that can be decoded carries the
                // consecutive-failure counter. Once the cap is reached the job
                // is disabled with one final `[失败]` record instead of
                // retrying forever at minute-level cadence.
                if (is_array($jobData)) {
                    $nextData = SchedulerRetry::dataAfterFailure($jobData);
                    if ($nextData === null) {
                        $updates['state'] = 0;
                        $updates['nextExecute'] = 0;
                        $updates['data'] = serialize(SchedulerRetry::settledData($jobData));
                        if (Jobs::updateClaimedJob($jobId, $updates)) {
                            $this->writeLog(
                                (string)$job['type'],
                                (string)$job['user_id'],
                                (string)$job['do'],
                                SchedulerRetry::finalMessage(SchedulerRetry::attemptsIn($jobData) + 1)
                            );
                        }
                        return false;
                    }
                    $updates['data'] = serialize($nextData);
                }
                return Jobs::updateClaimedJob($jobId, $updates);
            }
            // The account lost its schedule while the job ran: pause it like
            // the claim-time path does instead of promising a retry that will
            // never come.
            Jobs::updateClaimedJob($jobId, $updates);
            return false;
        } catch (Throwable $exception) {
            // A database failure while handling an exception must not escape
            // the per-job boundary and abort the remaining scheduler batch.
            // Make one best-effort short lease update; if the database is
            // unavailable, the original claim will expire on its own.
            try {
                return (bool)Jobs::updateClaimedJob($jobId, [
                    'lastExecute' => date('Y-m-d H:i:s'),
                    'nextExecute' => time() + 300,
                ]);
            } catch (Throwable $ignored) {
                // Nothing else can be safely done without a working database.
                return false;
            }
        }
    }

    /**
     * Retire rows created by older releases before selecting due work. This is
     * deliberately unconditional for the known offline names so a stale row
     * cannot be re-enabled by an account refresh or a manual retry request.
     */
    private function disableOfflineBilibiliJobs(): void
    {
        Jobs::retireOfflineJobs();
    }

    private function stableJitter(int $seed, int $maximum): int
    {
        if ($maximum <= 0) {
            return 0;
        }

        return (int)sprintf('%u', crc32((string)$seed)) % ($maximum + 1);
    }

    private function disableJob(int $jobId, string $type, string $userId, string $task, string $message): void
    {
        if ($jobId > 0) {
            Jobs::where('id', $jobId)->update(['state' => 0, 'nextExecute' => 0]);
        }
        $this->writeLog($type, $userId, $task, $message);
    }

    /**
     * Disable a job whose execution lease we hold. The write must still
     * compare the lease: an unconditional update could clobber a schedule the
     * user just saved while this run was in flight. A failed write means the
     * user took over, so nothing is disabled and nothing is logged.
     */
    private function disableClaimedJob(int $jobId, string $type, string $userId, string $task, string $message): bool
    {
        try {
            if ($jobId > 0 && Jobs::updateClaimedJob($jobId, ['state' => 0, 'nextExecute' => 0])) {
                $this->writeLog($type, $userId, $task, $message);
                return true;
            }
        } catch (Throwable $exception) {
            // A database hiccup must not abort the remaining scheduler batch.
        }

        return false;
    }

    private function expireVip(string $type, int $uid, string $userId): bool
    {
        $expiry = Users::pauseExpiredVipJobs($type, $uid, $userId);
        $this->userCache[$uid] = $expiry['user'];
        if (!$expiry['expired']) {
            return false;
        }
        $this->writeLog($type, $userId, '系统提示', '会员过期，请开通会员后再试');
        if ($expiry['changed'] && $expiry['user']) {
            $this->notifications()->sendVipExpired($expiry['user']);
        }
        return true;
    }

    private function invalidateAccount(string $type, int $uid, string $userId): void
    {
        $stateChanged = Accounts::where('type', $type)
            ->where('uid', $uid)
            ->where('user_id', $userId)
            ->where('state', 1)
            ->update(['state' => 0]);
        // Only enabled jobs flip to -1 (account invalid): `updateJob`
        // resurrects -1 rows on the next account save, and a user-disabled
        // job must stay disabled.
        Jobs::where('type', $type)
            ->where('uid', $uid)
            ->where('user_id', $userId)
            ->where('state', 1)
            ->update(['state' => -1]);
        $key = $this->accountKey($type, $uid, $userId);
        $this->suppressedAccounts[$key] = true;
        $this->accountCache[$key] = null;
        $user = $this->user($uid);
        if ($stateChanged > 0 && $user) {
            $provider = match ($type) {
                'netease' => '网易云音乐',
                'bilibili' => '哔哩哔哩',

                'agentrouter' => 'AgentRouter',
                'anyrouter' => 'AnyRouter',
                default => $type,
            };
            $this->notifications()->sendAccountInvalid($user, $provider, $userId);
        }
    }

    private function recordAttempts(int $attempts): void
    {
        if ($attempts <= 0) {
            return;
        }

        try {
            Info::where('sysid', 100)
                ->inc('times', $attempts)
                ->update(['last' => date('Y-m-d H:i:s')]);
        } catch (Throwable $exception) {
            // Statistics must not prevent the task schedule from advancing.
        }
    }

    private function pruneLogsIfDue(): void
    {
        $retentionDays = $this->envInt('TASK_LOG_RETENTION_DAYS', 30, 0, 3650);
        if ($retentionDays === 0) {
            return;
        }

        $stamp = runtime_path() . 'task-log-prune.stamp';
        clearstatcache(true, $stamp);
        if (is_file($stamp) && (int)filemtime($stamp) > time() - 86400) {
            return;
        }

        $lock = @fopen(runtime_path() . 'task-log-prune.lock', 'c+');
        if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return;
        }

        try {
            clearstatcache(true, $stamp);
            if (is_file($stamp) && (int)filemtime($stamp) > time() - 86400) {
                return;
            }

            $cutoff = date('Y-m-d H:i:s', time() - ($retentionDays * 86400));
            $batchSize = $this->envInt('TASK_LOG_PRUNE_BATCH_SIZE', 5000, 100, 20000);
            for ($batch = 0; $batch < 20; $batch++) {
                $deleted = (int)TaskLogs::where('addtime', '<', $cutoff)
                    ->limit($batchSize)
                    ->delete();
                if ($deleted < $batchSize) {
                    break;
                }
            }
            @touch($stamp);
        } catch (Throwable $exception) {
            // Pruning failed: leave the stamp untouched so the next scheduler
            // run retries instead of waiting another full day. The Daka state
            // sweep below runs on its own gate for the same reason.
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Daily sweep of orphaned NetEase Daka state files. This runs on its own
     * 24-hour gate, separate from `TASK_LOG_RETENTION_DAYS`: disabling task
     * log retention must not also disable state file cleanup, and a failed
     * log prune must not postpone the sweep by a day.
     */
    private function pruneDakaStateFilesIfDue(): void
    {
        $stamp = runtime_path() . 'daka-state-prune.stamp';
        clearstatcache(true, $stamp);
        if (is_file($stamp) && (int)filemtime($stamp) > time() - 86400) {
            return;
        }

        $lock = @fopen(runtime_path() . 'daka-state-prune.lock', 'c+');
        if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return;
        }

        try {
            clearstatcache(true, $stamp);
            if (is_file($stamp) && (int)filemtime($stamp) > time() - 86400) {
                return;
            }

            if ($this->pruneDakaStateFiles()) {
                @touch($stamp);
            }
        } catch (Throwable $exception) {
            // Failed sweeps retry on the next scheduler run.
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The daily NetEase task keeps two JSON files per account under
     * `runtime/netease-daka/`. Nothing removed them when an account went away,
     * so the directory grew without bound.
     *
     * Returns false when the sweep had to fail closed (the account list was
     * unreadable): the caller must not stamp its gate, or the failed sweep
     * would be postponed by a full day.
     */
    private function pruneDakaStateFiles(): bool
    {
        $directory = rtrim(runtime_path(), '/\\') . DIRECTORY_SEPARATOR . 'netease-daka';
        if (!is_dir($directory)) {
            return true;
        }

        // A state file can be older than the retention window while its
        // account is still active (for example, a user may pause a schedule
        // for a few months). Resolve the live account IDs first and fail
        // closed if the database cannot be read; age alone is not proof that a
        // state file is orphaned.
        $activeHashes = $this->activeDakaStateHashes();
        if ($activeHashes === null) {
            return false;
        }

        $retentionDays = $this->envInt('DAKA_STATE_RETENTION_DAYS', 30, 1, 3650);
        $cutoff = time() - ($retentionDays * 86400);
        // Only the state files created by the NetEase task belong here. The
        // directory is runtime-writable, so a broad `*.*` glob could remove
        // an unrelated operator file or a future cache artifact.
        $entries = @scandir($directory) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..'
                || preg_match(
                    '/^[a-f0-9]{64}(?:\.daily\.json|\.json|\.seeded)$/i',
                    $entry
                ) !== 1) {
                continue;
            }
            $hash = substr($entry, 0, 64);
            if (isset($activeHashes[$hash])) {
                continue;
            }
            $file = $directory . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $file);
            if (is_file($file) && (int)@filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }

        return true;
    }

    /**
     * Return the hashes used by live NetEase account state files.
     *
     * Both the legacy row-level user_id and the ID inside the serialized
     * account payload are retained: old rows occasionally have one field
     * populated differently from the other. A null return means the query was
     * unavailable and tells the caller not to delete anything.
     *
     * @return array<string,true>|null
     */
    private function activeDakaStateHashes(): ?array
    {
        try {
            // Only live accounts keep their state files: an invalidated
            // account (`state` 0) can no longer produce new state, so its
            // files age out through the normal retention window.
            $accounts = Accounts::where('type', 'netease')
                ->where('state', 1)
                ->field('user_id,data')
                ->select();
        } catch (Throwable $exception) {
            return null;
        }

        if ($accounts === false || !is_iterable($accounts)) {
            return null;
        }

        $hashes = [];
        foreach ($accounts as $account) {
            $rowUserId = trim((string)($account['user_id'] ?? ''));
            if ($rowUserId !== '') {
                $hashes[hash('sha256', $rowUserId)] = true;
            }

            $accountData = function_exists('safe_unserialize_array')
                ? safe_unserialize_array((string)($account['data'] ?? ''))
                : [];
            $payloadUserId = trim((string)($accountData['user_id'] ?? ''));
            if ($payloadUserId !== '') {
                $hashes[hash('sha256', $payloadUserId)] = true;
            }
        }

        return $hashes;
    }

    private function envInt(string $name, int $default, int $minimum, int $maximum): int
    {
        $value = getenv($name);
        if ($value === false || $value === '' || filter_var($value, FILTER_VALIDATE_INT) === false) {
            return max($minimum, min($maximum, $default));
        }

        return max($minimum, min($maximum, (int)$value));
    }

    private function writeLog(string $type, string $userId, string $task, string $message, string $status = '失败'): void
    {
        if ($type === '' || $userId === '' || !self::shouldReportTaskStatus($type, $task, $status)) {
            return;
        }

        try {
            TaskLogs::operateExecuteLog($type, $userId, $task ?: '系统提示', "[{$status}] " . $message);
        } catch (Throwable $exception) {
            // A log write failure must not cause the external task to run twice.
        }
    }
}
