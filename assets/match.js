// Entry for the /match page: bundles xstate so the inline page script does not
// need to fetch it from a third-party CDN at runtime.
import { setup, createActor, fromPromise, assign } from 'xstate';

window.XState = { setup, createActor, fromPromise, assign };
