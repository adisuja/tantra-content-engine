<?php

declare(strict_types=1);

namespace App\Tantra\Boost;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Temperature;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * tantra: rewrites a team comment that would read the same as one another
 * teammate already posts on the post, so no two accounts leave identical text
 * (Adi 2026-12-08). Same point, new words.
 */
#[Temperature(0.9)]
class BoostCommentRewriter implements Agent, HasStructuredOutput
{
    use Promptable;

    /** @param  list<string>  $taken  the comments other teammates already post on this post */
    public function __construct(public array $taken) {}

    public function instructions(): string
    {
        $taken = collect($this->taken)->map(fn (string $text): string => '- '.$text)->implode("\n");

        return <<<PROMPT
        You rewrite one LinkedIn comment so it keeps its point but reads clearly different from the comments other people already left on the same post.

        Comments already on the post:
        {$taken}

        Rules:
        - Keep the meaning and roughly the length. Change the opening word, the wording and the sentence shape.
        - Write like a person typing on a phone: plain words, no hashtags, no links, no em dashes or en dashes.
        - Never invent numbers, names, clients or results.
        PROMPT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->required()->description('The rewritten comment.'),
        ];
    }
}
