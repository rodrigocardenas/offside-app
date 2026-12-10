/*
 * Gestor de Comunidad (admin, C14, T84). JS sin dependencias para el formulario:
 * campos segun el tipo, vista previa de la imagen, del video (misma lista blanca que CommunityEmbed)
 * y de la tarjeta tal como se vera en la app. Todo se pinta con textContent (sin HTML inyectado).
 */

// datetime-local -> ISO con zona: el servidor esta en UTC y el admin escribe su hora local.
// El input visible no lleva name; un hidden con el mismo nombre envia el ISO (T84).
function syncLocalDatetimes(root = document) {
    const pad = (n) => String(n).padStart(2, '0');
    root.querySelectorAll('input[data-local-datetime]').forEach((visible) => {
        const hidden = visible.form?.querySelector(`input[type="hidden"][name="${visible.dataset.localDatetime}"]`);
        if (!hidden) {
            return;
        }
        const initial = hidden.value ? new Date(hidden.value) : null;
        if (initial && !Number.isNaN(initial.getTime())) {
            visible.value = `${initial.getFullYear()}-${pad(initial.getMonth() + 1)}-${pad(initial.getDate())}T${pad(initial.getHours())}:${pad(initial.getMinutes())}`;
        }
        const sync = () => {
            const date = visible.value ? new Date(visible.value) : null;
            hidden.value = date && !Number.isNaN(date.getTime()) ? date.toISOString() : '';
            hidden.dispatchEvent(new Event('input', { bubbles: true }));
        };
        visible.addEventListener('input', sync);
        visible.addEventListener('change', sync);
    });
}

syncLocalDatetimes();

