// The XState v5 machine of the scan page: states, transitions and timings. It touches neither the DOM nor the network;
// everything with a side effect is a hook that the Stimulus controller supplies (see scan_controller.js).
import { assign, fromPromise, setup } from 'xstate';
import { ApiFailure, LABEL_DAILY_LIMIT, LABEL_NO_MATCH, LABEL_SERVICE_ERROR } from './api.js';
import { CONFIRMED_RESET, ERROR_DISPLAY, STABILIZE_DELAY } from './config.js';

/** States in which the picture is watched for motion (a moving picture sends CARD_REMOVED). */
export const MOTION_WATCHED_STATES = [
    'stabilizing', 'scanning', 'choosing', 'confirming', 'success', 'confirmed', 'awaitingRemoval', 'undone',
];

/**
 * The candidates of the last match that are not the card that was confirmed: what a correction offers.
 * @param {{candidates: object[], confirmedFindId: string|null}} context
 */
function alternativesOf(context) {
    return context.candidates.filter((candidate) => candidate.tcgCard.findId !== context.confirmedFindId);
}

/**
 * @param {{
 *   setStatus: (messageKey: string) => void,
 *   markScanning: () => void,
 *   resetUI: () => void,
 *   awaitRemoval: () => void,
 *   hasCamera: () => boolean,
 *   showResult: (event: object, actor: object) => void,
 *   showError: (messageKey: string) => void,
 *   showChoices: (candidates: object[], choose: (findId: string) => void, statusKey?: string) => void,
 *   showUndo: (canReselect: boolean) => void,
 *   showUndone: () => void,
 *   scan: (sampleBlob: Blob|null) => Promise<{candidates: object[], autoSave: boolean}>,
 *   confirm: (findId: string) => Promise<{tcgCard: {name: string, findId: string}}>,
 *   undo: (findId: string) => Promise<{tcgCard: {name: string, findId: string, quantity: number}}>,
 * }} hooks
 */
