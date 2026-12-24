<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Satu langkah jalur persetujuan: admin depo pencatat, atau akun-akun tertentu. Langkah super admin hanya
 * dipakai perbaikan yang tidak punya penyetuju lain, tidak bisa dipilih di jalur.
 */
final class ApprovalStep
{
    public const DEPO_ADMIN = 'depo_admin';

    public const USERS = 'users';

    public const SUPER_ADMIN = 'super_admin';

    /**
     * @var array<string, string>
     */
    public const TYPE_LABELS = [
        self::DEPO_ADMIN => 'Admin depo',
        self::USERS => 'Akun tertentu',
    ];

    /**
     * @param  list<int>  $userIds
     */
    private function __construct(public readonly string $type, public readonly array $userIds = []) {}

    public static function depoAdmin(): self
    {
        return new self(self::DEPO_ADMIN);
    }

    /**
     * @param  array<int|string>  $userIds
     */
    public static function users(array $userIds): self
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));

        if ($ids === []) {
            throw new InvalidArgumentException('Langkah akun tertentu perlu minimal satu akun.');
        }

        return new self(self::USERS, $ids);
    }

    /**
     * @param  array{type?: string, user_ids?: array<int|string>}  $data
     */
    public static function fromArray(array $data): self
    {
        return match ($data['type'] ?? null) {
            self::DEPO_ADMIN => self::depoAdmin(),
            self::USERS => self::users($data['user_ids'] ?? []),
            default => throw new InvalidArgumentException('Jenis langkah persetujuan tidak dikenal.'),
        };
    }

    /**
     * @return array{type: string, user_ids?: list<int>}
     */
    public function toArray(): array
    {
        return $this->type === self::USERS ? ['type' => $this->type, 'user_ids' => $this->userIds] : ['type' => $this->type];
    }
}
