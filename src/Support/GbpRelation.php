<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges and the
 * outbox event seams. Relation/source/target strings are redeclared here (core
 * link() does not validate them) to keep this Expand pass zero-core. MIRRORS reuses
 * the core App\Support\EntityRelation::MIRRORS string value.
 */
final class GbpRelation
{
    public const PLUGIN_NAMESPACE = 'vb-google-business-profile';

    public const LOCATION_SOURCE_TYPE = 'vb-google-business-profile.location';

    public const REVIEW_SOURCE_TYPE = 'vb-google-business-profile.review';

    public const ROOFTOP_TARGET_TYPE = 'rooftop';

    public const MIRRORS = 'mirrors';

    public const FEED_REVIEW_RECEIVED = 'gbp.review.received';

    public const FEED_REVIEW_LOW_STAR = 'gbp.review.low_star';
}
