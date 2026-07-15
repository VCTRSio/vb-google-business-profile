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
 * @property string $google_review_resource_name
 * @property string $google_review_id
 * @property string|null $reviewer_display_name
 * @property string|null $reviewer_profile_photo_url
 * @property int $star_rating
 * @property string|null $comment
 * @property Carbon|null $review_created_at
 * @property Carbon|null $review_updated_at
 * @property string|null $reply_comment
 * @property Carbon|null $reply_updated_at
 * @property array<string, mixed> $raw_json
 * @property Carbon|null $last_synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Review extends Model
{
    use BelongsToTenant, HasStringUuid;

    protected $table = 'google_business_profile_reviews';

    protected $guarded = [];

    protected $casts = [
        'star_rating' => 'integer',
        'raw_json' => 'array',
        'review_created_at' => 'datetime',
        'review_updated_at' => 'datetime',
        'reply_updated_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }
}
