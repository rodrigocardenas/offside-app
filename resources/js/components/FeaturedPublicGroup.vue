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
    position: relative;
    box-sizing: border-box;
    display: flex;
    flex: 0 0 auto;
    flex-direction: column;
    gap: 18px;
    width: 330px;
    max-width: calc(100vw - 56px);
    min-height: 220px;
    overflow: hidden;
    padding: 20px;
    color: #23313b;
    background: #fff;
    border: 1px solid #d5dfe5;
    border-radius: 12px;
    box-shadow: 0 4px 14px rgb(23 49 67 / 8%);
    animation: featured-card-in 420ms ease-out both;
}

.featured-public-card::after {
    position: absolute;
    inset: 0;
    z-index: 0;
    pointer-events: none;
    content: '';
    background: linear-gradient(110deg, transparent 38%, rgb(255 255 255 / 28%) 50%, transparent 62%);
    transform: translateX(-120%);
    animation: featured-card-sheen 900ms ease-out 180ms both;
}

.featured-public-card--dark {
    color: #edf4f7;
    background: #142630;
    border-color: #304651;
    box-shadow: 0 6px 18px rgb(0 0 0 / 22%);
}

.featured-public-card--champions {
    border-top: 3px solid #4587b5;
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
    color: #315d78;
    font-size: 11px;
    font-weight: 750;
    text-transform: uppercase;
}

.featured-public-card--dark .featured-public-card__eyebrow {
    color: #a9cadd;
}

.featured-public-card__badge {
    flex: 0 0 auto;
    padding: 4px 8px;
    color: #365266;
    background: #edf3f6;
    border-radius: 4px;
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
}

.featured-public-card--dark .featured-public-card__badge {
    color: #d7e5ed;
    background: #263d49;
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
    color: #62727c;
    font-size: 13px;
}

.featured-public-card--dark .featured-public-card__meta {
    color: #b6c4ca;
}

.featured-public-card__meta span {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.featured-public-card__meta i {
    color: #4587b5;
}

.featured-public-card form {
    margin-top: auto;
}

.featured-public-card__action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    box-sizing: border-box;
    width: 100%;
    min-height: 44px;
    padding: 10px 14px;
    color: #fff;
    background: #315f7d;
    border: 1px solid #315f7d;
    border-radius: 6px;
    font: inherit;
    font-size: 14px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background-color 160ms ease, border-color 160ms ease;
}

.featured-public-card--champions .featured-public-card__action {
    background: #236d91;
    border-color: #236d91;
}

.featured-public-card__action:hover:not(:disabled) {
    background: #214b64;
    border-color: #214b64;
}

.featured-public-card__action:focus-visible {
    outline: 3px solid #85c7e6;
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

@keyframes featured-card-sheen {
    to { transform: translateX(120%); }
}

@media (prefers-reduced-motion: reduce) {
    .featured-public-card,
    .featured-public-card::after {
        animation: none;
    }

    .featured-public-card__action {
        transition: none;
    }
}
</style>