export function createScanMachine(hooks) {
    // UNDO (event field `reselect`: true for "wrong card") is accepted while the confirmed card is still in the frame
    const undoTransition = { guard: 'hasConfirmedCard', target: 'undoing', actions: 'rememberUndoKind' };

    return setup({
        actions: {
            rememberError: assign({
                errorLabel: ({ event }) => event.error instanceof ApiFailure ? event.error.label : LABEL_SERVICE_ERROR,
            }),
            resetUI: () => hooks.resetUI(),
            showResult: ({ event, self }) => hooks.showResult(event, self),
            showConfirmed: () => hooks.setStatus('saved'),
            showError: ({ context }) => hooks.showError(context.errorLabel),
            // Not clear enough to save on its own (the server decides, see MatchPolicy): a single candidate is a
            // question ("Is this your card?"), several are a choice
            showChoices: ({ event, self }) => hooks.showChoices(
                event.output.candidates,
                (findId) => self.send({ type: 'CARD_CHOSEN', findId }),
                event.output.candidates.length === 1 ? 'is_this_your_card' : 'select_card',
            ),
            // The correction: the same candidates as before, without the card that was taken back
            showAlternatives: ({ context, self }) => hooks.showChoices(
                alternativesOf(context),
                (findId) => self.send({ type: 'CARD_CHOSEN', findId }),
                'copy_taken_back_pick',
            ),
            rememberCandidates: assign({ candidates: ({ event }) => event.output.candidates }),
            rememberConfirmed: assign({ confirmedFindId: ({ context }) => context.pendingFindId }),
            forgetConfirmed: assign({ confirmedFindId: null }),
            rememberUndoKind: assign({ reselect: ({ event }) => event.reselect === true }),
            // Only while there is a confirmed card to take back (not after NO MATCH or a finished undo)
            showUndo: ({ context }) => {
                if (context.confirmedFindId !== null) hooks.showUndo(alternativesOf(context).length > 0);
            },
            showUndone: () => hooks.showUndone(),
        },
        guards: {
            // The server says whether the best candidate may be saved without asking (`autoSave`, see MatchPolicy); the
            // machine does not weigh scores. An answer without the field keeps the old rule: one candidate is saved.
            isClearMatch: ({ event }) => {
                const { autoSave, candidates } = event.output;
                return candidates.length > 0 && (autoSave ?? candidates.length === 1) === true;
            },
            hasCandidates: ({ event }) => event.output.candidates.length > 0,
            // Without a camera loop there is nothing that could notice the card leaving (demo: tapping a sample card)
            hasCamera: () => hooks.hasCamera(),
            // A card that was not recognised would be sent again and again while it lies in the frame
            mustWaitForRemoval: ({ context }) => hooks.hasCamera() && context.errorLabel === LABEL_NO_MATCH,
            // Something was confirmed on this card and not taken back yet
            hasConfirmedCard: ({ context }) => context.confirmedFindId !== null,
            wantsReselect: ({ context }) => context.reselect && alternativesOf(context).length > 0,
            isDailyLimit: ({ event }) => event.error instanceof ApiFailure && event.error.label === LABEL_DAILY_LIMIT,
        },
        actors: {
            doScan: fromPromise(({ input }) => hooks.scan(input.sampleBlob)),
            // Resolves with { tcgCard: { name, findId } }
            doConfirm: fromPromise(({ input }) => hooks.confirm(input.findId)),
            // Takes one copy back (the undo of doConfirm)
            doUndo: fromPromise(({ input }) => hooks.undo(input.findId)),
        },
    }).createMachine({
        id: 'scanner',
        context: {
            pendingFindId: null,
            sampleBlob: null,
            errorLabel: null,
            // The candidates of the last match, the card that was confirmed (null: nothing to take back) and whether
            // the undo was a correction ("wrong card": offer the other candidates)
            candidates: [],
            confirmedFindId: null,
            reselect: false,
        },
        initial: 'idle',
        states: {
            idle: {
                entry: [
                    'resetUI',
                    assign({ sampleBlob: null, candidates: [], confirmedFindId: null, reselect: false }),
                ],
                on: {
                    SCAN_TICK: 'stabilizing',
                    SAMPLE_PICKED: {
                        target: 'scanning',
                        actions: assign({ sampleBlob: ({ event }) => event.blob }),
                    },
                },
            },
            stabilizing: {
                entry: () => hooks.setStatus('hold_still'),
                on: { CARD_REMOVED: 'idle' },
                after: { [STABILIZE_DELAY]: 'scanning' },
            },
            scanning: {
                entry: () => {
                    hooks.setStatus('matching');
                    hooks.markScanning();
                },
                invoke: {
                    src: 'doScan',
                    input: ({ context }) => ({ sampleBlob: context.sampleBlob }),
                    onDone: [
                        {
                            guard: 'isClearMatch',
                            target: 'confirming',
                            actions: [
                                'rememberCandidates',
                                assign({ pendingFindId: ({ event }) => event.output.candidates[0].tcgCard.findId }),
                            ],
                        },
                        {
                            guard: 'hasCandidates',
                            target: 'choosing',
                            actions: ['rememberCandidates', 'showChoices'],
                        },
                    ],
                    onError: [
                        { guard: 'isDailyLimit', target: 'limitReached', actions: 'rememberError' },
                        { target: 'failed', actions: 'rememberError' },
                    ],
                },
                on: { CARD_REMOVED: 'idle' },
            },
            // The user decides: tap a candidate to save it, or RETRY ("try again": the card has to leave the frame
            // first, otherwise the same picture would be sent again)
            choosing: {
                on: {
                    CARD_CHOSEN: {
                        target: 'confirming',
                        actions: assign({ pendingFindId: ({ event }) => event.findId }),
                    },
                    RETRY: [
                        { guard: 'hasCamera', target: 'awaitingRemoval' },
                        { target: 'idle' },
                    ],
                    CARD_REMOVED: 'idle',
                },
            },
            confirming: {
                invoke: {
                    src: 'doConfirm',
                    input: ({ context }) => ({ findId: context.pendingFindId }),
                    onDone: { target: 'success', actions: ['rememberConfirmed', 'showResult'] },
                    onError: { target: 'failed', actions: 'rememberError' },
                },
                on: { CARD_REMOVED: 'idle' },
            },
            failed: {
                entry: 'showError',
                after: {
                    [ERROR_DISPLAY]: [
                        { guard: 'mustWaitForRemoval', target: 'awaitingRemoval' },
                        { target: 'idle' },
                    ],
                },
                on: { CARD_REMOVED: 'idle' },
            },
            // Final state: no further scans (and no further paid calls) until the page is reloaded
            limitReached: { entry: 'showError' },
            success: {
                entry: 'showUndo',
                on: { CONFIRMED: 'confirmed', CARD_REMOVED: 'idle', UNDO: undoTransition },
            },
            confirmed: {
                entry: 'showConfirmed',
                after: {
                    [CONFIRMED_RESET]: [
                        { guard: 'hasCamera', target: 'awaitingRemoval' },
                        { target: 'idle' },
                    ],
                },
                on: { CARD_REMOVED: 'idle', UNDO: undoTransition },
            },
            // The card that was just handled is still in the frame: no new scan (a paid call, and another copy in the
            // collection) until it has left. CARD_GONE comes from the presence check of the controller; the camera
            // is not re-calibrated here, so the old background is still the reference.
            awaitingRemoval: {
                entry: [() => hooks.awaitRemoval(), 'showUndo'],
                on: {
                    UNDO: undoTransition,
                    CARD_GONE: 'idle',
                    CARD_REMOVED: 'idle',
                    SAMPLE_PICKED: {
                        target: 'scanning',
                        actions: assign({ sampleBlob: ({ event }) => event.blob }),
                    },
                },
            },
            // One copy is being taken back (POST /api/collection/decrease). A correction goes to the choice among the
            // other candidates of the same match, a plain undo ends here. No new match request is made either way.
            undoing: {
                entry: () => hooks.setStatus('taking_back'),
                invoke: {
                    src: 'doUndo',
                    input: ({ context }) => ({ findId: context.confirmedFindId }),
                    onDone: [
                        { guard: 'wantsReselect', target: 'choosing', actions: ['showAlternatives', 'forgetConfirmed'] },
                        { target: 'undone', actions: 'forgetConfirmed' },
                    ],
                    onError: { target: 'failed', actions: 'rememberError' },
                },
            },
            undone: {
                entry: 'showUndone',
                after: {
                    [ERROR_DISPLAY]: [
                        { guard: 'hasCamera', target: 'awaitingRemoval' },
                        { target: 'idle' },
                    ],
                },
                on: { CARD_REMOVED: 'idle' },
            },
        },
    });
}
