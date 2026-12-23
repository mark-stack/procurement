<?php

namespace App\Services\NotificationImplementations;

use App\Enums\SupplierGroupEnums;
use App\Models\Order;
use App\Models\Project;
use App\Notifications\CertificatesMissingEmail;

/**
 * "The steel arrived and the paperwork never did."
 *
 * The same test the card's orange warning and DeliveredBatchAutoDone apply, so the three can never
 * disagree about which orders are short. What was missing was somebody being told: the warning only
 * shows to a person already looking at the card, and while it stands the batch will not close - so a
 * forgotten certificate kept the batch on the board and the offcuts it made untraceable, silently.
 *
 * Held back CERTIFICATE_GRACE_DAYS after the receipt. Merchants routinely email the PDF a day or two
 * later, and a reminder on the day of delivery would be wrong more often than it was useful.
 */
class NotificationCertificatesMissingImplementation extends StepReminderImplementation
{
    public const int CERTIFICATE_GRACE_DAYS = 3;

    protected function key(): string
    {
        return 'order_id';
    }

    protected function notificationClass(): string
    {
        return CertificatesMissingEmail::class;
    }

    protected function subjects(): iterable
    {
        $subInterval = $this->subInterval;

        return Order::query()
            ->where('order_sent', true)
            ->where('is_delivered', true)
            ->whereNotNull('received_at')
            ->where('received_at', '<=', now()->$subInterval(self::CERTIFICATE_GRACE_DAYS))
            ->whereRelation('quote', 'supplier_category', '=', SupplierGroupEnums::STEEL_MERCHANT->value)
            ->whereHas('batch', fn ($batch) => $batch->active())
            ->missingMaterialCerts()
            ->with(['user', 'batch'])
            ->get();
    }

    protected function recipientFor(object $subject): ?object
    {
        return $subject->user;
    }

    protected function dataFor(object $subject): array
    {
        return [
            'order_id' => $subject->id,
            'batch_id' => $subject->batch_id,
            'project_name' => Project::query()
                ->whereIn('id', $subject->batch->pieces()->select('project_id'))
                ->value('name'),
        ];
    }

    protected function sentence(array $data): string
    {
        return 'The steel for the batch containing "'.($data['project_name'] ?? 'a project')
            .'" has been delivered but has no material certificates. The batch will not close until they are attached.';
    }
}
