<?php

namespace App\Services\NotificationImplementations;

use App\Models\Project;
use App\Notifications\UnmatchedLinesEmail;

/**
 * "Everything that could be bought has been, and the batch still cannot finish."
 *
 * A material row that never matched a product has no piece, so it can never be ordered. BatchStages
 * rightly keeps the batch in Ordering for it - something on the job has not been bought - but the
 * quoting reminders deliberately stop once every orderable row is ordered (see
 * Project::everyOrderableRowOrdered), so nothing was left saying why the batch would not move on or
 * close. This is the one voice that does, and the fix it points at is on the material list.
 */
class NotificationUnmatchedLinesImplementation extends StepReminderImplementation
{
    protected function key(): string
    {
        return 'project_id';
    }

    protected function notificationClass(): string
    {
        return UnmatchedLinesEmail::class;
    }

    protected function subjects(): iterable
    {
        return Project::query()
            ->active()
            ->whereHas('pieces', fn ($piece) => $piece->whereHas('batch', fn ($batch) => $batch->active()))
            ->whereHas('rawMaterialQuotes', fn ($row) => $row->doesntHave('piece'))
            ->with('user')
            ->get()
            ->filter(fn (Project $project) => $project->everyOrderableRowOrdered());
    }

    protected function recipientFor(object $subject): ?object
    {
        return $subject->user;
    }

    protected function dataFor(object $subject): array
    {
        return [
            'project_id' => $subject->id,
            'project_name' => $subject->name,
        ];
    }

    protected function sentence(array $data): string
    {
        return '"'.($data['project_name'] ?? 'A project')
            .'" has material lines that never matched a product, so its batch cannot be completed. Clarify them on the material list.';
    }
}
