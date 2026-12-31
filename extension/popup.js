const info = document.getElementById('info');
const targets = document.getElementById('targets');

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

// One button per open Kinetik server, so the member always sees where the token goes.
chrome.storage.session.get('token').then(async ({ token }) => {
    if (!token) {
        info.textContent = 'Belum ada token. Buka kipApp, masuk, lalu muat ulang halamannya.';
        return;
    }
    const tabs = await chrome.tabs.query({ url: ['https://kinetik.web.bps.go.id/*', 'https://kinetik.bpssulteng.id/*'] });
    const hosts = new Map(tabs.map((tab) => [new URL(tab.url).host, tab.id]));
    info.textContent = hosts.size ? 'Token kipApp siap dikirim.' : 'Buka Kinetik di salah satu tab, lalu coba lagi.';
    for (const [host, tabId] of hosts) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = `Kirim ke ${host}`;
        button.onclick = async () => {
            button.disabled = true;
            info.textContent = `Mengirim ke ${host}…`;
            try {
                const [{ result }] = await chrome.scripting.executeScript({ target: { tabId }, func: post, args: [token] });
                info.textContent = result ?? 'Gagal mengirim. Muat ulang tab Kinetik, lalu coba lagi.';
            } catch {
                info.textContent = 'Gagal mengirim. Muat ulang tab Kinetik, lalu coba lagi.';
            }
            button.disabled = false;
        };
        targets.append(button);
    }
});
