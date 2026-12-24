const tokenEl = document.getElementById('token');
const savedEl = document.getElementById('saved');

loadToken().then((token) => { tokenEl.value = token; });

document.getElementById('save').addEventListener('click', async () => {
    await saveToken(tokenEl.value.trim());
    savedEl.hidden = false;
    setTimeout(() => { savedEl.hidden = true; }, 2000);
});
