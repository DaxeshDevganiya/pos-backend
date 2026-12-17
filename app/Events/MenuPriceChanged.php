<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/** Raised when an item/variant price moves more than cafe.menu.price_alert_pct. The alert engine (Phase 9) listens. */
class MenuPriceChanged
{
    use Dispatchable;

    public function __construct(public readonly Model $item, public readonly string $old, public readonly string $new, public readonly float $changePct) {}
}
