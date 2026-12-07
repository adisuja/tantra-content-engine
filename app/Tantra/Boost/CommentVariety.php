<?php

declare(strict_types=1);

namespace App\Tantra\Boost;

use App\Tantra\Ai\TantraAi;
use Throwable;

/**
 * tantra: two accounts never leave the same or nearly the same text on one post
 * (Adi 2026-12-08). A duplicate is rewritten on the account's AI; if that is
 * unavailable or still too close, a stock line no one used on the post takes
 * its place. The action itself always stays.
 */
final class CommentVariety
{
    /** Stock lines for when no AI can rewrite a duplicate; none is close to another. */
    public const array FALLBACK = [
        'Saving this one to come back to.',
        'Sharing this with my team today.',
        'The second point is the one most people skip.',
        'Useful framing, thanks for putting it down.',
        'Needed this reminder this week.',
        'This matches what we see with our own clients.',
        'Bookmarking this for our next planning session.',
        'Clear and practical. Thanks for writing it up.',
        'Good read. The examples make it easy to act on.',
        'Going to try this with the team this week.',
    ];

    public function __construct(private BoostRandom $random) {}

    /** Lower case, letters and digits only, single spaces. */
    public static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public static function nearDuplicate(string $a, string $b): bool
    {
        $a = self::normalise($a);
        $b = self::normalise($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }

        [$short, $long] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];
        if (str_contains($long, $short) && mb_strlen($short) >= 0.6 * mb_strlen($long)) {
            return true;
        }

        similar_text($a, $b, $percent);

        return $percent >= (float) config('tantra.boost.similarity', 85);
    }

    /** @param  list<string>  $taken */
    public static function clashes(string $text, array $taken): bool
    {
        foreach ($taken as $other) {
            if (self::nearDuplicate($text, $other)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $text when it is unlike every text in $taken, else a rewrite that is.
     *
     * @param  list<string>  $taken  what other accounts post on the same post
     */
    public function distinct(string $text, array $taken, ?string $accountId): string
    {
        if (! self::clashes($text, $taken)) {
            return $text;
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = TantraAi::prompt(new BoostCommentRewriter($taken), "The comment to rewrite:\n\n".$text, $accountId, task: 'content.thread');
                $rewrite = self::clean((string) ($response['text'] ?? ''));
            } catch (Throwable $e) {
                report($e);

                break;
            }
            if ($rewrite !== '' && ! self::clashes($rewrite, $taken)) {
                return $rewrite;
            }
        }

        foreach ($this->random->shuffle(self::FALLBACK) as $line) {
            if (! self::clashes($line, $taken)) {
                return $line;
            }
        }

        return self::FALLBACK[0].' '.(count($taken) + 1);
    }

    /** No em or en dashes ever reach LinkedIn. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s*[\x{2013}\x{2014}]\s*/u', ', ', $text));
    }
}
