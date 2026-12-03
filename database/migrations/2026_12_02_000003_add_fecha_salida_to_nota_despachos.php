<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columna G del reporte OC_ENERO (FECHA DE SALIDA física).
 * Distinta de notas.fecha_envio_oc, que va en columna A (FECHA).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nota_despachos', function (Blueprint $table) {
            $table->date('fecha_salida')->nullable()->after('orden_envio');
        });
    }

    public function down(): void
    {
        Schema::table('nota_despachos', function (Blueprint $table) {
            $table->dropColumn('fecha_salida');
        });
    }
};
