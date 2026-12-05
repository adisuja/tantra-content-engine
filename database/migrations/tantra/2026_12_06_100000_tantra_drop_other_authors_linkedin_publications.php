<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Platform;
use App\Models\AnalyticsPublication;
use App\Models\SocialAccount;
use App\Tantra\Analytics\Collectors\UnipileLinkedInReader;
use Illuminate\Database\Migrations\Migration;

// tantra: 6 Dec 2026. Unipile's users/me/posts listed posts a person co-authored or was tagged in as their own, and OAuth channels were
// once read through the review owner's account, so channels held copies of other people's posts (Adithya's, Bharath's, Nelbin's and
// scott's channels held Bhaskar's posts; Bhaskar's a client's). Those copies are removed: a LinkedIn publication not tied to an Engine
// post whose author handle is not the channel's own (own handle known), or is another team channel's handle (own handle unknown). The
// real post stays under the person who wrote it; the collector no longer stores such copies.
return new class extends Migration
{
    public function up(): void
    {
        $channels = SocialAccount::query()->whereIn('platform', [Platform::LinkedIn->value, Platform::UnipileLinkedIn->value])->get();
        $handles = $channels->mapWithKeys(fn (SocialAccount $c): array => [(string) $c->id => UnipileLinkedInReader::channelHandle($c)]);
        $known = array_values(array_filter($handles->all()));

        foreach ($channels as $channel) {
            $own = $handles->get((string) $channel->id);
            AnalyticsPublication::query()->where('social_account_id', $channel->id)->whereNull('post_id')->get()
                ->filter(function (AnalyticsPublication $p) use ($own, $known): bool {
                    $author = UnipileLinkedInReader::publicationAuthor($p);

                    return $author !== null && ($own !== null ? $author !== $own : in_array($author, $known, true));
                })
                ->each(fn (AnalyticsPublication $p) => $p->delete());
        }
    }

    public function down(): void
    {
        // The copies are read again only if the collector is changed back; nothing to restore.
    }
};
