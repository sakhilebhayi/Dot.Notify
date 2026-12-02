<?php

namespace App\Console\Commands;

use App\Models\NotifySuppression;
use Illuminate\Console\Command;

/**
 * EA-8 (E-01): an address wrongly suppressed (a mailbox that was fixed, a refusal that was ours) had no way back.
 * This removes every suppression for the address, for every company and notice.
 */
class ClearSuppression extends Command
{
    protected $signature = 'notify:clear-suppression {email : The address to allow emailing again}';

    protected $description = 'Remove every suppression (bounce or unsubscribe) for one email address.';

    public function handle(): int
    {
        $removed = NotifySuppression::query()->where('email_hash', NotifySuppression::hash((string) $this->argument('email')))->delete();

        $this->info("Removed {$removed} suppression(s).");

        return self::SUCCESS;
    }
}
