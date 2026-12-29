<?php

namespace App\Models;

use App\Enums\AgentStatus;
use Database\Factories\AgentFactory;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['id', 'name', 'phone'])]
#[Hidden('location')]
class Agent extends Model
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory, HasTimestamps, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AgentStatus::class,
        ];
    }

    /**
     * Get the system user that owns the agent.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the delivery currently assigned to the agent.
     *
     * @return BelongsTo
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function scopeAvailable(Builder $q): void
    {
        $q->where('status', AgentStatus::Available);
    }

    public function scopeWithinMeters(Builder $q, float $lat, float $lon, int $meters): void
    {
        $q->whereRaw('ST_DWithin(location, ST_MakePoint(?, ?)::geography, ?)', [$lon, $lat, $meters]);
    }

    public function scopeNearestTo(Builder $q, float $lat, float $lon): void
    {
        $q->orderByRaw('location <-> ST_MakePoint(?, ?)::geography', [$lon, $lat]);
    }

    public function scopeWithDistance(Builder $q, float $lat, float $lon): void
    {
        $q->select('agents.*')->selectRaw(
            'ST_Distance(location, ST_MakePoint(?, ?)::geography) AS meters', [$lon, $lat]
        );
    }

    public function scopeInBounds(Builder $q, float $south, float $west, float $north, float $east): void
    {
        $q->whereRaw(
            'location::geometry && ST_MakeEnvelope(?, ?, ?, ?, 4326)', [$west, $south, $east, $north]
        );
    }
}
