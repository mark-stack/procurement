<?php

namespace App\Services;

/**
 * What came of an upload: something imported, or nothing did and here is what to tell the customer.
 */
final class UploadOutcome
{
    private function __construct(
        public readonly bool $succeeded,
        public readonly ?string $message,
        public readonly ?int $projectId,
    ) {}

    public static function imported(int $projectId): self
    {
        return new self(true, null, $projectId);
    }

    public static function refused(string $message): self
    {
        return new self(false, $message, null);
    }

    /** Imported, and this is worth saying - the BOM opens either way. */
    public static function importedWith(int $projectId, string $message): self
    {
        return new self(true, $message, $projectId);
    }
}
