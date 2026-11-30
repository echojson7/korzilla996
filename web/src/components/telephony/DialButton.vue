<!-- Кнопка «Позвонить через АТС» у телефона в карточках CRM. Без права
     звонить из портала не показывается (сервер проверяет сам). -->
<script setup lang="ts">
import { PhoneOutgoing, LoaderCircle } from "@lucide/vue";
import { canCall, dial, dialing } from "../../lib/telephony";

defineProps<{ phone: string }>();
</script>

<template>
  <button v-if="canCall()" type="button" class="dial" :disabled="!!dialing" aria-label="Позвонить через АТС" title="Позвонить через АТС портала" @click.stop="dial(phone)">
    <LoaderCircle v-if="dialing === phone" class="size-3.5 animate-spin" /><PhoneOutgoing v-else class="size-3.5" />
  </button>
</template>

<style scoped>
.dial {
  display: inline-flex;
  padding: 0.1875rem;
  border-radius: 0.375rem;
  color: var(--accent);
}
.dial:hover {
  background: color-mix(in oklab, var(--accent) 12%, transparent);
}
.dial:disabled {
  opacity: 0.6;
}
</style>
