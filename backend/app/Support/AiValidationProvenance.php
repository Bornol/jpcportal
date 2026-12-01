<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Single source of truth for deciding whether a stored AI validation row is
 * genuine provider output or seeded/unverified sample data.
 *
 * The development seeder stamps `jpc.sample` / `development-sample` on its AI
 * rows. Those rows are intentionally preserved for auditing, but they must
 * never be surfaced as live AI scores. Unknown, fake, stub and development
 * provenance are excluded for the same reason.
 */
final class AiValidationProvenance
{
    /**
     * True when the provider/model pair cannot be verified as a real engine.
     */
    public function isSample(?string $provider, ?string $model): bool
    {
        $provider = strtolower(trim((string) $provider));
        $model = strtolower(trim((string) $model));

        if ($provider === '' || in_array($provider, ['null', 'unknown'], true)) {
            return true;
        }

        foreach (['sample', 'fake', 'stub', 'development'] as $marker) {
            if (str_contains($provider, $marker) || str_contains($model, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A validation row is live only when a real provider completed it.
     */
    public function isGenuine(?string $provider, ?string $model, ?string $status = null): bool
    {
        if ($status !== null && strtolower(trim($status)) !== 'completed') {
            return false;
        }

        return ! $this->isSample($provider, $model);
    }

    /**
     * Apply the same provenance rule to an Eloquent relation query so list
     * filters and detail payloads cannot disagree.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public function scopeGenuine(Builder $query): void
    {
        $query->where('status', 'completed')
            ->whereNotNull('provider')
            ->whereRaw("lower(provider) not like '%sample%'")
            ->whereRaw("lower(provider) not like '%fake%'")
            ->whereRaw("lower(provider) not like '%stub%'")
            ->whereRaw("lower(provider) not like '%development%'")
            ->whereRaw("lower(coalesce(model, '')) not like '%sample%'")
            ->whereRaw("lower(coalesce(model, '')) not like '%fake%'")
            ->whereRaw("lower(coalesce(model, '')) not like '%stub%'")
            ->whereRaw("lower(coalesce(model, '')) not like '%development%'");
    }
}
