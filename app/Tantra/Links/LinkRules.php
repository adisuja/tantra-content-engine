<?php

declare(strict_types=1);

namespace App\Tantra\Links;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * tantra: the link rule for content (card 29 context). Pure functions, no I/O.
 *
 * Every link in a piece becomes a CRM short link for that piece, person,
 * platform and placement, with utm_source=<platform>, utm_medium=<post |
 * comment | carousel | giveaway>, utm_campaign=content and
 * utm_content=<code>, where the code is <initials>-<topic word><n>, at most 10 characters. A link in a
 * LinkedIn post body that shows a preview card keeps the full jointantra.com
 * UTM link instead, until the CRM can preview its short links.
 */
final class LinkRules
{
    /** Finds http(s) links and bare links to the domains we always track. */
    public const URL_PATTERN = '~(?:https?://|(?<![\w@./-])(?=(?:www\.)?(?:jointantra\.com|webinar\.sellwithtantra\.com|growthclub\.org)\b))[^\s<>"\'\]\)]+~i';

    public const MEDIUMS = ['post', 'comment', 'carousel', 'giveaway'];

    /** Codes and utm_content values the profile links already use (card 29). */
    private const RESERVED_SUFFIXES = ['fw', 'fc', 'ww', 'wc', 'aw', 'ac', 'rw', 'rc', 'btn',
        'featured-workshop', 'featured-consultation', 'website-workshop', 'website-consultation',
        'about-workshop', 'about-consultation', 'role-workshop', 'role-consultation'];

    private const STOP_WORDS = ['a', 'an', 'the', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'from', 'with', 'by',
        'vs', 'your', 'you', 'our', 'we', 'my', 'i', 'me', 'is', 'are', 'every', 'one', 'what', 'how', 'why', 'that', 'this', 'it', 'at', 'after'];

    /** Platform as the CRM channel and utm_source: every LinkedIn variant is linkedin, every Instagram variant instagram. */
    public static function platform(string $platform): string
    {
        $p = strtolower($platform);

        return match (true) {
            str_contains($p, 'linkedin') => 'linkedin',
            str_contains($p, 'instagram') => 'instagram',
            str_contains($p, 'facebook') => 'facebook',
            $p === 'twitter' => 'x',
            str_starts_with($p, 'youtube') => 'youtube',
            default => $p,
        };
    }

    /** Short platform tag for codes; LinkedIn, the home platform, has none. */
    public static function platformTag(string $platform): string
    {
        return match (self::platform($platform)) {
            'linkedin' => '',
            'facebook' => 'fb',
            'instagram' => 'ig',
            'youtube' => 'yt',
            'tiktok' => 'tt',
            'threads' => 'th',
            'pinterest' => 'pin',
            'bluesky' => 'bsky',
            'mastodon' => 'mast',
            default => Str::limit(self::platform($platform), 4, ''),
        };
    }

    /** @return list<string> */
    public static function urls(string $text): array
    {
        preg_match_all(self::URL_PATTERN, $text, $m);

        return array_values(array_map(fn (string $u): string => self::trimUrl($u), $m[0]));
    }

    /**
     * Puts $new where the whole link $old stands: not inside a longer link, an
     * email address or a subdomain, and with sentence punctuation after it kept.
     */
    public static function replace(string $text, string $old, string $new): string
    {
        $pattern = '~(?<![\w@./-])'.preg_quote($old, '~').'(?=$|[\s<>"\'\]\)]|[.,;:!?…]+(?:$|[\s<>"\'\]\)]))~u';

        return preg_replace($pattern, addcslashes($new, '\\$'), $text) ?? $text;
    }

    /** Drops sentence punctuation stuck to the end of a link. */
    public static function trimUrl(string $url): string
    {
        return rtrim($url, '.,;:!?…');
    }

    public static function host(string $url): string
    {
        $withScheme = preg_match('~^https?://~i', $url) ? $url : 'https://'.$url;

        return strtolower((string) parse_url($withScheme, PHP_URL_HOST));
    }

