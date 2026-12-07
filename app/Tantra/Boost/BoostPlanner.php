<?php

declare(strict_types=1);

namespace App\Tantra\Boost;

use App\Enums\SocialAccount\Platform;
use App\Models\User;
use App\Tantra\Review\Models\ReviewItem;
use App\Tantra\Review\Models\WorkspaceSettings;
use Carbon\CarbonImmutable;
use Closure;

/**
 * tantra: turns a post's approved team thread into timed actions (PRD 10.5).
 *
 * Every teammate still engages on every post: no subset, no rotation, no fewer
 * actions (Adi 2026-12-08). After six accounts acted inside one tight window on
 * 30 Nov and LinkedIn restricted several, the safety comes only from timing and
 * text that look human:
 *
 * - Nothing lands in the first 10 minutes after go-live. Each account starts at
 *   its own front-weighted moment (BoostClock: median about 75 minutes, up to 36
 *   hours), so most engagement still comes in the first few hours.
 * - An account acts only from 08:00 to 22:00 in its member's timezone; a moment
 *   outside moves to the next opening with fresh jitter.
 * - Two different accounts never act within about 2.5 minutes of each other on
 *   the same post.
 * - Each commenter reacts too, sometimes before and sometimes after commenting,
 *   with a varied reaction. A second comment from the same person comes 3 to 30
 *   minutes after the first.
 * - Each reply lands 5 to 90 minutes after the comment it answers.
 * - No two accounts post the same or nearly the same text (CommentVariety).
 * - An entry whose person has no confirmed Unipile account or no consent is
 *   skipped with the reason, and so are the replies under it.
 * - On a Tantra page post the author is the page: its entries go through Zernio.
 *
 * All chance goes through one BoostRandom, so a test can seed the whole plan.
 */
final class BoostPlanner
{
    private BoostRandom $random;

    private BoostClock $clock;

    private CommentVariety $variety;

    /** @var list<array{0: string, 1: int}> who acts, at which offset */
    private array $slots = [];

    /** @var list<array{0: string, 1: string}> who posts, which text */
    private array $texts = [];

    /** @var array<string, string> */
    private array $zones = [];

    /** @param (Closure(int, int): int)|BoostRandom|null $random */
    public function __construct(Closure|BoostRandom|null $random = null, ?CommentVariety $variety = null)
    {
        $this->random = $random instanceof BoostRandom ? $random : new BoostRandom($random);
        $this->clock = new BoostClock($this->random);
        $this->variety = $variety ?? new CommentVariety($this->random);
    }

    public static function seeded(int $seed): self
    {
        return new self(BoostRandom::seeded($seed));
    }

