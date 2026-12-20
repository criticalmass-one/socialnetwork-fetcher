import { Controller } from '@hotwired/stimulus';
import { describePasskeyError, getPasskey, isPasskeySupported, postJson } from '../helpers/webauthn.js';

// "Mit Passkey anmelden" auf der Login-Seite. Der Block ist im Markup
// versteckt und erscheint nur, wenn der Browser Passkeys beherrscht.
export default class extends Controller {
    static targets = ['button', 'error'];
    static values = { optionsUrl: String, resultUrl: String };

    connect() {
        this.element.hidden = !isPasskeySupported();
    }

    async login() {
        this.errorTarget.hidden = true;
        this.buttonTarget.disabled = true;

        try {
            const options = await postJson(this.optionsUrlValue, {});
            const credential = await getPasskey(options);
            // Die Checkbox "Angemeldet bleiben" gilt auch für den Passkey.
            const remember = document.getElementById('remember_me')?.checked ? '?_remember_me=1' : '';
            const result = await postJson(this.resultUrlValue + remember, credential);
            window.location.assign(result.redirect);
        } catch (error) {
            const message = describePasskeyError(error);
            this.errorTarget.textContent = message || '';
            this.errorTarget.hidden = !message;
            this.buttonTarget.disabled = false;
        }
    }
}
