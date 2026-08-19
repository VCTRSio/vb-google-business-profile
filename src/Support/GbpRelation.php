<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbGoogleBusinessProfile\Support;

use App\Support\EntityRelation;
use App\Support\EntityType;

/**
 * Plugin-local vocabulary for App\Support\EntityReferenceService edges and the
 * outbox event seams. Both halves now ALIAS the core registries:
 *
 *  - relation VERBS  → App\Support\EntityRelation
 *  - entity TYPES    → App\Support\EntityType (the canonical type registry)
 *
 * Every aliased value is byte-identical to the string already stored in
 * entity_references, so aliasing is a no-op on disk — source cleanliness only.
 * Neither registry is a gate: link() validates against neither.
 *
 * CORRECTION (v1.2.1): the previous note claimed "core has no equivalent" for the
 * source/target-type strings. That was wrong for ROOFTOP_TARGET_TYPE —
 * App\Support\EntityType existed the whole time and simply had no adopters. It is
 * now aliased as it should have been. The prior code was correct and no stored data
 * was ever affected; only the justification was wrong.
 *
 * The *_SOURCE_TYPE and FEED_* constants stay literals by design: plugin-owned
 * source types and feed-event names are namespaced to this plugin and have no core
 * registry entry, because EntityType catalogs the shared cross-plugin nouns rather
 * than each plugin's own row types.
 */
final class GbpRelation
{
    public const PLUGIN_NAMESPACE = 'vb-google-business-profile';

    public const LOCATION_SOURCE_TYPE = 'vb-google-business-profile.location';

    public const REVIEW_SOURCE_TYPE = 'vb-google-business-profile.review';

    /** Stable target_type token — aliased to the core registry. */
    public const ROOFTOP_TARGET_TYPE = EntityType::ROOFTOP;

    public const MIRRORS = EntityRelation::MIRRORS;

    public const FEED_REVIEW_RECEIVED = 'gbp.review.received';

    public const FEED_REVIEW_LOW_STAR = 'gbp.review.low_star';
}
