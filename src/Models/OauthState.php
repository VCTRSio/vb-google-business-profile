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
 * @property string $user_id
 * @property string $state
 * @property string $code_verifier
 * @property string $redirect_uri
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property Carbon $created_at
 */
class OauthState extends Model
{
    use BelongsToTenant, HasStringUuid;

    public const UPDATED_AT = null;

    protected $table = 'google_business_profile_oauth_states';

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];
}
