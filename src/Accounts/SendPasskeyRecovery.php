<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Link zur Wiederherstellung im Hintergrund prüfen und verschicken (#424, PP3): So verrät weder die Antwort noch ihre Dauer, ob
 * es das Konto gibt.
 *
 * @internal
 */
final class SendPasskeyRecovery implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(private readonly ?string $accountId) {}

    public function handle(PasskeySetup $setup): void
    {
        $setup->sendRecovery($this->accountId);
    }
}
