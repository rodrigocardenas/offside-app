<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';

/*
 * Explicador "Como se juega" de Pre Match (T62): bottom sheet casi a pantalla completa con pasos deslizables.
 * Las reglas salen de PreMatchController / GroupController (crear, proponer, votar por unanimidad, resolver, penitencias).
 * Accesible: role="dialog" + aria-modal, foco atrapado, Esc cierra, foco devuelto al cerrar; prefers-reduced-motion.
 */

const props = defineProps<{
    open: boolean;
    isDark: boolean;
    i18n: Record<string, string>;
}>();

const emit = defineEmits<{ (e: 'close'): void }>();

const t = new Proxy(props.i18n, {
    get: (target, key: string) => target[key] ?? key,
});

const steps = computed(() => [
    { icon: 'fa-fire', anim: 'pop', title: t.step1_title, text: t.step1_text, tip: t.step1_tip },
    { icon: 'fa-user-plus', anim: 'drop', title: t.stepj_title, text: t.stepj_text, tip: t.stepj_tip },
    { icon: 'fa-lightbulb', anim: 'glow', title: t.step2_title, text: t.step2_text, tip: t.step2_tip },
    { icon: 'fa-check-to-slot', anim: 'drop', title: t.step3_title, text: t.step3_text, tip: t.step3_tip },
    { icon: 'fa-scale-balanced', anim: 'swing', title: t.step4_title, text: t.step4_text, tip: t.step4_tip },
]);

const current = ref(0);
const direction = ref<'next' | 'prev'>('next');
const sheetEl = ref<HTMLElement | null>(null);
const titleId = `pmh-title-${Math.random().toString(36).slice(2, 8)}`;
let previousFocus: HTMLElement | null = null;
let startX: number | null = null;
let startY: number | null = null;

const isLast = computed(() => current.value === steps.value.length - 1);

function go(index: number) {
    if (index < 0 || index >= steps.value.length || index === current.value) {
        return;
    }
    direction.value = index > current.value ? 'next' : 'prev';
    current.value = index;
}

function next() {
    if (isLast.value) {
        close();
        return;
    }
    go(current.value + 1);
}

function prev() {
    go(current.value - 1);
}

function close() {
    emit('close');
}

function focusables(): HTMLElement[] {
    return Array.from(
        sheetEl.value?.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])') ?? []
    ).filter((el) => el.offsetParent !== null);
}

function onKeydown(event: KeyboardEvent) {
    if (!props.open) {
        return;
    }
    if (event.key === 'Escape') {
        event.preventDefault();
        close();
        return;
    }
    if (event.key === 'ArrowRight') {
        go(current.value + 1);
        return;
    }
    if (event.key === 'ArrowLeft') {
        prev();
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

// Swipe horizontal (pointer events: tactil y raton)
function onPointerDown(event: PointerEvent) {
    startX = event.clientX;
    startY = event.clientY;
}

function onPointerUp(event: PointerEvent) {
    if (startX === null || startY === null) {
        return;
    }
    const dx = event.clientX - startX;
    const dy = event.clientY - startY;
    startX = null;
    startY = null;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) {
        if (dx < 0) {
            go(current.value + 1);
        } else {
            prev();
        }
    }
}

watch(
    () => props.open,
    async (open) => {
        if (open) {
            current.value = 0;
            previousFocus = document.activeElement as HTMLElement | null;
            document.addEventListener('keydown', onKeydown);
            document.documentElement.classList.add('pmh-lock');
            await nextTick();
            sheetEl.value?.querySelector<HTMLElement>('.pmh__close')?.focus();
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
    document.removeEventListener('keydown', onKeydown);
    document.documentElement.classList.remove('pmh-lock');
});
</script>

<template>
    <Teleport to="body">
        <Transition name="pmh-fade">
            <div v-if="open" class="pmh" :class="{ 'pmh--dark': isDark }" @click.self="close">
                <Transition name="pmh-sheet" appear>
                    <div
                        ref="sheetEl"
                        class="pmh__sheet"
                        role="dialog"
                        aria-modal="true"
                        :aria-labelledby="titleId"
                    >
                        <span class="pmh__grabber" aria-hidden="true"></span>
                        <header class="pmh__header">
                            <h2 :id="titleId" class="pmh__title">{{ t.title }}</h2>
                            <button type="button" class="pmh__close" :aria-label="t.close" @click="close">
                                <i class="fas fa-xmark" aria-hidden="true"></i>
                            </button>
                        </header>

                        <div class="pmh__body" @pointerdown="onPointerDown" @pointerup="onPointerUp" @pointercancel="startX = null">
                            <Transition :name="`pmh-step-${direction}`" mode="out-in">
                                <article
                                    :key="current"
                                    class="pmh__step"
                                    aria-live="polite"
                                    :aria-label="t.step_of.replace(':current', String(current + 1)).replace(':total', String(steps.length))"
                                >
                                    <div class="pmh__art" :class="`pmh__art--${steps[current].anim}`" aria-hidden="true">
                                        <span class="pmh__ring"></span>
                                        <span class="pmh__icon"><i class="fas" :class="steps[current].icon" aria-hidden="true"></i></span>
                                        <span class="pmh__num">{{ current + 1 }}</span>
                                    </div>
                                    <h3 class="pmh__step-title">{{ steps[current].title }}</h3>
                                    <p class="pmh__step-text">{{ steps[current].text }}</p>
                                    <p class="pmh__tip"><i class="fas fa-circle-info" aria-hidden="true"></i> {{ steps[current].tip }}</p>
                                </article>
                            </Transition>
                        </div>

                        <footer class="pmh__footer">
                            <div class="pmh__dots" role="group" :aria-label="t.steps">
                                <button
                                    v-for="(step, index) in steps"
                                    :key="index"
                                    type="button"
                                    class="pmh__dot"
                                    :class="{ 'pmh__dot--on': index === current }"
                                    :aria-label="t.go_to_step.replace(':step', String(index + 1))"
                                    :aria-current="index === current ? 'step' : undefined"
                                    @click="go(index)"
                                ></button>
                            </div>
                            <div class="pmh__nav">
                                <button v-if="current > 0" type="button" class="pmh__btn pmh__btn--ghost" @click="prev">{{ t.prev }}</button>
                                <button type="button" class="pmh__btn pmh__btn--primary" @click="next">
                                    {{ isLast ? t.done : t.next }}
                                </button>
                            </div>
                        </footer>
                    </div>
                </Transition>
            </div>
        </Transition>
    </Teleport>
</template>
