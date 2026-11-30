<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Что сделал запуск робота: задача, документ, счёт, сделка (ref_type +
 * ref_id). Нужно следующим роботам: подзадача к задаче другого робота,
 * номер документа, который сделал робот, «только один раз для сделки».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_robot_runs', function (Blueprint $table) {
            $table->string('ref_type', 20)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->index(['entity', 'entity_id', 'robot_id']);
        });
    }

    public function down(): void
    {
        Schema::table('crm_robot_runs', function (Blueprint $table) {
            $table->dropIndex(['entity', 'entity_id', 'robot_id']);
            $table->dropColumn(['ref_type', 'ref_id']);
        });
    }
};
