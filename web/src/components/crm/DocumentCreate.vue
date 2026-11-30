<!-- Новый документ по сделке из шаблона, как «Документы» в карточке сделки
     Битрикс24: шаблон, от кого (своя компания — ООО или ИП; по умолчанию
     из поля «Способ оплаты»), реквизиты и счёт клиента, печать и подпись.
     Номер берётся из нумератора шаблона в момент создания. -->
<script setup lang="ts">
import { computed, onMounted, ref, watch } from "vue";
import Modal from "../messenger/Modal.vue";
import UiSelect from "../UiSelect.vue";
import Checkbox from "../Checkbox.vue";
import { ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";
import { PRESETS, createDocument, docOptions, type DocOptions, type DocRow } from "../../lib/documents";

const props = defineProps<{ dealId: number; kind?: string }>();
const emit = defineEmits<{ close: []; created: [doc: DocRow] }>();

const options = ref<DocOptions | null>(null);
const templateId = ref<number | null>(null);
const myCompanyId = ref<number | null>(null);
const requisiteId = ref<number | null>(null);
const bankId = ref<number | null>(null);
const stamps = ref(true);
const busy = ref(false);

onMounted(async () => {
  try {
    const out = await docOptions(props.dealId);
    options.value = out;
    myCompanyId.value = out.defaultMyCompanyId ?? out.myCompanies[0]?.id ?? null;
    requisiteId.value = out.requisites.find((one) => one.isDefault)?.id ?? out.requisites[0]?.id ?? null;
    const first = props.kind ? out.templates.find((one) => one.kind === props.kind) : null;
    if (first) templateId.value = first.id;
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
    emit("close");
  }
});

const template = computed(() => options.value?.templates.find((one) => one.id === templateId.value) ?? null);
/* Шаблон «(Лебедев)» привязан к своей компании — подставить её. */
watch(template, (one) => {
  if (one?.myCompanyId) myCompanyId.value = one.myCompanyId;
  if (one) stamps.value = one.withStamps;
});
const requisite = computed(() => options.value?.requisites.find((one) => one.id === requisiteId.value) ?? null);
watch(requisite, (one) => (bankId.value = one?.banks[0]?.id ?? null), { immediate: true });
const myCompany = computed(() => options.value?.myCompanies.find((one) => one.id === myCompanyId.value) ?? null);

const templateOptions = computed(() => {
  const kinds = options.value?.kinds ?? {};
  return (options.value?.templates ?? [])
    .slice()
    .sort((a, b) => Object.keys(kinds).indexOf(a.kind) - Object.keys(kinds).indexOf(b.kind))
    .map((one) => ({ value: one.id, label: one.name, group: kinds[one.kind] ?? "Другое" }));
});
const requisiteLabel = (one: DocOptions["requisites"][number]) =>
  [one.owner, one.companyName || one.name || PRESETS[one.preset], one.inn ? `ИНН ${one.inn}` : ""].filter(Boolean).join(" · ");

async function create() {
  if (!templateId.value) return toast("Выберите шаблон", "danger");
  busy.value = true;
  try {
    const doc = await createDocument(props.dealId, { template_id: templateId.value, my_company_id: myCompanyId.value, requisite_id: requisiteId.value, bank_id: bankId.value, stamps: stamps.value });
    toast(`Готово: ${doc.title}`, "success");
    emit("created", doc);
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось создать документ", "danger");
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <Modal open title="Новый документ" width="max-w-lg" @close="emit('close')">
    <p v-if="!options" class="py-6 text-center text-sm text-muted">Загружаю шаблоны…</p>
    <div v-else class="flex flex-col gap-3 text-sm">
      <label class="flex flex-col gap-1">Шаблон
        <UiSelect v-model="templateId" :options="templateOptions" placeholder="Выберите шаблон" size="lg" />
        <span v-if="template?.next" class="text-xs text-muted">Номер будет: {{ template.next }}</span>
      </label>
      <label class="flex flex-col gap-1">От кого
        <UiSelect v-model="myCompanyId" :options="options.myCompanies.map((one) => ({ value: one.id, label: one.title }))" placeholder="Своя компания не выбрана" size="lg" />
        <span v-if="options.payment" class="text-xs text-muted">В сделке способ оплаты: {{ options.payment }}</span>
      </label>
      <label class="flex flex-col gap-1">Реквизиты клиента
        <UiSelect v-if="options.requisites.length" v-model="requisiteId" :options="options.requisites.map((one) => ({ value: one.id, label: requisiteLabel(one) }))" size="lg" />
        <span v-else class="rounded-xl bg-surface-secondary px-3 py-2 text-muted">У клиента сделки нет реквизитов — их можно добавить в карточке компании или контакта. Поля реквизитов в документе останутся пустыми.</span>
      </label>
      <label v-if="requisite && requisite.banks.length > 1" class="flex flex-col gap-1">Счёт клиента
        <UiSelect v-model="bankId" :options="requisite.banks.map((one) => ({ value: one.id, label: [one.bankName, one.account].filter(Boolean).join(' · ') || one.name || 'Счёт' }))" size="lg" />
      </label>
      <div class="flex items-center gap-2">
        <Checkbox v-model="stamps" label="Печать и подпись" />
        <span>Печать и подпись</span>
        <span v-if="stamps && myCompany && !myCompany.stamp && !myCompany.sign" class="text-xs text-muted">— у «{{ myCompany.title }}» их ещё не загрузили</span>
      </div>
    </div>
    <template #footer>
      <button type="button" class="button button--ghost" @click="emit('close')">Отмена</button>
      <button type="button" class="button button--primary" :disabled="busy || !templateId" @click="create">{{ busy ? "Собираю…" : "Создать" }}</button>
    </template>
  </Modal>
</template>
