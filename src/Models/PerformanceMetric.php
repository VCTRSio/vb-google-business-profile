<?php

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $location_id
 * @property string $metric_key
 * @property string|null $dimension_key
 * @property string|null $dimension_value
 * @property Carbon $bucket_start
 * @property Carbon|null $bucket_end
 * @property float $metric_value
 * @property array<string, mixed> $raw_json
 * @property Carbon|null $last_synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PerformanceMetric extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'google_business_profile_performance';

    protected $guarded = [];

    protected $casts = [
        'metric_value' => 'float',
        'raw_json' => 'array',
        'bucket_start' => 'datetime',
        'bucket_end' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }
}