    /** Whether a link is one we rewrite: anything not already tracked, and not the app's own or a LinkedIn profile link. */
    public static function needsTracking(string $url, callable $isOurFullLink): bool
    {
        $host = self::host($url);
        if ($host === '' || in_array($host, self::shortHosts(), true)) {
            return false;
        }
        // A media or app link the Engine itself hosts is never content.
        if (str_ends_with($host, '.usetantra.com') && $host !== 'crm.usetantra.com') {
            return false;
        }

        // A full jointantra.com UTM link we wrote for a LinkedIn preview card is already tracked.
        return ! (self::isOrganic($url) && $isOurFullLink(self::query($url)['utm_content'] ?? null));
    }

    /** @var list<string> Short link hosts seen in this process (a CRM answer), on top of the config and the saved links. */
    private static array $learnedHosts = [];

    /**
     * Every host that is already a short link: the configured ones, any host the CRM returned in a short_url
     * (remembered now and read back from the saved links), so a CRM short link is never wrapped twice.
     *
     * @return list<string>
     */
    public static function shortHosts(): array
    {
        $saved = [];
        try {
            $saved = Cache::remember('tantra:links:short-hosts', 600, fn (): array => TrackedLink::query()
                ->whereNotNull('short_url')->where('shortened', true)->distinct()->limit(50)->pluck('short_url')
                ->map(fn (string $u): string => self::host($u))->filter()->unique()->values()->all());
        } catch (\Throwable) {
            // no database (pure use): the configured hosts are enough
        }

        return array_values(array_unique([
            ...array_map('strtolower', (array) self::config('skip_hosts', [])),
            ...array_map('strtolower', (array) self::config('short_hosts', [])),
            ...$saved,
            ...self::$learnedHosts,
        ]));
    }

    /** Remembers the host of a short_url the CRM just returned. */
    public static function learnShortHost(string $shortUrl): void
    {
        $host = self::host($shortUrl);
        if ($host !== '' && ! in_array($host, self::$learnedHosts, true)) {
            self::$learnedHosts[] = $host;
            Cache::forget('tantra:links:short-hosts');
        }
    }

    public static function isOrganic(string $url): bool
    {
        return in_array(self::host($url), self::config('organic_hosts', []), true);
    }

    /**
     * Where the short link sends people: organic hosts and the retired brand go to
     * jointantra.com (same path), with old UTMs dropped because the CRM sets them.
     */
    public static function destination(string $url): string
    {
        $withScheme = preg_match('~^https?://~i', $url) ? $url : 'https://'.$url;
        $host = self::host($withScheme);
        $parts = parse_url($withScheme) ?: [];
        $query = array_filter(self::query($withScheme), fn (string $k): bool => ! str_starts_with(strtolower($k), 'utm_'), ARRAY_FILTER_USE_KEY);
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        if (in_array($host, self::config('retired_hosts', []), true)) {
            return (string) self::config('organic', 'https://jointantra.com/');
        }

        $base = in_array($host, self::config('organic_hosts', []), true)
            ? rtrim((string) self::config('organic', 'https://jointantra.com/'), '/')
            : 'https://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = $parts['path'] ?? '/';

        return $base.($path === '' ? '/' : $path).($query !== [] ? '?'.http_build_query($query) : '').$fragment;
    }

    /** @return array<string, string> */
    public static function query(string $url): array
    {
        $withScheme = preg_match('~^https?://~i', $url) ? $url : 'https://'.$url;
        parse_str((string) parse_url($withScheme, PHP_URL_QUERY), $q);

        return array_map(fn (mixed $v): string => is_array($v) ? (string) reset($v) : (string) $v, $q);
    }

    /** A readable slug of the piece: up to three meaningful words, at most 20 characters. */
    public static function slug(string $name): string
    {
        $words = array_values(array_filter(
            explode('-', Str::slug(Str::ascii($name))),
            fn (string $w): bool => $w !== '' && ! in_array($w, self::STOP_WORDS, true),
        ));
        $slug = '';
        foreach (array_slice($words, 0, 3) as $w) {
            $next = $slug === '' ? $w : $slug.'-'.$w;
            if (strlen($next) > 20) {
                break;
            }
            $slug = $next;
        }

        return $slug !== '' ? $slug : 'piece';
    }

