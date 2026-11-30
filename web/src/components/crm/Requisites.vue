<!-- Реквизиты компании или контакта, как в Битрикс24: наборы «Организация»,
     «ИП», «Физ. лицо» (основной — первым, он идёт в документы), у каждого —
     банковские счета. Править может тот, кто может менять сделки клиента;
     реквизиты своих компаний — право «Настраивать шаблоны». -->
<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { Landmark, Plus, Pencil, Trash2, Star, Copy } from "@lucide/vue";
import CardBlock from "../tasks/CardBlock.vue";
import Modal from "../messenger/Modal.vue";
import Segmented from "../Segmented.vue";
import { api, ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";
import { copy } from "./links";
import { PRESETS, type BankDetail, type Requisite, type RequisiteField } from "../../lib/documents";

const props = defineProps<{ entity: "company" | "contact"; id: number }>();
const rows = ref<Requisite[]>([]);
const fields = ref<RequisiteField[]>([]);
const canEdit = ref(false);
const loaded = ref(false);
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");

async function load() {
  try {
    const out = await api<{ rows: Requisite[]; fields: RequisiteField[]; canEdit: boolean }>("GET", `crm/requisites?entity=${props.entity}&id=${props.id}`);
    rows.value = out.rows;
    fields.value = out.fields;
    canEdit.value = out.canEdit;
  } catch (error) {
    fail(error);
  } finally {
    loaded.value = true;
  }
}
watch(() => [props.entity, props.id], load, { immediate: true });

const lines = (one: Requisite) =>
  [
    ["ИНН", one.inn], ["КПП", one.kpp], [one.preset === "ip" ? "ОГРНИП" : "ОГРН", one.preset === "ip" ? one.ogrnip || one.ogrn : one.ogrn || one.ogrnip], ["ОКПО", one.okpo],
    [one.directorPost || "Руководитель", one.director], ["Действует на основании", one.basis], ["Юридический адрес", one.addressLegal], ["Фактический адрес", one.addressActual],
    ...fields.value.map((f) => [f.title, one.fields?.[f.code] == null ? "" : String(one.fields[f.code])]),
  ].filter(([, value]) => value) as [string, string][];
const titleOf = (one: Requisite) => one.companyName || [one.lastName, one.firstName, one.secondName].filter(Boolean).join(" ") || one.name || PRESETS[one.preset];

/* ---------- Правка ---------- */
type Draft = Record<string, string> & { preset: Requisite["preset"] };
const TEXT: [string, string][] = [
  ["companyName", "Краткое название"], ["companyFullName", "Полное название"], ["inn", "ИНН"], ["kpp", "КПП"], ["ogrn", "ОГРН"], ["ogrnip", "ОГРНИП"], ["okpo", "ОКПО"],
  ["lastName", "Фамилия"], ["firstName", "Имя"], ["secondName", "Отчество"],
  ["director", "Руководитель (ФИО)"], ["directorPost", "Должность руководителя"], ["basis", "Действует на основании"], ["accountant", "Главный бухгалтер"],
  ["addressLegal", "Юридический адрес"], ["addressActual", "Фактический адрес"],
];
const shown = (key: string, preset: string) => {
  if (preset === "company") return !["lastName", "firstName", "secondName", "ogrnip"].includes(key);
  if (preset === "ip") return !["kpp", "ogrn", "directorPost", "basis", "accountant"].includes(key);
  return ["lastName", "firstName", "secondName", "inn", "addressLegal", "addressActual"].includes(key);
};
const snake = (key: string) => key.replace(/[A-Z]/g, (c) => `_${c.toLowerCase()}`);
const editing = ref<Requisite | "new" | null>(null);
const draft = ref<Draft>({ preset: "company" });
const extra = ref<Record<string, string>>({});
const busy = ref(false);
function edit(one: Requisite | "new") {
  editing.value = one;
  const src = one === "new" ? null : one;
  draft.value = { preset: src?.preset ?? (props.entity === "contact" ? "person" : "company") } as Draft;
  for (const [key] of TEXT) draft.value[key] = ((src as unknown as Record<string, string | null>)?.[key] ?? "") as string;
  extra.value = Object.fromEntries(Object.entries(src?.fields ?? {}).map(([k, v]) => [k, v == null ? "" : String(v)]));
}
async function save() {
  if (!editing.value) return;
  const body: Record<string, unknown> = { preset: draft.value.preset, fields: extra.value };
  for (const [key] of TEXT) body[snake(key)] = draft.value[key] ?? "";
  busy.value = true;
  try {
    rows.value = editing.value === "new"
      ? await api<Requisite[]>("POST", "crm/requisites", { ...body, entity: props.entity, id: props.id })
      : await api<Requisite[]>("PATCH", `crm/requisites/${editing.value.id}`, body);
    editing.value = null;
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}
async function makeDefault(one: Requisite) {
  try {
    rows.value = await api<Requisite[]>("PATCH", `crm/requisites/${one.id}`, { is_default: true });
  } catch (error) {
    fail(error);
  }
}
const removing = ref<Requisite | null>(null);
async function remove() {
  if (!removing.value) return;
  try {
    rows.value = await api<Requisite[]>("DELETE", `crm/requisites/${removing.value.id}`);
    removing.value = null;
  } catch (error) {
    fail(error);
  }
}

/* ---------- Банковские счета ---------- */
const BANK: [keyof BankDetail, string][] = [["bankName", "Банк"], ["bik", "БИК"], ["account", "Расчётный счёт"], ["corAccount", "Корр. счёт"], ["bankAddress", "Адрес банка"], ["swift", "SWIFT"]];
const bankEditing = ref<{ requisite: Requisite; bank: BankDetail | null } | null>(null);
const bankDraft = ref<Record<string, string>>({});
function editBank(requisite: Requisite, bank: BankDetail | null) {
  bankEditing.value = { requisite, bank };
  bankDraft.value = Object.fromEntries(BANK.map(([key]) => [key, (bank?.[key] as string | null) ?? ""]));
}
async function saveBank() {
  if (!bankEditing.value) return;
  const body = Object.fromEntries(Object.entries(bankDraft.value).map(([k, v]) => [snake(k), v]));
  busy.value = true;
  try {
    const { requisite, bank } = bankEditing.value;
    rows.value = bank ? await api<Requisite[]>("PATCH", `crm/bank-details/${bank.id}`, body) : await api<Requisite[]>("POST", `crm/requisites/${requisite.id}/banks`, body);
    bankEditing.value = null;
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}
async function removeBank(bank: BankDetail) {
  try {
    rows.value = await api<Requisite[]>("DELETE", `crm/bank-details/${bank.id}`);
    bankEditing.value = null;
  } catch (error) {
    fail(error);
  }
}
const copyAll = (one: Requisite) => {
  const text = [titleOf(one), ...lines(one).map(([k, v]) => `${k}: ${v}`), ...one.banks.flatMap((b) => BANK.filter(([key]) => b[key]).map(([key, label]) => `${label}: ${b[key]}`))].join("\n");
  copy(text, () => toast("Реквизиты скопированы", "success"));
};
const presetItems = computed(() => Object.entries(PRESETS).map(([key, label]) => ({ key, label })));
</script>

<template>
  <CardBlock v-if="loaded && (rows.length || canEdit)" :icon="Landmark" title="Реквизиты" :count="rows.length || null">
    <template v-if="canEdit" #actions>
      <button type="button" class="button button--ghost button--sm -mr-2" @click="edit('new')"><Plus class="size-3.5" />Добавить</button>
    </template>
    <p v-if="!rows.length" class="text-sm text-muted">Реквизитов нет. Они нужны для договоров и счетов.</p>
    <div class="flex flex-col gap-4">
      <div v-for="one in rows" :key="one.id" class="rounded-2xl border border-separator p-3">
        <div class="flex items-start gap-2">
          <div class="min-w-0 flex-1">
            <p class="truncate font-medium">{{ titleOf(one) }}</p>
            <p class="text-xs text-muted">{{ PRESETS[one.preset] }}{{ one.isDefault && rows.length > 1 ? " · основные" : "" }}</p>
          </div>
          <button type="button" class="button button--ghost button--sm button--icon-only" title="Скопировать" aria-label="Скопировать реквизиты" @click="copyAll(one)"><Copy class="size-4" /></button>
          <template v-if="canEdit">
            <button v-if="!one.isDefault" type="button" class="button button--ghost button--sm button--icon-only" title="Сделать основными" aria-label="Сделать основными" @click="makeDefault(one)"><Star class="size-4" /></button>
            <button type="button" class="button button--ghost button--sm button--icon-only" title="Изменить" aria-label="Изменить" @click="edit(one)"><Pencil class="size-4" /></button>
            <button type="button" class="button button--ghost button--sm button--icon-only" title="Удалить" aria-label="Удалить" @click="removing = one"><Trash2 class="size-4" /></button>
          </template>
        </div>
        <dl class="mt-2 grid grid-cols-[minmax(0,10rem)_1fr] gap-x-3 gap-y-1 text-sm">
          <template v-for="[label, value] in lines(one)" :key="label"><dt class="truncate text-muted">{{ label }}</dt><dd class="min-w-0 break-words">{{ value }}</dd></template>
        </dl>
        <div v-for="bank in one.banks" :key="bank.id" class="mt-2 rounded-xl bg-surface-secondary px-3 py-2 text-sm">
          <div class="flex items-center gap-2">
            <span class="min-w-0 flex-1 truncate font-medium">{{ bank.bankName || bank.name || "Банковский счёт" }}</span>
            <button v-if="canEdit" type="button" class="button button--ghost button--sm button--icon-only" title="Изменить счёт" aria-label="Изменить счёт" @click="editBank(one, bank)"><Pencil class="size-3.5" /></button>
          </div>
          <p class="text-muted">{{ [bank.account ? `р/с ${bank.account}` : "", bank.bik ? `БИК ${bank.bik}` : "", bank.corAccount ? `к/с ${bank.corAccount}` : ""].filter(Boolean).join(" · ") }}</p>
        </div>
        <button v-if="canEdit" type="button" class="mt-2 inline-flex items-center gap-1 text-sm text-accent" @click="editBank(one, null)"><Plus class="size-3.5" />Банковский счёт</button>
      </div>
    </div>
  </CardBlock>

  <Modal :open="!!editing" :title="editing === 'new' ? 'Новые реквизиты' : 'Реквизиты'" width="max-w-xl" @close="editing = null">
    <form id="requisite-form" class="flex flex-col gap-3 text-sm" @submit.prevent="save">
      <Segmented v-model="draft.preset" label="Вид" :items="presetItems" />
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <template v-for="[key, label] in TEXT" :key="key">
          <label v-if="shown(key, draft.preset)" class="flex flex-col gap-1" :class="['companyFullName', 'addressLegal', 'addressActual'].includes(key) ? 'sm:col-span-2' : ''">{{ label }}
            <input v-model="draft[key]" class="input" :inputmode="['inn', 'kpp', 'ogrn', 'ogrnip', 'okpo'].includes(key) ? 'numeric' : undefined" />
          </label>
        </template>
        <label v-for="field in fields" :key="field.code" class="flex flex-col gap-1">{{ field.title }}
          <input v-model="extra[field.code]" class="input" />
        </label>
      </div>
    </form>
    <template #footer>
      <button type="button" class="button button--ghost" @click="editing = null">Отмена</button>
      <button type="submit" form="requisite-form" class="button button--primary" :disabled="busy">Сохранить</button>
    </template>
  </Modal>

  <Modal :open="!!bankEditing" :title="bankEditing?.bank ? 'Банковский счёт' : 'Новый банковский счёт'" @close="bankEditing = null">
    <form id="bank-form" class="flex flex-col gap-3 text-sm" @submit.prevent="saveBank">
      <label v-for="[key, label] in BANK" :key="key" class="flex flex-col gap-1">{{ label }}<input v-model="bankDraft[key]" class="input" :inputmode="['bik', 'account', 'corAccount'].includes(key) ? 'numeric' : undefined" /></label>
    </form>
    <template #footer>
      <button v-if="bankEditing?.bank" type="button" class="button button--ghost mr-auto text-danger" @click="removeBank(bankEditing.bank)">Удалить</button>
      <button type="button" class="button button--ghost" @click="bankEditing = null">Отмена</button>
      <button type="submit" form="bank-form" class="button button--primary" :disabled="busy">Сохранить</button>
    </template>
  </Modal>

  <Modal :open="!!removing" title="Удалить реквизиты?" @close="removing = null">
    <p class="text-sm">«{{ removing ? titleOf(removing) : "" }}» и банковские счета удалятся. Созданные документы останутся как есть.</p>
    <template #footer>
      <button type="button" class="button button--ghost" @click="removing = null">Отмена</button>
      <button type="button" class="button button--danger" @click="remove">Удалить</button>
    </template>
  </Modal>
</template>
