<?php

declare(strict_types=1);

use Vctrs\Plugins\VbGoogleBusinessProfile\Support\GbpRating;

require_once __DIR__.'/gbp_bootstrap.php';

it('maps Google star enums and numerics to 1..5, else 0', function () {
    expect(GbpRating::fromGoogle('ONE'))->toBe(1)
        ->and(GbpRating::fromGoogle('two'))->toBe(2)
        ->and(GbpRating::fromGoogle('THREE'))->toBe(3)
        ->and(GbpRating::fromGoogle('FOUR'))->toBe(4)
        ->and(GbpRating::fromGoogle('FIVE'))->toBe(5)
        ->and(GbpRating::fromGoogle('5'))->toBe(5)
        ->and(GbpRating::fromGoogle(4))->toBe(4)
        ->and(GbpRating::fromGoogle('STAR_RATING_UNSPECIFIED'))->toBe(0)
        ->and(GbpRating::fromGoogle(null))->toBe(0)
        ->and(GbpRating::fromGoogle(9))->toBe(0);
});
