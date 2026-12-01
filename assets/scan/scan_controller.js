// Stimulus controller of the scan page (templates/home/match.html.twig): camera, card detection, the match API and the
// rendering of the result. The state machine is in machine.js. Everything the template used to inject as inline script
// arrives as Stimulus values (data-scan-*-value attributes on <body>), the texts in the language of the page included
// (the "messages" value, see t()).
import { Controller } from '@hotwired/stimulus';
import { createActor } from 'xstate';
import { ApiFailure, LABEL_NO_MATCH, callApi } from './api.js';
import { CONFIRM_TIME, MOTION_CHECK_INTERVAL, SCAN_INTERVAL } from './config.js';
import { CardDetector } from './detector.js';
import { FrameSource } from './frames.js';
import { MOTION_WATCHED_STATES, createScanMachine } from './machine.js';
import { PinchZoom } from './zoom.js';

// On-screen log; set to true to debug on a phone
const DEBUG_LOG_ACTIVE = false;
const MAX_LOG_LINES = 20;

export default class extends Controller {
    static targets = [
        'video', 'frame', 'status', 'zoom', 'uiLayer', 'choices', 'result', 'name', 'info', 'progress',
        'debugLog', 'demoHint', 'sample', 'undoBar', 'wrongButton', 'retryButton',
    ];

    static values = {
        loginUrl: String,
        matchUrl: String,
        confirmUrl: String,
        undoUrl: String,
        // Stateless CSRF token for the API calls (checked by ApiMatchController) and the header that carries it
        csrfToken: String,
        csrfHeader: String,
        // Demo environment: the sample cards stand in for a camera
        demo: Boolean,
        // The texts of the page by key (status labels, messages), translated on the server; {name} marks a parameter
        messages: Object,
    };

    connect() {
        this.isScanning = false;
        this.noCameraKey = null; // message key, set when getUserMedia failed for good
        this.stream = null;
        this.intervals = [];

        this.frames = new FrameSource(this.videoTarget, this.frameTarget);
        this.detector = new CardDetector(this.frames, (key) => this.setStatus(key));
        this.zoom = new PinchZoom(this.videoTarget, this.zoomTarget);
        this.zoom.attach();

        this.actor = createActor(createScanMachine(this.hooks())).start();
        // Expose the actor for browser-based E2E tests (activated via ?_test=1 URL param)
        if (new URLSearchParams(window.location.search).has('_test')) {
            window.tcgActor = this.actor;
        }

        this.init();
    }

    disconnect() {
        this.intervals.forEach((id) => clearInterval(id));
        this.detector.stop();
        this.zoom.detach();
        this.actor.stop();
        this.stream?.getTracks().forEach((track) => track.stop());
    }

    // --- STATE MACHINE HOOKS ---

