<script setup lang="ts">
import { computed, ref } from 'vue';

const props = defineProps<{
    groupName: string;
    groupCode: string;
    membersCount: number;
    groupUrl: string;
    joinUrl: string;
    csrfToken: string;
    isMember: boolean;
    isChampions: boolean;
    competitionType?: string;
    coverUrl?: string;
    isDark: boolean;
    publicLabel: string;
    membersLabel: string;
    joinLabel: string;
    alreadyMemberLabel: string;
    enterLabel?: string;
    expirationLabel: string;
}>();

const isSubmitting = ref(false);

// C6: etiqueta, icono y portada por tipo de competicion. La portada real llega en coverUrl
// (fuente unica: resources/views/components/groups/group-background.php); las de aqui son el respaldo. Sin tipo conocido se mantiene lo de antes
// (Champions si isChampions; si no, etiqueta "Publico" con la portada de Champions).
const COMPETITIONS: Record<string, { label: string; icon: string; cover: string; position: string }> = {
    champions: { label: 'UEFA Champions League', icon: 'fas fa-trophy', cover: '/images/championsleague_portada.webp', position: 'center 35%' },
    laliga: { label: 'LaLiga', icon: 'fas fa-futbol', cover: '/images/laliga_portada.webp', position: 'center 40%' },
    premier: { label: 'Premier League', icon: 'fas fa-futbol', cover: '/images/premier_portada.webp', position: 'center 30%' },
};

const competition = computed(() => {
    const type = props.competitionType || (props.isChampions ? 'champions' : '');
    return COMPETITIONS[type] ?? null;
});

const cardStyle = computed(() => ({
    '--card-cover': `url('${props.coverUrl || competition.value?.cover || COMPETITIONS.champions.cover}')`,
    '--card-cover-position': competition.value?.position ?? COMPETITIONS.champions.position,
}));
</script>

<template>
    <article
        class="featured-public-card"
        :class="{
            'featured-public-card--dark': props.isDark,
            'featured-public-card--champions': props.isChampions,
            [`featured-public-card--${props.competitionType}`]: !!props.competitionType
        }"
        :style="cardStyle"
    >
        <div class="featured-public-card__heading">
            <p class="featured-public-card__eyebrow">
                <i :class="competition ? competition.icon : 'fas fa-globe'" aria-hidden="true"></i>
                <span>{{ competition ? competition.label : props.publicLabel }}</span>
            </p>
            <span class="featured-public-card__badge">{{ props.publicLabel }}</span>
        </div>

        <h3 class="featured-public-card__name">{{ props.groupName }}</h3>

        <div class="featured-public-card__meta">
            <span>
                <i class="fas fa-users" aria-hidden="true"></i>
                <strong>{{ props.membersCount }}</strong> {{ props.membersLabel }}
            </span>
            <span v-if="props.expirationLabel">
                <i class="fas fa-clock" aria-hidden="true"></i>
                {{ props.expirationLabel }}
            </span>
        </div>

        <a
            v-if="props.isMember"
            class="featured-public-card__action featured-public-card__action--member"
            :href="props.groupUrl"
        >
            <span class="featured-public-card__member-label">
                <i class="fas fa-check-circle featured-public-card__check" aria-hidden="true"></i>
                <span>
                    {{ props.alreadyMemberLabel }}<template v-if="props.enterLabel"> · {{ props.enterLabel }}</template>
                </span>
            </span>
            <i class="fas fa-arrow-right" aria-hidden="true"></i>
        </a>

        <form v-else :action="props.joinUrl" method="POST" @submit="isSubmitting = true">
            <input type="hidden" name="_token" :value="props.csrfToken">
            <input type="hidden" name="code" :value="props.groupCode">
            <button class="featured-public-card__action" type="submit" :disabled="isSubmitting" :aria-busy="isSubmitting">
                <i :class="isSubmitting ? 'fas fa-spinner fa-spin' : 'fas fa-arrow-right'" aria-hidden="true"></i>
                <span>{{ props.joinLabel }}</span>
            </button>
        </form>
    </article>
</template>

<style scoped>
/*
 * La tarjeta usa el mismo aspecto en modo claro y oscuro: texto blanco sobre
 * un scrim oscuro que garantiza el contraste con cualquier zona de la imagen.
 */
.featured-public-card {
    --card-accent: #00deb0;
    --card-accent-deep: #17b796;
    position: relative;
    box-sizing: border-box;
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    gap: 10px;
    width: auto;
    max-width: 560px;
    min-height: 200px;
    margin: 0 16px;
    overflow: hidden;
    padding: 16px;
    color: #fff;
    background-color: #02101e;
    background-image:
        var(--card-scrim, linear-gradient(180deg, rgb(4 20 40 / 10%) 0%, rgb(4 20 40 / 45%) 45%, rgb(2 14 28 / 92%) 100%)),
        var(--card-cover, url('/images/championsleague_portada.webp'));
    background-position: center, var(--card-cover-position, center 35%);
    background-size: cover;
    background-repeat: no-repeat;
    border: 1px solid rgb(255 255 255 / 14%);
    border-radius: 16px;
    box-shadow: 0 10px 24px rgb(0 30 40 / 22%);
    animation: featured-card-in 360ms ease-out both;
}

