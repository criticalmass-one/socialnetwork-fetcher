import { Controller } from '@hotwired/stimulus';
import { createPasskey, describePasskeyError, isPasskeySupported, postJson } from '../helpers/webauthn.js';

// Passkey-Seite in den Einstellungen: legt auf dem Gerät einen Passkey an und
// hinterlegt ihn auf dem Server.
export default class extends Controller {
    static targets = ['button', 'error', 'unsupported'];
    static values = { optionsUrl: String, resultUrl: String };

    connect() {
        this.buttonTarget.hidden = !isPasskeySupported();
        this.unsupportedTarget.hidden = isPasskeySupported();
    }

    async add() {
        this.errorTarget.hidden = true;
        this.buttonTarget.disabled = true;

        try {
            const options = await postJson(this.optionsUrlValue, {});
            await postJson(this.resultUrlValue, await createPasskey(options));
            window.location.reload();
        } catch (error) {
            const message = describePasskeyError(error);
            this.errorTarget.textContent = message || '';
            this.errorTarget.hidden = !message;
            this.buttonTarget.disabled = false;
        }
    }
}
