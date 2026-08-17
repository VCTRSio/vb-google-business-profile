<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use App\Support\EntityRelation;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges and the
 * outbox event seams. Source/target-type and feed-event strings are redeclared
 * here (core has no equivalent). MIRRORS now references the canonical core
 * App\Support\EntityRelation::MIRRORS const (byte-identical 'mirrors').
 */
final class GbpRelation
{
    public const PLUGIN_NAMESPACE = 'vb-google-business-profile';

    public const LOCATION_SOURCE_TYPE = 'vb-google-business-profile.location';

    public const REVIEW_SOURCE_TYPE = 'vb-google-business-profile.review';

    public const ROOFTOP_TARGET_TYPE = 'rooftop';

    public const MIRRORS = EntityRelation::MIRRORS;

    public const FEED_REVIEW_RECEIVED = 'gbp.review.received';

    public const FEED_REVIEW_LOW_STAR = 'gbp.review.low_star';
}
