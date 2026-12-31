const info = document.getElementById('info');
const send = document.getElementById('send');

// Runs inside the Kinetik tab, so the request uses the member's own Kinetik session.
async function post(token) {
    const html = await (await fetch('/dashboard')).text();
    const csrf = html.match(/name="csrf-token" content="([^"]+)"/)?.[1];
    const res = await fetch('/kip/connect/token', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify({ token }),
    });
    const body = await res.json().catch(() => ({}));
    return res.status === 401 || res.status === 419 ? 'Masuk ke Kinetik dulu.' : (body.message ?? `Gagal (${res.status}).`);
}

chrome.storage.session.get('token').then(({ token }) => {
    if (!token) {
        info.textContent = 'Belum ada token. Buka kipApp, masuk, lalu muat ulang halamannya.';
        return;
    }
    info.textContent = 'Token kipApp siap dikirim.';
    send.disabled = false;
    send.onclick = async () => {
        const [tab] = await chrome.tabs.query({ url: 'https://kinetik.web.bps.go.id/*' });
        if (!tab) {
            info.textContent = 'Buka kinetik.web.bps.go.id di salah satu tab, lalu coba lagi.';
            return;
        }
        send.disabled = true;
        info.textContent = `Mengirim ke ${new URL(tab.url).host}…`;
        try {
            const [{ result }] = await chrome.scripting.executeScript({ target: { tabId: tab.id }, func: post, args: [token] });
            info.textContent = result ?? 'Gagal mengirim. Muat ulang tab Kinetik, lalu coba lagi.';
        } catch {
            info.textContent = 'Gagal mengirim. Muat ulang tab Kinetik, lalu coba lagi.';
        }
        send.disabled = false;
    };
});
