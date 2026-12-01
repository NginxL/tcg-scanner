// Tunable constants of the scan page. Times are in milliseconds. See docs/scanner.md ("Tunable constants").
export const CONFIRM_TIME = 2500;
export const SCAN_INTERVAL = 1800;
export const STABILIZE_DELAY = 1200;
export const CONFIRMED_RESET = 3000;
export const ERROR_DISPLAY = 2500;
export const MOTION_THRESHOLD = 0.12;
export const CARD_PRESENT_THRESHOLD = 0.18;
// Declared but not used: the 0.85 threshold is applied on the server.
export const MIN_SCORE = 0.85;
export const BG_LEARN_DURATION = 3000;
export const BG_LEARN_ALPHA = 0.1;

// Interval of the motion check while a card is being processed.
export const MOTION_CHECK_INTERVAL = 300;
