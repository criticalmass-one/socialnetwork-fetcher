// Duenne Schicht ueber der WebAuthn-API des Browsers. Der Server spricht das
// JSON-Format des Standards (Binaerwerte als base64url); moderne Browser
// koennen das selbst umwandeln, fuer aeltere uebernehmen wir es von Hand.

export function isPasskeySupported() {
    return typeof window.PublicKeyCredential === 'function'
        && !!navigator.credentials
        && typeof navigator.credentials.create === 'function';
}

function toBuffer(base64url) {
    const base64 = base64url.replace(/-/g, '+').replace(/_/g, '/');
    const binary = atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4));
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes.buffer;
}

function toBase64Url(buffer) {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (let i = 0; i < bytes.length; i++) {
        binary += String.fromCharCode(bytes[i]);
    }
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function withBufferIds(descriptors) {
    return (descriptors || []).map((descriptor) => ({ ...descriptor, id: toBuffer(descriptor.id) }));
}

function parseCreationOptions(json) {
    if (typeof PublicKeyCredential.parseCreationOptionsFromJSON === 'function') {
        return PublicKeyCredential.parseCreationOptionsFromJSON(json);
    }

    return {
        ...json,
        challenge: toBuffer(json.challenge),
        user: { ...json.user, id: toBuffer(json.user.id) },
        excludeCredentials: withBufferIds(json.excludeCredentials),
    };
}

function parseRequestOptions(json) {
    if (typeof PublicKeyCredential.parseRequestOptionsFromJSON === 'function') {
        return PublicKeyCredential.parseRequestOptionsFromJSON(json);
    }

    return {
        ...json,
        challenge: toBuffer(json.challenge),
        allowCredentials: withBufferIds(json.allowCredentials),
    };
}

function credentialToJSON(credential) {
    if (typeof credential.toJSON === 'function') {
        return credential.toJSON();
    }

    const response = credential.response;
    const json = {
        id: credential.id,
        rawId: toBase64Url(credential.rawId),
        type: credential.type,
        clientExtensionResults: credential.getClientExtensionResults(),
        response: { clientDataJSON: toBase64Url(response.clientDataJSON) },
    };

    if (response.attestationObject) {
        json.response.attestationObject = toBase64Url(response.attestationObject);
        json.response.transports = typeof response.getTransports === 'function' ? response.getTransports() : [];
    } else {
        json.response.authenticatorData = toBase64Url(response.authenticatorData);
        json.response.signature = toBase64Url(response.signature);
        if (response.userHandle) {
            json.response.userHandle = toBase64Url(response.userHandle);
        }
    }

    return json;
}

// Legt auf dem Geraet einen neuen Passkey an; liefert die Antwort fuer den Server.
export function createPasskey(optionsJSON) {
    return navigator.credentials
        .create({ publicKey: parseCreationOptions(optionsJSON) })
        .then(credentialToJSON);
}

// Laesst das Geraet mit einem vorhandenen Passkey unterschreiben. Mit
// { mediation: 'conditional', signal } bietet der Browser den Passkey im
// Autofill des Benutzernamens an, statt einen Dialog zu oeffnen.
export function getPasskey(optionsJSON, request = {}) {
    return navigator.credentials
        .get({ ...request, publicKey: parseRequestOptions(optionsJSON) })
        .then(credentialToJSON);
}

// Ob der Browser Passkeys im Autofill anbieten kann.
export async function isAutofillAvailable() {
    return isPasskeySupported()
        && typeof PublicKeyCredential.isConditionalMediationAvailable === 'function'
        && PublicKeyCredential.isConditionalMediationAvailable();
}

// Uebersetzt Fehler der Zeremonie in einen Satz fuer die Oberflaeche. Bricht
// die Person den Dialog des Geraets ab, ist das kein Fehler: null.
export function describePasskeyError(error) {
    switch (error && error.name) {
        case 'NotAllowedError':
        case 'AbortError':
            return null;
        case 'InvalidStateError':
            return 'Auf diesem Gerät gibt es bereits einen Passkey für den Admin-Zugang.';
        case 'SecurityError':
            return 'Passkeys funktionieren nur über eine sichere Verbindung unter der richtigen Adresse.';
        case 'NotSupportedError':
            return 'Dieses Gerät kann keinen passenden Passkey anlegen.';
        default:
            return (error && error.message) || 'Das hat nicht geklappt. Bitte versuche es erneut.';
    }
}

// Schickt JSON an die eigenen Endpunkte; Fehlerantworten tragen { error: "…" }.
export async function postJson(url, data) {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(data),
    });
    const json = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(json.error || json.errorMessage || 'Das hat nicht geklappt. Bitte lade die Seite neu und versuche es erneut.');
    }

    return json;
}
