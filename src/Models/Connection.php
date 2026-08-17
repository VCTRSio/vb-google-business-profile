<?php

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Models;

use App\Models\OAuthConnection;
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
 * @property string|null $oauth_connection_id
 * @property string $google_account_resource_name
 * @property string $google_account_id
 * @property string|null $google_account_name
 * @property array<int, string> $granted_scopes_json
 * @property string $access_token_encrypted
 * @property string $refresh_token_encrypted
 * @property Carbon|null $access_token_expires_at
 * @property string $status
 * @property string $connected_by
 * @property Carbon|null $last_locations_synced_at
 * @property Carbon|null $last_reviews_synced_at
 * @property Carbon|null $last_reporting_synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Connection extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'google_business_profile_connections';

    protected $guarded = [];

    protected $hidden = ['access_token_encrypted', 'refresh_token_encrypted'];

    protected $casts = [
        'granted_scopes_json' => 'array',
        'access_token_expires_at' => 'datetime',
        'last_locations_synced_at' => 'datetime',
        'last_reviews_synced_at' => 'datetime',
        'last_reporting_synced_at' => 'datetime',
    ];

    /** @return HasMany<Location, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class, 'connection_id');
    }

    /** @return BelongsTo<OAuthConnection, $this> */
    public function oauthConnection(): BelongsTo
    {
        return $this->belongsTo(OAuthConnection::class, 'oauth_connection_id');
    }
}
