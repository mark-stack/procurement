<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * RHS and SHS are supplied painted, not black, so the catalogue holds them as PAINTED.
     *
     * The surface column is a join key: pieces, bars and offcuts carry no product_id and find their
     * product by spec, so every table that denormalises the spec moves with the catalogue or its
     * work is detached from the product it was nested on.
     */
    private array $tables = ['products', 'pieces', 'bars', 'offcuts', 'scraps'];

    public function up(): void
    {
        $this->move('NONE', 'PAINTED');
    }

    public function down(): void
    {
        $this->move('PAINTED', 'NONE');
    }

    private function move(string $from, string $to): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'surface') && Schema::hasColumn($table, 'product_category')) {
                DB::table($table)->whereIn('product_category', ['RHS', 'SHS'])->where('surface', $from)->update(['surface' => $to]);
            }
        }
    }
};
