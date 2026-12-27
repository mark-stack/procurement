<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\CatalogueReviewOverdueEmail;
use App\Services\CatalogueReviewDue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class CatalogueReviewReminder extends Command
{
    protected $signature = 'catalogue:review-reminder';

    protected $description = 'Email the admins when the periodic catalogue review has lapsed';

    public function handle(): int
    {
        $due = (new CatalogueReviewDue)->overdue();

        if ($due === null) {
            return self::SUCCESS;
        }

        $admins = User::query()->where('is_admin', true)->get();
        Notification::send($admins, new CatalogueReviewOverdueEmail($due['days'], $due['interval']));
        $this->info(sprintf('Told %d admins.', $admins->count()));

        return self::SUCCESS;
    }
}
