<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the alert types from functional spec section 14 that the first schema missed. */
return new class extends Migration
{
    private const BASE = "'deleted_after_print','excess_cancellations','excess_discount','cash_mismatch','low_stock','supplier_due','tab_overdue'";

    public function up(): void
    {
        DB::statement('ALTER TABLE alerts MODIFY type ENUM('.self::BASE.",'price_override','payment_changed','unsynced_device') NOT NULL");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE alerts MODIFY type ENUM('.self::BASE.') NOT NULL');
    }
};
