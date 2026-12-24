/*
 * Shared by the popup, the options page and the background worker. The token
 * stays in local storage on this device; the app address is fixed.
 */
const APP_URL = 'https://feeds.maltehuebner.dev';

async function loadToken() {
    const { token } = await chrome.storage.local.get(['token']);

    // Versions before 1.1.0 kept the settings in the synchronized storage.
    const old = await chrome.storage.sync.get(['appUrl', 'token']);
    if (Object.keys(old).length > 0) {
        if (!token && old.token) {
            await chrome.storage.local.set({ token: old.token });
        }
        await chrome.storage.sync.remove(['appUrl', 'token']);
    }

    return token || old.token || '';
}

async function saveToken(token) {
    await chrome.storage.local.set({ token });
}
