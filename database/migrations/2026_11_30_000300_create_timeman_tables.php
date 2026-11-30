<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Учёт рабочего времени как в Битрикс24: рабочий день сотрудника (начал,
 * закончил), перерывы, опоздание по графику (config portal.timeman),
 * правки дня руководителем с причиной — журналом. date — дата в поясе
 * компании, время — UTC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            /* open — идёт, paused — перерыв, closed — закончен. */
            $table->string('status', 8)->default('open');
            /* Сумма закрытых перерывов, секунды. */
            $table->unsignedInteger('break_seconds')->default(0);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->boolean('auto_closed')->default(false);
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('edit_reason', 500)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'date']);
            $table->index('date');
        });

        Schema::create('work_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('day_id')->constrained('work_days')->cascadeOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->index('day_id');
        });

        Schema::create('work_day_edits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('day_id')->constrained('work_days')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 500);
            $table->json('before')->nullable();
            $table->json('after');
            $table->timestamp('created_at')->nullable();
            $table->index('day_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_day_edits');
        Schema::dropIfExists('work_breaks');
        Schema::dropIfExists('work_days');
    }
};