// T91: fechas de los listados en la hora local del dispositivo (igual que la app); el texto del servidor es el respaldo
function localizeTimes(root = document) {
    const formats = {
        long: new Intl.DateTimeFormat('es', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
        short: new Intl.DateTimeFormat('es', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
    };
    root.querySelectorAll('time[data-local-time]').forEach((element) => {
        const date = new Date(element.getAttribute('datetime'));
        if (!Number.isNaN(date.getTime())) {
            element.textContent = (formats[element.dataset.localTime] || formats.long).format(date);
        }
    });
}

localizeTimes();

const form = document.querySelector('[data-community-form]');

function parseEmbed(raw) {
    let url;
    try {
        url = new URL((raw || '').trim());
    } catch (error) {
        return null;
    }
    if (url.protocol !== 'https:' || url.username || url.password) {
        return null;
    }
    const host = url.hostname.toLowerCase();
    const path = url.pathname;
    let match;
    if (['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'].includes(host)) {
        let id = null;
        if (host === 'youtu.be') {
            id = path.split('/')[1] || null;
        } else if (path === '/watch') {
            id = url.searchParams.get('v');
        } else if ((match = path.match(/^\/(?:shorts|embed|live)\/([^/]+)\/?$/))) {
            id = match[1];
        }
        return id && /^[A-Za-z0-9_-]{11}$/.test(id) ? { provider: 'youtube', id, thumb: `https://i.ytimg.com/vi/${id}/hqdefault.jpg` } : null;
    }
    if (['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'].includes(host)) {
        match = path.match(/^\/@[A-Za-z0-9._]{1,40}\/video\/(\d{5,25})\/?$/);
        return match ? { provider: 'tiktok', id: match[1], thumb: null } : null;
    }
    if (['instagram.com', 'www.instagram.com'].includes(host)) {
        match = path.match(/^\/(?:p|reel|reels)\/([A-Za-z0-9_-]{5,40})\/?$/);
        return match ? { provider: 'instagram', id: match[1], thumb: null } : null;
    }
    return null;
}

const PROVIDERS = { youtube: 'YouTube', tiktok: 'TikTok', instagram: 'Instagram' };
const TYPE_LABELS = { announcement: 'Anuncio', live: 'Próximo directo', clip: 'Clip', repost: 'De la comunidad' };

if (form) {
    const $ = (selector) => form.querySelector(selector);
    const field = (name) => form.elements.namedItem(name);
    const preview = document.querySelector('[data-cm-preview]');
    const embedBox = $('[data-embed-preview]');
    const imageInput = field('image');
    const removeImage = field('remove_image');
    let imageUrl = form.dataset.imageUrl || '';
    let objectUrl = null;

    // is_pinned tiene un hidden "0" + la casilla: namedItem devolveria una lista
    const pinned = () => form.querySelector('input[type="checkbox"][name="is_pinned"]')?.checked ?? false;
    const currentType = () => form.querySelector('input[name="type"]:checked')?.value || 'announcement';

    function toggleFields() {
        const type = currentType();
        form.querySelectorAll('[data-show-for]').forEach((element) => {
            const visible = element.dataset.showFor.split(' ').includes(type);
            element.hidden = !visible;
        });
        form.querySelectorAll('[data-required-for]').forEach((input) => {
            input.required = input.dataset.requiredFor.split(' ').includes(type);
        });
    }

    function renderEmbedPreview() {
        const raw = field('embed_url')?.value || '';
        const embed = parseEmbed(raw);
        embedBox.replaceChildren();
        embedBox.hidden = raw.trim() === '';
        if (!raw.trim()) {
            return embed;
        }
        const line = document.createElement('p');
        line.className = embed ? 'ca-embed__ok' : 'ca-embed__bad';
        line.textContent = embed ? `Vídeo de ${PROVIDERS[embed.provider]} reconocido (id ${embed.id}).` : 'Enlace no válido: tiene que ser un vídeo de YouTube, TikTok o Instagram (https).';
        embedBox.append(line);
        return embed;
    }

    function renderCard() {
        if (!preview) {
            return;
        }
        const type = currentType();
        const embed = parseEmbed(field('embed_url')?.value || '');
        const title = field('title').value.trim() || 'Título de la publicación';
        const body = field('body').value.trim();
        const sourceName = field('source_name')?.value.trim() || '';
        const startsAt = field('live_starts_at')?.value;

        const card = document.createElement('article');
        card.className = `ca-card${pinned() ? ' ca-card--pinned' : ''}`;

        const meta = document.createElement('div');
        meta.className = 'ca-card__meta';
        if (pinned()) {
            const pin = document.createElement('span');
            pin.className = 'ca-tag ca-tag--pinned';
            pin.textContent = 'Fijada';
            meta.append(pin);
        }
        const tag = document.createElement('span');
        tag.className = 'ca-tag';
        tag.textContent = TYPE_LABELS[type];
        meta.append(tag);
        card.append(meta);

        const h = document.createElement('h3');
        h.className = 'ca-card__title';
        h.textContent = title;
        card.append(h);

        if (type === 'live' && startsAt) {
            const when = document.createElement('p');
            when.className = 'ca-card__when';
            const date = new Date(startsAt);
            when.textContent = `${date.toLocaleString('es', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })} · cuenta atrás en la app`;
            card.append(when);
        }
        if (body) {
            const p = document.createElement('p');
            p.className = 'ca-card__body';
            p.textContent = body;
            card.append(p);
        }

        const showImage = imageUrl && !(removeImage?.checked) && !(embed && type === 'clip');
        if (embed && type !== 'live') {
            const video = document.createElement('div');
            video.className = `ca-card__video ca-card__video--${embed.provider}`;
            const thumb = embed.thumb || (objectUrl || imageUrl) || '';
            if (thumb) {
                const img = document.createElement('img');
                img.src = thumb;
                img.alt = '';
                video.append(img);
            }
            const play = document.createElement('span');
            play.className = 'ca-card__play';
            play.textContent = '▶';
            const badge = document.createElement('span');
            badge.className = 'ca-card__provider';
            badge.textContent = PROVIDERS[embed.provider];
            video.append(play, badge);
            card.append(video);
        } else if (showImage) {
            const img = document.createElement('img');
            img.className = 'ca-card__image';
            img.src = imageUrl;
            img.alt = '';
            card.append(img);
        }

        if (sourceName) {
            const source = document.createElement('p');
            source.className = 'ca-card__source';
            source.textContent = `vía ${sourceName.startsWith('@') ? sourceName : `@${sourceName}`}`;
            card.append(source);
        }

        const actions = document.createElement('div');
        actions.className = 'ca-card__actions';
        const like = document.createElement('span');
        like.className = 'ca-card__like';
        like.textContent = '♡ 0';
        actions.append(like);
        if (type === 'live') {
            const remind = document.createElement('span');
            remind.className = 'ca-card__btn ca-card__btn--outline';
            remind.textContent = 'Recordarme';
            actions.append(remind);
            const link = field('source_url')?.value || field('embed_url')?.value;
            if (link) {
                const watch = document.createElement('span');
                watch.className = 'ca-card__btn';
                watch.textContent = /tiktok\.com/i.test(link) ? 'Ver en TikTok' : /instagram\.com/i.test(link) ? 'Ver en Instagram' : /youtu/i.test(link) ? 'Ver en YouTube' : 'Ver el directo';
                actions.append(watch);
            }
        }
        card.append(actions);
        preview.replaceChildren(card);
    }

    function refresh() {
        toggleFields();
        renderEmbedPreview();
        renderCard();
    }

    imageInput?.addEventListener('change', () => {
        const file = imageInput.files?.[0];
        if (objectUrl) {
            URL.revokeObjectURL(objectUrl);
            objectUrl = null;
        }
        const box = form.querySelector('[data-image-preview]');
        if (file && file.type.startsWith('image/')) {
            objectUrl = URL.createObjectURL(file);
            imageUrl = objectUrl;
            if (removeImage) {
                removeImage.checked = false;
            }
        } else {
            imageUrl = form.dataset.imageUrl || '';
        }
        if (box) {
            box.hidden = !imageUrl;
            const img = box.querySelector('img');
            if (imageUrl) {
                img.src = imageUrl;
                img.alt = objectUrl ? 'Imagen seleccionada' : 'Imagen actual';
            } else {
                img.removeAttribute('src');
                img.alt = '';
            }
        }
        refresh();
    });

    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    form.addEventListener('submit', () => {
        const button = form.querySelector('button[type="submit"]');
        if (button) {
            button.setAttribute('aria-disabled', 'true');
            button.textContent = 'Guardando…';
        }
    });
    refresh();
}
