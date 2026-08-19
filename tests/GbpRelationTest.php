<?php

declare(strict_types=1);

/**
 * Pins the GBP edge vocabulary.
 *
 * Two independent things are asserted on purpose:
 *
 *  1. The literal on-disk strings. entity_references rows already contain these
 *     exact values, so they are a data contract — if aliasing core ever changed
 *     one, that is a silent data-compatibility break and this test fails.
 *  2. The aliasing itself, so the constants cannot silently drift back to
 *     hand-rolled literals.
 *
 * Together they prove the v1.2.1 alias is byte-identical on disk.
 */

use App\Support\EntityRelation;
use App\Support\EntityType;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRelation;

require_once __DIR__.'/gbp_bootstrap.php';

it('sources the mirrors relation from the core EntityRelation vocabulary', function () {
    expect(GbpRelation::MIRRORS)
        ->toBe(EntityRelation::MIRRORS)
        ->toBe('mirrors');
});

it('pins the on-disk entity-type strings the plugin writes', function () {
    expect(GbpRelation::LOCATION_SOURCE_TYPE)->toBe('vb-google-business-profile.location')
        ->and(GbpRelation::REVIEW_SOURCE_TYPE)->toBe('vb-google-business-profile.review')
        ->and(GbpRelation::ROOFTOP_TARGET_TYPE)->toBe('rooftop');
});

it('aliases the core EntityType registry for its target type', function () {
    expect(GbpRelation::ROOFTOP_TARGET_TYPE)->toBe(EntityType::ROOFTOP)
        ->and(EntityType::isValid(GbpRelation::ROOFTOP_TARGET_TYPE))->toBeTrue();
});

it('keeps the plugin-owned source types out of the core registry', function () {
    // Source types are namespaced to this plugin; EntityType catalogs only the
    // shared cross-plugin nouns, so these are correctly absent.
    expect(EntityType::isValid(GbpRelation::LOCATION_SOURCE_TYPE))->toBeFalse()
        ->and(EntityType::isValid(GbpRelation::REVIEW_SOURCE_TYPE))->toBeFalse();
});
