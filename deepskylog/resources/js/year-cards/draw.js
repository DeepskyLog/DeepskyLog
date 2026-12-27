// Draws the cards of the year in review (App\Services\ObserverYearCards) on a canvas: star trails
// over a dark horizon, with the texts and numbers of the card between them. The same functions draw
// a still card (time = Infinity: everything in its place) and each frame of the reel.

export const WIDTH = 1080;

// A story is covered at the top and bottom by the buttons of the app that shows it: the card stays
// between them. A post is shown whole.
export const FORMATS = {
    story: { height: 1920, top: 250, bottom: 1430, ground: 1490, footer: 1590 },
    post: { height: 1350, top: 90, bottom: 1130, ground: 1175, footer: 1275 },
};

const LEFT = 90;
const RIGHT = WIDTH - 90;
const INNER = RIGHT - LEFT;
const FONT = 'Nunito, "Helvetica Neue", Arial, sans-serif';
const SOFT = '#c3d0ea';

// The sky of each card, from the zenith to the horizon, and its accent.
const SKIES = {
    cover: ['#050a1c', '#27406f', '#ffc970'],
    totals: ['#06102a', '#1c5a86', '#7fd4ff'],
    months: ['#0b0d2b', '#45408f', '#b9b4ff'],
    night: ['#030817', '#17465c', '#8ff0dc'],
    discoveries: ['#10082a', '#74386f', '#ffb1d8'],
    extremes: ['#04060f', '#2b3350', '#ffd9a0'],
    catalogs: ['#04131a', '#1b6350', '#93eeb0'],
    drawings: ['#0b0b12', '#4b4238', '#ffd08a'],
    instruments: ['#0a1030', '#7a4a3c', '#ffbd8a'],
    closing: ['#060b22', '#a2583f', '#ffd27a'],
};

const clamp = (value) => Math.min(1, Math.max(0, value));
const ease = (value) => 1 - (1 - clamp(value)) ** 3;

function random(seed) {
    let state = seed;
    return () => {
        state = (state * 1664525 + 1013904223) >>> 0;
        return state / 4294967296;
    };
}

const STARS = (() => {
    const next = random(20);
    return Array.from({ length: 330 }, () => ({
        radius: 30 + 1750 * Math.sqrt(next()),
        angle: 2 * Math.PI * next(),
        length: 0.1 + 0.22 * next(),
        width: 1 + 2.4 * next() ** 3,
        alpha: 0.12 + 0.42 * next() ** 2,
        colour: ['#c4d6ff', '#ffffff', '#ffe5b8', '#ffc9a0'][Math.floor(4 * next() ** 1.4)],
    }));
})();

function mix(from, to, part) {
    const channel = (colour, index) => parseInt(colour.slice(1 + 2 * index, 3 + 2 * index), 16);
    return `rgb(${[0, 1, 2].map((i) => Math.round(channel(from, i) + (channel(to, i) - channel(from, i)) * part)).join(',')})`;
}

// The sky (of `kind`, on its way to that of `next`), the trails turned by `turn` radians, the ground
// and the footer: what stays in place between the cards of the reel.
export function drawScene(ctx, format, data, kind, { next = kind, part = 0, turn = 0 } = {}) {
    const { height, ground, footer } = format;
    const gradient = ctx.createLinearGradient(0, 0, 0, ground + 60);
    gradient.addColorStop(0, mix(SKIES[kind][0], SKIES[next][0], part));
    gradient.addColorStop(0.55, mix(mixHex(SKIES[kind], 0.28), mixHex(SKIES[next], 0.28), part));
    gradient.addColorStop(1, mix(SKIES[kind][1], SKIES[next][1], part));
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, WIDTH, height);

    ctx.lineCap = 'round';
    for (const star of STARS) {
        ctx.globalAlpha = star.alpha;
        ctx.strokeStyle = star.colour;
        ctx.lineWidth = star.width;
        ctx.beginPath();
        // Around the pole the sky turns counterclockwise.
        ctx.arc(760, ground * 0.3, star.radius, star.angle - turn - star.length, star.angle - turn);
        ctx.stroke();
    }
    ctx.globalAlpha = 1;

    drawGround(ctx, format);

    ctx.textBaseline = 'alphabetic';
    text(ctx, 'DeepskyLog', LEFT, footer, { size: 38, weight: 700, colour: '#ffffff', width: 340 });
    text(ctx, `${data.name} · ${data.year}`, RIGHT, footer, { size: 32, weight: 600, colour: SOFT, width: 520, align: 'right' });
}

