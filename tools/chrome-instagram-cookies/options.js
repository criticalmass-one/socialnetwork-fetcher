const tokenEl = document.getElementById('token');
const savedEl = document.getElementById('saved');

loadToken().then((token) => { tokenEl.value = token; });

document.getElementById('save').addEventListener('click', async () => {
  await saveToken(tokenEl.value.trim());
  savedEl.textContent = '✓ gespeichert';
  setTimeout(() => { savedEl.textContent = ''; }, 2000);
});
