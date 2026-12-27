// Makes the reel of the year in review: the cards one after the other as an MP4 (H.264, which
// Facebook, Instagram and X take), encoded by the browser with WebCodecs, so nothing is uploaded and
// the server does no work. There is no sound: the apps offer music of their own.
import { BufferTarget, CanvasSource, Mp4OutputFormat, Output, canEncodeVideo } from 'mediabunny';
import { FORMATS, WIDTH, drawBody, drawScene } from './draw.js';

const FRAME_RATE = 30;
const BITRATE = 8_000_000;
const FADE = 0.4;
const SECONDS = { cover: 2.8, drawings: 4, discoveries: 4, closing: 3 };
const DEFAULT_SECONDS = 3.4;
// Radians a second: the sky turns while the cards change.
const TURN = 0.035;

const format = FORMATS.story;

export function canMakeReel() {
    return typeof VideoEncoder === 'undefined'
        ? Promise.resolve(false)
        : canEncodeVideo('avc', { width: WIDTH, height: format.height, bitrate: BITRATE }).catch(() => false);
}

export function drawReelFrame(ctx, data, images, moment) {
    let start = 0;
    let index = 0;
    const seconds = (card) => SECONDS[card.kind] || DEFAULT_SECONDS;
    while (index < data.cards.length - 1 && moment >= start + seconds(data.cards[index])) {
        start += seconds(data.cards[index]);
        index++;
    }
    const card = data.cards[index];
    const next = data.cards[index + 1];
    const time = moment - start;
    // The apps show the first frame as the picture of the video: the title is there from the start.
    const lead = index === 0 ? 0.55 : 0;
    const leaving = next ? Math.max(0, (time - seconds(card) + FADE) / FADE) : 0;

    drawScene(ctx, format, data, card.kind, { next: next?.kind || card.kind, part: leaving, turn: moment * TURN });
    ctx.save();
    ctx.globalAlpha = 1 - leaving;
    drawBody(ctx, format, data, card, images, time + lead);
    ctx.restore();
}

export function reelSeconds(data) {
    return data.cards.reduce((total, card) => total + (SECONDS[card.kind] || DEFAULT_SECONDS), 0);
}

export async function makeReel(data, images, onProgress) {
    const canvas = document.createElement('canvas');
    canvas.width = WIDTH;
    canvas.height = format.height;
    const ctx = canvas.getContext('2d', { alpha: false });

    const output = new Output({ format: new Mp4OutputFormat({ fastStart: 'in-memory' }), target: new BufferTarget() });
    const source = new CanvasSource(canvas, { codec: 'avc', bitrate: BITRATE });
    output.addVideoTrack(source, { frameRate: FRAME_RATE });
    await output.start();

    try {
        const frames = Math.round(reelSeconds(data) * FRAME_RATE);
        for (let frame = 0; frame < frames; frame++) {
            drawReelFrame(ctx, data, images, frame / FRAME_RATE);
            await source.add(frame / FRAME_RATE, 1 / FRAME_RATE);
            if (frame % 10 === 0) {
                onProgress(frame / frames);
                // Lets the page draw the progress.
                await new Promise((resolve) => { setTimeout(resolve); });
            }
        }
        await output.finalize();
    } catch (error) {
        await output.cancel().catch(() => {});
        throw error;
    }
    onProgress(1);

    return new Blob([output.target.buffer], { type: 'video/mp4' });
}
