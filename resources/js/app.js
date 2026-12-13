import './bootstrap';
import Alpine from 'alpinejs';
// Font Awesome como CSS + webfonts (mismo paquete 6.7.2). Antes se importaba el kit SVG+JS
// (js/all), que metia ~1,5 MB de definiciones de iconos en el chunk inicial (T36).
import '@fortawesome/fontawesome-free/css/all.min.css';
import './toast-helper';
import './header-dropdown';
import './navigation';
import './layers';
import './android-back-button';
import './pull-to-refresh';
import './deep-links';
import './profile-preferences';
import './google-oauth-service'; // ✅ Google OAuth para Capacitor

window.Alpine = Alpine;

// Inicializar Alpine después de que el DOM esté completamente cargado
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        Alpine.start();
    });
} else {
    Alpine.start();
}

// Sistema global de prevención de envíos duplicados
const formSubmissionTracker = {
    submissions: new Map(),

    isSubmitting(formId) {
        return this.submissions.get(formId) || false;
    },

    startSubmission(formId) {
        this.submissions.set(formId, true);
        // Limpiar después de 10 segundos por si acaso
        setTimeout(() => {
            this.submissions.delete(formId);
        }, 10000);
    },

    endSubmission(formId) {
        this.submissions.delete(formId);
    }
};

// Función global para prevenir envíos duplicados
function preventDuplicateSubmissions() {
    const forms = document.querySelectorAll('form:not(#chatForm)');
    forms.forEach(form => {
        const formId = form.id || `form_${Math.random().toString(36).substring(7)}`;
        form.id = formId;

        let isSubmitting = false;
        const submitButton = form.querySelector('button[type="submit"]');

        if (submitButton) {
            form.addEventListener('submit', async function(e) {
                if (formSubmissionTracker.isSubmitting(formId)) {
                    e.preventDefault();
                    return false;
                }

                formSubmissionTracker.startSubmission(formId);
                isSubmitting = true;
                submitButton.disabled = true;

                // Agregar clase de carga
                submitButton.classList.add('opacity-50', 'cursor-not-allowed');

                // Si el formulario tiene un campo de token, actualizarlo
                const tokenField = form.querySelector('input[name="_token"]');
                if (tokenField) {
                    tokenField.value = document.querySelector('meta[name="csrf-token"]').content;
                }

                try {
                    // Esperar a que se complete el envío
                    await new Promise(resolve => setTimeout(resolve, 100));
                } catch (error) {
                    console.error('Error en el envío del formulario:', error);
                } finally {
                    // Restaurar el botón después de 5 segundos si no hay respuesta
                    setTimeout(() => {
                        if (isSubmitting) {
                            isSubmitting = false;
                            submitButton.disabled = false;
                            submitButton.classList.remove('opacity-50', 'cursor-not-allowed');
                            formSubmissionTracker.endSubmission(formId);
                        }
                    }, 5000);
                }
            });
        }
    });
}

// Inicializar prevención de duplicados
document.addEventListener('DOMContentLoaded', function() {
    preventDuplicateSubmissions();
});

const featuredPublicGroupMounts = document.querySelectorAll('[data-featured-public-group]');

if (featuredPublicGroupMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/FeaturedPublicGroup.vue')
    ]).then(([{ createApp }, { default: FeaturedPublicGroup }]) => {
        featuredPublicGroupMounts.forEach((element) => {
            const data = element.dataset;

            createApp(FeaturedPublicGroup, {
                groupName: data.groupName,
                groupCode: data.groupCode,
                membersCount: Number(data.membersCount || 0),
                groupUrl: data.groupUrl,
                joinUrl: data.joinUrl,
                csrfToken: data.csrfToken,
                isMember: data.isMember === 'true',
                isChampions: data.isChampions === 'true',
                competitionType: data.competitionType || '',
                coverUrl: data.coverUrl || '',
                isDark: data.isDark === 'true',
                publicLabel: data.publicLabel,
                membersLabel: data.membersLabel,
                joinLabel: data.joinLabel,
                alreadyMemberLabel: data.alreadyMemberLabel,
                enterLabel: data.enterLabel || '',
                expirationLabel: data.expirationLabel || ''
            }).mount(element);
        });
    }).catch((error) => {
        console.error('No se pudo cargar el grupo destacado:', error);
    });
}

