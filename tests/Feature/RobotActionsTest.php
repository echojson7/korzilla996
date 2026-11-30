<?php

namespace Tests\Feature;

use App\Models\CrmPipeline;
use App\Models\CrmRobot;
use App\Models\CrmRobotRun;
use App\Models\CrmStage;
use App\Models\Task;
use App\Models\User;
use App\Support\Bitrix\ImportRobots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Действия роботов для БП «Весь процесс»: подзадачи, «для каждого товара», товары, счёт, «один раз», регистрация. */
class RobotActionsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $role = 'staff'): User
    {
        return User::query()->create(['name' => $name, 'email' => mb_strtolower(str_replace(' ', '.', $name)).'@k.ru', 'password' => 'secret-pass-123', 'role' => $role, 'is_active' => true]);
    }

    private function product(string $name, float $price, string $external): int
    {
        return DB::table('crm_products')->insertGetId(['name' => $name, 'price' => $price, 'external_id' => $external, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_subtasks_each_product_products_invoice_and_once(): void
    {
        $pipeline = CrmPipeline::query()->where('entity', 'deal')->first();
        $stages = $pipeline->stages()->orderBy('sort')->get()->values();
        $admin = $this->user('Ада Админ', 'admin');
        $site = $this->product('Сайт по тарифу Lite', 30000, 'p1');
        $netcat = $this->product('Лицензия Netcat', 5000, 'p2');
        $robot = fn (array $data) => $this->actingAs($admin)->postJson('/api/crm/robots', $data + ['stage_id' => $stages[1]->id])->assertCreated()->json('data.id');

        $parent = $robot(['type' => 'task', 'title' => 'Главная', 'settings' => ['title' => 'Создание сайта {{Название}}', 'responsible' => ['responsible']]]);
        $robot(['type' => 'task', 'title' => 'По товарам', 'settings' => ['title' => 'Настроить: {{Товар}} ({{Сумма товара}})', 'responsible' => ['responsible'],
            'parent_robots' => [$parent], 'each_product' => true, 'product_rules' => [['field' => 'product', 'op' => '!contain', 'value' => 'netcat', 'join' => 'and']]]]);
        $robot(['type' => 'products', 'title' => 'Добавить Netcat', 'settings' => ['mode' => 'add', 'product_id' => $netcat, 'quantity' => '2', 'price' => '', 'recalc' => true]]);
        $robot(['type' => 'invoice', 'title' => 'Счёт', 'settings' => ['responsible' => ['responsible'], 'pay_days' => '3']]);
        $robot(['type' => 'task', 'title' => 'Акт', 'settings' => ['title' => 'Акт', 'responsible' => ['responsible'], 'once' => true]]);

        $deal = $this->actingAs($admin)->postJson('/api/crm/deals', ['title' => 'Пекарня', 'amount' => 1])->json('data.id');
        DB::table('crm_product_rows')->insert(['owner_type' => 'deal', 'owner_id' => $deal, 'product_id' => $site, 'name' => 'Сайт по тарифу Lite', 'price' => 30000, 'quantity' => 1, 'sort' => 10]);
        $this->actingAs($admin)->postJson("/api/crm/deals/{$deal}/move", ['stage_id' => $stages[1]->id])->assertOk();

        $main = Task::query()->where('title', 'Создание сайта Пекарня')->firstOrFail();
        $child = Task::query()->where('title', 'like', 'Настроить:%')->firstOrFail();
        $this->assertSame('Настроить: Сайт по тарифу Lite (30000)', $child->title);
        $this->assertSame($main->id, (int) $child->parent_id);
        $this->assertSame(1, Task::query()->where('title', 'like', 'Настроить:%')->count());

        $this->assertSame(2, DB::table('crm_product_rows')->where('owner_type', 'deal')->where('owner_id', $deal)->count());
        $this->assertSame(40000.0, (float) DB::table('crm_deals')->where('id', $deal)->value('amount'));
        $invoice = DB::table('crm_invoices')->where('deal_id', $deal)->first();
        $this->assertSame(40000.0, (float) $invoice->amount);
        $this->assertSame(2, DB::table('crm_product_rows')->where('owner_type', 'invoice')->where('owner_id', $invoice->id)->count());
        $run = CrmRobotRun::query()->where('robot_id', $parent)->firstOrFail();
        $this->assertSame(['task', $main->id], [$run->ref_type, $run->ref_id]);

        /* Вернули на стадию: «Акт» второй раз не ставится. */
        $this->actingAs($admin)->postJson("/api/crm/deals/{$deal}/move", ['stage_id' => $stages[0]->id])->assertOk();
        $this->actingAs($admin)->postJson("/api/crm/deals/{$deal}/move", ['stage_id' => $stages[1]->id])->assertOk();
        $this->assertSame(1, Task::query()->where('title', 'Акт')->count());
        $this->assertSame(2, Task::query()->where('title', 'Создание сайта Пекарня')->count());
    }

    public function test_register_robot_and_document_placeholders(): void
    {
        $pipeline = CrmPipeline::query()->where('entity', 'deal')->first();
        $stages = $pipeline->stages()->orderBy('sort')->get()->values();
        $admin = $this->user('Ада Админ', 'admin');
        $deal = $this->actingAs($admin)->postJson('/api/crm/deals', ['title' => 'Пекарня', 'amount' => 1000])->json('data.id');
        $doc = DB::table('crm_documents')->insertGetId(['title' => 'Договор № 15-МКМ', 'number' => '15-МКМ', 'kind' => 'contract', 'owner_type' => 'deal', 'owner_id' => $deal, 'created_at' => '2026-11-30 10:00:00', 'updated_at' => now()]);
        $this->actingAs($admin)->postJson('/api/crm/robots', ['stage_id' => $stages[1]->id, 'type' => 'register', 'title' => 'Регистрация', 'settings' => ['kind' => 'contract', 'comment' => 'Срочно']])->assertCreated();
        $this->actingAs($admin)->postJson('/api/crm/robots', ['stage_id' => $stages[1]->id, 'type' => 'task', 'title' => 'Журнал', 'settings' => ['title' => 'Договор {{Номер договора}} от {{Дата договора}}', 'responsible' => ['responsible']]])->assertCreated();
        $this->actingAs($admin)->postJson("/api/crm/deals/{$deal}/move", ['stage_id' => $stages[1]->id])->assertOk();

        $this->assertSame('review', DB::table('crm_documents')->where('id', $doc)->value('status'));
        $this->assertTrue(Task::query()->where('title', 'Договор 15-МКМ от 30.11.2026')->exists());
    }

    public function test_import_maps_generator_mail_products_and_subtasks(): void
    {
        $pipeline = CrmPipeline::query()->create(['entity' => 'deal', 'title' => 'Сайты', 'external_id' => '2']);
        $work = CrmStage::query()->create(['pipeline_id' => $pipeline->id, 'title' => 'В работе', 'sort' => 10, 'external_id' => 'C2:WORK']);
        $tpl = DB::table('doc_templates')->insertGetId(['name' => 'Лист описи', 'kind' => 'inventory', 'external_id' => 't90', 'active' => true, 'path' => 'doc-templates/1.docx', 'created_at' => now(), 'updated_at' => now()]);
        $this->product('Lite пакет 90', 9000, '205184');

        $template = ['ID' => '260', 'TEMPLATE' => [[
            'Type' => 'SequentialWorkflowActivity', 'Children' => [
                ['Type' => 'CrmDealStageListenActivity', 'Properties' => ['WaitForState' => ['C2:WORK']]],
                ['Type' => 'rest_4ede09fe9202bea13f0048fcf9ad20ce', 'Name' => 'A21', 'Properties' => ['Title' => 'Создание листа описи ИП', 'tmpId' => '7392']],
                ['Type' => 'MailActivity', 'Name' => 'M1', 'Properties' => ['Title' => 'Письмо', 'MailSubject' => 'Лист описи {=Document:COMPANY_TITLE}', 'MailText' => "Скачать {=A21:publicLink}\nНомер {=A21:docNumber}", 'MailUserToArray' => ['{=Document:ASSIGNED_BY_EMAIL}']]],
                ['Type' => 'rest_4ede09fe9202bea13f0048fcf9ad20ce', 'Name' => 'A22', 'Properties' => ['Title' => 'Создать договор на моб.прил ООО', 'tmpId' => '68176']],
                ['Type' => 'CrmAddProductRow', 'Name' => 'P1', 'Properties' => ['Title' => 'Доб товар', 'ProductId' => '205184', 'RowQuantity' => '1']],
                ['Type' => 'CrmRemoveProductRow', 'Name' => 'P2', 'Properties' => ['Title' => 'Удалить товары']],
                ['Type' => 'StartWorkflowActivity', 'Name' => 'S1', 'Properties' => ['Title' => 'Регистрация договора', 'TemplateId' => '716']],
                ['Type' => 'CrmConvertDocumentActivity', 'Name' => 'I1', 'Properties' => ['Title' => 'Счёт', 'Responsible' => ['{=Document:ASSIGNED_BY_ID}']]],
                ['Type' => 'Task2Activity', 'Name' => 'A11', 'Properties' => ['Title' => 'Главная', 'Fields' => ['TITLE' => 'Главная', 'RESPONSIBLE_ID' => 'author']]],
                ['Type' => 'Task2Activity', 'Name' => 'A12', 'Properties' => ['Title' => 'Дочерняя', 'Fields' => ['TITLE' => 'Дочерняя', 'RESPONSIBLE_ID' => 'author', 'PARENT_ID' => '{=A11:TaskId}']]],
                ['Type' => 'Task2Activity', 'Name' => 'A13', 'Properties' => ['Title' => 'Ещё', 'Fields' => ['TITLE' => 'Ещё', 'RESPONSIBLE_ID' => 'author']]],
                ['Type' => 'WebHookActivity', 'Name' => 'W1', 'Properties' => ['Title' => 'вебхук: сделать задачу дочерней', 'Handler' => 'https://start.korzilla.ru/rest/?method=tasksetparrent&parrenttaskID={=A11:TaskId}&taskID={=A13:TaskId}&isNaked=1']],
                ['Type' => 'IfElseActivity', 'Children' => [
                    ['Type' => 'IfElseBranchActivity', 'Properties' => ['Title' => 'нет акта', 'propertyvariablecondition' => [['akt', '=', 'N', '0']]], 'Children' => [
                        ['Type' => 'Task2Activity', 'Name' => 'A14', 'Properties' => ['Title' => 'Акт', 'Fields' => ['TITLE' => 'Акт', 'RESPONSIBLE_ID' => 'author']]],
                    ]],
                ]],
                ['Type' => 'IfElseActivity', 'Children' => [
                    ['Type' => 'IfElseBranchActivity', 'Properties' => ['Title' => 'уник', 'propertyvariablecondition' => [['unikDesign', '=', 'Y', '0']]], 'Children' => [
                        ['Type' => 'IMNotifyActivity', 'Name' => 'N1', 'Properties' => ['Title' => 'Дизайн', 'MessageUserTo' => ['author'], 'MessageSite' => 'Уникальный дизайн']],
                    ]],
                ]],
            ],
        ]]];
        $result = (new ImportRobots)->run($template);
        $this->assertSame(0, CrmRobot::query()->where('type', 'bitrix')->count());
        $this->assertFalse(CrmRobot::query()->where('title', 'вебхук: сделать задачу дочерней')->exists());

        $list = CrmRobot::query()->where('title', 'Создание листа описи ИП')->firstOrFail();
        $this->assertSame(['document', $tpl], [$list->type, $list->settings['template_id']]);
        $mobile = CrmRobot::query()->where('title', 'Создать договор на моб.прил ООО')->firstOrFail();
        $this->assertNull($mobile->settings['template_id']);
        $this->assertStringContainsString('68176', $mobile->note);

        $mail = CrmRobot::query()->where('type', 'mail')->firstOrFail();
        $this->assertSame(['responsible'], $mail->settings['to_users']);
        $this->assertSame("Скачать {{Ссылка листа описи}}\nНомер {{Номер листа описи}}", $mail->settings['text']);
        $this->assertSame('Лист описи {{Компания}}', $mail->settings['subject']);

        $this->assertSame('add', CrmRobot::query()->where('title', 'Доб товар')->value('settings')['mode']);
        $this->assertSame('clear', CrmRobot::query()->where('title', 'Удалить товары')->value('settings')['mode']);
        $this->assertSame('register', CrmRobot::query()->where('title', 'Регистрация договора')->value('type'));
        $this->assertSame('invoice', CrmRobot::query()->where('title', 'Счёт')->value('type'));

        $main = CrmRobot::query()->where('title', 'Главная')->value('id');
        $this->assertSame([$main], CrmRobot::query()->where('title', 'Дочерняя')->first()->settings['parent_robots']);
        $this->assertSame([$main], CrmRobot::query()->where('title', 'Ещё')->first()->settings['parent_robots']);
        $act = CrmRobot::query()->where('title', 'Акт')->firstOrFail();
        $this->assertTrue($act->settings['once']);
        $this->assertNull($act->conditions);
        $design = CrmRobot::query()->where('title', 'Дизайн')->firstOrFail();
        $this->assertSame(['страниц', 'графических'], array_column($design->conditions, 'value'));
        $this->assertGreaterThanOrEqual(10, $result['active']);
    }
}
