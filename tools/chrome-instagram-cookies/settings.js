// Von Popup und Einstellungsseite gemeinsam genutzt. Das Token bleibt im lokalen
// Speicher dieses Geräts, die Zieladresse ist fest.
const ENDPOINT = 'https://feeds.maltehuebner.dev/api/yt-dlp-cookies';

async function loadToken() {
  const { token } = await chrome.storage.local.get(['token']);

  // Versionen vor 1.1.0 nutzten den synchronisierten Speicher.
  const old = await chrome.storage.sync.get(['endpoint', 'token']);
  if (Object.keys(old).length > 0) {
    if (!token && old.token) {
      await chrome.storage.local.set({ token: old.token });
    }
    await chrome.storage.sync.remove(['endpoint', 'token']);
  }

  return token || old.token || '';
}

async function saveToken(token) {
  await chrome.storage.local.set({ token });
}
