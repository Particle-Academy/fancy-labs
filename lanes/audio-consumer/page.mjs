import { AudioInput } from '/dist/index.js';
import { analyseBuffer, SIGNAL, SIGNAL_COUNT } from '/dist/analysis.js';
import { Modulator } from '/dist/modulate.js';

// Every sample is generated here; this host never asks for a microphone.
const rate = 48000;
const samples = seconds => new Float32Array(Math.round(rate * seconds));
const tone = (hz, seconds, sampleRate = rate) => Float32Array.from({ length: Math.round(seconds * sampleRate) }, (_, i) => 0.5 * Math.sin(2 * Math.PI * hz * i / sampleRate));
const final = (analysis, index) => analysis.frames[(analysis.frameCount - 1) * SIGNAL_COUNT + index];
const analyse = (data, options, sampleRate = rate) => analyseBuffer({ channels: [data], sampleRate }, options);
const errors = [];
document.addEventListener('securitypolicyviolation', event => errors.push('CSP: ' + event.violatedDirective));
const contexts = new Set();
const streams = new Set();
let active, late;

function trackRows(stream) {
    return stream.getTracks().map(track => ({ id: track.id, kind: track.kind, state: track.readyState }));
}

async function generatedStream() {
    const context = new AudioContext({ sampleRate: rate });
    contexts.add(context);
    await context.resume();
    const oscillator = context.createOscillator();
    oscillator.frequency.value = 1000;
    const gain = context.createGain();
    gain.gain.value = 0.5;
    const destination = context.createMediaStreamDestination();
    oscillator.connect(gain).connect(destination);
    oscillator.start();
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 8;
    canvas.getContext('2d').fillRect(0, 0, 8, 8);
    const video = canvas.captureStream(1);
    const stream = new MediaStream([...destination.stream.getAudioTracks(), ...video.getVideoTracks()]);
    streams.add(stream);
    return stream;
}

async function startActive() {
    const stream = await generatedStream();
    // Only the capture API boundary is replaced. The tracks, audio samples,
    // AudioInput and AudioWorklet all belong to the actual browser.
    Object.defineProperty(navigator.mediaDevices, 'getDisplayMedia', { configurable: true, value: async () => stream });
    const input = new AudioInput({ workletUrl: '/dist/worklet.js', analysis: { bands: 8, autoGain: false } });
    active = { input, stream, before: trackRows(stream), frames: 0, last: null, bandsBefore: input.bandFrequencies };
    input.on('frame', values => { active.frames++; active.last = Array.from(values); });
    active.first = await input.start({ kind: 'tab' });
    return active.first;
}

function readActive() {
    return { status: active.input.state.status, mode: active.input.state.mode, frames: active.frames,
        centroid: active.last?.[SIGNAL.SPECTRUM_CENTROID], rms: active.last?.[SIGNAL.LEVEL_RMS],
        frequencies: active.input.bandFrequencies, levels: active.last?.slice(SIGNAL.BAND, SIGNAL.BAND + 8), bands_before: active.bandsBefore, module: '/dist/worklet.js' };
}

function stopActive() {
    active.input.stop();
    return { case: 'active', before: active.before, after: trackRows(active.stream), capturing_after: active.input.state.capturing,
        bands_after: active.input.bandFrequencies };
}

async function startLate() {
    const stream = await generatedStream();
    let deliver;
    let observed;
    const pending = new Promise(resolve => { deliver = resolve; });
    const requested = new Promise(resolve => { observed = resolve; });
    Object.defineProperty(navigator.mediaDevices, 'getDisplayMedia', { configurable: true, value: () => { observed(); return pending; } });
    const input = new AudioInput({ workletUrl: '/dist/worklet.js' });
    late = { input, stream, before: trackRows(stream), deliver };
    late.started = input.start({ kind: 'tab' });
    await requested;
    input.stop();
    deliver(stream);
    await late.started;
}

function readLate() {
    return { case: 'late', before: late.before, after: trackRows(late.stream), capturing_after: late.input.state.capturing };
}