function mixHex([from, to], part) {
    const colour = mix(from, to, part).match(/\d+/g).map((value) => Number(value).toString(16).padStart(2, '0'));
    return `#${colour.join('')}`;
}

function drawGround(ctx, { height, ground }) {
    ctx.fillStyle = '#03050b';
    ctx.beginPath();
    ctx.moveTo(0, height);
    ctx.lineTo(0, ground - 18);
    ctx.bezierCurveTo(220, ground - 62, 380, ground + 34, 600, ground + 14);
    ctx.bezierCurveTo(780, ground - 2, 900, ground - 48, WIDTH, ground - 26);
    ctx.lineTo(WIDTH, height);
    ctx.fill();
}

// An observer at a Dobsonian on the horizon, as a silhouette.
function drawObserver(ctx, format, x) {
    ctx.save();
    ctx.translate(x, format.ground + 14);
    ctx.fillStyle = '#03050b';
    ctx.strokeStyle = '#03050b';
    ctx.lineCap = 'round';
    // The rocker box and the tube, pointing up to the left
    ctx.beginPath();
    ctx.moveTo(-52, 6);
    ctx.lineTo(-40, -74);
    ctx.lineTo(40, -74);
    ctx.lineTo(52, 6);
    ctx.fill();
    ctx.save();
    ctx.translate(0, -72);
    ctx.rotate(-0.62);
    ctx.fillRect(-29, -205, 58, 262);
    ctx.fillRect(-35, -212, 70, 16);
    ctx.fillRect(28, -178, 26, 15);
    ctx.restore();
    // The observer, bent to the eyepiece
    ctx.lineWidth = 34;
    ctx.beginPath();
    ctx.moveTo(34, -128);
    ctx.lineTo(62, -72);
    ctx.stroke();
    ctx.lineWidth = 17;
    ctx.beginPath();
    ctx.moveTo(56, -70);
    ctx.lineTo(50, 2);
    ctx.moveTo(68, -70);
    ctx.lineTo(82, 2);
    ctx.stroke();
    ctx.lineWidth = 12;
    ctx.beginPath();
    ctx.moveTo(36, -122);
    ctx.lineTo(2, -98);
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(20, -160, 23, 0, 2 * Math.PI);
    ctx.fill();
    ctx.restore();
}

function setFont(ctx, size, weight) {
    ctx.font = `${weight} ${size}px ${FONT}`;
}

// The size at which a text fits in a width.
function fit(ctx, value, size, weight, width) {
    setFont(ctx, size, weight);
    const measured = ctx.measureText(value).width;
    return measured > width ? Math.max(18, Math.floor((size * width) / measured)) : size;
}

// One line with its baseline at y, made smaller until it fits.
function text(ctx, value, x, y, { size, weight = 700, colour = '#ffffff', width = INNER, align = 'left' }) {
    const fitted = fit(ctx, value, size, weight, width);
    setFont(ctx, fitted, weight);
    ctx.fillStyle = colour;
    ctx.textAlign = align;
    ctx.fillText(value, x, y);
    ctx.textAlign = 'left';
    return fitted;
}

// The lines of a text that wraps, made smaller until there are at most `most`, and about as long as
// each other: no single word on the last line.
function wrap(ctx, value, size, weight, width, most) {
    let best = breakLines(ctx, value, size, weight, width, most);
    for (let narrower = width - 30; narrower > width / 2; narrower -= 30) {
        const lines = breakLines(ctx, value, best.size, weight, narrower, most);
        if (lines.size < best.size || lines.lines.length > best.lines.length) break;
        best = lines;
    }
    return best;
}

