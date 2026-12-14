<?php

namespace App\Services\Sync;

/**
 * [SYNC-001] Résultat du traitement d'UNE fiche par POST /sync (contrat gelé §3.6).
 *
 * status : accepted | incomplete | rejected | conflict
 * reason : null | validation | out_of_scope | forbidden_role | owned_by_other_agent | uuid_collision
 *          | duplicate | server_error
 */
final class SyncRecordResult
{
    public const ACCEPTED = 'accepted';

    public const INCOMPLETE = 'incomplete';

    public const REJECTED = 'rejected';

    public const CONFLICT = 'conflict';

    /**
     * @param  array<string, array<int, string>>  $errors
     * @param  array<int, string>  $missingFields
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $uuid,
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly string $message = '',
        public readonly array $errors = [],
        public readonly array $missingFields = [],
        public readonly ?string $serverStatus = null,
        public readonly ?string $previousStatus = null,
        public readonly ?string $serverUpdatedAt = null,
    ) {}

    public static function rejected(string $type, ?string $uuid, string $reason, string $message, array $errors = []): self
    {
        return new self($type, $uuid, self::REJECTED, $reason, $message, $errors);
    }

    public static function conflict(string $type, ?string $uuid, string $reason, string $message, array $errors = []): self
    {
        return new self($type, $uuid, self::CONFLICT, $reason, $message, $errors);
    }

    /** La fiche est enregistrée côté serveur (le mobile peut la retirer de sa file). */
    public function isStored(): bool
    {
        return $this->status === self::ACCEPTED || $this->status === self::INCOMPLETE;
    }

    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'uuid' => $this->uuid,
            'status' => $this->status,
            'reason' => $this->reason,
            'message' => $this->message,
            // Objet JSON {champ: [messages]} même vide (contrat §1.2 / §3.6).
            'errors' => $this->errors === [] ? new \stdClass : $this->errors,
            'missing_fields' => array_values($this->missingFields),
            'server_status' => $this->serverStatus,
            'previous_status' => $this->previousStatus,
            'server_updated_at' => $this->serverUpdatedAt,
        ];
    }
}
