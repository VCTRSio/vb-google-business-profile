<?php

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $connection_id
 * @property string $google_location_resource_name
 * @property string $google_location_id
 * @property string $title
 * @property string|null $store_code
 * @property string|null $phone_number
 * @property string|null $website_url
 * @property string|null $primary_category
 * @property string|null $open_info_status
 * @property bool $selected_for_sync
 * @property array<string, mixed> $profile_json
 * @property Carbon|null $last_synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Location extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'google_business_profile_locations';

    protected $guarded = [];

    protected $casts = [
        'selected_for_sync' => 'boolean',
        'profile_json' => 'array',
        'last_synced_at' => 'datetime',
    ];

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'connection_id');
    }

    /** @return HasMany<Review, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'location_id');
    }
}
