<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('notas', 'factor_admin_usuario')) {
            return;
        }

        Schema::table('notas', function (Blueprint $table) {
            // Administrador que fijó a mano el factor; el ejecutivo no puede corregirlo.
            $table->string('factor_admin_usuario', 50)->nullable()->after('factor_precio_venta');
        });

        $this->marcarFactoresPrevios();
    }

    public function down(): void
    {
        if (Schema::hasColumn('notas', 'factor_admin_usuario')) {
            Schema::table('notas', function (Blueprint $table) {
                $table->dropColumn('factor_admin_usuario');
            });
        }
    }

    /** Notas existentes: si la última aplicación de factor la hizo un administrador, se respeta. */
    private function marcarFactoresPrevios(): void
    {
        if (! Schema::hasTable('notasauditoria') || ! Schema::hasTable('users')) {
            return;
        }

        $admins = DB::table('users')->whereIn('perfil', [2, 3])->pluck('username')
            ->map(fn ($u) => mb_substr(trim((string) $u), 0, 20))
            ->all();
        if ($admins === []) {
            return;
        }

        $rm = round((float) config('cotiz.factor_precio_venta_rm', 1.22), 2);
        $otras = round((float) config('cotiz.factor_precio_venta_otras', 1.30), 2);

        $candidatas = DB::table('notasauditoria')
            ->where('observacion', 'Aplicación de factor de precio')
            ->whereIn('usuario', $admins)
            ->distinct()
            ->pluck('nronota');

        foreach ($candidatas->chunk(500) as $lote) {
            $notas = DB::table('notas')
                ->whereIn('nronota', $lote->all())
                ->where('region', '>', 0)
                ->get(['nronota', 'region', 'factor_precio_venta']);

            foreach ($notas as $nota) {
                $esperado = (int) $nota->region === 13 ? $rm : $otras;
                if (abs(round((float) $nota->factor_precio_venta, 2) - $esperado) < 0.001) {
                    continue;
                }

                $ultimo = DB::table('notasauditoria')
                    ->where('nronota', $nota->nronota)
                    ->where('observacion', 'Aplicación de factor de precio')
                    ->orderByDesc('fechahora')
                    ->orderByDesc('id')
                    ->value('usuario');

                if ($ultimo !== null && in_array($ultimo, $admins, true)) {
                    DB::table('notas')->where('nronota', $nota->nronota)->update(['factor_admin_usuario' => $ultimo]);
                }
            }
        }
    }
};