function breakLines(ctx, value, size, weight, width, most) {
    for (let current = size; ; current -= 4) {
        setFont(ctx, current, weight);
        const lines = [];
        for (const word of value.split(/\s+/)) {
            const longer = lines.length ? `${lines[lines.length - 1]} ${word}` : word;
            if (lines.length && ctx.measureText(longer).width <= width) lines[lines.length - 1] = longer;
            else lines.push(word);
        }
        const fits = lines.length <= most && lines.every((line) => ctx.measureText(line).width <= width);
        if (fits || current <= 28) return { lines: lines.slice(0, most), size: current };
    }
}

// Draws a part of a card that comes in after `delay` seconds.
function enter(ctx, time, delay, draw) {
    const part = ease((time - delay) / 0.55);
    if (part <= 0) return;
    ctx.save();
    ctx.globalAlpha *= part;
    ctx.translate(0, 46 * (1 - part));
    draw();
    ctx.restore();
}

const counted = (value, time, delay) => Math.round(value * ease((time - delay) / 1.1));

function title(ctx, format, card, time) {
    enter(ctx, time, 0, () => {
        text(ctx, card.title, LEFT, format.top + 50, { size: 56, weight: 700, colour: SKIES[card.kind][2] });
    });
}

const BODIES = {
    cover(ctx, format, card, time, { data }) {
        const middle = (format.top + format.bottom) / 2;
        const heading = wrap(ctx, card.title, 104, 700, INNER, 3);
        const start = middle - 190 - (heading.lines.length - 1) * heading.size * 1.08;
        enter(ctx, time, 0, () => {
            heading.lines.forEach((line, index) => {
                text(ctx, line, LEFT, start + index * heading.size * 1.08, { size: heading.size });
            });
        });
        enter(ctx, time, 0.35, () => {
            text(ctx, String(data.year), LEFT - 14, middle + 210, { size: 420, colour: SKIES.cover[2], width: INNER + 28 });
        });
        enter(ctx, time, 0.7, () => {
            text(ctx, data.name, LEFT, middle + 310, { size: 58, weight: 600 });
        });
        drawObserver(ctx, format, 850);
    },

    totals(ctx, format, card, time, { number }) {
        title(ctx, format, card, time);
        const rows = Math.ceil(card.tiles.length / 2);
        let y = format.top + (format.bottom - format.top - 330 - rows * 210) / 2 + 285;
        enter(ctx, time, 0.2, () => {
            text(ctx, number(counted(card.hero.value, time, 0.2)), LEFT - 8, y, { size: 320 });
            text(ctx, card.hero.label, LEFT, y + 76, { size: 58, weight: 600, colour: SKIES.totals[2] });
            if (card.note) text(ctx, card.note, LEFT, y + 132, { size: 38, weight: 600, colour: SOFT });
        });
        y += card.note ? 300 : 260;
        card.tiles.forEach((tile, index) => {
            const x = LEFT + (index % 2) * (INNER / 2 + 20);
            const top = y + Math.floor(index / 2) * 200;
            enter(ctx, time, 0.6 + 0.15 * index, () => {
                text(ctx, number(counted(tile.value, time, 0.6 + 0.15 * index)), x, top, { size: 118, width: INNER / 2 - 40 });
                text(ctx, tile.label, x, top + 52, { size: 38, weight: 600, colour: SOFT, width: INNER / 2 - 40 });
            });
        });
    },

    months(ctx, format, card, time, { number }) {
        title(ctx, format, card, time);
        enter(ctx, time, 0.2, () => {
            text(ctx, card.heading, LEFT, format.top + 215, { size: 150 });
            text(ctx, card.note, LEFT, format.top + 285, { size: 48, weight: 600, colour: SOFT });
        });
        const base = format.bottom - 90;
        const highest = base - (format.top + 400);
        const most = Math.max(...card.bars.map((bar) => bar.value));
        const step = INNER / 12;
        card.bars.forEach((bar, index) => {
            const x = LEFT + index * step + 7;
            const width = step - 14;
            const grown = ease((time - 0.45 - 0.06 * index) / 0.7);
            const height = bar.value ? Math.max(8, (highest * bar.value) / most) * grown : 4;
            const busiest = index === card.busiest;
            ctx.fillStyle = busiest ? SKIES.months[2] : bar.value ? 'rgba(255,255,255,0.42)' : 'rgba(255,255,255,0.2)';
            ctx.beginPath();
            ctx.roundRect(x, base - height, width, height, [Math.min(12, height), Math.min(12, height), 0, 0]);
            ctx.fill();
            if (bar.value && grown > 0) {
                ctx.save();
                ctx.globalAlpha *= grown;
                text(ctx, number(bar.value), x + width / 2, base - height - 16, { size: 32, colour: busiest ? '#ffffff' : SOFT, width: step - 4, align: 'center' });
                ctx.restore();
            }
            text(ctx, bar.label, x + width / 2, base + 52, { size: 36, weight: busiest ? 700 : 600, colour: busiest ? '#ffffff' : SOFT, align: 'center' });
        });
    },

    // One star for each object of the night.
    night(ctx, format, card, time, { number }) {
        title(ctx, format, card, time);
        enter(ctx, time, 0.15, () => {
            text(ctx, card.heading, LEFT, format.top + 170, { size: 100 });
        });
        const shown = Math.min(card.value, 200);
        const top = format.top + 260;
        const bottom = format.bottom - 330;
        const columns = Math.max(1, Math.round(Math.sqrt((shown * INNER) / (bottom - top))));
        const rows = Math.ceil(shown / columns);
        const cell = Math.min(INNER / columns, (bottom - top) / rows);
        const next = random(7 + card.value);
        for (let index = 0; index < shown; index++) {
            const row = Math.floor(index / columns);
            const inRow = row === rows - 1 ? shown - row * columns : columns;
            const x = LEFT + ((index % columns) + 0.5 + 0.55 * (next() - 0.5)) * (INNER / inRow);
            const y = top + (row + 0.5 + 0.55 * (next() - 0.5)) * ((bottom - top) / rows);
            const size = Math.min(46, cell * (0.16 + 0.14 * next()));
            const part = ease((time - 0.4 - (1.2 * index) / shown) / 0.4);
            if (part > 0) drawStar(ctx, x, y, size * part, part, SKIES.night[2]);
        }
        enter(ctx, time, 0.5, () => {
            text(ctx, number(counted(card.value, time, 0.5)), LEFT - 6, format.bottom - 90, { size: 230 });
            text(ctx, card.label, LEFT, format.bottom - 20, { size: 52, weight: 600, colour: SKIES.night[2] });
        });
    },

    discoveries(ctx, format, card, time, { number }) {
        title(ctx, format, card, time);
        const label = wrap(ctx, card.label, 56, 600, INNER, 2);
        enter(ctx, time, 0.2, () => {
            text(ctx, number(counted(card.value, time, 0.2)), LEFT - 8, format.top + 330, { size: 290 });
            label.lines.forEach((line, index) => {
                text(ctx, line, LEFT, format.top + 408 + index * 62, { size: label.size, weight: 600, colour: SKIES.discoveries[2] });
            });
        });

        // The names in a running text, as large as fits.
        const top = format.top + 420 + label.lines.length * 62;
        const room = format.bottom - top - (card.more ? 70 : 0);
        let lines;
        let size = 76;
        for (; size > 26; size -= 2) {
            setFont(ctx, size, 700);
            lines = [[]];
            let x = 0;
            for (const name of card.names) {
                const width = ctx.measureText(name).width;
                if (x > 0 && x + width > INNER) {
                    lines.push([]);
                    x = 0;
                }
                lines[lines.length - 1].push({ name, x });
                x += width + size * 0.75;
            }
            if (lines.length * size * 1.4 <= room) break;
        }
        let shown = 0;
        lines.forEach((line, row) => line.forEach(({ name, x }) => {
            enter(ctx, time, 0.6 + 0.08 * shown++, () => {
                text(ctx, name, LEFT + x, top + (row + 0.95) * size * 1.4, { size, width: INNER - x });
            });
        }));
        if (card.more) {
            enter(ctx, time, 0.7 + 0.08 * shown, () => {
                text(ctx, card.more, LEFT, top + lines.length * size * 1.4 + 66, { size: 44, weight: 600, colour: SOFT });
            });
        }
    },

    extremes(ctx, format, card, time) {
        title(ctx, format, card, time);
        const room = (format.bottom - format.top - 110) / card.rows.length;
        card.rows.forEach((row, index) => {
            const y = format.top + 110 + room * (index + 0.5);
            enter(ctx, time, 0.2 + 0.5 * index, () => {
                text(ctx, row.label, LEFT, y - 100, { size: 48, weight: 600, colour: SKIES.extremes[2] });
                text(ctx, row.heading, LEFT, y + 50, { size: 152 });
                text(ctx, row.note, LEFT, y + 124, { size: 48, weight: 600, colour: SOFT });
            });
        });
    },

    catalogs(ctx, format, card, time, { number }) {
        title(ctx, format, card, time);
        const room = Math.min(250, (format.bottom - format.top - 130) / card.rows.length);
        const start = format.top + 130 + (format.bottom - format.top - 130 - room * card.rows.length) / 2;
        card.rows.forEach((row, index) => {
            const y = start + room * index + room / 2;
            const delay = 0.2 + 0.2 * index;
            enter(ctx, time, delay, () => {
                text(ctx, row.name, LEFT, y, { size: 74, width: 420 });
                text(ctx, `+${number(row.gained)}`, LEFT + 450, y, { size: 58, colour: SKIES.catalogs[2], width: 170 });
                text(ctx, `${number(row.seen)} / ${number(row.total)}`, RIGHT, y, { size: 46, weight: 600, colour: SOFT, width: 270, align: 'right' });
                ctx.fillStyle = 'rgba(255,255,255,0.2)';
                ctx.beginPath();
                ctx.roundRect(LEFT, y + 30, INNER, 24, 12);
                ctx.fill();
                // What was seen before the year, and what the year added
                const width = (seen) => Math.min(INNER, (INNER * seen) / row.total);
                const grown = ease((time - delay - 0.2) / 0.9);
                ctx.save();
                ctx.beginPath();
                ctx.roundRect(LEFT, y + 30, INNER, 24, 12);
                ctx.clip();
                ctx.fillStyle = SKIES.catalogs[2];
                ctx.fillRect(LEFT, y + 30, Math.max(6, width(row.seen)) * grown, 24);
                ctx.fillStyle = 'rgba(255,255,255,0.75)';
                ctx.fillRect(LEFT, y + 30, width(row.seen - row.gained) * grown, 24);
                ctx.restore();
            });
        });
    },

    drawings(ctx, format, card, time, { images }) {
        title(ctx, format, card, time);
        let top = format.top + 90;
        enter(ctx, time, 0.15, () => {
            if (card.heading) text(ctx, card.heading, LEFT, top + 100, { size: 110 });
            if (card.note) text(ctx, card.note, LEFT, top + (card.heading ? 164 : 50), { size: 44, weight: 600, colour: SOFT });
        });
        top += (card.heading ? 130 : 0) + (card.note ? (card.heading ? 60 : 80) : 0) + 20;

        const loaded = card.images.filter((image) => images.get(image.url));
        const columns = { 1: 1, 2: 1 }[loaded.length] || (loaded.length > 4 ? 3 : 2);
        const rows = Math.ceil(loaded.length / columns);
        const caption = columns < 3 ? 52 : 0;
        const gap = 22;
        const side = Math.min((INNER - gap * (columns - 1)) / columns, (format.bottom - top - gap * (rows - 1)) / rows - caption);
        loaded.forEach((image, index) => {
            // Two drawings lie one lower than the other, on either side.
            const left = columns > 1 ? LEFT + (INNER - columns * side - (columns - 1) * gap) / 2 : LEFT;
            const x = columns === 1 && index === 1 ? RIGHT - side : left + (index % columns) * (side + gap);
            const y = top + Math.floor(index / columns) * (side + gap + caption);
            enter(ctx, time, 0.35 + 0.12 * index, () => {
                const picture = images.get(image.url);
                const square = Math.min(picture.width, picture.height);
                ctx.save();
                ctx.beginPath();
                ctx.roundRect(x, y, side, side, 14);
                ctx.clip();
                ctx.drawImage(picture, (picture.width - square) / 2, (picture.height - square) / 2, square, square, x, y, side, side);
                ctx.restore();
                if (caption) text(ctx, image.name, x, y + side + 42, { size: 34, weight: 600, colour: SOFT, width: side });
            });
        });
    },

    instruments(ctx, format, card, time, { number }) {
        title(ctx, format, card, time);
        const [first, ...others] = card.rows;
        const name = wrap(ctx, first.name, 136, 700, INNER, 3);
        const height = name.lines.length * name.size * 1.08 + 90 + others.length * 170;
        let y = format.top + 80 + (format.bottom - format.top - 80 - height) / 2 + name.size * 0.8;
        enter(ctx, time, 0.2, () => {
            name.lines.forEach((line, index) => text(ctx, line, LEFT, y + index * name.size * 1.08, { size: name.size }));
            text(ctx, first.note, LEFT, y + (name.lines.length - 1) * name.size * 1.08 + 78, { size: 52, weight: 600, colour: SKIES.instruments[2] });
        });
        y += (name.lines.length - 1) * name.size * 1.08 + 250;
        others.forEach((row, index) => {
            enter(ctx, time, 0.7 + 0.2 * index, () => {
                text(ctx, row.name, LEFT, y + index * 150, { size: 60 });
                text(ctx, row.note, LEFT, y + index * 150 + 52, { size: 38, weight: 600, colour: SOFT });
            });
        });
    },

    closing(ctx, format, card, time) {
        const heading = wrap(ctx, card.title, 170, 700, INNER, 4);
        const middle = (format.top + format.bottom) / 2 - 60;
        const start = middle - ((heading.lines.length - 1) * heading.size * 1.08) / 2;
        enter(ctx, time, 0, () => {
            heading.lines.forEach((line, index) => text(ctx, line, LEFT, start + index * heading.size * 1.08, { size: heading.size }));
        });
        enter(ctx, time, 0.5, () => {
            text(ctx, card.note, LEFT, start + (heading.lines.length - 1) * heading.size * 1.08 + 110, { size: 54, weight: 600, colour: SKIES.closing[2] });
        });
        drawObserver(ctx, format, 850);
    },
};