function offline() {
    const tempo = [];
    for (const bpm of [60, 90, 120, 128, 140, 174]) {
        const data = samples(20);
        for (let time = 0.21; time < 20; time += 60 / bpm) {
            const start = Math.round(time * rate);
            for (let i = 0; i < rate * 0.03 && start + i < data.length; i++) {
                const t = i / rate;
                data[start + i] += 0.8 * Math.sin(2 * Math.PI * 1500 * t) * Math.exp(-t / 0.004);
            }
        }
        const result = analyse(data);
        tempo.push({ truth: bpm, measured: final(result, SIGNAL.TEMPO_BPM), confidence: final(result, SIGNAL.TEMPO_CONFIDENCE), frames: result.frameCount, options: [] });
    }
    const bands = [];
    for (const count of [3, 8, 16, 32]) {
        for (const sampleRate of [16000, 48000]) {
            const top = Math.min(16000, sampleRate / 2);
            const edges = count === 3 ? [40, 250, 4000, top] : Array.from({ length: count + 1 }, (_, i) => 40 * (top / 40) ** (i / count));
            const index = Math.floor(count / 2);
            const hz = Math.sqrt(edges[index] * edges[index + 1]);
            const result = analyse(tone(hz, 1.5, sampleRate), { bands: count, autoGain: false }, sampleRate);
            const levels = Array.from({ length: count }, (_, i) => final(result, SIGNAL.BAND + i));
            bands.push({ count, sample_rate: sampleRate, tone: hz, frequencies: result.bandFrequencies,
                dominant: levels.indexOf(Math.max(...levels)), levels, centroid: final(result, SIGNAL.SPECTRUM_CENTROID), brightness: final(result, SIGNAL.SPECTRUM_BRIGHTNESS) });
        }
    }
    const truth = [0.5, 1.4, 2.5, 3.3, 4.4, 5.5, 6.3, 7.3];
    const groups = [];
    for (const kind of ['kick', 'hat']) {
        const data = samples(8);
        let seed = 7;
        const random = () => { seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0; return seed / 4294967296; };
        for (const at of truth) {
            const start = Math.round(at * rate);
            let previous = 0;
            for (let i = 0; i < rate * (kind === 'kick' ? 0.25 : 0.06); i++) {
                const t = i / rate;
                if (kind === 'kick') data[start + i] += 0.7 * Math.sin(2 * Math.PI * (50 * t + 4 * (1 - Math.exp(-t / 0.03)))) * Math.exp(-t / 0.08);
                else {
                    const value = 2 * random() - 1;
                    data[start + i] += 0.6 * (value - previous) * Math.exp(-t / 0.015);
                    previous = value;
                }
            }
        }
        const result = analyse(data);
        const row = { kind, truth, low: [], mid: [], high: [] };
        for (let f = 0; f < result.frameCount; f++) {
            for (const [key, index] of [['low', SIGNAL.ONSET_LOW], ['mid', SIGNAL.ONSET_MID], ['high', SIGNAL.ONSET_HIGH]]) {
                if (result.frames[f * SIGNAL_COUNT + index] === 1) row[key].push(result.frames[f * SIGNAL_COUNT + SIGNAL.TIME]);
            }
        }
        groups.push(row);
    }
    const good = { version: 1, nodes: [{ id: 'one', type: 'constant', value: 0.5 }], outputs: [{ name: 'level', from: 'one' }] };
    const controls = [
        ['cycle', { version: 1, nodes: [{ id: 'one', type: 'amount', input: 'one', amount: 1 }], outputs: [{ name: 'level', from: 'one' }] }, {}],
        ['nodes', { ...good, nodes: [...good.nodes, { id: 'two', type: 'constant', value: 1 }] }, { maxNodes: 1 }],
        ['outputs', { ...good, outputs: [...good.outputs, { name: 'other', from: 'one' }] }, { maxOutputs: 1 }],
        ['inputs', { ...good, nodes: [...good.nodes, { id: 'all', type: 'combine', op: 'add', inputs: ['one', 'one', 'one'] }] }, { maxInputs: 2 }],
        ['lfo', { version: 1, nodes: [{ id: 'one', type: 'lfo', shape: 'sine', hz: 3 }], outputs: [{ name: 'level', from: 'one', flashing: true }] }, { maxLfoHz: 2 }],
        ['unknown', { ...good, unexpected: true }, {}],
    ];
    const graphs = controls.map(([label, bad, options]) => {
        let threw = false;
        try { new Modulator(bad, options); } catch { threw = true; }
        const modulator = new Modulator(good, options);
        const before = modulator.graph;
        const replacement = modulator.replace(bad);
        return { case: label, constructor_threw: threw, before, replacement, after: modulator.graph };
    });
    const graph = { version: 1, nodes: [{ id: 'fast', type: 'lfo', shape: 'square', hz: 20 }], outputs: [{ name: 'brightness', from: 'fast', flashing: false }] };
    const modulator = new Modulator(graph, { flashingOutputs: ['brightness'] });
    const series = [];
    const zero = new Float32Array(SIGNAL_COUNT);
    for (let i = 0; i <= 1000; i++) {
        const time = i / 200;
        if (i === 400) {
            const result = modulator.replace({ ...graph, nodes: [{ ...graph.nodes[0], phase: 0.25 }] });
            if (!result.ok) throw new Error('The valid replacement did not run.');
        }
        modulator.evaluate(zero, time);
        series.push([time, modulator.read('brightness')]);
    }
    return { tempo, bands, groups, graphs, flash: { forced: ['brightness'], graph_flashing: false, series } };
}

async function cleanup() {
    active?.input.stop(); late?.input.stop();
    for (const stream of streams) for (const track of stream.getTracks()) track.stop();
    for (const context of contexts) if (context.state !== 'closed') await context.close();
}

window.audioConsumer = { offline, readActive, stopActive, readLate, cleanup, errors };
document.getElementById('active').onclick = () => { window.pending = startActive(); };
document.getElementById('late').onclick = () => { window.pending = startLate(); };
window.ready = true;
