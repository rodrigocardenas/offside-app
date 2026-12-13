<script setup lang="ts">
import { registerLayer } from '../layers';
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';

/*
 * Bottom sheet accesible para Pre Match (T70): role="dialog" + aria-modal, foco atrapado, Esc cierra,
 * foco devuelto al cerrar y scroll de la pagina bloqueado. Reutiliza los estilos .pmh (PreMatchHowTo).
 */

const props = defineProps<{
    open: boolean;
    title: string;
    closeLabel: string;
    isDark: boolean;
    busy?: boolean;
}>();

const emit = defineEmits<{ (e: 'close'): void }>();

const sheetEl = ref<HTMLElement | null>(null);
const titleId = `pms-title-${Math.random().toString(36).slice(2, 8)}`;
let previousFocus: HTMLElement | null = null;
let unregisterLayer: (() => void) | null = null;

function close() {
    if (!props.busy) {
        emit('close');
    }
}

function focusables(): HTMLElement[] {
    return Array.from(
        sheetEl.value?.querySelectorAll<HTMLElement>(
            'button:not([disabled]), a[href], input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
        ) ?? []
    ).filter((el) => el.offsetParent !== null);
}

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        event.preventDefault();
        close();
        return;
    }
    if (event.key === 'Tab') {
        const items = focusables();
        if (items.length === 0) {
            return;
        }
        const first = items[0];
        const last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
}

watch(
    () => props.open,
    async (open) => {
        unregisterLayer?.();
        unregisterLayer = null;
        if (open) {
            unregisterLayer = registerLayer(close);
            previousFocus = document.activeElement as HTMLElement | null;
            document.addEventListener('keydown', onKeydown);
            document.documentElement.classList.add('pmh-lock');
            await nextTick();
            const autofocus = sheetEl.value?.querySelector<HTMLElement>('[data-autofocus]');
            (autofocus ?? sheetEl.value?.querySelector<HTMLElement>('.pmh__close'))?.focus();
        } else {
            document.removeEventListener('keydown', onKeydown);
            document.documentElement.classList.remove('pmh-lock');
            previousFocus?.focus?.();
            previousFocus = null;
        }
    },
    { immediate: true }
);

onBeforeUnmount(() => {
    unregisterLayer?.();
    document.removeEventListener('keydown', onKeydown);
    document.documentElement.classList.remove('pmh-lock');
});
</script>

<template>
    <Teleport to="body">
        <Transition name="pmh-fade">
            <div v-if="open" class="pmh pms" :class="{ 'pmh--dark': isDark }" @click.self="close">
                <Transition name="pmh-sheet" appear>
                    <div ref="sheetEl" class="pmh__sheet pms__sheet" role="dialog" aria-modal="true" :aria-labelledby="titleId">
                        <span class="pmh__grabber" aria-hidden="true"></span>
                        <header class="pmh__header">
                            <h2 :id="titleId" class="pmh__title">{{ title }}</h2>
                            <button type="button" class="pmh__close" :aria-label="closeLabel" :disabled="busy" @click="close">
                                <i class="fas fa-xmark" aria-hidden="true"></i>
                            </button>
                        </header>
                        <div class="pms__body">
                            <slot />
                        </div>
                        <footer v-if="$slots.footer" class="pms__footer">
                            <slot name="footer" />
                        </footer>
                    </div>
                </Transition>
            </div>
        </Transition>
    </Teleport>
</template>
