<?php

declare(strict_types=1);

namespace App\Ai\Tools;

/**
 * Per-tool entity projections (ADR-0024 §43) — the shapes the dashboard
 * already renders: {label, url?, thumbnail?} (see AssistantBlocks.vue and
 * the chat-features fixtures). Tools without a projection render name-only
 * rows (ENG-548), which is correct for tabular/text results like GA4.
 */
final class EntityPresenters
{
    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string, url?: string, thumbnail?: string}>
     */
    /**
     * The discovery/library/reviews family: list-shaped results whose items
     * share the common id/title/url/image vocabulary the gateway patch used
     * to project. Tabular/config tools (GA4, ads reporting, sheets, …) are
     * deliberately absent — they render name-only rows.
     */
    private const GENERIC_LIST_TOOLS = [
        'google-ad-library', 'linkedin-ad-library', 'tiktok-ad-library', 'pinterest-ad-library',
        'tiktok-discovery', 'instagram-discovery', 'youtube-discovery', 'threads-discovery',
        'pinterest-discovery', 'shop-app-discovery', 'amazon-discovery', 'account-discovery',
        'social-profile-posts', 'reel-analyzer',
        'trustpilot-reviews', 'appstore-reviews', 'judgeme',
        'reddit-search', 'quora-search', 'evidence', 'assets',
    ];

    /**
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    public static function for(string $toolName, array $result): array
    {
        return match (true) {
            $toolName === 'meta-ad-library' => self::ads($result),
            $toolName === 'image-gen' => self::images($result),
            $toolName === 'creator-sourcing' => self::creatorSourcing($result),
            in_array($toolName, self::GENERIC_LIST_TOOLS, true) => self::generic($result),
            default => [],
        };
    }

    /**
     * creator-sourcing renders as its own collapsible chat block. `find_creators`
     * returns a ranked shortlist → one `type=creator` entity per creator carrying
     * the profile link + avatar, which the chat draws as a clickable profile
     * circle (avatar → monogram fallback). The list-less actions
     * (`audience_geography` / `profile_brief`) return no roster, so they collapse
     * to a single `type=note` summary line instead.
     *
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private static function creatorSourcing(array $result): array
    {
        // find_creators: the ranked shortlist → profile circles.
        $creators = $result['creators'] ?? null;
        if (is_array($creators) && array_is_list($creators)) {
            $entities = [];
            foreach ($creators as $creator) {
                if (! is_array($creator)) {
                    continue;
                }
                $handle = self::firstString($creator, ['handle']);
                if ($handle === null) {
                    continue;
                }
                $entity = ['type' => 'creator', 'label' => '@'.ltrim($handle, '@')];
                if (($url = self::firstString($creator, ['profile_url'])) !== null) {
                    $entity['url'] = $url;
                }
                if (($avatar = self::firstString($creator, ['avatar'])) !== null) {
                    $entity['thumbnail'] = $avatar;
                }
                $entities[] = $entity;
            }

            return $entities;
        }

        // audience_geography: the follower country split → a top-countries line.
        if (is_array($result['top_countries'] ?? null)) {
            $parts = [];
            foreach (array_slice($result['top_countries'], 0, 4) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $code = self::firstString($row, ['country_code', 'country']);
                $share = $row['share_pct'] ?? null;
                if ($code !== null && is_numeric($share)) {
                    $parts[] = strtoupper($code).' '.self::percent((float) $share);
                }
            }

            return $parts === [] ? [] : [['type' => 'note', 'label' => implode('  ·  ', $parts)]];
        }

        // profile_brief: the one-call fit bundle → the target-market overlap.
        if (array_key_exists('audience_geo_match', $result) || array_key_exists('recent_posts', $result)) {
            $match = $result['audience_geo_match'] ?? null;
            if (is_array($match) && is_numeric($match['match_pct'] ?? null)) {
                return [['type' => 'note', 'label' => 'Target-market match: '.self::percent((float) $match['match_pct'])]];
            }
            $note = self::firstString($result, ['note']);

            return $note === null ? [] : [['type' => 'note', 'label' => mb_substr($note, 0, 200)]];
        }

        return [];
    }

    /** Render a percentage with no trailing zeros: 40.0 → "40%", 12.5 → "12.5%". */
    private static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
    }

    /**
     * Generic list projection: the first list-of-objects value in the result,
     * mapped through the common key vocabulary.
     *
     * @param  array<string, mixed>  $result
     * @return list<array{label: string, url?: string, thumbnail?: string}>
     */
    private static function generic(array $result): array
    {
        $items = null;
        foreach ($result as $value) {
            if (is_array($value) && $value !== [] && array_is_list($value) && is_array($value[0])) {
                $items = $value;
                break;
            }
        }
        if ($items === null) {
            return [];
        }

        $entities = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $label = self::firstString($item, ['title', 'name', 'headline', 'page_name', 'author', 'label', 'text', 'caption']);
            if ($label === null) {
                continue;
            }
            $entity = ['label' => mb_substr($label, 0, 200)];
            if (($url = self::firstString($item, ['url', 'link', 'permalink', 'ad_snapshot_url'])) !== null) {
                $entity['url'] = $url;
            }
            if (($thumbnail = self::firstString($item, ['thumbnail', 'image_url', 'cover', 'image', 'avatar', 'video_preview_image_url'])) !== null) {
                $entity['thumbnail'] = $thumbnail;
            }
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $keys
     */
    private static function firstString(array $item, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $item[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Meta Ad Library results: one entity per ad — advertiser + deeplink +
     * creative thumbnail when captured.
     *
     * @param  array<string, mixed>  $result
     * @return list<array{label: string, url?: string, thumbnail?: string}>
     */
    private static function ads(array $result): array
    {
        $entities = [];
        foreach ((array) ($result['ads'] ?? $result['results'] ?? []) as $ad) {
            if (! is_array($ad)) {
                continue;
            }
            $entity = ['label' => (string) ($ad['page_name'] ?? $ad['advertiser'] ?? $ad['headline'] ?? 'Ad')];
            $url = $ad['ad_snapshot_url'] ?? $ad['url'] ?? null;
            if (is_string($url) && $url !== '') {
                $entity['url'] = $url;
            }
            $thumbnail = $ad['thumbnail'] ?? $ad['image_url'] ?? $ad['video_preview_image_url'] ?? null;
            if (is_string($thumbnail) && $thumbnail !== '') {
                $entity['thumbnail'] = $thumbnail;
            }
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * Image generation: the produced assets as thumbnail entities.
     *
     * @param  array<string, mixed>  $result
     * @return list<array{label: string, url?: string, thumbnail?: string}>
     */
    private static function images(array $result): array
    {
        $entities = [];
        foreach ((array) ($result['images'] ?? $result['assets'] ?? []) as $index => $image) {
            $url = is_array($image) ? ($image['url'] ?? null) : (is_string($image) ? $image : null);
            if (! is_string($url) || $url === '') {
                continue;
            }
            $entities[] = ['label' => 'Image '.($index + 1), 'url' => $url, 'thumbnail' => $url];
        }

        return $entities;
    }
}
