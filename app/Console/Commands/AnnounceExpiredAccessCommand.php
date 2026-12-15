<?php

namespace App\Console\Commands;

use App\Company\RBAC\MemberAccessAdjustments;
use Illuminate\Console\Command;

/** MF-5 — temporary accesses that ended : audit + realtime once (the server stopped honouring them at their end). */
class AnnounceExpiredAccessCommand extends Command
{
    protected $signature = 'access:announce-expired';

    protected $description = 'Audit and broadcast the individual access exceptions that just ended';

    public function handle(MemberAccessAdjustments $access): int
    {
        $this->info($access->announceExpired().' ended access exception(s) announced.');

        return self::SUCCESS;
    }
}
