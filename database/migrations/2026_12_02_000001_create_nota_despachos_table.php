<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de despacho / entrega operativa (reporte tipo OC_ENERO).
 * 1:1 con notas; no reutiliza fechaentrega (plazo prometido).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nota_despachos', function (Blueprint $table) {
            $table->integer('nronota')->primary();
            $table->string('orden_envio', 80)->nullable();
            $table->string('factura_guia', 120)->nullable();
            $table->unsignedInteger('bultos')->nullable();
            $table->string('estado_entrega', 60)->nullable();
            $table->date('fecha_entrega_real')->nullable();
            $table->string('observaciones_entrega', 500)->nullable();
            $table->string('actualizado_por', 50)->nullable();
            $table->timestampsTz();

            $table->foreign('nronota')->references('nronota')->on('notas')->cascadeOnDelete();
            $table->index('estado_entrega');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nota_despachos');
    }
};
