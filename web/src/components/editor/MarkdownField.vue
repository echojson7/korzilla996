<!-- Обёртка редактора описаний: сам редактор (Tiptap) грузится отдельным
     куском при первом показе, пока он едет — текст как есть. -->
<script setup lang="ts">
import { defineAsyncComponent, h } from "vue";

const props = withDefaults(defineProps<{ modelValue?: string | null; editable?: boolean; placeholder?: string; minHeight?: string; fill?: boolean; mentions?: boolean; autofocus?: boolean; toolbar?: "auto" | "always" | "never" }>(), { editable: true, fill: false, mentions: false, autofocus: false, toolbar: "auto" });
const emit = defineEmits<{ "update:modelValue": [string]; save: [string]; submit: []; cancel: [] }>();

const Editor = defineAsyncComponent({
  loader: () => import("./MarkdownEditor.vue"),
  loadingComponent: { render: () => h("div", { class: "md px-3 py-2 whitespace-pre-wrap text-muted" }, props.modelValue || props.placeholder || "") },
  delay: 0,
});
</script>

<template>
  <Editor
    :model-value="modelValue"
    :editable="editable"
    :placeholder="placeholder"
    :min-height="minHeight"
    :fill="fill"
    :mentions="mentions"
    :autofocus="autofocus"
    :toolbar="toolbar"
    @submit="emit('submit')"
    @cancel="emit('cancel')"
    @update:model-value="(value: string) => emit('update:modelValue', value)"
    @save="(value: string) => emit('save', value)"
  />
</template>
