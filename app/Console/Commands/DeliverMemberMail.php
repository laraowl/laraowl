<?php

namespace App\Console\Commands;

use App\Services\MemberMail;
use Illuminate\Console\Command;

final class DeliverMemberMail extends Command
{
    protected $signature = 'laraowl:deliver-alerts';

    protected $description = 'Deliver pending project emails';

    public function handle(MemberMail $mail): int
    {
        $mail->drain();

        return self::SUCCESS;
    }
}
