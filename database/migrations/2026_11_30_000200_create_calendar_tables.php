<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Календарь как в Битрикс24: календари (личные, компании, отделов),
 * события с повтором и участниками, привязка к сделке, лиду, контакту
 * и компании CRM. Время — UTC; у событий «весь день» — даты (полночь UTC
 * значит «этот день», без часового пояса), ends_at — последний день.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_sections', function (Blueprint $table) {
            $table->id();
            /* user — личный (owner_id — сотрудник), company — компании, dept — отдела (owner_id — отдел). */
            $table->string('type', 16);
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('title', 160);
            $table->string('color', 9)->default('#3b82f6');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('external_id', 40)->nullable()->unique();
            $table->timestamps();
            $table->index(['type', 'owner_id']);
        });

        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('section_id')->constrained('calendar_sections')->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->string('location', 255)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('all_day')->default(false);
            /* Повтор: {freq: daily|weekly|monthly|yearly, interval, byday: [MO…], until: дата, count}. */
            $table->json('rrule')->nullable();
            /* Пропущенные повторы: даты начала (ГГГГ-ММ-ДД). */
            $table->json('exdates')->nullable();
            /* Конец последнего повтора (null — без конца): отбор по периоду без разворота всех серий. */
            $table->dateTime('repeat_until')->nullable();
            $table->boolean('private')->default(false);
            $table->string('importance', 8)->default('normal');
            $table->string('color', 9)->nullable();
            $table->foreignId('organizer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('crm_companies')->nullOnDelete();
            $table->string('external_id', 40)->nullable()->unique();
            $table->timestamps();
            $table->index(['starts_at']);
            $table->index(['section_id', 'starts_at']);
            $table->index('deal_id');
            $table->index('lead_id');
            $table->index('contact_id');
            $table->index('company_id');
        });

        Schema::create('calendar_attendees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            /* host — организатор, accepted, declined, pending — ждёт ответа. */
            $table->string('status', 10)->default('pending');
            $table->timestamp('answered_at')->nullable();
            $table->unique(['event_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_attendees');
        Schema::dropIfExists('calendar_events');
        Schema::dropIfExists('calendar_sections');
    }
};
