<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The free flightsim.to sceneries we already have become the sync's own, by the id in their link.
        // A few hold several links, on a line each: the first counts
        DB::table('sceneries')
            ->where('payware', 0)
            ->where(fn ($query) => $query->whereNull('source')->orWhereIn('source', ['manual', 'user_contribution']))
            ->where('link', 'regexp', 'flightsim[.]to/(addon|file)/[0-9]{1,18}([^0-9]|$)')
            ->update([
                'source' => 'flightsim.to',
                'source_reference_id' => DB::raw("CAST(REGEXP_SUBSTR(REGEXP_SUBSTR(link, 'flightsim[.]to/(addon|file)/[0-9]+'), '[0-9]+$') AS UNSIGNED)"),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Which rows people entered isn't kept
    }
};