// T76: estado de las islas Vue para el CSS anti-parpadeo (ver app-layout y components.css):
// data-island-mounted = Vue ya pinta (su propio skeleton); data-island-failed = se ensena el fallback Blade.
const markIslandMounted = (element) => element.setAttribute('data-island-mounted', '');
const setIslandFailed = (element, failed) => element.toggleAttribute('data-island-failed', !!failed);

// Predicciones del grupo (contrato C5): isla Vue con import() solo donde hay [data-group-questions].
// El carrusel Blade de dentro es el fallback: se retira cuando Vue ya tiene datos (onReady);
// si el chunk o el GET fallan, se queda y sigue funcionando con su formulario.
const groupQuestionsMounts = document.querySelectorAll('[data-group-questions]');

if (groupQuestionsMounts.length > 0) {
    const parseJson = (value, fallback) => {
        try {
            return value ? JSON.parse(value) : fallback;
        } catch (error) {
            return fallback;
        }
    };

    Promise.all([
        import('vue'),
        import('./components/GroupQuestions.vue')
    ]).then(([{ createApp }, { default: GroupQuestions }]) => {
        groupQuestionsMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-gq-fallback]');
            const extraSlide = fallback ? fallback.querySelector('[data-gq-extra-slide]') : null;
            const target = document.createElement('div');
            element.appendChild(target);

            createApp(GroupQuestions, {
                questionsUrl: data.questionsUrl,
                answerUrlTemplate: data.answerUrlTemplate,
                csrfToken: data.csrfToken,
                isDark: data.isDark === 'true',
                timezone: data.timezone || '',
                locale: data.locale || document.documentElement.lang || 'es',
                defaultCrest: data.defaultCrest,
                loginUrl: data.loginUrl,
                shareUrlTemplate: data.shareUrlTemplate || null,
                extras: parseJson(data.extras, {}),
                i18n: parseJson(data.i18n, {}),
                theme: parseJson(data.theme, {}),
                backgroundUrl: data.backgroundUrl || '',
                extraSlide,
                onReady: () => {
                    markIslandMounted(element);
                    if (fallback) {
                        fallback.remove();
                    }
                },
                onFallback: () => setIslandFailed(element, true),
            }).mount(target);
        });
    }).catch((error) => {
        groupQuestionsMounts.forEach((element) => setIslandFailed(element, true));
        // Se queda el carrusel Blade
        console.error('No se pudieron cargar las predicciones del grupo:', error);
    });
}

// Ranking del grupo (contrato C7): isla Vue con import() solo donde hay [data-group-ranking].
// El ranking Blade de dentro es el fallback: se oculta mientras carga, se retira con datos (onReady)
// y vuelve a mostrarse si la API falla (onFallback); si el chunk no carga, sigue visible.
const groupRankingMounts = document.querySelectorAll('[data-group-ranking]');

if (groupRankingMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/GroupRanking.vue')
    ]).then(([{ createApp }, { default: GroupRanking }]) => {
        groupRankingMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-gr-fallback]');
            const target = document.createElement('div');
            element.appendChild(target);

            let i18n = {};
            try {
                i18n = data.i18n ? JSON.parse(data.i18n) : {};
            } catch (error) {
                i18n = {};
            }

            createApp(GroupRanking, {
                endpoint: data.endpoint,
                loginUrl: data.loginUrl,
                isDark: data.isDark === 'true',
                locale: data.locale || document.documentElement.lang || 'es',
                i18n,
                onFallback: (show) => {
                    setIslandFailed(element, show);
                    if (fallback) {
                        fallback.hidden = !show;
                    }
                },
                onReady: () => {
                    if (fallback) {
                        fallback.remove();
                    }
                },
            }).mount(target);
            markIslandMounted(element);
        });
    }).catch((error) => {
        groupRankingMounts.forEach((element) => setIslandFailed(element, true));
        // Se queda el ranking Blade
        console.error('No se pudo cargar el ranking del grupo:', error);
    });
}

