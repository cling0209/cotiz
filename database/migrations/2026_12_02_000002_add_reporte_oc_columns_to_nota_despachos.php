<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columnas T–AG del reporte OC_ENERO (manuales; NETO/TOTAL NETO/TOTAL se calculan al exportar).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nota_despachos', function (Blueprint $table) {
            $table->bigInteger('neto_resma')->nullable()->after('observaciones_entrega');
            $table->bigInteger('monto_anulada')->nullable()->after('neto_resma');
            $table->bigInteger('sin_comision')->nullable()->after('monto_anulada');
            $table->string('observaciones_reporte', 500)->nullable()->after('sin_comision');
            $table->bigInteger('papel_fotografico')->nullable()->after('observaciones_reporte');
            $table->unsignedInteger('papel_fotografico_cant')->nullable()->after('papel_fotografico');
            $table->bigInteger('papel_adhesivo')->nullable()->after('papel_fotografico_cant');
            $table->unsignedInteger('papel_adhesivo_cant')->nullable()->after('papel_adhesivo');
            $table->bigInteger('papel_magnetico')->nullable()->after('papel_adhesivo_cant');
            $table->unsignedInteger('papel_magnetico_cant')->nullable()->after('papel_magnetico');
        });
    }

    public function down(): void
    {
        Schema::table('nota_despachos', function (Blueprint $table) {
            $table->dropColumn([
                'neto_resma',
                'monto_anulada',
                'sin_comision',
                'observaciones_reporte',
                'papel_fotografico',
                'papel_fotografico_cant',
                'papel_adhesivo',
                'papel_adhesivo_cant',
                'papel_magnetico',
                'papel_magnetico_cant',
            ]);
        });
    }
};
