// "Share your year" on the year in review (observers/partials/year-cards.blade.php): the previews of
// the cards, and sharing or downloading one card, all cards or the reel.
import { FORMATS, drawCard } from './draw.js';

export default async function yearCards(root) {
    const data = JSON.parse(root.querySelector('[data-cards]').textContent);
    const texts = JSON.parse(root.querySelector('[data-texts]').textContent);
    const find = (name) => root.querySelector(`[data-${name}]`);
    const strip = find('strip');
    const status = find('status');
    const base = `deepskylog-${data.year}`;

    const [images] = await Promise.all([
        loadImages(data.cards),
        // A canvas draws with a font only when it has been loaded.
        ...[600, 700].map((weight) => document.fonts.load(`${weight} 40px Nunito`).catch(() => {})),
    ]);
    // A drawing that is not there any more: no empty card.
    data.cards = data.cards.filter((card) => card.kind !== 'drawings' || card.images.some((image) => images.get(image.url)));

    let format = 'story';
    let selected = 0;
    // The pictures are made before they are asked for: the share sheet and the clipboard only work
    // within the click.
    let files = [];
    let version = 0;

    const buttons = data.cards.map((card, index) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'year-card';
        button.setAttribute('aria-label', card.title);
        button.append(document.createElement('canvas'));
        button.addEventListener('click', () => select(index));
        strip.append(button);
        return button;
    });

    function select(index) {
        selected = index;
        buttons.forEach((button, other) => button.setAttribute('aria-pressed', String(other === index)));
        find('selected').textContent = `${index + 1}/${data.cards.length} · ${data.cards[index].title}`;
    }

    async function draw() {
        const current = ++version;
        const made = [];
        files = [];
        setReady(false);
        for (const [index, button] of buttons.entries()) {
            const canvas = document.createElement('canvas');
            drawCard(canvas, FORMATS[format], data, data.cards[index], images);
            const preview = button.firstChild;
            preview.width = 360;
            preview.height = Math.round((360 * canvas.height) / canvas.width);
            const ctx = preview.getContext('2d');
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(canvas, 0, 0, preview.width, preview.height);
            const blob = await new Promise((resolve) => { canvas.toBlob(resolve, 'image/png'); });
            // Another format was chosen meanwhile.
            if (current !== version) return;
            made.push(new File([blob], `${base}-${String(index + 1).padStart(2, '0')}-${data.cards[index].kind}.png`, { type: 'image/png' }));
        }
        files = made;
        setReady(true);
    }

    function setReady(ready) {
        root.querySelectorAll('[data-needs-cards]').forEach((button) => { button.disabled = !ready; });
    }

    const say = (message) => { status.textContent = message; };

    async function share(list) {
        try {
            await navigator.share({ files: list, title: texts.title, text: texts.text });
        } catch (error) {
            // The observer closing the share sheet is no error.
            if (error?.name !== 'AbortError') say(texts.shareFailed);
        }
    }

    async function download(list) {
        for (const file of list) {
            const link = document.createElement('a');
            link.href = URL.createObjectURL(file);
            link.download = file.name;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            // Browsers drop downloads that start at the same moment.
            if (list.length > 1) await new Promise((resolve) => { setTimeout(resolve, 350); });
        }
    }

    // Facebook and X take no picture from another site: it is copied, to paste into the post. Where
    // the clipboard takes no pictures it is downloaded, to add to the post.
    async function post(url) {
        const file = files[selected];
        const canCopy = window.isSecureContext && navigator.clipboard?.write && typeof ClipboardItem !== 'undefined';
        const copying = canCopy ? navigator.clipboard.write([new ClipboardItem({ 'image/png': file })]) : Promise.reject(new Error('No clipboard'));
        try {
            await copying;
            say(texts.copied);
        } catch (_) {
            await download([file]);
            say(texts.downloaded);
        }
        const link = find('open');
        link.href = url;
        link.hidden = false;
        link.focus();
    }

    const canShareFiles = (() => {
        try {
            return Boolean(navigator.canShare?.({ files: [new File(['x'], 'x.png', { type: 'image/png' })] }));
        } catch (_) {
            return false;
        }
    })();
    root.querySelectorAll('[data-native]').forEach((button) => { button.hidden = !canShareFiles; });

    find('share').addEventListener('click', () => share([files[selected]]));
    find('download').addEventListener('click', () => download([files[selected]]));
    find('share-all').addEventListener('click', () => share(files));
    find('download-all').addEventListener('click', () => download(files));
    find('facebook').addEventListener('click', () => post('https://www.facebook.com/'));
    find('x').addEventListener('click', () => post(`https://x.com/intent/post?text=${encodeURIComponent(texts.text)}`));
    root.querySelectorAll('[data-format]').forEach((radio) => radio.addEventListener('change', () => {
        format = radio.value;
        draw();
    }));

    const make = find('make-reel');
    let reel = null;
    make.addEventListener('click', async () => {
        const progress = find('progress');
        make.disabled = true;
        progress.hidden = false;
        progress.value = 0;
        say(texts.making);
        try {
            const { canMakeReel, makeReel } = await import('./reel.js');
            if (!(await canMakeReel())) {
                say(texts.noVideo);
                return;
            }
            const blob = await makeReel(data, images, (part) => { progress.value = part; });
            reel = new File([blob], `${base}-reel.mp4`, { type: 'video/mp4' });
            find('video').src = URL.createObjectURL(blob);
            find('reel').hidden = false;
            make.hidden = true;
            say(texts.ready);
        } catch (error) {
            console.error(error);
            say(texts.reelFailed);
        } finally {
            make.disabled = false;
            progress.hidden = true;
        }
    });
    find('share-reel').addEventListener('click', () => share([reel]));
    find('download-reel').addEventListener('click', () => download([reel]));

    select(0);
    await draw();
}

// The drawings of the cards, by address; those that can't be read are left out.
async function loadImages(cards) {
    const urls = cards.flatMap((card) => (card.images || []).map((image) => image.url));
    const images = new Map();
    await Promise.all(urls.map(async (url) => {
        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            if (response.ok) images.set(url, await createImageBitmap(await response.blob()));
        } catch (_) {
            // Not there, or not a picture
        }
    }));
    return images;
}
