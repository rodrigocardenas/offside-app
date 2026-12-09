import { computed, onMounted, ref } from 'vue';

/*
 * Portada del grupo como fondo de la cabecera de Pre Match (T75).
 * Se precarga la imagen: solo si carga se aplica (clase --image + variable CSS); si falla o no hay URL,
 * la cabecera conserva el degradado "fuego" de siempre.
 */
export function usePreMatchCover(getUrl: () => string | undefined) {
    const ready = ref(false);

    const style = computed(() => {
        const url = getUrl();
        // JSON.stringify escapa comillas y barras: url("...") seguro dentro del estilo
        return ready.value && url ? { '--pml-hero-image': `url(${JSON.stringify(url)})` } : undefined;
    });

    onMounted(() => {
        const url = getUrl();
        if (!url) {
            return;
        }
        const img = new Image();
        img.onload = () => {
            ready.value = true;
        };
        img.onerror = () => {
            ready.value = false;
        };
        img.src = url;
    });

    return { coverReady: ready, coverStyle: style };
}
