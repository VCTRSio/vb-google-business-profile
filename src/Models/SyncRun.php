<?php

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string|null $connection_id
 * @property string|null $location_id
 * @property string $sync_type
 * @property string $status
 * @property int $records_fetched
 * @property int $records_upserted
 * @property string|null $error_summary
 * @property array<string, mixed> $error_details_json
 * @property string|null $triggered_by
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class SyncRun extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'google_business_profile_sync_runs';

    protected $guarded = [];

    protected $casts = [
        'records_fetched' => 'integer',
        'records_upserted' => 'integer',
        'error_details_json' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
