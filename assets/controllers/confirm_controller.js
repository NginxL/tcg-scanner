import { Controller } from '@hotwired/stimulus';

// Asks before a form is submitted: data-controller="confirm" data-confirm-message-value="..."
// data-action="submit->confirm#ask". Without JavaScript the form is simply submitted.
export default class extends Controller {
    static values = { message: String };

    ask(event) {
        if (!window.confirm(this.messageValue)) {
            event.preventDefault();
        }
    }
}