    hooks() {
        return {
            setStatus: (key) => this.setStatus(key),
            markScanning: () => { this.isScanning = true; },
            resetUI: () => this.resetUI(),
            awaitRemoval: () => this.awaitRemoval(),
            hasCamera: () => this.stream !== null,
            showResult: (event, actor) => this.showResult(event, actor),
            showError: (key) => {
                this.setStatus(key);
                this.statusTarget.classList.add('error');
            },
            showChoices: (candidates, choose, statusKey) => this.showChoices(candidates, choose, statusKey),
            showUndo: (canReselect) => this.showUndo(canReselect),
            showUndone: () => this.showUndone(),
            scan: (sampleBlob) => this.scan(sampleBlob),
            confirm: (findId) => this.api(this.confirmUrlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ findId }),
            }),
            undo: (findId) => this.api(this.undoUrlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ findId }),
            }),
        };
    }

    // The text for a message key, with {name} parameters replaced; an unknown key shows the key itself
    t(key, params = {}) {
        const text = this.messagesValue[key] ?? key;
        return text.replace(/\{(\w+)\}/g, (match, name) => (name in params ? String(params[name]) : match));
    }

    setStatus(key) {
        this.statusTarget.innerText = this.t(key);
    }

    clearPanel() {
        this.uiLayerTarget.classList.remove('visible');
        this.progressTarget.style.width = '0%';
        this.choicesTarget.innerHTML = '';
        this.choicesTarget.classList.remove('visible');
        this.retryButtonTarget.hidden = true;
        this.resultTarget.style.display = '';
        this.statusTarget.classList.remove('error');
        this.undoBarTarget.hidden = true;
    }

    // Undo and "Wrong card" under the status line: a confirmed card can be taken back as long as it is in the frame.
    // "Wrong card" is only offered when the match had other candidates.
    showUndo(canReselect) {
        this.wrongButtonTarget.hidden = !canReselect;
        this.undoBarTarget.hidden = false;
    }

    // The copy is out of the collection again: say so, with the panel out of the way
    showUndone() {
        this.clearPanel();
        this.isScanning = false;
        this.setStatus('copy_taken_back');
    }

    undo() {
        this.actor.send({ type: 'UNDO', reselect: false });
    }

    wrongCard() {
        this.actor.send({ type: 'UNDO', reselect: true });
    }

    // "Try again" under the candidates: none of them is the card
    retry() {
        this.actor.send({ type: 'RETRY' });
    }

    // The handled card is still in front of the camera: hide the result, keep the background model, wait.
    awaitRemoval() {
        this.clearPanel();
        this.isScanning = false;
        this.setStatus('remove_card');
    }

    resetUI() {
        this.clearPanel();
        this.isScanning = false;
        this.detector.forgetLastFrame();
        if (this.noCameraKey) this.setStatus(this.noCameraKey);
        this.detector.startLearning();
    }

    showResult(event, actor) {
        const tcgCard = event.output.tcgCard;
        this.log(JSON.stringify(event));
        this.log(JSON.stringify(tcgCard));
        this.resultTarget.style.display = '';
        this.choicesTarget.classList.remove('visible');
        this.uiLayerTarget.classList.add('visible');
        this.nameTarget.innerText = tcgCard.name;
        this.infoTarget.innerText = this.t('result_info', { findId: tcgCard.findId });
        this.setStatus('card_found');
        if ('vibrate' in navigator) {
            navigator.vibrate(500); // Vibrate when a match is found
        }
        let start = null;
        const animate = (ts) => {
            if (!start) start = ts;
            const progress = Math.min(((ts - start) / CONFIRM_TIME) * 100, 100);
            this.progressTarget.style.width = progress + '%';
            if (progress < 100 && actor.getSnapshot().matches('success')) {
                requestAnimationFrame(animate);
            } else if (progress >= 100) {
                actor.send({ type: 'CONFIRMED' });
            }
        };
        requestAnimationFrame(animate);
    }

    // The candidates as buttons (a tap saves that card), with "Try again" below. One candidate is the question
    // "Is this your card?"; the status line says which, the machine passes its key.
    showChoices(candidates, choose, statusKey = 'select_card') {
        const list = this.choicesTarget;
        list.innerHTML = '';
        candidates.forEach((c) => {
            const btn = document.createElement('button');
            btn.className = 'choice-btn';
            btn.dataset.findId = c.tcgCard.findId;
            const nameEl = document.createElement('span');
            nameEl.className = 'choice-name';
            nameEl.textContent = c.tcgCard.name;
            const scoreEl = document.createElement('span');
            scoreEl.className = 'choice-score';
            scoreEl.textContent = `${Math.round(c.score * 100)}%`;
            btn.append(nameEl, scoreEl);
            btn.addEventListener('click', () => choose(c.tcgCard.findId));
            list.appendChild(btn);
        });
        list.classList.add('visible');
        this.retryButtonTarget.hidden = false;
        this.resultTarget.style.display = 'none';
        this.uiLayerTarget.classList.add('visible');
        this.undoBarTarget.hidden = true;
        this.setStatus(statusKey);
    }

    // --- API ---

    api(url, options) {
        return callApi(url, options, {
            csrfHeader: this.csrfHeaderValue,
            csrfToken: this.csrfTokenValue,
            loginUrl: this.loginUrlValue,
        });
    }

    async scan(sampleBlob) {
        // A picked demo sample is sent exactly like a captured frame; the camera path is unchanged.
        const blob = sampleBlob ?? await this.frames.captureFrame();
        const formData = new FormData();
        formData.append('image', blob, sampleBlob ? 'sample.png' : 'image.jpg');
        const data = await this.api(this.matchUrlValue, { method: 'POST', body: formData });
        this.log(JSON.stringify(data));
        if (!data.candidates || data.candidates.length === 0) {
            // Demo mode only: the API says that just the sample cards are recognised
            if (this.hasDemoHintTarget && typeof data.notice === 'string') this.demoHintTarget.textContent = data.notice;
            throw new ApiFailure(LABEL_NO_MATCH);
        }
        return data;
    }

    // --- DEMO MODE: strip of sample cards (rendered by Twig in the demo environment only) ---

    async pickSample({ params: { url } }) {
        // Tapping a sample is an explicit action; it is also allowed while the machine waits for a card to leave
        const state = this.actor.getSnapshot();
        if (!state.matches('idle') && !state.matches('awaitingRemoval')) return;
        this.demoHintTarget.textContent = '';
        try {
            const res = await fetch(url);
            if (!res.ok) throw new Error('Sample image not available');
            this.actor.send({ type: 'SAMPLE_PICKED', blob: await res.blob() });
        } catch (err) {
            this.demoHintTarget.textContent = this.t('sample_load_failed');
            console.error(err);
        }
    }

    // --- CAMERA ---

    async startCamera(stream) {
        const video = this.videoTarget;
        this.stream = stream;
        video.srcObject = stream;
        await new Promise((resolve) => { video.onloadedmetadata = resolve; });
        video.play();

        const videoTrack = stream.getVideoTracks()[0];
        const capabilities = videoTrack.getCapabilities?.() ?? {};

        if (capabilities.focusMode?.includes('continuous')) {
            await videoTrack.applyConstraints({ advanced: [{ focusMode: 'continuous' }] });
        }

        if (capabilities.zoom) {
            this.zoom.useHardwareZoom(videoTrack, capabilities.zoom);
        }

        this.detector.startLearning();

        this.intervals.push(setInterval(() => {
            const state = this.actor.getSnapshot();
            if (!this.isScanning && !this.detector.isLearning && state.matches('idle')) {
                if (this.detector.isCardPresent()) this.actor.send({ type: 'SCAN_TICK' });
            } else if (state.matches('awaitingRemoval') && !this.detector.isCardPresent()) {
                this.actor.send({ type: 'CARD_GONE' });
            }
        }, SCAN_INTERVAL));

        this.intervals.push(setInterval(() => this.checkMotion(), MOTION_CHECK_INTERVAL));
    }

    checkMotion() {
        if (this.videoTarget.videoWidth === 0) return;
        const state = this.actor.getSnapshot();
        const watched = MOTION_WATCHED_STATES.some((name) => state.matches(name));
        if (this.detector.motionDetected(watched)) {
            this.actor.send({ type: 'CARD_REMOVED' });
        }
    }

    async init() {
        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: { exact: 'environment' }, width: { ideal: 9999 }, height: { ideal: 9999 } },
                audio: false,
            });
            await this.startCamera(stream);
        } catch {
            try {
                const stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: 'environment', width: { ideal: 9999 }, height: { ideal: 9999 } },
                    audio: false,
                });
                await this.startCamera(stream);
            } catch (err) {
                this.noCameraKey = this.demoValue ? 'no_camera_demo' : 'camera_error';
                this.setStatus(this.noCameraKey);
                console.error(err);
            }
        }
    }

    // --- ON-SCREEN LOGGER ---

    log(msg, level = 'default') {
        if (!DEBUG_LOG_ACTIVE) {
            return;
        }
        const debugLog = this.debugLogTarget;
        const line = document.createElement('div');
        line.className = `debug-line ${level}`;
        line.innerText = `${new Date().toLocaleTimeString('en-GB')} ${msg}`;
        debugLog.appendChild(line);
        // Drop the oldest line when there are too many
        if (debugLog.children.length > MAX_LOG_LINES) {
            debugLog.removeChild(debugLog.firstChild);
        }
        debugLog.scrollTop = debugLog.scrollHeight;
        // Also log to the native console for desktop debugging
        if (level === 'error') console.error(msg);
        else if (level === 'warn') console.warn(msg);
        else console.info(msg);
    }
}
