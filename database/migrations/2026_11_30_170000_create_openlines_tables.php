<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Открытые линии — чат с сайта (и Telegram), как в Битрикс24.
 *
 * openlines — линия и её настройки (очередь, распределение, тексты,
 * рабочее время, оценка, CRM, сайты, вид виджета); openline_operators —
 * очередь операторов; openline_visitors — посетитель с токеном виджета;
 * openline_sessions — диалог: переписка лежит в чате мессенджера
 * (chats.entity = «openline:{id}», messages; у сообщений посетителя
 * user_id = null и meta.from = visitor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('openlines', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('bitrix_id')->nullable()->unique();
            $table->string('title', 250);
            $table->boolean('active')->default(true);
            /* all — всем сразу, evenly — равномерно, strictly — строго по порядку. */
            $table->string('queue_type', 16)->default('all');
            /* Сколько секунд ждать, пока оператор примет, прежде чем отдать следующему. */
            $table->unsignedInteger('queue_time')->default(60);
            /* none — без CRM, lead — создавать лид по первому сообщению. */
            $table->string('crm_mode', 16)->default('lead');
            /* Домены сайтов, с которых можно открыть виджет (пусто — с любых). */
            $table->json('sites')->nullable();
            /* Тексты: welcome, offline, no_answer, close, auto_close, vote, vote_like, vote_dislike. */
            $table->json('texts')->nullable();
            /* Рабочее время: enabled, from, to, timezone, dayoff[], holidays[]. */
            $table->json('worktime')->nullable();
            /* Вид виджета: color, title, subtitle, button, position, operator_name, ask_contacts. */
            $table->json('widget')->nullable();
            /* Прочее: vote, welcome, auto_close_time, full_close_time, no_answer_time. */
            $table->json('options')->nullable();
            /* Telegram: токен бота и секрет вебхука (зашифровано ключом приложения). */
            $table->text('telegram')->nullable();
            $table->unsignedInteger('sort')->default(100);
            $table->timestamps();
        });

        Schema::create('openline_operators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('openline_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['openline_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('openline_visitors', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('name', 200)->nullable();
            $table->string('phone', 100)->nullable();
            $table->string('email', 200)->nullable();
            $table->string('page', 1000)->nullable();
            $table->string('referrer', 1000)->nullable();
            $table->json('utm')->nullable();
            $table->string('ip', 64)->nullable();
            $table->string('user_agent', 500)->nullable();
            /* telegram:{chat_id} или bitrix:{id} — откуда посетитель, если не виджет. */
            $table->string('external_id', 100)->nullable()->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('openline_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('bitrix_id')->nullable()->unique();
            $table->foreignId('openline_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visitor_id')->constrained('openline_visitors')->cascadeOnDelete();
            $table->foreignId('chat_id')->nullable()->constrained()->nullOnDelete();
            /* widget, telegram, bitrix */
            $table->string('source', 16)->default('widget');
            /* new — открыл чат, queued — ждёт оператора, active — у оператора, closed. */
            $table->string('status', 8)->default('new');
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            /* Кому сейчас предложен диалог (null при «всем сразу») и с какого момента. */
            $table->foreignId('offered_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('offered_at')->nullable();
            /* Кому уже предлагали по кругу: [user_id, …]. */
            $table->json('offered_log')->nullable();
            $table->timestamp('first_message_at')->nullable();
            $table->timestamp('first_answer_at')->nullable();
            $table->unsignedInteger('answer_seconds')->nullable();
            $table->timestamp('last_message_at')->nullable();
            /* Последнее сообщение посетителя и последнее прочитанное оператором. */
            $table->unsignedBigInteger('last_visitor_message_id')->default(0);
            $table->unsignedBigInteger('operator_read_id')->default(0);
            $table->unsignedBigInteger('visitor_read_id')->default(0);
            $table->string('rating', 8)->nullable();
            $table->string('rating_comment', 1000)->nullable();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'openline_id']);
            $table->index(['operator_id', 'status']);
            $table->index(['visitor_id', 'openline_id']);
            $table->index('last_message_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('openline_sessions');
        Schema::dropIfExists('openline_visitors');
        Schema::dropIfExists('openline_operators');
        Schema::dropIfExists('openlines');
    }
};
