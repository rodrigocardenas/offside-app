<script setup lang="ts">
import { ref } from 'vue';

const props = defineProps<{
    groupName: string;
    groupCode: string;
    membersCount: number;
    groupUrl: string;
    joinUrl: string;
    csrfToken: string;
    isMember: boolean;
    isChampions: boolean;
    isDark: boolean;
    publicLabel: string;
    membersLabel: string;
    joinLabel: string;
    alreadyMemberLabel: string;
    expirationLabel: string;
}>();

const isSubmitting = ref(false);
</script>

<template>
    <article
        class="featured-public-card"
        :class="{
            'featured-public-card--dark': props.isDark,
            'featured-public-card--champions': props.isChampions
        }"
    >
        <div class="featured-public-card__heading">
            <p class="featured-public-card__eyebrow">
                <i :class="props.isChampions ? 'fas fa-trophy' : 'fas fa-globe'" aria-hidden="true"></i>
                <span>{{ props.isChampions ? 'UEFA Champions League' : props.publicLabel }}</span>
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

        <a v-if="props.isMember" class="featured-public-card__action" :href="props.groupUrl">
            <i class="fas fa-check" aria-hidden="true"></i>
            <span>{{ props.alreadyMemberLabel }}</span>
        </a>

        <form v-else :action="props.joinUrl" method="POST" @submit="isSubmitting = true">
            <input type="hidden" name="_token" :value="props.csrfToken">
            <input type="hidden" name="code" :value="props.groupCode">
            <button class="featured-public-card__action" type="submit" :disabled="isSubmitting">
                <i :class="isSubmitting ? 'fas fa-spinner fa-spin' : 'fas fa-arrow-right'" aria-hidden="true"></i>
                <span>{{ props.joinLabel }}</span>
            </button>
        </form>
    </article>
</template>

<style scoped>
.featured-public-card {
    --card-accent: #00deb0;
    --card-accent-deep: #17b796;
    position: relative;
    box-sizing: border-box;
    display: flex;
    flex: 0 0 auto;
    flex-direction: column;
    gap: 18px;
    width: 330px;
    max-width: calc(100vw - 56px);
    min-height: 220px;
    margin-top: 12px;
    overflow: hidden;
    padding: 20px;
    color: #003b2f;
    background-color: #003b2f;
    background-image:
        linear-gradient(108deg, rgb(255 255 255 / 90%) 0%, rgb(255 255 255 / 76%) 52%, rgb(255 255 255 / 88%) 100%),
        url('/images/championsleague_portada.avif');
    background-position: center, center 42%;
    background-size: cover;
    background-repeat: no-repeat;
    border: 1px solid rgb(0 222 176 / 54%);
    border-top: 3px solid var(--card-accent);
    border-radius: 12px;
    box-shadow: 0 7px 20px rgb(0 59 47 / 10%);
    animation: featured-card-in 360ms ease-out both;
}

.featured-public-card--dark {
    color: #f1fff8;
    background-color: #0a2e2c;
    background-image:
        linear-gradient(108deg, rgb(0 0 0 / 88%) 0%, rgb(0 0 0 / 74%) 52%, rgb(0 0 0 / 86%) 100%),
        url('/images/championsleague_portada.avif');
    background-position: center, center 42%;
    background-size: cover;
    background-repeat: no-repeat;
    border-color: #1d5956;
    border-top-color: var(--card-accent);
    box-shadow: 0 7px 22px rgb(0 0 0 / 20%);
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
}

.featured-public-card__eyebrow {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    margin: 0;
    padding: 7px 10px;
    color: #003b2f;
    background: #fff;
    border: 1px solid rgb(0 59 47 / 12%);
    border-radius: 6px;
    font-size: 11px;
    font-weight: 750;
    text-transform: uppercase;
}

.featured-public-card--dark .featured-public-card__eyebrow {
    color: #e8fff5;
    background: #101714;
    border-color: rgb(255 255 255 / 14%);
}

.featured-public-card__badge {
    flex: 0 0 auto;
    padding: 4px 8px;
    color: #003b2f;
    background: #fff;
    border: 1px solid rgb(0 59 47 / 12%);
    border-radius: 4px;
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
}

.featured-public-card--dark .featured-public-card__badge {
    color: #e8fff5;
    background: #101714;
    border-color: rgb(255 255 255 / 14%);
}

.featured-public-card__name {
    display: -webkit-box;
    overflow: hidden;
    margin: 0;
    color: inherit;
    font-size: 18px;
    font-weight: 750;
    line-height: 1.3;
    overflow-wrap: anywhere;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
}

.featured-public-card__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 18px;
    color: #263d34;
    font-size: 13px;
}

.featured-public-card--dark .featured-public-card__meta {
    color: #e4eee8;
}

.featured-public-card__meta span {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.featured-public-card__meta i {
    color: #087c61;
}

.featured-public-card--dark .featured-public-card__meta i {
    color: var(--card-accent);
}

.featured-public-card form {
    margin-top: auto;
}

.featured-public-card__action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    box-sizing: border-box;
    width: 100%;
    min-height: 38px;
    padding: 8px 12px;
    color: #003b2f;
    background: var(--card-accent);
    border: 1px solid var(--card-accent-deep);
    border-radius: 6px;
    font: inherit;
    font-size: 13px;
    font-weight: 650;
    text-decoration: none;
    cursor: pointer;
    transition: background-color 160ms ease, border-color 160ms ease, transform 160ms ease;
}

.featured-public-card__action:hover:not(:disabled) {
    background: #17b796;
    border-color: #0e6b56;
    transform: translateY(-1px);
}

.featured-public-card--dark .featured-public-card__action {
    color: #003b2f;
    background: #00deb0;
    border-color: #00deb0;
}

.featured-public-card__action:focus-visible {
    outline: 3px solid #00deb0;
    outline-offset: 3px;
}

.featured-public-card__action:disabled {
    opacity: 0.7;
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
}
</style>