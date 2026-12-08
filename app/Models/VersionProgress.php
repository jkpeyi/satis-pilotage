<?php

namespace App\Models;

use App\Support\Progress\ProgressMetrics;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Counters of a version at the end of a day (see ProgressMetrics::KEYS).
 *
 * @property int $id
 * @property int $version_id
 * @property Carbon $recorded_on
 * @property array<string, int> $metrics
 * @property bool $reconstructed
 */
class VersionProgress extends Model
{
    protected $table = 'version_progress';

    protected $fillable = ['version_id', 'recorded_on', 'metrics', 'reconstructed'];

    protected $attributes = ['reconstructed' => false];

    protected function casts(): array
    {
        return [
            'recorded_on' => 'date',
            'metrics' => 'array',
            'reconstructed' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Version, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    public function metric(string $key): int
    {
        return (int) ($this->metrics[$key] ?? 0);
    }

    /**
     * @return array<string, int>
     */
    public function completeMetrics(): array
    {
        return ProgressMetrics::complete($this->metrics);
    }
}
