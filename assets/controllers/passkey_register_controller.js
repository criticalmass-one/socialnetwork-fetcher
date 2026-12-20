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
        if (isPasskeySupported()) {
            this.prepare();
        }
    }

    // Safari oeffnet den Dialog nur direkt nach dem Klick, deshalb die
    // Optionen vorab holen (siehe passkey_login_controller.js).
    async prepare() {
        this.prepared = null;
        try {
            this.prepared = await postJson(this.optionsUrlValue, {});
        } catch {
            this.prepared = null;
        }
    }

    async add() {
        const options = this.prepared;
        this.prepared = null;
        this.errorTarget.hidden = true;
        this.buttonTarget.disabled = true;

        try {
            const credential = options
                ? await createPasskey(options)
                : await createPasskey(await postJson(this.optionsUrlValue, {}));
            await postJson(this.resultUrlValue, credential);
            window.location.reload();
        } catch (error) {
            const message = describePasskeyError(error);
            this.errorTarget.textContent = message || '';
            this.errorTarget.hidden = !message;
            this.buttonTarget.disabled = false;
            this.prepare();
        }
    }
}
