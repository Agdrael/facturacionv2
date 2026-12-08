<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('libreria.requisiciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('venta_id')->unique();
            $table->unsignedBigInteger('venta_dte_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->text('observation')->nullable();
            $table->timestampsTz();
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('venta_id')->references('id')->on('libreria.ventas')->restrictOnDelete();
                $table->foreign('venta_dte_id')->references('id')->on('libreria.venta_dtes')->restrictOnDelete();
            }
        });
        Schema::create('libreria.requisicion_detalles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('requisicion_id')->index();
            $table->unsignedBigInteger('venta_detalle_id')->unique();
            $table->uuid('line_key');
            $table->unsignedInteger('department_id');
            $table->string('department_name');
            $table->string('requester_id', 100);
            $table->string('requester_name');
            $table->string('requester_code')->nullable();
            $table->string('authorizer_id', 100);
            $table->string('authorizer_name');
            $table->string('authorizer_code')->nullable();
            $table->text('observation')->nullable();
            $table->unique(['requisicion_id', 'line_key']);
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                $table->foreign('requisicion_id')->references('id')->on('libreria.requisiciones')->restrictOnDelete();
                $table->foreign('venta_detalle_id')->references('id')->on('libreria.venta_detalles')->restrictOnDelete();
            }
        });
        Schema::create('libreria.requisition_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('libreria.requisition_settings');
        Schema::dropIfExists('libreria.requisicion_detalles');
        Schema::dropIfExists('libreria.requisiciones');
    }
};
