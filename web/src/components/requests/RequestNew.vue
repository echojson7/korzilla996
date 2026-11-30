<!-- Новая заявка выбранного типа: форма полей, маршрут «кто согласует»,
     отправка сразу на согласование или в черновик. Файлы: сначала
     черновик, потом файлы, потом отправка — если отправка не прошла,
     открывается черновик с ошибками. -->
<script setup lang="ts">
import { computed, ref } from "vue";
import { Send, CircleDashed } from "@lucide/vue";
import RequestForm from "./RequestForm.vue";
import { createRequest, addFiles, submitRequest, type RequestTypeDef } from "../../lib/requests";
import { ApiError } from "../../lib/api";
import { taskStore } from "../../lib/tasks";
import { toast } from "../../lib/toast";

const props = defineProps<{ type: RequestTypeDef }>();
const emit = defineEmits<{ created: [id: number] }>();

const fields = computed(() => props.type.fields.filter((one) => !one.step));
const values = ref<Record<string, any>>(Object.fromEntries(fields.value.filter((one) => one.default != null).map((one) => [one.key, one.default])));
const pending = ref<Record<string, File[]>>({});
const errors = ref<Record<string, string>>({});
const busy = ref(false);

function add(field: string, files: File[]) {
  pending.value = { ...pending.value, [field]: [...(pending.value[field] ?? []), ...files] };
}
function unpend(field: string, index: number) {
  const list = [...(pending.value[field] ?? [])];
  list.splice(index, 1);
  pending.value = { ...pending.value, [field]: list };
}
function errorsOf(error: unknown) {
  const out: Record<string, string> = {};
  if (error instanceof ApiError) for (const [key, list] of Object.entries(error.errors)) out[key.replace(/^values\./, "")] = list[0];
  return out;
}

async function send(submit: boolean) {
  busy.value = true;
  errors.value = {};
  const withFiles = Object.values(pending.value).some((list) => list.length);
  let id = 0;
  try {
    const plain = Object.fromEntries(Object.entries(values.value).filter(([key]) => fields.value.find((f) => f.key === key)?.type !== "file"));
    /* Обязательные файлы проверит сервер при отправке: сначала черновик и файлы. */
    const made = await createRequest(props.type.id, plain, submit && !withFiles && !fields.value.some((f) => f.type === "file" && f.required));
    id = made.id;
    for (const [field, list] of Object.entries(pending.value)) if (list.length) await addFiles(id, field, list);
    if (submit && made.status === "draft") await submitRequest(id);
    toast(submit ? "Заявка отправлена на согласование" : "Черновик сохранён", "success");
    emit("created", id);
  } catch (error) {
    if (id) {
      toast(error instanceof ApiError ? error.first : "Не получилось отправить", "danger");
      emit("created", id);
    } else {
      errors.value = errorsOf(error);
      toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
    }
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <p v-if="type.description" class="text-sm text-muted">{{ type.description }}</p>
    <RequestForm v-model="values" :fields="fields" :pending="pending" :errors="errors" :me="taskStore.me" @add="add" @unpend="unpend" />
    <section>
      <h3 class="mb-2 font-semibold">Кто согласует</h3>
      <ol class="flex flex-col gap-2 text-sm">
        <li v-for="(step, i) in type.route" :key="i" class="flex gap-3">
          <CircleDashed class="mt-0.5 size-4 shrink-0 text-muted" />
          <span>
            <span class="font-medium">{{ step.title }}</span>
            <span class="text-muted"> — {{ step.who }}</span>
            <span v-if="step.note" class="block text-xs text-muted">{{ step.note }}</span>
          </span>
        </li>
      </ol>
    </section>
    <div class="flex flex-wrap gap-2">
      <button type="button" class="button button--primary" :disabled="busy" @click="send(true)"><Send class="size-4" /> Отправить на согласование</button>
      <button type="button" class="button button--secondary" :disabled="busy" @click="send(false)">Сохранить черновик</button>
    </div>
  </div>
</template>
