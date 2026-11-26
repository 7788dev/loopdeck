<?php

declare(strict_types=1);

namespace epic;

/**
 * Minimal client for Epic's public free-games catalog endpoint.
 *
 * The store endpoint is frequently unreachable from mainland networks. Pages
 * must therefore only read the local snapshot; upstream refreshes happen from
 * the async endpoint (and scheduled notifications) behind a short retry
 * budget. A stale snapshot is always preferable to blocking a page request.
 */
class Epic
{
    private const CATALOG_URL = 'https://store-site-backend-static-ipv4.ak.epicgames.com/freeGamesPromotions';

    private const CACHE_KEY = 'epic_weekly_free_games_v3';
    private const LEGACY_CACHE_KEY = 'epic_weekly_free_games_v2';
    private const REFRESH_LOCK_KEY = 'epic_weekly_free_games_refreshing';
    private const RETRY_KEY = 'epic_weekly_free_games_retry';

    private const FRESH_SECONDS = 3600;
    private const EMPTY_FRESH_SECONDS = 600;
    private const RETAIN_SECONDS = 604800;
    private const RETRY_SECONDS = 60;
    private const LOCK_SECONDS = 30;

    public function getWeeklyFreeGames(): array
    {
        $cached = $this->cachedPayload();
        if ($cached !== null && $this->isFresh($cached)) {
            return $cached['games'];
        }

        $result = $this->refreshCatalog();
        // Notifications must never present last week's games as this week's.
        return !empty($result['refreshed']) ? $result['games'] : [];
    }

    /**
     * Last known catalog without contacting Epic.
     */
    public function cachedPayload(): ?array
    {
        $cached = \think\facade\Cache::get(self::CACHE_KEY);
        if (is_array($cached) && isset($cached['games']) && is_array($cached['games'])) {
            return [
                'games' => array_values($cached['games']),
                'fetched_at' => (int)($cached['fetched_at'] ?? 0),
            ];
        }

        // Older releases stored the bare list under v2. Keep it as a stale
        // snapshot so existing installations render cards while refreshing.
        $legacy = \think\facade\Cache::get(self::LEGACY_CACHE_KEY);
        if (is_array($legacy)) {
            return ['games' => array_values($legacy), 'fetched_at' => 0];
        }

        return null;
    }

    public function isFresh(array $payload, ?int $now = null): bool
    {
        $fetchedAt = (int)($payload['fetched_at'] ?? 0);
        if ($fetchedAt <= 0) {
            return false;
        }

        $now ??= time();
        $ttl = empty($payload['games']) ? self::EMPTY_FRESH_SECONDS : self::FRESH_SECONDS;
        return $now - $fetchedAt < $ttl;
    }

    /**
     * Refresh the catalog at most once per lock window.
     *
     * A failed upstream request returns the previous snapshot plus an error
     * description, so page rendering can keep showing local data.
     */
    public function refreshCatalog(bool $force = false): array
    {
        $cached = $this->cachedPayload() ?? ['games' => [], 'fetched_at' => 0];
        if (!$force && $this->isFresh($cached)) {
            return $this->result($cached['games'], $cached['fetched_at'], false, false, '', true);
        }

        $retryAt = (int)\think\facade\Cache::get(self::RETRY_KEY);
        if (!$force && $retryAt > time()) {
            return $this->result($cached['games'], $cached['fetched_at'], true, false,
                '无法连接 Epic 商店，请稍后重试', false);
        }

        if (\think\facade\Cache::get(self::REFRESH_LOCK_KEY)) {
            return $this->result($cached['games'], $cached['fetched_at'], true, true, '', false);
        }

        \think\facade\Cache::set(self::REFRESH_LOCK_KEY, 1, self::LOCK_SECONDS);
        try {
            $games = $this->fetchWeeklyFreeGames();
            if ($games === null) {
                \think\facade\Cache::set(self::RETRY_KEY, time() + self::RETRY_SECONDS, self::RETRY_SECONDS);
                return $this->result($cached['games'], $cached['fetched_at'], true, false,
                    '无法连接 Epic 商店，请稍后重试', false);
            }

            \think\facade\Cache::delete(self::RETRY_KEY);
            $fetchedAt = time();
            \think\facade\Cache::set(self::CACHE_KEY, ['games' => $games, 'fetched_at' => $fetchedAt], self::RETAIN_SECONDS);
            return $this->result($games, $fetchedAt, false, false, '', true);
        } catch (\Throwable $exception) {
            \think\facade\Cache::set(self::RETRY_KEY, time() + self::RETRY_SECONDS, self::RETRY_SECONDS);
            return $this->result($cached['games'], $cached['fetched_at'], true, false,
                '无法连接 Epic 商店，请稍后重试', false);
        } finally {
            \think\facade\Cache::delete(self::REFRESH_LOCK_KEY);
        }
    }

