<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('libreria.venta_cuotas', function (Blueprint $table) {
            $table->boolean('abono_matricula')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('libreria.venta_cuotas')->where('abono_matricula', true)->exists()) {
            throw new RuntimeException('No se puede retirar este control mientras existan abonos de matrícula registrados.');
        }
        Schema::table('libreria.venta_cuotas', function (Blueprint $table) {
            $table->dropColumn('abono_matricula');
        });
    }
};
