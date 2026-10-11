<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * The data boundary a user operates within.
 *
 * A capability answers "may this user create outlets?". A scope answers "which
 * outlets?". Both must pass. Scope is derived on the server from the user row —
 * a client can never widen it by sending merchant_id or outlet_id.
 */
final class PermissionScope
{
    private function __construct(
        public readonly string $type,
        public readonly ?int $merchantId = null,
        public readonly ?int $outletId = null,
    ) {}

    public static function system(): self
    {
        return new self(RoleCatalog::SCOPE_SYSTEM);
    }

    public static function merchant(int $merchantId): self
    {
        return new self(RoleCatalog::SCOPE_MERCHANT, $merchantId);
    }

    public static function outlet(int $merchantId, int $outletId): self
    {
        return new self(RoleCatalog::SCOPE_OUTLET, $merchantId, $outletId);
    }

    /** No addressable data. Used when a scoped role has no assignment yet. */
    public static function none(): self
    {
        return new self(RoleCatalog::SCOPE_SELF);
    }

    public function isSystem(): bool
    {
        return $this->type === RoleCatalog::SCOPE_SYSTEM;
    }

    public function isMerchant(): bool
    {
        return $this->type === RoleCatalog::SCOPE_MERCHANT;
    }

    public function isOutlet(): bool
    {
        return $this->type === RoleCatalog::SCOPE_OUTLET;
    }

    public function isNone(): bool
    {
        return $this->type === RoleCatalog::SCOPE_SELF;
    }

    /**
     * May this scope address the given merchant?
     */
    public function allowsMerchant(?int $merchantId): bool
    {
        if ($this->isSystem()) {
            return true;
        }

        if ($merchantId === null || $this->merchantId === null) {
            return false;
        }

        return $this->merchantId === $merchantId;
    }

    /**
     * May this scope address the given outlet?
     *
     * A merchant-scoped user reaches every outlet of their merchant. An
     * outlet-scoped user reaches only their own outlet — sibling outlets of the
     * same merchant are denied.
     */
    public function allowsOutlet(?int $merchantId, ?int $outletId): bool
    {
        if ($this->isSystem()) {
            return true;
        }

        if (! $this->allowsMerchant($merchantId)) {
            return false;
        }

        if ($this->isMerchant()) {
            return true;
        }

        if ($this->isOutlet()) {
            return $outletId !== null && $this->outletId === $outletId;
        }

        return false;
    }

    /**
     * Constrain a query to this scope.
     *
     * Used by index endpoints so scoped roles cannot enumerate foreign rows.
     * A scope with no assignment yields no rows rather than all rows.
     */
    public function applyTo(Builder $query, string $merchantColumn = 'merchant_id', ?string $outletColumn = 'outlet_id'): Builder
    {
        if ($this->isSystem()) {
            return $query;
        }

        if ($this->isMerchant() && $this->merchantId !== null) {
            return $query->where($merchantColumn, $this->merchantId);
        }

        if ($this->isOutlet() && $this->merchantId !== null) {
            $query->where($merchantColumn, $this->merchantId);

            if ($outletColumn !== null && $this->outletId !== null) {
                $query->where($outletColumn, $this->outletId);
            }

            return $query;
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * @return array{type: string, merchant_id: int|null, outlet_id: int|null}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'merchant_id' => $this->merchantId,
            'outlet_id' => $this->outletId,
        ];
    }
}
