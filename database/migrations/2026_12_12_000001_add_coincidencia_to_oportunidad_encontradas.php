<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oportunidad_encontradas', function (Blueprint $table) {
            $table->string('coincidencia_origen', 20)->nullable()->after('palabras_coinciden');
            $table->string('coincidencia_detalle', 500)->nullable()->after('coincidencia_origen');
        });
    }

    public function down(): void
    {
        Schema::table('oportunidad_encontradas', function (Blueprint $table) {
            $table->dropColumn(['coincidencia_origen', 'coincidencia_detalle']);
        });
    }
};
