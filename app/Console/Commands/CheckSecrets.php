<?php

namespace App\Console\Commands;

use App\Models\Integration;
use App\Support\Integrations\OpenBao\SecretRotation;
use Illuminate\Console\Command;
use Throwable;

/**
 * Every 15 minutes: asks each connected OpenBao whether the secrets its
 * apps were deployed with have a newer version since. Only version numbers
 * are read.
 */
class CheckSecrets extends Command
{
    protected $signature = 'secrets:check';

    protected $description = 'Check whether apps run with the newest version of their OpenBao secrets';

    public function handle(): int
    {
        $waiting = 0;
        $accounts = Integration::query()->where('provider', 'openbao')->where('status', Integration::CONNECTED)->get();
        foreach ($accounts as $account) {
            try {
                $waiting += SecretRotation::check($account);
            } catch (Throwable $e) {
                // The account's own check says what's wrong with it.
                $this->warn("{$account->label}: {$e->getMessage()}");
            }
        }
        $this->line("checked {$accounts->count()} OpenBao accounts, {$waiting} apps with a newer secret");

        return self::SUCCESS;
    }
}
