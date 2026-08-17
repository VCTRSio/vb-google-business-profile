<?php

declare(strict_types=1);

use App\Support\EntityRelation;
use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRelation;

require_once __DIR__.'/gbp_bootstrap.php';

it('sources the mirrors relation from the core EntityRelation vocabulary', function () {
    expect(GbpRelation::MIRRORS)
        ->toBe(EntityRelation::MIRRORS)
        ->toBe('mirrors');
});
