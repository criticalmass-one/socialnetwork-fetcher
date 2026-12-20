import { Controller } from '@hotwired/stimulus';
import { describePasskeyError, getPasskey, isAutofillAvailable, isPasskeySupported, postJson } from '../helpers/webauthn.js';

// "Mit Passkey anmelden" auf der Login-Seite. Der Block ist im Markup
// versteckt und erscheint nur, wenn der Browser Passkeys beherrscht.
//
// Safari oeffnet den Passkey-Dialog nur, wenn er unmittelbar auf den Klick
// folgt. Die Optionen werden deshalb schon beim Laden geholt; der Server hebt
// jede Optionsmenge bis zur Nutzung auf. Danach startet die Anfrage fuer das
// Autofill des Benutzernamens (autocomplete "username webauthn"), nacheinander,
// weil ohne Sitzung parallele Anfragen je eine eigene anlegen wuerden.
export default class extends Controller {
    static targets = ['button', 'error'];
    static values = { optionsUrl: String, resultUrl: String };

    connect() {
        this.element.hidden = !isPasskeySupported();
        if (this.element.hidden) {
            return;
        }
        this.prepare().then(() => this.startAutofill());
    }

    disconnect() {
        this.autofill?.abort();
    }

    async prepare() {
        this.prepared = null;
        try {
            this.prepared = await postJson(this.optionsUrlValue, {});
        } catch {
            this.prepared = null;
        }
    }

    async startAutofill() {
        if (this.buttonTarget.disabled || !(await isAutofillAvailable())) {
            return;
        }
        const controller = new AbortController();
        this.autofill = controller;

        try {
            const options = await postJson(this.optionsUrlValue, {});
            if (controller.signal.aborted) {
                return;
            }
            await this.finish(await getPasskey(options, { mediation: 'conditional', signal: controller.signal }));
        } catch (error) {
            if (!controller.signal.aborted) {
                this.showError(error);
            }
        }
    }

    async login() {
        const options = this.prepared;
        this.prepared = null;
        this.errorTarget.hidden = true;
        this.buttonTarget.disabled = true;
        // Es darf nur eine WebAuthn-Anfrage zugleich laufen.
        this.autofill?.abort();
        this.autofill = null;

        try {
            const credential = options
                ? await getPasskey(options)
                : await getPasskey(await postJson(this.optionsUrlValue, {}));
            await this.finish(credential);
        } catch (error) {
            this.showError(error);
            this.buttonTarget.disabled = false;
            this.prepare();
        }
    }

    async finish(credential) {
        // Die Checkbox "Angemeldet bleiben" gilt auch für den Passkey.
        const remember = document.getElementById('remember_me')?.checked ? '?_remember_me=1' : '';
        const result = await postJson(this.resultUrlValue + remember, credential);
        window.location.assign(result.redirect);
    }

    showError(error) {
        const message = describePasskeyError(error);
        this.errorTarget.textContent = message || '';
        this.errorTarget.hidden = !message;
    }
}