    /** Longest short code: the CRM shows it in the link, so it stays tiny and branded. */
    public const CODE_MAX = 10;

    /**
     * <author initials>-<one topic word><n>, at most 10 characters, lowercase, e.g. nj-workshop or nj-works2.
     * $n > 1 adds a counter for a code already taken (the word gets shorter so the whole code stays within 10).
     * Never one of the profile codes; a random 6 character code when the piece gives nothing usable.
     * $placement, $medium and $platform no longer shape the code (the CRM keeps them on the link).
     */
    public static function code(string $memberKey, string $pieceName, string $platform, string $placement, string $medium, int $n = 1): string
    {
        $initials = self::initials($memberKey);
        $word = self::topicWord($pieceName);
        // Counters 2 to 9 are the readable retries; past that (or with no usable word) a random code.
        if ($word === '' || $n > 9) {
            return self::randomCode($memberKey.'|'.$pieceName.'|'.$placement.'|'.$platform.'|'.$n);
        }
        $counter = $n > 1 ? (string) $n : '';
        $room = self::CODE_MAX - strlen($initials) - 1 - strlen($counter);
        $word = substr($word, 0, max(1, $room));
        if (in_array($word.$counter, self::RESERVED_SUFFIXES, true)) {
            $word = substr($word, 0, max(1, $room - 1)).'x';
        }

        return $initials.'-'.$word.$counter;
    }

    /** Two or three lowercase letters for the author: the initials of a multi-word key, a configured pair, else the first two letters. */
    public static function initials(string $memberKey): string
    {
        $key = Str::slug($memberKey) ?: 'team';
        $configured = strtolower((string) (self::config('author_initials', [])[$key] ?? ''));
        if (preg_match('/^[a-z0-9]{2,3}$/', $configured) === 1) {
            return $configured;
        }
        $words = array_values(array_filter(explode('-', $key), fn (string $w): bool => $w !== ''));
        if (count($words) >= 2) {
            return substr(implode('', array_map(fn (string $w): string => $w[0], $words)), 0, 3);
        }

        return substr(preg_replace('/[^a-z0-9]/', '', $key) ?? '', 0, 2) ?: 'tm';
    }

    /** The first meaningful word of a piece name, letters and digits only. */
    public static function topicWord(string $pieceName): string
    {
        foreach (explode('-', Str::slug(Str::ascii($pieceName))) as $w) {
            if (strlen($w) >= 2 && ! in_array($w, self::STOP_WORDS, true)) {
                return $w;
            }
        }

        return '';
    }

    private static function randomCode(string $seed): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < 6; $i++) {
            $out .= $alphabet[random_int(0, 35)];
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function utm(string $platform, string $medium, string $code): array
    {
        return [
            'utm_source' => self::platform($platform),
            'utm_medium' => $medium,
            'utm_campaign' => (string) self::config('utm_campaign', 'content'),
            'utm_content' => $code,
        ];
    }

    /** The full jointantra.com UTM link, for a LinkedIn post body that needs its preview card. */
    public static function fullLink(string $destination, array $utm): string
    {
        $sep = str_contains($destination, '?') ? '&' : '?';
        [$base, $fragment] = array_pad(explode('#', $destination, 2), 2, null);

        return $base.$sep.http_build_query($utm).($fragment !== null ? '#'.$fragment : '');
    }

    /**
     * Whether this placement keeps the full link: a link in the body of a LinkedIn
     * post whose first link shows a preview card. Only the first body link
     * makes the card, so only it is kept long.
     */
    public static function keepsFullLink(string $platform, string $placement, bool $previewCard, bool $firstLinkInText, string $destination): bool
    {
        return self::platform($platform) === 'linkedin'
            && $placement === 'post'
            && $previewCard
            && $firstLinkInText
            && self::isOrganic($destination);
    }

    private static function config(string $key, mixed $default = null): mixed
    {
        return config('tantra.crm.links.'.$key, $default);
    }
}
