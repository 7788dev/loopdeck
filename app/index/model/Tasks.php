<?php
declare (strict_types = 1);

namespace app\index\model;

use app\service\BilibiliTaskExecutor;
use think\db\Query;
use think\Model;

class Tasks extends Model
{
    private const BUILTIN_TASKS = [

        'anyrouter' => [
            [
                'type' => 'anyrouter',
                'name' => '每日签到',
                'describe' => '使用访问令牌完成 AnyRouter 每日签到',
                'icon' => 'fa fa-calendar-check-o',
                'execute_name' => 'sign_in',
                'execute_url' => null,
                'execute_rate' => '86400',
                'more' => 0,
                'state' => 1,
                'vip' => 1,
                'time' => '2026-12-03 00:00:00',
                'order' => 1,
            ],
        ],
        'agentrouter' => [
            [
                'type' => 'agentrouter',
                'name' => '每日签到',
                'describe' => '重新登录并退出完成 AgentRouter 每日签到',
                'icon' => 'fa fa-sign-in',
                'execute_name' => 'sign_in',
                'execute_url' => null,
                'execute_rate' => '86400',
                'more' => 0,
                'state' => 1,
                'vip' => 1,
                'time' => '2026-11-16 00:00:00',
                'order' => 1,
            ],
        ],
        'netease' => [
            [
                'type' => 'netease',
                'name' => 'VIP成长任务',
                'describe' => '黑胶乐签、VIP听歌与成长值领取',
                'icon' => 'si si-diamond',
                'execute_name' => 'vip_growth_task',
                'execute_url' => null,
                'execute_rate' => '86400',
                'more' => 0,
                'state' => 1,
                'vip' => 0,
                'time' => '2026-07-31 00:00:00',
                'order' => 7,
            ],
        ],
        'bilibili' => [
            [
                'type' => 'bilibili',
                'name' => '每日经验任务',
                'describe' => '核验登录、观看与投币基础经验，等待到账时自动复查',
                'icon' => 'si si-graduation',
                'execute_name' => 'dailyexperience',
                'execute_url' => null,
                'execute_rate' => '86400',
                'more' => 0,
                'state' => 1,
                'vip' => 0,
                'time' => '2026-08-02 00:00:00',
                'order' => 2,
            ],
            [
                'type' => 'bilibili',
                'name' => '大会员每日经验',
                'describe' => '按官方协议领取大会员每日经验，非大会员安全跳过',
                'icon' => 'si si-diamond',
                'execute_name' => 'vipexperience',
                'execute_url' => null,
                'execute_rate' => '86400',
                'more' => 0,
                'state' => 1,
                'vip' => 0,
                'time' => '2026-08-02 00:00:00',
                'order' => 3,
            ],
            [
                'type' => 'bilibili',
                'name' => '大会员积分任务',
                'describe' => '积分签到与可领取福利，积分用于兑换权益，不计入等级经验',
                'icon' => 'si si-present',
                'execute_name' => 'vippoints',
                'execute_url' => null,
                'execute_rate' => '86400',
                'more' => 0,
                'state' => 1,
                'vip' => 0,
                'time' => '2026-11-11 00:00:00',
                'order' => 5,
            ],
        ],
    ];

    private static $builtinTasksSynced = [];

    /**
     * getTaskList
     * @param null $type
     * @return Tasks[]|array|false|\think\Collection
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author BadCen
     */
    public static function getTaskList($type = null)
    {
        if ($result = self::visibleQuery((string)$type)->where('state', '=', 1)->order('order asc')->select()) {
            return $result;
        }
        return false;
    }

    /**
     * Shared catalog for user and administrator task lists. Retirement is
     * independent of a supported task's administrator-controlled state.
     */
    public static function visibleQuery(?string $type = null): Query
    {
        foreach ($type === null ? array_keys(self::BUILTIN_TASKS) : [$type] as $platform) {
            self::ensureBuiltinTasks($platform);
        }
        $query = (new static())
            ->whereNotIn('type', ['douyin', 'iqiyi', 'tieba', 'mihoyo', 'sport', 'heybox'])
            ->where(static function (Query $query): void {
                $query->where('type', '<>', 'bilibili')
                    ->whereOr(static function (Query $bilibili): void {
                        $bilibili->where('type', 'bilibili')
                            ->whereIn('execute_name', BilibiliTaskExecutor::executableTasks());
                    });
            });
        return $type === null ? $query : $query->where('type', '=', $type);
    }

    private static function ensureBuiltinTasks($type): void
    {
        $type = (string)$type;
        if (!isset(self::BUILTIN_TASKS[$type]) || isset(self::$builtinTasksSynced[$type])) {
            return;
        }

        $existing = [];
        $rows = (new static())
            ->where('type', '=', $type)
            ->whereIn('execute_name', array_column(self::BUILTIN_TASKS[$type], 'execute_name'))
            ->select();
        foreach ($rows as $row) {
            $existing[(string)$row['execute_name']] = $row;
        }

        foreach (self::BUILTIN_TASKS[$type] as $task) {
            $exists = $existing[$task['execute_name']] ?? null;
            if ($exists) {
                // Existing installations already have these rows, so an
                // insert-only sync would leave the retired-share wording
                // stale forever.  Keep administrator customisations intact
                // except for the known legacy descriptions that this release
                // deliberately replaces.
                $description = (string)($exists['describe'] ?? '');
                $legacyDailyExperience = [
                    '登录、观看、投币经验状态与经验日志核验（分享功能已下架）',
                    '登录、观看、分享、投币经验状态与经验日志核验',
                    '登录、观看、分享、投币经验状态与经验日志核验（分享功能已下架）',
                ];
                $shouldSyncDescription = $task['execute_name'] === 'shareaid'
                    || ($task['execute_name'] === 'dailyexperience'
                        && in_array($description, $legacyDailyExperience, true));
                if ($shouldSyncDescription && $description !== $task['describe']) {
                    (new static())
                        ->where('type', '=', $task['type'])
                        ->where('execute_name', '=', $task['execute_name'])
                        ->update(['describe' => $task['describe']]);
                }
                continue;
            }
            try {
                (new static())->insert($task);
            } catch (\Throwable $exception) {
                $exists = (new static())
                    ->where('type', '=', $task['type'])
                    ->where('execute_name', '=', $task['execute_name'])
                    ->find();
                if (!$exists) {
                    throw $exception;
                }
            }
        }

        self::$builtinTasksSynced[$type] = true;
    }

    public static function checkTaskPower($name, $type = '')
    {
        $self = new static();
        $query = $self->where('execute_name', '=', $name)->where('type', '=', $type)->find();
        if ($query['vip'] == 1) {
            return true;
        }
        return false;
    }

}
