<!-- Новая группа или настройки группы: название, описание, открытая или
     закрытая, видимая всем, проект со сроками, участники (при создании). -->
<script setup lang="ts">
import { reactive, ref, watch } from "vue";
import { Plus, X } from "@lucide/vue";
import Modal from "../messenger/Modal.vue";
import Checkbox from "../Checkbox.vue";
import UiDate from "../UiDate.vue";
import Popover from "../Popover.vue";
import ChatFace from "../messenger/ChatFace.vue";
import UserPick from "../tasks/UserPick.vue";
import { person } from "../../lib/messenger";
import { toast } from "../../lib/toast";
import { ApiError } from "../../lib/api";
import { createGroup, updateGroup, type GroupFull } from "../../lib/groups";

const props = defineProps<{ open: boolean; group?: GroupFull | null }>();
const emit = defineEmits<{ close: []; saved: [GroupFull] }>();

const form = reactive({ name: "", description: "", is_open: true, is_visible: true, is_project: false, is_archived: false, date_start: "", date_finish: "", members: [] as number[] });
const saving = ref(false);
watch(() => props.open, (on) => {
  if (!on) return;
  const g = props.group;
  Object.assign(form, {
    name: g?.name ?? "", description: g?.description ?? "", is_open: g?.isOpen ?? true, is_visible: g?.isVisible ?? true,
    is_project: g?.isProject ?? false, is_archived: g?.isArchived ?? false, date_start: g?.dateStart ?? "", date_finish: g?.dateFinish ?? "", members: [],
  });
}, { immediate: true });

async function save() {
  if (!form.name.trim()) return toast("Назовите группу", "danger");
  saving.value = true;
  try {
    const input = {
      name: form.name.trim(), description: form.description.trim() || null, is_open: form.is_open, is_visible: form.is_visible,
      is_project: form.is_project, is_archived: form.is_archived,
      date_start: form.is_project ? form.date_start || null : null, date_finish: form.is_project ? form.date_finish || null : null,
    };
    const saved = props.group ? await updateGroup(props.group.id, input) : await createGroup({ ...input, members: form.members });
    emit("saved", saved);
  } catch (error) {
    toast(error instanceof ApiError ? error.first : error instanceof Error ? error.message : "Не сохранилось", "danger");
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <Modal :open="open" :title="group ? 'Настройки группы' : 'Новая группа'" width="max-w-lg" @close="emit('close')">
    <form class="flex flex-col gap-3 pb-1" @submit.prevent="save">
      <label class="flex flex-col gap-1 text-sm">
        <span class="text-muted">Название</span>
        <input v-model="form.name" class="input" placeholder="Например: Сайт для клиента" maxlength="200" autofocus />
      </label>
      <label class="flex flex-col gap-1 text-sm">
        <span class="text-muted">Описание</span>
        <textarea v-model="form.description" class="textarea min-h-20" placeholder="О чём группа" />
      </label>
      <div class="flex flex-col gap-2 text-sm">
        <label class="flex items-start gap-2"><Checkbox v-model="form.is_open" /><span>Открытая — вступить может любой сотрудник<span class="block text-xs text-muted">Закрытая — по заявке, которую одобряет владелец или модератор</span></span></label>
        <label class="flex items-start gap-2"><Checkbox v-model="form.is_visible" /><span>Видна всем в списке групп<span class="block text-xs text-muted">Скрытую видят только участники и приглашённые</span></span></label>
        <label class="flex items-start gap-2"><Checkbox v-model="form.is_project" /><span>Это проект — со сроками начала и окончания</span></label>
      </div>
      <div v-if="form.is_project" class="flex flex-wrap items-center gap-2 text-sm">
        <span class="text-muted">Сроки:</span>
        <UiDate v-model="form.date_start" size="sm" placeholder="Начало" aria-label="Начало проекта" />
        <span>—</span>
        <UiDate v-model="form.date_finish" size="sm" placeholder="Окончание" aria-label="Окончание проекта" :min="form.date_start || undefined" />
      </div>
      <label v-if="group" class="flex items-center gap-2 text-sm"><Checkbox v-model="form.is_archived" /> В архиве (группа завершена)</label>
      <div v-if="!group" class="flex flex-wrap items-center gap-1.5 text-sm">
        <span class="text-muted">Участники:</span>
        <span v-for="id in form.members" :key="id" class="chip chip--sm gap-1"><ChatFace :user="person(id)" size="xs" />{{ person(id)?.name }}<button type="button" aria-label="Убрать" @click="form.members = form.members.filter((x) => x !== id)"><X class="size-3" /></button></span>
        <Popover align="left" width="w-80">
          <template #trigger="{ toggle }">
            <button type="button" class="button button--ghost button--sm gap-1" @click="toggle"><Plus class="size-3.5" /> Добавить</button>
          </template>
          <template #default>
            <UserPick v-model="form.members" />
          </template>
        </Popover>
      </div>
      <p v-if="!group" class="text-xs text-muted">У группы сразу появятся свой чат в мессенджере и свой диск.</p>
      <div class="mt-1 flex gap-2">
        <button type="submit" class="button button--primary" :disabled="saving">{{ group ? "Сохранить" : "Создать группу" }}</button>
        <button type="button" class="button button--ghost" @click="emit('close')">Отмена</button>
      </div>
    </form>
  </Modal>
</template>
