<?php

declare(strict_types=1);

namespace App\Tantra\Console;

use App\Tantra\LinkedIn\ChannelProfiles;
use App\Tantra\Unipile\UnipileClient;
use Illuminate\Console\Command;

/**
 * tantra: read every Unipile LinkedIn channel's profile (photo, headline) through its own account and store it on the
 * channel. Read only: nothing is posted or sent. Run with --force once to backfill every channel.
 */
class ChannelProfilesCommand extends Command
{
    protected $signature = 'tantra:channel-profiles {--force : read every channel now, not only those due} {--channel= : one channel id}';

    protected $description = 'Store the LinkedIn photo and headline of every Unipile LinkedIn channel';

    public function handle(UnipileClient $unipile): int
    {
        if (! UnipileClient::configured()) {
            $this->error('Unipile is not configured.');

            return self::FAILURE;
        }
        $out = ChannelProfiles::run($unipile, (bool) $this->option('force'), $this->option('channel') ?: null);
        $this->line("read {$out['read']}, photos stored {$out['photos']}, disconnected {$out['disconnected']}, failed {$out['failed']}");

        return self::SUCCESS;
    }
}
