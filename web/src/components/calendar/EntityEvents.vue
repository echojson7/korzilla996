<!-- События календаря в карточке CRM (сделка, лид, компания, контакт):
     ближайшие сверху, прошедшие ниже; «+» — новое событие с привязкой.
     Живой: обновляется по событию calendar из общего канала. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { CalendarDays, Plus, Repeat } from "@lucide/vue";
import CardBlock from "../tasks/CardBlock.vue";
import { href } from "../../lib/router";
import { can } from "../../lib/access";
import { crmEvents, onCalendarChange, startCalendar, parseDay, type CalEvent } from "../../lib/calendar";

const props = defineProps<{ kind: "deal" | "lead" | "contact" | "company"; id: number }>();
const list = ref<CalEvent[]>([]);
const loaded = ref(false);

async function load() {
  try {
    list.value = await crmEvents(props.kind, props.id);
  } catch {
    list.value = [];
  } finally {
    loaded.value = true;
  }
}
watch(() => [props.kind, props.id], load, { immediate: true });
startCalendar();
const off = onCalendarChange(load);
onBeforeUnmount(off);

const now = Date.now();
const endOf = (one: CalEvent) => (one.allDay ? parseDay(one.end).getTime() + 86_400_000 : new Date(one.end).getTime());
const upcoming = computed(() => list.value.filter((one) => endOf(one) >= now || one.rrule).reverse());
const past = computed(() => list.value.filter((one) => endOf(one) < now && !one.rrule).slice(0, 5));
const fmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });
const fmtDay = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short", year: "numeric" });
const when = (one: CalEvent) => (one.allDay ? `${fmtDay.format(parseDay(one.start))}, весь день` : fmt.format(new Date(one.start)));
const canAdd = computed(() => can("calendar", "create"));
const newHref = computed(() => href("/calendar", { open: "new", [props.kind]: props.id }));
</script>

<template>
  <CardBlock :icon="CalendarDays" title="Встречи и звонки" :count="list.length || null">
    <template #actions>
      <a v-if="canAdd" :href="newHref" class="button button--ghost button--sm button--icon-only -mr-2" aria-label="Запланировать" title="Запланировать в календаре"><Plus class="size-4" /></a>
    </template>
    <ul v-if="list.length" class="-mx-2">
      <li v-for="one in [...upcoming, ...past]" :key="one.id">
        <a :href="href('/calendar', { open: one.id })" class="flex items-center gap-3 rounded-xl px-2 py-2 hover:bg-surface-secondary" :class="{ 'opacity-60': past.includes(one) }">
          <span class="size-2.5 shrink-0 rounded-full" :style="{ background: one.color ?? 'var(--accent)' }" />
          <span class="min-w-0 flex-1">
            <span class="block truncate text-sm">{{ one.title }}</span>
            <span class="flex items-center gap-1 text-xs text-muted"><Repeat v-if="one.rrule" class="size-3" />{{ when(one) }}{{ one.location ? ` · ${one.location}` : "" }}</span>
          </span>
        </a>
      </li>
    </ul>
    <a v-else-if="loaded && canAdd" :href="newHref" class="flex items-center gap-2 rounded-xl border border-dashed border-separator px-3 py-3 text-sm text-muted hover:border-accent hover:text-foreground"><Plus class="size-4" />Запланировать встречу или звонок</a>
    <p v-else-if="loaded" class="text-sm text-muted">Событий нет.</p>
  </CardBlock>
</template>
