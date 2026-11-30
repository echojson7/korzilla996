<!-- Звонки в карточке CRM (лид, сделка, контакт, компания) — как дела-звонки
     в таймлайне Битрикс24. Живой: обновляется по событию call. -->
<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from "vue";
import { Phone } from "@lucide/vue";
import CardBlock from "../tasks/CardBlock.vue";
import CallLine from "./CallLine.vue";
import { can } from "../../lib/access";
import { on } from "../../lib/realtime";
import { entityCalls, type CallRow } from "../../lib/telephony";

const props = defineProps<{ kind: "deal" | "lead" | "contact" | "company"; id: number }>();
const rows = ref<CallRow[]>([]);
const total = ref(0);
const all = ref(false);

async function load() {
  if (!can("telephony", "view")) return;
  try {
    const out = await entityCalls(props.kind, props.id);
    rows.value = out.rows;
    total.value = out.total;
  } catch {
    rows.value = [];
  }
}
watch(() => [props.kind, props.id], load, { immediate: true });
const key = { deal: "dealId", lead: "leadId", contact: "contactId", company: "companyId" } as const;
const off = on("call", (event) => {
  const call = event.call as Record<string, unknown> | undefined;
  const client = call?.client as { kind?: string; id?: number; companyId?: number } | null | undefined;
  const mine = (client?.kind === props.kind && client?.id === props.id) || (props.kind === "company" && client?.companyId === props.id) || (props.kind === "deal" && (call?.deals as { id: number }[] | undefined)?.some((one) => one.id === props.id));
  if (mine || call?.[key[props.kind]] === props.id) load();
});
onBeforeUnmount(off);
</script>

<template>
  <CardBlock v-if="rows.length" :icon="Phone" title="Звонки" :count="total">
    <div class="-my-2 divide-y divide-separator">
      <CallLine v-for="one in all ? rows : rows.slice(0, 5)" :key="one.id" :call="one" />
    </div>
    <button v-if="rows.length > 5" type="button" class="mt-2 text-xs text-accent" @click="all = !all">{{ all ? "Свернуть" : `Ещё ${rows.length - 5}` }}</button>
  </CardBlock>
</template>
