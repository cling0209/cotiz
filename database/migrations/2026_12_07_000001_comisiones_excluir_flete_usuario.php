<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notasdetalle')) {
            Schema::table('notasdetalle', function (Blueprint $table) {
                if (! Schema::hasColumn('notasdetalle', 'excluir_comision')) {
                    $table->boolean('excluir_comision')->default(false);
                }
                if (! Schema::hasColumn('notasdetalle', 'envio_dex_unitario')) {
                    $table->bigInteger('envio_dex_unitario')->default(0);
                }
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'comision_porcentaje')) {
            Schema::table('users', function (Blueprint $table) {
                $table->decimal('comision_porcentaje', 5, 2)->nullable();
            });
        }

        if (Schema::hasTable('maeprod')) {
            Schema::table('maeprod', function (Blueprint $table) {
                if (! Schema::hasColumn('maeprod', 'comision_flete_adicional')) {
                    $table->boolean('comision_flete_adicional')->default(false);
                }
                if (! Schema::hasColumn('maeprod', 'flete_adicional_unitario')) {
                    $table->bigInteger('flete_adicional_unitario')->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notasdetalle')) {
            Schema::table('notasdetalle', function (Blueprint $table) {
                if (Schema::hasColumn('notasdetalle', 'excluir_comision')) {
                    $table->dropColumn('excluir_comision');
                }
                if (Schema::hasColumn('notasdetalle', 'envio_dex_unitario')) {
                    $table->dropColumn('envio_dex_unitario');
                }
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'comision_porcentaje')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('comision_porcentaje');
            });
        }

        if (Schema::hasTable('maeprod')) {
            Schema::table('maeprod', function (Blueprint $table) {
                if (Schema::hasColumn('maeprod', 'comision_flete_adicional')) {
                    $table->dropColumn('comision_flete_adicional');
                }
                if (Schema::hasColumn('maeprod', 'flete_adicional_unitario')) {
                    $table->dropColumn('flete_adicional_unitario');
                }
            });
        }
    }
};