function drawStar(ctx, x, y, size, alpha, colour) {
    ctx.save();
    ctx.globalAlpha *= alpha;
    const glow = ctx.createRadialGradient(x, y, 0, x, y, size * 1.6);
    glow.addColorStop(0, colour);
    glow.addColorStop(1, 'transparent');
    ctx.globalAlpha *= 0.4;
    ctx.fillStyle = glow;
    ctx.fillRect(x - size * 1.6, y - size * 1.6, size * 3.2, size * 3.2);
    ctx.globalAlpha = alpha;
    ctx.fillStyle = '#ffffff';
    ctx.beginPath();
    for (let point = 0; point < 8; point++) {
        const radius = point % 2 ? size * 0.2 : size;
        ctx.lineTo(x + radius * Math.sin((point * Math.PI) / 4), y - radius * Math.cos((point * Math.PI) / 4));
    }
    ctx.fill();
    ctx.restore();
}

// The texts and numbers of a card, `time` seconds after it came in.
export function drawBody(ctx, format, data, card, images, time = Infinity) {
    const number = (value) => new Intl.NumberFormat(data.locale).format(value);
    ctx.textBaseline = 'alphabetic';
    BODIES[card.kind](ctx, format, card, time, { data, images, number });
}

export function drawCard(canvas, format, data, card, images) {
    canvas.width = WIDTH;
    canvas.height = format.height;
    const ctx = canvas.getContext('2d');
    drawScene(ctx, format, data, card.kind);
    drawBody(ctx, format, data, card, images);
}
