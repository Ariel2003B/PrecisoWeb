<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('EMPRESA', function (Blueprint $table) {
            $table->text('TOKEN_PASAJEROS')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('EMPRESA', function (Blueprint $table) {
            $table->dropColumn('TOKEN_PASAJEROS');
        });
    }
};