// Lista de Pre Match del grupo (contrato C9, T62): isla Vue con import() solo donde hay [data-pre-match-list].
// La lista Blade de dentro ([data-pml-fallback]) se oculta mientras carga, se retira con datos (onReady)
// y vuelve a mostrarse si la API falla por red o servidor (onFallback); si el chunk no carga, sigue visible.
const preMatchListMounts = document.querySelectorAll('[data-pre-match-list]');

if (preMatchListMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/PreMatchList.vue')
    ]).then(([{ createApp }, { default: PreMatchList }]) => {
        preMatchListMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-pml-fallback]');
            const target = document.createElement('div');
            element.prepend(target);

            const parse = (value) => {
                try {
                    return value ? JSON.parse(value) : {};
                } catch (error) {
                    return {};
                }
            };

            createApp(PreMatchList, {
                endpoint: data.endpoint,
                loginUrl: data.loginUrl,
                groupId: Number(data.groupId),
                groupUrl: data.groupUrl,
                isDark: data.isDark === 'true',
                locale: data.locale || document.documentElement.lang || 'es',
                i18n: parse(data.i18n),
                howtoI18n: parse(data.howtoI18n),
                coverUrl: data.coverUrl || '',
                onFallback: (show) => {
                    setIslandFailed(element, show);
                    if (fallback) {
                        fallback.hidden = !show;
                    }
                },
                onReady: () => {
                    if (fallback) {
                        fallback.remove();
                    }
                },
            }).mount(target);
            markIslandMounted(element);
        });
    }).catch((error) => {
        preMatchListMounts.forEach((element) => setIslandFailed(element, true));
        // Se queda la lista Blade
        console.error('No se pudo cargar la lista de Pre Match:', error);
    });
}

// Detalle de Pre Match (contrato C10, T70): misma estrategia que la lista. Al retirar el fallback
// ([data-pmd-fallback]) el polling Blade de la pagina se detiene solo (ver pre-match/show.blade.php).
const preMatchDetailMounts = document.querySelectorAll('[data-pre-match-detail]');

if (preMatchDetailMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/PreMatchDetail.vue')
    ]).then(([{ createApp }, { default: PreMatchDetail }]) => {
        preMatchDetailMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-pmd-fallback]');
            const target = document.createElement('div');
            element.prepend(target);

            const parse = (value) => {
                try {
                    return value ? JSON.parse(value) : {};
                } catch (error) {
                    return {};
                }
            };

            createApp(PreMatchDetail, {
                endpoint: data.endpoint,
                loginUrl: data.loginUrl,
                listUrl: data.listUrl,
                isDark: data.isDark === 'true',
                locale: data.locale || document.documentElement.lang || 'es',
                i18n: parse(data.i18n),
                howtoI18n: parse(data.howtoI18n),
                coverUrl: data.coverUrl || '',
                onFallback: (show) => {
                    setIslandFailed(element, show);
                    if (fallback) {
                        fallback.hidden = !show;
                    }
                },
                onReady: () => {
                    if (fallback) {
                        fallback.remove();
                    }
                },
            }).mount(target);
            markIslandMounted(element);
        });
    }).catch((error) => {
        preMatchDetailMounts.forEach((element) => setIslandFailed(element, true));
        // Se queda la vista Blade
        console.error('No se pudo cargar el detalle de Pre Match:', error);
    });
}

// Chat del grupo (contrato C11, T72): isla Vue en [data-group-chat]; el chat Blade de dentro es el fallback.
// Al cargar toma el boton flotante (#chatToggle) y su badge pasa a ser el numero de no leidos.
const groupChatMounts = document.querySelectorAll('[data-group-chat]');