    /** @return list<BoostAction> the actions created (queued and skipped) */
    public function plan(BoostRun $run, CarbonImmutable $start): array
    {
        $this->slots = $this->texts = $this->zones = [];
        $item = $run->item;
        $config = config('tantra.boost');

        // The thread as approved: the review owner's edits applied, removed entries left out.
        $thread = [];
        foreach ($item->thread() as $entry) {
            if (! $entry['excluded']) {
                $thread[$entry['index']] = $entry;
            }
        }
        // On a Tantra page post the page itself answers, through Zernio (Spike S6).
        $pageKey = $run->post?->platform === Platform::ZernioLinkedInPage
            ? WorkspaceSettings::query()->find($item->workspace_id)?->brand_profile_key
            : null;
        $people = $this->people($item->account_id, array_unique(array_map(fn (array $c): string => (string) ($c['by'] ?? ''), $thread)), $pageKey);

        // The author's first comment went out with the post: nobody repeats it.
        $author = $run->post?->user_id ? User::query()->find($run->post->user_id) : null;
        $authorProfile = $author ? MemberProfile::query()->find($author->id) : null;
        $authorWho = $authorProfile?->unipile_account_id ?? 'post-author';
        $firstComment = trim((string) data_get($item->payload, 'first_comment', ''));
        if ($firstComment !== '') {
            $this->texts[] = [$authorWho, $firstComment];
        }

        $actions = [];
        $byIndex = [];

        // Top-level comments, person by person, each person from their own moment.
        $byPerson = [];
        foreach ($thread as $index => $entry) {
            if (($entry['reply_to'] ?? null) === null) {
                $byPerson[(string) ($entry['by'] ?? '')][] = $index;
            }
        }
        $anchors = [];
        foreach (array_keys($byPerson) as $key) {
            $anchors[(string) $key] = $this->clock->engagementDelay();
        }
        asort($anchors);

        foreach ($anchors as $key => $anchor) {
            $key = (string) $key;
            $person = $people[$key] ?? null;
            $blocker = $person === null ? 'unknown person' : $person['blocker'];
            $who = $this->who($person, $key);
            $zone = $this->zone($key, $person, $item);
            $reacts = $blocker === null && ($person['via'] ?? 'unipile') === 'unipile';
            $reaction = null;
            $at = $anchor;

            if ($reacts && $this->random->chance(50)) {
                $at = $this->place($who, $at, $start, $zone);
                $actions[] = $reaction = $this->action($run, $start, null, $byPerson[$key][0], $person, $key, 'reaction', null, $at, $this->reaction());
                $at += $this->random->int(20, 600);
            }

            foreach ($byPerson[$key] as $n => $index) {
                if ($n > 0) {
                    $at += $this->random->int(180, 1800);
                }
                if ($blocker === null) {
                    $at = $this->place($who, $at, $start, $zone);
                }
                $text = $blocker === null ? $this->unique($who, (string) $thread[$index]['text'], $item) : (string) $thread[$index]['text'];
                $byIndex[$index] = $actions[] = $this->action($run, $start, null, $index, $person, $key, 'comment', $text, $at, null, $blocker);

                if ($reacts && $reaction === null) {
                    $at = $this->place($who, $at + $this->random->int(30, 1800), $start, $zone);
                    $actions[] = $reaction = $this->action($run, $start, null, $index, $person, $key, 'reaction', null, $at, $this->reaction());
                }
            }
        }

        // Replies, in the order written: each 5 to 90 minutes after the comment it answers.
        foreach ($thread as $index => $entry) {
            $parentIndex = $entry['reply_to'] ?? null;
            if ($parentIndex === null) {
                continue;
            }

            $key = (string) ($entry['by'] ?? '');
            $parent = $byIndex[$parentIndex] ?? null;
            $person = $people[$key] ?? null;
            $blocker = $parent === null ? 'its comment is not in the thread'
                : ($parent->status === 'skipped' ? 'its comment was skipped' : ($person === null ? 'unknown person' : $person['blocker']));

            $who = $this->who($person, $key);
            $at = (int) ($parent?->offset_seconds ?? BoostClock::firstDelay()) + $this->random->int((int) $config['reply_min'], (int) $config['reply_max']);
            $text = (string) $entry['text'];
            if ($blocker === null) {
                $at = $this->place($who, $at, $start, $this->zone($key, $person, $item));
                $text = $this->unique($who, $text, $item);
            }

            $byIndex[$index] = $actions[] = $this->action($run, $start, $parent, $index, $person, $key, 'reply', $text, $at, null, $blocker);
        }

        // tantra: every pod member saves the post too (Adi 2026-11-30): once per person, from their own Unipile account, a little
        // after their first comment or reply. The Tantra page cannot save posts, so page entries are left out.
        if ($config['save'] ?? false) {
            $first = [];
            foreach ($actions as $done) {
                if (! in_array($done->kind, ['comment', 'reply'], true) || $done->status !== 'queued' || $done->via !== 'unipile' || $done->user_id === null) {
                    continue;
                }
                if (! isset($first[$done->user_id]) || $done->offset_seconds < $first[$done->user_id]->offset_seconds) {
                    $first[$done->user_id] = $done;
                }
            }
            foreach ($first as $userId => $done) {
                $user = User::query()->find($userId);
                $person = ['user' => $user, 'profile' => MemberProfile::query()->find($userId), 'via' => 'unipile', 'blocker' => null];
                $key = (string) $done->profile_key;
                $at = (int) $done->offset_seconds + $this->random->int((int) ($config['save_after_min'] ?? 20), (int) ($config['save_after_max'] ?? 90));
                $at = $this->place($this->who($person, $key), $at, $start, $this->zone($key, $person, $item));
                $actions[] = $this->action($run, $start, null, null, $person, $key, 'save', null, $at, null);
            }
        }

        // tantra: One Content app PRD 3.8, the publisher's own reply to their first comment, from their own Unipile account.
        $authorReply = trim((string) data_get($item->payload, 'author_reply', ''));
        if ($authorReply !== '' && $run->post !== null) {
            $blocker = match (true) {
                $run->post->platform === Platform::ZernioLinkedInPage => 'a page post answers its first comment by hand',
                $firstComment === '' => 'there is no first comment to reply to',
                $author === null => 'the post has no author in the engine',
                $authorProfile === null => 'their LinkedIn is not matched for team comments yet (Team page)',
                default => $authorProfile->blocker(),
            };
            $person = ['user' => $author, 'profile' => $authorProfile, 'blocker' => $blocker, 'via' => 'unipile'];
            // The first comment went out at go-live: the answer comes 5 to 90 minutes later, never inside the first 10.
            $at = $this->random->int((int) $config['reply_min'], (int) $config['reply_max']);
            if ($blocker === null) {
                $at = $this->place($authorWho, $at, $start, $this->zone('author', $person, $item));
                $authorReply = $this->unique($authorWho, $authorReply, $item);
            }
            $actions[] = $this->action($run, $start, null, null, $person, 'author', 'author_reply', $authorReply, $at, null, $blocker);
        }

        $last = collect($actions)->where('status', 'queued')->max('offset_seconds');
        $run->forceFill(['window_start_at' => $start, 'window_seconds' => (int) ($last ?? 0)])->save();

        return $actions;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array{user: ?User, profile: ?MemberProfile, blocker: ?string, via?: string}>
     */
    private function people(string $accountId, array $keys, ?string $pageKey = null): array
    {
        // The same rules the review screen shows (ThreadDelivery).
        return ThreadDelivery::people($accountId, $keys, $pageKey);
    }

    /**
     * The earliest offset at or after $desired that is past the first 10 minutes, inside the account's
     * hours, and not within the gap of another account's action on this post (nor too close to its own).
     */
    private function place(string $who, int $desired, CarbonImmutable $start, string $zone): int
    {
        $gap = (int) config('tantra.boost.account_gap', 150);
        $own = (int) config('tantra.boost.self_gap', 20);
        $offset = max(BoostClock::firstDelay(), $desired);

        for ($guard = 0; $guard < 500; $guard++) {
            $fitted = $this->clock->fit($start->addSeconds($offset), $zone);
            $offset = max($offset, (int) $start->diffInSeconds($fitted));

            $clash = null;
            foreach ($this->slots as [$owner, $taken]) {
                $need = $owner === $who ? $own : $gap;
                if (abs($taken - $offset) < $need) {
                    $clash = max($clash ?? 0, $taken + $need);
                }
            }
            if ($clash === null) {
                break;
            }
            $offset = $clash + $this->random->int(0, 90);
        }

        $this->slots[] = [$who, $offset];

        return $offset;
    }

    /** $text, or a rewrite of it when another account already posts the same or nearly the same text on this post. */
    private function unique(string $who, string $text, ReviewItem $item): string
    {
        $others = [];
        foreach ($this->texts as [$owner, $taken]) {
            if ($owner !== $who) {
                $others[] = $taken;
            }
        }
        $text = $this->variety->distinct($text, $others, $item->account_id);
        $this->texts[] = [$who, $text];

        return $text;
    }

    /** @param  array{user: ?User, profile: ?MemberProfile, blocker: ?string, via?: string}|null  $person */
    private function who(?array $person, string $key): string
    {
        if (($person['via'] ?? 'unipile') === 'zernio') {
            return 'page';
        }

        return $person['profile']?->unipile_account_id ?? 'key:'.$key;
    }

    /** @param  array{user: ?User, profile: ?MemberProfile, blocker: ?string, via?: string}|null  $person */
    private function zone(string $key, ?array $person, ReviewItem $item): string
    {
        return $this->zones[$key] ??= ($person['via'] ?? 'unipile') === 'zernio'
            ? BoostClock::timezoneFor(null, (string) $item->workspace_id)
            : BoostClock::timezoneFor($person['user'] ?? null);
    }

    /**
     * @param  array{user: ?User, profile: ?MemberProfile, blocker: ?string, via?: string}|null  $person
     */
    private function action(BoostRun $run, CarbonImmutable $start, ?BoostAction $parent, ?int $index, ?array $person, string $key, string $kind, ?string $text, int $offset, ?string $reaction, ?string $blocker = null): BoostAction
    {
        return BoostAction::query()->create([
            'run_id' => $run->id,
            'entry_index' => $index,
            'parent_action_id' => $parent?->id,
            'user_id' => $person['user']?->id,
            'profile_key' => $key,
            'unipile_account_id' => $person['profile']?->unipile_account_id,
            'via' => $person['via'] ?? 'unipile',
            'kind' => $kind,
            'reaction_type' => $reaction,
            'text' => $text,
            'offset_seconds' => $offset,
            'run_at' => $start->addSeconds($offset),
            'status' => $blocker === null ? 'queued' : 'skipped',
            'error' => $blocker,
        ]);
    }

    private function reaction(): string
    {
        // Weighted toward like and insightful (PRD 10.5 step 4).
        $roll = $this->random->int(1, 10);

        return match (true) {
            $roll <= 5 => 'linkedin_like',
            $roll <= 8 => 'linkedin_insightful',
            $roll === 9 => 'linkedin_support',
            default => 'linkedin_celebrate',
        };
    }
}
