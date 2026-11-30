<?php

use App\Support\Documents\Numerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* Вид у документов, перенесённых из Битрикс24, — по названию шаблона (для фильтра в разделе «Документы»). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('crm_documents')->whereNull('kind')->distinct()->pluck('template') as $template) {
            DB::table('crm_documents')->whereNull('kind')->where('template', $template)->update(['kind' => Numerator::kindOf((string) ($template ?? ''))]);
        }
        DB::table('crm_documents')->whereNull('kind')->whereNull('template')->update(['kind' => 'other']);
    }

    public function down(): void {}
};
