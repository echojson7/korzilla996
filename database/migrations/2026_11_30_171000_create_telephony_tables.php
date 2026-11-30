<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Телефония портала (замена телефонии Битрикс24):
 * - telephony_lines — линии (номера) компании: подпись, кто принимает
 *   звонок, если АТС не сказала внутренний номер;
 * - users.phone_ext — внутренний номер сотрудника в АТС;
 * - calls — журнал звонков: один звонок — одна строка, события провайдера
 *   (начало, ответ, конец, запись) обновляют её по provider + external_id;
 *   привязка к CRM колонками lead/contact/company/deal — звонок виден
 *   во всех карточках, к которым относится;
 * - crm_phones — номера лидов, контактов и компаний одними цифрами
 *   (10 цифр для России): поиск звонящего за один запрос по индексу,
 *   а не перебором 270 тысяч карточек.
 *
 * Перенос истории звонков из Битрикс24 (если будет) пишет в ту же
 * таблицу calls с provider = 'bitrix24'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telephony_lines', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('title', 120)->nullable();
            $table->string('provider', 30)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->string('external_id', 60)->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_ext', 20)->nullable()->index();
        });

        Schema::create('calls', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30);
            $table->string('external_id', 120);
            $table->string('direction', 3);
            $table->string('status', 12)->default('ringing');
            $table->string('phone', 32)->nullable();
            $table->string('phone_raw', 64)->nullable();
            $table->foreignId('line_id')->nullable()->constrained('telephony_lines')->nullOnDelete();
            $table->string('line_number', 40)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ext', 20)->nullable();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('crm_contacts')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('crm_companies')->nullOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('crm_deals')->nullOnDelete();
            $table->boolean('lead_created')->default(false);
            $table->timestamp('started_at');
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration')->default(0);
            $table->text('record_url')->nullable();
            $table->string('record_id', 120)->nullable();
            $table->string('reason', 120)->nullable();
            $table->text('comment')->nullable();
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->timestamps();
            $table->unique(['provider', 'external_id']);
            $table->index('started_at');
            $table->index(['user_id', 'started_at']);
            $table->index(['phone', 'started_at']);
            $table->index('lead_id');
            $table->index('contact_id');
            $table->index('company_id');
            $table->index('deal_id');
        });

        Schema::create('crm_phones', function (Blueprint $table) {
            $table->string('phone', 32);
            $table->string('entity', 10);
            $table->unsignedBigInteger('entity_id');
            $table->primary(['phone', 'entity', 'entity_id']);
            $table->index(['entity', 'entity_id']);
        });

        /* Сами номера — artisan telephony:phones (пачками, без долгой блокировки базы;
           дальше его раз в сутки зовёт планировщик). */
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_phones');
        Schema::dropIfExists('calls');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['phone_ext']);
            $table->dropColumn('phone_ext');
        });
        Schema::dropIfExists('telephony_lines');
    }
};
