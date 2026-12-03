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
        Schema::create('libreria.cfp_solicitudes', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_key')->unique();
            $table->string('creation_hash', 64);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requester_name');
            $table->json('person_data');
            $table->string('person_name');
            $table->string('person_document', 30)->nullable()->index();
            $table->text('observation')->nullable();
            $table->decimal('discount', 5, 2)->default(0);
            $table->json('totals');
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
        Schema::create('libreria.cfp_solicitud_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_id');
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('solicitud_id')->references('id')->on('libreria.cfp_solicitudes')->cascadeOnDelete();
            }
            $table->unsignedBigInteger('producto_id');
            $table->string('product_name', 1000);
            $table->string('product_code', 64);
            $table->unsignedInteger('quantity');
            $table->text('observation')->nullable();
            $table->decimal('net_price', 18, 8);
            $table->string('tax_type', 1);
            $table->decimal('gross_price', 18, 2);
            $table->string('income_account', 50);
            $table->boolean('allows_discount');
        });
        Schema::create('libreria.cfp_solicitud_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_id');
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('solicitud_id')->references('id')->on('libreria.cfp_solicitudes')->restrictOnDelete();
            }
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('employee_code')->nullable();
            $table->string('action', 30);
            $table->json('data');
            $table->timestampTz('created_at');
        });
        Schema::create('libreria.cfp_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
        });
        Schema::table('libreria.venta_detalles', function (Blueprint $table) {
            $table->unsignedBigInteger('cfp_solicitud_detalle_id')->nullable();
            $table->unique('cfp_solicitud_detalle_id', 'venta_cfp_detalle_unique');
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('cfp_solicitud_detalle_id', 'venta_cfp_detalle_fk')->references('id')->on('libreria.cfp_solicitud_detalles')->restrictOnDelete();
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
                $table->dropForeign('venta_cfp_detalle_fk');
            }
            $table->dropUnique('venta_cfp_detalle_unique');
            $table->dropColumn('cfp_solicitud_detalle_id');
        });
        Schema::dropIfExists('libreria.cfp_settings');
        Schema::dropIfExists('libreria.cfp_solicitud_eventos');
        Schema::dropIfExists('libreria.cfp_solicitud_detalles');
        Schema::dropIfExists('libreria.cfp_solicitudes');
    }
};
