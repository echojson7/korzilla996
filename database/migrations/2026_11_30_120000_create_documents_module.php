<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Документы из шаблонов, как в Битрикс24.
 *
 * Реквизиты (crm_requisites) — у компании или контакта, по шаблону
 * «Организация», «ИП» или «Физ. лицо»; основные поля колонками, прочие
 * RQ_* и свои UF_* — в fields под именами Битрикса. Банковские реквизиты —
 * crm_bank_details. Свои компании (ООО, ИП) — crm_companies.is_mine: от
 * чьего имени документ, выбирают при создании, а не копией шаблона.
 *
 * Шаблоны — DOCX с подстановками {DocumentNumber}, {MyCompanyRequisiteRqInn}
 * и т. п. (имена как в Битриксе, поэтому шаблоны Битрикса работают без
 * переделки). Нумераторы — doc_numerators. Готовый документ — в crm_documents
 * (PDF и DOCX), там же регистрация договора: review → approved / rejected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_companies', function (Blueprint $table) {
            $table->boolean('is_mine')->default(false);
            $table->string('stamp_path')->nullable();
            $table->string('sign_path')->nullable();
            $table->string('payment_label', 120)->nullable();
        });

        Schema::create('crm_requisites', function (Blueprint $table) {
            $table->id();
            $table->string('entity_type', 10);
            $table->unsignedBigInteger('entity_id');
            $table->string('preset', 10)->default('company');
            $table->string('name', 250)->nullable();
            $table->string('company_name', 250)->nullable();
            $table->string('company_full_name', 500)->nullable();
            $table->string('inn', 20)->nullable();
            $table->string('kpp', 20)->nullable();
            $table->string('ogrn', 20)->nullable();
            $table->string('ogrnip', 20)->nullable();
            $table->string('okpo', 20)->nullable();
            $table->string('director', 250)->nullable();
            $table->string('director_post', 250)->nullable();
            $table->string('basis', 250)->nullable();
            $table->string('accountant', 250)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('first_name', 100)->nullable();
            $table->string('second_name', 100)->nullable();
            $table->string('address_legal', 500)->nullable();
            $table->string('address_actual', 500)->nullable();
            $table->json('fields')->nullable();
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('sort')->default(500);
            $table->string('external_id', 40)->nullable()->unique();
            $table->timestamps();
            $table->index(['entity_type', 'entity_id']);
            $table->index('inn');
        });

        Schema::create('crm_bank_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requisite_id')->constrained('crm_requisites')->cascadeOnDelete();
            $table->string('name', 250)->nullable();
            $table->string('bank_name', 250)->nullable();
            $table->string('bank_address', 500)->nullable();
            $table->string('bik', 20)->nullable();
            $table->string('account', 40)->nullable();
            $table->string('cor_account', 40)->nullable();
            $table->string('swift', 20)->nullable();
            $table->string('comments', 500)->nullable();
            $table->unsignedInteger('sort')->default(500);
            $table->string('external_id', 40)->nullable()->unique();
            $table->timestamps();
            $table->index('requisite_id');
        });

        Schema::create('doc_numerators', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200);
            $table->string('template', 200)->default('{NUMBER}');
            $table->string('prefix', 40)->nullable();
            $table->unsignedInteger('start')->default(1);
            $table->unsignedInteger('step')->default(1);
            $table->unsignedTinyInteger('length')->default(0);
            $table->string('periodic', 10)->nullable();
            $table->unsignedInteger('next')->default(1);
            $table->string('period', 20)->nullable();
            $table->string('external_id', 40)->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('doc_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 250);
            $table->string('kind', 20)->default('other');
            $table->foreignId('numerator_id')->nullable()->constrained('doc_numerators')->nullOnDelete();
            $table->foreignId('my_company_id')->nullable()->constrained('crm_companies')->nullOnDelete();
            $table->string('path')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->boolean('active')->default(true);
            $table->boolean('with_stamps')->default(false);
            $table->unsignedInteger('sort')->default(500);
            $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('external_id', 40)->nullable()->unique();
            $table->timestamps();
        });

        Schema::table('crm_documents', function (Blueprint $table) {
            $table->foreignId('template_id')->nullable()->constrained('doc_templates')->nullOnDelete();
            $table->string('kind', 20)->nullable();
            $table->unsignedBigInteger('my_company_id')->nullable();
            $table->unsignedBigInteger('requisite_id')->nullable();
            $table->string('docx_path')->nullable();
            $table->string('status', 12)->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('registered_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_comment', 2000)->nullable();
            $table->unsignedBigInteger('smart_item_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('sent_to', 500)->nullable();
            $table->index('status');
        });

        Schema::create('crm_document_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('crm_documents')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->string('text', 2000)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index('document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_document_log');
        Schema::table('crm_documents', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropConstrainedForeignId('template_id');
            $table->dropConstrainedForeignId('registered_by');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['kind', 'my_company_id', 'requisite_id', 'docx_path', 'status', 'registered_at', 'reviewed_at', 'review_comment', 'smart_item_id', 'sent_at', 'sent_to']);
        });
        Schema::dropIfExists('doc_templates');
        Schema::dropIfExists('doc_numerators');
        Schema::dropIfExists('crm_bank_details');
        Schema::dropIfExists('crm_requisites');
        Schema::table('crm_companies', function (Blueprint $table) {
            $table->dropColumn(['is_mine', 'stamp_path', 'sign_path', 'payment_label']);
        });
    }
};
