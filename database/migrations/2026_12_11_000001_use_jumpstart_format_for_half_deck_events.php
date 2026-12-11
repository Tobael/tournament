<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tournaments')->where('format', 'unsanctioned')->whereNull('set_code')
            ->update(['set_code' => 'und', 'set_name' => 'Unsanctioned']);
        DB::table('tournaments')->where('format', 'unsanctioned')->update(['format' => 'jumpstart']);
    }

    public function down(): void
    {
        DB::table('tournaments')->where('format', 'jumpstart')->update(['format' => 'unsanctioned']);
    }
};
