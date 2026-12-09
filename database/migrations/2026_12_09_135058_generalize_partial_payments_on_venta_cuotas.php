<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('libreria.venta_cuotas', function (Blueprint $table) {
            $table->renameColumn('abono_matricula', 'abono_cuota');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('libreria.venta_cuotas', function (Blueprint $table) {
            $table->renameColumn('abono_cuota', 'abono_matricula');
        });
    }
};