if (groupChatMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/GroupChat.vue')
    ]).then(([{ createApp }, { default: GroupChat }]) => {
        groupChatMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-gc-fallback]');
            const target = document.createElement('div');
            element.prepend(target);

            let i18n = {};
            try {
                i18n = data.i18n ? JSON.parse(data.i18n) : {};
            } catch (error) {
                i18n = {};
            }

            createApp(GroupChat, {
                messagesUrl: data.messagesUrl,
                sendUrl: data.sendUrl,
                readUrl: data.readUrl,
                unreadUrl: data.unreadUrl,
                loginUrl: data.loginUrl,
                isDark: data.isDark === 'true',
                locale: data.locale || document.documentElement.lang || 'es',
                toggleSelector: data.toggleSelector,
                badgeSelector: data.badgeSelector,
                i18n,
                onFallback: (show) => {
                    setIslandFailed(element, show);
                    if (fallback) {
                        fallback.hidden = !show;
                    }
                },
                onReady: () => {
                    if (fallback) {
                        fallback.remove();
                    }
                },
            }).mount(target);
            markIslandMounted(element);
        });
    }).catch((error) => {
        groupChatMounts.forEach((element) => setIslandFailed(element, true));
        // Se queda el chat Blade
        console.error('No se pudo cargar el chat del grupo:', error);
    });
}

// Perfil (contrato C13, T80): isla Vue en [data-profile-view]; el formulario Blade de dentro es el fallback.
const profileViewMounts = document.querySelectorAll('[data-profile-view]');

if (profileViewMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/ProfileView.vue')
    ]).then(([{ createApp }, { default: ProfileView }]) => {
        profileViewMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-pf-fallback]');
            const target = document.createElement('div');
            element.prepend(target);

            let i18n = {};
            try {
                i18n = data.i18n ? JSON.parse(data.i18n) : {};
            } catch (error) {
                i18n = {};
            }

            createApp(ProfileView, {
                dataUrl: data.dataUrl,
                updateUrl: data.updateUrl,
                deleteUrl: data.deleteUrl,
                loginUrl: data.loginUrl,
                isDark: data.isDark === 'true',
                locale: data.locale || document.documentElement.lang || 'es',
                i18n,
                onFallback: (show) => {
                    setIslandFailed(element, show);
                    if (fallback) {
                        fallback.hidden = !show;
                    }
                },
                onReady: () => {
                    if (fallback) {
                        fallback.remove();
                    }
                },
            }).mount(target);
            markIslandMounted(element);
        });
    }).catch((error) => {
        profileViewMounts.forEach((element) => setIslandFailed(element, true));
        // Se queda el formulario Blade
        console.error('No se pudo cargar el perfil:', error);
    });
}

// Comunidad (contrato C14, T83): isla Vue en [data-community-feed]; el aviso Blade de dentro es el fallback.
const communityFeedMounts = document.querySelectorAll('[data-community-feed]');

if (communityFeedMounts.length > 0) {
    Promise.all([
        import('vue'),
        import('./components/CommunityFeed.vue')
    ]).then(([{ createApp }, { default: CommunityFeed }]) => {
        communityFeedMounts.forEach((element) => {
            const data = element.dataset;
            const fallback = element.querySelector('[data-cm-fallback]');
            const target = document.createElement('div');
            element.prepend(target);

            let i18n = {};
            try {
                i18n = data.i18n ? JSON.parse(data.i18n) : {};
            } catch (error) {
                i18n = {};
            }

            createApp(CommunityFeed, {
                dataUrl: data.dataUrl,
                likeUrlTemplate: data.likeUrlTemplate,
                remindUrlTemplate: data.remindUrlTemplate,
                loginUrl: data.loginUrl,
                isDark: data.isDark === 'true',
                coverUrl: data.coverUrl || undefined,
                locale: data.locale || document.documentElement.lang || 'es',
                i18n,
                onFallback: (show) => setIslandFailed(element, show),
                onReady: () => {
                    if (fallback) {
                        fallback.remove();
                    }
                },
            }).mount(target);
            markIslandMounted(element);
        });
    }).catch((error) => {
        communityFeedMounts.forEach((element) => setIslandFailed(element, true));
        console.error('No se pudo cargar la comunidad:', error);
    });
}
