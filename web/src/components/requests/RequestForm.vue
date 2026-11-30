<!-- Поля заявки по описанию типа: строка, текст, число и сумма, дата
     (UiDate), список и сотрудник (UiSelect), да/нет, файлы. Файлы не
     грузятся здесь: новые копятся в pending (или их сразу грузит родитель,
     событие add), уже загруженные приходят в values[поле] списком. -->
<script setup lang="ts">
import { computed, ref } from "vue";
import { Paperclip, X, FileText } from "@lucide/vue";
import UiSelect from "../UiSelect.vue";
import UiDate from "../UiDate.vue";
import Checkbox from "../Checkbox.vue";
import { staffList } from "../../lib/tasks";
import { apiUrl } from "../../lib/api";
import type { RequestField, RequestFileItem } from "../../lib/requests";

const props = withDefaults(
  defineProps<{
    fields: RequestField[];
    modelValue: Record<string, any>;
    pending?: Record<string, File[]>;
    errors?: Record<string, string>;
    disabled?: boolean;
    me?: number | null;
  }>(),
  { pending: () => ({}), errors: () => ({}), disabled: false, me: null },
);
const emit = defineEmits<{
  "update:modelValue": [values: Record<string, any>];
  add: [field: string, files: File[]];
  unpend: [field: string, index: number];
  remove: [file: RequestFileItem];
}>();

const set = (key: string, value: unknown) => emit("update:modelValue", { ...props.modelValue, [key]: value });
const people = computed(() => staffList.value.map((one) => ({ value: one.id, label: one.name })));
const uploaded = (key: string): RequestFileItem[] => (Array.isArray(props.modelValue[key]) ? props.modelValue[key].filter((one: unknown): one is RequestFileItem => !!one && typeof one === "object") : []);
const inputs = ref<Record<string, HTMLInputElement | null>>({});
function picked(key: string, event: Event) {
  const input = event.target as HTMLInputElement;
  const files = [...(input.files ?? [])];
  input.value = "";
  if (files.length) emit("add", key, files);
}
const size = (bytes: number) => (bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} КБ` : `${(bytes / 1024 / 1024).toFixed(1)} МБ`);
</script>

<template>
  <div class="grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-2">
    <div v-for="field in fields" :key="field.key" class="flex min-w-0 flex-col gap-1 text-sm" :class="field.wide || field.type === 'text' || field.type === 'file' ? 'sm:col-span-2' : ''">
      <span class="font-medium">{{ field.label }}<span v-if="field.required" class="text-danger"> *</span></span>

      <input
        v-if="field.type === 'string'"
        class="input w-full"
        :value="modelValue[field.key] ?? ''"
        :disabled="disabled"
        :aria-label="field.label"
        maxlength="500"
        @input="set(field.key, ($event.target as HTMLInputElement).value)"
      />
      <textarea
        v-else-if="field.type === 'text'"
        class="textarea textarea--full-width min-h-20 text-sm"
        rows="3"
        :value="modelValue[field.key] ?? ''"
        :disabled="disabled"
        :aria-label="field.label"
        maxlength="10000"
        @input="set(field.key, ($event.target as HTMLTextAreaElement).value)"
      />
      <div v-else-if="field.type === 'number' || field.type === 'money'" class="relative">
        <input
          class="input w-full tabular-nums"
          :class="field.type === 'money' ? 'pr-8' : ''"
          inputmode="decimal"
          :value="modelValue[field.key] ?? ''"
          :disabled="disabled"
          :aria-label="field.label"
          @input="set(field.key, ($event.target as HTMLInputElement).value)"
        />
        <span v-if="field.type === 'money'" class="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-muted">₽</span>
      </div>
      <UiDate
        v-else-if="field.type === 'date' || field.type === 'datetime'"
        :type="field.type === 'datetime' ? 'datetime' : 'date'"
        size="lg"
        :model-value="modelValue[field.key] ?? ''"
        :min="field.after ? modelValue[field.after] || undefined : undefined"
        :disabled="disabled"
        :aria-label="field.label"
        @update:model-value="(v) => set(field.key, v || null)"
      />
      <UiSelect
        v-else-if="field.type === 'select'"
        size="lg"
        :options="field.options ?? []"
        :model-value="modelValue[field.key] ?? field.default ?? null"
        :disabled="disabled"
        :aria-label="field.label"
        @update:model-value="(v) => set(field.key, v)"
      />
      <UiSelect
        v-else-if="field.type === 'user'"
        size="lg"
        :options="people"
        :model-value="modelValue[field.key] ?? null"
        placeholder="Выберите сотрудника"
        :disabled="disabled"
        :aria-label="field.label"
        @update:model-value="(v) => set(field.key, v)"
      />
      <Checkbox v-else-if="field.type === 'bool'" :model-value="!!modelValue[field.key]" :disabled="disabled" :label="field.label" @update:model-value="(v) => set(field.key, v)" />
      <div v-else-if="field.type === 'file'" class="flex flex-col gap-1.5">
        <div v-for="file in uploaded(field.key)" :key="file.id" class="flex items-center gap-2 rounded-xl bg-default/60 px-3 py-1.5">
          <FileText class="size-4 shrink-0 text-muted" />
          <a :href="apiUrl(file.url)" target="_blank" rel="noopener" class="min-w-0 flex-1 truncate hover:underline">{{ file.name }}</a>
          <span v-if="file.size" class="shrink-0 text-xs text-muted">{{ size(file.size) }}</span>
          <button v-if="!disabled && file.userId === me" type="button" class="button button--ghost button--sm button--icon-only" aria-label="Убрать файл" @click="emit('remove', file)"><X class="size-4" /></button>
        </div>
        <div v-for="(file, index) in pending[field.key] ?? []" :key="`${file.name}-${index}`" class="flex items-center gap-2 rounded-xl bg-default/60 px-3 py-1.5">
          <FileText class="size-4 shrink-0 text-muted" />
          <span class="min-w-0 flex-1 truncate">{{ file.name }}</span>
          <span class="shrink-0 text-xs text-muted">{{ size(file.size) }}</span>
          <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Убрать файл" @click="emit('unpend', field.key, index)"><X class="size-4" /></button>
        </div>
        <input :ref="(el) => (inputs[field.key] = el as HTMLInputElement | null)" type="file" multiple class="hidden" @change="picked(field.key, $event)" />
        <button v-if="!disabled" type="button" class="button button--secondary button--sm self-start" @click="inputs[field.key]?.click()">
          <Paperclip class="size-4" /> Приложить файл
        </button>
      </div>

      <span v-if="field.help" class="text-xs text-muted">{{ field.help }}</span>
      <span v-if="errors[field.key]" class="text-xs text-danger">{{ errors[field.key] }}</span>
    </div>
  </div>
</template>
