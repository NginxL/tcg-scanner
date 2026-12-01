// Calls to the match API. Every failure ends in an ApiFailure whose label (a message key, see the "messages" value of the
// scan controller) the scanner shows briefly before it goes idle.

export class ApiFailure extends Error {
    constructor(label) {
        super(label);
        this.label = label;
    }
}

export const LABEL_SERVICE_ERROR = 'service_error';
export const LABEL_TOO_MANY = 'too_many';
export const LABEL_DAILY_LIMIT = 'daily_limit';
export const LABEL_NO_MATCH = 'no_match';
export const LABEL_SESSION = 'session_expired';

/**
 * @param {string} url
 * @param {RequestInit} options
 * @param {{csrfHeader: string, csrfToken: string, loginUrl: string}} security the stateless CSRF token that
 *        ApiMatchController checks and the page to go to when the session has expired
 */
export async function callApi(url, options, { csrfHeader, csrfToken, loginUrl }) {
    let res;
    try {
        res = await fetch(url, {
            ...options,
            headers: { ...options.headers, [csrfHeader]: csrfToken },
        });
    } catch {
        throw new ApiFailure(LABEL_SERVICE_ERROR); // network failure
    }
    // An expired session answers 401 or redirects to the login page
    if (res.status === 401 || res.redirected) {
        window.location.assign(loginUrl);
        throw new ApiFailure(LABEL_SESSION);
    }
    if (res.status === 429) throw new ApiFailure(LABEL_TOO_MANY);
    // The instance's daily recognition budget is used up (503 with Retry-After)
    if (res.status === 503 && res.headers.has('Retry-After')) throw new ApiFailure(LABEL_DAILY_LIMIT);
    if (!res.ok) throw new ApiFailure(LABEL_SERVICE_ERROR);
    try {
        return await res.json();
    } catch {
        throw new ApiFailure(LABEL_SERVICE_ERROR);
    }
}
