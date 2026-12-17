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
        Schema::table('libreria.venta_detalles', function (Blueprint $table) {
            $table->text('nombre')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('libreria.venta_detalles')->whereRaw('LENGTH(nombre) > 255')->exists()) {
            throw new RuntimeException('No se puede revertir esta migración: hay descripciones de venta que superan 255 caracteres.');
        }
        Schema::table('libreria.venta_detalles', function (Blueprint $table) {
            $table->string('nombre', 255)->change();
        });
    }
};
