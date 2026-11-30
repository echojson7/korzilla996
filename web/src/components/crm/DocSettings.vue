<!-- Настройки документов: свои компании (от чьего имени документы — ООО,
     ИП; реквизиты, печать и подпись, подпись в поле «Способ оплаты»),
     шаблоны DOCX (вид, нумератор, своя компания по умолчанию) и
     нумераторы. Подстановки в шаблонах — как в Битрикс24:
     {DocumentNumber}, {MyCompanyRequisiteRqInn}, {RequisiteRqCompanyName}… -->
<script setup lang="ts">
import { computed, onMounted, ref } from "vue";
import { Plus, Pencil, Download, Upload, Trash2, Building2, FileText, Hash, Info } from "@lucide/vue";
import CardBlock from "../tasks/CardBlock.vue";
import Modal from "../messenger/Modal.vue";
import UiSelect from "../UiSelect.vue";
import Checkbox from "../Checkbox.vue";
import HueChip from "../HueChip.vue";
import Requisites from "./Requisites.vue";
import { api, apiUrl, upload, ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";

interface Tpl { id: number; name: string; kind: string; numeratorId: number | null; myCompanyId: number | null; active: boolean; withStamps: boolean; file: { name: string; size: number } | null; fromBitrix: boolean; used: number; sort: number }
interface Num { id: number; name: string; template: string; prefix: string | null; start: number; step: number; length: number; periodic: string | null; next: number; preview: string | null }
interface Mine { id: number; title: string; paymentLabel: string | null; stamp: boolean; sign: boolean }
interface State { templates: Tpl[]; numerators: Num[]; myCompanies: Mine[]; kinds: Record<string, string> }

const state = ref<State | null>(null);
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
const stampKey = ref(0);
async function load() {
  try {
    state.value = await api<State>("GET", "crm/doc-settings");
  } catch (error) {
    fail(error);
  }
}
onMounted(load);
const set = (out: State) => {
  state.value = out;
  stampKey.value++;
};

const showOff = ref(false);
const templates = computed(() => (state.value?.templates ?? []).filter((one) => showOff.value || one.active));
const offCount = computed(() => (state.value?.templates ?? []).filter((one) => !one.active).length);
const numName = (id: number | null) => state.value?.numerators.find((one) => one.id === id)?.name ?? "без номера";
const mineName = (id: number | null) => state.value?.myCompanies.find((one) => one.id === id)?.title ?? "";
const kindOptions = computed(() => Object.entries(state.value?.kinds ?? {}).map(([value, label]) => ({ value, label })));
const PERIODS = [{ value: null, label: "Не сбрасывать" }, { value: "year", label: "Каждый год" }, { value: "month", label: "Каждый месяц" }, { value: "day", label: "Каждый день" }];

/* ---------- Шаблон ---------- */
const tpl = ref<(Partial<Tpl> & { id?: number }) | null>(null);
const tplFile = ref<File | null>(null);
const busy = ref(false);
function editTpl(one: Tpl | null) {
  tpl.value = one ? { ...one } : { name: "", kind: "contract", numeratorId: null, myCompanyId: null, active: true, withStamps: false };
  tplFile.value = null;
}
async function saveTpl() {
  if (!tpl.value) return;
  const form = new FormData();
  form.set("name", tpl.value.name ?? "");
  form.set("kind", tpl.value.kind ?? "other");
  form.set("numerator_id", tpl.value.numeratorId ? String(tpl.value.numeratorId) : "");
  form.set("my_company_id", tpl.value.myCompanyId ? String(tpl.value.myCompanyId) : "");
  form.set("active", tpl.value.active ? "1" : "0");
  form.set("with_stamps", tpl.value.withStamps ? "1" : "0");
  if (tplFile.value) form.set("file", tplFile.value);
  if (!tpl.value.id && !tplFile.value) return toast("Приложите файл шаблона (.docx)", "danger");
  busy.value = true;
  try {
    set(await upload<State>(tpl.value.id ? `crm/doc-templates/${tpl.value.id}` : "crm/doc-templates", form));
    tpl.value = null;
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}
async function removeTpl() {
  if (!tpl.value?.id) return;
  try {
    set(await api<State>("DELETE", `crm/doc-templates/${tpl.value.id}`));
    tpl.value = null;
  } catch (error) {
    fail(error);
  }
}
const tags = ref<string[] | null>(null);
async function showTags(id: number) {
  try {
    tags.value = await api<string[]>("GET", `crm/doc-templates/${id}/placeholders`);
  } catch (error) {
    fail(error);
  }
}

/* ---------- Нумератор ---------- */
const num = ref<(Partial<Num> & { id?: number }) | null>(null);
function editNum(one: Num | null) {
  num.value = one ? { ...one } : { name: "", template: "{NUMBER}", prefix: "", start: 1, step: 1, length: 0, periodic: null, next: 1 };
}
async function saveNum() {
  if (!num.value) return;
  const body = { name: num.value.name, template: num.value.template, prefix: num.value.prefix || null, start: Number(num.value.start) || 0, step: Number(num.value.step) || 1, length: Number(num.value.length) || 0, periodic: num.value.periodic || null, next: Number(num.value.next) || 1 };
  busy.value = true;
  try {
    set(num.value.id ? await api<State>("PATCH", `crm/doc-numerators/${num.value.id}`, body) : await api<State>("POST", "crm/doc-numerators", body));
    num.value = null;
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}

/* ---------- Свои компании ---------- */
async function saveMine(one: Mine, patch: Record<string, string | Blob>) {
  const form = new FormData();
  for (const [key, value] of Object.entries(patch)) form.set(key, value);
  try {
    set(await upload<State>(`crm/my-companies/${one.id}`, form));
  } catch (error) {
    fail(error);
  }
}
function pick(one: Mine, kind: "stamp" | "sign", event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0];
  if (file) saveMine(one, { [kind]: file });
  (event.target as HTMLInputElement).value = "";
}
const size = (bytes: number) => (bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} МБ` : `${Math.max(1, Math.round(bytes / 1024))} КБ`);
</script>

<template>
  <div v-if="!state" class="sheet rounded-2xl px-4 py-10 text-center text-muted">Загружаю…</div>
  <div v-else class="mx-auto flex max-w-5xl flex-col gap-4">
    <CardBlock :icon="Building2" title="Свои компании" :count="state.myCompanies.length">
      <p class="mb-3 text-sm text-muted">От их имени выходят документы: при создании выбирают «от кого», а не копию шаблона. По умолчанию — компания из поля сделки «Способ оплаты».</p>
      <div class="flex flex-col gap-4">
        <div v-for="one in state.myCompanies" :key="one.id" class="rounded-2xl border border-separator p-3">
          <div class="flex flex-wrap items-center gap-3">
            <p class="min-w-0 flex-1 truncate font-semibold">{{ one.title }}</p>
            <label class="flex items-center gap-2 text-sm">«Способ оплаты»
              <input class="input w-48" :value="one.paymentLabel ?? ''" placeholder="как в сделке" @change="saveMine(one, { payment_label: ($event.target as HTMLInputElement).value })" />
            </label>
          </div>
          <div class="mt-3 flex flex-wrap gap-3">
            <div v-for="kind in (['stamp', 'sign'] as const)" :key="kind" class="flex items-center gap-2 rounded-xl bg-surface-secondary p-2 text-sm">
              <img v-if="one[kind]" :key="stampKey" :src="apiUrl(`crm/my-companies/${one.id}/${kind}?v=${stampKey}`)" :alt="kind === 'stamp' ? 'Печать' : 'Подпись'" class="h-14 w-20 object-contain" />
              <span v-else class="flex h-14 w-20 items-center justify-center text-xs text-muted">нет</span>
              <div class="flex flex-col gap-1">
                <span>{{ kind === "stamp" ? "Печать" : "Подпись директора" }}</span>
                <span class="flex gap-1">
                  <label class="button button--ghost button--sm cursor-pointer"><Upload class="size-3.5" />Загрузить<input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" @change="pick(one, kind, $event)" /></label>
                  <button v-if="one[kind]" type="button" class="button button--ghost button--sm button--icon-only" aria-label="Убрать" @click="saveMine(one, { remove: kind })"><Trash2 class="size-3.5" /></button>
                </span>
              </div>
            </div>
          </div>
          <div class="mt-3"><Requisites entity="company" :id="one.id" /></div>
        </div>
      </div>
      <p v-if="!state.myCompanies.length" class="text-sm text-muted">Своих компаний нет — их переносит команда bitrix:requisites.</p>
    </CardBlock>

    <CardBlock :icon="FileText" title="Шаблоны" :count="state.templates.filter((one) => one.active).length">
      <template #actions>
        <button v-if="offCount" type="button" class="button button--ghost button--sm" @click="showOff = !showOff">{{ showOff ? "Скрыть выключенные" : `Выключенные (${offCount})` }}</button>
        <button type="button" class="button button--ghost button--sm -mr-2" @click="editTpl(null)"><Plus class="size-3.5" />Добавить</button>
      </template>
      <div class="divide-y divide-separator">
        <div v-for="one in templates" :key="one.id" class="flex items-center gap-2 py-2 text-sm first:pt-0 last:pb-0" :class="one.active ? '' : 'opacity-60'">
          <span class="min-w-0 flex-1">
            <span class="flex min-w-0 items-center gap-2"><span class="truncate font-medium">{{ one.name }}</span><HueChip :hue="220" class="shrink-0">{{ state.kinds[one.kind] ?? one.kind }}</HueChip></span>
            <span class="block truncate text-xs text-muted">{{ [numName(one.numeratorId), mineName(one.myCompanyId) ? `от ${mineName(one.myCompanyId)}` : "", one.withStamps ? "с печатью" : "", one.used ? `создано ${one.used}` : "", one.file ? size(one.file.size) : "нет файла", one.active ? "" : "выключен"].filter(Boolean).join(" · ") }}</span>
          </span>
          <button type="button" class="button button--ghost button--sm button--icon-only" title="Подстановки в шаблоне" aria-label="Подстановки в шаблоне" @click="showTags(one.id)"><Info class="size-4" /></button>
          <a v-if="one.file" :href="apiUrl(`crm/doc-templates/${one.id}/file`)" class="button button--ghost button--sm button--icon-only" title="Скачать шаблон" aria-label="Скачать шаблон"><Download class="size-4" /></a>
          <button type="button" class="button button--ghost button--sm button--icon-only" title="Изменить" aria-label="Изменить" @click="editTpl(one)"><Pencil class="size-4" /></button>
        </div>
      </div>
    </CardBlock>

    <CardBlock :icon="Hash" title="Нумераторы" :count="state.numerators.length">
      <template #actions>
        <button type="button" class="button button--ghost button--sm -mr-2" @click="editNum(null)"><Plus class="size-3.5" />Добавить</button>
      </template>
      <div class="divide-y divide-separator">
        <div v-for="one in state.numerators" :key="one.id" class="flex items-center gap-2 py-2 text-sm first:pt-0 last:pb-0">
          <span class="min-w-0 flex-1">
            <span class="block truncate font-medium">{{ one.name }}</span>
            <span class="block truncate text-xs text-muted">Следующий: {{ one.preview }}{{ one.periodic ? ` · сброс ${PERIODS.find((p) => p.value === one.periodic)?.label.toLowerCase()}` : "" }}</span>
          </span>
          <button type="button" class="button button--ghost button--sm button--icon-only" title="Изменить" aria-label="Изменить" @click="editNum(one)"><Pencil class="size-4" /></button>
        </div>
      </div>
    </CardBlock>
  </div>

  <Modal :open="!!tpl" :title="tpl?.id ? 'Шаблон' : 'Новый шаблон'" width="max-w-lg" @close="tpl = null">
    <form v-if="tpl && state" id="tpl-form" class="flex flex-col gap-3 text-sm" @submit.prevent="saveTpl">
      <label class="flex flex-col gap-1">Название<input v-model="tpl.name" class="input" maxlength="250" required /></label>
      <label class="flex flex-col gap-1">Вид документа<UiSelect v-model="tpl.kind" :options="kindOptions" size="lg" /></label>
      <label class="flex flex-col gap-1">Нумератор<UiSelect v-model="tpl.numeratorId" :options="[{ value: null, label: 'Без номера' }, ...state.numerators.map((one) => ({ value: one.id, label: `${one.name} — ${one.preview}` }))]" size="lg" /></label>
      <label class="flex flex-col gap-1">От кого по умолчанию<UiSelect v-model="tpl.myCompanyId" :options="[{ value: null, label: 'Как в сделке («Способ оплаты»)' }, ...state.myCompanies.map((one) => ({ value: one.id, label: one.title }))]" size="lg" /></label>
      <div class="flex items-center gap-2"><Checkbox :model-value="!!tpl.withStamps" label="С печатью и подписью" @update:model-value="(v) => tpl && (tpl.withStamps = v)" /><span>С печатью и подписью</span></div>
      <div class="flex items-center gap-2"><Checkbox :model-value="!!tpl.active" label="Включён" @update:model-value="(v) => tpl && (tpl.active = v)" /><span>Включён — виден в карточке сделки</span></div>
      <label class="flex flex-col gap-1">Файл Word (.docx){{ tpl.id ? " — заменить" : "" }}
        <input type="file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" class="input" @change="tplFile = ($event.target as HTMLInputElement).files?.[0] ?? null" />
      </label>
      <p class="text-xs text-muted">Подстановки — как в Битрикс24: {DocumentNumber}, {DocumentCreateTime~d.m.Y}, {MyCompanyRequisiteRqCompanyName}, {MyCompanyRequisiteRqInn}, {MyCompanyBankDetailRqAccNum}, {RequisiteRqCompanyFullName}, {RequisiteRqInn}, {CompanyRequisiteRqDirector~Format=#LAST_NAME# #NAME_SHORT# #SECOND_NAME_SHORT#}, {Title}, {Opportunity}, {UfCrm…} (поля сделки), товары {ProductsProductName} в строке таблицы, итоги {TotalSum}, {TotalSumWords}; печать — картинка с именем {MyCompanyUfStamp}.</p>
    </form>
    <template #footer>
      <button v-if="tpl?.id" type="button" class="button button--ghost mr-auto text-danger" @click="removeTpl">{{ tpl.used ? "Выключить" : "Удалить" }}</button>
      <button type="button" class="button button--ghost" @click="tpl = null">Отмена</button>
      <button type="submit" form="tpl-form" class="button button--primary" :disabled="busy">Сохранить</button>
    </template>
  </Modal>

  <Modal :open="!!num" :title="num?.id ? 'Нумератор' : 'Новый нумератор'" @close="num = null">
    <form v-if="num" id="num-form" class="flex flex-col gap-3 text-sm" @submit.prevent="saveNum">
      <label class="flex flex-col gap-1">Название<input v-model="num.name" class="input" maxlength="200" required /></label>
      <label class="flex flex-col gap-1">Шаблон номера<input v-model="num.template" class="input font-mono" maxlength="200" required />
        <span class="text-xs text-muted">{NUMBER} — число, {PREFIX} — префикс, {DAY}, {MONTH}, {YEAR} — дата документа</span></label>
      <div class="grid grid-cols-2 gap-3">
        <label class="flex flex-col gap-1">Префикс<input v-model="num.prefix" class="input" maxlength="40" /></label>
        <label class="flex flex-col gap-1">Следующее число<input v-model.number="num.next" type="number" min="0" class="input" /></label>
        <label class="flex flex-col gap-1">Цифр (нули слева)<input v-model.number="num.length" type="number" min="0" max="12" class="input" /></label>
        <label class="flex flex-col gap-1">Шаг<input v-model.number="num.step" type="number" min="1" class="input" /></label>
        <label class="flex flex-col gap-1">Начинать с<input v-model.number="num.start" type="number" min="0" class="input" /></label>
        <label class="flex flex-col gap-1">Сброс<UiSelect v-model="num.periodic" :options="PERIODS" size="lg" /></label>
      </div>
    </form>
    <template #footer>
      <button type="button" class="button button--ghost" @click="num = null">Отмена</button>
      <button type="submit" form="num-form" class="button button--primary" :disabled="busy">Сохранить</button>
    </template>
  </Modal>

  <Modal :open="!!tags" title="Подстановки в шаблоне" @close="tags = null">
    <p v-if="tags && !tags.length" class="text-sm text-muted">Подстановок нет — шаблон заполняется как есть.</p>
    <div v-else class="flex flex-wrap gap-1.5">
      <code v-for="one in tags" :key="one" class="rounded-md bg-surface-secondary px-1.5 py-0.5 text-xs">{{ "{" + one + "}" }}</code>
    </div>
  </Modal>
</template>