    private function result(array $games, int $fetchedAt, bool $stale, bool $refreshing, string $error, bool $refreshed): array
    {
        return [
            'games' => array_values($games),
            'fetched_at' => $fetchedAt,
            'stale' => $stale,
            'refreshing' => $refreshing,
            'error' => $error,
            'refreshed' => $refreshed,
        ];
    }

    private function fetchWeeklyFreeGames(): ?array
    {
        $payload = $this->curl('GET', self::CATALOG_URL, [
            'locale' => 'zh-CN',
            'country' => 'CN',
            'allowCountries' => 'CN',
        ]);
        if (!empty($payload['errors']) || !is_array($payload['data']['Catalog']['searchStore']['elements'] ?? null)) {
            return null;
        }

        return $this->parseCatalog($payload);
    }

    public function parseCatalog(array $payload, ?int $now = null): array
    {
        $elements = $payload['data']['Catalog']['searchStore']['elements'] ?? [];
        if (!is_array($elements)) {
            return [];
        }

        $now ??= time();
        $current = [];
        $upcoming = [];
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $offers = $element['promotions']['promotionalOffers'] ?? [];
            $futureOffers = $element['promotions']['upcomingPromotionalOffers'] ?? [];
            $active = $this->freeOffer(is_array($offers) ? $offers : [], $now, true);
            $future = $this->freeOffer(is_array($futureOffers) ? $futureOffers : [], $now, false);
            if ($active !== []) {
                $current[] = $this->normaliseGame($element, $active, $now, true);
            } elseif ($future !== []) {
                $upcoming[] = $this->normaliseGame($element, $future, $now, false);
            }
        }

        return array_merge($current, $upcoming);
    }

    public function curl(
        string $method,
        string $url,
        array $params = [],
        string $cookie = '',
        array $headers = [],
        bool $json = true
    ) {
        return $this->request($method, $url, $params, $cookie, $headers, $json);
    }

    private function request(
        string $method,
        string $url,
        array $params = [],
        string $cookie = '',
        array $headers = [],
        bool $decodeJson = true
    ) {
        $method = strtoupper($method);
        if ($method === 'GET' && $params) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            // Keep the async refresh short: a dead route should fail well
            // before the page's request budget is exhausted.
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'LoopDeck/clean EpicCatalogClient',
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        ]);
        if ($cookie !== '') {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        }
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body) || $status < 200 || $status >= 300) {
            return $decodeJson ? null : '';
        }
        if (!$decodeJson) {
            return $body;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function freeOffer(array $groups, int $now, bool $mustBeActive): array
    {
        foreach ($groups as $group) {
            foreach (($group['promotionalOffers'] ?? []) as $offer) {
                if ((int)($offer['discountSetting']['discountPercentage'] ?? -1) !== 0) {
                    continue;
                }
                $start = strtotime((string)($offer['startDate'] ?? ''));
                $end = strtotime((string)($offer['endDate'] ?? ''));
                if ($start !== false && $end !== false && $end > $start
                    && ($mustBeActive ? ($start <= $now && $end > $now) : ($start > $now))) {
                    return $offer;
                }
            }
        }
        return [];
    }

    private function normaliseGame(array $element, array $promotion, int $now, bool $available): array
    {
        $image = '';
        foreach (($element['keyImages'] ?? []) as $item) {
            if (in_array($item['type'] ?? '', ['OfferImageWide', 'DieselStoreFrontWide', 'Thumbnail'], true)) {
                $image = (string)($item['url'] ?? '');
                if ($image !== '') {
                    break;
                }
            }
        }

        $slug = (string)($element['productSlug'] ?? '');
        if ($slug === '' || $slug === '[]') {
            $slug = (string)($element['urlSlug'] ?? '');
        }
        $mapping = $element['catalogNs']['mappings'][0]['pageSlug'] ?? '';
        if ($mapping !== '') {
            $slug = (string)$mapping;
        }

        $endAt = (int)strtotime((string)$promotion['endDate']);
        $leftDay = max(0, (int)ceil(($endAt - $now) / 86400));
        $originalPrice = (string)(
            $element['price']['totalPrice']['fmtPrice']['originalPrice']
            ?? $element['price']['totalPrice']['originalPrice']
            ?? ''
        );

        return [
            'title' => (string)($element['title'] ?? 'Epic 免费游戏'),
            'description' => (string)($element['description'] ?? ''),
            'image' => preg_match('#\Ahttps?://#i', $image) && filter_var($image, FILTER_VALIDATE_URL) ? $image : '',
            'leftDay' => $leftDay,
            'available' => $available,
            'start_at' => (int)strtotime((string)$promotion['startDate']),
            'end_at' => $endAt,
            'originalPrice' => $originalPrice,
            'productUrl' => $slug !== ''
                ? 'https://store.epicgames.com/zh-CN/p/' . rawurlencode($slug)
                : 'https://store.epicgames.com/zh-CN/free-games',
        ];
    }
}
