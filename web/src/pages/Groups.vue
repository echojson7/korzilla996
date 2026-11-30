<!-- Группы и проекты (#/groups): плитки групп (мои, все, проекты, архив),
     поиск, создание. Карточка группы — ?open=5 (вкладка — &tab=). -->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { Plus, Users, Lock, CalendarRange, FolderKanban } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import Segmented from "../components/Segmented.vue";
import SearchBox from "../components/SearchBox.vue";
import GroupFace from "../components/groups/GroupFace.vue";
import GroupForm from "../components/groups/GroupForm.vue";
import GroupView from "../components/groups/GroupView.vue";
import { pageRoute, setQuery } from "../lib/router";
import { on } from "../lib/realtime";
import { toast } from "../lib/toast";
import { ApiError } from "../lib/api";
import { ROLE_LABEL, fetchGroups, joinGroup, period, type GroupBrief } from "../lib/groups";

const route = pageRoute("/groups");
const openId = computed(() => Number(route.value.query.get("open")) || 0);
const tab = computed(() => route.value.query.get("tab") ?? "");
const filter = computed({ get: () => route.value.query.get("f") ?? "mine", set: (value: string) => setQuery({ f: value === "mine" ? null : value }) });
const q = computed({ get: () => route.value.query.get("q") ?? "", set: (value: string) => setQuery({ q: value || null }) });

const groups = ref<GroupBrief[]>([]);
const canCreate = ref(false);
const loaded = ref(false);
const creating = ref(false);

async function load() {
  try {
    const data = await fetchGroups();
    groups.value = data.groups;
    canCreate.value = data.can.create;
  } catch (error) {
    toast(error instanceof Error ? error.message : "Группы не загрузились", "danger");
  } finally {
    loaded.value = true;
  }
}
onMounted(load);
const stop = on("groups", () => load());
onBeforeUnmount(stop);

const isMember = (g: GroupBrief) => !!g.role && ["owner", "moderator", "member"].includes(g.role);
const counts = computed(() => ({
  mine: groups.value.filter((g) => isMember(g) && !g.isArchived).length,
  projects: groups.value.filter((g) => g.isProject && !g.isArchived).length,
}));
const FILTERS = computed(() => [
  { key: "mine", label: "Мои", count: counts.value.mine },
  { key: "all", label: "Все" },
  { key: "projects", label: "Проекты", count: counts.value.projects },
  { key: "archive", label: "Архив" },
]);
const visible = computed(() => {
  const words = q.value.trim().toLowerCase();
  return groups.value.filter((g) => {
    if (words && !`${g.name} ${g.description ?? ""}`.toLowerCase().includes(words)) return false;
    if (filter.value === "archive") return g.isArchived;
    if (g.isArchived && !words) return false;
    if (filter.value === "mine") return isMember(g) || g.role === "invite" || g.role === "request";
    if (filter.value === "projects") return g.isProject;
    return true;
  });
});

async function join(g: GroupBrief) {
  try {
    const fresh = await joinGroup(g.id);
    Object.assign(g, { role: fresh.role, members: fresh.members });
    toast(fresh.role === "request" ? "Заявка отправлена" : "Вы в группе", "success");
  } catch (error) {
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  }
}
const open = (id: number) => setQuery({ open: id, tab: null }, { replace: false });
</script>

<template>
  <div class="h-full overflow-y-auto photo-scroll">
    <template v-if="openId">
      <div class="mx-auto w-full max-w-4xl px-3 pt-4 pb-8 md:px-5">
        <GroupView :id="openId" :tab="tab" @close="setQuery({ open: null, tab: null })" @changed="load" />
      </div>
    </template>
    <template v-else>
      <PageHead title="Группы и проекты" :sub="loaded ? `Групп: ${groups.length}` : 'Загрузка…'">
        <template #actions>
          <button v-if="canCreate" type="button" class="button button--primary button--sm" @click="creating = true"><Plus class="size-4" /> Создать группу</button>
        </template>
        <template #toolbar>
          <Segmented v-model="filter" :items="FILTERS" label="Какие группы" />
          <SearchBox v-model="q" placeholder="Поиск групп" class="w-64" />
        </template>
      </PageHead>
      <div class="px-3 pb-8 md:px-5">
        <div v-if="loaded && !visible.length" class="sheet mx-auto max-w-md rounded-2xl p-10 text-center shadow-surface">
          <FolderKanban class="mx-auto size-10 text-muted" />
          <p class="mt-3 font-semibold">{{ filter === "mine" ? "Вы пока не в группах" : "Групп не нашлось" }}</p>
          <p class="mt-1 text-sm text-muted">Загляните во «Все» или создайте свою.</p>
        </div>
        <div class="grid grid-cols-[repeat(auto-fill,minmax(280px,1fr))] gap-3">
          <article v-for="g in visible" :key="g.id" class="sheet flex cursor-pointer flex-col rounded-2xl p-4 shadow-surface transition-shadow hover:shadow-overlay" role="link" tabindex="0" @click="open(g.id)" @keydown.enter="open(g.id)">
            <div class="flex items-start gap-3">
              <GroupFace :group="g" size="lg" />
              <div class="min-w-0 flex-1">
                <h3 class="line-clamp-2 leading-snug font-semibold">{{ g.name }}</h3>
                <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-muted">
                  <span class="inline-flex items-center gap-1"><Users class="size-3" />{{ g.members }}</span>
                  <span v-if="!g.isOpen" class="inline-flex items-center gap-1"><Lock class="size-3" />закрытая</span>
                  <span v-if="g.isProject" class="inline-flex items-center gap-1 text-accent"><CalendarRange class="size-3" />проект</span>
                </p>
              </div>
            </div>
            <p v-if="g.description" class="mt-2 line-clamp-2 text-sm text-muted">{{ g.description }}</p>
            <p v-if="g.isProject && period(g)" class="mt-1 text-xs text-muted">{{ period(g) }}</p>
            <div class="mt-auto flex items-center gap-2 pt-3">
              <span v-if="g.role" class="chip chip--sm" :class="isMember(g) ? 'chip--soft' : 'chip--warning'">{{ ROLE_LABEL[g.role] }}</span>
              <button v-if="!g.role" type="button" class="button button--secondary button--sm ml-auto" @click.stop="join(g)">{{ g.isOpen ? "Вступить" : "Подать заявку" }}</button>
              <button v-else-if="g.role === 'invite'" type="button" class="button button--primary button--sm ml-auto" @click.stop="join(g)">Принять приглашение</button>
            </div>
          </article>
        </div>
      </div>
    </template>
    <GroupForm :open="creating" @close="creating = false" @saved="(g) => { creating = false; load(); open(g.id); }" />
  </div>
</template>
