/* Кто вошёл. С сервером — учётка из /api/auth; без сервера (сборка
   открыта отдельно) — демо от имени директора. */

import { reactive } from "vue";
import { session as fetchSession, portalBrand, apiUrl, type Me, type PortalBrand } from "./api";
import { WHO, ME_ID } from "./data";

export const auth = reactive<{ ready: boolean; demo: boolean; me: Me | null }>({ ready: false, demo: false, me: null });

/* Название и логотип портала: меню, вход, заголовок вкладки. logo — полный адрес. */
export const DEFAULT_NAME = "Korzilla CRM";
export const brand = reactive<{ name: string; logo: string | null }>({ name: DEFAULT_NAME, logo: null });
export function setBrand(next: PortalBrand | null) {
  if (!next) return;
  brand.name = next.name || DEFAULT_NAME;
  brand.logo = next.logo ? apiUrl(next.logo) : null;
}

const demoMe = (): Me => ({
  name: WHO[ME_ID].name, initials: WHO[ME_ID].initials, email: WHO[ME_ID].email,
  role: "owner", roleLabel: "Владелец", position: WHO[ME_ID].role, permissions: ["*"],
});

export async function loadSession() {
  const me = await fetchSession();
  setBrand(portalBrand);
  auth.demo = me === undefined;
  auth.me = me === undefined ? demoMe() : me;
  auth.ready = true;
}

/* Роль или права поменяли в настройках (событие access): перечитать, кто я.
   Учётку выключили — сервер ответит «не вошёл», и откроется экран входа. */
export async function refreshSession() {
  if (auth.demo) return;
  const me = await fetchSession();
  setBrand(portalBrand);
  if (me !== undefined) auth.me = me;
}
