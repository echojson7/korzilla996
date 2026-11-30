<!-- Живая лента (#/feed): записи коллег, объявления, благодарности, опросы.
     Фильтр — в адресе (?f=announcements), запись по ссылке — ?post=12. -->
<script setup lang="ts">
import { computed, onMounted, ref } from "vue";
import PageHead from "../components/PageHead.vue";
import Segmented from "../components/Segmented.vue";
import SearchBox from "../components/SearchBox.vue";
import UiSelect from "../components/UiSelect.vue";
import FeedList from "../components/feed/FeedList.vue";
import { pageRoute, setQuery } from "../lib/router";
import { can } from "../lib/access";
import { feedState, feedTargets, type FeedTargets } from "../lib/feed";

const route = pageRoute("/feed");
const filter = computed({ get: () => route.value.query.get("f") ?? "all", set: (value: string) => setQuery({ f: value === "all" ? null : value, g: null, post: null }) });
const groupId = computed({ get: () => Number(route.value.query.get("g")) || 0, set: (value: number) => setQuery({ g: value || null, f: null, post: null }) });
const q = computed({ get: () => route.value.query.get("q") ?? "", set: (value: string) => setQuery({ q: value || null }) });
const focusPost = computed(() => Number(route.value.query.get("post")) || undefined);
const options = ref<FeedTargets | null>(null);
onMounted(() => feedTargets().then((v) => (options.value = v)).catch(() => undefined));
const group = computed(() => (groupId.value ? options.value?.groups.find((g) => g.id === groupId.value) ?? { id: groupId.value, name: "Группа" } : null));
const FILTERS = computed(() => [
  { key: "all", label: "Все" },
  { key: "mine", label: "Мои" },
  { key: "announcements", label: "Объявления", count: feedState.unreadImportant || undefined },
  { key: "thanks", label: "Благодарности" },
  { key: "polls", label: "Опросы" },
]);
</script>

<template>
  <div class="h-full overflow-y-auto photo-scroll">
    <template v-if="can('feed', 'view')">
      <PageHead title="Лента" sub="Новости компании, объявления и благодарности">
        <template #toolbar>
          <Segmented :model-value="groupId ? '' : filter" :items="FILTERS" label="Фильтр ленты" @update:model-value="(v) => (filter = v)" />
          <UiSelect :model-value="groupId" size="sm" class="w-56" aria-label="Лента группы" @update:model-value="(v: number) => (groupId = v)">
            <option :value="0">Все группы</option>
            <option v-for="g in options?.groups ?? []" :key="g.id" :value="g.id">{{ g.name }}</option>
          </UiSelect>
          <SearchBox v-model="q" placeholder="Поиск по ленте" class="w-56" />
        </template>
      </PageHead>
      <div class="mx-auto w-full max-w-3xl px-3 pb-8 md:px-5">
        <FeedList :filter="groupId ? 'all' : filter" :group="group" :q="q" :focus-post="focusPost" :can-post="can('feed', 'post', 'all')" />
      </div>
    </template>
  </div>
</template>
