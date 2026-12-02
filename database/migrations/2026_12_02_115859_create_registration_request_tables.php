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
        Schema::create('libreria.registro_solicitudes', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_key')->unique();
            $table->string('creation_hash', 64);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requester_name');
            $table->json('student_data');
            $table->string('student_name');
            $table->string('student_code', 30)->nullable()->index();
            $table->string('estado', 20)->default('PENDIENTE')->index();
            $table->unsignedInteger('version')->default(1);
            $table->text('cancel_reason')->nullable();
            $table->foreignId('venta_dte_id')->nullable()->unique();
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('venta_dte_id')->references('id')->on('libreria.venta_dtes')->restrictOnDelete();
            }
            $table->json('invoiced_data')->nullable();
            $table->timestampTz('invoiced_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'estado']);
        });
        Schema::create('libreria.registro_solicitud_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_id');
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('solicitud_id')->references('id')->on('libreria.registro_solicitudes')->cascadeOnDelete();
            }
            $table->unsignedBigInteger('producto_id');
            $table->string('product_name', 1000);
            $table->string('product_code', 64);
            $table->unsignedInteger('quantity');
            $table->text('observation')->nullable();
            $table->decimal('net_price', 18, 8);
            $table->string('tax_type', 1);
        });
        Schema::create('libreria.registro_solicitud_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_id');
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('solicitud_id')->references('id')->on('libreria.registro_solicitudes')->restrictOnDelete();
            }
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('employee_code')->nullable();
            $table->string('action', 30);
            $table->json('data');
            $table->timestampTz('created_at');
        });
        Schema::create('libreria.registro_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
        });
        Schema::table('libreria.venta_detalles', function (Blueprint $table) {
            $table->unsignedBigInteger('registro_solicitud_detalle_id')->nullable();
            $table->unique('registro_solicitud_detalle_id', 'venta_registro_detalle_unique');
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('registro_solicitud_detalle_id', 'venta_registro_detalle_fk')->references('id')->on('libreria.registro_solicitud_detalles')->restrictOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('libreria.venta_detalles', function (Blueprint $table) {
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->dropForeign('venta_registro_detalle_fk');
            }
            $table->dropUnique('venta_registro_detalle_unique');
            $table->dropColumn('registro_solicitud_detalle_id');
        });
        Schema::dropIfExists('libreria.registro_settings');
        Schema::dropIfExists('libreria.registro_solicitud_eventos');
        Schema::dropIfExists('libreria.registro_solicitud_detalles');
        Schema::dropIfExists('libreria.registro_solicitudes');
    }
};