/* Centrada con max-width en tablet/desktop */
@media (min-width: 592px) {
    .featured-public-card {
        margin: 0 auto;
        width: calc(100% - 32px);
    }
}

.featured-public-card--dark {
    box-shadow: 0 10px 26px rgb(0 0 0 / 35%);
}

.featured-public-card__heading,
.featured-public-card__meta,
.featured-public-card__name,
.featured-public-card form,
.featured-public-card__action {
    position: relative;
    z-index: 1;
}

.featured-public-card__heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: auto;
}

.featured-public-card__eyebrow,
.featured-public-card__badge {
    color: #fff;
    background: rgb(255 255 255 / 16%);
    border: 1px solid rgb(255 255 255 / 28%);
    -webkit-backdrop-filter: blur(6px);
    backdrop-filter: blur(6px);
    border-radius: 999px;
    padding: 4px 10px;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.featured-public-card__eyebrow {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
    margin: 0;
}

.featured-public-card__badge {
    flex: 0 0 auto;
}

.featured-public-card__name {
    display: -webkit-box;
    overflow: hidden;
    max-width: 100%;
    margin: 0;
    padding: 0;
    color: #fff;
    font-size: 21px;
    font-weight: 750;
    line-height: 1.25;
    text-shadow: 0 2px 10px rgb(0 0 0 / 45%);
    overflow-wrap: anywhere;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
}

.featured-public-card__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 16px;
    padding: 0;
    color: rgb(255 255 255 / 85%);
    font-size: 12.5px;
}

.featured-public-card__meta strong {
    color: #fff;
}

.featured-public-card__meta span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.featured-public-card__meta i {
    color: var(--card-accent);
}

.featured-public-card form {
    margin: 4px 0 0;
}

.featured-public-card__action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    box-sizing: border-box;
    width: 100%;
    min-height: 40px;
    margin-top: 4px;
    padding: 8px 14px;
    color: #003b2f;
    background: linear-gradient(105deg, var(--card-accent-deep), var(--card-accent));
    border: 1px solid var(--card-accent-deep);
    border-radius: 10px;
    box-shadow: 0 4px 14px rgb(0 222 176 / 30%);
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background-color 160ms ease, border-color 160ms ease, box-shadow 160ms ease, transform 160ms ease;
}

.featured-public-card form .featured-public-card__action {
    margin-top: 0;
}

.featured-public-card__action:hover:not(:disabled) {
    background: linear-gradient(105deg, #129878, #00c99e);
    border-color: #00deb0;
    box-shadow: 0 6px 18px rgb(0 222 176 / 40%);
    transform: translateY(-1px);
}

.featured-public-card__action:active:not(:disabled) {
    box-shadow: 0 2px 8px rgb(0 222 176 / 30%);
    transform: translateY(0);
}

/* Estado miembro: enlace translucido, check a la izquierda y flecha a la derecha */
.featured-public-card__action--member {
    justify-content: space-between;
    color: #fff;
    background: rgb(255 255 255 / 14%);
    border: 1px solid rgb(255 255 255 / 35%);
    box-shadow: none;
    -webkit-backdrop-filter: blur(6px);
    backdrop-filter: blur(6px);
}

.featured-public-card__action--member:hover:not(:disabled) {
    background: rgb(255 255 255 / 22%);
    border-color: rgb(255 255 255 / 50%);
}

.featured-public-card__member-label {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}

.featured-public-card__check {
    color: var(--card-accent);
}

.featured-public-card__action:focus-visible {
    outline: 3px solid #00deb0;
    outline-offset: 3px;
}

.featured-public-card__action:disabled {
    /* Cargando (isSubmitting): mismo gradiente atenuado, sin elevacion */
    opacity: 0.75;
    box-shadow: 0 2px 8px rgb(0 222 176 / 20%);
    transform: none;
    cursor: wait;
}

@keyframes featured-card-in {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}

@media (prefers-reduced-motion: reduce) {
    .featured-public-card {
        animation: none;
    }

    .featured-public-card__action {
        transition: none;
    }

    .featured-public-card__action:hover:not(:disabled) {
        transform: none;
    }
}

/* Premier: cielo claro arriba y logo blanco grande -> scrim mas oscuro arriba y en el centro
   para que las etiquetas y el nombre (texto blanco) mantengan el contraste */
.featured-public-card--premier {
    --card-scrim: linear-gradient(180deg, rgb(4 20 40 / 62%) 0%, rgb(4 20 40 / 55%) 45%, rgb(2 14 28 / 94%) 100%);
}

/* LaLiga: portada oscura con logo blanco al centro -> refuerzo suave en la mitad */
.featured-public-card--laliga {
    --card-scrim: linear-gradient(180deg, rgb(4 20 40 / 20%) 0%, rgb(4 20 40 / 55%) 50%, rgb(2 14 28 / 94%) 100%);
}
</style>
