<?php

declare(strict_types=1);

namespace app\service;

use app\index\model\Accounts;
use netease\Netease;
use think\facade\Cache;

final class NeteaseAccountSummary
{
    public static function cached(Accounts $account): ?array
    {
        return Cache::get(self::key($account));
    }

    public static function load(Accounts $account, Netease $client): array
    {
        return Cache::remember(self::key($account), static function () use ($client): array {
            $info = $client->getMusicUserInfo();
            if (!is_array($info)) {
                return [];
            }
            $count = static function (string $field) use ($info): ?int {
                $value = $info[$field] ?? null;
                if (!is_int($value) && !is_string($value)) {
                    return null;
                }
                $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                return $number === false ? null : $number;
            };
            $remaining = static function (string $next, string $current) use ($count): ?int {
                $target = $count($next);
                $value = $count($current);
                return $target !== null && $value !== null ? max(0, $target - $value) : null;
            };
            return [
                'listenSongs' => $count('listenSongs'),
                'level_now' => $count('level'),
                'loginnum' => $remaining('nextLoginCount', 'nowLoginCount'),
                'listennum' => $remaining('nextPlayCount', 'nowPlayCount'),
                'signature' => is_string($info['profile']['signature'] ?? null) ? $info['profile']['signature'] : '',
            ];
        }, 60);
    }

    private static function key(Accounts $account): string
    {
        // Rebinding an account also invalidates its display snapshot.
        return 'netease_account_summary_' . hash('sha256', implode("\0", [
            $account['uid'], $account['id'], $account['user_id'], $account['data'],
        ]));
    }
}
