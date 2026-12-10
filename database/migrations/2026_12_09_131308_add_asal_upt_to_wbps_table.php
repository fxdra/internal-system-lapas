<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wbps', function (Blueprint $table) {
            $table->string('asal_upt', 100)
                ->nullable()
                ->after('no_reg_instansi');
        });
    }

    public function down(): void
    {
        Schema::table('wbps', function (Blueprint $table) {
            $table->dropColumn('asal_upt');
        });
    }
};
